<?php
function dub_get($a,$k,$d=null){return isset($a[$k])?$a[$k]:$d;}
$events=array();function dub_debug($e,$v){global$events;$events[]=array($e,$v);}
class DubHttpException extends Exception {public $status=403;}
require dirname(__FILE__).'/../plugin/lib/music10_format.php';
class Downgrade8 {
 public $calls=array(),$wrapped=true;
 function track($id,$codec){$this->calls[]=$codec;return array('codec'=>$codec==='flac-mp4' && $this->wrapped?'flac-mp4':'mp3','url'=>'https://sensitive.example/token=secret');}
}
$y=new Downgrade8();$r=m10_resolve_track($y,'1');
if($r['codec']!=='flac-mp4' || $y->calls!==array('flac','flac-mp4'))throw new Exception('MP3 downgrade bypassed lossless candidate');
$y=new Downgrade8();$y->wrapped=false;$r=m10_resolve_track($y,'1');
if($r['codec']!=='mp3' || $y->calls!==array('flac','flac-mp4','mp3'))throw new Exception('fallback before all lossless candidates');
if(strpos(json_encode($events),'secret')!==false)throw new Exception('URL leaked');
echo json_encode(array('passed'=>true,'silent_downgrade_rejected'=>true,'wrapped_lossless_reached'=>true,'mp3_fallback_last'=>true))."\n";
