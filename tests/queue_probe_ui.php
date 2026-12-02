<?php
date_default_timezone_set('UTC');
define('PLUGIN_OP_GET_FOLDER_VIEW','folder');define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','next');define('PLUGIN_OP_HANDLE_USER_INPUT','input');define('PLUGIN_FOLDER_VIEW_CONTROLS','controls');
class DunePluginFw { public static $instance;function get_out_type_code($op) { return 'test'; } }
require_once dirname(__FILE__).'/../plugin/main.php';
class QueueUI extends DubPluginFw {
    public $requests=array(),$testStatus=array();
    function start($restart=false) {}
    function request($op,$id='') { $this->requests[]=$op; }
    function status() { return $this->testStatus; }
}
$dir=$argv[1];dub_dir($dir);$ui=new QueueUI();$ui->data=$dir;$ui->tmp=$dir;$checks=0;
function qu_check($ok,$message) { global $checks;if(!$ok){fwrite(STDERR,$message."\n");exit(1);}$checks++; }
qu_check(count($ui->rootDefs())===6,'Normal settings remain account/station and autostart');
$open=$ui->handle(array('control_id'=>'queue_probe_open'));
qu_check($ui->requests===array('queue_probe_start'),'Only explicit hidden opening requests diagnostic');
qu_check($open['handler_string_id']==='show_dialog' && $open['data']['close_by_return']===false,'Persistent SDK dialog');
$defs=$open['data']['defs'];$last=end($defs);
qu_check($last['specific_def']['push_action']['params']['control_id']==='queue_probe_close','Explicit OK closes diagnostic');
file_put_contents($dir.'/queue-probe.json',json_encode(array('code'=>'QUEUE_CANDIDATE_ONLY','queue_count'=>2,'scanned'=>1,'matches'=>0,
    'candidates'=>array(array('current_track'=>'10','next_track'=>'20','secret'=>'TEST_PRIVATE')),
    'access_token'=>'TEST_PRIVATE','raw_api_body'=>'TEST_PRIVATE')));
$refresh=$ui->handle(array('control_id'=>'queue_probe_refresh'));
qu_check($refresh['handler_string_id']==='reset_controls','Refresh reads cached result');
qu_check(count($ui->requests)===1,'Refresh does not start a second probe');
qu_check(strpos(json_encode($refresh),'TEST_PRIVATE')===false,'Unknown private fields never reach GUI');
qu_check(strpos(json_encode($refresh),'20')!==false,'Numeric candidate can be reviewed');
$ui->testStatus=array('queue_probe_code'=>'QUEUE_STORAGE_FAILED');
$failed=$ui->handle(array('control_id'=>'queue_probe_refresh'));
qu_check(strpos(json_encode($failed),'QUEUE_CANDIDATE_ONLY')===false,'Storage failure cannot present stale correlation as current');
$close=$ui->handle(array('control_id'=>'queue_probe_close'));
qu_check($close['handler_string_id']==='close_dialog_and_run','OK uses existing SDK close action');
qu_check($ui->requests===array('queue_probe_start','queue_probe_stop'),'OK cancels only the diagnostic');
unlink($dir.'/queue-probe.json');
echo json_encode(array('queue_probe_ui_checks'=>$checks,'passed'=>true))."\n";
