<?php
error_reporting(0); ini_set('display_errors','0'); ini_set('log_errors','0'); @set_time_limit(0); putenv('PHP_DEBUG'); umask(0077);
require_once dirname(__FILE__).'/lib/common.php';
require_once dirname(__FILE__).'/lib/yandex.php';
require_once dirname(__FILE__).'/lib/audio_cache.php';
require_once dirname(__FILE__).'/lib/music10_io.php';
require_once dirname(__FILE__).'/lib/radio_jobs.php';
$paths=dub_paths(getenv('DUB_DATA'),getenv('DUB_TMP'));
DubDebug::init($paths[0],$paths[1]);
dub_prepare_flac_job($paths[1],dirname(__FILE__),(string)getenv('DUB_AUDIO_JOB'),dub_control_dir());
