<?php
require dirname(__FILE__).'/../plugin/lib/common.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/music10_io.php';
$tmp=$argv[1];dub_dir($tmp.'/firmware/bin');dub_dir($tmp.'/firmware_ext/php');$realtek=$tmp.'/firmware/bin/php-cgi';$amlogic=$tmp.'/firmware_ext/php/php-cgi';
file_put_contents($realtek,'test');chmod($realtek,0700);$paths=m10_php_candidates('', $tmp, $realtek);
if(!$paths || $paths[0]!==$realtek)throw new Exception('active PHP on alternate layout not preferred');
file_put_contents($amlogic,'test');chmod($amlogic,0700);$paths=m10_php_candidates('', $tmp, $amlogic);if($paths[0]!==$amlogic)throw new Exception('firmware_ext interpreter not supported');
$j=new M10Jobs($tmp,$tmp,'');$id=str_repeat('d',32);m10_save($tmp,$id,array('state'=>'queued','created'=>microtime(true)-11));$s=$j->poll($id);if($s['code']!=='M10_WORKER_NO_ACK')throw new Exception('worker start has no explicit timeout');
echo json_encode(array('passed'=>true,'active_runtime_preferred'=>true,'alternate_layout_supported'=>true,'worker_ack_timeout'=>true))."\n";
