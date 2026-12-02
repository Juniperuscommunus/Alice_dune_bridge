<?php
require dirname(__FILE__).'/persistent_hifi.php';$before315=$checks;
function make315($name){
    global $dir,$base,$probe;$work=$dir.'/case315-'.$name;dub_dir($work);dub_dir($work.'/tmp');dub_dir($work.'/data');
    $d=new DubDune($work.'/tmp',$base.'/plugin');$h=new Native315();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
    $j=new PreparedJobs($work.'/tmp',$base.'/plugin');$d->audioJobs=$j;$m=new MusicAdapter();$m->codec='flac';$vol=new stdClass();$vol->sent=array();
    $b=new DubBridge($d,$m,function($v)use($vol){$vol->sent[]=$v;},$work.'/data',$work.'/tmp','midi');
    return array($b,$d,$h,$j,$vol);
}
class Native315 extends NativeAdapter {
    public $ignoreOffset=false,$delayedStop=false;
    function request($method,$url){
        parse_str(parse_url($url,PHP_URL_QUERY),$p);
        $out=parent::request($method,$url);
        if($p['cmd']==='start_playlist_playback' && $this->ignoreOffset)$this->s['playback_position']='0';
        if($p['cmd']==='playback_action' && dub_get($p,'action')==='stop' && $this->delayedStop)$this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'deinitializing','playback_url'=>'','is_video'=>'0');
        return $out;
    }
}
function playing315($name,$radio=false){
    global $radioApp;list($b,$d,$h,$j,$v)=make315($name);
    $m=$radio?array('state'=>array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-'.$name,'type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp)):state('music-'.$name);
    $b->update($m);$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']=(string)(($b->handoffTarget===null?0:$b->handoffTarget)+1);step($b);
    check($b->enabled && !$b->pending,'fixture confirms '.($radio?'radio':'music').' '.json_encode(array('stage'=>$b->stage,'error'=>$b->error,'failure'=>$b->failure,'target'=>$b->handoffTarget,'phase'=>$b->handoffPhase,'pending'=>$b->pending,'initial'=>$b->initialHandoff,'baseline'=>$b->progressStart,'snapshot'=>$h->s)));
    return array($b,$d,$h,$j,$v);
}
// First launch carries the current offset in the start command itself.
list($b,$d,$h,$j,$v)=make315('offset');$m=state('already-playing');$m['state']['playerState']['progress']=120;$m['state']['playerState']['duration']=300;
$b->update($m);$b->stateTs-=4;$oldTs=$b->stateTs;$b->connect();
check($b->stage==='muting' && !$h->launches && $b->loadingJob==='','no Dune output before mute acknowledgement');
check($b->stateTs===$oldTs,'connect retains snapshot age');
ackMute($b);$j->ready($b->loadingJob);$b->stateTs-=3;step($b);
$starts=array();$seeks=0;foreach($h->commands as $c){if($c['cmd']==='start_playlist_playback')$starts[]=$c;if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;}
check(count($starts)===1 && (int)$starts[0]['position']>=123 && (int)$starts[0]['position']<=126 && $seeks===0,'startup command includes aged Station offset and issues no seek');
$q=dub_read($d->tmp.'/queue-'.$d->queue['id'].'.json');check(!empty($q['hifi']),'initial-position playlist still selects Hi-Fi engine');
step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);check(!$b->pending && $b->handoffResult==='startup_confirmed','initial offset confirmed by moving native clock');$b->disconnect();
// A firmware ignoring position fails explicitly; no from-zero seek fallback.
list($b,$d,$h,$j,$v)=make315('ignored-offset');$h->ignoreOffset=true;$m=state('offset-ignored');$m['state']['playerState']['progress']=80;$b->update($m);$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);
check($b->pending && $b->enabled,'ignored offset is not accepted as synchronized music');$b->handoffStarted=microtime(true)-36;step($b);
check(!$b->enabled && $b->failure==='DUNE_SYNC_TIMEOUT' && dub_get(end($v->sent),'volume')===0.6,'ignored offset times out and restores Station volume');
$seeks=0;foreach($h->commands as $c)if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;check($seeks===0,'failed offset never triggers a later synchronization seek');
// Radio -> music: user/voice can restore volume while the engine is stopping.
list($b,$d,$h,$j,$v)=playing315('radio-to-music',true);$h->delayedStop=true;$m=state('return-music',true,'SPEAKING');$m['state']['playerState']['progress']=70;$b->update($m);
check($b->stage==='switching' && !$b->pending,'radio-to-music enters explicit engine switch');$b->playerExitAt=microtime(true)-3;step($b);
check($b->enabled && $b->stage==='switching','intentional engine stop is not mistaken for user close');
$m['state']['aliceState']='IDLE';$m['state']['volume']=0.6;$b->update($m);$h->s=array('protocol_version'=>'6','player_state'=>'black_screen');$h->delayedStop=false;
$b->lastCheck=0;$b->tick();check($b->enabled && $d->hifi && $b->loadingJob==='' && $b->stage==='muting','return music waits for renewed Station mute acknowledgement');
check($b->savedVolume===0.6 && dub_get(end($v->sent),'volume')===0.0,'original volume survives engine switch and mute is reasserted');
ackMute($b);check($b->loadingJob!=='','mute acknowledgement resumes preparation');$j->ready($b->loadingJob);step($b);
check($b->pending && $b->handoffTarget>=70 && $b->muted,'return music launches at current offset while Station is muted');
// Simulate GUI spending two seconds in black-screen during the new launch.
$target=$b->handoffTarget;$saved=$h->s;$h->s=array('protocol_version'=>'6','player_state'=>'black_screen');$b->playerExitAt=microtime(true)-2;step($b);
check($b->enabled && $b->pending,'new engine opening is not falsely disconnected after 1.5 seconds');
$h->s=$saved;step($b);$h->s['playback_position']=(string)($target+1);step($b);check($b->enabled && !$b->pending && $b->muted && $b->savedVolume===0.6,'radio-to-music completes with retained mute and original restore volume');
// Reassert mute from status ticks even if no subsequent Station update arrives.
$b->state['volume']=0.6;$b->muted=false;$b->lastVolumeAt=0;$b->lastCheck=0;$b->tick();check(dub_get(end($v->sent),'volume')===0.0,'tick repairs an unmuted idle Station without a new source event');
$b->disconnect();check(dub_get(end($v->sent),'volume')===0.6,'disconnect restores pre-bridge volume after engine switch');
// Music -> ordinary native HLS radio. No segmented radio transport is present.
list($b,$d,$h,$j,$v)=playing315('music-to-radio');$m=array('state'=>array('playing'=>true,'volume'=>0,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-return','type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp));$b->update($m);step($b);
check(!$d->hifi && $b->loadingJob!=='' && $b->enabled,'music-to-radio selects original ordinary player');$j->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);
$lease=dub_read($d->tmp.'/lease-'.$b->generation.'.json');check(!$b->pending && $b->format==='m3u8' && empty($lease['radio_buffer']) && empty($lease['radio_aac']),'radio uses continuous native HLS, never small M4A files');$b->disconnect();
// Closing either confirmed player disconnects, but PAUSE does not.
foreach(array(false,true) as $radio){
    list($b,$d,$h,$j,$v)=playing315($radio?'close-radio':'close-music',$radio);$h->s['playback_state']='paused';step($b);check($b->enabled && !$b->playerExitAt,'pause keeps bridge connected');
    $h->s=array('protocol_version'=>'6','player_state'=>'navigator');step($b);check($b->enabled && $b->playerExitAt>0,'close uses bounded debounce');$b->playerExitAt=microtime(true)-2;step($b);
    check(!$b->enabled && $b->error==='player_closed' && dub_get(end($v->sent),'volume')===0.6,'player close disconnects and restores Station');
}
list($b,$d,$h,$j,$v)=playing315('close-preparing');$b->update(state('replacement'));$job=$b->loadingJob;$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step($b);$b->playerExitAt=microtime(true)-2;step($b);
check(!$b->enabled && !is_file($d->tmp.'/audio-job-'.$job.'.json'),'close during preparation cancels job instead of reopening playback');
list($b,$d,$h,$j,$v)=make315('mute-timeout');$b->update(state('unmuted'));$b->connect();$b->muteDeadline=microtime(true)-1;$b->lastCheck=0;$b->tick();
check(!$b->enabled && !$h->launches && $b->failure==='STATION_MUTE_TIMEOUT','unacknowledged mute cannot start Dune');
echo 'TOTAL '.($checks-$before315)." release 3.1.5 transition checks passed\n";
