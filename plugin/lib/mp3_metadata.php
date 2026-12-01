<?php
require_once dirname(__FILE__).'/artwork.php';
/* Add display tags only; the MPEG audio bytes are copied without re-encoding. */
function dub_mp3_syncsafe($n) {
    if($n<0 || $n>268435455) throw new Exception('mp3_tag_size');
    return chr(($n>>21)&127).chr(($n>>14)&127).chr(($n>>7)&127).chr($n&127);
}
function dub_mp3_audio_offset($in,$size) {
    rewind($in); $head=fread($in,10);
    if(substr($head,0,3)!=='ID3') { rewind($in); return 0; }
    if(strlen($head)!==10 || !in_array(ord($head[3]),array(2,3,4),true)) throw new Exception('mp3_tag_header');
    $length=0; for($i=6;$i<10;$i++) { $b=ord($head[$i]); if($b&128) throw new Exception('mp3_tag_size'); $length=$length*128+$b; }
    $offset=10+$length+((ord($head[3])===4 && (ord($head[5])&16))?10:0);
    if($offset>$size-4 || $offset>16777216) throw new Exception('mp3_tag_size');
    if(fseek($in,$offset)!==0) throw new Exception('mp3_tag_seek');
    return $offset;
}
function dub_audio_id3($title,$artist,$picture='') {
    $title=dub_media_text($title,'Музыка'); $artist=dub_media_text($artist,''); $frames='';
    foreach(array('TIT2'=>$title,'TPE1'=>$artist) as $name=>$value) {
        if($value==='') continue;
        $data="\x01\xff\xfe".mb_convert_encoding($value,'UTF-16LE','UTF-8');
        $frames.=$name.pack('N',strlen($data))."\0\0".$data;
    }
    $mime=dub_picture_mime($picture);
    if($mime!=='' && strlen($picture)<=49152) {
        $data="\0".$mime."\0\x03\0".$picture;
        $frames.='APIC'.pack('N',strlen($data))."\0\0".$data;
    }
    return "ID3\x03\0\0".dub_mp3_syncsafe(strlen($frames)).$frames;
}
function dub_mp3_tag_copy($input,$output,$title,$artist,$cancelled,$picture='') {
    $tag=dub_audio_id3($title,$artist,$picture);
    $in=@fopen($input,'rb'); if(!$in) throw new Exception('mp3_tag_input');
    $out=null; $created=false;
    try {
        $size=filesize($input); $offset=dub_mp3_audio_offset($in,$size);
        $sync=fread($in,4);
        if(strlen($sync)!==4 || ord($sync[0])!==255 || (ord($sync[1])&224)!==224 || fseek($in,$offset)!==0) throw new Exception('mp3_audio_header');
        $out=@fopen($output,'xb'); if(!$out) throw new Exception('mp3_tag_output');
        $created=true; @chmod($output,0600);
        if(fwrite($out,$tag)!==strlen($tag)) throw new Exception('mp3_tag_write');
        while(!feof($in)) {
            if($cancelled && call_user_func($cancelled)) throw new Exception('audio_cancelled');
            $chunk=fread($in,65536); if($chunk===false) throw new Exception('mp3_tag_read');
            $at=0; $n=strlen($chunk); while($at<$n) { $w=fwrite($out,substr($chunk,$at)); if(!$w) throw new Exception('mp3_tag_write'); $at+=$w; }
        }
        fflush($out); fclose($out); $out=null; fclose($in); return true;
    } catch(Exception $e) {
        if(is_resource($out)) fclose($out); fclose($in); if($created) @unlink($output); throw $e;
    }
}
