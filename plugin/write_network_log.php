<?php
error_reporting(0);ini_set('display_errors','0');@set_time_limit(0);
require_once dirname(__FILE__).'/lib/common.php';
$paths=dub_paths();DubDebug::init($paths[0],$paths[1]);DubNetworkJournal::drain();
