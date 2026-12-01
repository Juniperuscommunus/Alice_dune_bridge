<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/hls_aac.php';
$checks=0;function check310($v,$why){global $checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
function rejects310($fn,$why){try{$fn();}catch(Exception $e){check310(true,$why);return;}check310(false,$why);}
$aac=file_get_contents($base.'/tests/fixtures/radio310.aac');$ts=file_get_contents($base.'/tests/fixtures/radio310.ts');
$d=new DubHlsAac();$output=$d->segment($ts).$d->finish();check310($output===$aac,'TS demux is byte-identical to reference AAC from FFmpeg stream copy');
$d=new DubHlsAac();$out='';
for($i=0;$i<strlen($ts);$i+=188*17)$out.=$d->segment(substr($ts,$i,188*17));
$out.=$d->finish();check310($out===$aac,'PES and ADTS frames spanning HLS segment boundaries are retained exactly once');
$d=new DubHlsAac();$out='';for($i=0;$i<strlen($aac);$i+=37)$out.=$d->segment(substr($aac,$i,37));$out.=$d->finish();check310($out===$aac,'partial ADTS input is reconstructed without transcoding');
$d=new DubHlsAac();check310($d->segment("ID3\4\0\0\0\0\0\0".$aac).$d->finish()===$aac,'packed-audio ID3 is stripped, audio unchanged');
rejects310(function()use($ts){$d=new DubHlsAac();$d->segment(substr($ts,1));},'unaligned TS is rejected');
rejects310(function()use($aac){$d=new DubHlsAac();$d->segment(substr($aac,0,-1));$d->finish();},'truncated AAC is rejected');
rejects310(function(){$d=new DubHlsAac();$d->segment("\0\0\0\x18ftypisom");},'fMP4 fails with a clear container error');
rejects310(function(){$d=new DubHlsAac();$d->segment("\xff\xfb\x90\x64abcdefgh");},'MP3 is never accidentally passed as AAC');
$url='https://radio.yandex.net/live/list.m3u8';
$p=dub_hls_aac_playlist("#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXT-X-MEDIA-SEQUENCE:12345678901\n#EXTINF:6,\na.ts\n#EXT-X-DISCONTINUITY\n#EXTINF:6,\nb.ts\n",$url);
check310(count($p['segments'])===2 && $p['segments'][0]['sequence']===12345678901.0 && $p['segments'][1]['sequence']===12345678902.0,'media sequence remains valid beyond signed 32-bit range');
check310($p['segments'][1]['discontinuity'] && $p['segments'][0]['url']==='https://radio.yandex.net/live/a.ts','relative URLs and discontinuity are resolved');
check310(bin2hex(dub_hls_aac_iv(4294967297.0))==='00000000000000000000000100000001','AES sequence IV does not overflow 32-bit PHP');
$p=dub_hls_aac_playlist("#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"key\",IV=0x00000000000000000000000000000001\n#EXTINF:6,\na.ts\n#EXT-X-KEY:METHOD=NONE\n#EXTINF:6,\nb.aac\n#EXT-X-ENDLIST\n",$url);
check310($p['end'] && $p['segments'][0]['key']['url']==='https://radio.yandex.net/live/key' && $p['segments'][1]['key']===null,'AES-128 keys and METHOD=NONE have per-segment scope');
rejects310(function()use($url){dub_hls_aac_playlist("#EXTM3U\n#EXT-X-KEY:METHOD=SAMPLE-AES,URI=\"key\"\na.ts\n",$url);},'unsupported encryption cannot silently corrupt audio');
rejects310(function()use($url){dub_hls_aac_playlist("#EXTM3U\n#EXT-X-MAP:URI=\"init.mp4\"\na.m4s\n",$url);},'fMP4 playlist is rejected before delivering any audio');
rejects310(function()use($url){dub_hls_aac_playlist("#EXTM3U\n#EXT-X-BYTERANGE:10@0\na.ts\n",$url);},'byte-range playlists fail explicitly');
echo 'TOTAL '.$checks." HLS AAC checks passed\n";
