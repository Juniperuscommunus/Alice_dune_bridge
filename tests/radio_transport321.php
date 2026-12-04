<?php
require dirname(__FILE__).'/fixtures318.php';require_once $base.'/plugin/lib/stream_status.php';
$transportDir=str_replace('\\','/',$argv[1]).'/transport';dub_dir($transportDir);
$source='https://hls-02-europaplus.emgsound.ru/11/playlist.m3u8';$plain=str_replace('https://','http://',$source);
$playlist="#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=64000\nvariant.m3u8\n";
$calls=array();$fallback=function($url)use(&$calls,$playlist){$calls[]=$url;if(strpos($url,'https://')===0)throw new DubHttpException(0,28);return $playlist;};
$prepared=DubRadioTransport::prepare($source,$transportDir,'unused',$fallback);
check($prepared['url']===$plain && $prepared['radio_source_url']===$source && $prepared['radio_http_fallback'],'recorded HTTPS timeout and valid HTTP manifest choose working public transport');
check($calls===array($source,$plain),'HTTPS is attempted before fallback');
$newSource='https://hls-02-europaplus.emgsound.ru/12/playlist.m3u8';$calls=array();$new=DubRadioTransport::prepare($newSource,$transportDir,'unused',$fallback);
check($calls===array(str_replace('https://','http://',$newSource)) && $new['radio_source_url']===$newSource,'cache stores host transport health while a fresh source URL is still fetched');
$calls=array();$secure=function($url)use(&$calls,$playlist){$calls[]=$url;return $playlist;};
dub_dir($transportDir.'/secure');$same=DubRadioTransport::prepare($source,$transportDir.'/secure','unused',$secure);
check($same['url']===$source && !$same['radio_http_fallback'] && $calls===array($source),'working HTTPS remains HTTPS');
foreach(array($source.'?ticket=private',$source.'#fragment','https://user:password@hls-02-europaplus.emgsound.ru/11/playlist.m3u8','https://hls-02-europaplus.emgsound.ru:443/11/playlist.m3u8','https://unrelated.example/live.m3u8','https://hls-02-europaplus.emgsound.ru.attacker.example/live.m3u8')as$private){
 $calls=array();$kept=DubRadioTransport::prepare($private,$transportDir,'unused',$secure);check($kept['url']===$private && !$calls,'authorization, explicit ports and unrelated hosts never enter public HTTP fallback');
}
foreach(array(new DubHttpException(403,0),new DubHttpException(0,60))as$failure){
 $calls=array();$fetch=function($url)use(&$calls,$failure){$calls[]=$url;throw $failure;};$failed=false;
 try{DubRadioTransport::prepare($source,$transportDir.'/secure','unused',$fetch);}catch(Exception $e){$failed=$e===$failure;}
 check($failed && $calls===array($source),'access denial or certificate failure is preserved without HTTP fallback');
}
$bad=function($url){if(strpos($url,'https://')===0)throw new DubHttpException(0,28);return '<html>Not a playlist</html>';};
$failed=false;try{DubRadioTransport::prepare($source,$transportDir.'/secure','unused',$bad);}catch(Exception $e){$failed=$e->getMessage()==='radio_playlist_invalid';}
check($failed,'an HTTP response alone is not sufficient: the HLS manifest must validate');
$fresh=DubRadioTransport::refresh($prepared,$newSource);check($fresh['url']===str_replace('https://','http://',$newSource) && $fresh['radio_source_url']===$newSource,'new Yandex path replaces the previous path');
$signed=DubRadioTransport::refresh($prepared,$newSource.'?ticket=new');check($signed['url']===$newSource.'?ticket=new' && !$signed['radio_http_fallback'],'a new signed URL retains its original transport');

