<?php
require dirname(__FILE__).'/dialogs202.php';
$before=$checks;
foreach(array('bridge_connect','bridge_disconnect') as $op) {
    $reply=$ui->handle(array('control_id'=>$op));
    check($reply['handler_string_id']==='reset_controls','command shows feedback controls');
    $names=array();foreach($reply['data']['defs'] as $def)$names[]=dub_get($def,'name','');
    check($names===array('','details','dialog_ok'),'feedback contains only hint, State and OK');
    $hint=$reply['data']['defs'][0]['specific_def']['caption'];
    check(strpos($hint,'«Состояние»')!==false && strpos($hint,'Обновить')===false,'hint matches available State button');
    check($reply['data']['initial_sel_ndx']===1,'State button has initial focus');
    $found=false;foreach(glob($dir.'/request-*.json') as $file)if(dub_get(dub_read($file),'op')===$op)$found=true;
    check($found,'original asynchronous bridge command is still submitted');
}
$stateReply=$ui->handle(array('control_id'=>'details'));
check($stateReply['handler_string_id']==='show_dialog' && dub_get(end($stateReply['data']['defs']),'name')==='dialog_ok','feedback State opens existing status dialog');
$closed=$ui->handle(array('control_id'=>'dialog_ok'));check($closed['handler_string_id']==='close_dialog_and_run','feedback OK uses existing close action');
echo 'TOTAL '.($checks-$before)." bridge feedback 2.0.9 checks passed\n";
