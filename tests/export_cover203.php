<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/radio_artwork.php';
$dir=$argv[1];$kind=$argv[2];
$picture=dub_cover_fallback($base.'/plugin');
if($kind==='visible') {
    $row="\0".str_repeat("\x20\x80\xc0\xff",200);
    $picture="\x89PNG\r\n\x1a\n".dub_png_chunk('IHDR',pack('NNCCCCC',200,200,8,6,0,0,0)).dub_png_chunk('IDAT',gzcompress(str_repeat($row,200),9)).dub_png_chunk('IEND','');
}
if(!dub_picture_info($picture))throw new Exception('fixture_picture');
file_put_contents($dir.'/picture.png',$picture);
$tag=dub_audio_id3('Fixture','Artist',$picture);file_put_contents($dir.'/cover.id3',$tag);
dub_mp3_tag_copy($dir.'/original.mp3',$dir.'/tagged.mp3','Fixture','Artist',null,$picture);
$priv="com.apple.streaming.transportStreamTimestamp\0".pack('NN',0,0);$frame='PRIV'.pack('N',strlen($priv))."\0\0".$priv;
$timestamp="ID3\x03\0\0".dub_mp3_syncsafe(strlen($frame)).$frame;
$aac=file_get_contents($dir.'/raw.aac');file_put_contents($dir.'/original.aac',$timestamp.$aac);
$filter=new DubRadioCoverFilter(function()use($tag){return $tag;});
file_put_contents($dir.'/tagged.aac',$filter->feed($timestamp.$aac).$filter->finish());
$ts=file_get_contents($dir.'/original0.ts');$filter=new DubRadioCoverFilter(function()use($tag){return $tag;});
file_put_contents($dir.'/tagged0.ts',$filter->feed($ts).$filter->finish());
echo "exported bounded cover and native audio fixtures\n";
