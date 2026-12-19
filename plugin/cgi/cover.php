<?php
error_reporting(0);ini_set('display_errors','0');ini_set('log_errors','0');
require_once dirname(__FILE__).'/../lib/common.php';
require_once dirname(__FILE__).'/../lib/music10_display.php';
if(!dub_is_loopback(dub_get($_SERVER,'REMOTE_ADDR'))) {header('Status: 403 Forbidden');exit;}
if(!in_array(dub_get($_SERVER,'REQUEST_METHOD','GET'),array('GET','HEAD'),true)) {header('Status: 405 Method Not Allowed');exit;}
$name=ltrim((string)dub_get($_SERVER,'PATH_INFO',''),'/');$paths=dub_paths();
$file=m10_display_image($paths[1],$name);
if($file==='') {header('Status: 404 Not Found');exit;}
$image=@file_get_contents($file,false,null,0,524289);
if(!is_string($image) || strlen($image)>524288 || substr($image,0,2)!=="\xff\xd8") {header('Status: 404 Not Found');exit;}
header('Content-Type: image/jpeg');header('Cache-Control: private, max-age=3600');header('Content-Length: '.strlen($image));
if(dub_get($_SERVER,'REQUEST_METHOD')!=='HEAD')echo $image;
