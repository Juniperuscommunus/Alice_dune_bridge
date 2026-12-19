<?php
error_reporting(0);ini_set('display_errors','0');
require dirname(dirname(__FILE__)).'/lib/common.php';
require dirname(dirname(__FILE__)).'/lib/artwork.php';
require dirname(dirname(__FILE__)).'/lib/external_artwork.php';
$tmp=getenv('DUB_TMP');
if(!$tmp || !is_dir($tmp))exit;
try {$art=new DubExternalArtwork($tmp);$art->restore();}catch(Exception $e){}
