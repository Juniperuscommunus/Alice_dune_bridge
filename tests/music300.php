<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);$checks=0;
function check($v,$m){global $checks;if(!$v)throw new Exception('FAIL '.$m);$checks++;}
class MemoryMusic300 extends DubMusicSource {
    public $bytes,$requests=array();
    function __construct($bytes){$this->bytes=$bytes;}
    function fetch($at,$count){$this->requests[]=array($at,$count);$b=substr($this->bytes,$at,$count);$this->length=strlen($this->bytes);$this->downloaded+=strlen($b);return $b;}
}
$bytes=file_get_contents($base.'/tests/fixtures/part_01.mp4');$src=new MemoryMusic300($bytes);$plan=dub_music_plan($src,'flac-mp4');
check($plan['codec']==='flac' && !$plan['transcoded'],'MP4 produces lossless native FLAC plan');
check($plan['preparation_bytes']<strlen($bytes),'metadata readiness precedes complete audio download');
$out='';$source=new MemoryMusic300($bytes);$source->length=strlen($bytes);
dub_music_emit($plan,$source,0,$plan['length']-1,function($b)use(&$out){$out.=$b;});
$converter=new AliceMp4Flac();$converter->convert($base.'/tests/fixtures/part_01.mp4',$dir.'/reference.flac');
check($out===file_get_contents($dir.'/reference.flac'),'range stream byte-identical to verified lossless remux');
file_put_contents($dir.'/stream.flac',$out);
foreach(array(array(0,0),array(0,41),array(39,90),array(1000,9000),array($plan['length']-200,$plan['length']-1)) as $range) {
 $part='';$source=new MemoryMusic300($bytes);$source->length=strlen($bytes);
 dub_music_emit($plan,$source,$range[0],$range[1],function($b)use(&$part){$part.=$b;});
 check($part===substr($out,$range[0],$range[1]-$range[0]+1),'virtual HTTP range matches output byte offsets');
}
check(dub_music_range('bytes=-42',$plan['length'])===array($plan['length']-42,$plan['length']-1,true),'suffix range');
foreach(array('bytes=1-0','bytes=-0','bytes=9999999999999999999-','bytes=0-1,3-4')as$r){$bad=false;try{dub_music_range($r,$plan['length']);}catch(Exception$e){$bad=true;}check($bad,'invalid range rejected');}
$source=new MemoryMusic300($out);$raw=dub_music_plan($source,'flac');check($raw['codec']==='flac' && substr(base64_decode($raw['header']),0,4)==='fLaC','native FLAC requires no remux');
$mp3=file_get_contents($base.'/tests/fixtures/mp3_probe.mp3');$source=new MemoryMusic300($mp3);$raw=dub_music_plan($source,'mp3');
check($raw['codec']==='mp3' && $raw['preparation_bytes']<strlen($mp3),'MP3 fallback is progressive too');
$mp3out='';$reader=new MemoryMusic300($mp3);$reader->length=strlen($mp3);dub_music_emit($raw,$reader,0,$raw['length']-1,function($b)use(&$mp3out){$mp3out.=$b;});
$original=fopen($base.'/tests/fixtures/mp3_probe.mp3','rb');$offset=dub_mp3_audio_offset($original,strlen($mp3));fclose($original);
check(substr($mp3out,strlen(base64_decode($raw['header'])))===substr($mp3,$offset) && strpos(base64_decode($raw['header']),'APIC')===false,'MP3 audio frames unchanged and metadata remains text only');

$source=new MemoryMusic300($bytes);$source->length=strlen($bytes);$n=0;
$sent=dub_music_emit($plan,$source,0,$plan['length']-1,function($b)use(&$n){$n++;},function()use(&$n){return $n>=2;});
check($sent<$plan['length'] && $source->downloaded<=1048576,'revoked stream stops within bounded read-ahead');

// Validate actual HTTP response rules without a network dependency.
$validator=new MemoryMusic300('');
check($validator->acceptResponse(true,0,206,array('content-range'=>'bytes 0-3/100'),'ABCD',0,3)==='ABCD','exact 206 response accepted');
foreach(array(array(true,0,200,array('content-range'=>'bytes 0-3/100'),'ABCD'),array(true,0,206,array('content-range'=>'bytes 1-4/100'),'ABCD'),array(true,0,206,array('content-range'=>'bytes 0-3/101'),'ABCD'),array(true,0,206,array('content-range'=>'bytes 0-3/100'),'ABC'),array(false,7,0,array(),''))as$case){$bad=false;try{$validator->acceptResponse($case[0],$case[1],$case[2],$case[3],$case[4],0,3);}catch(Exception$e){$bad=true;}check($bad,'ignored ranges, wrong offsets, changed lengths, truncation and network failures rejected');}
// Embedded PICTURE blocks cannot bypass the minimum-size separate-cover rule.
$si=substr($out,8,34);$withPicture='fLaC'.chr(0)."\0\0\x22".$si.chr(128|6)."\0\0\x04".'TEST'.substr($out,42);
$src=new MemoryMusic300($withPicture);$p=dub_music_plan($src,'flac');$clean='';$src=new MemoryMusic300($withPicture);$src->length=strlen($withPicture);
dub_music_emit($p,$src,0,$p['length']-1,function($b)use(&$clean){$clean.=$b;});check($clean===$out,'native FLAC removes embedded picture without changing frames or STREAMINFO');
$d=new DubDune($dir,$base.'/plugin');check($d->musicCandidates()===array('flac','flac-mp4','mp3'),'lossless variants precede MP3 fallback');
$d->configureHifi(array('code'=>'DUNE_READY'));$d->selectSession('FmRadio');check(!$d->hifi && $d->nativeQueue,'radio uses ordinary-player HLS playlist');
echo 'TOTAL '.$checks." music v3 checks passed\n";
