<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/yandex.php';require $base.'/plugin/lib/music10_io.php';
$tmp=$argv[1];dub_dir($tmp);$id=str_repeat('a',32);$url=$argv[2];$codec=$argv[3];$job=array('track'=>'123','duration'=>32,'expires'=>time()+600);dub_write($tmp.'/music10-job-'.$id.'.json',$job);
$resolve=function()use($url,$codec){return array('url'=>$url,'codec'=>$codec);};$d=new M10Download($tmp,$base.'/plugin',$id,$job,$resolve,null,function($url){});$d->sleep=function($s){};
$ok=$d->run();$s=m10_state($tmp,$id);echo json_encode(array('ok'=>$ok,'state'=>$s['state'],'code'=>dub_get($s,'code',''),'bytes'=>dub_get($s,'bytes',0),'length'=>dub_get($s,'length',0),'ready'=>dub_get($s,'ready',false),'retries'=>dub_get($s,'retries',0),'file'=>dub_get($s,'file','')))."\n";
