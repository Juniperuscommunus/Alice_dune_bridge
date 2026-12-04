<?php
require dirname(__FILE__).'/fixtures318.php';$beforeChecks=$checks;
// Simulate only the Station state which an ordinary music command produces.
// There is no Smart Home adapter or scenario mutation in this path.
$tmp=$dir.'/wave-tmp';$data=$dir.'/wave-data';dub_dir($tmp);dub_dir($data);
$d=new DubDune($tmp,$base.'/plugin');$h=new NativeAdapter();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
$d->audioJobs=new PreparedJobs($tmp,$base.'/plugin');$music=new MusicAdapter();$music->codec='mp3';$volumes=array();
$bridge=new DubBridge($d,$music,function($v)use(&$volumes){$volumes[]=$v;},$data,$tmp,'midi');
$bridge->update(state('1000',false));$bridge->connect();
check($bridge->enabled && $bridge->stage==='waiting' && !$music->requested && !$h->launches && !$volumes,'connected idle bridge waits without requesting music or muting');
$bridge->update(state('2000'));
check($bridge->stage==='waiting_next' && dub_get(end($volumes),'command')==='next','first music event requests a single next song');
$bridge->update(state('2000-next'));
check($bridge->stage==='preparing' && $music->requested===array('flac','flac-mp4','mp3') && $bridge->loadingJob!=='','ordinary Station music event starts MP3 preparation without a scenario');
$d->audioJobs->ready($bridge->loadingJob);step($bridge);step($bridge);$h->s['playback_position']=(string)(($bridge->handoffTarget===null?0:$bridge->handoffTarget)+1);step($bridge);
check($bridge->enabled && $bridge->muted && !$bridge->pending && $h->launches===1,'ordinary command reaches confirmed Dune playback and then mutes Station');
$bridge->update(state('2001'));$d->audioJobs->ready($bridge->loadingJob);step($bridge);step($bridge);$h->s['playback_position']=(string)(($bridge->handoffTarget===null?0:$bridge->handoffTarget)+1);step($bridge);
check($bridge->enabled && $h->launches===1 && $d->queueIndex===1,'next selected track uses the same Hi-Fi session');
$bridge->disconnect();
check(!$bridge->enabled && $h->s['player_state']==='navigator' && dub_get(end($volumes),'volume')===0.6,'disconnect stops owned playback and requests original Station volume');
echo 'TOTAL '.($checks-$beforeChecks)." ordinary music command checks passed\n";
