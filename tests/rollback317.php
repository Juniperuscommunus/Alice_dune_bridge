<?php
require dirname(__FILE__).'/persistent_hifi.php';$before317=$checks;
// Station sends keepalive frames during these scenarios. Keep its snapshot
// fresh so slow filesystem operations cannot turn a zero-offset close test
// into the separate aged-position synchronization scenario in startup307.
function step317($b){$b->stateTs=microtime(true);step($b);}
function fixture317($name,$radio=false,$confirm=true) {
    global $dir,$base,$probe,$radioApp;
    $work=$dir.'/rollback-'.$name;dub_dir($work.'/tmp');dub_dir($work.'/data');
    $d=new DubDune($work.'/tmp',$base.'/plugin');$h=new NativeAdapter();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
    $j=new PreparedJobs($work.'/tmp',$base.'/plugin');$d->audioJobs=$j;$v=new stdClass();$v->sent=array();
    $b=new DubBridge($d,new MusicAdapter(),function($p)use($v){$v->sent[]=$p;},$work.'/data',$work.'/tmp','midi');
    $m=$radio?array('state'=>array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-'.$name,'type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp)):state('music-'.$name);
    $b->update($m);$b->connect();
    if($confirm){$j->ready($b->loadingJob);step317($b);step317($b);$h->s['playback_position']='1';step317($b);check($b->enabled && !$b->pending && $b->nativeSeen,'confirmed playback arms close observer');}
    return array($b,$d,$h,$j,$v);
}
foreach(array(false,true) as $radio) {
    list($b,$d,$h,$j,$v)=fixture317($radio?'close-radio':'close-music',$radio);
    $b->connect();check($b->nativeSeen,'repeated connect cannot disarm close observer');
    $h->s['playback_state']='paused';step317($b);check($b->enabled && !$b->playerExitAt,'pause never closes bridge');
    $h->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0');step317($b);check($b->enabled && !$b->playerExitAt,'blank next-track URL never counts as close');
    $h->s=array('protocol_version'=>'6','player_state'=>'navigator');step317($b);check($b->enabled && $b->playerExitAt>0,'close waits for stable navigator');
    $b->playerExitAt=microtime(true)-2;step317($b);
    check(!$b->enabled && $b->error==='player_closed' && dub_get(end($v->sent),'volume')===0.6,'close disconnects and restores saved Station volume');
}
list($b,$d,$h,$j,$v)=fixture317('initial-navigator',false,false);
step317($b);$b->playerExitAt=microtime(true)-2;step317($b);check($b->enabled && !$b->nativeSeen && $b->loadingJob!=='','initial preparation in navigator is allowed');$b->disconnect();
list($b,$d,$h,$j,$v)=fixture317('close-preparing');$b->update(state('replacement'));$job=$b->loadingJob;$launches=$h->launches;
$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step317($b);$j->ready($job);$b->playerExitAt=microtime(true)-2;step317($b);
check(!$b->enabled && $h->launches===$launches && !is_file($d->tmp.'/audio-job-'.$job.'.json'),'close cancels even a ready preparation without relaunch');
list($b,$d,$h,$j,$v)=fixture317('concurrent-source');$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step317($b);$launches=$h->launches;$b->update(state('new-source'));
check($b->loadingJob==='' && $h->launches===$launches,'new source during close grace cannot reopen Dune');$b->playerExitAt=microtime(true)-2;step317($b);check(!$b->enabled,'concurrent source does not cancel close');
list($b,$d,$h,$j,$v)=fixture317('switch-to-radio');global $radioApp;
$r=array('state'=>array('playing'=>true,'volume'=>0,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-switch','type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp));
$b->update($r);check($b->stage==='switching' && !$b->nativeSeen,'intentional engine switch disarms observer');step317($b);check($b->enabled && $b->loadingJob!=='','music-to-radio switch can prepare in navigator');
$j->ready($b->loadingJob);step317($b);step317($b);$h->s['playback_position']='1';step317($b);check($b->enabled && !$b->pending && !$d->hifi,'ordinary HLS radio starts after Hi-Fi without close regression');
$b->update(state('return-music'));step317($b);check($b->enabled && $d->hifi && $b->loadingJob!=='','radio-to-music selects Hi-Fi and remains connected');
$j->ready($b->loadingJob);step317($b);step317($b);$h->s['playback_position']='1';step317($b);
check(!$b->pending && $b->enabled && $b->nativeSeen,'return music completes with original 3.07 launch');
$newStarts=0;foreach($h->commands as $c)if($c['cmd']==='start_playlist_playback')$newStarts++;
check($newStarts===0,'no experimental startup-position launch command is issued');
echo 'TOTAL '.($checks-$before317)." rollback/close checks passed\n";
