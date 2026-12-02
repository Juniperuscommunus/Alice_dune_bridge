<?php
error_reporting(0);ini_set('display_errors','0');ini_set('log_errors','0');
require_once dirname(__FILE__).'/../plugin/lib/mp4_flac.php';
$input=isset($argv[1])?$argv[1]:getenv('REMUX_INPUT');
$output=isset($argv[2])?$argv[2]:getenv('REMUX_OUTPUT');
try {
    $remux=new AliceMp4Flac();
    echo json_encode(array('ok'=>true,'result'=>$remux->convert($input,$output)))."\n";
} catch(Exception $error) {
    echo json_encode(array('ok'=>false,'code'=>$error->getMessage()))."\n";
    exit(1);
}
