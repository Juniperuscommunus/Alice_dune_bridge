<?php
/* Music state machine. Native audio is authoritative; only Station's clock is
 * adjusted. No seek/catch-up is ever sent to the audible Dune track. */
require_once dirname(__FILE__).'/music10_io.php';
require_once dirname(__FILE__).'/music10_display.php';
class DubBridge {
    public $dune,$yandex,$send,$data,$tmp,$deviceId,$jobs,$clock=null;
    public $enabled=false,$restoring=false,$muted=false,$savedVolume=null,$state=array(),$stateTs=0;
    public $stage='idle',$failure='',$error='',$format='',$decoder='',$handoffTarget=null,$handoffResult='';
    public $caption='',$generation='',$current=null,$candidate=null,$lastStatus=null,$confirmed=false,$lastCheck=0,$stoppedAt=0;
    public $pauseSince=0,$sourcePause=false,$nativePause=false,$pauseEchoUntil=0,$lastVoice=0;
    public $startupNextId='',$startupNextUntil=0,$lastRewind=0,$rewindPending=null,$rewindFailures=0,$lead=10,$explicitSkip=false;
    public $lastVolume=null,$lastVolumeAt=0,$retired=array(),$connectionWarning=false,$deferredPlayer=null,$obsolete=array(),$failedTrack='';
    public $reopeningGeneration='',$reopeningUntil=0;
    public $nativeTraceShape='';
    function __construct($dune,$yandex,$send,$data,$tmp,$deviceId){
        $this->dune=$dune;$this->yandex=$yandex;$this->send=$send;$this->data=$data;$this->tmp=$tmp;$this->deviceId=$deviceId;
        $this->jobs=new M10Jobs($tmp,$data,dirname(__FILE__).'/..');$r=dub_read($data.'/restore.json');
        if(dub_get($r,'device_id')===$deviceId && isset($r['volume'])){$this->savedVolume=(float)$r['volume'];$this->restoring=true;}
    }
    function now(){return $this->clock?call_user_func($this->clock):microtime(true);}
    function emit($p){$f=$this->send;$f($p);}
    function logCode($code){$this->error=$code;dub_diagnostic($this->tmp,$code,$this->format);}
    function volume($v){if($this->lastVolume!==null && abs($this->lastVolume-$v)<.001 && $this->now()-$this->lastVolumeAt<2)return;$this->emit(array('command'=>'setVolume','volume'=>round($v,1)));$this->lastVolume=$v;$this->lastVolumeAt=$this->now();}
    function voiceVolume(){
        if($this->savedVolume===null)return;$alice=dub_get($this->state,'aliceState','IDLE');
        if(in_array($alice,array('LISTENING','SPEAKING','BUSY'),true)){$this->lastVoice=$this->now();if($this->muted){$this->volume($this->savedVolume);$this->muted=false;}}
        elseif($this->confirmed && !$this->muted){dub_write($this->data.'/restore.json',array('device_id'=>$this->deviceId,'volume'=>$this->savedVolume),true);$this->volume(0);$this->muted=true;}
    }
    function voiceDuringWait($m){} // HTTP callbacks must never mutate playback or re-enter controls.
    function connectionLost(){ $this->connectionWarning=true;dub_debug('music10',array('phase'=>'station_connection_lost')); }
    function connect(){
        if($this->enabled || $this->restoring)return;if(!$this->state || $this->now()-$this->stateTs>8)throw new Exception('station_unavailable');
        $s=$this->dune->status();if(!$this->dune->idleForLaunch($s)){$this->logCode('player_busy');return;}
        $this->enabled=true;$this->failure='';$this->deferredPlayer=null;$this->obsolete=array();$this->failedTrack='';$this->current=null;$this->candidate=null;$this->confirmed=false;$this->stoppedAt=0;
        $this->savedVolume=isset($this->state['volume'])?(float)$this->state['volume']:0.5;$this->stage='waiting';$this->logCode('bridge_waiting');
        $config=dub_read($this->data.'/config.json');
        $this->dune->musicPlayer=dub_get($config,'music_player','hifi')==='normal'?'normal':'hifi';
        $this->dune->selectSession('Track');$p=dub_get($this->state,'playerState',array());
        if(dub_get($p,'type')==='Track' && dub_get($this->state,'playing',false) && dub_track_id(dub_get($p,'id',''))!==''){
            $this->startupNextId=(string)$p['id'];$this->startupNextUntil=$this->now()+12;$this->stage='waiting_next';$this->emit(array('command'=>'next'));
        }elseif(dub_get($p,'type')==='Track' && dub_get($this->state,'playing',false))$this->select($p,'initial');
    }
    function disconnect($code='bridge_disconnected'){
        $this->reopeningGeneration='';$this->reopeningUntil=0;
        $this->enabled=false;@unlink($this->tmp.'/music10-display.json');foreach($this->obsolete as$o)$this->jobs->cancel($o['job']);$this->obsolete=array();$this->deferredPlayer=null;$this->startupNextId='';$this->startupNextUntil=0;
        if($this->candidate)$this->jobs->cancel($this->candidate['job']);if($this->current)$this->jobs->cancel($this->current['job']);
        try{if($this->caption!=='')$this->dune->stop($this->caption);}catch(Exception$e){}
        $this->dune->invalidate();$this->dune->endQueue();$this->dune->releaseArtwork();$this->candidate=null;$this->current=null;$this->caption='';$this->generation='';$this->confirmed=false;
        if($this->savedVolume!==null){$this->restoring=true;try{$this->volume($this->savedVolume);}catch(Exception$e){}}
        $this->muted=false;$this->stage=$code==='player_failed'?'failed':'idle';$this->logCode($code);
    }
    function control($command){
        if(!$this->enabled)return;if(in_array($command,array('next','prev'),true)){$this->explicitSkip=true;$this->emit(array('command'=>$command));}
        elseif(in_array($command,array('pause','play'),true)){
            $s=$this->dune->status();$handle=$this->current?$this->caption:($this->candidate && $this->candidate['published']?$this->candidate['generation']:'');
            if($handle==='' || !$this->dune->owns($s,$handle))return;
            $paused=dub_get($s,'playback_state')==='paused';$resume=$command==='play' || $paused;
            if($resume && !$paused)return;
            $this->dune->speed($handle,$resume?256:0);$this->sourcePause=false;$this->pauseSince=0;$this->nativePause=!$resume;$this->pauseEchoUntil=$this->now()+2;
            $this->emit(array('command'=>$resume?'play':'pause'));
        }
        elseif($command==='stop')$this->disconnect();
    }
    function update($message){
        if(!isset($message['state']))return;$old=$this->state;$oldTs=$this->stateTs;$this->state=$message['state'];$this->stateTs=$this->now();$this->connectionWarning=false;
        if($this->restoring){if(isset($this->state['volume']) && abs((float)$this->state['volume']-$this->savedVolume)<.051){@unlink($this->data.'/restore.json');$this->restoring=false;$this->savedVolume=null;}else$this->volume($this->savedVolume);return;}
        if(!$this->enabled)return;$p=dub_get($this->state,'playerState',array());$id=(string)dub_get($p,'id','');
        if(in_array(dub_get($this->state,'aliceState'),array('LISTENING','SPEAKING','BUSY'),true))$this->lastVoice=$this->now();
        if($this->startupNextId!==''){
            if(dub_get($p,'type')!=='Track' || $id===$this->startupNextId || !dub_get($this->state,'playing',false))return;
            $this->startupNextId='';$this->startupNextUntil=0;$this->select($p,'initial');return;
        }
        if(dub_get($p,'type')!=='Track' || dub_track_id($id)===''){$this->voiceVolume();return;} // unsupported content never tears down music.
        if($this->rewindPending && $this->rewindPending['id']!==$id)$this->rewindPending=null;
        if($this->rewindPending && $this->rewindPending['id']===$id){
            $expect=$this->rewindPending['position']+max(0,$this->now()-$this->rewindPending['at']);
            if(abs((float)dub_get($p,'progress',0)-$expect)<=2){$this->handoffResult='station_clock_confirmed';$this->rewindPending=null;$this->rewindFailures=0;if($this->failure==='M10_STATION_CLOCK_UNCONFIRMED')$this->failure='';}
        }
        if(dub_get($this->state,'playing',false)){
            $this->pauseSince=0;
            if($this->sourcePause || ($this->nativePause && !empty($old) && empty($old['playing']))){$s=$this->dune->status();$handle=$this->current?$this->caption:($this->candidate?$this->candidate['generation']:'');if($this->dune->owns($s,$handle))$this->dune->speed($handle,256);$this->sourcePause=false;$this->nativePause=false;$this->pauseEchoUntil=$this->now()+2;}
            $oldPlayer=dub_get($old,'playerState',array());$oldDuration=(float)dub_get($oldPlayer,'duration',0);
            $repeat=$this->current && $id===$this->current['id'] && !$this->candidate && !$this->rewindPending &&
                (float)dub_get($p,'progress',0)<2 && $oldDuration>0 && (float)dub_get($oldPlayer,'progress',0)>$oldDuration-3;
            if((!$this->current || $id!==$this->current['id'] || $repeat) && (!$this->candidate || $id!==$this->candidate['id'])){
                $mode='initial';
                if($this->current){
                    $s=$this->dune->status();$dur=(float)dub_get($s,'playback_duration',0);if($dur<=0)$dur=(float)dub_get($this->current['player'],'duration',0);$remaining=max(0,$dur-(float)dub_get($s,'playback_position',0));
                    $prev=dub_get($old,'playerState',array());$elapsed=max(0,$this->now()-$oldTs);
                    $sourceRemaining=(float)dub_get($prev,'duration',0)-(float)dub_get($prev,'progress',0)-(!empty($old['playing'])?$elapsed:0);
                    // A missing duration is unknown, not an EOF at zero. Also
                    // an already prefetched Station successor cannot prove EOF
                    // of the older song which Dune is still playing.
                    $sourceEnded=(float)dub_get($prev,'duration',0)>0 && (string)dub_get($prev,'id','')===$this->current['id'] && $sourceRemaining<=2;
                    $natural=!$this->explicitSkip && ($remaining<=$this->lead+5 || $sourceEnded);
                    $mode=$natural?'natural_end':'manual_change';
                }
                if($mode==='natural_end' && $this->candidate && $this->candidate['published']){
                    $this->deferredPlayer=$p; // Never revoke an already preloaded natural successor.
                }elseif($id!==$this->failedTrack || $this->explicitSkip){$this->deferredPlayer=null;$this->select($p,$mode);}
                $this->explicitSkip=false;
            }
        }elseif(!$this->pauseSince && $this->now()>$this->pauseEchoUntil)$this->pauseSince=$this->now();
        $this->voiceVolume();
    }
    function select($p,$mode){
        if($this->candidate){if($this->candidate['published'])$this->obsolete[]=$this->candidate;else$this->jobs->cancel($this->candidate['job']);}
        $job=$this->jobs->begin($p);$this->candidate=array('id'=>(string)$p['id'],'player'=>$p,'job'=>$job,'mode'=>$mode,'generation'=>'','published'=>false,'created'=>$this->now(),'seen_position'=>null,'deadline'=>$this->now()+60);
        $this->stage=$this->current?'playing':'preparing';dub_debug('music10',array('phase'=>'prepare','source'=>$mode));
    }
    function publishCandidate(){
        if(!$this->candidate || $this->candidate['published'] || !$this->jobs->ready($this->candidate['job']))return;
        if($this->dune->queue && $this->dune->queueIndex+1>=count($this->dune->queue['slots'])){
            $s=$this->dune->status();$duration=(float)dub_get($s,'playback_duration',0);$position=(float)dub_get($s,'playback_position',0);
            // A finite native playlist is renewed only after the final audible EOF.
            // Explicit remote STOP has already been processed at the start of tick.
            if(!$this->current || !$this->dune->owns($s,$this->caption) || dub_get($s,'playback_state')!=='stopped' || $duration<=0 || $duration-$position>1)return;
            $this->dune->stop($this->caption);if(!$this->dune->idleForLaunch($this->dune->status()))return;
            $this->jobs->cancel($this->current['job']);$this->retired[]=array('generation'=>$this->current['generation'],'job'=>$this->current['job'],'after'=>$this->now()+5);
            $this->dune->endQueue();$this->current=null;$this->caption='';$this->generation='';$this->confirmed=false;$this->stoppedAt=0;
        }
        $info=$this->jobs->info($this->candidate['job']);if(!$info)return;$info['transition']=$this->candidate['mode'];
        $g=$this->dune->reserve($info);$this->candidate['generation']=$g;
        $this->dune->start($info,dub_media_title($this->candidate['player']),$g,$this->caption);$this->candidate['published']=true;
        // A superseded preloaded slot must never be rebound to different bytes.
        // Explicit user NEXT may safely reopen at its exact replacement index.
        if($this->candidate['mode']==='manual_change' && $this->current){
            $s=$this->dune->status();$idx=$this->dune->queueUrlIndex($s);
            if($idx>=0 && $idx!==$this->dune->queueIndex && $idx!==$this->dune->queueIndex-1){
                // start() has already marked this generation active.used. A
                // separate launch receipt lets GUI consume this deliberate
                // reopen once, without rebinding a prefetched audio URL.
                $this->reopeningGeneration=$g;$this->reopeningUntil=min($this->candidate['deadline'],$this->now()+30);$this->stoppedAt=0;
                dub_write($this->tmp.'/active.json',array('generation'=>$g,'launch_token'=>dub_random(),'url'=>$this->dune->base.'/cgi-bin/plugins/yandex_dune_bridge/playlist/'.$this->dune->queue['id'].'.m3u','kind'=>'playlist','start_index'=>$this->dune->queueIndex,'expires'=>time()+30));
                $this->dune->command('launch_media_url',array('media_url'=>'plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}'));
            }
        }
        $this->stage=$this->current?'playing':'launching';dub_debug('music10',array('phase'=>'published','source'=>$this->candidate['mode']));
    }
    function rewindStation($id,$position){
        if($this->now()-$this->lastRewind<3 || $this->connectionWarning || $this->now()-$this->stateTs>5 || $this->nativePause || $this->sourcePause)return;
        $p=dub_get($this->state,'playerState',array());if((string)dub_get($p,'id','')!==$id || !dub_get($this->state,'playing',false) || dub_get($this->state,'aliceState','IDLE')!=='IDLE')return;
        if($this->rewindPending && $this->now()-$this->rewindPending['at']>=4){$this->rewindFailures++;$this->rewindPending=null;}
        if($this->rewindFailures>=3){if($this->handoffResult!=='station_clock_unconfirmed')dub_debug('music10',array('phase'=>'station_clock_unconfirmed'));$this->handoffResult='station_clock_unconfirmed';$this->failure='M10_STATION_CLOCK_UNCONFIRMED';return;}
        if($this->rewindPending)return;
        $position=max(0,round($position,2));$this->emit(array('command'=>'rewind','position'=>$position));$this->lastRewind=$this->now();$this->handoffTarget=$position;$this->handoffResult='station_clock_requested';$this->rewindPending=array('id'=>$id,'position'=>$position,'at'=>$this->now());
        dub_debug('music10',array('phase'=>'station_clock','handoff_target'=>$position));
    }
    function syncStation($s){
        if(!$this->current || !$this->confirmed)return;$p=dub_get($this->state,'playerState',array());$id=(string)dub_get($p,'id','');
        if($id!==$this->current['id'] || ($this->candidate && $this->candidate['id']===$this->current['id'])){
            if(($this->candidate && $id===$this->candidate['id'] || $this->deferredPlayer && $id===(string)$this->deferredPlayer['id']) && (float)dub_get($p,'progress',0)>2)$this->rewindStation($id,0);
            return;
        }
        $duration=(float)dub_get($s,'playback_duration',0);if($duration<=0)$duration=(float)dub_get($this->current['player'],'duration',0);if($duration<=0)return;$this->lead=min(10,max(0,$duration*.20));
        $target=min(max(0,$duration-.5),(float)dub_get($s,'playback_position',0)+$this->lead);
        $source=(float)dub_get($p,'progress',0)+(dub_get($this->state,'playing',false)?max(0,$this->now()-$this->stateTs):0);
        if(abs($source-$target)>2)$this->rewindStation($id,$target);
    }
    function tick(){
        if(!$this->enabled)return;$now=$this->now();if($now-$this->lastCheck<.1)return;$this->lastCheck=$now;
        $request=dub_read($this->tmp.'/music10-control.json');if($request){@unlink($this->tmp.'/music10-control.json');$this->control(dub_get($request,'command'));if(!$this->enabled)return;}
        if($this->startupNextId!==''){if($now>$this->startupNextUntil){$this->failure='STATION_NEXT_TIMEOUT';$this->disconnect('player_failed');}return;}
        if($this->candidate){$r=$this->jobs->poll($this->candidate['job']);if(dub_get($r,'state')==='failed'){$this->failure=dub_get($r,'code','M10_PREPARE');$this->failedTrack=$this->candidate['id'];if(!$this->current){$this->disconnect('player_failed');return;}$this->jobs->cancel($this->candidate['job']);$this->candidate=$this->obsolete?array_pop($this->obsolete):null;}}
        $this->publishCandidate();$s=$this->dune->status();$previousStatus=$this->lastStatus;$this->lastStatus=$s;
        $this->traceNative($s);
        if($this->candidate && $this->candidate['published'] && $this->dune->owns($s,$this->candidate['generation'])){
            $pos=(float)dub_get($s,'playback_position',0);$ready=in_array(dub_get($s,'playback_state'),array('playing','paused'),true) && dub_get($s,'playback_is_buffering','1')==='0';
            // A user may now seek with the native remote before confirmation.
            // Require advancing position on our exact URL, without assuming
            // that a newly opened track must still be near zero.
            if($ready){
                $base=$this->candidate['seen_position'];$this->candidate['seen_position']=$pos;
                if($base!==null && $pos>$base){
                    if($this->current)$this->retired[]=array('generation'=>$this->current['generation'],'job'=>$this->current['job'],'after'=>$now+5);
                    $this->current=$this->candidate;$this->candidate=null;$this->caption=$this->current['generation'];$this->generation=$this->caption;$this->format=dub_get(m10_state($this->tmp,$this->current['job']),'codec','');$this->confirmed=true;$this->stage='playing';$this->stoppedAt=0;$this->rewindPending=null;$this->rewindFailures=0;$this->lastRewind=0;
                    $this->reopeningGeneration='';$this->reopeningUntil=0;
                    foreach($this->obsolete as$o)$this->retired[]=array('generation'=>$o['generation'],'job'=>$o['job'],'after'=>$now+5);$this->obsolete=array();
                    // This commit is also reached when ownership short-circuits
                    // queuePending(), so rearm the next handoff explicitly.
                    $this->dune->queueOpeningUntil=0;
                    $this->dune->confirmArtwork($this->caption,$s);$this->current['cover_reassert_at']=$now+2;$this->current['cover_final_at']=$now+5;
                    $this->voiceVolume();$this->syncStation($s);$this->logCode('player_started');
                    if($this->deferredPlayer){$next=$this->deferredPlayer;$this->deferredPlayer=null;$this->select($next,'natural_end');}
                }
            }
        }
        if(($this->current && $this->dune->owns($s,$this->caption)) || ($this->candidate && $this->candidate['published'] && $this->dune->owns($s,$this->candidate['generation']))){
            $activeHandle=$this->current && $this->dune->owns($s,$this->caption)?$this->caption:$this->candidate['generation'];
            $nativeState=dub_get($s,'playback_state');
            if($nativeState==='paused' && !$this->sourcePause && !$this->nativePause){$this->nativePause=true;$this->emit(array('command'=>'pause'));}
            elseif($nativeState==='playing' && $this->nativePause){$this->nativePause=false;$this->pauseSince=0;$this->pauseEchoUntil=$now+2;$this->emit(array('command'=>'play'));}
            if($this->pauseSince && $now-$this->pauseSince>1.2 && !$this->nativePause && !$this->sourcePause && $nativeState==='playing'){$this->dune->speed($activeHandle,0);$this->sourcePause=true;}
            if($this->current && $this->dune->owns($s,$this->caption)){$this->syncStation($s);$this->publishCover();}
        }
        $ownedCurrent=$this->current && $this->dune->owns($s,$this->caption);
        $ownedNext=$this->candidate && $this->candidate['published'] && $this->dune->owns($s,$this->candidate['generation']);
        $reopening=$this->reopeningGeneration!=='' && $this->candidate && $this->candidate['generation']===$this->reopeningGeneration;
        if($reopening && $now>=$this->reopeningUntil){$this->failure='M10_REOPEN_TIMEOUT';$this->disconnect('player_failed');return;}
        if($this->confirmed){
            $navigator=$this->dune->idleForLaunch($s);$stopped=dub_get($s,'playback_state')==='stopped';
            if($navigator || $stopped){
                // Explicit Stop was handled above. A bounded, known GUI reopen
                // is not a user closing the player. Foreign playback is still
                // rejected by the ownership branch below.
                if($reopening){$this->stoppedAt=0;return;}
                // Explicit STOP is delivered by the controlled playback key action;
                // a brief native EOF transition must not masquerade as that action.
                if(!$this->stoppedAt)$this->stoppedAt=$now;$wasAtEnd=(float)dub_get($previousStatus,'playback_duration',0)>0 && (float)dub_get($previousStatus,'playback_duration',0)-(float)dub_get($previousStatus,'playback_position',0)<=1;
                // In the native music context STOP has no VOD key callback.
                // Closing to navigator must close the bridge even near EOF;
                // a native decoder handoff remains in file_playback.
                $grace=$navigator?1.5:($this->candidate?45:5);
                if($now-$this->stoppedAt>=$grace){$this->disconnect('player_closed');return;}
            }else{$this->stoppedAt=0;if(!$ownedCurrent && !$ownedNext && !$this->dune->queuePending($s)){$this->traceNative($s,'ownership_lost');$this->disconnect('ownership_lost');return;}}
        }
        if($this->candidate && $now>$this->candidate['deadline'] && !$this->current){$this->failure='M10_START_TIMEOUT';$this->disconnect('player_failed');return;}
        foreach($this->retired as$k=>$r)if($now>$r['after']){$this->jobs->cancel($r['job']);$this->dune->revoke($r['generation']);if($this->jobs->collect($r['job']))unset($this->retired[$k]);}
    }
    function traceNative($s,$phase='observe'){
        // Log only native state/format changes, not every position poll.
        // No names, source addresses, account identifiers or audio are logged.
        $url=(string)dub_get($s,'playback_url','');
        $row=array('phase'=>$phase,'player_type'=>$this->dune->hifi?'requested_hifi':'requested_normal',
            'player_state'=>dub_get($s,'player_state',''),'playback_state'=>dub_get($s,'playback_state',''),
            'url_present'=>$url!=='','sha256'=>$url===''?'':substr(hash('sha256',$url),0,16),
            'slot'=>(int)dub_get($s,'playlist_index',-1),'is_video'=>(int)dub_get($s,'is_video',-1),
            'android'=>(int)dub_get($s,'android_app_active',0),
            'codec'=>dub_get($s,'audio_track.0.codec',''),
            'sample_rate'=>(int)dub_get($s,'audio_track.0.sample_rate',0),
            'bits'=>(int)dub_get($s,'audio_track.0.bit_depth',0),
            'channels'=>(int)dub_get($s,'audio_track.0.channels',0),
            'buffering'=>dub_get($s,'playback_is_buffering',''));
        $key=sha1(json_encode($row));if($key===$this->nativeTraceShape)return;
        $this->nativeTraceShape=$key;$row['position']=(float)dub_get($s,'playback_position',-1);
        $row['duration']=(float)dub_get($s,'playback_duration',-1);
        dub_debug('native_state',$row);
    }
    function publishCover(){
        $id=$this->current['job'];$a=dub_read($this->tmp.'/music10-cover-'.$id.'.json');$file=dub_external_image_path($this->tmp,dub_get($a,'file',''));
        $path=$this->tmp.'/lease-'.$this->caption.'.json';$lease=dub_read($path);
        m10_display_publish($this->tmp,dub_get($this->dune->queue,'id',''),$this->caption,$file,dub_get($lease,'expires',0));
        if($file==='')return;
        $changed=dub_get($lease,'artwork_file','')!==$file;
        if($changed){$lease['artwork_file']=$file;dub_write($path,$lease);}
        $now=$this->now();$retry=dub_get($this->current,'cover_reassert_at',0);$final=dub_get($this->current,'cover_final_at',0);
        if($changed || ($retry>0 && $now>=$retry) || ($final>0 && $now>=$final)){
            if($this->dune->publishArtwork($this->caption)){
                if($retry>0 && $now>=$retry)$this->current['cover_reassert_at']=0;
                if($final>0 && $now>=$final)$this->current['cover_final_at']=0;
            }
        }
    }
}
