<?php
require dirname(__FILE__).'/../plugin/lib/common.php';require dirname(__FILE__).'/../plugin/lib/wire.php';
$expected=$argv[3];
try {
    $s=new DubWebSocket($argv[1],$argv[2],false,'',array('headers'=>array('Authorization: OAuth TEST_ONLY'),'protocols'=>array('v2')));
    $s->close();if($expected!=='good')exit(2);echo "verified\n";
} catch(Exception $e) {
    if($expected==='good' || !in_array($e->getMessage(),array('ws_connect','ws_certificate'),true)){echo 'unexpected '.$e->getMessage()."\n";exit(1);}
    echo "rejected before credentials\n";
}
