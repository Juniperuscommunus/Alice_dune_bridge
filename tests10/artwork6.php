<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));$plugin=getenv('M10_PLUGIN_ROOT');if(!$plugin)$plugin=$base.'/plugin';
require $plugin.'/lib/common.php';require $plugin.'/lib/yandex.php';require $plugin.'/lib/bridge.php';
$checks=0;function artck($ok,$msg){global$checks;if(!$ok)throw new Exception($msg);$checks++;}
class CoverJobs5 extends M10Jobs{
 function launch($id,$kind){}
 function readyFixture($id,$picture){$f=$this->tmp.'/cache-'.$id.'.flac';dub_write($f,'fLaC'.str_repeat('a',8192));m10_save($this->tmp,$id,array('state'=>'complete','bytes'=>8196,'length'=>8196,'ready'=>true,'file'=>$f,'codec'=>'flac'));if($picture!=='')$this->picture($id,$picture);}
 function picture($id,$pic){$f=dub_external_image_save($this->tmp,$id,$pic);artck($f!=='','fixture image saved');dub_write($this->tmp.'/music10-cover-'.$id.'.json',array('file'=>$f));}
}
class CoverDune5 extends DubDune {
 public $s=array('protocol_version'=>'6','player_state'=>'navigator'),$commands=array();
 function prepareForBridge(){return $this->s;}
 function nativeOpen($i){$g=$this->queue['slots'][$i];$this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$this->playbacks[$g],'playback_position'=>0,'playback_duration'=>180,'playback_is_buffering'=>'0','is_video'=>'0');}
 function command($c,$p=array()){
  if($c!=='status')$this->commands[]=array($c,$p);
  if($c==='launch_media_url'){$a=dub_read($this->tmp.'/active.json');$this->nativeOpen(dub_get($a,'start_index',$this->queueIndex));dub_write($this->tmp.'/active.used',$a['generation']);}
  if($c==='playback_action' && $p['action']==='stop')$this->s=array('protocol_version'=>'6','player_state'=>'navigator');
  return $this->s;
 }
}
function snap5($id){return array('state'=>array('playing'=>true,'volume'=>.6,'aliceState'=>'IDLE','playerState'=>array('type'=>'Track','id'=>(string)$id,'duration'=>180,'progress'=>0,'title'=>'Track '.$id,'subtitle'=>'Artist')));}
function tick5($b,$clock,$dt=.2){$clock->at+=$dt;$b->tick();}
$root=$argv[1];dub_dir($root.'/data');dub_dir($root.'/tmp');dub_dir($root.'/display');
$d=new CoverDune5($root.'/tmp',$plugin);$d->configureHifi(array('code'=>'DUNE_READY'));$d->externalArtwork=new DubExternalArtwork($root.'/tmp',$root.'/display');
$clock=new stdClass();$clock->at=1000;
$b=new DubBridge($d,null,function($p){},$root.'/data',$root.'/tmp','test');$b->clock=function()use($clock){return $clock->at;};$j=new CoverJobs5($root.'/tmp',$root.'/data',$plugin);$b->jobs=$j;
class DunePluginFw {public static $instance;}
require $plugin.'/main.php';
class CoverUi6 extends DubPluginFw {function initPaths(){}function start($r=false){}}
$ui=new CoverUi6();$ui->tmp=$root.'/tmp';$ui->data=$root.'/data';$ui->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';
function render6($shown='') {global $ui,$d;return $ui->handle(array('control_id'=>'music10_cover_tick','cover_queue'=>$d->queue['id'],'cover_shown'=>$shown));}
function image6($name) {global $ui,$d,$b;$row=dub_read($ui->tmp.'/music10-display.json');artck(dub_get($row,'generation')===$b->current['generation'],'display follows confirmed decoder generation');$a=render6();artck($a['handler_string_id']==='plugin_update_osd','actual SDK picture action emitted');$c=$a['data']['components'];artck($name===''?!$c:(count($c)===1 && $c[0]['image_url']===$ui->base.'cover/'.$name),'independent image URL matches current artwork');return $a;}
$a=file_get_contents(dirname(__FILE__).'/cover.jpg');$different=substr($a,0,2)."\xff\xfe\x00\x07cover".substr($a,2);
$display=$root.'/display/audio_player_cover.jpg';$tags=$root.'/display/audio_player_tags.properties';
$b->update(array('state'=>array('playing'=>false,'volume'=>.6,'playerState'=>array())));$b->connect();$b->update(snap5(1001));
$j->readyFixture($b->candidate['job'],$a);tick5($b,$clock);$d->s['playback_position']=1;tick5($b,$clock);
artck(is_file($display) && file_get_contents($display)===$a,'prefetched artwork published after first playback confirmation');
$firstImage='art-'.$b->current['job'].'.jpg';$a6=image6($firstImage);
$post=$a6['data']['post_action'];artck($post['handler_string_id']==='change_behaviour' && $post['data']['timer']['delay_ms']===500,'OSD rearms one-shot timer');
$actions=$post['data']['actions'];foreach(array('key_fwd','key_rew','key_right','key_left','key_0','key_9') as $key)artck($actions[$key]['params']['control_id']==='music10_block_seek','timer retains seek prohibition');
artck($actions['key_pause']['params']['control_id']==='music10_pause' && $actions['key_stop']['params']['control_id']==='music10_stop','timer retains Pause and Stop');
$same=render6($actions['timer']['params']['cover_shown']);artck($same['handler_string_id']==='change_behaviour','unchanged image is not redrawn');
$commands=count($d->commands);
@unlink($display);@unlink($tags);tick5($b,$clock,2.1);
artck(is_file($display) && file_get_contents($display)===$a,'cover restored after native music UI reset');
artck(strpos(file_get_contents($tags),'Track 1001')!==false,'title restored together with image');
artck(count($d->commands)===$commands,'cover repaint sends no player commands');
$d->s['playback_position']=170;$b->update(snap5(1002));$j->readyFixture($b->candidate['job'],$different);tick5($b,$clock);
image6($firstImage);
artck(file_get_contents($display)===$a,'prefetch never replaces cover of audible current song');
$d->nativeOpen($d->queueIndex);tick5($b,$clock);$d->s['playback_position']=1;tick5($b,$clock);
image6('art-'.$b->current['job'].'.jpg');
artck(file_get_contents($display)===$different && strpos(file_get_contents($tags),'Track 1002')!==false,'natural successor publishes its own prefetched cover');
artck(count($d->commands)===$commands,'natural cover switch never relaunches or seeks music');
$d->s['playback_position']=170;$b->update(snap5(1003));$j->readyFixture($b->candidate['job'],'');tick5($b,$clock);
$d->nativeOpen($d->queueIndex);tick5($b,$clock);$d->s['playback_position']=1;tick5($b,$clock);
image6('');
artck(!is_file($display),'missing new cover never retains previous track image');
$j->picture($b->current['job'],$a);tick5($b,$clock);
image6('art-'.$b->current['job'].'.jpg');
artck(is_file($display) && file_get_contents($display)===$a && strpos(file_get_contents($tags),'Track 1003')!==false,'late image published without waiting to start audio');
$commands=count($d->commands);tick5($b,$clock,6);$mtime=filemtime($display);tick5($b,$clock,10);
artck(count($d->commands)===$commands && filemtime($display)===$mtime,'bounded retries stop after startup window');
$bogus=$ui->handle(array('control_id'=>'music10_cover_tick','cover_queue'=>str_repeat('f',32),'cover_shown'=>'old'));artck($bogus['handler_string_id']==='plugin_update_osd' && !$bogus['data']['components'],'stale queue clears image without audio action');
artck(m10_display_image($ui->tmp,'../cover.jpg')==='' && m10_display_image($ui->tmp,'art-'.str_repeat('a',32).'.jpg/../auth.json')==='','image endpoint rejects path traversal');
$b->disconnect();artck(!is_file($ui->tmp.'/music10-display.json'),'Stop removes display snapshot');
echo json_encode(array('passed'=>true,'checks'=>$checks,'real_artwork_publisher'=>true,'native_reset_reproduced'=>true,'prefetch_and_late_images'=>true))."\n";
