<?php
error_reporting(E_ALL);date_default_timezone_set('UTC');
class DunePluginFw {public static $instance;}
$plugin=getenv('M10_PLUGIN_ROOT');if(!$plugin)$plugin=dirname(__FILE__).'/../plugin';
require $plugin.'/main.php';
class ReceiptUi8 extends DubPluginFw {function initPaths(){}function start($r=false){}}
$u=new ReceiptUi8();$u->tmp=$argv[1];$u->data=$u->tmp;$u->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';dub_dir($u->tmp);
$q=str_repeat('a',32);$g=str_repeat('b',32);$token=str_repeat('c',32);
dub_write($u->tmp.'/queue-'.$q.'.json',array('id'=>$q,'slots'=>array($g),'ext'=>'bin','expires'=>time()+100));
dub_write($u->tmp.'/active.json',array('generation'=>$g,'launch_token'=>$token,'url'=>$u->base.'playlist/'.$q.'.m3u','kind'=>'playlist','start_index'=>0,'expires'=>time()+100));
dub_write($u->tmp.'/active.used',$g);
$a=$u->play();
if(!is_array($a) || $a['handler_string_id']!=='playlist_play')throw new Exception('fresh GUI reopen receipt rejected after advance marked generation used');
if($u->play()!==null || file_get_contents($u->tmp.'/active.used')!==$token)throw new Exception('duplicate GUI launch was not rejected');
echo json_encode(array('passed'=>true,'fresh_receipt_accepted'=>true,'duplicate_ignored'=>true))."\n";
