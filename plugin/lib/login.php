<?php
function dub_login_code($e) {
    if($e instanceof DubHttpException) {
        if($e->curlCode===6) return 'AUTH_DNS';
        if($e->curlCode===7) return 'AUTH_CONNECT';
        if($e->curlCode===28) return 'AUTH_TIMEOUT';
        if(in_array($e->curlCode,array(35,51,58,59,60,77),true)) return 'AUTH_TLS';
        if($e->status>=400 && $e->status<=599) return 'AUTH_HTTP_'.(int)$e->status;
        return 'AUTH_NETWORK';
    }
    $code=$e->getMessage();
    return in_array($code,array('QR_PAGE_CHANGED','QR_TRACK_MISSING','QR_LINK_MISSING','QR_LINK_INVALID','qr_too_large','storage_write','storage_unavailable','random_unavailable','json_invalid','qr_expired'),true)?$code:'AUTH_INTERNAL';
}
function dub_login_progress($tmp,$id,$state,$phase,$code='') {
    $states=array('loading','waiting','connected','failed','cancelled','expired');
    $phases=array('starting','page','submit','code','image','confirm','session','account','ready');
    if(!preg_match('/^[a-f0-9]{16}$/',$id) || !in_array($state,$states,true) || !in_array($phase,$phases,true)) return;
    if(!preg_match('/^(?:AUTH_[A-Z_]+|AUTH_HTTP_[45][0-9]{2}|QR_[A-Z_]+|qr_too_large|storage_write|storage_unavailable|random_unavailable|json_invalid|qr_expired)?$/',$code)) $code='AUTH_INTERNAL';
    dub_write($tmp.'/login-progress.json',array('id'=>$id,'state'=>$state,'phase'=>$phase,'code'=>$code,'updated'=>time()));
}
function dub_clear_qr($root,$tmp) {
    @unlink($tmp.'/qr.png');
    foreach((array)glob($root.'/icons/login_qr_*.png') as $p) {
        if(preg_match('/^login_qr_[a-f0-9]{16}\.png$/',basename($p))) @unlink($p);
    }
}
