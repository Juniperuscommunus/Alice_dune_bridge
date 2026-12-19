<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
require dirname(__FILE__).'/../plugin/lib/common.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/music10_io.php';
$root=dirname(__FILE__).'/../plugin';$tmp=$argv[1];dub_dir($tmp.'/data');dub_dir($tmp.'/tmp');$j=new M10Jobs($tmp.'/tmp',$tmp.'/data',$root);
$id=$j->begin(array('id'=>'123','duration'=>180));$until=microtime(true)+8;$cover=false;$failed=false;
do{$s=$j->poll($id);$failed=dub_get($s,'state')==='failed';$cover=is_file($j->tmp.'/music10-cover-'.$id.'.json');if($failed && $cover)break;usleep(100000);}while(microtime(true)<$until);
if(!$failed || !$cover || empty($s['pid']))throw new Exception('portable worker did not launch/ack/complete without firmware fixed paths');
if(dub_get($s,'code')==='M10_WORKER_NO_ACK')throw new Exception('worker paths lost');
$j->cancel($id);echo json_encode(array('passed'=>true,'audio_php_started'=>true,'missing_account_reported'=>true,'cover_independent'=>true))."\n";
