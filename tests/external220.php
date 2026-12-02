<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/system');dub_dir($dir.'/system/tmp');dub_dir($dir.'/control');putenv('FS_PREFIX='.$dir.'/system');
$global=$dir.'/system/tmp';$checks=0;
function check($v,$why){global $checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
$image=file_get_contents($base.'/tests/fixtures/external220-large.jpg');$small=file_get_contents($base.'/tests/fixtures/external220-small.jpg');
$tiny=file_get_contents($base.'/tests/fixtures/minimum223-small.jpg');
check(dub_external_image_save($dir,str_repeat('1',32),$tiny)==='','undersized JPEG is never cached for display');
$i=dub_picture_info($image);check($i['width']===600 && $i['height']===600 && $i['bytes']>49152,'large 600px JPEG accepted separately');
check(dub_cover_uri(array('extra'=>array('coverURI'=>'avatars.yandex.net/get/%%')))==='https://avatars.yandex.net/get/600x600','request 600 px source');
$calls=0;$prepared=dub_cover_prepare('avatars.yandex.net/get/%%',$base.'/plugin',null,function($url)use($image,&$calls){$calls++;return $image;});
check($prepared===$image && $calls===1,'JPEG downloaded without re-encoding or quantization');
class ArtJobs220 extends DubAudioJobs {function launch($id){}}
$jobs=new ArtJobs220($dir,$base.'/plugin');dub_write($dir.'/status.json',array('service'=>true,'updated'=>time()));
$id=$jobs->begin(array('codec'=>'m3u8','url'=>'https://radio.invalid/test.m3u8','cover'=>'avatars.yandex.net/get/%%','title'=>'Трек один','artist'=>'Исполнитель'));
check(dub_prepare_flac_job($dir,$base.'/plugin',$id,$dir.'/control',function($url)use($image){return $image;}),'real preparation worker writes large JPEG');
$r=$jobs->poll($id);check($r['state']==='ready' && file_get_contents($r['artwork_file'])===$image,'ready result carries separate JPEG');
check(strpos(file_get_contents($r['cover_tag']),'APIC')===false && filesize($r['cover_tag'])<4096,'radio carries text only, not large image');
check(!file_exists($global.'/audio_player_cover.jpg'),'preparation never publishes future artwork');
$jobs->cancel($id);check(!is_file($r['artwork_file']),'cancel removes job-owned image');
$a=str_repeat('a',32);$b=str_repeat('b',32);$c=str_repeat('c',32);
$path1=dub_external_image_save($dir,str_repeat('d',32),$image);$path2=dub_external_image_save($dir,str_repeat('e',32),$small);
check(dub_external_image_path($dir,$path1)===$path1 && dub_external_image_path($dir,$base.'/tests/fixtures/external220-large.jpg')==='','only own nonce-scoped cache image accepted');
file_put_contents($global.'/audio_player_cover.jpg','original cover');file_put_contents($global.'/audio_player_tags.properties','original tags');
class Publisher220 extends DubExternalArtwork {public $publications=0;function publish($f,$t,$a,$g){$this->publications++;parent::publish($f,$t,$a,$g);}}
class Dune220 extends DubDune {public $s=array('player_state'=>'navigator');function command($cmd,$params=array()){return $this->s;}}
$dune=new Dune220($dir,$base.'/plugin');$publisher=new Publisher220($dir,$global);$dune->externalArtwork=$publisher;
$url=function($g){return 'http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/audio/'.$g.'.mp3';};
foreach(array($a=>$path1,$b=>$path2,$c=>'') as $g=>$f){$dune->playbacks[$g]=$url($g);dub_write($dir.'/lease-'.$g.'.json',array('expires'=>time()+100,'artwork_file'=>$f,'artwork_title'=>'Трек '.$g[0],'artwork_artist'=>'Artist'));}
$dune->s=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>$url($a));$dune->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'confirmed initializing URL publishes before playing');
$dune->s['playback_state']='playing';$dune->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image && strpos(file_get_contents($global.'/audio_player_tags.properties'),'Трек a')!==false,'actual current track publishes large JPEG and metadata');
$dune->status();check($publisher->publications===1,'repeated status does not rewrite artwork');
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'future prepared track does not replace current cover');
$dune->s['playback_url']='';$dune->s['playback_state']='initializing';$dune->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'gap between tracks preserves current cover');
$dune->s['playback_url']=$url($b);$dune->s['playback_state']='paused';$dune->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$small && $publisher->publications===2,'confirmed new track updates even while paused');
$dune->s['playback_url']=$url($c);$dune->s['playback_state']='playing';$dune->status();clearstatcache();
check(!is_file($global.'/audio_player_cover.jpg') && strpos(file_get_contents($global.'/audio_player_tags.properties'),'Трек c')!==false,'missing cover clears previous track picture');
$dune->releaseArtwork();check(file_get_contents($global.'/audio_player_cover.jpg')==='original cover' && file_get_contents($global.'/audio_player_tags.properties')==='original tags','disconnect restores originals');
$dune->s['playback_url']=$url($a);$dune->status();file_put_contents($global.'/audio_player_cover.jpg','other player');
$dune->s['playback_url']='http://media.invalid/movie.mp4';$dune->s['is_video']='1';$dune->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='other player','ownership loss preserves subsequently changed picture');
$legacy=$dir.'/art-'.str_repeat('2',32).'.jpg';file_put_contents($legacy,$tiny);
$publisher->publish($legacy,'Small','Artist',$a);clearstatcache();
check(!is_file($global.'/audio_player_cover.jpg'),'old undersized cache also clears previous artwork rather than displaying small cover');
$publisher->publish($path1,'Restart','Artist',$a);$recovery=new DubExternalArtwork($dir,$global);$recovery->restore();
check(file_get_contents($global.'/audio_player_cover.jpg')==='other player','new process can recover recorded owner state');
$orphan=dub_external_image_save($dir,str_repeat('f',32),$small);touch($orphan,time()-1000);touch($path1,time()-1000);dub_external_image_collect($dir);
check(!is_file($orphan) && is_file($path1),'orphan image collected while active lease image retained');
$audio=file_get_contents($base.'/tests/fixtures/external220-tone.mp3');file_put_contents($dir.'/input.mp3',$audio);
dub_mp3_tag_copy($dir.'/input.mp3',$dir.'/output.mp3','Тест','Artist',null);
$out=file_get_contents($dir.'/output.mp3');$n=0;for($j=6;$j<10;$j++)$n=$n*128+ord($out[$j]);
check(substr($out,10+$n)===$audio && strpos(substr($out,0,10+$n),'APIC')===false && $n<4096,'MP3 retains MPEG bytes and small text-only tags');
check(strpos(dub_audio_id3('T','A',$image),'APIC')===false,'large image cannot accidentally return to MP3 front tag');
echo 'TOTAL '.$checks." external artwork checks passed\n";
