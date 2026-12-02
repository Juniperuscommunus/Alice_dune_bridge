<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/yandex.php';require $base.'/plugin/lib/bridge.php';
class DunePluginFw { public static $instance; }
require $base.'/plugin/main.php';
class DebugUi extends DubPluginFw { function start($restart=false) {} }
$dir=str_replace('\\','/',$argv[1]);dub_dir($dir);dub_dir($dir.'/data');dub_dir($dir.'/tmp');
putenv('FS_PREFIX='.$dir);DubDebug::init($dir.'/data',$dir.'/tmp');
$checks=0;function check($ok,$why) { global $checks;if(!$ok)throw new Exception('FAIL '.$why);$checks++; }
$ui=new DebugUi();$ui->data=$dir.'/data';$ui->tmp=$dir.'/tmp';$ui->root=$base.'/plugin';
$root=$ui->rootDefs();check(count($root)===5 && $root[3]['kind']==='vgap' && $root[4]['title']==='Режим отладки','debug section follows gap');
check($root[4]['specific_def']['caption']==='Включить','debug defaults off');
check(!dub_debug('test',array('code'=>'off')),'off ignores log event');
dub_diagnostic($dir.'/tmp','service_ready');check(!file_exists($dir.'/tmp/diagnostic.log'),'legacy unconditional logger removed');
check(!file_exists($dir.'/data/debug.lock'),'off logger creates no lock');
$reply=$ui->handle(array('control_id'=>'debug_toggle'));check(!DubDebug::enabled(),'no USB leaves mode off');
check(strpos(json_encode($reply),'debug_toggle')!==false,'main page refreshes after toggle');
$message=$reply['data']['post_action'];check($message['handler_string_id']==='show_dialog' && count($message['data']['defs'])===2,'toggle has info and OK only');
check(strpos($message['data']['defs'][0]['specific_def']['caption'],'Не удалось')!==false,'no USB is reported');
$usb=$dir.'/tmp/mnt/storage/MEDIA_ALPHA';dub_dir($usb);
dub_write($dir.'/tmp/sysinfo.txt',"product_id = tv175q\nfirmware_version = 260827_0003_r25\nsecret = SENSITIVE_SYSINFO\n");
dub_write($dir.'/tmp/status.json',array('product'=>'tv175q','firmware'=>'260827_0003_r25','stage'=>'idle','runtime_probe'=>array('code'=>'DUNE_PROTOCOL_OLD','protocol'=>4),'local_code'=>'STATION_WSS_CONNECT'));
$reply=$ui->handle(array('control_id'=>'debug_toggle'));check(DubDebug::enabled(),'USB enables debug: '.json_encode(array(DubDebug::volumes(),error_get_last(),$reply)));
$file=$usb.'/Alice/yandex_dune_bridge.log';check(is_file($file),'journal in Alice on USB');
$root=$ui->rootDefs();check($root[4]['specific_def']['caption']==='Выключить','toggle changes to disable');
$info=$reply['data']['post_action']['data']['defs'];check(strpos($info[0]['specific_def']['caption'],'корневой каталог')!==false,'enable explains USB location');
$log=file_get_contents($file);check(strpos($log,'3.0.7')!==false && strpos($log,'tv175q')!==false && strpos($log,'260827_0003_r25')!==false,'header contains plugin, model and firmware');
check(strpos($log,'DUNE_PROTOCOL_OLD')!==false && strpos($log,'STATION_WSS_CONNECT')!==false,'snapshot captures capability and station failures');
dub_debug('test',array('token'=>'SENSITIVE_TOKEN','cookie'=>'SENSITIVE_COOKIE','response'=>array('playback_url'=>'https://user:SENSITIVE_PASS@server.invalid/file?sign=SENSITIVE_SIGN','title'=>'SENSITIVE_TITLE','mystery'=>'SENSITIVE_UNKNOWN','player_state'=>'navigator','playback_position'=>'15')));
$log=file_get_contents($file);foreach(array('SENSITIVE_TOKEN','SENSITIVE_COOKIE','SENSITIVE_PASS','SENSITIVE_SIGN','SENSITIVE_TITLE','SENSITIVE_UNKNOWN','SENSITIVE_SYSINFO') as $secret)check(strpos($log,$secret)===false,'redacts '.$secret);
check(strpos($log,'navigator')!==false && strpos($log,'sha256=')!==false,'retains player state and safe URL fingerprint');
class DebugHttp {
    public $raw='<command_result><param name="command_status" value="ok"/><param name="protocol_version" value="6"/><param name="player_state" value="navigator"/><param name="product_id" value="tv175q"/><param name="firmware_version" value="260827_0003_r25"/></command_result>',$failure=false,$url='';
    function request($method,$url) { $this->url=$url;if($this->failure)throw new DubHttpException(503,28);return $this->raw; }
}
$dune=new DubDune($dir.'/tmp',$base.'/plugin');$http=new DebugHttp();$dune->http=$http;
$r=$dune->command('status');check($r['product_id']==='tv175q','instrumentation preserves parsed return');
parse_str(parse_url($http->url,PHP_URL_QUERY),$query);check($query===array('cmd'=>'status','timeout'=>'1'),'original IP command and timeout unchanged');
$http->raw='<command_result><param name="command_status" value="failed"/></command_result>';
$caught='';try{$dune->command('start_file_playback',array('media_url'=>'http://private.invalid/SENSITIVE_MEDIA'));}catch(Exception $e){$caught=$e->getMessage();}
check($caught==='dune_failed','command rejection still propagates');
check(strpos(file_get_contents($file),'"command_status":"failed"')!==false,'rejected command reply is recorded before validation');
$http->raw='SENSITIVE_RAW_NOT_XML';try{$dune->command('status');}catch(Exception $e){}
$http->failure=true;try{$dune->command('status');}catch(Exception $e){}
$log=file_get_contents($file);check(strpos($log,'dune_command')!==false && strpos($log,'dune_response')!==false && strpos($log,'dune_error')!==false,'commands, replies and failures recorded');
check(strpos($log,'dune_invalid_response')!==false && strpos($log,'SENSITIVE_RAW_NOT_XML')===false,'invalid XML recorded without raw body');
check(strpos($log,'SENSITIVE_MEDIA')===false && strpos($log,'503')!==false && strpos($log,'28')!==false,'HTTP/curl failure retained without URL');
$reply=$ui->handle(array('control_id'=>'debug_toggle'));check(!DubDebug::enabled(),'disable persists flag');
check(strpos($reply['data']['post_action']['data']['defs'][0]['specific_def']['caption'],'Alice/yandex_dune_bridge.log')!==false,'disable identifies deliverable');
$before=file_get_contents($file);dub_debug('test',array('code'=>'after_disable'));dub_diagnostic($dir.'/tmp','service_ready');check(file_get_contents($file)===$before,'off appends no bytes and preserves existing journal');
unlink($file);dub_debug('test');check(!file_exists($file),'off never recreates removed journal');
check(DubDebug::enable(),'can re-enable');
$lock=fopen($dir.'/data/debug.lock','c');flock($lock,LOCK_EX);$at=microtime(true);check(!dub_debug('test') && microtime(true)-$at<1,'logger does not block playback on another logger');flock($lock,LOCK_UN);fclose($lock);
$f=fopen($file,'ab');$line="{\"event\":\"size_fixture\"}\n";fwrite($f,str_repeat($line,400000));fclose($f);
check(dub_debug('test',array('code'=>'after_compaction')),'oversized log remains writable');clearstatcache();check(filesize($file)<8*1024*1024,'single journal size is bounded');
$s=DubDebug::settings();$s['ino']='invalid';dub_write($dir.'/data/debug.json',$s);$before=file_get_contents($file);check(!dub_debug('test') && file_get_contents($file)===$before,'detached/replaced USB cannot receive log writes');
check(DubDebug::disable(),'can turn off with missing/replaced USB');
// A directory named like the log simulates a non-writable destination even under an admin test account.
unlink($file);mkdir($file);check(!DubDebug::enable() && !DubDebug::enabled(),'unwritable destination fails without enabling');rmdir($file);
echo 'TOTAL '.$checks." debug 3.0.7 checks passed\n";
