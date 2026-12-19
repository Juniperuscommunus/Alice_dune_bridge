<?php
/* No filesystem or network dependency: exercise the exact production resolver. */
function dub_get($a,$k,$default=null){return isset($a[$k])?$a[$k]:$default;}
$events=array();function dub_debug($event,$fields){global$events;$events[]=array($event,$fields);}
class DubHttpException extends Exception {public $status=403;}
require dirname(__FILE__).'/../plugin/lib/music10_format.php';
class FormatY6 {
 public $calls=array(),$mode='flac';
 function track($track,$codec){$this->calls[]=$codec;if(($codec!=='mp3' && $this->mode==='fallback') || ($codec==='flac' && $this->mode==='wrapped'))throw new DubHttpException('sensitive.example/auth?token=secret');if($this->mode==='failure')throw new Exception('sensitive.example/auth?token=secret');return array('codec'=>$this->mode==='fallback'?'mp3':($this->mode==='wrapped'?'flac-mp4':$this->mode),'url'=>'https://sensitive.example/file');}
}
foreach(array('flac','flac-mp4','wrapped','fallback')as$mode){$y=new FormatY6();$y->mode=$mode;$r=m10_resolve_track($y,'123');$expected=$mode==='fallback'?'mp3':($mode==='wrapped'?'flac-mp4':$mode);$order=$mode==='fallback'?array('flac','flac-mp4','mp3'):(in_array($mode,array('wrapped','flac-mp4'),true)?array('flac','flac-mp4'):array('flac'));if($r['codec']!==$expected || $y->calls!==$order)throw new Exception('FLAC priority or fallback changed');}
$y=new FormatY6();$y->mode='failure';try{m10_resolve_track($y,'123');throw new Exception('missing failure');}catch(Exception$e){if($e->getMessage()==='missing failure')throw $e;}
$text=json_encode($events);if(strpos($text,'secret')!==false || strpos($text,'sensitive.example')!==false || strpos($text,'HTTP_403')===false)throw new Exception('diagnostic leaked a URL or lost HTTP status');
echo json_encode(array('passed'=>true,'flac_first'=>true,'flac_mp4_preserved'=>true,'mp3_fallback_only'=>true,'diagnostic_without_urls'=>true))."\n";
