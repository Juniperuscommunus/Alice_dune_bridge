<?php
/* One-shot preparation jobs. URLs stay in private files, never shell arguments. */
require_once dirname(__FILE__).'/audio_diagnostics.php';
require_once dirname(__FILE__).'/mp4_flac.php';
require_once dirname(__FILE__).'/mp3_metadata.php';
require_once dirname(__FILE__).'/external_artwork.php';
require_once dirname(__FILE__).'/music_stream.php';
require_once dirname(__FILE__).'/radio_transport.php';
function dub_audio_download_limit($free) {
    // Clamp as floating point BEFORE casting: large disks overflow PHP 5.3's
    // signed 32-bit integer even though one audio file is capped at 256 MiB.
    return $free===false?AliceMp4Flac::MAX_FILE:(int)min((float)AliceMp4Flac::MAX_FILE,max(0.0,floor(($free-8388608.0)/2.0)));
}
function dub_audio_cache_path($tmp,$path) {
    if(!is_string($path) || !preg_match('/^cache-[a-f0-9]{32}\.(?:flac|mp4|mp3)$/D',basename($path))) return '';
    $base=realpath($tmp); $resolved=realpath($path);
    return $base!==false && $resolved!==false && dirname($resolved)===$base && is_file($resolved)?$resolved:'';
}
class DubAudioJobs {
    public $tmp,$root,$diagSeen=array();
    function __construct($tmp,$root) { $this->tmp=$tmp; $this->root=$root; }
    function launch($id) {
        $command='DUB_AUDIO_DIAG_TMP='.escapeshellarg($this->tmp).' sh '.escapeshellarg($this->root.'/bin/prepare_audio.sh').' '.escapeshellarg($id).' '.escapeshellarg($this->tmp).' >/dev/null 2>&1 &';
        $out=array(); $code=0; @exec($command,$out,$code);
        dub_debug('audio_worker_diagnostic',array('phase'=>'LAUNCH','exit_code'=>$code,'sha256'=>$id));
        if($code!==0) throw new Exception('audio_worker_start');
    }
    function begin($info) {
        if(!in_array(dub_get($info,'codec'),array('flac','flac-mp4','aac-mp4','mp3','m3u8'),true)) throw new Exception('audio_job_format');
        dub_safe_upstream(dub_get($info,'url',''));
        $id=dub_random();
        dub_write($this->tmp.'/audio-job-'.$id.'.json',array('id'=>$id,'url'=>$info['url'],'codec'=>$info['codec'],'music_stream'=>!empty($info['music_stream']),'title'=>dub_media_text(dub_get($info,'title','')),'artist'=>dub_media_text(dub_get($info,'artist','')),'cover'=>dub_get($info,'cover',''),'expires'=>time()+120));
        try { $this->launch($id); } catch(Exception $e) { $this->cancel($id); throw $e; }
        return $id;
    }
    function poll($id) {
        if(!preg_match('/^[a-f0-9]{32}$/D',(string)$id)) return array('state'=>'failed','code'=>'AUDIO_JOB_INVALID');
        $this->diagnostic($id);
        $job=dub_read($this->tmp.'/audio-job-'.$id.'.json');
        if(dub_get($job,'expires',0)<time()) return array('state'=>'failed','code'=>'AUDIO_PREPARE_TIMEOUT');
        $r=dub_read($this->tmp.'/audio-ready-'.$id.'.json');
        if(!$r) return array('state'=>'waiting');
        if(dub_get($r,'state')!=='ready') return array('state'=>'failed','code'=>'AUDIO_PREPARE_FAILED','phase'=>in_array(dub_get($r,'phase'),array('STORAGE','COVER','DOWNLOAD','REMUX','PUBLISH','RADIO'),true)?$r['phase']:'UNKNOWN','http'=>(int)dub_get($r,'http',0),'curl'=>(int)dub_get($r,'curl',0));
        if(dub_get($job,'codec')==='m3u8') {
            $tag=dub_cover_tag_path($this->tmp,dub_get($r,'cover_tag',''));
            if($tag==='' || empty($r['artwork_ready'])) return array('state'=>'failed','code'=>'AUDIO_CACHE_MISSING');
            return array_merge(array('state'=>'ready','codec'=>'m3u8','source_codec'=>'m3u8','cover_tag'=>$tag,'artwork_ready'=>true,'artwork_file'=>dub_external_image_path($this->tmp,dub_get($r,'artwork_file','')),'artwork_title'=>dub_get($job,'title',''),'artwork_artist'=>dub_get($job,'artist','')),array_intersect_key($r,array_flip(array('url','radio_source_url','radio_http_fallback'))));
        }
        if(empty($r['artwork_ready'])) return array('state'=>'failed','code'=>'AUDIO_ARTWORK_NOT_READY');
        if(!empty($job['music_stream'])) {
            $plan=dub_get($r,'music_plan',array());
            if(empty($plan['segments']) || !in_array(dub_get($plan,'codec'),array('flac','mp3'),true))return array('state'=>'failed','code'=>'AUDIO_CACHE_MISSING');
            return array('state'=>'ready','music_stream'=>true,'music_plan'=>$plan,'codec'=>$plan['codec'],'source_codec'=>$job['codec'],'artwork_ready'=>true,'artwork_file'=>dub_external_image_path($this->tmp,dub_get($r,'artwork_file','')),'artwork_title'=>dub_get($job,'title',''),'artwork_artist'=>dub_get($job,'artist',''));
        }
        $file=dub_audio_cache_path($this->tmp,dub_get($r,'file',''));
        if($file==='') return array('state'=>'failed','code'=>'AUDIO_CACHE_MISSING');
        $source=dub_get($job,'codec','flac-mp4');
        if(!in_array($source,array('flac','flac-mp4','aac-mp4','mp3','m3u8'),true)) return array('state'=>'failed','code'=>'AUDIO_JOB_INVALID');
        $codec=$source==='flac-mp4'?'flac':$source;
        $extension=$codec==='flac'?'.flac':($codec==='mp3'?'.mp3':'.mp4');
        if(substr($file,-strlen($extension))!==$extension) return array('state'=>'failed','code'=>'AUDIO_CACHE_MISSING');
        return array('state'=>'ready','file'=>$file,'codec'=>$codec,'source_codec'=>$source,'tagged'=>$source==='mp3' && !empty($r['tagged']),'sample_rate'=>(int)dub_get($r,'sample_rate',0),'artwork_ready'=>!empty($r['artwork_ready']),'artwork_file'=>dub_external_image_path($this->tmp,dub_get($r,'artwork_file','')),'artwork_title'=>dub_get($job,'title',''),'artwork_artist'=>dub_get($job,'artist',''));
    }
    function diagnostic($id) {
        $shell=(string)@file_get_contents($this->tmp.'/audio-shell-'.$id,false,null,0,512);
        $progress=dub_read($this->tmp.'/audio-progress-'.$id.'.json');
        $stderr=(string)@file_get_contents($this->tmp.'/audio-stderr-'.$id,false,null,0,512);
        $fields=array('sha256'=>$id,'phase'=>'NO_PHP_ACK','shell_started'=>strpos($shell,'START ')===0,'php_exec'=>strpos($shell,'PHP_EXEC')!==false);
        if(strpos($shell,'PHP_MISSING')!==false)$fields['phase']='PHP_MISSING';
        if(strpos($shell,'CHDIR_FAILED')!==false)$fields['phase']='CHDIR_FAILED';
        if(preg_match('/EXIT ([0-9]{1,3})/',$shell,$m))$fields['exit_code']=(int)$m[1];
        if(in_array(dub_get($progress,'phase'),array('BOOT','INCLUDES','PATHS','LOCK','STORAGE','COVER','RADIO','DOWNLOAD','REMUX','PUBLISH','DONE','FAILED','SHUTDOWN'),true)) {
            $fields['phase']=$progress['phase'];$pid=(int)dub_get($progress,'pid',0);
            $fields['pid']=$pid;$fields['process_alive']=$pid>0 && is_dir('/proc/'.$pid);
            foreach(array('error_type','line','http','curl') as $k)if(isset($progress[$k]))$fields[$k]=(int)$progress[$k];
            foreach(array('tmp_matches','job_visible','service_visible') as $k)if(isset($progress[$k]))$fields[$k]=(bool)$progress[$k];
            if(isset($progress['file']))$fields['file']=preg_replace('/[^a-zA-Z0-9_.-]/','_',basename($progress['file']));
        }
        $codes=array();foreach(explode("\n",trim($stderr)) as $code)if(in_array($code,array('STDERR_PRESENT','FILE_OR_LOADER_MISSING','PERMISSION_DENIED','LIBRARY_ERROR','PROCESS_CRASH'),true))$codes[$code]=true;
        $fields['stderr_codes']=$codes;
        $hash=sha1(json_encode($fields));$last=dub_get($this->diagSeen,$id,array());
        if(dub_get($last,'hash')!==$hash || time()-dub_get($last,'at',0)>=30) {
            $this->diagSeen[$id]=array('hash'=>$hash,'at'=>time());
            $fields['progress_age']=isset($progress['updated'])?max(0,time()-(int)$progress['updated']):-1;
            dub_debug('audio_worker_diagnostic',$fields);
        }
    }
    function take($id) { unset($this->diagSeen[$id]); foreach(array('audio-shell-','audio-stderr-','audio-progress-') as $prefix) { @unlink($this->tmp.'/'.$prefix.$id); @unlink($this->tmp.'/'.$prefix.$id.'.json'); @unlink($this->tmp.'/'.$prefix.$id.'.json.part'); } @unlink($this->tmp.'/audio-job-'.$id.'.json'); @unlink($this->tmp.'/audio-ready-'.$id.'.json'); }
    function cancel($id) {
        if(!preg_match('/^[a-f0-9]{32}$/D',(string)$id)) return;
        $this->take($id); @unlink($this->tmp.'/cover-'.$id.'.id3'); @unlink($this->tmp.'/art-'.$id.'.jpg');
        foreach(array('.flac','.mp4','.mp3','.mp4.part') as $ext) @unlink($this->tmp.'/cache-'.$id.$ext);
    }
}

