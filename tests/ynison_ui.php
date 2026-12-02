<?php
date_default_timezone_set('UTC');
define('PLUGIN_OP_GET_FOLDER_VIEW','folder');define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','next');define('PLUGIN_OP_HANDLE_USER_INPUT','input');define('PLUGIN_FOLDER_VIEW_CONTROLS','controls');
class DunePluginFw {public static $instance;function get_out_type_code($op){return 'test';}}
require_once dirname(__FILE__).'/../plugin/main.php';
class YnUI extends DubPluginFw {public $requests=array(),$testStatus=array();function start($restart=false){}function request($op,$id=''){$this->requests[]=$op;}function status(){return $this->testStatus;}}
$tmp=$argv[1];dub_dir($tmp);$checks=0;
function yu_check($ok,$why){global $checks;if(!$ok){fwrite(STDERR,$why."\n");exit(1);}$checks++;}
$ui=new YnUI();$ui->tmp=$tmp;$ui->data=$tmp;
yu_check(count($ui->rootDefs())===6,'Normal settings unchanged');
$d=$ui->handle(array('control_id'=>'ynison_probe_open'));
yu_check($ui->requests===array('ynison_probe_start'),'Only explicit opening starts observer');
yu_check($d['handler_string_id']==='show_dialog' && $d['data']['close_by_return']===false,'Persistent native dialog');
yu_check(strpos(json_encode($d),'10')!==false,'Opening explicitly instructs waiting');
$defs=$d['data']['defs'];$last=end($defs);yu_check($last['specific_def']['push_action']['params']['control_id']==='ynison_probe_close','Explicit OK');
file_put_contents($tmp.'/ynison-probe.json',json_encode(array('code'=>'YN_UNVERIFIED_CANDIDATE','current_track'=>'10','next_track'=>'20','frames'=>1,
    'access_token'=>'TEST_PRIVATE','redirectTicket'=>'TEST_PRIVATE','raw_frame'=>'TEST_PRIVATE')));
$r=$ui->handle(array('control_id'=>'ynison_probe_refresh'));
yu_check($r['handler_string_id']==='reset_controls' && count($ui->requests)===1,'Refresh cached state without restarting');
yu_check(strpos(json_encode($r),'TEST_PRIVATE')===false && strpos(json_encode($r),'20')!==false,'No private fields in output');
$ui->testStatus=array('ynison_probe_code'=>'YN_STORAGE_FAILED');$r=$ui->handle(array('control_id'=>'ynison_probe_refresh'));
yu_check(strpos(json_encode($r), 'YN_UNVERIFIED_CANDIDATE')===false,'Storage failure overrides stale report');
$close=$ui->handle(array('control_id'=>'ynison_probe_close'));
yu_check($ui->requests===array('ynison_probe_start','ynison_probe_stop') && $close['handler_string_id']==='close_dialog_and_run','OK stops observer and closes');
echo json_encode(array('ynison_ui_checks'=>$checks,'passed'=>true))."\n";
