<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php';
class DunePluginFw { public static $instance; }
require $base.'/plugin/main.php';
class Ui20 extends DubPluginFw { function start($restart=false) {} }
$ui=new Ui20(); $dir=$argv[1]; dub_dir($dir); $ui->tmp=$dir; $ui->data=$dir; $ui->root=$base.'/plugin';
$checks=0; function check($v,$why) { global $checks; if(!$v) throw new Exception('FAIL '.$why); $checks++; }
$root=$ui->rootDefs(); check(count($root)===6 && $root[2]['name']==='information' && $root[4]['name']==='debug_toggle','root has account, autostart, information');
dub_write($dir.'/status.json',array('service'=>true,'updated'=>time(),'version'=>DUB_VERSION,'account'=>true,'display_login'=>'Тестовый аккаунт','stations'=>array(array('id'=>'test-midi','name'=>'Миди')), 'local_connected'=>true,'scenario_live_ready'=>true,'bridge'=>true,'stage'=>'playing','format'=>'aac-adts','pid'=>12345,'station_track'=>'99999','scenario_checks'=>999));
$defs=$ui->accountDefs(); $names=array(); foreach($defs as $d) $names[]=dub_get($d,'name','');
check(count($defs)===9 && $names===array('','','station_select','music_player','','details','bridge_connect','bridge_disconnect','logout'),'authenticated window includes the decoder choice and existing controls');
check(strpos(json_encode($defs),DUB_VERSION)!==false && strpos(json_encode($defs),'12345')===false,'account displays release, no process diagnostics');
$dialog=$ui->handle(array('control_id'=>'account')); check($dialog['data']['close_by_return']===true && count($dialog['data']['defs'])===9 && !isset($dialog['data']['timer']),'account closes with Return and does not flicker on timer');
$info=$ui->handle(array('control_id'=>'information')); check($info['data']['close_by_return']===true,'information closes with Return');
$infoText=''; foreach($info['data']['defs'] as $d) $infoText.=dub_get($d['specific_def'],'caption','');
foreach(array('Подключение к Дуне','Отключение от Дуни','Подключись к Дуне','Отключись от Дуни','ничего не делай!','ничего не делай?') as $needle) check(strpos($infoText,$needle)!==false,'exact scenario field: '.$needle);
$status=$ui->handle(array('control_id'=>'details')); check($status['data']['close_by_return']===true && strpos(json_encode($status['data']['defs']),'dialog_ok')===false,'status closes with explicit OK');
$encoded=json_encode($status); foreach(array('PID','12345','99999','errno','SCENARIO_READY','signed.invalid') as $needle) check(strpos($encoded,$needle)===false,'status does not expose '.$needle);
check(strpos($encoded,'status-green.png')!==false && strpos($encoded,'details_refresh')!==false,'status has colored indicators and refresh');
$refresh=$ui->handle(array('control_id'=>'details_refresh')); check(strpos(json_encode($refresh['data']['defs']),'dialog_ok')===false && !isset($refresh['data']['timer']),'manual refresh stays open and preserves OK');
check(dub_get($ui->handle(array('control_id'=>'dialog_ok')),'handler_string_id')==='close_dialog_and_run','OK uses SDK close');
dub_write($dir.'/status.json',array('service'=>true,'updated'=>time()-120,'account'=>true,'bridge'=>true,'stage'=>'playing','local_connected'=>true,'scenario_live_ready'=>true));
check(strpos(json_encode($ui->detailDefs()),'status-green.png')!==false,'stored account remains available during reconnection');
$stale=$ui->detailDefs(); check(strpos($stale[2]['specific_def']['caption'],'status-yellow.png')!==false,'stale Station snapshot cannot claim connected');
dub_config_patch($dir,array('autostart'=>false)); $ui->handle(array('control_id'=>'station_select','station_select'=>'unknown')); check(dub_get($ui->config(),'autostart')===false,'station selection cannot re-enable autostart');
echo 'TOTAL '.$checks." UI 3.1.8 checks passed\n";
