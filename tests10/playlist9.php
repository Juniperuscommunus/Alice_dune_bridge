<?php
error_reporting(E_ALL);date_default_timezone_set('UTC');
class DunePluginFw {public static $instance;}
require dirname(__FILE__).'/../plugin/main.php';
require dirname(__FILE__).'/../plugin/lib/yandex.php';
require dirname(__FILE__).'/../plugin/lib/bridge.php';
class PlaylistUi9 extends DubPluginFw {function initPaths(){}function start($r=false){}}
$checks=0;function pl9($v,$name){global$checks;if(!$v)throw new Exception($name);$checks++;}
foreach(array('hifi','normal')as$mode){
 $dir=$argv[1].'/'.$mode;dub_dir($dir);$u=new PlaylistUi9();$u->tmp=$dir;$u->data=$dir;
 $u->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';
 $id=str_repeat('a',32);$g=str_repeat('b',32);$token=str_repeat('c',32);
 $q=array('id'=>$id,'hifi'=>$mode==='hifi','slots'=>array($g,str_repeat('d',32)),'ext'=>'bin','expires'=>time()+500);
 dub_write($dir.'/queue-'.$id.'.json',$q);
 dub_write($dir.'/active.json',array('generation'=>$g,'launch_token'=>$token,'kind'=>'playlist','url'=>$u->base.'playlist/'.$id.'.m3u','expires'=>time()+500,'start_index'=>1));
 $a=$u->play();pl9($a['handler_string_id']==='playlist_play','native music action');
 pl9($a['data']['start_index']===1 && strpos($a['data']['url'],'playlist/'.$id.'.m3u')!==false,'exact queue and replacement slot');
 pl9(!isset($a['data']['vod_info']) && !isset($a['data']['actions']) && !isset($a['data']['timer']),'no VOD OSD or seek interception');
 pl9($u->play()===null,'duplicate GUI delivery ignored');
 $body=dub_queue_body($q,'http://127.0.0.1');
 pl9((strpos($body,'engine:3')!==false)===($mode==='hifi'),'chosen decoder retained');
 pl9(strpos($body,'enable_seek:0')===false && strpos($body,'advert')===false,'native seek allowed');
 pl9(substr_count($body,'show_in_recent:0,save_watch_history:0')===2,'history suppression retained');
 $d=new DubDune($dir,dirname(__FILE__).'/../plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$d->musicPlayer=$mode;$d->selectSession('Track');
 $first=$d->reserve(array('codec'=>'flac','music10_job'=>str_repeat('e',32)));$queue=$d->queue['id'];$d->queueIndex=0;
 $musicBody=dub_queue_body($d->queue,'http://127.0.0.1');
 pl9(substr_count($musicBody,"#EXTINF:-1,\n")===0 && substr_count($musicBody,'#EXTINF:')===512,'every slot has a nonempty native label instead of a URL fallback');
 $second=$d->reserve(array('codec'=>'mp3'));
 pl9($d->queue['id']===$queue && $d->queue['ext']==='bin' && $second!==$first,'FLAC/MP3 keep one immutable native queue');
 pl9(count($d->queue['slots'])===512,'full long-test queue');
}
echo json_encode(array('passed'=>true,'checks'=>$checks,'hardware_tested'=>false))."\n";
