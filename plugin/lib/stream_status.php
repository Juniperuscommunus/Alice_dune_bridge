<?php
/* Non-secret inter-process status; root CGI and system service must both read it. */
function dub_stream_status($tmp,$generation,$method,$code,$http,$bytes,$seekable=false,$curl=0,$phase='transfer') {
    if(!preg_match('/^[a-f0-9]{32}$/D',$generation))return;
    $r=array('code'=>$code,'http'=>(int)$http,'bytes'=>(int)$bytes,'seekable'=>(bool)$seekable,
        'method'=>$method,'curl'=>(int)$curl,'phase'=>$phase,'updated'=>microtime(true));
    $path=$tmp.'/'.($method==='HEAD'?'stream-probe-':'stream-').$generation.'.json';
    dub_write($path,$r);@chmod($path,0644);
    $error=in_array($code,array('network','hls_invalid','stream_invalid'),true) || (int)$http>=400;
    if($error){$ep=$tmp.'/stream-error-'.$generation.'.json';dub_write($ep,$r);@chmod($ep,0644);}
    dub_debug($error?'stream_error':'audio_stream',array('code'=>$code,'http_status'=>(int)$http,'bytes'=>(int)$bytes,
        'seekable'=>(bool)$seekable,'curl_code'=>(int)$curl,'phase'=>$phase,'method'=>$method,'sha256'=>substr(hash('sha256',$generation),0,16)));
}
