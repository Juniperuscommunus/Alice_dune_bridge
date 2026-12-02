<?php
require dirname(__FILE__).'/../plugin/lib/common.php';
require dirname(__FILE__).'/../plugin/lib/wire.php';
require dirname(__FILE__).'/../plugin/lib/queue_probe.php';
require dirname(__FILE__).'/../plugin/lib/ynison_probe.php';
$mode=$argv[3];
try {
    $ws=new DubWebSocket($argv[1],$argv[2],true,'',array('headers'=>array('Origin: https://music.yandex.ru','Authorization: OAuth TEST_ONLY'),
        'protocols'=>dub_yn_protocols('012345abcdef'),'ping_interval'=>20));
    if($mode!=='good') exit(2);
    $ws->send(dub_yn_registration('012345abcdef'));
    $until=microtime(true)+3;$found=false;
    while(microtime(true)<$until) {
        foreach($ws->poll() as $m) if(isset($m['playerState']['playerQueue']['playableList'][0]['playableId']) && $m['playerState']['playerQueue']['playableList'][0]['playableId']==='9223372036854775806') $found=true;
        if($found)break;usleep(10000);
    }
    $ws->close();if(!$found)exit(3);
} catch(Exception $e) {
    if($mode==='protocol' && $e->getMessage()==='ws_protocol') {echo "protocol rejected\n";exit(0);}
    if($mode==='auth' && $e->getMessage()==='ws_handshake' && $e->getCode()===401) {echo "auth rejected\n";exit(0);}
    echo "unexpected transport failure\n";exit(1);
}
echo "header transport passed\n";
