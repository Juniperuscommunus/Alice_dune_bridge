<?php
require dirname(dirname(__FILE__)).'/plugin/lib/common.php';
require dirname(dirname(__FILE__)).'/plugin/lib/wire.php';
$ws=new DubWebSocket($argv[1],$argv[2],true);
$ws->send(array('conversationToken'=>'synthetic-device-token','id'=>dub_uuid(),'payload'=>array('command'=>'softwareVersion'),'sentTime'=>round(microtime(true)*1000)));
$until=microtime(true)+3; $found=false;
while(microtime(true)<$until) { foreach($ws->poll() as $m) if(isset($m['state']['playerState']['id']) && $m['state']['playerState']['id']==='123456789012345678' && isset($m['extra']['appState']) && strlen($m['extra']['appState'])===262144) $found=true; if($found) break; usleep(10000); }
$ws->close(); if(!$found) exit(1); echo "WebSocket TLS handshake and state: OK\n";
