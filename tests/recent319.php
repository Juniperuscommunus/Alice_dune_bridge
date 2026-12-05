<?php
require dirname(__FILE__).'/fixtures318.php';
class DunePluginFw {public static $instance;}
require $base.'/plugin/main.php';
function private319($url){return substr_count($url,'show_in_recent:0')===1 && substr_count($url,'save_watch_history:0')===1 && strpos($url,'show_in_recent:1')===false && strpos($url,'save_watch_history:1')===false;}
$uri=dub_private_media_url('http://127.0.0.1/a.mp3|||dune_params|||engine:3,show_in_recent:1,save_watch_history:1');
check(private319($uri) && strpos($uri,'engine:3')!==false,'explicit privacy overrides history defaults and retains engine');check(dub_private_media_url($uri)===$uri,'privacy parameters are idempotent');
foreach(array(true,false) as $hifi){$q=array('slots'=>array(str_repeat('a',32),str_repeat('b',32)),'titles'=>array(),'ext'=>'mp3','hifi'=>$hifi);$body=dub_queue_body($q,'http://127.0.0.1:80');foreach(explode("\n",$body) as $line)if(strpos($line,'http://')===0)check(private319($line),'each music/radio queue entry suppresses history');check((strpos($body,'engine:3')!==false)===$hifi,'privacy does not select another engine');}
$legacy=dub_playlist_body(array('title'=>'Legacy','duration'=>12),'http://127.0.0.1/legacy.mp3');check(strpos($legacy,'show_in_recent:0,save_watch_history:0')!==false,'legacy single-item playlist also suppresses history');
$ui=new DubPluginFw();$ui->tmp=$dir.'/ui';dub_dir($ui->tmp);$ui->base='http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/';
foreach(array('playlist','audio') as $kind){$g=str_repeat($kind==='playlist'?'c':'d',32);$url=$ui->base.($kind==='playlist'?'playlist/'.$g.'.m3u':'audio/'.$g.'.mp3');dub_write($ui->tmp.'/active.json',array('generation'=>$g,'url'=>$url,'kind'=>$kind,'caption'=>'Music','expires'=>time()+30));$action=$ui->play();check(private319($action['data']['url']),'GUI launch '.$kind.' suppresses history');}
list($b,$d,$h,$j,$v)=start318('history');$launches=0;foreach($h->commands as$c)if($c['cmd']==='launch_media_url'){$launches++;check($c['media_url']==='plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}','control URI stays bare; privacy belongs to actual media URLs');}check($launches===1,'real startup path examined');$b->disconnect();
echo 'TOTAL '.$checks." no-history checks passed\n";
