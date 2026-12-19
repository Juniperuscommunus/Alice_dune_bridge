<?php
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0');
require_once dirname(__FILE__).'/../lib/common.php';
require_once dirname(__FILE__).'/../lib/queue.php';
if(!dub_is_loopback(dub_get($_SERVER,'REMOTE_ADDR'))) { header('Status: 403 Forbidden'); exit; }
if(!preg_match('~^/([a-f0-9]{32})\.m3u$~D',(string)dub_get($_SERVER,'PATH_INFO',''),$match)) { header('Status: 404 Not Found'); exit; }
$paths=dub_paths(); $q=dub_read($paths[1].'/queue-'.$match[1].'.json');
$port=(int)getenv('HD_HTTP_LOCAL_PORT'); if(!$port) $port=80;
if($q) {
    if(dub_get($q,'expires',0)<time() || !in_array(dub_get($q,'ext'),array('flac','mp4','mp3','m3u8','bin'),true) || count((array)dub_get($q,'slots',array()))>512) { header('Status: 410 Gone'); exit; }
    foreach($q['slots'] as $key) if(!preg_match('/^[a-f0-9]{32}$/D',$key)) { header('Status: 410 Gone'); exit; }
    $body=dub_queue_body($q,'http://127.0.0.1:'.$port);
} else {
    // Legacy one-item leases are accepted for an in-flight request during update.
    $lease=dub_read($paths[1].'/lease-'.$match[1].'.json');
    if(dub_get($lease,'expires',0)<time() || !in_array(dub_get($lease,'codec'),array('flac-mp4','aac-mp4','mp3','m3u8'),true)) { header('Status: 410 Gone'); exit; }
    $url='http://127.0.0.1:'.$port.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$match[1].'.'.dub_queue_ext($lease['codec']);
    $body=dub_playlist_body($lease,$url);
}
header('Content-Type: audio/x-mpegurl; charset=UTF-8'); header('Cache-Control: no-store'); header('Content-Length: '.strlen($body));
if(dub_get($_SERVER,'REQUEST_METHOD')!=='HEAD') echo $body;
