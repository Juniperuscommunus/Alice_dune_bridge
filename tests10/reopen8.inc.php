<?php
/* Loaded after engine.php fixtures. Launches pass through production GUI play(),
 * including the active.used receipt which the older mocks skipped entirely. */
class DunePluginFw {public static $instance;}
require_once $base.'/plugin/main.php';
list($b,$d,$j,$e)=start10('voice-unknown-duration');$d->s['playback_position']=20;
$partial=snapshot10(1002,true,25);unset($partial['state']['playerState']['duration']);$b->update($partial);$b->update(snapshot10(1003,true));
ck($b->candidate['mode']==='manual_change','unknown source duration cannot fabricate natural EOF');$b->disconnect();
class LaunchUi8 extends DubPluginFw {function initPaths(){}function start($r=false){}}
class GuiDune8 extends Dune10Fake {
 public $ui,$defer=false,$pendingAction=null;
 function command($c,$p=array()){
  if($c!=='launch_media_url')return parent::command($c,$p);
  $this->launches++;$this->commands[]=array($c,$p);
  $this->pendingAction=$this->ui->play();
  $this->s=array('protocol_version'=>'6','player_state'=>'navigator');
  if(!$this->defer)$this->completeGui();
  return $this->s;
 }
 function completeGui(){
  ck(is_array($this->pendingAction) && $this->pendingAction['handler_string_id']==='playlist_play','actual GUI accepts this launch receipt');
  $this->nativeOpen($this->pendingAction['data']['start_index']);
 }
}
function reopen8($name){
 global$base;
 list($b,$old,$j,$e)=fixture10($name);
 $d=new GuiDune8($b->tmp,$base.'/plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$b->dune=$d;
 $ui=new LaunchUi8();$ui->tmp=$b->tmp;$ui->data=$b->data;$ui->base=$d->base.'/cgi-bin/plugins/yandex_dune_bridge/';$d->ui=$ui;
 $b->update(snapshot10(1001,true,90));$b->connect();$b->update(snapshot10(1002,true));$j->finish($b->candidate['job']);tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);
 ck($b->current && $b->current['id']==='1002','GUI initial playback confirmed');
 $d->s['playback_position']=170;$b->update(snapshot10(1003,true));$j->finish($b->candidate['job']);tick10($b,$e);
 ck($b->candidate['published'] && $d->queueIndex===1,'natural successor already published');
 // Voice NEXT arrives while that successor is preloaded. It is not a remote
 // control request, so production must classify the Station event itself.
 $d->s['playback_position']=20;$d->defer=true;$b->update(snapshot10(1004,true));$j->finish($b->candidate['job']);tick10($b,$e);
 ck($b->candidate['mode']==='manual_change' && $d->queueIndex===2,'voice skip uses a fresh replacement slot');
 ck(is_array($d->pendingAction),'reopen is not discarded as already used');
 ck($ui->play()===null,'duplicate GUI delivery is idempotent');
 return array($b,$d,$j,$e);
}
list($b,$d,$j,$e)=reopen8('gui-delayed');tick10($b,$e,2);tick10($b,$e,7);
ck($b->enabled && $b->reopeningGeneration!=='','navigator during known reopen is not user STOP');
$d->completeGui();tick10($b,$e);$d->s['playback_position']=1;tick10($b,$e);
ck($b->current['id']==='1004' && $b->reopeningGeneration==='' && $b->enabled,'replacement confirmed after delayed GUI start');$b->disconnect();
list($b,$d,$j,$e)=reopen8('gui-stop');dub_write($b->tmp.'/music10-control.json',array('command'=>'stop'));tick10($b,$e);
ck(!$b->enabled,'explicit STOP closes even during reopen');
list($b,$d,$j,$e)=reopen8('gui-timeout');tick10($b,$e,31);
ck(!$b->enabled && $b->failure==='M10_REOPEN_TIMEOUT','reopen has a fixed failure deadline');
list($b,$d,$j,$e)=reopen8('gui-foreign');$d->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','is_video'=>'1','playback_url'=>'https://example.org/movie');tick10($b,$e);
ck(!$b->enabled && $b->error==='ownership_lost','foreign playback is never protected by reopen grace');