list($b,$d,$h,$j,$v)=fixture318('sticky-transport');$b->update(radio318('fm',$source));$b->connect();$b->loadingInfo=array_merge($b->loadingInfo,$prepared);$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
$leasePath=$d->tmp.'/lease-'.$b->generation.'.json';$lease=dub_read($leasePath);
check($lease['url']===$plain && $lease['radio_source_url']===$source && empty($lease['native_hls']),'worker transport survives start-time source refresh and remains observable by the bridge');
$d->queue['expires']=time()+10;$lease['expires']=time()+10;dub_write($leasePath,$lease);$d->refreshQueue();
check($d->queue['expires']>time()+20000 && dub_get(dub_read($leasePath),'expires',0)>time()+20000,'active radio lease is renewed before the local six-hour expiry');
$b->update(radio318('fm',$source));$lease=dub_read($leasePath);check($lease['url']===$plain,'repeated Station frames cannot restore the broken HTTPS transport');
$b->update(radio318('fm',$newSource));$lease=dub_read($leasePath);check($lease['url']===str_replace('https://','http://',$newSource),'live source renewal changes the actual proxied address');
dub_stream_status($d->tmp,$b->generation,'GET','network',403,0,false,0,'playlist');tick318($b);check($b->radioAwaitId==='fm' && $b->radioRetries===1,'expired proxied source requests a fresh Station state');
$b->update(radio318('fm',$newSource.'?ticket=renewed'));$j->ready($b->loadingJob);tick318($b);tick318($b);$h->s['playback_position']='1';tick318($b);
$lease=dub_read($d->tmp.'/lease-'.$b->generation.'.json');check($lease['url']===$newSource.'?ticket=renewed','recovery uses the new Yandex URL instead of a stored old URL');
$b->startupStartedAt=microtime(true)-61;dub_stream_status($d->tmp,$b->generation,'GET','network',403,0,false,0,'playlist');tick318($b);
check($b->radioAwaitId==='fm' && $b->radioRetries===1,'a separate later expiry may recover after stable playback');$b->disconnect();

// Exercise the real worker/result boundary with the recorded transport outcomes.
$worker=$transportDir.'/worker';dub_dir($worker);dub_dir($worker.'/control');DubDebug::init($worker,$worker);
dub_write($worker.'/status.json',array('service'=>true,'updated'=>time()));$id=str_repeat('b',32);
dub_write($worker.'/audio-job-'.$id.'.json',array('url'=>$source,'codec'=>'m3u8','cover'=>'','expires'=>time()+120));
check(dub_prepare_flac_job($worker,$base.'/plugin',$id,$worker.'/control',null,$fallback),'real radio worker prepares fallback transport');
$jobs=new DubAudioJobs($worker,$base.'/plugin');$r=$jobs->poll($id);check($r['state']==='ready' && $r['url']===$plain && $r['radio_source_url']===$source,'worker poll publishes the selected transport to the bridge');
$id=str_repeat('c',32);dub_write($worker.'/audio-job-'.$id.'.json',array('url'=>$source,'codec'=>'m3u8','cover'=>'','expires'=>time()+120));
$denied=function($url){throw new DubHttpException(403,0);};
check(!dub_prepare_flac_job($worker,$base.'/plugin',$id,$worker.'/control',null,$denied),'expired preflight URL fails explicitly');$r=$jobs->poll($id);
check($r['state']==='failed' && $r['phase']==='RADIO' && $r['http']===403,'radio preflight error preserves the HTTP status across the worker boundary');
class ExpiredRadioJob321 {function poll($id){return array('state'=>'failed','phase'=>'RADIO','http'=>403,'curl'=>0);}function cancel($id){}}
list($b,$d,$h,$j,$v)=fixture318('expired-preflight');$b->update(radio318('expired',$source));$b->connect();$d->audioJobs=new ExpiredRadioJob321();tick318($b);
$last=dub_read($d->tmp.'/audio-last-failure.json');check($last['phase']==='RADIO' && $last['http']===403 && $last['curl']===0,'failure reason survives removal of the worker result and remains readable without the USB journal');
check($b->enabled && $b->radioRetries===1 && $b->radioAwaitId==='expired','expired preparation URL requests a fresh Station state before giving up');$b->disconnect();
echo 'TOTAL '.$checks." radio transport and expiry checks passed\n";
