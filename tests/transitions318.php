<?php
require dirname(__FILE__).'/fixtures318.php';
list($b,$d,$h,$j,$v)=start318('switch-music');
$radio=radio318('switch-radio','https://radio.invalid/live.m3u8?ticket=fresh');$b->update($radio);
check($b->stage==='switching' && !$b->nativeSeen,'music to radio uses an intentional engine switch');
$h->s=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');tick318($b);
check($b->enabled && !$d->hifi && $b->stage==='radio_source_waiting','blank stopped OSD is accepted as idle before fresh radio request');
$h->s=array('protocol_version'=>'6','player_state'=>'navigator');$b->update($radio);$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check($b->enabled && !$b->pending && $b->trackType==='FmRadio' && !$d->hifi,'music to ordinary HLS radio confirms');
$music=state('return-music');$music['state']['playerState']['progress']=70;$b->update($music);tick318($b);
check($b->enabled && $d->hifi && $b->loadingJob!=='','radio to music prepares the new Hi-Fi queue');
$j->ready($b->loadingJob);tick318($b);$starts=array();foreach($h->commands as$c)if($c['cmd']==='start_playlist_playback')$starts[]=$c;
check(count($starts)===2 && (int)$starts[1]['position']>=72,'return from radio uses a new initial offset plus two seconds');
tick318($b);$h->s['playback_position']=(string)($b->handoffTarget+1);tick318($b);
check($b->enabled && !$b->pending && $b->savedVolume===0.6 && $b->muted,'both engine switches retain original restore volume');
$seeks=0;foreach($h->commands as$c)if($c['cmd']==='set_playback_state' && isset($c['position']))$seeks++;
check($seeks===0,'neither initial music launch nor return from radio performs a late seek');$b->disconnect();
check(dub_get(end($v->sent),'volume')===0.6,'final disconnect restores the original Station volume');
echo 'TOTAL '.$checks." engine transition 3.1.8 checks passed\n";
