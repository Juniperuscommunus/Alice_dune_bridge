<?php
require dirname(__FILE__).'/fixtures318.php';
putenv('FS_PREFIX='.$dir.'/system');dub_dir($dir.'/system/tmp');
list($b,$d,$h,$j,$v)=fixture318('offset');$s=state('already-playing');$s['state']['playerState']['progress']=50;$s['state']['playerState']['duration']=180;
$b->update($s);$b->stateTs-=3;$b->connect();$j->ready($b->loadingJob);step($b);
$starts=array();$seeks=0;foreach($h->commands as$c){if($c['cmd']==='start_playlist_playback')$starts[]=$c;if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;}
check(count($starts)===1 && (int)$starts[0]['position']>=55 && (int)$starts[0]['position']<=57,'start includes snapshot age and fixed +2 seconds');
check($seeks===0 && count($d->queue['slots'])===128 && $d->hifi,'one offset launch retains 128-slot Hi-Fi queue without seek');
tick318($b);$h->s['playback_position']=(string)($b->handoffTarget+1);tick318($b);
check(!$b->pending && $b->muted && $b->handoffResult==='startup_confirmed','moving playback confirms without corrective seek');
check(array_search('mute',$v->rows,true)!==false && array_search('mute',$v->rows,true)<array_search('cover',$v->rows,true),'Station mute is sent before cover publication');
$b->disconnect();check(dub_get(end($v->sent),'volume')===0.6,'disconnect restores original volume');
list($b,$d,$h,$j,$v)=fixture318('ignored');$h->ignoreOffset=true;$s=state('ignored');$s['state']['playerState']['progress']=80;$b->update($s);$b->connect();$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check(!$b->pending && $b->enabled && $b->handoffResult==='startup_offset_unverified','ignored offset is reported truthfully and cannot strand playback');
$seeks=0;foreach($h->commands as$c)if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;check($seeks===0,'ignored offset does not trigger a late seek');$b->disconnect();
list($b,$d,$h,$j,$v)=fixture318('lost-reply');$h->timeoutStart=true;$b->update(state('lost-reply'));$b->connect();$j->ready($b->loadingJob);tick318($b);
check($b->enabled && $b->pending && is_file($d->tmp.'/lease-'.$b->generation.'.json'),'lost start HTTP reply retains in-flight stream');
tick318($b);$h->s['playback_position']=(string)($b->handoffTarget+1);tick318($b);check(!$b->pending && $b->enabled,'native progression confirms a start after lost reply');$b->disconnect();
// Station reaches its end first: keep the current song, prepare the replacement.
list($b,$d,$h,$j,$v)=start318('tail');$first=$b->generation;$h->s['playback_position']='175';$h->s['playback_duration']='180';
$b->sourceTiming=array('id'=>'tail','progress'=>179,'duration'=>180,'at'=>microtime(true),'playing'=>true);$b->update(state('next-tail'));$j->ready($b->loadingJob);tick318($b);
check($b->tailWaiting && $h->nexts===0 && is_file($d->tmp.'/lease-'.$first.'.json'),'source EOF never truncates the native tail');
$h->openIndex($d->queueIndex+1);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check(!$b->pending && $b->enabled && $h->launches===1 && $h->nexts===0,'natural replacement uses the same open player without forced NEXT');
$stops=0;foreach($h->commands as$c)if($c['cmd']==='playback_action' && $c['action']==='stop')$stops++;check($stops===0,'no STOP at the end of the first song');$b->disconnect();
// Dune reaches EOF first: its next unresolved slot remains a bridge-owned wait.
list($b,$d,$h,$j,$v)=start318('ahead');$h->s['playback_duration']='180';$h->s['playback_position']='179';tick318($b);$h->openIndex($d->queueIndex+1);$h->s['playback_state']='initializing';$h->s['playback_url']='';tick318($b);
check($b->enabled && $b->stage==='between_tracks','native EOF ahead of Station keeps the bridge connected');$b->disconnect();
// A deliberately closed confirmed player still disconnects.
list($b,$d,$h,$j,$v)=start318('close');$h->s=array('protocol_version'=>'6','player_state'=>'navigator');tick318($b);$b->playerExitAt=microtime(true)-2;tick318($b);
check(!$b->enabled && $b->error==='player_closed','real close still disconnects');
echo 'TOTAL '.$checks." startup/EOF/mute 3.1.8 checks passed\n";
