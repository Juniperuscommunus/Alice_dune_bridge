<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
require dirname(__FILE__).'/../plugin/lib/common.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/music10_io.php';
$f=fopen($argv[2],'wb');$waits=0;$r=m10_stream_file(array('music10_job'=>str_repeat('a',32)),$argv[1],'GET','',function($b)use($f){fwrite($f,$b);},function($at)use(&$waits){$waits++;usleep(30000);});fclose($f);$r['waits']=$waits;echo json_encode($r)."\n";
