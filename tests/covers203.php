<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require_once $base.'/plugin/lib/common.php'; require_once $base.'/plugin/lib/yandex.php'; require_once $base.'/plugin/lib/hls.php'; require_once $base.'/plugin/lib/radio_artwork.php';
$dir=$argv[1]; dub_dir($dir); $checks=0;
function check($v,$why) { global $checks; if(!$v) throw new Exception('FAIL '.$why); $checks++; }
function picture($w,$h) { return "\x89PNG\r\n\x1a\n".dub_png_chunk('IHDR',pack('NNCCCCC',$w,$h,8,6,0,0,0)).dub_png_chunk('IDAT',gzcompress(str_repeat("\0".str_repeat("\0",$w*4),$h),9)).dub_png_chunk('IEND',''); }
$blank=dub_cover_fallback($base.'/plugin'); $valid=picture(320,320); $root=$base.'/plugin';
$blankInfo=dub_picture_info($blank); $validInfo=dub_picture_info($valid);
check($blankInfo['mime']==='image/png','fallback is the existing transparent PNG');
check($validInfo['width']===320,'320 px artwork accepted');
check(!dub_picture_info(picture(601,1)) && !dub_picture_info(picture(1,601)),'oversized decoded dimensions rejected');
check(!dub_picture_info(substr($valid,0,-1)) && !dub_picture_info(substr_replace($valid,'X',50,1)),'truncated and CRC-corrupt PNG rejected');
check(!dub_picture_info($valid.str_repeat('x',DUB_COVER_MAX_BYTES+1)),'hard byte bound enforced');
$url=dub_cover_uri(array('extra'=>array('coverURI'=>'avatars.yandex.net/get/%%')));
check($url==='https://avatars.yandex.net/get/600x600','CDN request uses 600x600');
check(dub_cover_uri(array('extra'=>array('coverURI'=>'https://avatars.yandex.net/get/orig')))===$url,'original-size URL reduced before download');
foreach(array('http://avatars.yandex.net/a','https://yandex.net.evil.invalid/a','https://127.0.0.1/a','https://user@avatars.yandex.net/a',"https://avatars.yandex.net/a\n") as $bad)
    check(dub_cover_uri(array('extra'=>array('coverURI'=>$bad)))==='','unsafe image URL rejected');
$calls=array(); $body=dub_cover_prepare($url,$root,null,function($u) use (&$calls,$valid) { $calls[]=$u; return count($calls)===1?str_repeat('x',50000):$valid; });
check($body===$valid && count($calls)===2 && strpos($calls[1],'/320x320')!==false,'oversized first picture retries bounded thumbnail before readiness');
check(dub_cover_prepare($url,$root,null,function($u){return '';})===$blank,'download failure uses transparent pixels');
check(dub_cover_prepare($url,$root,null,function($u){return picture(100,100);})===$blank,'100px artwork is suppressed without blocking audio');
check(!dub_cover_displayable(dub_picture_info(picture(319,320))) && !dub_cover_displayable(dub_picture_info(picture(320,319))) && dub_cover_displayable(dub_picture_info(picture(320,320))),'minimum applies independently to both axes including exact boundary');
check(dub_cover_prepare('',$root,null,function($u){throw new Exception('network must not be called');})===$blank,'absent cover never contacts a network');
$cancelled=false; try { dub_cover_prepare($url,$root,function(){return true;},function($u){return '';}); } catch(Exception $e) { $cancelled=$e->getMessage()==='audio_cancelled'; }
check($cancelled,'cancelled preparation does not publish a fallback as a new track');
$tag=dub_audio_id3('Title','Artist',$valid); $blankTag=dub_audio_id3('Title','Artist',$blank);
check(strpos($tag,'APIC')!==false && strpos($tag,'image/png')!==false && strpos($tag,$valid)!==false,'ID3 embeds actual local PNG bytes');
check(strpos($tag,'https://')===false && strpos($blankTag,$blank)!==false,'tags contain no remote image URL and fallback is embedded too');
$audio="\xff\xfb\x90\x64".str_repeat('MPEG bytes',400); file_put_contents($dir.'/in.mp3',$audio);
dub_mp3_tag_copy($dir.'/in.mp3',$dir.'/out.mp3','Title','Artist',null,$valid); $out=file_get_contents($dir.'/out.mp3'); $size=0;for($i=6;$i<10;$i++)$size=$size*128+ord($out[$i]);
check(substr($out,10+$size)===$audio,'all MPEG bytes remain identical after adding cover');
$generation=str_repeat('a',32); $key=$generation.'-'.str_repeat('b',16); $second=$generation.'-'.str_repeat('c',16);
$path=$dir.'/cover-'.str_repeat('d',32).'.id3'; dub_write($path,$tag); $installed=dub_cover_install($dir,$path,$generation);
check(is_file($installed) && !is_file($path),'prepared radio tag transfers to its exact generation before publication');
$parent=array('cover_tag'=>$installed); $provider=function() use ($dir,$generation,$key,$parent){return dub_radio_cover_prefix($dir,$generation,$key,$parent);};
$aac="\xff\xf1\x50\x80\x01\x1f\xfc".str_repeat('a',800); $filter=new DubRadioCoverFilter($provider);
$result=$filter->feed(substr($aac,0,1));check($result==='' && !is_file($dir.'/cover-used-'.$generation.'.flag'),'fragmented header cannot expose art or claim a segment early');
$result.=$filter->feed(substr($aac,1)).$filter->finish();
check($result===$tag.$aac && $filter->added===strlen($tag),'first plain AAC segment carries preloaded art and exact original audio');
check(dub_radio_cover_prefix($dir,$generation,$key,$parent)===$tag,'retry of the same initial segment gets identical bytes');
check(dub_radio_cover_prefix($dir,$generation,$second,$parent)==='','later HLS segments receive no inserted metadata');
$filter=new DubRadioCoverFilter(function(){throw new Exception('not an audio segment');}); $random=str_repeat('z',200);
check($filter->feed($random).$filter->finish()===$random,'unknown payload passes byte for byte with no picture callback');
$filter=new DubRadioCoverFilter(function(){return 'TAG';});$ts='G'.str_repeat('t',187);
check($filter->feed($ts).$filter->finish()==='TAG'.$ts,'MPEG-TS segment receives only the initial metadata prefix');
$filter=new DubRadioCoverFilter(function(){throw new Exception('short payload');});check($filter->feed('abc').$filter->finish()==='abc','short/corrupt source is never modified');
dub_write($dir.'/lease-'.$generation.'.json',array('expires'=>time()+100));
$hls="#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"key.bin\"\n#EXTINF:2,\none.aac\n#EXT-X-KEY:METHOD=NONE\n#EXT-X-BYTERANGE:100@0\n#EXTINF:2,\ntwo.aac\n#EXTINF:2,\nthree.aac\n#EXT-X-MAP:URI=\"init.mp4\"\n";
dub_hls($hls,'https://radio.invalid/live.m3u8',$dir,$generation,time()+100);$objects=array();foreach(glob($dir.'/lease-'.$generation.'-*.json')as$p){$q=dub_read($p);$objects[basename(parse_url($q['url'],PHP_URL_PATH))]=$q;}
check(empty($objects['key.bin']['art_eligible']) && empty($objects['one.aac']['art_eligible']),'encryption keys and encrypted media are unchanged');
check(empty($objects['two.aac']['art_eligible']) && empty($objects['init.mp4']['art_eligible']),'byte-range and initialization objects are unchanged');
check(!empty($objects['three.aac']['art_eligible']),'plain full media segment is eligible');
echo 'TOTAL '.$checks." cover checks passed\n";
