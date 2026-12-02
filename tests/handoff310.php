<?php
require dirname(__FILE__).'/persistent_hifi.php';$beforeChecks=$checks;
$dir.='/handoff310';dub_dir($dir);dub_dir($dir.'/data');dub_dir($dir.'/tmp');
class Native310 extends NativeAdapter {
    public $ignoreSeek=false;
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$p);
        if($this->ignoreSeek && dub_get($p,'cmd')==='set_playback_state' && isset($p['position'])) {
            $this->commands[]=$p;return '<command_result><param name="command_status" value="ok"/></command_result>';
        }return parent::request($method,$url);
    }
}
function make310($suffix) {
    global $dir,$base,$probe;$work=$dir.'/'.$suffix;dub_dir($work);dub_dir($work.'/tmp');dub_dir($work.'/data');
    $d=new LegacyTestDune($work.'/tmp',$base.'/plugin');$h=new Native310();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
    $jobs=new PreparedJobs($work.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;$music=new MusicAdapter();$music->codec='flac';$vol=new stdClass();$vol->sent=array();
    $b=new DubBridge($d,$music,function($p)use($vol){$vol->sent[]=$p;},$work.'/data',$work.'/tmp','midi');
    return array($b,$d,$h,$jobs,$vol);
}
function source310($id,$pos,$volume=0.6) {$m=state($id);$m['state']['playerState']['duration']=300;$m['state']['playerState']['progress']=$pos;$m['state']['volume']=$volume;return $m;}
function finish310($b,$h) {
    for($i=0;$i<8 && $b->pending;$i++){
        if(dub_get($h->s,'playback_state')==='playing')$h->s['playback_position']=(string)((float)dub_get($h->s,'playback_position',0)+1);
        step($b);
    }
}
list($b,$d,$h,$jobs,$vol)=make310('already-playing');
$b->update(source310('active',120));$b->stateTs-=4;$oldTs=$b->stateTs;$b->connect();
check($b->enabled && $b->stage==='muting' && $b->loadingJob==='' && !$h->launches,'already-playing connect first requests Station mute, without opening Dune');
check($b->stateTs===$oldTs,'connect preserves the age of a cached Station snapshot');
check(count($vol->sent)===1 && $vol->sent[0]['volume']===0.0,'initial mute sent once before any audio preparation');
$b->update(source310('active',124,0.0));check($b->loadingJob!=='','mute acknowledgement starts the already-playing song without requiring a track-change event');
$jobs->ready($b->loadingJob);step($b);check($h->launches===1 && $b->pending,'prepared current track starts one native session');
finish310($b,$h);check(!$b->pending && $b->handoffResult==='confirmed' && $b->handoffTarget>=124,'first song confirms actual seek, resume and advancing synchronized clock');
check($b->muted && $b->savedVolume===0.6,'handoff retains original volume for disconnect');

// Music -> AAC radio -> music stays in the same native Hi-Fi session.
$radio=array('state'=>array('playing'=>true,'volume'=>0,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio310','type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp));
$launches=$h->launches;$before=count($h->commands);$b->update($radio);$jobs->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);
$lease=dub_read($d->tmp.'/lease-'.$b->generation.'.json');
check($d->hifi && !empty($lease['radio_aac']) && $h->launches===$launches && $b->enabled,'music to radio uses AAC lease in the same Hi-Fi session');
$b->update(source310('return-music',80,0));$jobs->ready($b->loadingJob);step($b);finish310($b,$h);
check(!$b->pending && $d->hifi && $h->launches===$launches && $b->handoffResult==='confirmed','radio to music also stays in the same Hi-Fi session and synchronizes its clock');
$stops=0;foreach(array_slice($h->commands,$before) as $c)if($c['cmd']==='playback_action' && $c['action']==='stop')$stops++;
check($stops===0,'format transitions issue no STOP and no engine relaunch');$b->disconnect();

list($b,$d,$h,$jobs,$vol)=make310('changed-during-prepare');$b->update(source310('old',40));$b->connect();ackMute($b);$oldJob=$b->loadingJob;
$b->voiceDuringWait(source310('new',5,0));step($b);step($b);
check($b->trackId==='new' && $b->loadingJob!=='' && $b->loadingJob!==$oldJob && !$h->launches,'track changed inside HTTP wait is reselected without another Station frame or a stale launch');
$b->disconnect();

list($b,$d,$h,$jobs,$vol)=make310('seek-not-applied');$h->ignoreSeek=true;$b->update(source310('unseekable',100));$b->connect();ackMute($b);$jobs->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);
check($b->pending && $b->handoffResult==='requested','seek command ACK alone never completes handoff');
for($i=0;$i<10 && $b->enabled;$i++){$b->handoffAt=microtime(true)-11;$h->s['playback_position']=(string)((float)dub_get($h->s,'playback_position',0)+1);step($b);}
check(!$b->enabled && $b->failure==='DUNE_SYNC_TIMEOUT' && $b->stage==='failed','unapplied seek fails explicitly instead of accepting unsynchronized music');
check(dub_get(end($vol->sent),'volume')===0.6,'failed initial handoff restores Station volume');
list($b,$d,$h,$jobs,$vol)=make310('mute-not-acknowledged');$b->update(source310('active-unmuted',50));$b->connect();
$b->muteDeadline=microtime(true)-1;$b->lastCheck=0;$b->tick();
check(!$b->enabled && !$h->launches && $b->failure==='STATION_MUTE_TIMEOUT','unacknowledged mute cannot produce simultaneous Station and Dune playback');
check(dub_get(end($vol->sent),'volume')===0.6,'mute timeout restores the original Station volume');
list($b,$d,$h,$jobs,$vol)=make310('radio-stream-failed');$b->update($radio);$b->state['volume']=0.6;$b->connect();ackMute($b);$jobs->ready($b->loadingJob);step($b);
dub_write($d->tmp.'/stream-'.$b->generation.'.json',array('code'=>'network','http'=>502));step($b);
check(!$b->enabled && $b->failure==='STREAM_NETWORK' && dub_get(end($vol->sent),'volume')===0.6,'AAC relay failure restores the Station without selecting another decoder');
echo 'TOTAL '.($checks-$beforeChecks)." handoff and single-player checks passed\n";
