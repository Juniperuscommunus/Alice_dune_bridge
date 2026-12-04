<?php
require dirname(__FILE__).'/fixtures318.php';
function paused320($id,$url){$m=radio318($id,$url);$m['state']['playing']=false;$m['state']['playerState']['hasPlay']=false;$m['state']['playerState']['hasPause']=false;return $m;}
$url='https://radio.invalid/live.m3u8?ticket=fixture';
list($b,$d,$h,$j,$v)=start318('music-before-radio');check($b->muted,'initial music mutes Station');
$b->update(paused320('radio-selected',$url));
check($b->playing===false && !$b->muted && !$b->muteArmed,'unready new radio pauses old song and releases Station mute');
check(dub_get(end($v->sent),'command')==='setVolume' && dub_get(end($v->sent),'volume')===0.6,'Station receives its original volume while radio is loading');
$before=count($v->sent);$b->update(paused320('radio-selected',$url));tick318($b);check(count($v->sent)===$before && !$b->muted,'repeated false frames do not mute or auto-play radio');
$ready=radio318('radio-selected',$url);$ready['state']['playerState']['hasPause']=true;$ready['state']['playerState']['hasPlay']=false;$b->update($ready);tick318($b);
check($b->loadingJob!=='' && !$d->hifi && !$b->muted,'confirmed Station play starts ordinary radio preparation');
$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
check($b->enabled && !$b->pending && $b->muted,'radio playback confirms before muting Station');
$lease=dub_read($d->tmp.'/lease-'.$b->generation.'.json');check(empty($lease['native_hls']),'radio slot keeps observable HLS requests for expired-source recovery');
check($b->deadline-$b->startupStartedAt>=44,'cold native HLS startup gets a bounded 45-second window');
$b->update(paused320('radio-selected',$url));check($b->playing===false && !$b->muted,'actual recorded STOP frame stays a pause and restores Station volume');
$n=$h->launches;$b->update(paused320('radio-selected',$url));tick318($b);check($h->launches===$n && !$b->playing,'repeated stopped frame never restarts radio');$b->disconnect();
list($b,$d,$h,$j,$v)=fixture318('cold-paused-radio');$b->update(paused320('stopped',$url));$b->connect();check($b->loadingJob==='' && !$h->launches && !$v->sent,'connecting to a stopped radio leaves it stopped');$b->disconnect();
list($b,$d,$h,$j,$v)=start318('music-pause');$b->update(state('music-pause',false));check($b->playing===false,'ordinary music pause still works');$b->disconnect();
echo 'TOTAL '.$checks." radio wait/stop/native HLS checks passed\n";
