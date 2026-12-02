<?php
/* Test adapters only: real Bridge/Dune/cache-job logic, no account or hardware. */
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php'; require $base.'/plugin/lib/bridge.php'; require $base.'/plugin/lib/wire.php';
$dir=$argv[1]; dub_dir($dir); dub_dir($dir.'/tmp'); dub_dir($dir.'/data');
$checks=0; function check($ok,$reason) { global $checks; if(!$ok) throw new Exception('FAIL '.$reason); $checks++; }
check(dub_audio_download_limit(1099511627776.0)===268435456,'large disks do not overflow 32-bit PHP download limits');
check(dub_audio_download_limit(1048576.0)===0,'low space fails closed');
class PreparedJobs extends DubAudioJobs {
    public $launched=array();
    function launch($id) { $this->launched[]=$id; }
    function ready($id) {
        $job=dub_read($this->tmp.'/audio-job-'.$id.'.json');$codec=dub_get($job,'codec');
        if($codec==='m3u8') {$tag=$this->tmp.'/cover-'.$id.'.id3';dub_write($tag,dub_audio_id3('Radio',''));dub_write($this->tmp.'/audio-ready-'.$id.'.json',array('state'=>'ready','cover_tag'=>$tag,'artwork_ready'=>true));return $tag;}
        $output=$codec==='flac-mp4'?'flac':$codec;
        $plan=array('header'=>'','segments'=>array(array('source'=>0,'output'=>0,'length'=>1000000)),'length'=>1000000,'source_length'=>1000000,'codec'=>$output,'transcoded'=>false);
        dub_write($this->tmp.'/audio-ready-'.$id.'.json',array('state'=>'ready','music_plan'=>$plan,'artwork_ready'=>true));return '';
    }
}
class MusicAdapter {
    public $codec='flac-mp4',$requested=array();
    function track($id,$requested) { $this->requested[]=$requested; return array('codec'=>$this->codec,'url'=>'https://fixture.invalid/track?sign=private-test-only'); }
}
class NativeAdapter {
    public $s=array('protocol_version'=>'6','player_state'=>'navigator'),$commands=array(),$launches=0,$nexts=0,$d;
    function openIndex($index) {
        $q=$this->d->queue; $this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$this->d->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$q['slots'][$index].'.'.$q['ext'],'playback_position'=>'0','playback_duration'=>'180','playback_is_buffering'=>'0','is_video'=>'0','audio_track.0.codec'=>'FLAC');
    }
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$p); $this->commands[]=$p;
        if($p['cmd']==='start_playlist_playback'){
            $this->launches++;$this->openIndex((int)$p['start_index']);$this->s['playback_position']=(string)$p['position'];
        }
        if($p['cmd']==='set_playback_state' && isset($p['speed']))$this->s['playback_state']=(int)$p['speed']===0?'paused':'playing';
        if($p['cmd']==='launch_media_url') {
            $this->launches++; $r=dub_read($this->d->tmp.'/active.json');
            if(dub_get($r,'kind')==='playlist') $this->openIndex($this->d->queueIndex);
            else $this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$r['url'],'playback_position'=>'0','playback_duration'=>'0','playback_is_buffering'=>'0','is_video'=>'0','audio_track.0.codec'=>'AAC');
            dub_write($this->d->tmp.'/active.used',$r['generation']);
        }
        if($p['cmd']==='playback_action') {
            if($p['action']==='next') { $this->nexts++; $this->openIndex($this->d->queueIndex); }
            elseif($p['action']==='stop') $this->s=array('protocol_version'=>'6','player_state'=>'navigator');
        }
        if($p['cmd']==='set_playback_state' && isset($p['position'])) {$this->s['playback_position']=(string)$p['position'];$this->s['playback_position_version']=(string)((int)dub_get($this->s,'playback_position_version',0)+1);}
        $out='<command_result>'; foreach(array_merge($this->s,$p['cmd']==='status'?array():array('command_status'=>'ok')) as $k=>$v) $out.='<param name="'.$k.'" value="'.htmlspecialchars($v,ENT_QUOTES,'UTF-8').'"/>'; return $out.'</command_result>';
    }
}
function state($id,$playing=true,$alice='IDLE') { return array('state'=>array('playing'=>$playing,'volume'=>0.6,'aliceState'=>$alice,'playerState'=>array('id'=>$id,'type'=>'Track','title'=>'Real title','subtitle'=>'Artist','duration'=>180,'progress'=>0))); }
function ackMute($b){if($b->lastVolumeSent===0.0 && $b->muted && (float)dub_get($b->state,'volume',1)>0.01){$m=array('state'=>$b->state,'extra'=>dub_get($b->state,'_extra',array()));$m['state']['volume']=0.0;$b->update($m);}}
function step($b) { ackMute($b);$b->lastCheck=0; $b->tick(); }
class AllFormatTestDune extends DubDune { function musicCandidates() { return array('flac-mp4','aac-mp4','mp3'); } }

