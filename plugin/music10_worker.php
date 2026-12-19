<?php
error_reporting(0);ini_set('display_errors','0');ini_set('log_errors','0');@set_time_limit(0);umask(0077);
require_once dirname(__FILE__).'/lib/common.php';require_once dirname(__FILE__).'/lib/yandex.php';require_once dirname(__FILE__).'/lib/music10_io.php';
require_once dirname(__FILE__).'/lib/music10_format.php';
require_once dirname(__FILE__).'/lib/music10_progressive.php';
$paths=dub_paths(getenv('DUB_DATA'),getenv('DUB_TMP'));$data=$paths[0];$tmp=$paths[1];$root=dirname(__FILE__);$id=(string)getenv('DUB_AUDIO_JOB');$kind=(string)getenv('DUB_MUSIC_KIND');
if(!m10_valid_job($id) || !in_array($kind,array('audio','cover'),true))exit(2);
DubDebug::init($data,$tmp);$job=dub_read($tmp.'/music10-job-'.$id.'.json');if(!$job)exit;
$lock=fopen($tmp.'/music10-'.$kind.'-'.$id.'.lock','c');if(!$lock || !flock($lock,LOCK_EX|LOCK_NB))exit;
$cancel=function()use($tmp,$id){$job=dub_read($tmp.'/music10-job-'.$id.'.json');return !$job || dub_get($job,'expires',0)<time() || is_file(dub_control_dir().'/stop.flag') || is_file(dub_control_dir().'/stopping.flag');};
register_shutdown_function(function()use($tmp,$id,$kind){$e=error_get_last();if($kind==='audio' && $e && in_array($e['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR),true)){$s=m10_state($tmp,$id);$s['state']='failed';$s['code']='M10_PHP_FATAL';$s['error_type']=$e['type'];$s['file']=basename($e['file']);$s['line']=$e['line'];m10_save($tmp,$id,$s);}});
if($kind==='cover'){
    try{$pic=dub_cover_prepare(dub_get($job,'cover',''),$root,$cancel);if(!$cancel()){$file=dub_external_image_save($tmp,$id,$pic);dub_write($tmp.'/music10-cover-'.$id.'.json',array('file'=>$file));dub_debug('music10',array('phase'=>'cover_ready','ready'=>$file!==''));}}catch(Exception$e){DubDebug::exception('external_cover_error',$e);}exit;
}
$y=new DubYandex($data,$root);$resolve=function()use($y,$job){if(empty($y->auth['x_token']))throw new Exception('M10_AUTH_REQUIRED');return m10_resolve_track($y,$job['track']);};
$d=new M10MusicDownload($tmp,$root,$id,$job,$resolve,$cancel);$d->run();
