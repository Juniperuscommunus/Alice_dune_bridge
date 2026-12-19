<?php
/* Shared path/range validation only. Version 10 does not use legacy audio jobs. */
require_once dirname(__FILE__).'/mp3_metadata.php';
require_once dirname(__FILE__).'/external_artwork.php';
function dub_audio_cache_path($tmp,$path) {
    if(!is_string($path) || !preg_match('/^cache-[a-f0-9]{32}\.(?:flac|mp4|mp3)$/D',basename($path)))return '';
    $base=realpath($tmp);$resolved=realpath($path);
    return $base!==false && $resolved!==false && dirname($resolved)===$base && is_file($resolved)?$resolved:'';
}
function dub_music_range($range,$length) {
    if($length<1 || $length>268435456)throw new Exception('music_length');
    if($range==='')return array(0,$length-1,false);
    if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$range,$m) || ($m[1]==='' && $m[2]===''))throw new Exception('music_range');
    if($m[1]===''){$n=(float)$m[2];if($n<1)throw new Exception('music_range');$start=(int)max(0,$length-$n);$end=$length-1;}
    else{$a=(float)$m[1];if($a>=$length)throw new Exception('music_range');$start=(int)$a;$end=$m[2]===''?$length-1:(int)min($length-1,(float)$m[2]);}
    if($end<$start)throw new Exception('music_range');return array($start,$end,true);
}
