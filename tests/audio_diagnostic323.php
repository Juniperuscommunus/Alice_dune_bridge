<?php
require dirname(__FILE__).'/../plugin/lib/common.php';
require dirname(__FILE__).'/../plugin/lib/yandex.php';
require dirname(__FILE__).'/../plugin/lib/audio_cache.php';
function check323($v,$why){if(!$v)throw new Exception($why);}
$tmp=$argv[1];$id=str_repeat('a',32);$root=dirname(__FILE__).'/../plugin';
DubDebug::init($tmp,$tmp);
dub_audio_diag_phase($tmp,$id,'COVER',array('url'=>'https://secret.invalid/?token=PRIVATE','file'=>'/private/test.php','error_type'=>1,'tmp_matches'=>false));
$r=dub_read($tmp.'/audio-progress-'.$id.'.json');
check323($r['phase']==='COVER' && $r['file']==='test.php' && !isset($r['url']),'progress is allowlisted');
check323(strpos(file_get_contents($tmp.'/audio-progress-'.$id.'.json'),'PRIVATE')===false,'no URL captured');
$j=new DubAudioJobs($tmp,$root);dub_write($tmp.'/audio-job-'.$id.'.json',array('expires'=>time()+120));
check323($j->poll($id)===array('state'=>'waiting'),'diagnostics preserve waiting');
dub_write($tmp.'/audio-job-'.$id.'.json',array('expires'=>time()-1));
$r=$j->poll($id);check323($r['code']==='AUDIO_PREPARE_TIMEOUT','timeout unchanged');
// Exercise the real shell wrapper with a fake firmware executable that fails before PHP.
$prefix=$tmp.'/firmware-fixture';dub_dir($prefix.'/firmware_ext/php');
$exe=$prefix.'/firmware_ext/php/php-cgi';
file_put_contents($exe,"#!/bin/sh\nprintf '%s\\n' 'error while loading shared libraries secret=https://example.invalid/?token=PRIVATE' >&2\nexit 7\n");chmod($exe,0700);
$cmd='FS_PREFIX='.escapeshellarg($prefix).' sh '.escapeshellarg($root.'/bin/prepare_audio.sh').' '.escapeshellarg($id).' '.escapeshellarg($tmp);
exec($cmd,$o,$rc);
$shell=file_get_contents($tmp.'/audio-shell-'.$id);$err=file_get_contents($tmp.'/audio-stderr-'.$id);
check323(strpos($shell,'PHP_EXEC')!==false && strpos($shell,'EXIT 7')!==false,'shell acknowledges PHP attempt and exit');
check323(trim($err)==='LIBRARY_ERROR' && strpos($err,'PRIVATE')===false,'stderr redacted at source');
// Fatal shutdown records only the category and source location, never the message.
$child=$tmp.'/fatal.php';
file_put_contents($child,'<?php require '.var_export($root.'/lib/audio_diagnostics.php',true).'; register_shutdown_function("dub_audio_diag_shutdown",'.var_export($tmp,true).','.var_export($id,true).'); trigger_error("PRIVATE_TOKEN",E_USER_ERROR);');
exec(escapeshellarg(getenv('PHP_BINARY')?getenv('PHP_BINARY'):'php').' -d display_errors=0 -d log_errors=0 '.escapeshellarg($child).' >/dev/null 2>&1',$o,$rc);
$r=dub_read($tmp.'/audio-progress-'.$id.'.json');check323($r['phase']==='FAILED' && $r['error_type']===E_USER_ERROR && $r['file']==='fatal.php','fatal captured');
check323(strpos(file_get_contents($tmp.'/audio-progress-'.$id.'.json'),'PRIVATE')===false,'fatal message not captured');
$j->take($id);check323(!is_file($tmp.'/audio-shell-'.$id) && !is_file($tmp.'/audio-stderr-'.$id) && !is_file($tmp.'/audio-progress-'.$id.'.json'),'diagnostic files cleaned');
echo "Worker launch, exit, fatal, privacy, cleanup and unchanged timeout PASS\n";
