<?php
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0');
require_once dirname(__FILE__).'/../lib/common.php';
if(!dub_is_loopback(dub_get($_SERVER,'REMOTE_ADDR'))) { header('Status: 403 Forbidden'); exit; }
$p=dub_paths(); $file=$p[1].'/qr.png';
if(!is_file($file) || filemtime($file)<time()-180) { header('Status: 404 Not Found'); exit; }
header('Content-Type: image/png'); header('Cache-Control: no-store'); header('Content-Length: '.filesize($file)); readfile($file);
