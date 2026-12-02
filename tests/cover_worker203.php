<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/audio_cache.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/control');$checks=0;
function check($v,$why){global$checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
function stateOf($jobs,$id){$r=$jobs->poll($id);return $r['state'];}
class RadioCoverJobs extends DubAudioJobs {function launch($id) {}}
$jobs=new RadioCoverJobs($dir,$base.'/plugin');
dub_write($dir.'/status.json',array('service'=>true,'updated'=>time()));
$id=$jobs->begin(array('codec'=>'m3u8','url'=>'https://radio.invalid/live.m3u8','title'=>'Radio','artist'=>'Station','cover'=>''));
check(stateOf($jobs,$id)==='waiting','radio not ready before cover preparation');
check(!glob($dir.'/cover-*.id3'),'no pre-existing cover can leak into the new radio job');
check(dub_prepare_flac_job($dir,$base.'/plugin',$id,$dir.'/control'),'real radio preparation completes without fetching audio');
$r=$jobs->poll($id);check($r['state']==='ready' && !empty($r['artwork_ready']) && empty($r['file']),'radio ready contains a local tag, not a fake audio file');
$tag=file_get_contents($r['cover_tag']);check(strpos($tag,'APIC')===false && strpos($tag,'TIT2')!==false,'radio has text metadata only; artwork is no longer prefixed to audio');
check(!glob($dir.'/cache-*'),'radio worker does not decode/cache/re-encode live audio');
$raw=dub_read($dir.'/audio-ready-'.$id.'.json');check($raw['cover_bytes']<=49152 && $raw['cover_width']<=256 && $raw['cover_height']<=256,'worker records validated size bounds before publication');
$gen=str_repeat('a',32);$path=dub_cover_install($dir,$r['cover_tag'],$gen);$jobs->take($id);
check(is_file($path) && stateOf($jobs,$id)==='failed','taken job cannot be reused as another track');
check(!dub_prepare_flac_job($dir,$base.'/plugin',$id,$dir.'/control') && is_file($path),'late cancelled worker cannot delete a tag owned by the active generation');
$id2=$jobs->begin(array('codec'=>'m3u8','url'=>'https://radio.invalid/live.m3u8','cover'=>''));$jobs->cancel($id2);
check(!dub_prepare_flac_job($dir,$base.'/plugin',$id2,$dir.'/control') && !is_file($dir.'/audio-ready-'.$id2.'.json'),'cancel before download cannot publish stale ready');
$id3=$jobs->begin(array('codec'=>'mp3','url'=>'https://fixture.invalid/music.mp3','cover'=>''));$file=$dir.'/cache-'.$id3.'.mp3';file_put_contents($file,'fixture');
dub_write($dir.'/audio-ready-'.$id3.'.json',array('state'=>'ready','file'=>$file,'tagged'=>true));
check(stateOf($jobs,$id3)==='failed','audio file alone cannot be handed to music player without cover readiness');
$jobs->cancel($id3);
$id4=$jobs->begin(array('codec'=>'m3u8','url'=>'https://radio.invalid/live.m3u8','cover'=>'https://avatars.yandex.net/get/%%'));
$duringDownload=false;
$fetch=function($url) use ($jobs,$id4,$dir,$base,&$duringDownload) {
    $duringDownload=stateOf($jobs,$id4)==='waiting' && !is_file($dir.'/audio-ready-'.$id4.'.json');
    return dub_cover_fallback($base.'/plugin');
};
check(dub_prepare_flac_job($dir,$base.'/plugin',$id4,$dir.'/control',$fetch) && $duringDownload,'actual worker cannot expose a track while image fetch is still executing');
check(stateOf($jobs,$id4)==='ready','only completed local picture/tag releases the preparation gate');
$jobs->cancel($id4);
echo 'TOTAL '.$checks." cover worker checks passed\n";
