<?php
require dirname(__FILE__).'/fixtures318.php';
foreach(array('blank-osd','blank-file','retained-url','navigator') as $case){
    list($b,$d,$h,$j,$v)=start318('stop-'.$case);
    if($case==='navigator')$h->s=array('protocol_version'=>'6','player_state'=>'navigator');
    elseif($case==='retained-url')$h->s['playback_state']='stopped';
    else $h->s=array('protocol_version'=>'6','player_state'=>$case==='blank-osd'?'osd_screen':'file_playback','playback_state'=>'stopped','playback_url'=>'','is_video'=>'0');
    tick318($b);check($b->enabled && $b->playerExitAt>0,'stop arms observer '.$case);
    $b->playerExitAt=microtime(true)-6;tick318($b);
    check(!$b->enabled && $b->error==='player_closed','persistent stop closes bridge '.$case);
}
list($b,$d,$h,$j,$v)=start318('pause');$h->s['playback_state']='paused';tick318($b);check($b->enabled && !$b->playerExitAt,'pause keeps bridge');$b->disconnect();
list($b,$d,$h,$j,$v)=start318('transient');$h->s['playback_position']='179';tick318($b);$old=$h->s;
$h->s=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'');tick318($b);check($b->enabled,'transient EOF stays connected');
$h->s=$old;tick318($b);check($b->enabled && !$b->playerExitAt,'return to playback clears exit timer');$b->disconnect();
// Many natural transitions with a slow native tail: bound drift without SEEK,
// STOP, player relaunch, or an extra Station NEXT on every song.
list($b,$d,$h,$j,$v)=start318('long-0');
for($i=1;$i<=40;$i++){
    $oldId='long-'.($i-1);$id='long-'.$i;
    $h->s['playback_position']='165';$h->s['playback_duration']='180';
    $b->sourceTiming=array('id'=>$oldId,'progress'=>179,'duration'=>180,'at'=>microtime(true),'playing'=>true);
    $b->update(state($id));check($b->loadingJob!=='' && $b->audibleTrackId===$oldId,'audible identity retained during preparation');
    $j->ready($b->loadingJob);tick318($b);
    check($b->pending && $b->transitionMode==='catch_up','large drift is recovered rather than waiting');
    tick318($b);$h->s['playback_position']='1';tick318($b);
    check($b->enabled && !$b->pending && $b->audibleTrackId===$id,'catch-up track confirms');
}
check($h->launches===1 && $h->nexts===40,'catch-up uses existing native queue');
foreach($h->commands as$c)check(!($c['cmd']==='set_playback_state' && isset($c['position'])) && !($c['cmd']==='playback_action' && $c['action']==='stop'),'no seek or stop during recovery');
$b->disconnect();
list($b,$d,$h,$j,$v)=start318('overlap');$h->s['playback_position']='175';
$b->sourceTiming=array('id'=>'overlap','progress'=>179,'duration'=>180,'at'=>microtime(true),'playing'=>true);
$b->update(state('pending-b'));$obsolete=$b->loadingJob;$b->update(state('latest-c'));
check($b->transitionMode==='catch_up' && $b->loadingJob!==$obsolete && $b->audibleTrackId==='overlap','second source change replaces obsolete preparation without confusing audible ID');
$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check($b->enabled && $b->audibleTrackId==='latest-c','obsolete pending song does not close bridge');$b->disconnect();
echo 'TOTAL '.$checks." stop/drift regression checks passed\n";
