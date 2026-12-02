<?php
require dirname(__FILE__).'/persistent_hifi.php';$beforeChecks=$checks;
$dir.='/playback306';dub_dir($dir);dub_dir($dir.'/tmp');dub_dir($dir.'/data');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');
class Native306 extends NativeAdapter {
    function openIndex($index){parent::openIndex($index);$this->s['playback_duration']=$this->d->hifi?'261':'0';$this->s['audio_track.0.codec']=$this->d->hifi?'FLAC':'AAC';}
    function request($method,$url){parse_str(parse_url($url,PHP_URL_QUERY),$p);if(dub_get($p,'cmd')==='set_playback_state') {
        if(isset($p['position']))$this->s['playback_position']=(string)$p['position'];
        if(isset($p['speed']))$this->s['playback_state']=(int)$p['speed']===0?'paused':'playing';
    }return parent::request($method,$url);}
}
function music306($id,$progress=0,$alice='IDLE'){$m=state($id,true,$alice);$m['state']['playerState']['duration']=261;$m['state']['playerState']['progress']=$progress;return $m;}
function seeks306($h){$n=0;foreach($h->commands as $c)if($c['cmd']==='set_playback_state' && isset($c['position']))$n++;return $n;}
function finish306($b,$h){step($b);$h->s['playback_position']='1';step($b);}
function sourceEnd306($b,$h,$id){$progress=(float)dub_get(dub_get($b->state,'playerState',array()),'progress',0);$b->stateTs-=max(0,260-$progress);$h->s['playback_position']='253';$h->s['playback_duration']='261';$b->update(music306($id,260));}
$d=new DubDune($dir.'/tmp',$base.'/plugin');$h=new Native306();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
$jobs=new PreparedJobs($dir.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;$music=new MusicAdapter();$music->codec='flac';
$b=new DubBridge($d,$music,function($p){},$dir.'/data',$dir.'/tmp','midi');
$b->update(music306('first306',42));$b->connect();ackMute($b);$jobs->ready($b->loadingJob);step($b);finish306($b,$h);
check(seeks306($h)===1 && $b->handoffResult==='requested' && $b->handoffTarget>=42 && $b->handoffTarget<=46,'first music track synchronizes once to current Station position');
step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);check(!$b->pending && $b->handoffResult==='confirmed','first synchronization is acknowledged');
$first=$b->generation;$slot=$d->queueIndex;sourceEnd306($b,$h,'first306');$b->update(music306('second306'));$job=$b->loadingJob;$jobs->ready($job);$beforeNext=$h->nexts;step($b);
check($b->transitionMode==='natural_end' && $b->tailWaiting && !$b->pending && $b->loadingJob===$job,'ready next music waits privately for native EOF');
check($h->nexts===$beforeNext && $d->queueIndex===$slot && is_file($dir.'/tmp/lease-'.$first.'.json'),'eight-second native tail keeps current slot and lease without NEXT');
$h->s['playback_position']='258';step($b);check($h->nexts===$beforeNext && $b->tailWaiting,'tail progress cannot force early switch');
$pause=music306('second306');$pause['state']['playing']=false;$b->update($pause);step($b);
check($h->s['playback_state']==='paused' && $b->tailWaiting && $h->nexts===$beforeNext,'pause while waiting controls the still-playing native tail');
$b->update(music306('second306'));step($b);
check($h->s['playback_state']==='playing' && $b->tailWaiting && $h->nexts===$beforeNext,'resume while waiting continues the same tail without a skip');

// Native EOF requests the still-pending next slot. Ready metadata is then published.
$h->openIndex($d->queueIndex+1);step($b);check($b->pending && $b->loadingJob==='' && $h->nexts===$beforeNext,'native EOF publishes the prepared target without NEXT or relaunch');
finish306($b,$h);check(!$b->pending && seeks306($h)===1 && !is_file($dir.'/tmp/lease-'.$first.'.json'),'second music track confirms without a second synchronization');

