<?php
error_reporting(E_ALL);date_default_timezone_set('UTC');
class DunePluginFw {public static $instance;}
require dirname(__FILE__).'/../plugin/main.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/bridge.php';
class PlayerUi6 extends DubPluginFw {function initPaths(){}function start($r=false){}}
$u=new PlayerUi6();$u->tmp=$argv[1];$u->data=$argv[1];$u->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';dub_dir($u->tmp);
$id=str_repeat('a',32);$g=str_repeat('b',32);$q=array('id'=>$id,'slots'=>array($g),'ext'=>'bin','expires'=>time()+500,'titles'=>array('Title'));
foreach(array('normal','hifi')as$mode){$q['hifi']=$mode==='hifi';dub_write($u->tmp.'/queue-'.$id.'.json',$q);$v=$u->vodInfo($id.':0');$url=$v['series'][0]['playback_url'];$body=dub_queue_body($q,'http://127.0.0.1');if((strpos($url,'engine:3')!==false)!==($mode==='hifi') || (strpos($body,'engine:3')!==false)!==($mode==='hifi'))throw new Exception('forced wrong decoder');if(strpos($url,'show_in_recent:0,save_watch_history:0')===false || empty($v['advert_mode']))throw new Exception('history or quiet mode lost');
$d=new DubDune($u->tmp,dirname(__FILE__).'/../plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$d->musicPlayer=$mode;$d->selectSession('Track');if(!$d->nativeQueue || $d->hifi!==($mode==='hifi'))throw new Exception('queue decoder mismatch');}
$u->handle(array('control_id'=>'music_player','music_player'=>'normal'));if(dub_get($u->config(),'music_player')!=='normal')throw new Exception('ordinary preference not saved');$u->handle(array('control_id'=>'music_player','music_player'=>'bad'));if(dub_get($u->config(),'music_player')!=='normal')throw new Exception('invalid setting changed decoder');
$s=array('protocol_version'=>'6','player_state'=>'navigator','product_id'=>'realtek-fixture','firmware_version'=>'261205_0347_r25');$r=DubDune::assess($s);if($r['code']!=='DUNE_READY')throw new Exception('r25 capability rejected');$s['firmware_version']='220101_0000_r21';$r=DubDune::assess($s);if($r['code']!=='DUNE_FIRMWARE_OLD')throw new Exception('firmware guard lost');
echo json_encode(array('passed'=>true,'ordinary_engine3_omitted'=>true,'hifi_preserved'=>true,'native_queue_both_modes'=>true,'old_firmware_still_blocked'=>true,'realtek_hardware_tested'=>false))."\n";
