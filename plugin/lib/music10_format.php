<?php
/* Preserve the FLAC-first policy; record why a fallback was used, without URLs. */
function m10_resolve_track($y,$track) {
    $last=null;
    foreach(array('flac','flac-mp4','mp3')as$codec) {
        try {
            $info=$y->track($track,$codec);
            $selected=dub_get($info,'codec','');
            // Same contract as public v3.2.2: a downgraded response must not
            // bypass the remaining lossless candidates.
            if($selected!==$codec) {
                dub_debug('music10_format',array('codec'=>$codec,'format'=>in_array($selected,array('flac','flac-mp4','mp3','aac-mp4'),true)?$selected:'unknown','phase'=>'mismatch'));
                throw new Exception('unsupported_content');
            }
            dub_debug('music10_format',array('codec'=>$codec,'format'=>in_array($selected,array('flac','flac-mp4','mp3','aac-mp4'),true)?$selected:'unknown','phase'=>'ready'));
            return $info;
        } catch(Exception $e) {
            $last=$e;$code='REQUEST_FAILED';
            if($e instanceof DubHttpException && $e->status>=400 && $e->status<=599)$code='HTTP_'.(int)$e->status;
            elseif(in_array($e->getMessage(),array('unsupported_content','music_denied','login_required'),true))$code=$e->getMessage();
            dub_debug('music10_format',array('codec'=>$codec,'phase'=>'unavailable','code'=>$code));
        }
    }
    throw $last;
}
