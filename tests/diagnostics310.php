<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/data');dub_dir($dir.'/tmp');dub_dir($dir.'/usb');dub_dir($dir.'/usb/Alice');
$root=realpath($dir.'/usb');$stat=stat($root);DubDebug::init($dir.'/data',$dir.'/tmp');
dub_write($dir.'/data/debug.json',array('enabled'=>true,'session'=>'test','root'=>$root,'dev'=>(string)$stat['dev'],'ino'=>(string)$stat['ino']));
$path=$root.'/Alice/yandex_dune_bridge.log';$checks=0;
function dcheck310($ok,$why){global $checks;if(!$ok)throw new Exception('FAIL '.$why);$checks++;}
file_put_contents($path,str_repeat("old debug data\n",500000));
dub_debug('service_start',array('php'=>PHP_VERSION,'mode'=>'boot'));clearstatcache();
dcheck310(filesize($path)<=262144,'old multi-megabyte log is immediately reduced below 256 KiB');
$before=filesize($path);for($i=0;$i<10000;$i++)dub_debug('dune_probe',array('code'=>'DUNE_HTTP_CONNECT','port'=>80));clearstatcache();
dcheck310(filesize($path)-$before<1000,'ten thousand identical probes produce one compact record');
$before=filesize($path);for($i=0;$i<1000;$i++)dub_debug('http_result',array('response'=>str_repeat('x',10000)));clearstatcache();
dcheck310(filesize($path)===$before,'verbose API diagnostics are excluded entirely');
for($i=0;$i<1500;$i++)dub_debug('hls_error',array('code'=>'HLS_TEST_'.$i,'bytes'=>$i));clearstatcache();
dcheck310(filesize($path)<=262144,'even a stream of distinct errors cannot exceed the hard size limit');
dub_debug('service_fatal',array('code'=>'PHP_FUNCTION_MISSING','missing'=>array('stream_socket_client'),'file'=>'service.php','line'=>7));
$text=file_get_contents($path);dcheck310(strpos($text,'stream_socket_client')!==false,'fatal missing function remains visible for old models');
$safe=DubDebug::safe(array('token'=>'private-token','caption'=>'private-title','url'=>'https://example.invalid/?key=private-value','properties'=>array('password'=>'private-password')));
$encoded=json_encode($safe);dcheck310(strpos($encoded,'private-')===false,'credentials, URLs and track titles are excluded');
DubDebug::disable();clearstatcache();$before=filesize($path);dub_debug('hls_error',array('code'=>'HLS_AFTER_DISABLE'));clearstatcache();
dcheck310(filesize($path)===$before,'disabled logging writes nothing');
echo 'TOTAL '.$checks." compact diagnostics checks passed\n";
