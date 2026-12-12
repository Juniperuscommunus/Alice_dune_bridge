<?php
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0'); @set_time_limit(0); putenv('PHP_DEBUG'); umask(0077);
require_once dirname(__FILE__).'/lib/audio_diagnostics.php';
$diagTmp=(string)getenv('DUB_AUDIO_DIAG_TMP');$diagId=(string)getenv('DUB_AUDIO_JOB');
if($diagTmp!=='') {
    dub_audio_diag_phase($diagTmp,$diagId,'BOOT');
    register_shutdown_function('dub_audio_diag_shutdown',$diagTmp,$diagId);
    dub_audio_diag_phase($diagTmp,$diagId,'INCLUDES');
}
require_once dirname(__FILE__).'/lib/common.php';
require_once dirname(__FILE__).'/lib/yandex.php';
require_once dirname(__FILE__).'/lib/audio_cache.php';
if($diagTmp!=='')dub_audio_diag_phase($diagTmp,$diagId,'PATHS');
$paths=dub_paths(getenv('DUB_DATA'),getenv('DUB_TMP'));
DubDebug::init($paths[0],$paths[1]);
if($diagTmp!=='')dub_audio_diag_phase($diagTmp,$diagId,'PATHS',array('tmp_matches'=>$paths[1]===$diagTmp,'job_visible'=>is_file($paths[1].'/audio-job-'.$diagId.'.json'),'service_visible'=>is_file($paths[1].'/status.json')));
$diagOk=dub_prepare_flac_job($paths[1],dirname(__FILE__),(string)getenv('DUB_AUDIO_JOB'),dub_control_dir());

if($diagTmp!=='' && $diagOk)dub_audio_diag_phase($diagTmp,$diagId,'DONE');
