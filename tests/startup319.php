<?php
require dirname(__FILE__).'/fixtures318.php';
putenv('FS_PREFIX='.$dir.'/system');dub_dir($dir.'/system/tmp');
list($b,$d,$h,$j,$v)=fixture318('next');$b->startupNextNeeded=true;
$s=state('old-song');$s['state']['playerState']['progress']=80;$b->update($s);$b->connect();
check($b->stage==='waiting_next' && $b->loadingJob==='' && !$h->launches,'already playing song is not opened or sought');
check(count($v->sent)===1 && $v->sent[0]['command']==='next','one Station NEXT is sent');
$b->connect();$b->update($s);tick318($b);check(count($v->sent)===1 && $b->stage==='waiting_next','duplicate connect and old state cannot send NEXT twice');
$b->update(state('new-song',false));check($b->loadingJob==='','paused replacement does not launch');
$b->update(state('new-song'));check($b->loadingJob!=='' && $b->startupNextId===null,'new playing ID starts preparation');
$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check(!$b->pending && $b->enabled && $b->muted,'next song confirms and mutes Station');
$seeks=0;$offsets=0;foreach($h->commands as$c){if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;if($c['cmd']==='start_playlist_playback')$offsets++;}
check(!$seeks && !$offsets && $h->launches===1,'first track uses normal launcher with no offset command');
check(array_search('mute',$v->rows,true)<array_search('cover',$v->rows,true),'mute precedes cover');
$b->disconnect();check(dub_get(end($v->sent),'volume')===0.6,'disconnect restores volume');
list($b,$d,$h,$j,$v)=fixture318('timeout');$b->startupNextNeeded=true;$b->update(state('same'));$b->connect();$b->startupNextUntil=microtime(true)-1;tick318($b);
check(!$b->enabled && $b->failure==='STATION_NEXT_TIMEOUT' && !$h->launches,'missing new ID times out without looping or player launch');
$n=0;foreach($v->sent as$c)if($c['command']==='next')$n++;check($n===1,'timeout cannot skip multiple songs');
list($b,$d,$h,$j,$v)=fixture318('waiting');$b->startupNextNeeded=true;$b->update(array('state'=>array('playing'=>false,'volume'=>0.6)));$b->connect();
check($b->stage==='waiting' && !$v->sent,'idle Station waits without NEXT');$b->update(state('first-arrives'));check($b->stage==='waiting_next' && $v->sent[0]['command']==='next','first music after idle also gets one NEXT');$b->disconnect();
// Reuse existing real queue/tail assertions for this unchanged contract.
list($b,$d,$h,$j,$v)=start318('tail');$first=$b->generation;$h->s['playback_position']='175';$h->s['playback_duration']='180';
$b->sourceTiming=array('id'=>'tail','progress'=>179,'duration'=>180,'at'=>microtime(true),'playing'=>true);$b->update(state('next-tail'));$j->ready($b->loadingJob);tick318($b);
check($b->tailWaiting && $h->nexts===0 && is_file($d->tmp.'/lease-'.$first.'.json'),'source EOF preserves native tail');
$h->openIndex($d->queueIndex+1);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check(!$b->pending && $b->enabled && $h->launches===1 && $h->nexts===0,'natural replacement keeps one open player');
$stops=0;foreach($h->commands as$c)if($c['cmd']==='playback_action' && $c['action']==='stop')$stops++;check($stops===0,'no STOP at first EOF');$b->disconnect();
list($b,$d,$h,$j,$v)=start318('ahead');$h->s['playback_duration']='180';$h->s['playback_position']='179';tick318($b);$h->openIndex($d->queueIndex+1);$h->s['playback_state']='initializing';$h->s['playback_url']='';tick318($b);
check($b->enabled && $b->stage==='between_tracks','Dune EOF before Station keeps bridge alive');$b->disconnect();
list($b,$d,$h,$j,$v)=start318('close');$h->s=array('protocol_version'=>'6','player_state'=>'navigator');tick318($b);$b->playerExitAt=microtime(true)-2;tick318($b);
check(!$b->enabled && $b->error==='player_closed','deliberate player close disconnects');
echo 'TOTAL '.$checks." NEXT/start/EOF/mute checks passed\n";
