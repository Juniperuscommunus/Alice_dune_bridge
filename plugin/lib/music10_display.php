<?php
/* Separate, immutable JPEGs. This module never opens or changes audio files. */
require_once dirname(__FILE__).'/external_artwork.php';
function m10_display_publish($tmp,$queue,$generation,$file,$expires) {
    if(!preg_match('/^[a-f0-9]{32}$/D',(string)$queue) || !preg_match('/^[a-f0-9]{32}$/D',(string)$generation))return;
    $file=dub_external_image_path($tmp,$file);
    $row=array('queue'=>$queue,'generation'=>$generation,'image'=>$file===''?'':basename($file),'expires'=>$expires);
    $path=$tmp.'/music10-display.json';
    if(dub_read($path)!==$row)dub_write($path,$row);
}
function m10_display_image($tmp,$name) {
    if(!preg_match('/^art-[a-f0-9]{32}\.jpg$/D',(string)$name))return '';
    return dub_external_image_path($tmp,$tmp.'/'.$name);
}
