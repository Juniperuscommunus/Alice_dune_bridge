<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/system');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');
$global=$dir.'/system/tmp';$checks=0;
function check($v,$m){global $checks;if(!$v)throw new Exception('FAIL '.$m);$checks++;}
class StartupDune304 extends DubDune {
    public $s=array('player_state'=>'navigator'),$commands=array(),$launchPicture='';
    function command($cmd,$params=array()) {
        $this->commands[]=$cmd;
        if($cmd==='launch_media_url')$this->launchPicture=@file_get_contents((string)getenv('FS_PREFIX').'/tmp/audio_player_cover.jpg');
        return $this->s;
    }
}
class StartupArtwork304 extends DubExternalArtwork {
    public $restoreError='';
    function restore(){try{parent::restore();}catch(Exception $e){$this->restoreError=$e->getMessage();throw $e;}}
}
$image=file_get_contents($base.'/tests/fixtures/external220-large.jpg');
$path=dub_external_image_save($dir,str_repeat('b',32),$image);
$g=str_repeat('a',32);$d=new StartupDune304($dir,$base.'/plugin');$d->hifi=true;$d->nativeQueue=true;
$d->externalArtwork=new StartupArtwork304($dir,$global);
$d->queue=array('id'=>str_repeat('c',32),'ext'=>'flac','hifi'=>true,'slots'=>array($g),'titles'=>array(),'expires'=>time()+500,'launched'=>false);
$info=array('url'=>'https://fixture.invalid/music.flac','codec'=>'flac','artwork_file'=>$path,'artwork_title'=>'Fixture','artwork_artist'=>'Artist');
file_put_contents($global.'/audio_player_cover.jpg','original');file_put_contents($global.'/audio_player_tags.properties','original tags');
$d->start($info,'Fixture',$g);
check($d->launchPicture===$image,'cover is still published before initial player launch');
$d->artworkPrimeUntil=microtime(true)-1;$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'slow initial opening does not remove cover after three seconds');
check($d->artworkOpeningGeneration===$g && $d->artworkOpeningUntil>microtime(true)+40,'initial music cover protected for full startup window');
foreach(array('navigator','black_screen','file_playback','osd_screen') as $screen) {
    $d->s=array('player_state'=>$screen,'playback_state'=>'initializing','playback_url'=>'');$d->status();
    check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'unresolved startup state keeps cover: '.$screen);
}
$d->extendArtworkOpening($g,microtime(true)+55);
$d->s=array('player_state'=>'navigator','playback_state'=>'playing','playback_url'=>'');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'unresolved opening tolerates stale playback state');
check($d->artworkOpeningUntil>microtime(true)+50,'bridge extension for first audio bytes also extends cover window');
$until=$d->artworkOpeningUntil;$d->extendArtworkOpening(str_repeat('d',32),microtime(true)+100);
check($d->artworkOpeningUntil===$until,'another generation cannot extend current cover');
$d->s=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>$d->playbacks[$g]);$d->status();
check($d->artworkOpeningGeneration===$g,'initializing URL alone cannot end startup protection');
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'confirmation never exposes original placeholder');
$d->s=array('player_state'=>'black_screen','playback_state'=>'initializing','playback_url'=>'');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image,'temporary empty status after URL confirmation keeps startup cover');
$d->s=array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$d->playbacks[$g],'playback_is_buffering'=>'0','playback_position'=>'0');$d->status();
$d->s['playback_position']='1';$d->status();
check($d->artworkOpeningGeneration==='' && $d->artworkOpeningUntil===0,'confirmed playback progress ends initial protection');
$d->s=array('player_state'=>'navigator');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original','navigation after confirmed playback restores original cover immediately');

function prime304($d,$g) {$d->primeArtwork($g,true);$d->artworkPrimeUntil=microtime(true)-1;}
prime304($d,$g);$d->artworkOpeningUntil=microtime(true)-1;$d->s=array('player_state'=>'navigator');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original' && $d->artworkOpeningGeneration==='','failed opening cannot retain artwork after deadline');
prime304($d,$g);$d->s=array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>'http://foreign.invalid/music.mp3');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original','foreign audio releases cover during protected opening');
prime304($d,$g);$d->s=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','is_video'=>'1');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original','video releases cover immediately even without URL');
prime304($d,$g);$d->s=array('player_state'=>'navigator','android_app_active'=>'1');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original','Android application releases cover immediately');
prime304($d,$g);$d->releaseArtwork();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original' && $d->artworkOpeningUntil===0,'explicit stop/disconnect cleanup clears startup guard '.json_encode(array('original'=>file_get_contents($global.'/audio_player_cover.jpg')==='original','until'=>$d->artworkOpeningUntil,'type'=>gettype($d->artworkOpeningUntil),'generation'=>$d->artworkOpeningGeneration,'restore_error'=>$d->externalArtwork->restoreError)));
// The short guard for track-to-track changes and radio remains unchanged.
$d->primeArtwork($g);check($d->artworkOpeningGeneration==='' && $d->artworkOpeningUntil===0,'ordinary NEXT cannot arm long initial-launch guard');
$d->releaseArtwork();$d->hifi=false;$d->primeArtwork($g,true);
check($d->artworkOpeningGeneration==='' && $d->artworkOpeningUntil===0,'radio startup policy unchanged');
$launches=count(array_keys($d->commands,'launch_media_url',true));
check($launches===1 && !in_array('set_playback_state',$d->commands,true) && !in_array('playback_action',$d->commands,true),'cover lifecycle issues no seek, NEXT, stop or extra launch');
echo 'TOTAL '.$checks." startup cover checks passed\n";
