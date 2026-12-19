<?php
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0'); @set_time_limit(0); putenv('PHP_DEBUG');
require_once dirname(__FILE__).'/../lib/common.php';
require_once dirname(__FILE__).'/../lib/yandex.php';
require_once dirname(__FILE__).'/../lib/hls.php';
require_once dirname(__FILE__).'/../lib/radio_artwork.php';
require_once dirname(__FILE__).'/../lib/queue.php';
require_once dirname(__FILE__).'/../lib/audio_cache.php';
require_once dirname(__FILE__).'/../lib/stream_status.php';
if(!dub_is_loopback(dub_get($_SERVER,'REMOTE_ADDR'))) { header('Status: 403 Forbidden'); exit; }
$paths=dub_paths(); DubDebug::init($paths[0],$paths[1]); $tmp=$paths[1]; $path=dub_get($_SERVER,'PATH_INFO','');
if(!preg_match('~^/([a-f0-9]{32}(?:-[a-f0-9]{16})?)\.(mp3|mp4|m3u8|ts|bin|aac|flac)$~',$path,$m)) { header('Status: 404 Not Found'); exit; }
dub_debug('audio_request',array('method'=>dub_get($_SERVER,'REQUEST_METHOD','GET'),'format'=>$m[2],'range'=>dub_get($_SERVER,'HTTP_RANGE','')));
$key=$m[1]; $requestHash=substr(hash('sha256',$key),0,16); $rootKey=substr($key,0,32); $rootLease=$tmp.'/lease-'.$rootKey.'.json'; $leasePath=$tmp.'/lease-'.$key.'.json';
$lease=dub_read($leasePath);
$method=dub_get($_SERVER,'REQUEST_METHOD','GET'); if(!in_array($method,array('GET','HEAD'),true)) { header('Status: 405 Method Not Allowed'); exit; }
if($key===$rootKey && !empty($lease['pending']) && $method==='HEAD') {
    $q=dub_read($tmp.'/queue-'.dub_get($lease,'queue','').'.json');
    if(dub_get($q,'expires',0)<time() || !in_array($key,(array)dub_get($q,'slots',array()),true)) { header('Status: 410 Gone'); exit; }
    header('Content-Type: '.($m[2]==='mp4'?'audio/mp4':($m[2]==='mp3'?'audio/mpeg':($m[2]==='m3u8'?'application/vnd.apple.mpegurl':'application/octet-stream')))); header('Cache-Control: no-store'); exit;
}
if($key===$rootKey && !empty($lease['pending'])) $lease=dub_queue_wait($tmp,$key);
$parent=dub_read($rootLease);
if(!empty($lease['ended']) && dub_get($lease,'expires',0)>=time()) { dub_queue_end_audio(); exit; }
if(empty($lease['url']) || dub_get($parent,'expires',0)<time() || dub_get($lease,'expires',0)<time()) { header('Status: 410 Gone'); exit; }

