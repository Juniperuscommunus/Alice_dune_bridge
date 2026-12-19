<?php
/* Standalone php-cgi process; never loaded by the Dune GUI PHP server. */
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0'); @set_time_limit(0);
putenv('PHP_DEBUG'); date_default_timezone_set('UTC'); umask(0077);
require_once dirname(__FILE__).'/lib/common.php';
require_once dirname(__FILE__).'/lib/lease_gc.php';
require_once dirname(__FILE__).'/lib/yandex.php';
require_once dirname(__FILE__).'/lib/wire.php';
require_once dirname(__FILE__).'/lib/bridge.php';
require_once dirname(__FILE__).'/lib/media_bridge.php';
require_once dirname(__FILE__).'/lib/scenarios.php';
require_once dirname(__FILE__).'/lib/login.php';
require_once dirname(__FILE__).'/lib/queue_probe.php';
require_once dirname(__FILE__).'/lib/ynison_probe.php';
$root=dirname(__FILE__); $paths=dub_paths(getenv('DUB_DATA'),getenv('DUB_TMP')); $data=$paths[0]; $tmp=$paths[1];
dub_dir($data); dub_dir($tmp); DubDebug::init($data,$tmp); DubDebug::resumeSelected(); $control=dub_control_dir(); dub_dir($control);
if(is_file($control.'/uninstall.flag') || is_file($control.'/stopping.flag') || is_file($tmp.'/uninstall.flag')) exit;
$config=dub_read($data.'/config.json',array('autostart'=>true,'station'=>''));
$mode=getenv('DUB_MODE'); if(!$mode) $mode='boot';
if($mode!=='manual' && empty($config['autostart'])) exit;
$lock=@fopen($control.'/service.lock','c'); if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)) exit;
@chmod($control.'/service.lock',0600);
if(is_file($control.'/stopping.flag') || is_file($control.'/uninstall.flag')) exit;
@unlink($control.'/stop.flag'); @unlink($tmp.'/stop.flag');
dub_write($control.'/service.pid',(string)getmypid()); dub_write($tmp.'/service.pid',(string)getmypid());
$serviceStarted=time();dub_debug('service_start',array('mode'=>$mode));
$stop=false; $bridge=null; $local=null; $cloud=null; $stations=array(); $station=null;
$token=null; $statusError=''; $loginState='idle'; $loginUntil=0; $loginPoll=0;
$nextCloud=0; $nextLocal=0; $nextInventory=0; $lastStatus=0; $lastPing=0; $lastGC=0;
$historyDue=0; $historyTries=0; $seen=array(); $cloudFailures=0; $localFailures=0; $runtimeOK=false; $nextRuntime=0;
$phoneTestUntil=0; $phoneTestPending=false;
$historyReady=false; $historyReadyAt=0; $historySince=0; $nextHistory=0;
$pendingConnect=new DubPendingConnect();
$liveReceiver=new DubScenarioLive(); $commandSource=''; $cloudPrimed=false; $liveArmedAt=0;
$scenarioCode='SCENARIO_WAITING'; $scenarioHints=0; $scenarioChecks=0; $scenarioLastAction=''; $scenarioLastAt=0;
$y=new DubYandex($data,$root); $dune=new DubDune($tmp,$root); $queueProbe=new DubQueueProbe($y,$tmp);$ynisonProbe=new DubYnisonProbe($y,$tmp,$root);
$bufferedLocal=array(); $localBroken=false;
$leaseGC=array();
$loginId=''; $streamMissing=array(); $runtimeProbe=array(); $localError=''; $localPhase='';
DubHttp::$pump=function() use (&$local,&$bridge,&$bufferedLocal,&$localBroken,&$stop,$queueProbe,$ynisonProbe,$tmp,$control) {
    if(is_file($control.'/stop.flag') || is_file($tmp.'/stop.flag')) { $stop=true; DubHttp::$cancel=true; return; }
    if(!$local || $localBroken) return;
    try { foreach($local->poll() as $m) { $queueProbe->observe($m);$ynisonProbe->observe($m);$bufferedLocal[]=$m; if($bridge) $bridge->voiceDuringWait($m); } }
    catch(Exception $e) { DubDebug::exception('service_exception',$e); $localBroken=true; }
};
function dub_service_status($tmp,$config,$y,$stations,$station,$local,$cloud,$bridge,$loginState,$statusError) {
    $list=array(); foreach($stations as $s) $list[]=array('id'=>$s['id'],'name'=>$s['name'],'platform'=>$s['quasar_info']['platform']);
    $localCode=$local?'STATION_READY':dub_get($GLOBALS,'localError','');
    if(!$station) $localCode=empty($y->auth['x_token'])?'STATION_AUTH_REQUIRED':(count($stations)?'STATION_SELECT_REQUIRED':'STATION_NO_DEVICES');
    elseif(dub_get($GLOBALS,'streamMissing',array())) $localCode='STATION_MODULES_MISSING';
    dub_write($tmp.'/status.json',array('version'=>DUB_VERSION,'pid'=>getmypid(),'started'=>(int)dub_get($GLOBALS,'serviceStarted',0),'updated'=>time(),'service'=>true,'autostart'=>!empty($config['autostart']),
        'queue_probe_code'=>isset($GLOBALS['queueProbe'])?dub_get($GLOBALS['queueProbe']->report,'code','QUEUE_IDLE'):'QUEUE_IDLE',
        'ynison_probe_code'=>isset($GLOBALS['ynisonProbe'])?dub_get($GLOBALS['ynisonProbe']->report,'code','YN_IDLE'):'YN_IDLE',
        'account'=>!empty($y->auth['x_token']),'display_login'=>dub_get($y->auth,'display_login',''),
        'login_state'=>$loginState,'login_id'=>dub_get($GLOBALS,'loginId',''),'stream_missing'=>dub_get($GLOBALS,'streamMissing',array()),'stations'=>$list,'station'=>dub_get($config,'station',''),
        'local_connected'=>$local!==null,'cloud_connected'=>$cloud!==null,'local_code'=>$localCode,'station_selected'=>$station!==null,'station_active'=>$station?$station['id']:'',
        'lease_gc'=>dub_get($GLOBALS,'leaseGC',array()),
        'runtime_probe'=>dub_get($GLOBALS,'runtimeProbe',array()),'discovery'=>array_merge(DubMDNSUdp::$last,DubDNS::$last),'connect_waiting'=>!empty($GLOBALS['pendingConnect']->event),
        'phone_test_remaining'=>max(0,(int)ceil($GLOBALS['phoneTestUntil']-microtime(true))),
        'phone_test_ready'=>$GLOBALS['phoneTestUntil']>microtime(true) && !$GLOBALS['phoneTestPending'] && $GLOBALS['historyReady'] && microtime(true)>$GLOBALS['historyReadyAt'],
        'scenario_code'=>dub_get($GLOBALS,'scenarioCode','SCENARIO_WAITING'),'scenario_hints'=>(int)dub_get($GLOBALS,'scenarioHints',0),
        'scenario_live_ready'=>!empty($GLOBALS['cloudPrimed']) && microtime(true)>$GLOBALS['liveArmedAt'],'scenario_live'=>(int)$GLOBALS['liveReceiver']->received,'scenario_source'=>$GLOBALS['commandSource'],
        'scenario_history'=>$y->scenarioDiagnostic,
        'scenario_checks'=>(int)dub_get($GLOBALS,'scenarioChecks',0),'scenario_action'=>dub_get($GLOBALS,'scenarioLastAction',''),
        'scenario_action_age'=>dub_get($GLOBALS,'scenarioLastAt',0)?max(0,time()-(int)$GLOBALS['scenarioLastAt']):0,
        'station_playing'=>$bridge?(bool)dub_get($bridge->state,'playing',false):false,
        'now_playing'=>$bridge?dub_media_title(dub_get($bridge->state,'playerState',array())):'',
        'station_track'=>$bridge?dub_track_id(dub_get(dub_get($bridge->state,'playerState',array()),'id','')):'',
        'bridge'=>$bridge && $bridge->enabled,'restoring'=>$bridge && $bridge->restoring,
        'handoff_target'=>$bridge?$bridge->handoffTarget:null,'handoff_result'=>$bridge?$bridge->handoffResult:'',
        'stage'=>$bridge?$bridge->stage:'idle','failure'=>$bridge?$bridge->failure:'','format'=>$bridge?$bridge->format:'','decoder'=>$bridge?$bridge->decoder:'','error'=>dub_status_error($bridge?$bridge->error:'',$statusError),'last_playback'=>dub_read($tmp.'/last-playback.json'),
        'product'=>dub_get($GLOBALS,'product',''),'firmware'=>dub_get($GLOBALS,'firmware','')));
    DubDebug::snapshot($tmp);
}
function dub_service_disconnect(&$bridge,&$local,&$cloud) {
    $oldPump=DubHttp::$pump; DubHttp::$pump=null; DubHttp::$cancel=false;
    if($bridge) { try { $bridge->disconnect('service_stopped'); } catch(Exception $e) { DubDebug::exception('service_exception',$e);} }
    // Give setVolume an opportunity to be observed before shutting down the socket.
    $until=microtime(true)+2;
    while($bridge && $bridge->restoring && $local && microtime(true)<$until) {
        try { foreach($local->poll() as $m) $bridge->update($m); } catch(Exception $e) { DubDebug::exception('service_exception',$e); break; }
        usleep(50000);
    }
    if($local) $local->close(); if($cloud) $cloud->close(); $local=null; $cloud=null;
    DubHttp::$pump=$oldPump;
}
register_shutdown_function(function() use (&$bridge,&$local,&$cloud,&$y,&$loginId,$root,$tmp,$control) {
    $fatal=error_get_last();
    if($fatal && in_array($fatal['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR),true)) dub_debug('php_fatal',array('error_type'=>$fatal['type'],'file'=>basename($fatal['file']),'line'=>$fatal['line']));
    dub_debug('service_shutdown');
    if($fatal && in_array($fatal['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR),true)) {
        try { dub_write($tmp.'/launch.json',array('code'=>'PHP_SERVICE_FAILED','updated'=>time()));
            if($loginId!=='') dub_login_progress($tmp,$loginId,'failed',$y->loginPhase,'AUTH_INTERNAL');
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);}
    }
    dub_service_disconnect($bridge,$local,$cloud);
    dub_clear_qr($root,$tmp);
    if(trim((string)@file_get_contents($control.'/service.pid'))===(string)getmypid()) @unlink($control.'/service.pid');
    if(trim((string)@file_get_contents($tmp.'/service.pid'))===(string)getmypid()) @unlink($tmp.'/service.pid');
    @unlink($tmp.'/active.json');
    $s=dub_read($tmp.'/status.json'); $s['service']=false; $s['bridge']=false; $s['updated']=time();
    try { dub_write($tmp.'/status.json',$s); } catch(Exception $e) { DubDebug::exception('service_exception',$e);}
});
if(function_exists('pcntl_signal')) {
    pcntl_signal(SIGTERM,function() use (&$stop) { $stop=true; });
    pcntl_signal(SIGINT,function() use (&$stop) { $stop=true; });
}
$required=array('curl_init','openssl_random_pseudo_bytes','hash_hmac','gzcompress','flock','mb_convert_encoding');
foreach($required as $f) if(!function_exists($f)) $statusError='runtime_missing';
foreach(array('stream_socket_client','mb_substr') as $f) if(!function_exists($f)) $streamMissing[]=$f;
if(!defined('CURLOPT_PROGRESSFUNCTION')) $streamMissing[]='CURLOPT_PROGRESSFUNCTION';
if($statusError!=='') { dub_service_status($tmp,$config,$y,$stations,$station,$local,$cloud,$bridge,$loginState,$statusError); exit; }
dub_diagnostic($tmp,'service_ready');
while(!$stop && !is_file($control.'/stop.flag') && !is_file($tmp.'/stop.flag')) {
    if(function_exists('pcntl_signal_dispatch')) pcntl_signal_dispatch();
    $commands=array();
    if($phoneTestUntil && microtime(true)>$phoneTestUntil) {
        $phoneTestUntil=0; $phoneTestPending=false; $historyReady=false; $nextHistory=0; $historyTries=0; $liveReceiver=new DubScenarioLive();
    }
    $config=dub_read($data.'/config.json',$config);
    if(!$runtimeOK && $loginState!=='qr' && $loginState!=='loading' && !glob($tmp.'/request-*.json') && microtime(true)>$nextRuntime) {
        $nextRuntime=microtime(true)+10;
        $runtimeProbe=$dune->probe(); $product=$runtimeProbe['product']; $firmware=$runtimeProbe['firmware'];
        $runtimeOK=$runtimeProbe['code']==='DUNE_READY';
        $dune->configureHifi($runtimeProbe);
        if(!$runtimeOK) $statusError='runtime_probe_failed';
        elseif($statusError==='runtime_probe_failed') $statusError='';
    }
    $requests=glob($tmp.'/request-*.json'); if($requests===false) $requests=array();
    foreach(array_slice($requests,0,16) as $file) {
        $req=dub_read($file); @unlink($file); $op=dub_get($req,'op',''); dub_debug('request_received',array('command'=>$op));
        try {
            if($op==='ynison_probe_start') {
                $queueProbe->finish('QUEUE_STOPPED');
                $ynisonProbe->begin($station,$bridge?$bridge->state:array(),$bridge && ($bridge->enabled || $bridge->restoring),$local!==null && !$localBroken);
            } elseif($op==='ynison_probe_stop') { $ynisonProbe->finish('YN_STOPPED'); }
            elseif($op==='queue_probe_start') {
                $ynisonProbe->finish('YN_STOPPED');
                $queueProbe->begin($station?$station['id']:'',$bridge?$bridge->state:array(),$bridge && ($bridge->enabled || $bridge->restoring),$local!==null && !$localBroken);
            } elseif($op==='queue_probe_stop') { $queueProbe->finish('QUEUE_STOPPED'); }
            elseif($op==='login_start') {
                $queueProbe->reset();$ynisonProbe->reset();
                $requestId=dub_get($req,'request_id',''); $latest=dub_read($tmp.'/login-ui.json');
                if(!preg_match('/^[a-f0-9]{16}$/',$requestId) || dub_get($latest,'id')!==$requestId || dub_get($latest,'op')!=='login_start') continue;
                $loginId=$requestId; $statusError=''; dub_clear_qr($root,$tmp);
                if($bridge) dub_service_disconnect($bridge,$local,$cloud); $bridge=null; $station=null;
                dub_login_progress($tmp,$loginId,'loading','starting');
                $y->onLoginStage=function($phase) use ($tmp,$requestId) {
                    $current=dub_read($tmp.'/login-ui.json');
                    if(dub_get($current,'id')!==$requestId || dub_get($current,'op')!=='login_start') throw new Exception('AUTH_CANCELLED');
                    dub_login_progress($tmp,$requestId,'loading',$phase);
                };
                $loginState='loading'; dub_service_status($tmp,$config,$y,$stations,$station,$local,$cloud,$bridge,$loginState,$statusError);
                $y->qrStart($tmp); $y->onLoginStage=null; $loginState='qr'; $loginUntil=time()+180; $loginPoll=0;
                dub_login_progress($tmp,$loginId,'waiting','confirm');
            } elseif($op==='login_cancel') {
                $latest=dub_read($tmp.'/login-ui.json');
                if(dub_get($latest,'op')!=='login_cancel') continue;
                $loginId=dub_get($latest,'id',''); @unlink($data.'/qr-auth.json'); dub_clear_qr($root,$tmp); $loginState='idle';
                dub_login_progress($tmp,$loginId,'cancelled','starting');
            }
            elseif($op==='logout') {
                $pendingConnect->cancel(); @unlink($data.'/station-endpoint.json');
                dub_service_disconnect($bridge,$local,$cloud); $bridge=null; $station=null; $stations=array(); $phoneTestUntil=0; $phoneTestPending=false;
                foreach(array('auth.json','cookies.txt','qr-auth.json') as $f) @unlink($data.'/'.$f);
                dub_clear_qr($root,$tmp); @unlink($tmp.'/login-progress.json'); @unlink($tmp.'/login-ui.json'); $loginId=''; dub_sync();
                $y=new DubYandex($data,$root); $queueProbe->setYandex($y);$ynisonProbe->setYandex($y); $config=dub_config_patch($data,array('station'=>'')); $loginState='idle';
            } elseif($op==='phone_test_start') {
                if($phoneTestUntil>microtime(true)) continue;
                $phoneTestUntil=microtime(true)+180; $phoneTestPending=true; $historyReady=false; $nextHistory=0; $historyTries=0; $liveReceiver=new DubScenarioLive();
                $scenarioCode='SCENARIO_BASELINE';
            } elseif($op==='phone_test_end') {
                $phoneTestUntil=0; $phoneTestPending=false; $historyReady=false; $nextHistory=0; $historyTries=0; $liveReceiver=new DubScenarioLive();
            } elseif($op==='station_ip_update') {
                if(dub_get($req,'id','')!==dub_get($config,'station',''))continue;
                dub_service_disconnect($bridge,$local,$cloud);$bridge=null;$station=null;
                @unlink($data.'/station-endpoint.json');$nextCloud=0;$nextLocal=0;$localFailures=0;
            } elseif($op==='station_refresh' || $op==='station_retry') { $nextInventory=0; if(!$local) { $nextLocal=0; $localFailures=0; } }
            elseif($op==='bridge_connect' || $op==='bridge_disconnect') {
                $commands[]=array('action'=>$op==='bridge_connect'?'connect':'disconnect','source'=>'button');
                if($op==='bridge_connect' && !$local) { $nextLocal=0; $localFailures=0; }
            }
            elseif($op==='station_select') {
                $id=dub_get($req,'id',''); $valid=false; foreach($stations as $s) if($s['id']===$id) $valid=true;
                if(!$valid) throw new Exception('station_unknown');
                if($station && $station['id']===$id && $local) continue;
                $pendingConnect->cancel();
                $phoneTestUntil=0; $phoneTestPending=false;
                dub_service_disconnect($bridge,$local,$cloud); $bridge=null; $station=null;
                // An unresolved restore belongs to the previous station; do not overwrite it.
                if(is_file($data.'/restore.json')) throw new Exception('restore_pending');
                $config=dub_config_patch($data,array('station'=>$id)); $nextCloud=0; $nextLocal=0;
            }
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);
            $y->onLoginStage=null;
            $statusError=$op==='station_select'?'restore_pending':'login_failed'; $loginState=$op==='login_start'?'failed':$loginState;
            if($op==='login_start') { dub_clear_qr($root,$tmp); dub_login_progress($tmp,$loginId,'failed',$y->loginPhase,dub_login_code($e)); }
            dub_diagnostic($tmp,$statusError);
        }
    }
    if($loginState==='qr' && time()>$loginUntil) {
        $loginState='expired'; @unlink($data.'/qr-auth.json'); dub_clear_qr($root,$tmp); dub_login_progress($tmp,$loginId,'expired','confirm','qr_expired');
    }
    if($loginState==='qr' && microtime(true)>$loginPoll) {
        $loginPoll=microtime(true)+2;
        try { if($y->qrPoll()) { $loginState='connected'; dub_clear_qr($root,$tmp); dub_login_progress($tmp,$loginId,'connected','ready'); $nextInventory=0; $statusError=''; dub_diagnostic($tmp,'login_ok'); } }
        catch(Exception $e) { DubDebug::exception('service_exception',$e);
            if(time()>$loginUntil) { $loginState='expired'; @unlink($data.'/qr-auth.json'); dub_clear_qr($root,$tmp); dub_login_progress($tmp,$loginId,'expired','confirm','qr_expired'); }
            else { $statusError='login_retry'; dub_login_progress($tmp,$loginId,'waiting',$y->loginPhase,dub_login_code($e)); }
        }
    }
    if(!empty($y->auth['x_token']) && $loginState!=='qr' && $loginState!=='loading') {
        if(microtime(true)>$nextInventory) {
            $nextInventory=microtime(true)+120;
            try {
                $y->refreshCookies(); $inventory=$y->devices(); $stations=array();
                $platforms=array('yandexstation','yandexstation_2','yandexmini','yandexmini_2','bergamot','yandexmicro','plum','yandexmidi','cucumber','chiron','orion','mango','pickle');
                foreach($inventory['households'] as $house) foreach($house['all'] as $s) {
                    if(!empty($s['sharing_info']) || empty($s['capabilities']) || !isset($s['quasar_info']['device_id']) || !in_array(dub_get($s['quasar_info'],'platform'),$platforms,true)) continue;
                    $stations[]=$s;
                }
                if(empty($config['station']) && count($stations)===1) $config=dub_config_patch($data,array('station'=>$stations[0]['id']));
                $statusError=$statusError==='runtime_probe_failed'?$statusError:''; $nextInventory=microtime(true)+900;
            } catch(Exception $e) { DubDebug::exception('service_exception',$e); $statusError='account_network_retry'; }
        }
        if(!$station || !$local) foreach($stations as $s) if($s['id']===dub_get($config,'station')) { $station=$s; break; }
        if(!$cloud && microtime(true)>$nextCloud) {
            $nextCloud=microtime(true)+min(60,pow(2,min(6,$cloudFailures++)));
            try {
                $inv=$y->devices(); $url=dub_get($inv,'updates_url',''); $host=parse_url($url,PHP_URL_HOST);
                if(!preg_match('/(^|\.)yandex\.(ru|net)$/',(string)$host)) throw new Exception('cloud_url');
                $cloud=new DubWebSocket($url,$root.'/certs/cacert.pem',false,$y->cookieHeader($url)); $cloudFailures=0;
                $liveReceiver=new DubScenarioLive(); $cloudPrimed=false; $liveArmedAt=0; $historyReady=false; $historyTries=0; $nextHistory=0; $scenarioCode='SCENARIO_BASELINE'; dub_diagnostic($tmp,'cloud_connected');
            } catch(Exception $e) { DubDebug::exception('service_exception',$e); $cloud=null; }
        }
        if($station && !$local && !$streamMissing && microtime(true)>$nextLocal) {
            $nextLocal=microtime(true)+min(10,pow(2,min(4,$localFailures++)));
            try {
                $localPhase='discovery'; $id=$station['quasar_info']['device_id'];
                $hint=dub_read($data.'/station-endpoint.json');
                if(dub_get($hint,'station')!==$station['id'] || dub_get($hint,'expires',0)<time() || DubDNS::canonicalId(dub_get($hint,'device_id',''))!==DubDNS::canonicalId($id) || dub_get($hint,'platform')!==$station['quasar_info']['platform']) $hint=array();
                $manualHint=DubDNS::configuredHint($config,$station);if($manualHint)$hint=$manualHint;
                $found=DubDNS::discover(4,$id,$hint); $dev=DubDNS::matchDevice($found,$id);
                $identity=DubDNS::identityDiagnostic($found,$id,$station['quasar_info']['platform']);$identity['manual_address']=!empty($manualHint);
                DubDebug::write('station_discovery',$identity);
                if(!$dev && $manualHint) {
                    $probeErrno=0;$probeError='';$probeSocket=@stream_socket_client('tcp://'.$manualHint['host'].':1961',$probeErrno,$probeError,1.5);
                    DubDebug::write('station_discovery',array('code'=>'STATION_DIRECT_PORT','reachable'=>is_resource($probeSocket),'errno'=>(int)$probeErrno,'port'=>1961));
                    if(is_resource($probeSocket))fclose($probeSocket);
                }
                if(!$dev) throw new Exception($found?'station_id_mismatch':'station_not_found');
                if($dev['platform']!==$station['quasar_info']['platform']) throw new Exception('station_platform');
                $dev['device_id']=$id; $localPhase='token'; $token=$y->token($dev); $localPhase='socket';
                $local=new DubWebSocket('wss://'.$dev['host'].':'.$dev['port'],$root.'/certs/cacert.pem',true);
                $cache=$dev; $cache['station']=$station['id']; $cache['expires']=time()+86400; dub_write($data.'/station-endpoint.json',$cache);
                $send=function($payload) use (&$local,&$token) { if(!$local) throw new Exception('station_lost'); $local->send(array('conversationToken'=>$token,'id'=>dub_uuid(),'payload'=>$payload,'sentTime'=>round(microtime(true)*1000))); };
                if(!$bridge || $bridge->deviceId!==$station['id'])$bridge=new DubMediaBridge($dune,$y,$send,$data,$tmp,$station['id']);else $bridge->send=$send; $localBroken=false; $bufferedLocal=array(); $send(array('command'=>'softwareVersion')); $localFailures=0; $lastPing=0; $localError=''; dub_diagnostic($tmp,'station_connected');
            } catch(Exception $e) { DubDebug::exception('service_exception',$e);
                $localError=dub_station_error($e,$localPhase);
                if($local) $local->close(); $local=null;
            }
        }
    }
    if($local) {
        try {
            if($localBroken) throw new Exception('station_lost');
            $fresh=$local->poll();foreach($fresh as $message) $ynisonProbe->observe($message);
            $messages=dub_queue_probe_drain($queueProbe,$bufferedLocal,$fresh); $bufferedLocal=array();
            foreach($messages as $msg) { if($bridge) $bridge->update($msg); }
            if(microtime(true)-$lastPing>3) { $send(array('command'=>'ping')); $lastPing=microtime(true); }
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);
            if($bridge) { try { $bridge->connectionLost(); } catch(Exception $ignored) {} }
            $local->close(); $local=null; $token=null; $nextLocal=microtime(true)+2; $localError='STATION_CONNECTION_LOST';
        }
    }
    if($cloud) {
        try {
            foreach($cloud->poll() as $msg) {
                if($station && $phoneTestUntil<=microtime(true)) $commands=array_merge($commands,$liveReceiver->receive($msg,$station['id'],$cloudPrimed && microtime(true)>$liveArmedAt));
                if($station && dub_scenario_hint($msg,$station['id'])) {
                    $scenarioHints++;
                    if($historyReady && microtime(true)>$historyReadyAt) {
                        if(!$historyTries) $historyDue=microtime(true)+0.2;
                        $historyTries=3;
                    }
                }
            }
            if(!$cloudPrimed) { $cloudPrimed=true; $liveArmedAt=microtime(true)+1.1; }
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);
            $cloudPrimed=false;
            $kept=array(); foreach($commands as $command) if($command['source']==='button') $kept[]=$command; $commands=$kept;
            $cloud->close(); $cloud=null; $nextCloud=microtime(true)+2; $historyReady=false; $historyTries=0; $scenarioCode='SCENARIO_CLOUD_LOST';
            if($bridge && $bridge->enabled) { try { $bridge->connectionLost(); } catch(Exception $ignored) {} }
        }
    }
    if($cloud && $station && !$historyReady && microtime(true)>$nextHistory) {
        $nextHistory=microtime(true)+10;
        try {
            $scenarioChecks++; $historySince=$y->primeHistory($seen); $historyReady=true; $phoneTestPending=false;
            $historyReadyAt=microtime(true)+1.1; $nextHistory=$historyReadyAt+10; $scenarioCode='SCENARIO_BASELINE';
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);
            $scenarioCode=dub_scenario_error($e);
            $nextHistory=microtime(true)+($scenarioCode==='SCENARIO_HTTP_429'?60:30);
        }
    }
    if($historyReady && microtime(true)>$historyReadyAt && $scenarioCode==='SCENARIO_BASELINE') $scenarioCode='SCENARIO_READY';
    // The WebSocket hint is primary. A bounded history check also recovers a
    // lost hint; it cannot rearm a pre-start launch because of primeHistory.
    if(($phoneTestUntil>microtime(true) || !$liveReceiver->active) && $historyReady && microtime(true)>$historyReadyAt && $station && $cloud &&
       (($historyTries>0 && microtime(true)>$historyDue) || microtime(true)>$nextHistory)) {
        if($historyTries>0) { $historyDue=microtime(true)+(3.5-$historyTries); $historyTries--; }
        $nextHistory=microtime(true)+($phoneTestUntil>microtime(true)?2:10);
        try {
            $scenarioChecks++; $events=$y->history($historySince,$station['id'],$seen,$phoneTestUntil>microtime(true) && !$phoneTestPending);
            if($y->scenarioDiagnostic['code']!=='SCENARIO_WAITING') $scenarioCode=$y->scenarioDiagnostic['code'];
            foreach($events as $event) { $event['source']=dub_get($event,'via','history'); $commands[]=$event; }
            if($statusError==='scenario_retry') $statusError='';
        } catch(Exception $e) { DubDebug::exception('service_exception',$e);
            $scenarioCode=dub_scenario_error($e); $historyTries=0;
            $nextHistory=microtime(true)+($scenarioCode==='SCENARIO_HTTP_429'?60:30);
        }
    }
    if(!$commands && $pendingConnect->event) {
        $ready=$pendingConnect->take($bridge,$local && !$localBroken);
        if($ready) $commands[]=$ready;
        elseif($pendingConnect->expired) $scenarioCode='SCENARIO_LOCAL_NOT_READY';
    }
    foreach($commands as $event) {
        try {
            if($event['action']==='disconnect') $pendingConnect->cancel();
            elseif(!$local || !$bridge || !$bridge->state || microtime(true)-$bridge->stateTs>8) {
                $pendingConnect->defer($event); if(!$local) $nextLocal=0;
                $scenarioCode='SCENARIO_CONNECT_WAITING'; continue;
            } else $pendingConnect->cancel();
            $commandSource=$event['source']; $scenarioLastAction=$event['action']; $scenarioLastAt=time();
            // Drain frames buffered during HTTP waits before selecting a track.
            if($event['action']==='connect' && $bridge && !$bridge->enabled && $local && !$localBroken) {
                $fresh=$local->poll();foreach($fresh as $message) $ynisonProbe->observe($message);
                $pending=dub_queue_probe_drain($queueProbe,$bufferedLocal,$fresh); $bufferedLocal=array();
                foreach($pending as $message) { $bridge->update($message); }
            }
            $scenarioCode=dub_apply_bridge_command($event,$bridge,$local && !$localBroken,$runtimeOK);
            dub_diagnostic($tmp,$event['action']==='connect'?'scenario_connect':'scenario_disconnect');
        } catch(Exception $e) { DubDebug::exception('service_exception',$e); $scenarioCode=dub_scenario_error($e); }
    }
    if($bridge) { try { $bridge->tick(); } catch(Exception $e) { DubDebug::exception('service_exception',$e); $bridge->failure=dub_playback_failure($e,'DUNE'); try { $bridge->disconnect('player_failed'); } catch(Exception $ignored) {} } }
    $queueProbe->tick($station?$station['id']:'',$bridge && ($bridge->enabled || $bridge->restoring),$local!==null && !$localBroken);
    $ynisonProbe->tick($station?$station['id']:'',$bridge && ($bridge->enabled || $bridge->restoring),$local!==null && !$localBroken);
    if(microtime(true)-$lastStatus>0.5) { dub_service_status($tmp,$config,$y,$stations,$station,$local,$cloud,$bridge,$loginState,$statusError); $lastStatus=microtime(true); }
    if(time()-$lastGC>60) {
        if($bridge && $bridge->enabled) $bridge->dune->refreshQueue();
        $leaseGC=dub_collect_leases($tmp,time()); dub_cover_collect($tmp);
        foreach((array)glob($tmp.'/stream-*.json') as $p) if(filemtime($p)<time()-21600) @unlink($p);
        $currentCache='';
        if($bridge && $bridge->enabled && $bridge->generation!=='') $currentCache=dub_get(dub_read($tmp.'/lease-'.$bridge->generation.'.json'),'file','');
        foreach((array)glob($tmp.'/cache-*') as $p) if($p!==$currentCache && is_file($p) && filemtime($p)<time()-21600) @unlink($p);
        if($bridge && $bridge->enabled && $bridge->generation!=='') {
            $path=$tmp.'/lease-'.$bridge->generation.'.json'; $lease=dub_read($path);
            if(isset($lease['url'])) { $lease['expires']=time()+21600; dub_write($path,$lease); }
        }
        $lastGC=time();
    }
    DubNetworkJournal::kick();
    usleep(100000);
}
$ynisonProbe->finish('YN_STOPPED');
dub_diagnostic($tmp,'service_stopped');
