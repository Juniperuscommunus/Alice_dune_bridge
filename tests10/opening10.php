<?php
error_reporting(E_ALL);date_default_timezone_set('UTC');
$plugin=dirname(__FILE__).'/../plugin';
require $plugin.'/lib/common.php';require $plugin.'/lib/yandex.php';require $plugin.'/lib/bridge.php';
class OpeningDune10 extends DubDune {
 public $at=1000,$snapshot=array(),$mutations=0;
 function transitionNow(){return $this->at;}
 function status(){return $this->snapshot;}
 function command($c,$p=array()){if($c!=='status')$this->mutations++;return $this->snapshot;}
 function releaseArtwork(){}
}
$checks=0;function op10($v,$name){global$checks;if(!$v)throw new Exception($name);$checks++;}
foreach(array('normal','hifi')as$player){
 $dir=$argv[1].'/'.$player;dub_dir($dir.'/data');dub_dir($dir.'/tmp');
 $d=new OpeningDune10($dir.'/tmp',$plugin);$d->hifi=$player==='hifi';$d->nativeQueue=true;
 $g=str_repeat('a',32);$next=str_repeat('b',32);
 $d->queue=array('id'=>str_repeat('c',32),'slots'=>array($g,$next),'ext'=>'bin','launched'=>true,'expires'=>time()+100);
 $d->queueIndex=1;$d->playbacks[$g]=$d->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$g.'.bin';
 $blank=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');
 $d->snapshot=$blank;
 $b=new DubBridge($d,null,function($p){},$dir.'/data',$dir.'/tmp','fixture');
 $b->clock=function()use($d){return $d->at;};$b->enabled=true;$b->confirmed=true;$b->caption=$g;
 $b->current=array('id'=>'1001','job'=>str_repeat('d',32),'generation'=>$g,'player'=>array('duration'=>180));
 $b->tick();op10($b->enabled && $d->queueOpeningUntil===1045,'blank native handoff survives in both players');
 $d->at=1044;$b->tick();op10($b->enabled && $d->queueOpeningUntil===1045,'status polling does not renew deadline');
 $old=$blank;$old['playback_url']=$d->playbacks[$g];$old['playback_state']='playing';$old['playback_position']=179;$old['playback_is_buffering']='0';
 op10($d->queuePending($old) && $d->queueOpeningUntil===1045,'old playing URL does not renew new slot deadline');
 $d->at=1046;$b->tick();op10(!$b->enabled && $b->error==='ownership_lost','unresolved transition has bounded failure');
 op10($d->mutations===0,'unidentified opening is never stopped or sought');
 // New confirmed progress rearms a later, independent transition.
 $d->queue=array('id'=>str_repeat('c',32),'slots'=>array($g,$next),'ext'=>'bin','launched'=>true);$d->queueIndex=1;
 $d->queueOpeningUntil=1045;$ready=$old;$ready['playback_url']=$d->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$next.'.bin';$ready['playback_position']=1;
 op10($d->queuePending($ready) && $d->queueOpeningUntil===0,'new slot progress resets opening budget');
 $d->at=1100;op10($d->queuePending($blank) && $d->queueOpeningUntil===1145,'next transition gets independent budget');
 foreach(array(array('is_video'=>'1'),array('android_app_active'=>'1'),array('playback_url'=>'https://example.org/movie'),array('player_state'=>'navigator'))as$foreign){
  op10(!$d->queuePending(array_merge($blank,$foreign)),'foreign playback and navigator are not a queue opening');
 }
}
echo json_encode(array('passed'=>true,'checks'=>$checks,'hardware_tested'=>false))."\n";
