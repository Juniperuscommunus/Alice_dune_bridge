<?php
require dirname(__FILE__).'/persistent_hifi.php';
$oldChecks=$checks;require_once $base.'/plugin/lib/scenarios.php';
class DunePluginFw {public static $instance;}
require $base.'/plugin/main.php';
class UpdateUI extends DubPluginFw {public $starts=0;function start($restart=false){$this->starts++;}}
$ui=new UpdateUI();$ui->data=$dir.'/update-ui';$ui->tmp=$ui->data;$ui->root=$base.'/plugin';dub_dir($ui->data);
dub_config_patch($ui->data,array('autostart'=>false));
dub_write($ui->tmp.'/status.json',array('account'=>true,'bridge'=>true,'service'=>true,'updated'=>time(),'stations'=>array(array('id'=>'midi','name'=>'Midi'))));
$defs=$ui->accountDefs();$ids=array();foreach($defs as$def)$ids[]=dub_get($def,'name','');
check(in_array('bridge_connect',$ids,true) && in_array('bridge_disconnect',$ids,true),'both bridge buttons present beside status while bridge is active');
$ui->handle(array('control_id'=>'bridge_disconnect'));$requests=glob($ui->tmp.'/request-*.json');$off=dub_read($requests[0]);
check(count($requests)===1 && $off['op']==='bridge_disconnect','remote-control off button sends existing asynchronous disconnect command');
$ui->handle(array('control_id'=>'bridge_connect'));$found=false;foreach(glob($ui->tmp.'/request-*.json')as$p)if(dub_get(dub_read($p),'op')==='bridge_connect')$found=true;
$config204=$ui->config();check($found && !$config204['autostart'],'manual bridge controls do not change disabled autostart');
// Real bridge logic after the native player has already been stopped by user.
$tmp204=$dir.'/stop204';dub_dir($tmp204);dub_dir($dir.'/stop204-data');
$d204=new DubDune($tmp204,$base.'/plugin');$d204->configureHifi($probe);$h204=new NativeAdapter();$h204->d=$d204;$d204->http=$h204;
$j204=new PreparedJobs($tmp204,$base.'/plugin');$d204->audioJobs=$j204;$y204=new MusicAdapter();$y204->codec='mp3';$vol204=array();
$b204=new DubBridge($d204,$y204,function($p)use(&$vol204){$vol204[]=$p;},$dir.'/stop204-data',$tmp204,'midi');
$b204->update(state('9000'));$b204->connect();$j204->ready($b204->loadingJob);step($b204);step($b204);$h204->s['playback_position']='1';step($b204);
check($b204->enabled && $b204->muted,'bridge active before physical Stop');
$h204->s=array('protocol_version'=>'6','player_state'=>'navigator');$beforeCommands=count($h204->commands);
$applied=dub_apply_bridge_command(array('action'=>'disconnect','source'=>'button'),$b204,true,true);
check($applied==='SCENARIO_DISCONNECT_APPLIED' && !$b204->enabled,'off command disables bridge even after native playback has stopped');
$stops=0;foreach(array_slice($h204->commands,$beforeCommands)as$cmd)if($cmd['cmd']==='playback_action' && $cmd['action']==='stop')$stops++;
check($stops===0 && $h204->launches===1,'off after Stop neither relaunches nor stops unrelated playback');
$lastVolume=end($vol204);check(dub_get($lastVolume,'volume')===0.6,'off after Stop restores saved Station volume');
echo 'TOTAL '.($checks-$oldChecks)." update 2.0.7 checks passed\n";
