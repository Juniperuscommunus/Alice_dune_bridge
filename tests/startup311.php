<?php
require dirname(__FILE__).'/persistent_hifi.php';$before311=$checks;
$dir.='/startup311';dub_dir($dir);dub_dir($dir.'/data');dub_dir($dir.'/tmp');
class Native311 extends NativeAdapter {
    public $deferredSeek=null,$pauseCount=0,$inheritPause=false;
    function openIndex($index){parent::openIndex($index);$this->s['playlist_version']='120';$this->s['playlist_index']=(string)$index;$this->s['playback_speed']='256';}
    function request($method,$url){
        parse_str(parse_url($url,PHP_URL_QUERY),$p);$cmd=dub_get($p,'cmd');
        if($cmd==='set_playback_state' && isset($p['speed'])) {
            if((int)$p['speed']===0)$this->pauseCount++;
            else {
                if($this->deferredSeek!==null){$this->s['playback_position']=(string)$this->deferredSeek;$this->deferredSeek=null;}
                if(dub_get($this->s,'playback_state')==='initializing' && dub_get($this->s,'playback_url','')==='')$this->openIndex($this->d->queueIndex);
            }
            $this->s['playback_speed']=(string)$p['speed'];
        }
        // Actual HPlayer dependency missed by the old test adapter: a paused
        // seek ACK need not initiate Range I/O or publish the new position.
        if($cmd==='set_playback_state' && isset($p['position']) && dub_get($this->s,'playback_state')==='paused') {
            $this->commands[]=$p;$this->deferredSeek=(float)$p['position'];return '<command_result><param name="command_status" value="ok"/></command_result>';
        }
        if($cmd==='playback_action' && dub_get($p,'action')==='next' && $this->inheritPause && dub_get($this->s,'playback_state')==='paused') {
            $this->commands[]=$p;$this->nexts++;
            $this->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'initializing','playback_speed'=>'0','playback_url'=>'','playback_position'=>'0','playback_is_buffering'=>'0','is_video'=>'-1','playlist_version'=>'120','playlist_index'=>(string)$this->d->queueIndex);
            return '<command_result><param name="command_status" value="ok"/></command_result>';
        }
        return parent::request($method,$url);
    }
}
$d=new LegacyTestDune($dir.'/tmp',$base.'/plugin');$h=new Native311();$h->d=$d;$d->http=$h;$d->configureHifi($probe);$jobs=new PreparedJobs($dir.'/tmp',$base.'/plugin');$d->audioJobs=$jobs;
$music=new MusicAdapter();$music->codec='flac-mp4';$vol=array();$b=new DubBridge($d,$music,function($p)use(&$vol){$vol[]=$p;},$dir.'/data',$dir.'/tmp','midi');
$m=state('live-first');$m['state']['playerState']['progress']=60;$m['state']['playerState']['duration']=300;
$b->update($m);$b->connect();ackMute($b);$fallbackCleared=$b->failure==='';$jobs->ready($b->loadingJob);step($b);
for($i=0;$i<8 && $b->pending;$i++){$h->s['playback_position']=(string)((float) $h->s['playback_position']+1);step($b);}
check(!$b->pending && $b->handoffResult==='confirmed','first music starts with a decoder whose paused seek would defer position changes');
check($h->pauseCount===0 && $h->deferredSeek===null,'initial synchronization never sends PAUSE or depends on a paused seek');
check($fallbackCleared,'successful FLAC fallback clears the obsolete unavailable-format error');
$launches=$h->launches;$paused=$b->state;$paused['playing']=false;$b->update(array('state'=>$paused));$h->inheritPause=true;
check($h->s['playback_state']==='paused','user pause is still honored');
$radio=array('state'=>array('playing'=>true,'volume'=>0,'aliceState'=>'IDLE','playerState'=>array('id'=>'radio-after-pause','type'=>'FmRadio','title'=>'Radio')),'extra'=>array('appState'=>$radioApp));
$b->update($radio);$jobs->ready($b->loadingJob);step($b);check($h->s['playback_state']==='initializing' && $h->s['playback_url']==='','fixture reproduces paused NEXT with a blank new URL');
step($b);check($h->s['playback_state']==='playing','known owned playlist is resumed before its deferred URL/decoder can become visible');
step($b);$h->s['playback_position']='1';step($b);
check($b->enabled && !$b->pending && $d->hifi && $h->launches===$launches,'radio after pause stays in the same Hi-Fi session and completes startup');
$b->pending=true;$before=count($h->commands);
$unknown=array('player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','playback_speed'=>'0','is_video'=>'-1','playlist_index'=>(string)$d->queueIndex,'playlist_version'=>'999');
check(!$b->resumePendingQueue($unknown) && count($h->commands)===$before,'a different playlist is never resumed using the blank-URL exception');
$unknown['playlist_version']='120';$unknown['playlist_index']=(string)($d->queueIndex+1);
check(!$b->resumePendingQueue($unknown),'a different slot of the same playlist is not resumed');
$b->pending=false;$b->disconnect();echo 'TOTAL '.($checks-$before311)." startup 3.1.1 regression checks passed\n";