$tracePath=$tmp.'/stream-'.$rootKey.'.json';
$trace=function($code,$http,$bytes,$seekable=false,$curl=0,$phase='transfer') use ($tmp,$rootKey,$method) {dub_stream_status($tmp,$rootKey,$method,$code,$http,$bytes,$seekable,$curl,$phase);};
$trace('requested',0,0);
if(!empty($lease['native_hls']) && $m[2]==='m3u8') {
    try {dub_safe_upstream($lease['url']);}catch(Exception $e){header('Status: 502 Bad Gateway');$trace('stream_invalid',0,0,false,0,'playlist');exit;}
    // Let the native player fetch HTTPS HLS. The PHP 5.3 network backend can
    // time out on these radio CDNs while the native client plays the same URL.
    header('Status: 302 Found');header('Location: '.$lease['url']);header('Cache-Control: no-store');
    $trace('redirect',302,0,false,0,'playlist');exit;
}
if(!empty($lease['music10_job'])) {require_once dirname(__FILE__).'/../lib/music10_io.php';m10_stream_file($lease,$tmp,$method,dub_get($_SERVER,'HTTP_RANGE',''));exit;}
if(!empty($lease['file'])) {
    $file=dub_audio_cache_path($tmp,$lease['file']);
    if($file==='') { header('Status: 410 Gone'); exit; }
    $length=filesize($file); $start=0; $end=$length-1; $partial=false;
    $range=dub_get($_SERVER,'HTTP_RANGE','');
    if($range!=='') {
        if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$range,$r) || ($r[1]==='' && $r[2]==='')) { header('Status: 416 Range Not Satisfiable'); header('Content-Range: bytes */'.$length); exit; }
        if($r[1]==='') { $start=max(0,$length-(int)$r[2]); }
        else { $start=(int)$r[1]; if($r[2]!=='') $end=min($end,(int)$r[2]); }
        if($start>=$length || $end<$start) { header('Status: 416 Range Not Satisfiable'); header('Content-Range: bytes */'.$length); exit; }
        $partial=true;
    }
    $f=@fopen($file,'rb'); if(!$f || fseek($f,$start)!==0) { header('Status: 410 Gone'); exit; }
    dub_debug('audio_response',array('sha256'=>$requestHash,'method'=>$method,'http_status'=>$partial?206:200,'file_bytes'=>$length,'range_start'=>$start,'range_end'=>$end,'response_bytes'=>$end-$start+1,'range'=>$range));
    if($partial) { header('Status: 206 Partial Content'); header('Content-Range: bytes '.$start.'-'.$end.'/'.$length); }
    $cachedCodec=dub_get($lease,'codec','');
    header('Content-Type: '.($cachedCodec==='aac-mp4'?'audio/mp4':($cachedCodec==='mp3'?'audio/mpeg':'audio/flac'))); header('Accept-Ranges: bytes'); header('Cache-Control: no-store'); header('Content-Length: '.($end-$start+1));
    if($method==='GET') {
        $left=$end-$start+1; $sentBytes=0;$readError=false;
        while($left>0 && !connection_aborted() && is_file($rootLease)) {
            $chunk=fread($f,min(65536,$left)); if($chunk===false || $chunk==='') { $readError=true;break; }
            if(!$sentBytes) $trace('data',$partial?206:200,strlen($chunk),true);
            echo $chunk; @flush(); $sentBytes+=strlen($chunk); $left-=strlen($chunk);
        }
        dub_debug('audio_transfer',array('sha256'=>$requestHash,'http_status'=>$partial?206:200,'expected_bytes'=>$end-$start+1,'sent_bytes'=>$sentBytes,'complete'=>$left===0,'read_error'=>$readError,'aborted'=>(bool)connection_aborted(),'lease_present'=>is_file($rootLease)));
    }
    fclose($f); exit;
}
try { dub_safe_upstream($lease['url']); } catch(Exception $e) { header('Status: 502 Bad Gateway'); exit; }
if($m[2]==='m3u8') {
    try {
        $http=new DubHttp($tmp.'/stream-cookies.txt',dirname(__FILE__).'/../certs/cacert.pem');
        $body=$http->request('GET',$lease['url']);
        $trace('data',$http->lastStatus,strlen($body));
        $body=dub_hls($body,$http->lastUrl,$tmp,$rootKey,$parent['expires']);
        header('Content-Type: application/vnd.apple.mpegurl'); header('Cache-Control: no-store'); header('Content-Length: '.strlen($body)); if($method!=='HEAD') echo $body;
    } catch(Exception $e) {
        $code=$e instanceof DubHttpException?'network':($e->getMessage()==='hls_invalid'?'hls_invalid':'stream_invalid');
        $trace($code,isset($http)?$http->lastStatus:0,0,false,$e instanceof DubHttpException?$e->curlCode:0,'playlist');
        header('Status: 502 Bad Gateway'); dub_diagnostic($tmp,'stream_failed');
    }
    exit;
}
$artCandidate=!empty($lease['art_eligible']) && !empty($parent['cover_tag']);
$artFilter=null;
if($method==='GET' && $artCandidate && dub_get($_SERVER,'HTTP_RANGE','')==='') {
    $artFilter=new DubRadioCoverFilter(function() use ($tmp,$rootKey,$key,$parent) { return dub_radio_cover_prefix($tmp,$rootKey,$key,$parent); });
}
$c=curl_init($lease['url']); $headers=array(); $sent=false; $received=0; $responseStatus=0; $responseHeaders=array();
$range=dub_get($_SERVER,'HTTP_RANGE',''); if($range!=='' && preg_match('/^bytes=\d*-\d*$/',$range)) $headers[]='Range: '.$range;
curl_setopt($c,CURLOPT_HTTPHEADER,$headers); curl_setopt($c,CURLOPT_FOLLOWLOCATION,true); curl_setopt($c,CURLOPT_MAXREDIRS,3);
curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true); curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2); curl_setopt($c,CURLOPT_CAINFO,dirname(__FILE__).'/../certs/cacert.pem');
curl_setopt($c,CURLOPT_VERBOSE,false); curl_setopt($c,CURLOPT_CONNECTTIMEOUT,5); curl_setopt($c,CURLOPT_TIMEOUT,0);
curl_setopt($c,CURLOPT_LOW_SPEED_LIMIT,1); curl_setopt($c,CURLOPT_LOW_SPEED_TIME,20);
if($method==='HEAD') curl_setopt($c,CURLOPT_NOBODY,true);
curl_setopt($c,CURLOPT_HEADERFUNCTION,function($c,$line) use (&$responseStatus,&$responseHeaders) {
    if(preg_match('~^HTTP/\S+ (\d+)~',$line,$m)) { $responseStatus=(int)$m[1]; $responseHeaders=array(); }
    $at=strpos($line,':'); if($at!==false) $responseHeaders[strtolower(trim(substr($line,0,$at)))]=trim(substr($line,$at+1));
    return strlen($line);
});
$sendHeaders=function() use (&$sent,&$responseStatus,&$responseHeaders,$lease,$m,$artFilter,$artCandidate,$method) {
    if($sent) return; $sent=true;
    if(!in_array($responseStatus,array(200,206),true)) { header('Status: 502 Bad Gateway'); return; }
    if($responseStatus===206) header('Status: 206 Partial Content');
    $codec=dub_get($lease,'codec','');
    $mime=$codec==='aac-mp4'?'audio/mp4':($codec==='mp3'?'audio/mpeg':($m[2]==='mp4'?'audio/mp4':($m[2]==='ts'?'video/MP2T':($m[2]==='aac'?'audio/aac':'application/octet-stream'))));
    header('Content-Type: '.$mime); header('Cache-Control: no-store');
    if($artCandidate && $method==='HEAD') { unset($responseHeaders['content-length'],$responseHeaders['content-range'],$responseHeaders['accept-ranges']); }
    if($artFilter && $artFilter->added>0) {
        if(isset($responseHeaders['content-length']) && preg_match('/^[0-9]{1,10}$/D',$responseHeaders['content-length'])) $responseHeaders['content-length']=(string)((float)$responseHeaders['content-length']+$artFilter->added);
        unset($responseHeaders['content-range'],$responseHeaders['accept-ranges']);
    }
    foreach(array('content-length','content-range','accept-ranges') as $h) if(isset($responseHeaders[$h]) && preg_match('/^[a-zA-Z0-9 *\/-]+$/',$responseHeaders[$h])) header($h.': '.$responseHeaders[$h]);
};
curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$chunk) use ($sendHeaders,&$responseStatus,&$received,$rootLease,$trace,&$responseHeaders,$artFilter) {
    if(!is_file($rootLease) || !in_array($responseStatus,array(200,206),true) || connection_aborted()) return 0;
    if(!$received) $trace('data',$responseStatus,strlen($chunk),$responseStatus===206);
    $output=$artFilter && $responseStatus===200?$artFilter->feed($chunk):$chunk;
    if($output!=='') { $sendHeaders(); echo $output; @flush(); } $received+=strlen($chunk); return strlen($chunk);
});
$ok=curl_exec($c);$curlError=curl_errno($c); if($artFilter) { $tail=$artFilter->finish(); if($tail!=='') { $sendHeaders(); echo $tail; @flush(); } } if(!$received) $trace($ok===false?'network':'response',$responseStatus,0); $sendHeaders(); curl_close($c); unset($c);
if($ok===false && is_file($rootLease) && !connection_aborted()){
    $trace('network',$responseStatus,$received,false,$curlError,'segment');dub_diagnostic($tmp,'stream_failed');
}