function dub_prepare_flac_job($tmp,$root,$id,$control,$coverFetcher=null,$radioFetcher=null) {
    if(!preg_match('/^[a-f0-9]{32}$/D',(string)$id)) return false;
    dub_audio_diag_phase($tmp,$id,'LOCK');
    $jobPath=$tmp.'/audio-job-'.$id.'.json'; $resultPath=$tmp.'/audio-ready-'.$id.'.json';
    $lock=@fopen($tmp.'/audio-lock-'.$id,'c');
    if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)) return false;
    @chmod($tmp.'/audio-lock-'.$id,0600);
    if(is_file($resultPath)) {
        $existing=dub_read($resultPath); flock($lock,LOCK_UN); fclose($lock); @unlink($tmp.'/audio-lock-'.$id);
        return dub_get($existing,'state')==='ready';
    }
    $input=$tmp.'/cache-'.$id.'.mp4.part'; $output=$tmp.'/cache-'.$id.'.flac';
    $out=null; $c=null; $success=false; $createdOutput=false; $phase='STORAGE'; dub_audio_diag_phase($tmp,$id,$phase); $status=0; $curlCode=0;
    $cancelled=function() use ($tmp,$control,$jobPath) {
        clearstatcache(); $job=dub_read($jobPath); $status=dub_read($tmp.'/status.json');
        return !$job || dub_get($job,'expires',0)<time() || is_file($control.'/stop.flag') ||
            is_file($control.'/stopping.flag') || is_file($tmp.'/stop.flag') ||
            empty($status['service']) || dub_get($status,'updated',0)<time()-15;
    };
    try {
        if($cancelled()) throw new Exception('audio_cancelled');
        $job=dub_read($jobPath); dub_safe_upstream(dub_get($job,'url',''));
        $source=dub_get($job,'codec','flac-mp4');
        if(!in_array($source,array('flac','flac-mp4','aac-mp4','mp3','m3u8'),true)) throw new Exception('audio_job_format');
        dub_debug('audio_prepare_start',array('format'=>$source));
        $phase='COVER'; dub_audio_diag_phase($tmp,$id,$phase); $picture=dub_cover_prepare(dub_get($job,'cover',''),$root,$cancelled,$coverFetcher);
        $pictureInfo=dub_picture_info($picture);
        dub_debug('cover_prepared',array('response'=>$pictureInfo));
        if(!$pictureInfo || $cancelled()) throw new Exception('audio_cancelled');
        $artworkFile=dub_external_image_save($tmp,$id,$picture);
        if($source==='m3u8') {
            $phase='RADIO'; dub_audio_diag_phase($tmp,$id,$phase);$transport=DubRadioTransport::prepare($job['url'],$tmp,$root.'/certs/cacert.pem',$radioFetcher);
            $output=$tmp.'/cover-'.$id.'.id3';
            dub_write($output,dub_audio_id3(dub_get($job,'title','Радио'),dub_get($job,'artist',''))); $createdOutput=true;
            if($cancelled()) throw new Exception('audio_cancelled');
            dub_write($resultPath,array_merge(array('state'=>'ready','cover_tag'=>$output,'artwork_ready'=>true,'artwork_file'=>$artworkFile,'cover_bytes'=>$pictureInfo['bytes'],'cover_width'=>$pictureInfo['width'],'cover_height'=>$pictureInfo['height'],'updated'=>time()),$transport));
            flock($lock,LOCK_UN); fclose($lock); @unlink($tmp.'/audio-lock-'.$id); return true;
        }
        if(!empty($job['music_stream'])) {
            $phase='DOWNLOAD'; dub_audio_diag_phase($tmp,$id,$phase);$remote=new DubMusicSource($job['url'],$root.'/certs/cacert.pem',$cancelled);
            $plan=dub_music_plan($remote,$source,dub_get($job,'title',''),dub_get($job,'artist',''));
            if($cancelled())throw new Exception('audio_cancelled');
            dub_write($resultPath,array('state'=>'ready','music_plan'=>$plan,'artwork_ready'=>true,'artwork_file'=>$artworkFile,'updated'=>time()));
            dub_debug('music_stream_ready',array('format'=>$plan['codec'],'bytes'=>$plan['preparation_bytes'],'sample_rate'=>dub_get($plan,'sample_rate',0)));
            flock($lock,LOCK_UN);fclose($lock);@unlink($tmp.'/audio-lock-'.$id);return true;
        }
        if($source==='aac-mp4') $output=$tmp.'/cache-'.$id.'.mp4';
        elseif($source==='mp3') $output=$tmp.'/cache-'.$id.'.mp3';
        $out=@fopen($input,'xb'); if(!$out) throw new Exception('audio_storage'); @chmod($input,0600);
        $status=0; $bytes=0; $tooLarge=false; $limit=dub_audio_download_limit(@disk_free_space($tmp));
        if($limit<1048576) throw new Exception('audio_storage');
        $phase='DOWNLOAD'; dub_audio_diag_phase($tmp,$id,$phase); $c=curl_init($job['url']);
        curl_setopt($c,CURLOPT_FOLLOWLOCATION,true); curl_setopt($c,CURLOPT_MAXREDIRS,3);
        curl_setopt($c,CURLOPT_CONNECTTIMEOUT,5); curl_setopt($c,CURLOPT_TIMEOUT,100);
        curl_setopt($c,CURLOPT_LOW_SPEED_LIMIT,1024); curl_setopt($c,CURLOPT_LOW_SPEED_TIME,20);
        curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true); curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2);
        curl_setopt($c,CURLOPT_CAINFO,$root.'/certs/cacert.pem'); curl_setopt($c,CURLOPT_VERBOSE,false);
        curl_setopt($c,CURLOPT_HEADERFUNCTION,function($c,$line) use (&$status) {
            if(preg_match('~^HTTP/\S+ (\d+)~',$line,$m)) $status=(int)$m[1];
            return strlen($line);
        });
        curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$chunk) use ($out,$cancelled,&$bytes,&$tooLarge,$limit,&$status) {
            if($cancelled() || $status!==200) return 0;
            $n=strlen($chunk); if($n>$limit-$bytes) { $tooLarge=true; return 0; }
            $at=0; while($at<$n) { $w=fwrite($out,substr($chunk,$at)); if($w===false || $w===0) return 0; $at+=$w; }
            $bytes+=$n; return $n;
        });
        curl_setopt($c,CURLOPT_NOPROGRESS,false);
        curl_setopt($c,CURLOPT_PROGRESSFUNCTION,function() use ($cancelled) { return $cancelled()?1:0; });
        $ok=curl_exec($c); $curlCode=curl_errno($c); curl_close($c); $c=null; fflush($out); fclose($out); $out=null;
        if($ok===false || $status!==200 || !$bytes || $tooLarge || $cancelled()) throw new Exception('audio_download');
        $phase='REMUX'; dub_audio_diag_phase($tmp,$id,$phase); $sampleRate=0; $tagged=false;
        if($source==='aac-mp4' || $source==='mp3') {
            $probe=@fopen($input,'rb'); $header=$probe?fread($probe,8):''; if($probe) fclose($probe);
            if(strlen($header)!==8) throw new Exception('audio_container');
            if($source==='aac-mp4' && substr($header,4,4)!=='ftyp') throw new Exception('audio_container');
            if($source==='mp3' && substr($header,0,3)!=='ID3' && !(ord($header[0])===255 && (ord($header[1])&224)===224)) throw new Exception('audio_container');
            if($source==='mp3') {
                dub_mp3_tag_copy($input,$output,dub_get($job,'title','Музыка'),dub_get($job,'artist',''),$cancelled); $tagged=true;
            } elseif(is_file($output) || !@rename($input,$output)) throw new Exception('audio_storage');
            @chmod($output,0600); $createdOutput=true;
        } else {
            $remux=new AliceMp4Flac(); $format=$remux->convert($input,$output); $createdOutput=true; $sampleRate=$format['sample_rate'];
        }
        if($cancelled()) throw new Exception('audio_cancelled');
        $phase='PUBLISH'; dub_audio_diag_phase($tmp,$id,$phase); dub_write($resultPath,array('state'=>'ready','file'=>$output,'tagged'=>$tagged,'sample_rate'=>$sampleRate,'artwork_ready'=>true,'artwork_file'=>$artworkFile,'cover_bytes'=>$pictureInfo['bytes'],'cover_width'=>$pictureInfo['width'],'cover_height'=>$pictureInfo['height'],'updated'=>time()));
        dub_debug('audio_prepared',array('format'=>$source,'bytes'=>$bytes,'sample_rate'=>$sampleRate));
        $success=true;
    } catch(Exception $e) {
        if($e instanceof DubHttpException){$status=$e->status;$curlCode=$e->curlCode;}
        DubDebug::exception('audio_prepare_error',$e,array('phase'=>$phase,'http_status'=>$status,'curl_code'=>$curlCode));
        if(is_file($jobPath) && !$cancelled()) dub_write($resultPath,array('state'=>'failed','phase'=>$phase,'http'=>$status,'curl'=>$curlCode,'updated'=>time()));
    }
    if(is_resource($c)) curl_close($c);
    if(is_resource($out)) fclose($out);
    @unlink($input); if(!$success && $createdOutput) @unlink($output);
    if(!$success) @unlink($tmp.'/art-'.$id.'.jpg');
    flock($lock,LOCK_UN); fclose($lock); @unlink($tmp.'/audio-lock-'.$id);
    return $success;
}
