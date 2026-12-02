<?php
/* Replay the native status order recorded on tv188b/r25, 2026-11-30. */
require dirname(__FILE__).'/persistent_hifi.php';
$beforeChecks=$checks;
$dir.='/transition305';dub_dir($dir);dub_dir($dir.'/tmp');dub_dir($dir.'/data');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');
$global=$dir.'/system/tmp';file_put_contents($global.'/audio_player_cover.jpg','original');file_put_contents($global.'/audio_player_tags.properties','original tags');
class Publisher305 extends DubExternalArtwork {public $writes=0;function publish($f,$t,$a,$g){$this->writes++;parent::publish($f,$t,$a,$g);}}
$d=new DubDune($dir.'/tmp',$base.'/plugin');$h=new NativeAdapter();$h->d=$d;$d->http=$h;$d->configureHifi($probe);
$d->externalArtwork=new Publisher305($dir.'/tmp',$global);
$jobs=new PreparedJobs($dir.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;$music=new MusicAdapter();$music->codec='mp3';
$b=new DubBridge($d,$music,function($p){},$dir.'/data',$dir.'/tmp','midi');
$image1=file_get_contents($base.'/tests/fixtures/external220-large.jpg');$image2=file_get_contents($base.'/tests/fixtures/external220-small.jpg');
function ready305($jobs,$id,$image) {
    $jobs->ready($id);$path=$jobs->tmp.'/audio-ready-'.$id.'.json';$r=dub_read($path);
    $r['artwork_file']=dub_external_image_save($jobs->tmp,$id,$image);dub_write($path,$r);
}
$b->update(state('cover305-first'));$b->connect();ackMute($b);ready305($jobs,$b->loadingJob,$image1);step($b);
check(file_get_contents($global.'/audio_player_cover.jpg')==='original' && $d->externalArtwork->writes===0,'music launch does not expose cover before native UI reset');
step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);
check(!$b->pending && file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->externalArtwork->writes===1,'first advancing new file commits one cover');
$h->s['playback_position']='15';$b->update(state('cover305-second'));ready305($jobs,$b->loadingJob,$image2);step($b);
check($h->nexts===1 && file_get_contents($global.'/audio_player_cover.jpg')===$image1,'NEXT preserves current cover until replacement is ready');
// Device trace: NEXT -> initializing 15 -> new URL playing 15 -> playing 1 -> 2.
$h->s['playback_position']='15';step($b);
check($b->pending && $b->startupPositionWait && $d->externalArtwork->writes===1,'new URL with stale 15-second position is not playback confirmation');
$h->s['playback_position']='16';step($b);
check($b->pending && $d->externalArtwork->writes===1,'increasing stale position cannot publish replacement cover');
file_put_contents($global.'/audio_player_cover.jpg','native placeholder');
$h->s['playback_position']='1';step($b);
check($b->pending && file_get_contents($global.'/audio_player_cover.jpg')==='native placeholder','position reset establishes baseline without showing new cover early');
$h->s['playback_position']='2';step($b);
check(!$b->pending && file_get_contents($global.'/audio_player_cover.jpg')===$image2 && $d->externalArtwork->writes===2,'new cover appears once after native reset and real progress');
step($b);$h->s['playback_position']='3';step($b);
check($d->externalArtwork->writes===2,'steady status polling cannot repeat music cover publication');
check(count($d->artworkDeferred)===0,'confirmed and retired generations leave no deferred images');
$b->disconnect();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original','disconnect restores original external artwork');

// The initial offset is carried by the launch command. Delay the image until
// the decoder confirms that offset with a moving clock; no later seek occurs.
$initial=state('cover305-handoff');$initial['state']['playerState']['progress']=42;
$b->update($initial);$b->connect();ackMute($b);ready305($jobs,$b->loadingJob,$image1);step($b);step($b);$h->s['playback_position']='1';step($b);
check($b->pending && $b->handoffResult==='startup_requested' && file_get_contents($global.'/audio_player_cover.jpg')==='original','initial offset sync delays image until native clock confirmation');
step($b);check(file_get_contents($global.'/audio_player_cover.jpg')==='original','wrong initial position cannot commit the handoff image');
$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);
$h->s['playback_position']=(string)($b->handoffTarget+2);step($b);
check($b->handoffResult==='startup_confirmed' && file_get_contents($global.'/audio_player_cover.jpg')===$image1,'confirmed initial offset commits prepared image');
$b->disconnect();
foreach(array('-','—','–',' - ','...','_') as $dash) {
    $meta=dub_radio_metadata(array('title'=>'Авторадио','subtitle'=>$dash));
    check($meta['title']==='' && $meta['artist']==='' && $meta['display']==='Авторадио','radio punctuation placeholder is not a song: '.$dash);
    $meta=dub_radio_metadata(array('title'=>'Авторадио'),array('nowPlaying'=>array('title'=>$dash,'artist'=>$dash)));
    check($meta['title']==='' && $meta['artist']==='','named radio fields also ignore placeholders');
}
$meta=dub_radio_metadata(array('title'=>'Авторадио'),array('nowPlaying'=>array('title'=>'Настоящая песня','artist'=>'Исполнитель')));
check($meta['title']==='Настоящая песня' && $meta['artist']==='Исполнитель','valid Yandex radio metadata preserved');
check($meta['diagnostics']['song_fields'] && strpos(json_encode($meta['diagnostics']),'Настоящая')===false,'radio diagnostics record presence without private song content');
echo 'TOTAL '.($checks-$beforeChecks)." transition 3.0.7 checks passed\n";
