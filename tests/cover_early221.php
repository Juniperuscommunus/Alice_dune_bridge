<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/system');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');
$global=$dir.'/system/tmp';$checks=0;
function check($v,$why){global $checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
class EarlyDune221 extends DubDune {
    public $s=array('player_state'=>'navigator'),$events=array(),$global;
    function command($cmd,$params=array()) {
        $this->events[]=array('command'=>$cmd,'params'=>$params,'picture'=>@file_get_contents($this->global.'/audio_player_cover.jpg'));
        return $this->s;
    }
}
$image1=file_get_contents($base.'/tests/fixtures/external220-large.jpg');$image2=file_get_contents($base.'/tests/fixtures/external220-small.jpg');
$path1=dub_external_image_save($dir,str_repeat('d',32),$image1);$path2=dub_external_image_save($dir,str_repeat('e',32),$image2);
file_put_contents($global.'/audio_player_cover.jpg','original');file_put_contents($global.'/audio_player_tags.properties','original tags');
$a=str_repeat('a',32);$b=str_repeat('b',32);$c=str_repeat('c',32);
$d=new EarlyDune221($dir,$base.'/plugin');$d->global=$global;$d->hifi=true;$d->nativeQueue=true;
class PhasePublisher222 extends DubExternalArtwork {public $writes=0;function publish($f,$t,$a,$g){$this->writes++;parent::publish($f,$t,$a,$g);}}
$d->externalArtwork=new PhasePublisher222($dir,$global);
$d->queue=array('id'=>str_repeat('9',32),'ext'=>'mp3','hifi'=>true,'slots'=>array($a,$b,$c),'titles'=>array(),'expires'=>time()+500,'launched'=>false);
$info=array('url'=>'https://fixture.invalid/song.mp3','codec'=>'mp3','tagged'=>true,'artwork_file'=>$path1,'artwork_title'=>'First','artwork_artist'=>'Artist');
$d->start($info,'First',$a);
$launch=null;foreach($d->events as $e)if($e['command']==='launch_media_url')$launch=$e;
check($launch!==null && $launch['picture']===$image1,'first cover exists before initial launch command');
$d->status();check(file_get_contents($global.'/audio_player_cover.jpg')===$image1,'asynchronous launch still reporting navigator preserves primed cover');
$url=function($g){return 'http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/audio/'.$g.'.mp3';};
$d->s=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>$url($a),'playback_duration'=>100,'playback_position'=>99,'playback_is_buffering'=>'0');$d->status();
check($d->artworkPrimed==='' && $d->artworkGeneration===$a,'initializing confirms and reasserts artwork before playing');
// Simulate native reset after initializing and again after decoder readiness.
file_put_contents($global.'/audio_player_cover.jpg','native placeholder');
$d->s['playback_state']='playing';$d->s['playback_position']=99;$d->s['playback_is_buffering']='1';$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='native placeholder','buffering cannot prematurely consume decoder-ready confirmation');
$d->s['playback_is_buffering']='0';$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkPhase===1,'decoder readiness restores cover after late native reset');
$d->status();check($d->artworkPhase===1,'stale positive position alone cannot consume progression confirmation');
$d->s['playback_position']=0;$d->status();check($d->artworkPhase===1,'position reset establishes a new baseline rather than proof of progress');
file_put_contents($global.'/audio_player_cover.jpg','native placeholder');
$d->s['playback_position']=1;$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkPhase===2,'first positive audio position restores cover after second native reset');
$writes=$d->externalArtwork->writes;$d->status();$d->s['playback_position']=2;$d->status();
check($d->externalArtwork->writes===$writes,'stable playback does not continuously rewrite artwork');
$d->s['playback_position']=99;
$d->s['playback_state']='playing';$second=$info;$second['artwork_file']=$path2;$second['artwork_title']='Second';
$d->start($second,'Second',$b,$a);
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkGeneration===$a,'ready next file near EOF does not replace artwork while old track plays');
$d->s['playback_position']=20;$d->advance($b);
$next=null;foreach($d->events as $e)if($e['command']==='playback_action')$next=$e;
check($next!==null && $next['params']['action']==='next' && $next['picture']===$image2,'manual NEXT sees new artwork before command dispatch');
$d->status();check(file_get_contents($global.'/audio_player_cover.jpg')===$image2,'late old-URL status cannot flash previous artwork back');
$d->s['playback_url']=$url($b);$d->s['playback_state']='initializing';$d->status();
check($d->artworkGeneration===$b && $d->artworkPrimed==='','new URL confirms cover during initialization');
$d->s['playback_state']='playing';$d->s['playback_position']=99;
$third=$info;$third['artwork_title']='Third';$d->start($third,'Third',$c,$b);
check(file_get_contents($global.'/audio_player_cover.jpg')===$image2,'next preparation still leaves current cover unchanged');
$d->s['playback_state']='deinitializing';$d->advance($c);
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkPrimed===$c,'native EOF deinitialization primes next cover without an extra NEXT');
$d->s['playback_url']='';$d->s['playback_state']='initializing';$d->advance($c);
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkPrimed===$c,'known queue opening with blank URL primes ready track early');
$d->s['playback_url']=$url($c);$d->status();
check($d->artworkGeneration===$c && strpos(file_get_contents($global.'/audio_player_tags.properties'),'Third')!==false,'third track initializes with its own metadata');
$d->primeArtwork($b);$d->artworkPrimeUntil=microtime(true)-1;$d->s['playback_state']='playing';$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->artworkGeneration===$c,'failed or delayed switch rolls back to confirmed old track after bounded grace');
$d->s['is_video']='1';$d->s['playback_url']='http://movie.invalid/movie.mp4';$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='original' && $d->artworkPrimed==='','foreign playback restores prior files and clears priming');
class FailingArtwork221 extends DubExternalArtwork {function publish($f,$t,$a,$g){throw new Exception('external_artwork_write_failed');}}
$fail=new EarlyDune221($dir,$base.'/plugin');$fail->global=$global;$fail->externalArtwork=new FailingArtwork221($dir,$global);
$fail->start($info,'Fault test',str_repeat('f',32));$launched=false;
foreach($fail->events as $e)if($e['command']==='launch_media_url')$launched=true;
check($launched && file_get_contents($global.'/audio_player_cover.jpg')==='original','artwork priming failure never prevents audio launch');
echo 'TOTAL '.$checks." early-cover transition checks passed\n";
