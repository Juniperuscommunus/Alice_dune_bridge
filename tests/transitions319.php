<?php
require dirname(__FILE__).'/fixtures318.php';
list($b,$d,$h,$j,$v)=start318('switch-music');
$radio=radio318('switch-radio','https://radio.invalid/live.m3u8?ticket=current');$b->update($radio);
check($b->stage==='switching' && !$b->nativeSeen,'music to radio switches engines intentionally');
$h->s=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');tick318($b);
check($b->enabled && !$d->hifi && $b->loadingJob!=='' && $b->radioAwaitId==='','radio transition uses current source without another frame');
$h->s=array('protocol_version'=>'6','player_state'=>'navigator');$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check($b->enabled && !$b->pending && $b->trackType==='FmRadio','radio confirms');
$music=state('return-music');$music['state']['playerState']['progress']=70;$b->update($music);tick318($b);
check($b->enabled && $d->hifi && $b->stage==='waiting_next' && $b->loadingJob==='','return to music waits for NEXT rather than seeking current song');
$b->update(state('return-next'));$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check($b->enabled && !$b->pending && $b->savedVolume===0.6 && $b->muted,'engine switches retain restore volume');
$seeks=0;foreach($h->commands as$c)if($c['cmd']==='start_playlist_playback' || ($c['cmd']==='set_playback_state' && isset($c['position'])))$seeks++;
check($seeks===0,'initial and returning music never seek');$b->disconnect();check(dub_get(end($v->sent),'volume')===0.6,'disconnect restores volume');
echo 'TOTAL '.$checks." transitions checks passed\n";