// A user skip while the old tail is playing must replace the privately ready
// natural successor, with no extra queue slot and no brief unwanted successor.
sourceEnd306($b,$h,'second306');$b->update(music306('cancelled306'));$cancelled=$b->loadingJob;$jobs->ready($cancelled);step($b);$slot=$d->queueIndex;
check($b->tailWaiting,'second natural tail is waiting');
$b->update(music306('manual306'));
check($b->transitionMode==='manual_change' && !is_file($dir.'/tmp/audio-ready-'.$cancelled.'.json'),'manual skip cancels the ready natural successor');
$jobs->ready($b->loadingJob);step($b);
check($h->nexts===$beforeNext+1 && $d->queueIndex===$slot+1 && $h->launches===1,'manual skip uses the immediate next slot in the original session');
finish306($b,$h);check(seeks306($h)===1 && !$b->pending,'manual replacement does not repeat first-track synchronization');
sourceEnd306($b,$h,'manual306');$b->update(music306('voice306',0,'SPEAKING'));$jobs->ready($b->loadingJob);step($b);
check($b->transitionMode==='manual_change' && $h->nexts===$beforeNext+2,'near-end voice interaction keeps deliberate skip immediate');finish306($b,$h);
$b->disconnect();

function radio306($id,$title){$m=state($id);$m['state']['playerState']['type']='FmRadio';$m['state']['playerState']['title']=$title;
    $m['extra']=array('appState'=>base64_encode(hifiPb(6,hifiPb(3,hifiPb(7,json_encode(array('scenario_meta'=>array('queue_item'=>base64_encode(hifiPb(7,hifiPb(1,'https://radio.invalid/'.$id.'.m3u8')))))))))));return $m;}
$radio=radio306('fm-a306','Маруся ФМ');$b->update($radio);$b->connect();ackMute($b);$jobs->ready($b->loadingJob);$beforeRadioLaunch=$h->launches;step($b);finish306($b,$h);
check(!$d->hifi && $d->nativeQueue && $d->queue['ext']==='m3u8' && $h->launches===$beforeRadioLaunch+1,'radio opens one ordinary-player HLS playlist');
$commands=count($h->commands);$beforeRadioNext=$h->nexts;
foreach(array(array('fm-b306','Радио Дача'),array('fm-c306','Коммерсантъ FM')) as $station){$b->update(radio306($station[0],$station[1]));$jobs->ready($b->loadingJob);step($b);finish306($b,$h);check($b->enabled && !$b->pending && $d->owns($h->s,$b->caption),'radio target confirms in original queue');}
$stops=0;foreach(array_slice($h->commands,$commands) as $c)if($c['cmd']==='playback_action' && $c['action']==='stop')$stops++;
check($h->nexts===$beforeRadioNext+2 && $h->launches===$beforeRadioLaunch+1 && $stops===0,'two station changes issue NEXT without STOP or player relaunch');
$radio=radio306('fm-c306','Коммерсантъ FM');$radio['extra']['nowPlaying']=array('title'=>'Song','artist'=>'Artist');$b->update($radio);
check($h->nexts===$beforeRadioNext+2 && $h->launches===$beforeRadioLaunch+1,'same-station metadata updates never switch or relaunch audio');

// First MUSIC track after leaving radio must be synchronized too.
$beforeSeek=seeks306($h);$b->update(music306('from-radio306',55));step($b);
check($b->loadingJob!=='' && $b->initialHandoff && $d->hifi,'switch from radio arms first-music synchronization');
$jobs->ready($b->loadingJob);step($b);finish306($b,$h);
check(seeks306($h)===$beforeSeek+1 && $b->handoffTarget>=55 && $b->handoffTarget<=59,'first music after radio synchronizes once');
step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);check(!$b->pending && $b->handoffResult==='confirmed','music after radio waits for completed synchronization');
$b->disconnect();
echo 'TOTAL '.($checks-$beforeChecks)." playback 3.0.7 checks passed\n";
