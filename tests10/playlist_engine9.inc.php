<?php
// Native seek is now legal, including before the first confirmation.
list($b,$d,$j,$e)=fixture10('native-early-seek');
$b->update(snapshot10(1001,false));$b->connect();$b->update(snapshot10(1001,true));
$j->finish($b->candidate['job']);tick10($b,$e);$d->s['playback_position']=80;tick10($b,$e);
ck($b->confirmed && $b->enabled && $b->current['id']==='1001','native early seek still confirms playback');
ck($d->seeks===0 && $d->launches===1,'early seek never triggers controller seek or relaunch');$b->disconnect();
list($b,$d,$j,$e)=start10('native-seek-clock');$d->s['playback_position']=90;tick10($b,$e,4.2);
ck($b->enabled && abs($b->handoffTarget-100)<.01,'Station clock follows native seek with bounded preparation lead');
ck($d->seeks===0 && $d->launches===1,'Station clock adjustment does not seek or reopen Dune');
$b->update(snapshot10(1002,true,100,0));$d->s['playback_position']=91;tick10($b,$e);
ck($b->handoffResult==='station_clock_confirmed' && $b->enabled,'Station acknowledges new position');$b->disconnect();
// STOP close to EOF with a prepared successor must not wait a 45-second VOD grace.
list($b,$d,$j,$e)=start10('native-stop-at-eof');$d->s['playback_position']=179.5;
$b->update(snapshot10(1003,true));$j->finish($b->candidate['job']);tick10($b,$e);
$d->s=array('protocol_version'=>'6','player_state'=>'navigator');tick10($b,$e);tick10($b,$e,1.6);
ck(!$b->enabled && $b->error==='player_closed','native STOP near EOF closes bridge');
// Go through the actual controller commit twice: ownership may bypass the
// queuePending() helper when the new URL is already known.
list($b,$d,$j,$e)=start10('successive-blank-handoffs');
foreach(array(1003,1004)as$id){
 $d->s['playback_position']=170;$b->update(snapshot10($id,true));$j->finish($b->candidate['job']);tick10($b,$e);
 $d->s['playback_url']='';$d->s['playback_state']='initializing';tick10($b,$e);
 ck($b->enabled && $d->queueOpeningUntil>0,'each native blank handoff has a live budget');
 $d->nativeOpen($d->queueIndex);tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);
 ck($b->current['id']===(string)$id && $d->queueOpeningUntil===0,'actual playback confirmation rearms the next handoff');
}
$b->disconnect();
