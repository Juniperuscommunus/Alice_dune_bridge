<?php
require dirname(__FILE__).'/write212.php';$beforeChecks=$checks;
check(DUB_VERSION==='3.0.7' && DubDebug::VERSION===DUB_VERSION,'single runtime release version');
$manifest=simplexml_load_file($base.'/plugin/dune_plugin.xml');check((string)$manifest->version===DUB_VERSION,'runtime and installer versions agree');
$service=file_get_contents($base.'/plugin/service.php');
check(!method_exists('DubYandex','ensureMusicAlias') && strpos($service,'musicAlias')===false && strpos($service,'music_alias')===false,'automatic music scenario and background state removed');
check(strpos(file_get_contents($base.'/plugin/lib/yandex.php'),'/m/v4/user/scenarios\'')===false,'no API endpoint for automatic scenario creation remains');
foreach(array('sourceText','stationErrorText','errorText','stationDefs') as $method)check(!method_exists('DubPluginFw',$method),'unused UI method removed: '.$method);
$root=$base.'/plugin';$now=time();$live=array('service'=>true,'version'=>DUB_VERSION,'pid'=>123,'updated'=>$now);
$args='/firmware_ext/php/php-cgi'."\0-c\0".$root.'/bin'."\0-f\0".$root.'/service.php'."\0";
check(dub_service_current($live,$root,$args,$now),'current exact worker avoids launcher');
$s=$live;$s['version']='2.0.12';check(!dub_service_current($s,$root,$args,$now),'older worker cannot satisfy current version check');
$s=$live;$s['updated']=$now-21;check(!dub_service_current($s,$root,$args,$now),'stale heartbeat falls back to launcher');
$s=$live;$s['updated']=$now+10;check(!dub_service_current($s,$root,$args,$now),'future timestamp is not a live heartbeat');
$s=$live;$s['service']=false;check(!dub_service_current($s,$root,$args,$now),'stopped worker is not reused');
check(!dub_service_current($live,$root,false,$now),'inaccessible process identity falls back to launcher');
check(!dub_service_current($live,$root,str_replace('/service.php','/prepare_audio.php',$args),$now),'audio preparation worker cannot substitute for service');
check(!dub_service_current($live,$root,str_replace('php-cgi','other-program',$args),$now),'unrelated process cannot satisfy worker check');
check(!dub_service_current($live,$root,str_replace("\0-f\0","\0argument\0",$args),$now),'script path appearing as data is not an owned invocation');
$safe=DubDebug::safe(array('curl'=>'7.67.0','audio_track.0.codec'=>'MPEG','playback_url'=>'https://private.invalid/?token=SECRET213'));
check($safe['curl']==='7.67.0' && $safe['audio_track.0.codec']==='MPEG','useful cURL and codec fields retained');
check(strpos($safe['playback_url'],'SECRET213')===false && strpos($safe['playback_url'],'sha256=')!==false,'signed URL remains private');
check(DubDebug::safe('bytes=0-65535','range')==='bytes=0-65535' && DubDebug::safe('','range')==='none','numeric byte ranges are useful diagnostics');
check(DubDebug::safe('SECRET_IN_HEADER','range')==='invalid','non-range header data remains hidden');
check(DubDebug::enable(),'logging fixture enabled for API diagnostic regression');
$settings=DubDebug::settings();$log=$settings['root'].'/Alice/yandex_dune_bridge.log';
class ApiError213 extends DubHttp {
    function request($method,$url,$data=null,$headers=array(),$json=false,$redirect=true) { $this->lastStatus=200;return '{"status":"error","code":"SYNTHETIC_API_REJECTION","message":"SECRET_BODY213","token":"SECRET_TOKEN213"}'; }
}
$h=new ApiError213($dir.'/test-cookies.txt',$root.'/certs/cacert.pem');$reply=$h->json('GET','https://fixture.invalid/test?token=SECRET_QUERY213');
check($reply['status']==='error' && $reply['message']==='SECRET_BODY213','API error diagnostics preserve original caller result');
$body=file_get_contents($log);check(strpos($body,'SYNTHETIC_API_REJECTION')!==false && strpos($body,'api_error')!==false,'semantic API error recorded even with HTTP 200');
foreach(array('SECRET_BODY213','SECRET_TOKEN213','SECRET_QUERY213') as $secret)check(strpos($body,$secret)===false,'API diagnostics omit private data: '.$secret);
$offset=strlen($body);$dune=new DubDune($dir.'/tmp',$root);$dune->http=new DebugHttp();$r=$dune->command('status');check($r['product_id']==='tv175q','player response survives compact diagnostics');
$fresh=substr(file_get_contents($log),$offset);$full=0;
foreach(explode("\n",trim($fresh)) as $line) { $record=json_decode($line,true);if(isset($record['fields']['response']))$full++; }
check($full===1 && strpos($fresh,'elapsed_ms')!==false,'one full reply plus timing replaces duplicate full status');
check(DubDebug::disable(),'diagnostics switched off after checks');
echo 'TOTAL '.($checks-$beforeChecks)." cleanup 3.0.7 checks passed\n";
