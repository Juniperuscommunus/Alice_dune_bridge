<?php
/* Metadata and audio-copy regression fixtures; no real account content. */
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/mp3_metadata.php';
$dir=$argv[1]; dub_dir($dir); $checks=0;
function check($ok,$why) { global $checks; if(!$ok) throw new Exception('FAIL '.$why); $checks++; }
function tagFrames($bytes) {
    $size=0; for($i=6;$i<10;$i++) $size=$size*128+ord($bytes[$i]); $at=10; $out=array();
    while($at<10+$size) { $name=substr($bytes,$at,4); $n=unpack('Nsize',substr($bytes,$at+4,4)); $n=$n['size'];
        $data=substr($bytes,$at+10,$n); $out[$name]=mb_convert_encoding(substr($data,3),'UTF-8','UTF-16LE'); $at+=10+$n; }
    return array($out,10+$size);
}
$audio="\xff\xfb\x90\x64".str_repeat('unchanged MPEG-frame fixture',257); $input=$dir.'/input.mp3';
foreach(array('none','v23','v24-footer') as $mode) {
    $prefix=$mode==='none'?'':('ID3'.($mode==='v23'?"\x03\0\0":"\x04\0\x10").dub_mp3_syncsafe(4).'old!'.($mode==='v24-footer'?'3DI'.str_repeat("\0",7):''));
    file_put_contents($input,$prefix.$audio); $output=$dir.'/'.$mode.'.mp3';
    dub_mp3_tag_copy($input,$output,'Название — тест','Исполнитель Ё',null); $result=file_get_contents($output); list($frames,$at)=tagFrames($result);
    check($frames['TIT2']==='Название — тест' && $frames['TPE1']==='Исполнитель Ё','UTF16 title/artist round trip '.$mode);
    check(substr($result,$at)===$audio,'all MPEG audio bytes remain identical '.$mode);
}
$out=$dir.'/sanitized.mp3'; dub_mp3_tag_copy($input,$out,"Title\r\nSecond",'https://signed.invalid/?token=private',null); list($frames,$at)=tagFrames(file_get_contents($out));
check($frames['TIT2']==='Title  Second' && !isset($frames['TPE1']),'control characters removed and signed URL rejected as metadata');
file_put_contents($dir.'/already.mp3','existing');
try { dub_mp3_tag_copy($input,$dir.'/already.mp3','New','Artist',null); check(false,'overwrite rejected'); } catch(Exception $e) { check(file_get_contents($dir.'/already.mp3')==='existing','existing destination cannot be overwritten or deleted'); }
try { dub_mp3_tag_copy($input,$dir.'/cancelled.mp3','T','A',function(){return true;}); check(false,'cancel rejected'); } catch(Exception $e) { check(!is_file($dir.'/cancelled.mp3'),'cancel removes only the partially created output'); }
file_put_contents($input,"ID3\x03\0\0\x7f\x7f\x7f\x7f".$audio);
try { dub_mp3_tag_copy($input,$dir.'/bad.mp3','T','A',null); check(false,'huge tag rejected'); } catch(Exception $e) { check(!is_file($dir.'/bad.mp3'),'oversized/truncated ID3 fails before output creation'); }
file_put_contents($input,'not an MP3 fixture');
try { dub_mp3_tag_copy($input,$dir.'/non-mp3.mp3','T','A',null); check(false,'non-MP3 rejected'); } catch(Exception $e) { check(!is_file($dir.'/non-mp3.mp3'),'non-MPEG payload cannot be published as tagged MP3'); }
echo 'TOTAL '.$checks." metadata checks passed\n";
