<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/bridge.php';
$dir=$argv[1];dub_dir($dir);$checks=0;function check($ok,$why){global $checks;if(!$ok)throw new Exception('FAIL '.$why);$checks++;}
class EofDune306 extends DubDune {public $s=array(),$commands=array();function command($cmd,$params=array()){$this->commands[]=array($cmd,$params);return $this->s;}}
$a=str_repeat('a',32);$b=str_repeat('b',32);$d=new EofDune306($dir,$base.'/plugin');$d->hifi=true;$d->nativeQueue=true;
$url=$d->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/';$d->playbacks[$a]=$url.$a.'.bin';
$d->queue=array('id'=>str_repeat('c',32),'ext'=>'bin','hifi'=>true,'slots'=>array($a,$b),'titles'=>array(),'expires'=>time()+500,'launched'=>true);$d->queueIndex=0;
$d->s=array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$d->playbacks[$a],'playback_position'=>'253','playback_duration'=>'261','playback_is_buffering'=>'0');
$info=array('url'=>'https://fixture.invalid/next.flac','codec'=>'flac','transition'=>'natural_end');
$d->start($info,'Second',$b,$a);
function nexts306($d){$n=0;foreach($d->commands as $c)if($c[0]==='playback_action' && dub_get($c[1],'action')==='next')$n++;return $n;}
check(nexts306($d)===0,'natural end at 253/261 must not send NEXT eight seconds early');
$d->s['playback_position']='260';$d->advance($b);check(nexts306($d)===0,'native final second is also preserved');
$d->s['playback_state']='deinitializing';$d->advance($b);check(nexts306($d)===0,'native EOF teardown never receives duplicate NEXT');
$d->s['playback_url']=$d->playbacks[$b];$d->s['playback_state']='playing';$d->s['playback_position']='0';$d->advance($b);check(nexts306($d)===0,'native already advanced target is not skipped');
$d->s['playback_url']=$d->playbacks[$a];$d->s['playback_position']='260';$info['transition']='manual_change';$d->start($info,'Manual',$b,$a);
check(nexts306($d)===1,'manual skip remains immediate even in final native second');
$d->advanceAt=0;$d->s['is_video']='1';$d->s['playback_url']='http://foreign.invalid/movie.mp4';$d->advance($b);
check(nexts306($d)===1,'foreign movie never receives NEXT');
$d->revoke($b);check(!isset($d->transitionModes[$b]),'revoked generation clears transition policy');
echo 'TOTAL '.$checks." EOF 3.0.7 checks passed\n";
