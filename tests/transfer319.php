<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/music_stream.php';
$dir=$argv[1];dub_dir($dir.'/data');dub_dir($dir.'/tmp');dub_dir($dir.'/journal');$root=realpath($dir.'/journal');$st=stat($root);DubDebug::init($dir.'/data',$dir.'/tmp');
dub_write($dir.'/data/debug.json',array('enabled'=>true,'session'=>'transfer-test','root'=>$root,'folder'=>$root,'dev'=>(string)$st['dev'],'ino'=>(string)$st['ino']));
class TransferSource319 {public $fail=false;function cancelled(){return false;}function read($a,$n){if($this->fail)throw new Exception('music_range_response_28_206');return str_repeat('x',$n);}}
$p=array('header'=>base64_encode(str_repeat('H',42)),'codec'=>'flac','segments'=>array(array('source'=>0,'output'=>42,'length'=>1000)));
$source=new TransferSource319();$traces=array();$trace=function($c,$h,$n,$seek=false,$curl=0,$phase='transfer')use(&$traces){$traces[]=array($c,$h,$n,$phase);};
// flush() sends output immediately in this path; observe the result via the test runner capture.
dub_music_transfer($p,$source,array(0,1041,false),$trace);$source->fail=true;dub_music_transfer($p,$source,array(0,1041,false),$trace);
$rows=array();foreach(explode("\n",file_get_contents($root.'/'.DubDebug::LOG))as$l){$v=json_decode($l,true);if(dub_get($v,'event')==='music_transfer')$rows[]=$v['fields'];}
if(count($rows)!==2 || $rows[0]['sent_bytes']!==1042 || !$rows[0]['complete'] || $rows[1]['sent_bytes']!==42 || $rows[1]['complete'] || $rows[1]['code']!=='music_range_response_28_206')throw new Exception('FAIL final byte counts distinguish full FLAC from header-only response');
if(count($traces)!==3 || $traces[2][0]!=='network' || $traces[2][2]!==42)throw new Exception('FAIL range error records actual bytes sent');
echo "\nTOTAL 2 real transfer diagnostic checks passed\n";
