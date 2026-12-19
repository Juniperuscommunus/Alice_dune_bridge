<?php
// Called before any network access. No credentials are loaded here.
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0');
require dirname(dirname(__FILE__)).'/lib/common.php';
$auth=array('json_encode','json_decode','curl_init','curl_exec','openssl_random_pseudo_bytes','hash_hmac','gzcompress','flock','mb_convert_encoding');
$missing=array(); foreach($auth as $name) if(!function_exists($name)) $missing[]=$name;
$tmp=getenv('DUB_TMP');
if(!$tmp || !is_dir($tmp)) exit(2);
require_once dirname(dirname(__FILE__)).'/lib/artwork.php';
require_once dirname(dirname(__FILE__)).'/lib/external_artwork.php';
try {$external=new DubExternalArtwork($tmp);$external->restore();}catch(Exception $e){}
DubDebug::init(getenv('DUB_DATA'),$tmp); dub_debug('preflight',array('missing'=>$missing,'php'=>PHP_VERSION,'sapi'=>php_sapi_name()));
$cv=function_exists('curl_version')?curl_version():array();
dub_write($tmp.'/runtime.json',array('code'=>$missing?'PHP_MODULES_MISSING':'PHP_READY','updated'=>time(),
    'php'=>PHP_VERSION,'sapi'=>php_sapi_name(),'missing'=>$missing,
    'ssl'=>dub_get($cv,'ssl_version',''),'curl'=>dub_get($cv,'version','')));
exit($missing?1:0);
