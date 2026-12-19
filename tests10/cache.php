<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
require dirname(__FILE__).'/../plugin/lib/common.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/music10_io.php';
$tmp=$argv[1];dub_dir($tmp);$id=str_repeat('c',32);$file=$tmp.'/cache-'.$id.'.flac';$payload='fLaC'.str_repeat('123456789',30000);$length=strlen($payload);file_put_contents($file,substr($payload,0,131072));
dub_write($tmp.'/music10-job-'.$id.'.json',array('expires'=>time()+500));m10_save($tmp,$id,array('state'=>'downloading','bytes'=>131072,'length'=>$length,'ready'=>true,'codec'=>'flac','file'=>$file));
$out='';$waits=0;$r=m10_stream_file(array('music10_job'=>$id),$tmp,'GET','',function($b)use(&$out){$out.=$b;},function($at)use($tmp,$id,$file,$payload,$length,&$waits){$waits++;file_put_contents($file,substr($payload,131072),FILE_APPEND);m10_save($tmp,$id,array('state'=>'complete','bytes'=>$length,'length'=>$length,'ready'=>true,'codec'=>'flac','file'=>$file));});
if(!$r['complete'] || $out!==$payload || $waits!==1)throw new Exception('progressive cache prematurely ended or repeated bytes');
$part='';$r=m10_stream_file(array('music10_job'=>$id),$tmp,'GET','bytes=131000-132000',function($b)use(&$part){$part.=$b;});if($part!==substr($payload,131000,1001))throw new Exception('range across buffer boundary corrupt');
$head='';$r=m10_stream_file(array('music10_job'=>$id),$tmp,'HEAD','',function($b)use(&$head){$head.=$b;});if($head!=='')throw new Exception('HEAD leaked audio');
$bad=0;try{m10_stream_file(array('music10_job'=>$id),$tmp,'GET','bytes=999999999-');}catch(Exception$e){$bad++;}
echo json_encode(array('passed'=>true,'buffer_waits'=>$waits,'bytes'=>strlen($out),'range_exact'=>true,'head_no_body'=>true))."\n";
