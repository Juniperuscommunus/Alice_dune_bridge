<?php
/* Portable PHP 5.3 music delivery: exact encoded bytes, bounded disk spool,
 * sequential HTTP, resumable downloads and an independent artwork worker. */
require_once dirname(__FILE__).'/audio_cache.php';
require_once dirname(__FILE__).'/external_artwork.php';
require_once dirname(__FILE__).'/mp4_flac.php';
function m10_valid_job($id){return is_string($id) && preg_match('/^[a-f0-9]{32}$/D',$id);}
function m10_state($tmp,$id){return m10_valid_job($id)?dub_read($tmp.'/music10-'.$id.'.json'):array();}
function m10_save($tmp,$id,$state){if(!m10_valid_job($id))throw new Exception('M10_JOB');$state['updated']=microtime(true);dub_write($tmp.'/music10-'.$id.'.json',$state);}
function m10_php_candidates($root,$prefix,$active=''){
    $paths=array($active);
    if(defined('PHP_BINARY'))$paths[]=constant('PHP_BINARY');
    if(function_exists('readlink'))$paths[]=@readlink('/proc/self/exe');
    foreach(array('/firmware_ext/php/php-cgi','/firmware/bin/php-cgi','/firmware/bin/php','/bin/php-cgi','/bin/php')as$s)$paths[]=$prefix.$s;
    if(defined('PHP_BINDIR')){ $paths[]=PHP_BINDIR.'/php-cgi';$paths[]=PHP_BINDIR.'/php'; }
    $out=array();foreach($paths as$p)if(is_string($p) && preg_match('/^php(?:-cgi|[0-9.]+)?(?:\.exe)?$/D',basename($p)) && is_file($p) && is_executable($p))$out[$p]=true;
    return array_keys($out);
}
class M10Jobs {
    public $tmp,$data,$root;
    function __construct($tmp,$data,$root){$this->tmp=$tmp;$this->data=$data;$this->root=$root;}
    function launch($id,$kind){
        $bins=m10_php_candidates($this->root,(string)getenv('FS_PREFIX'),(string)getenv('DUB_PHP'));
        if(!$bins)throw new Exception('M10_PHP_NOT_FOUND');
        $cmd='DUB_PHP='.escapeshellarg($bins[0]).' sh '.escapeshellarg($this->root.'/bin/music10.sh').' '.escapeshellarg($id).' '.escapeshellarg($kind).' '.escapeshellarg($this->data).' '.escapeshellarg($this->tmp).' >/dev/null 2>&1 &';
        $o=array();$rc=0;exec($cmd,$o,$rc);if($rc!==0)throw new Exception('M10_WORKER_LAUNCH');
    }
    function begin($p){
        $track=dub_track_id(dub_get($p,'id',''));if($track==='')throw new Exception('M10_TRACK_ID');
        $id=dub_random();dub_write($this->tmp.'/music10-job-'.$id.'.json',array('id'=>$id,'track'=>$track,'duration'=>max(0,(float)dub_get($p,'duration',0)),'title'=>dub_media_text(dub_get($p,'title',''),'Музыка'),'artist'=>dub_media_text(dub_get($p,'subtitle','')),'cover'=>dub_cover_uri($p),'expires'=>time()+21600));
        m10_save($this->tmp,$id,array('state'=>'queued','bytes'=>0,'pid'=>0,'created'=>microtime(true)));
        try{$this->launch($id,'audio');$this->launch($id,'cover');}catch(Exception$e){$this->cancel($id);throw $e;}
        return $id;
    }
    function poll($id){
        $s=m10_state($this->tmp,$id);
        if(dub_get($s,'state')==='queued' && microtime(true)-dub_get($s,'created',0)>10)return array('state'=>'failed','code'=>'M10_WORKER_NO_ACK');
        if(dub_get($s,'state')==='downloading' && microtime(true)-dub_get($s,'updated',0)>45)return array_merge($s,array('state'=>'failed','code'=>'M10_WORKER_STALLED'));
        return $s;
    }
    function ready($id){$s=$this->poll($id);return in_array(dub_get($s,'state'),array('downloading','complete'),true) && !empty($s['ready']);}
    function info($id){
        $s=$this->poll($id);if(!$this->ready($id))return null;
        $f=dub_audio_cache_path($this->tmp,dub_get($s,'file',''));if($f==='')return null;
        $job=dub_read($this->tmp.'/music10-job-'.$id.'.json');$a=dub_read($this->tmp.'/music10-cover-'.$id.'.json');
        return array('codec'=>$s['codec'],'file'=>$f,'url'=>'https://music.yandex.net/','music10_job'=>$id,'duration'=>dub_get($job,'duration',0),'artwork_file'=>dub_external_image_path($this->tmp,dub_get($a,'file','')),'artwork_title'=>dub_get($job,'title',''),'artwork_artist'=>dub_get($job,'artist',''));
    }
    function cancel($id){if(m10_valid_job($id))@unlink($this->tmp.'/music10-job-'.$id.'.json');}
    function collect($id){
        if(!m10_valid_job($id))return true;$this->cancel($id);
        $s=m10_state($this->tmp,$id);$pid=(int)dub_get($s,'pid',0);
        if($pid>0 && is_dir('/proc/'.$pid) && !in_array(dub_get($s,'state'),array('complete','failed'),true))return false; // Never unlink a file still held by its writer.
        foreach(array('music10-','music10-cover-') as$prefix)@unlink($this->tmp.'/'.$prefix.$id.'.json');
        foreach(array('.flac','.mp3','.source')as$ext)@unlink($this->tmp.'/cache-'.$id.$ext);
        @unlink($this->tmp.'/art-'.$id.'.jpg');foreach(array('audio','cover')as$kind)@unlink($this->tmp.'/music10-'.$kind.'-'.$id.'.lock');return true;
    }
}
class M10Download {
    public $tmp,$id,$root,$job,$state,$cancel,$resolve,$sleep,$validate,$now,$written=0,$total=0,$etag='',$lastPublish=0,$file='',$codec='',$signature='',$lastSuccess=0;
    const MAX_FILE=268435456;
    function __construct($tmp,$root,$id,$job,$resolve,$cancel=null,$validate=null){$this->tmp=$tmp;$this->root=$root;$this->id=$id;$this->job=$job;$this->resolve=$resolve;$this->cancel=$cancel;$this->validate=$validate;$this->sleep=null;$this->now=null;}
    function clock(){return $this->now?call_user_func($this->now):microtime(true);}
    function cancelled(){return !is_file($this->tmp.'/music10-job-'.$this->id.'.json') || ($this->cancel && call_user_func($this->cancel));}
    function publish($force=false){
        $now=$this->clock();if(!$force && $now-$this->lastPublish<0.25)return;$this->lastPublish=$now;
        $target=max(131072,min(2097152,$this->total/max(1,(float)dub_get($this->job,'duration',0))*4));
        $ready=$this->total>0 && $this->written>=min($this->total,$target) && in_array($this->codec,array('flac','mp3'),true) && $this->signatureOK();
        $this->state=array_merge($this->state,array('pid'=>getmypid(),'bytes'=>$this->written,'length'=>$this->total,'file'=>$this->file,'codec'=>$this->codec,'ready'=>$ready));
        m10_save($this->tmp,$this->id,$this->state);
    }
    function signatureOK(){
        if($this->codec==='flac')return substr($this->signature,0,4)==='fLaC';
        return substr($this->signature,0,3)==='ID3' || (strlen($this->signature)>=2 && ord($this->signature[0])===255 && (ord($this->signature[1])&224)===224);
    }
    function getInfo(){ $fn=$this->resolve;$info=$fn();if($this->validate)call_user_func($this->validate,$info['url']);else dub_safe_upstream($info['url']);return $info; }
    function run(){
        $this->state=array('state'=>'resolving','ready'=>false,'bytes'=>0,'pid'=>getmypid(),'retries'=>0);$this->publish(true);$out=null;
        try{
            $info=$this->getInfo();$this->codec=$info['codec'];
            if(!in_array($this->codec,array('flac','mp3','flac-mp4'),true))throw new Exception('M10_FORMAT');
            $ext=$this->codec==='flac-mp4'?'source':$this->codec;$this->file=$this->tmp.'/cache-'.$this->id.'.'.$ext;
            $out=fopen($this->file,'xb');if(!$out)throw new Exception('M10_STORAGE');@chmod($this->file,0600);
            $free=@disk_free_space($this->tmp);if($free!==false && $free<8388608)throw new Exception('M10_STORAGE');
            $this->lastSuccess=$this->clock();$attempt=0;$refreshed=false;
            while(!$this->cancelled()){
                $this->state['state']='downloading';$this->publish(true);$offset=$this->written;$status=0;$headers=array();$accepted=false;$storage=false;$responseEnd=-1;$owner=$this;
                $c=curl_init($info['url']);$request=array('Accept-Encoding: identity','Range: bytes='.$offset.'-');if($offset && $this->etag!=='')$request[]='If-Range: '.$this->etag;
                curl_setopt($c,CURLOPT_HTTPHEADER,$request);curl_setopt($c,CURLOPT_FOLLOWLOCATION,true);curl_setopt($c,CURLOPT_MAXREDIRS,3);
                if(defined('CURLOPT_PROTOCOLS'))curl_setopt($c,CURLOPT_PROTOCOLS,CURLPROTO_HTTP|CURLPROTO_HTTPS);
                if(defined('CURLOPT_REDIR_PROTOCOLS'))curl_setopt($c,CURLOPT_REDIR_PROTOCOLS,CURLPROTO_HTTP|CURLPROTO_HTTPS);
                curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true);curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2);curl_setopt($c,CURLOPT_CAINFO,$this->root.'/certs/cacert.pem');
                curl_setopt($c,CURLOPT_CONNECTTIMEOUT,5);curl_setopt($c,CURLOPT_TIMEOUT,0);curl_setopt($c,CURLOPT_LOW_SPEED_LIMIT,1024);curl_setopt($c,CURLOPT_LOW_SPEED_TIME,10);
                curl_setopt($c,CURLOPT_HEADERFUNCTION,function($c,$line)use(&$status,&$headers,&$accepted,&$storage,&$responseEnd,$owner,$offset){
                    if(preg_match('~^HTTP/\S+ (\d+)~',$line,$m)){$status=(int)$m[1];$headers=array();$accepted=false;}
                    $at=strpos($line,':');if($at!==false)$headers[strtolower(trim(substr($line,0,$at)))]=trim(substr($line,$at+1));
                    if(trim($line)==='' && in_array($status,array(200,206),true)){
                        $length=0;$valid=false;
                        if($status===206 && preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/D',dub_get($headers,'content-range',''),$m)){$length=(float)$m[3];$valid=(float)$m[1]===(float)$offset && (float)$m[2]>=(float)$offset && (float)$m[2]<$length;$responseEnd=(int)$m[2];}
                        elseif($status===200 && $offset===0 && preg_match('/^[0-9]+$/D',dub_get($headers,'content-length',''))){$length=(float)$headers['content-length'];$responseEnd=(int)$length-1;$valid=true;}
                        $tag=dub_get($headers,'etag','');if(strlen($tag)>256 || strpos($tag,"\r")!==false || strpos($tag,"\n")!==false)$valid=false;
                        if(isset($headers['content-encoding']) && strtolower($headers['content-encoding'])!=='identity')$valid=false;
                        if($owner->total && $owner->total!==(int)$length)$valid=false;
                        $free=@disk_free_space($owner->tmp);if($free!==false && $free<($length-$owner->written)+8388608){$valid=false;$storage=true;}
                        if($owner->etag!=='' && $tag!==$owner->etag)$valid=false;
                        if($valid && $length>0 && $length<=M10Download::MAX_FILE){$owner->total=(int)$length;if($offset===0 && strpos($tag,'W/')!==0)$owner->etag=$tag;$accepted=true;}
                    }
                    return strlen($line);
                });
                curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$chunk)use(&$accepted,&$storage,&$status,&$responseEnd,$owner,$out){
                    if($status>=300 && $status<400)return strlen($chunk);
                    if(!$accepted || $owner->cancelled())return 0;
                    if(strlen($chunk)>$owner->total-$owner->written || strlen($chunk)>$responseEnd+1-$owner->written)return 0;
                    $at=0;while($at<strlen($chunk)){$n=fwrite($out,substr($chunk,$at));if(!$n){$storage=true;return 0;}$at+=$n;$owner->written+=$n;}
                    if(strlen($owner->signature)<10)$owner->signature.=substr($chunk,0,10-strlen($owner->signature));
                    fflush($out);$owner->lastSuccess=$owner->clock();$owner->publish();return strlen($chunk);
                });
                curl_setopt($c,CURLOPT_NOPROGRESS,false);curl_setopt($c,CURLOPT_PROGRESSFUNCTION,function()use($owner){$owner->publish();return $owner->cancelled() || $owner->clock()-$owner->lastSuccess>30?1:0;});
                $ok=curl_exec($c);$error=curl_errno($c);curl_close($c);$this->publish(true);
                if($storage)throw new Exception('M10_STORAGE');if($this->cancelled())throw new Exception('M10_CANCELLED');
                if($ok && $accepted && $this->written===$this->total)break;
                if($ok && $accepted && $this->written===$responseEnd+1 && $this->written>$offset)continue;
                if(in_array($status,array(401,403),true) && !$refreshed && ($this->written===0 || $this->etag!=='')){$info=$this->getInfo();if($info['codec']!==$this->codec)throw new Exception('M10_SOURCE_CHANGED');$refreshed=true;}
                elseif(!$accepted && in_array($status,array(200,206),true))throw new Exception('M10_SOURCE_CHANGED');
                elseif($status>=400 && !in_array($status,array(408,429,500,502,503,504),true))throw new Exception('M10_HTTP_'.$status);
                if(++$attempt>6 || $this->clock()-$this->lastSuccess>=30)throw new Exception('M10_NETWORK');
                $this->state['retries']=$attempt;$this->state['http']=$status;$this->state['curl']=$error;$this->publish(true);
                if($this->sleep)call_user_func($this->sleep,min(2,0.2*$attempt));else usleep((int)(min(2,0.2*$attempt)*1000000));
            }
            if($this->cancelled())throw new Exception('M10_CANCELLED');fflush($out);fclose($out);$out=null;
            if($this->codec==='flac-mp4'){
                $this->state['state']='remux';$this->publish(true);$dest=$this->tmp.'/cache-'.$this->id.'.flac';$parser=new AliceMp4Flac();$parser->convert($this->file,$dest);@unlink($this->file);$this->file=$dest;$this->codec='flac';$this->written=filesize($dest);$this->total=$this->written;$this->signature='fLaC';
            }
            if(!$this->signatureOK())throw new Exception('M10_SIGNATURE');$this->state['state']='complete';$this->publish(true);return true;
        }catch(Exception$e){
            if(is_resource($out))fclose($out);$code=$e->getMessage();if(!preg_match('/^M10_[A-Z0-9_]+$/D',$code))$code='M10_PREPARE';
            $this->state['state']='failed';$this->state['code']=$code;$this->publish(true);dub_debug('music10',array('phase'=>'download_failed','code'=>$code,'bytes'=>$this->written));return false;
        }
    }
}
function m10_stream_file($lease,$tmp,$method,$range,$sink=null,$wait=null){
    $id=dub_get($lease,'music10_job','');$s=m10_state($tmp,$id);$file=dub_audio_cache_path($tmp,dub_get($s,'file',''));
    if(!$file || empty($s['ready']) || (int)dub_get($s,'length',0)<=0){header('Status: 503 Service Unavailable');return array('complete'=>false,'bytes'=>0);}
    $len=(int)$s['length'];try{$r=dub_music_range($range,$len);}catch(Exception$e){header('Status: 416 Range Not Satisfiable');header('Content-Range: bytes */'.$len);return array('complete'=>false,'bytes'=>0);}
    header('Content-Type: '.($s['codec']==='mp3'?'audio/mpeg':'audio/flac'));header('Content-Length: '.($r[1]-$r[0]+1));header('Accept-Ranges: bytes');header('Cache-Control: no-store');
    if($r[2]){header('Status: 206 Partial Content');header('Content-Range: bytes '.$r[0].'-'.$r[1].'/'.$len);}
    if($method==='HEAD')return array('complete'=>true,'bytes'=>0);
    $f=fopen($file,'rb');if(!$f)return array('complete'=>false,'bytes'=>0);$at=$r[0];$sent=0;$deadline=microtime(true)+40;
    while($at<=$r[1] && !connection_aborted()){
        $s=m10_state($tmp,$id);$available=(int)dub_get($s,'bytes',0);$job=dub_read($tmp.'/music10-job-'.$id.'.json');
        if(!$job || dub_get($job,'expires',0)<time())break;
        if($at<$available){$n=min(65536,$r[1]-$at+1,$available-$at);fseek($f,$at);$b=fread($f,$n);if($b===false || $b==='')break;if($sink)call_user_func($sink,$b);else{echo$b;@flush();}$at+=strlen($b);$sent+=strlen($b);$deadline=microtime(true)+40;continue;}
        if(in_array(dub_get($s,'state'),array('complete','failed'),true) || microtime(true)>$deadline)break;
        if($wait)call_user_func($wait,$at);else usleep(50000);
    }
    fclose($f);$ok=$at>$r[1];dub_debug('music10',array('phase'=>'cache_transfer','bytes'=>$sent,'complete'=>$ok));return array('complete'=>$ok,'bytes'=>$sent);
}
