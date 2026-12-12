<?php
/* Private, fixed-shape worker progress. Never store messages, URLs or credentials. */
function dub_audio_diag_phase($tmp,$id,$phase,$extra=array()) {
    if(!preg_match('/^[a-f0-9]{32}$/D',(string)$id))return;
    $allowed=array('BOOT','INCLUDES','PATHS','LOCK','STORAGE','COVER','RADIO','DOWNLOAD','REMUX','PUBLISH','DONE','FAILED','SHUTDOWN');
    if(!in_array($phase,$allowed,true))return;
    $r=array('phase'=>$phase,'pid'=>getmypid(),'updated'=>time());
    foreach(array('error_type','line','http','curl') as $k)if(isset($extra[$k]))$r[$k]=(int)$extra[$k];
    foreach(array('tmp_matches','job_visible','service_visible') as $k)if(isset($extra[$k]))$r[$k]=(bool)$extra[$k];
    if(isset($extra['file']))$r['file']=preg_replace('/[^a-zA-Z0-9_.-]/','_',basename($extra['file']));
    $path=$tmp.'/audio-progress-'.$id.'.json';
    @file_put_contents($path.'.part',json_encode($r));@chmod($path.'.part',0600);@rename($path.'.part',$path);
}
function dub_audio_diag_shutdown($tmp,$id) {
    $e=error_get_last();
    if($e && in_array($e['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR),true))
        dub_audio_diag_phase($tmp,$id,'FAILED',array('error_type'=>$e['type'],'file'=>$e['file'],'line'=>$e['line']));
}
