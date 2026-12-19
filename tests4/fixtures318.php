<?php
/* Test adapters only: real Bridge/Dune/cache-job logic, no account or hardware. */
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php'; require $base.'/plugin/lib/bridge.php';require $base.'/plugin/lib/media_bridge.php'; require $base.'/plugin/lib/wire.php';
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
    public $ignoreOffset=false,$timeoutStart=false;
    public $s=array('protocol_version'=>'6','player_state'=>'navigator'),$commands=array(),$launches=0,$nexts=0,$d;
    function openIndex($index) {
        $q=$this->d->queue; $this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$this->d->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$q['slots'][$index].'.'.$q['ext'],'playback_position'=>'0','playback_duration'=>'180','playback_is_buffering'=>'0','is_video'=>'0','audio_track.0.codec'=>'FLAC');
    }
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$p); $this->commands[]=$p;
        if($p['cmd']==='start_playlist_playback') {
            $this->launches++;$this->openIndex((int)$p['start_index']);
            if(!$this->ignoreOffset)$this->s['playback_position']=(string)$p['position'];
            if($this->timeoutStart)throw new DubHttpException(0,28);
        }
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
function step($b) { $b->lastCheck=0; $b->tick(); }
class AllFormatTestDune extends DubRadioDune { function musicCandidates() { return array('flac-mp4','aac-mp4','mp3'); } }

$probe=array('code'=>'DUNE_READY','product'=>'tv188b','firmware'=>'261101_0347_r25');

function pb318($tag,$s){$raw=chr(($tag<<3)|2);$n=strlen($s);while($n>=128){$raw.=chr(128|($n&127));$n>>=7;}return $raw.chr($n).$s;}
function radio318($id,$url){$item=base64_encode(pb318(7,pb318(1,$url)));$app=base64_encode(pb318(6,pb318(3,pb318(7,json_encode(array('scenario_meta'=>array('queue_item'=>$item)))))));
return array('state'=>array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('id'=>$id,'type'=>'FmRadio','title'=>'Fixture radio')),'extra'=>array('appState'=>$app));}
class TestDune318 extends DubRadioDune {
    public $events;
    function confirmArtwork($g,$s){$this->events->rows[]='cover';return parent::confirmArtwork($g,$s);}
}
function fixture318($name){global $dir,$base,$probe;$w=$dir.'/case-'.$name;dub_dir($w.'/tmp');dub_dir($w.'/data');
$events=new stdClass();$events->rows=array();$events->sent=array();$d=new TestDune318($w.'/tmp',$base.'/plugin');$d->events=$events;$d->configureHifi($probe);
$h=new NativeAdapter();$h->d=$d;$d->http=$h;$jobs=new PreparedJobs($w.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;$m=new MusicAdapter();
$b=new DubRadioBridge($d,$m,function($v)use($events){$events->sent[]=$v;if(dub_get($v,'command')==='setVolume' && dub_get($v,'volume')===0.0)$events->rows[]='mute';},$w.'/data',$w.'/tmp','midi');
// Historical transition fixtures begin AFTER the initial Station NEXT handoff.
$b->startupNextNeeded=false;return array($b,$d,$h,$jobs,$events);}
function tick318($b){$b->stateTs=microtime(true);$b->lastCheck=0;$b->tick();}
function connect319($b){
    $snapshot=$b->state;$p=dub_get($snapshot,'playerState',array());
    if(dub_get($snapshot,'playing',false) && dub_get($p,'type')==='Track'){
        // Emulate the Station selecting the requested fixture song in response to NEXT.
        $b->state['playerState']['id']='before-'.(string)$p['id'];$b->connect();$b->update(array('state'=>$snapshot));
    }else $b->connect();
}
function start318($name,$pos=0){list($b,$d,$h,$j,$v)=fixture318($name);$s=state($name);$s['state']['playerState']['progress']=$pos;$b->update($s);connect319($b);$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);check($b->enabled && !$b->pending && $b->stage==='playing','fixture music confirms');return array($b,$d,$h,$j,$v);}
