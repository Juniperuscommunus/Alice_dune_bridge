<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/yandex.php';require $base.'/plugin/lib/bridge.php';
$checks=0;function last10($a,$k){$r=end($a);return $r[$k];}function ck($v,$why){global$checks;if(!$v)throw new Exception($why);$checks++;}
class Jobs10Fake extends M10Jobs{
 function launch($id,$kind){}
 function finish($id,$cover=false){$f=$this->tmp.'/cache-'.$id.'.flac';file_put_contents($f,'fLaC'.str_repeat('a',8192));m10_save($this->tmp,$id,array('state'=>'complete','bytes'=>8196,'length'=>8196,'ready'=>true,'file'=>$f,'codec'=>'flac'));if($cover)file_put_contents($this->tmp.'/music10-cover-'.$id.'.json','{}');}
}
class Dune10Fake extends DubDune{
 public $s=array('protocol_version'=>'6','player_state'=>'navigator'),$commands=array(),$launches=0,$nexts=0,$stops=0,$seeks=0;
 function status(){return $this->s;}
 function primeArtwork($g,$opening=false){}
 function releaseArtwork(){}
 function publishArtwork($g,$prime=false){return true;}
 function prepareForBridge(){return $this->s;}
 function nativeOpen($i){$q=$this->queue;$key=$q['slots'][$i];$lease=dub_read($this->tmp.'/lease-'.$key.'.json');ck(!empty($lease['music10_job']) && !empty($lease['file']),'native cannot open pending bytes');$this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$this->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$q['ext'],'playback_position'=>0,'playback_duration'=>180,'playback_is_buffering'=>'0','is_video'=>'0');}
 function command($c,$p=array()){$this->commands[]=array($c,$p);if($c==='launch_media_url'){$this->launches++;$r=dub_read($this->tmp.'/active.json');$this->nativeOpen(dub_get($r,'start_index',$this->queueIndex));dub_write($this->tmp.'/active.used',$r['generation']);}
 if($c==='playback_action' && $p['action']==='next'){$this->nexts++;$this->nativeOpen($this->queueIndex);}
 if($c==='playback_action' && $p['action']==='stop'){$this->stops++;$this->s=array('protocol_version'=>'6','player_state'=>'navigator');}
 if($c==='set_playback_state'){if(isset($p['position']))$this->seeks++;if(isset($p['speed']))$this->s['playback_state']=$p['speed']?'playing':'paused';}
 return $this->s;}
}
function snapshot10($id,$playing=true,$progress=0,$volume=.6){return array('state'=>array('playing'=>$playing,'volume'=>$volume,'aliceState'=>'IDLE','playerState'=>array('type'=>'Track','id'=>(string)$id,'duration'=>180,'progress'=>$progress,'title'=>'Test')));}
function fixture10($name){global$base;$root=$GLOBALS['argv'][1].'/'.$name;dub_dir($root.'/data');dub_dir($root.'/tmp');if(getenv('M10_PLAYER')==='normal')dub_write($root.'/data/config.json',array('music_player'=>'normal'));$d=new Dune10Fake($root.'/tmp',$base.'/plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$events=new stdClass();$events->rows=array();$events->at=1000;$b=new DubBridge($d,null,function($p)use($events){$events->rows[]=$p;},$root.'/data',$root.'/tmp','test');$b->clock=function()use($events){return $events->at;};$j=new Jobs10Fake($root.'/tmp',$root.'/data',$base.'/plugin');$b->jobs=$j;return array($b,$d,$j,$events);}
function tick10($b,$e,$dt=.2){$e->at+=$dt;$b->tick();}
function start10($name){list($b,$d,$j,$e)=fixture10($name);$b->update(snapshot10(1001,true,90));$b->connect();ck($e->rows[0]['command']==='next','already-playing startup asks NEXT');$b->update(snapshot10(1001,false,91));ck(!$b->candidate,'pause ack does not start previous song');$b->update(snapshot10(1002,true));$j->finish($b->candidate['job']);tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);ck($b->current && $b->current['id']==='1002' && $b->confirmed,'new track confirmed by movement');return array($b,$d,$j,$e);}
list($b,$d,$j,$e)=start10('long-run');ck($b->muted,'mute only after native progress');$expected=1002;
for($i=0;$i<300;$i++){
 $b->update(snapshot10($expected,true,11,0));ck($b->handoffResult==='station_clock_confirmed','clock correction acknowledged');
 $d->s['playback_position']=170;$old=$expected;$b->update(snapshot10($old,false,180,0));$expected++;
 $b->update(snapshot10($expected,true,0,0));ck($b->candidate['mode']==='natural_end','source EOF selects next without a skip');$j->finish($b->candidate['job']);tick10($b,$e);
 ck($b->candidate['published'] && $d->s['playback_position']===170,'ready next is published before audible EOF');
 ck(!$b->sourcePause && $d->s['playback_state']==='playing','EOF pulse never pauses old audio');
 $d->s['playback_state']='stopped';$d->s['playback_position']=180;tick10($b,$e,6);ck($b->enabled,'EOF gap with prepared successor is not user STOP');
 $d->nativeOpen($d->queueIndex);tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);ck($b->current['id']===(string)$expected,'natural transition confirms successor');
 ck(abs($b->handoffTarget-11)<.01,'lead is reset per track and never accumulates');
}
ck($d->nexts===0 && $d->seeks===0 && $d->stops===0 && $d->launches===1,'300 transitions: no native NEXT SEEK STOP or relaunch');
// A stable user pause is supported, while source position jumps never seek Dune.
$b->update(snapshot10($expected,false,15,0));tick10($b,$e,1.3);ck($b->sourcePause && $d->s['playback_state']==='paused','Station pause supported after debounce');
$b->update(snapshot10($expected,true,15,0));ck(!$b->sourcePause && $d->s['playback_state']==='playing','Station resumes native pause');
$b->update(snapshot10($expected,true,90,0));tick10($b,$e);ck($d->seeks===0,'clock jump never seeks audible music');
$d->s['playback_state']='paused';tick10($b,$e);ck($b->nativePause && last10($e->rows,'command')==='pause','remote PAUSE sends Station pause');
$d->s['playback_state']='playing';tick10($b,$e);ck(!$b->nativePause && last10($e->rows,'command')==='play','remote PLAY resumes Station');
$b->connectionLost();tick10($b,$e);ck($b->enabled && $d->stops===0,'controller connection loss does not cut audio');
// Explicit native STOP remains unambiguous, including exactly at EOF.
$d->s['playback_position']=180;dub_write($b->tmp.'/music10-control.json',array('command'=>'stop'));tick10($b,$e);
ck(!$b->enabled && $d->stops===1,'STOP closes bridge at EOF too');ck(last10($e->rows,'command')==='setVolume' && abs(last10($e->rows,'volume')-.6)<.01,'STOP restores Station volume');
list($b,$d,$j,$e)=fixture10('next-timeout');$b->update(snapshot10(50,true,100));$b->connect();for($i=0;$i<5;$i++)tick10($b,$e,3);$count=0;foreach($e->rows as$r)if($r['command']==='next')$count++;ck($count===1 && !$b->enabled && $b->failure==='STATION_NEXT_TIMEOUT','startup NEXT sent once and bounded');
// PAUSE/PLAY also work before the first decoder position has advanced.
list($b,$d,$j,$e)=fixture10('opening-pause');$b->update(snapshot10(1001,false));$b->connect();$b->update(snapshot10(1002,true));$j->finish($b->candidate['job']);tick10($b,$e);$d->s['playback_state']='paused';tick10($b,$e);ck($b->nativePause && last10($e->rows,'command')==='pause','pause during opening reaches Station');
$b->update(snapshot10(1002,false));$d->s['playback_state']='playing';tick10($b,$e);ck(!$b->nativePause && last10($e->rows,'command')==='play','resume during opening reaches Station');$b->disconnect();
// Artwork arriving after audio readiness must not relaunch or seek the player.
list($b,$d,$j,$e)=start10('late-cover');$job=$b->current['job'];$art=$b->tmp.'/art-'.$job.'.jpg';copy(dirname(__FILE__).'/cover.jpg',$art);dub_write($b->tmp.'/music10-cover-'.$job.'.json',array('file'=>$art));$before=count($d->commands);tick10($b,$e);$lease=dub_read($b->tmp.'/lease-'.$b->generation.'.json');ck($lease['artwork_file']===realpath($art) && count($d->commands)===$before,'late artwork changes metadata only');$b->disconnect();
// A source running ahead must not revoke a natural successor already opened for prefetch.
list($b,$d,$j,$e)=start10('source-ahead');$d->s['playback_position']=170;$b->update(snapshot10(1003,true));$j->finish($b->candidate['job']);tick10($b,$e);$protected=$b->candidate['job'];
$b->update(snapshot10(1004,true));ck($b->candidate['id']==='1003' && $b->deferredPlayer['id']==='1004' && is_file($b->tmp.'/music10-job-'.$protected.'.json'),'source advance preserves already preloaded bytes');
$d->nativeOpen($d->queueIndex);tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);ck($b->current['id']==='1003' && $b->candidate['id']==='1004','deferred source starts preparing after audible successor confirms');$b->disconnect();
// Bounded queue renewal happens after EOF, never while the final song is audible.
list($b,$d,$j,$e)=start10('queue-renew');$d->queue['slots']=array_slice($d->queue['slots'],0,1);dub_write($d->tmp.'/queue-'.$d->queue['id'].'.json',$d->queue);$d->s['playback_position']=170;
$b->update(snapshot10(1003,true));$j->finish($b->candidate['job']);tick10($b,$e);ck(!$b->candidate['published'] && $d->stops===0,'queue exhaustion never cuts last tail');
$d->s['playback_state']='stopped';$d->s['playback_position']=180;tick10($b,$e);ck($b->candidate['published'] && $d->stops===1 && $d->launches===2,'queue renewed only after last EOF');$b->disconnect();
// Repeat-one is a new playback generation even when the Yandex track ID is unchanged.
list($b,$d,$j,$e)=start10('repeat');$b->update(snapshot10(1002,true,11,0));$d->s['playback_position']=170;$b->update(snapshot10(1002,true,179,0));$b->update(snapshot10(1002,true,0,0));
ck($b->candidate && $b->candidate['id']==='1002' && $b->candidate['mode']==='natural_end','repeat-one creates an independent generation');
$j->finish($b->candidate['job']);tick10($b,$e);ck($b->candidate['published'] && $d->nexts===0,'repeat-one preloads without cutting tail');$b->disconnect();
// Manual NEXT can supersede an already preloaded natural successor without reusing its URL.
list($b,$d,$j,$e)=start10('supersede');$d->s['playback_position']=170;$b->update(snapshot10(1003,true));$j->finish($b->candidate['job']);tick10($b,$e);$abandoned=$b->candidate['generation'];
$b->control('next');$b->update(snapshot10(1004,true));$j->finish($b->candidate['job']);tick10($b,$e);
ck($b->candidate['generation']!==$abandoned && $d->queueIndex===2,'manual successor has distinct slot and URL');
ck($d->launches===2 && $d->queueUrlIndex($d->s)===2,'manual jump targets exact slot, never abandoned prefetch');$b->disconnect();
list($b,$d,$j,$e)=start10('quiet-controls');$pauseCount=count($e->rows);$b->control('pause');ck($d->s['playback_state']==='paused' && last10($e->rows,'command')==='pause','quiet-screen PAUSE reaches native player and Station');
$b->control('play');ck($d->s['playback_state']==='playing' && last10($e->rows,'command')==='play','quiet-screen PLAY resumes native player and Station');
$b->control('play');ck(count($e->rows)===$pauseCount+2,'PLAY while already playing has no side effects');
$b->disconnect();
require dirname(__FILE__).'/reopen8.inc.php';
require dirname(__FILE__).'/playlist_engine9.inc.php';
echo json_encode(array('passed'=>true,'checks'=>$checks,'natural_transitions'=>300,'native_seek_calls'=>0,'native_next_calls'=>0,'native_launches'=>1))."\n";
