<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/stream_status.php';
class DunePluginFw {public static $instance;}
require $base.'/plugin/main.php';
$dir=str_replace('\\','/',$argv[1]);dub_dir($dir.'/data');dub_dir($dir.'/tmp');putenv('FS_PREFIX='.$dir.'/system');
$root=$dir.'/system/tmp/mnt/storage/FIRST';$other=$dir.'/system/tmp/mnt/storage/SECOND';dub_dir($root.'/Logs');dub_dir($other);
DubDebug::init($dir.'/data',$dir.'/tmp');$checks=0;function check($ok,$why){global $checks;if(!$ok)throw new Exception('FAIL '.$why);$checks++;}
dub_config_patch($dir.'/data',array('autostart'=>false,'station'=>'midi'));
$selection=DubDebug::selectFolder($root,$root.'/Logs');$path=DubDebug::path();
check(!DubDebug::enabled() && strpos(str_replace('\\','/',$path),'/Logs/yandex_dune_bridge.log')!==false,'selecting folder preserves disabled mode and uses exact folder');
$c=dub_read($dir.'/data/config.json');check($c['station']==='midi' && $c['autostart']===false,'journal selection preserves account-independent preferences');
check(DubDebug::enable(),'selected folder can enable logging');dub_debug('radio_source',array('phase'=>'source_updated','sha256'=>'0123456789abcdef'));
check(is_file($path) && strpos(file_get_contents($path),'source_updated')!==false,'journal is written to chosen folder');
$session=DubDebug::settings();$session['dev']='previous-boot';dub_write($dir.'/data/debug.json',$session);
check(!DubDebug::rootAvailable($session) && DubDebug::resumeSelected() && DubDebug::rootAvailable(DubDebug::settings()) && DubDebug::path()===$path,'worker startup rebinds the same chosen mount after reboot');
check(DubDebug::disable() && DubDebug::path()===$path,'folder persists after disabling');
$bad=$selection;$bad['root'].='-disconnected';$bad['folder']=$bad['root'].'/Logs';dub_config_patch($dir.'/data',array('debug_location'=>$bad));
check(!DubDebug::enable() && DubDebug::$lastError==='LOG_FOLDER_UNAVAILABLE','unavailable selection never falls back to another disk');
dub_config_patch($dir.'/data',array('debug_location'=>$selection));check(DubDebug::enable(),'selection can be enabled again');
$second=DubDebug::selectFolder($other,$other);$secondPath=DubDebug::path();check(DubDebug::enabled() && $secondPath!==$path,'folder can change while logging stays enabled');
$before=filesize($path);dub_debug('stream_error',array('phase'=>'playlist','http_status'=>403,'curl_code'=>0));clearstatcache();check(filesize($path)===$before && is_file($secondPath),'new records only go to new folder');
$caught=false;try{DubDebug::selectFolder($root,$dir.'/data');}catch(Exception $e){$caught=true;}check($caught,'folder outside mounted storage is rejected');
$ui=new DubPluginFw();$ui->root=$base.'/plugin';$ui->data=$dir.'/data';$ui->tmp=$dir.'/tmp';
check(strpos($ui->stageText(array('stage'=>'waiting_next')),'12')!==false,'next-song wait has a meaningful UI message');
$defs=$ui->rootDefs();$last=end($defs);check(count($defs)===6 && $last['name']==='debug_folder','settings expose the folder selector');
$dialog=$ui->handle(array('control_id'=>'debug_folder'));check($dialog['handler_string_id']==='show_dialog','folder selector opens a native dialog');
$state=dub_read($dir.'/tmp/debug-folder-ui.json');check(count($state['items'])===2,'folder selector enumerates both mounted disks');
$ui->handle(array('control_id'=>'debug_folder_open','folder_index'=>0));$state=dub_read($dir.'/tmp/debug-folder-ui.json');check($state['folder']!=='','directory button navigates within selected disk');
$reply=$ui->handle(array('control_id'=>'debug_folder_choose'));check($reply['handler_string_id']==='show_dialog' && DubDebug::enabled(),'choose folder validates write access and retains enabled state');
DubDebug::disable();
$g=str_repeat('a',32);dub_stream_status($dir.'/tmp',$g,'HEAD','network',403,0,false,0,'playlist');dub_stream_status($dir.'/tmp',$g,'GET','data',200,123,true,0,'music_range');
$head=dub_read($dir.'/tmp/stream-probe-'.$g.'.json');$get=dub_read($dir.'/tmp/stream-'.$g.'.json');$error=dub_read($dir.'/tmp/stream-error-'.$g.'.json');
check($head['http']===403 && $get['bytes']===123 && $error['method']==='HEAD','HEAD failure, GET progress and error record are independent');
check(strpos(file_get_contents($dir.'/tmp/stream-error-'.$g.'.json'),'ticket')===false,'shared stream status contains no signed upstream URL');
echo 'TOTAL '.$checks." journal folder/status 3.1.8 checks passed\n";
