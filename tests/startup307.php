<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);dub_dir($dir.'/data');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');$global=$dir.'/system/tmp';
$checks=0;function check($ok,$why){global $checks;if(!$ok)throw new Exception('FAIL '.$why);$checks++;}
class Publisher307 extends DubExternalArtwork {public $writes=0;function publish($f,$t,$a,$g){$this->writes++;parent::publish($f,$t,$a,$g);}}
class Dune307 extends DubDune {
    public $s=array('player_state'=>'navigator'),$commands=array(),$launchPicture='',$nextPicture='',$seeks=0,$version=10;
    function open() {$g=$this->queue['slots'][$this->queueIndex];$this->s=array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$this->playbacks[$g],'playback_position'=>'0','playback_duration'=>$this->hifi?'180':'0','playback_position_version'=>(string)++$this->version,'playback_is_buffering'=>'0','is_video'=>'0','audio_track.0.codec'=>$this->hifi?'FLAC':'AAC');}
    function command($cmd,$p=array()) {
        $this->commands[]=array($cmd,$p);
        if($cmd==='launch_media_url'){$this->launchPicture=@file_get_contents((string)getenv('FS_PREFIX').'/tmp/audio_player_cover.jpg');$this->open();}
        if($cmd==='playback_action' && $p['action']==='next'){$this->nextPicture=@file_get_contents((string)getenv('FS_PREFIX').'/tmp/audio_player_cover.jpg');$this->open();}
        if($cmd==='playback_action' && $p['action']==='stop')$this->s=array('player_state'=>'navigator');
        if($cmd==='set_playback_state' && isset($p['position']))$this->seeks++; // ACK retains stale native metadata until test advances it.
        if($cmd==='set_playback_state' && isset($p['speed']))$this->s['playback_state']=(int)$p['speed']===0?'paused':'playing';
        return $this->s;
    }
}
$image1=file_get_contents($base.'/tests/fixtures/external220-large.jpg');$image2=file_get_contents($base.'/tests/fixtures/external220-small.jpg');
$path1=dub_external_image_save($dir,str_repeat('1',32),$image1);$path2=dub_external_image_save($dir,str_repeat('2',32),$image2);
file_put_contents($global.'/audio_player_cover.jpg','original');file_put_contents($global.'/audio_player_tags.properties','original tags');
$d=new Dune307($dir,$base.'/plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$d->selectSession('FmRadio');$d->externalArtwork=new Publisher307($dir,$global);
$info=array('url'=>'https://radio.invalid/a.m3u8','codec'=>'m3u8','transition'=>'radio_change','artwork_file'=>$path1,'artwork_title'=>'Station A');
$a=$d->reserve($info);$d->start($info,'Station A',$a);
check($d->launchPicture==='original' && $d->externalArtwork->writes===0,'radio logo must not appear before native player initialization');
$d->status();check($d->externalArtwork->writes===0,'first playing radio snapshot alone does not publish logo');
$d->s['playback_position']='1';$d->confirmArtwork($a,$d->s);
check(file_get_contents($global.'/audio_player_cover.jpg')===$image1 && $d->externalArtwork->writes===1,'confirmed radio playback publishes first logo once');
$info['artwork_file']=$path2;$info['artwork_title']='Station B';$bkey=$d->reserve($info);$d->start($info,'Station B',$bkey,$a);
check($d->nextPicture===$image1 && $d->externalArtwork->writes===1,'radio NEXT retains previous logo until replacement readiness');
file_put_contents($global.'/audio_player_cover.jpg','native placeholder');$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')==='native placeholder','new radio URL cannot expose logo before native reset completes');
$rb=new DubBridge($d,new stdClass(),function($p){},$dir.'/data',$dir,'midi');
$rb->enabled=true;$rb->trackId='radio-b307';$rb->trackType='FmRadio';$rb->generation=$bkey;$rb->caption=$bkey;$rb->previousCaption=$a;
$rb->pending=true;$rb->playing=true;$rb->stage='launching';$rb->startupStartedAt=microtime(true);$rb->deadline=microtime(true)+45;
$rb->radioStation='Station B';$rb->radioMetadataHash=sha1('Station B'."\0".'Station B'."\0".'');
$rb->state=array('playing'=>true,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-b307','type'=>'FmRadio','title'=>'Station B'));$rb->stateTs=microtime(true);
foreach(array(15,16) as $oldPosition){$d->s['playback_position']=(string)$oldPosition;$rb->lastCheck=0;$rb->tick();check($rb->pending && $d->externalArtwork->writes===1,'increasing stale radio position cannot publish the new station logo');}
$d->s['playback_position']='0';$rb->lastCheck=0;$rb->tick();
$d->s['playback_position']='1';$rb->lastCheck=0;$rb->tick();check(!$rb->pending,'reset and advancing new radio position confirms startup');
$d->status();$d->s['playback_position']='2';$d->status();
check(file_get_contents($global.'/audio_player_cover.jpg')===$image2 && $d->externalArtwork->writes===2,'second station has one post-reset logo publication');
$launches=0;$stops=0;foreach($d->commands as $c){if($c[0]==='launch_media_url')$launches++;if($c[0]==='playback_action' && $c[1]['action']==='stop')$stops++;}
check($launches===1 && $stops===0,'radio fix preserves one session without STOP');

class Jobs307 extends DubAudioJobs {
    function launch($id){}
    function ready($id,$image) {$path=dub_external_image_save($this->tmp,$id,$image);dub_write($this->tmp.'/audio-ready-'.$id.'.json',array('state'=>'ready','artwork_ready'=>true,'artwork_file'=>$path,'music_plan'=>array('header'=>'','segments'=>array(array('source'=>0,'output'=>0,'length'=>1000000)),'length'=>1000000,'source_length'=>1000000,'codec'=>'flac','transcoded'=>false)));}
}
class Music307 {function track($id,$codec){return array('url'=>'https://fixture.invalid/song.flac','codec'=>'flac');}}
function step307($b){if($b->muted)$b->state['volume']=0.0;$b->lastCheck=0;$b->tick();}
function music307($pos){return array('state'=>array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('type'=>'Track','id'=>'music307','title'=>'Song','subtitle'=>'Artist','progress'=>$pos,'duration'=>180)));}
$jobs=new Jobs307($dir,$base.'/plugin');$d->audioJobs=$jobs;$b=new DubBridge($d,new Music307(),function($p){},$dir.'/data',$dir,'midi');
$b->savedVolume=0.6;$b->muted=true;$b->muteArmed=true;$b->enabled=true;$b->trackType='FmRadio';$b->trackId='radio307';$b->caption=$bkey;$b->generation=$bkey;$b->initialHandoff=false;$b->playing=true;
$b->state=array('playing'=>true,'volume'=>0.6,'aliceState'=>'IDLE','playerState'=>array('type'=>'FmRadio','id'=>'radio307'));$b->stateTs=microtime(true);
$b->update(music307(40));step307($b);check($b->initialHandoff && $jobs!==null && $b->loadingJob!=='','first music after radio arms synchronization');
$jobs->ready($b->loadingJob,$image1);step307($b);step307($b);$d->s['playback_position']='1';step307($b);
check($b->pending && $b->handoffResult==='requested' && $d->seeks===1 && $b->stage==='launching','initial seek remains pending until it settles');
$g=$b->generation;$writes=$d->externalArtwork->writes;$v=$d->s['playback_position_version'];
foreach(array(2,3,4) as $pos){$d->s['playback_position']=(string)$pos;step307($b);check($b->pending && $d->seeks===1,'stale position cannot finish or repeat the initial seek');}
$b->update(music307(0));$b->update(music307(40));check($d->seeks===1,'transient Station position resets cannot issue a second seek during synchronization');
$d->s['playback_position_version']=(string)((int)$v+1);$d->s['playback_position']='0';$d->s['playback_is_buffering']='1';step307($b);
check($b->pending && $d->externalArtwork->writes===$writes,'buffering after seek cannot declare playback or publish image');
$d->s['playback_position']=(string)$b->handoffTarget;$d->s['playback_is_buffering']='0';$d->s['playback_position_version']=(string)((int)$v+2);step307($b);step307($b);
check($b->pending && $d->externalArtwork->writes===$writes,'post-seek target without movement is not confirmation');
$d->s['playback_position']=(string)($b->handoffTarget+1);step307($b);
check(!$b->pending && $b->handoffResult==='confirmed' && $b->stage==='playing' && $d->seeks===1,'fresh moving post-seek position completes exactly one synchronization');
check($d->artworkGeneration===$g && $d->externalArtwork->writes===$writes+1,'music image is published only after synchronization settles');
$d->s['playback_position']=(string)($b->handoffTarget+2);step307($b);check($d->seeks===1 && $d->externalArtwork->writes===$writes+1,'stable synchronized playback has no repeated seek or image publication');
$b->disconnect();
echo 'TOTAL '.$checks." startup 3.0.7 checks passed\n";
