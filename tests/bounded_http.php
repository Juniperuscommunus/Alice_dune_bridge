<?php
error_reporting(0);ini_set('display_errors','0');ini_set('log_errors','0');putenv('PHP_DEBUG');
require_once dirname(__FILE__).'/../plugin/lib/common.php';
require_once dirname(__FILE__).'/../plugin/lib/yandex.php';
$base=getenv('TEST_HTTP_BASE');$tmp=getenv('TEST_TMP');$checks=0;
function bh_check($ok,$message) { global $checks;if(!$ok){fwrite(STDERR,$message."\n");exit(1);}$checks++; }
$h=new DubHttp($tmp.'/test-cookies.txt',dirname(__FILE__).'/../plugin/certs/cacert.pem');
$h->maxResponse=1024;
bh_check($h->request('GET',$base.'/small.txt')==='ok','Small bounded response');
bh_check(strlen($h->request('GET',$base.'/exact.txt'))===1024,'Exact size bound');
try { $h->request('GET',$base.'/large.txt');bh_check(false,'Expected response limit'); }
catch(Exception $e) { bh_check($e->getMessage()==='response_limit','Oversized response fails safely'); }
$h->maxResponse=0;
bh_check(strlen($h->request('GET',$base.'/large.txt'))===1025,'Default response behavior unchanged');
$h->maxResponse=1024;$pumps=0;
DubHttp::$pump=function() use (&$pumps) { $pumps++; };
$h->request('GET',$base.'/small.txt');
bh_check($pumps>0,'Existing connection pump still runs');
DubHttp::$pump=function() { DubHttp::$cancel=true; };
try { $h->request('GET',$base.'/small.txt');bh_check(false,'Expected cancellation'); }
catch(Exception $e) { bh_check(DubHttp::$cancel,'Existing stop cancellation retained'); }
DubHttp::$cancel=false;DubHttp::$pump=null;
echo json_encode(array('bounded_http_checks'=>$checks,'passed'=>true))."\n";
