<?php
require dirname(__FILE__).'/handoff310.php';$beforeCloseChecks=$checks;
function playingClose310($name){list($b,$d,$h,$jobs,$vol)=make310($name);$b->update(source310($name,40));$b->connect();ackMute($b);$jobs->ready($b->loadingJob);step($b);finish310($b,$h);check($b->enabled && !$b->pending,'close fixture starts confirmed music');return array($b,$d,$h,$jobs,$vol);}
list($b,$d,$h,$jobs,$vol)=playingClose310('close-playing');$launches=$h->launches;
$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step($b);check($b->enabled && $b->playerExitAt>0,'single navigator snapshot gets a bounded transition grace');
$b->playerExitAt=microtime(true)-2;step($b);
check(!$b->enabled && $b->stage==='idle' && $b->error==='player_closed','closing native player automatically disconnects the bridge');
check(dub_get(end($vol->sent),'volume')===0.6 && $h->launches===$launches,'close restores Station volume and never restarts Dune');
list($b,$d,$h,$jobs,$vol)=playingClose310('close-preparing');$b->update(source310('replacement-close',0,0));$job=$b->loadingJob;
check($job!=='','replacement is preparing when user closes player');$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step($b);$b->playerExitAt=microtime(true)-2;step($b);
check(!$b->enabled && !is_file($d->tmp.'/audio-job-'.$job.'.json'),'close cancels preparation instead of reopening the player later');
list($b,$d,$h,$jobs,$vol)=playingClose310('pause-not-close');$h->s['playback_state']='paused';step($b);check($b->enabled && !$b->playerExitAt,'pause keeps bridge connected');
$h->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0');step($b);
check($b->enabled && !$b->playerExitAt,'native gapless transition with blank metadata does not count as player close');
$h->s=array('protocol_version'=>'6','player_state'=>'navigator');step($b);$b->update(source310('after-close',0,0));
check($b->loadingJob==='' && $h->launches===1,'new Station track during close grace cannot relaunch the player');$b->playerExitAt=microtime(true)-2;step($b);
check(!$b->enabled,'close still disconnects after a concurrent Station track change');
echo 'TOTAL '.($checks-$beforeCloseChecks)." player-close checks passed\n";