$probe=array('code'=>'DUNE_READY','product'=>'tv188b','firmware'=>'261101_0347_r25');
$d=new DubDune($dir.'/tmp',$base.'/plugin');$h=new NativeAdapter();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
$jobs=new PreparedJobs($dir.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;$music=new MusicAdapter();$music->codec='flac-mp4';$vol=array();
$b=new DubBridge($d,$music,function($p)use(&$vol){$vol[]=$p;},$dir.'/data',$dir.'/tmp','midi');
$initial=state('100');$initial['state']['playerState']['progress']=232;$initial['state']['playerState']['duration']=300;
$b->update($initial);$b->connect();ackMute($b);$job=$b->loadingJob;
check($job!=='' && !$h->launches && $vol && $b->muted,'initial preparation follows acknowledged Station mute');
check($music->requested===array('flac','flac-mp4'),'native FLAC requested before FLAC-in-MP4');
$jobs->ready($job);step($b);check($h->launches===1 && $b->pending && $d->queue['ext']==='bin','stream starts in mixed-format Hi-Fi queue');
$lease=dub_read($dir.'/tmp/lease-'.$b->generation.'.json');
check(!empty($lease['music_plan']) && empty($lease['file']) && $lease['codec']==='flac','lease contains stream mapping without complete audio file');
check(!glob($dir.'/tmp/cache-*'),'no complete-file music cache is created');
step($b);check($b->pending && $b->muted,'initial offset needs a moving decoder clock');
$seeks=0;foreach($h->commands as$c)if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;
check($seeks===0 && $b->handoffPhase==='startup' && $b->handoffTarget>=232 && $b->handoffTarget<=235,'first streamed song opens at Station offset without a later seek');
$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);check(!$b->pending && $b->muted && $b->handoffResult==='startup_confirmed','offset progression completes first synchronization');
$first=$b->generation;$b->update(state('101'));$jobs->ready($b->loadingJob);step($b);
check($h->launches===1 && $h->nexts===1,'manual next remains in original Hi-Fi session');
step($b);$h->s['playback_position']='1';step($b);check(!$b->pending && !is_file($dir.'/tmp/lease-'.$first.'.json'),'replacement progression releases previous lease');
$h->s['playback_position']='179';$before=$h->nexts;$b->sourceTiming=array('id'=>'101','progress'=>179,'duration'=>180,'at'=>microtime(true),'playing'=>true);$b->update(state('102'));$jobs->ready($b->loadingJob);step($b);
check($h->nexts===$before && $b->tailWaiting && !$b->pending,'natural EOF is not forced with another NEXT');
$h->openIndex($d->queueIndex+1);step($b);step($b);$h->s['playback_position']='1';step($b);check(!$b->pending && $h->nexts===$before,'natural next confirms without double skip');
$b->update(state('102',true,'SPEAKING'));check(!$b->muted,'Alice voice remains audible');$b->update(state('102'));check($b->muted,'music is muted on Station when Alice becomes idle');
$b->disconnect();check(!$b->enabled && dub_get(end($vol),'volume')===0.6,'disconnect restores Station volume');
// Preserve the original real protobuf radio extraction path.
function hifiPb($tag,$s) {$raw=chr(($tag<<3)|2);$n=strlen($s);while($n>=128){$raw.=chr(128|($n&127));$n>>=7;}return $raw.chr($n).$s;}
$radioItem=base64_encode(hifiPb(7,hifiPb(1,'https://radio.invalid/live.m3u8')));
$radioApp=base64_encode(hifiPb(6,hifiPb(3,hifiPb(7,json_encode(array('scenario_meta'=>array('queue_item'=>$radioItem)))))));
$radio=array('state'=>array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('id'=>'fm-1','type'=>'FmRadio','title'=>'Radio','progress'=>0)),'extra'=>array('appState'=>$radioApp));
$b->update($radio);$b->update($radio);$b->connect();ackMute($b);$jobs->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);
check($b->candidates===array('mp3'),'radio retains the stable single-attempt preparation policy');
check(!$d->hifi && $d->nativeQueue && $b->enabled && !$b->pending && $b->format==='m3u8','radio uses ordinary-player HLS playlist');
$radioGeneration=$b->generation;$radioLease=dub_read($dir.'/tmp/lease-'.$radioGeneration.'.json');check(empty($radioLease['music_plan']) && !empty($radioLease['cover_tag']),'radio does not enter music streaming module');
$h->s['playback_url']=str_replace($radioGeneration.'.m3u8',$radioGeneration.'-'.str_repeat('b',16).'.aac',$h->s['playback_url']);step($b);
check($b->enabled && $d->owns($h->s,$b->caption),'radio child segment ownership unchanged');
$h->s['playback_url']='smb://movie.invalid/movie.mkv';$h->s['is_video']='1';$before=count($h->commands);step($b);$stops=0;
foreach(array_slice($h->commands,$before)as$c)if($c['cmd']==='playback_action' && $c['action']==='stop')$stops++;
check(!$b->enabled && !$stops,'foreign movie never receives STOP');
echo 'TOTAL '.$checks." progressive Hi-Fi checks passed\n";
