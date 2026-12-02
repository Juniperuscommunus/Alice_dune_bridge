<?php
require dirname(dirname(__FILE__)).'/plugin/lib/common.php';
require dirname(dirname(__FILE__)).'/plugin/lib/yandex.php';
$count=0; DubHttp::$pump=function() use (&$count) { $count++; };
$h=new DubHttp($argv[2].'/cookies.txt',dirname(dirname(__FILE__)).'/plugin/certs/cacert.pem');
$body=$h->request('GET',$argv[1]);
if($count<1 || strlen($body)!==65792) exit(1);
DubHttp::$cancel=true;
try { $h->request('GET',$argv[1]); exit(2); } catch(Exception $e) {}
echo "HTTP progress pump and cancellation: OK\n";
