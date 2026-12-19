<?php
/* Route content to the accepted test10 music engine or the public 3.2.2 radio
 * engine. They never own the native player or Station volume simultaneously. */
require_once dirname(__FILE__).'/radio_bridge.php';
class DubMediaBridge {
    public $music,$radio=null,$mode='music',$pendingMode='',$pendingUntil=0,$pendingMessage=null,$pendingVolume=null;
    public $root,$data,$tmp,$deviceId,$sender;
    function __construct($dune,$yandex,$send,$data,$tmp,$deviceId) {
        $this->root=dirname(__FILE__).'/..';$this->data=$data;$this->tmp=$tmp;$this->deviceId=$deviceId;$this->sender=$send;
        $this->music=new DubBridge($dune,$yandex,$send,$data,$tmp,$deviceId);
    }
    function active(){return $this->mode==='radio'?$this->radio:$this->music;}
    function __get($name){
        if($name==='enabled' && $this->pendingMode!=='')return true;
        if($name==='stage' && $this->pendingMode!=='')return 'switching';
        $a=$this->active();return isset($a->$name)?$a->$name:null;
    }
    function __set($name,$value){
        if($name==='send'){$this->sender=$value;$this->music->send=$value;if($this->radio)$this->radio->send=$value;return;}
        $a=$this->active();$a->$name=$value;
    }
    function desired($message){
        $type=dub_get(dub_get(dub_get($message,'state',array()),'playerState',array()),'type','');
        return $type==='FmRadio'?'radio':($type==='Track'?'music':'');
    }
    function makeRadio(){
        if($this->radio){$this->radio->dune->configureHifi(array('code'=>$this->music->dune->hifiAvailable?'DUNE_READY':''));return;}
        $d=new DubRadioDune($this->tmp,$this->root);
        $d->configureHifi(array('code'=>$this->music->dune->hifiAvailable?'DUNE_READY':''));
        $this->radio=new DubRadioBridge($d,$this->music->yandex,$this->sender,$this->data,$this->tmp,$this->deviceId);
    }
    function activate($mode){if($mode==='radio')$this->makeRadio();$this->mode=$mode;}
    function rememberPending($m){
        if(!isset($m['state']))return;
        $old=$this->pendingMessage;$p=dub_get($m['state'],'playerState',array());$q=dub_get(dub_get($old,'state',array()),'playerState',array());
        $same=dub_get($p,'id')===dub_get($q,'id') && dub_get($p,'type')===dub_get($q,'type');
        $m['extra']=array_merge($same?dub_get($old,'extra',array()):array(),dub_get($m,'extra',array()));
        $this->pendingMessage=$m;
        $desired=$this->desired($m);if($desired!=='')$this->pendingMode=$desired;
    }
    function trySwitch(){
        if($this->pendingMode==='')return;
        $old=$this->active();
        if(microtime(true)>$this->pendingUntil){$this->pendingMode='';$this->pendingMessage=null;$old->failure='DUNE_SWITCH_TIMEOUT';$old->disconnect('player_failed');return;}
        if($old->restoring)return;
        $s=$old->dune->status();if(!$old->dune->idleForLaunch($s))return;
        $mode=$this->pendingMode;$m=$this->pendingMessage;$v=$this->pendingVolume;
        $this->pendingMode='';$this->pendingMessage=null;$this->pendingVolume=null;
        $this->activate($mode);$next=$this->active();
        // The last received frame can still acknowledge the previous mute.
        // Restoration was confirmed above; never adopt that stale zero volume.
        if($v!==null)$m['state']['volume']=$v;
        $next->update($m);$next->connect();
        dub_debug('bridge_event',array('code'=>'source_switched','format'=>$mode==='radio'?'m3u8':'music'));
    }
    function update($message){
        if(!isset($message['state']))return;
        if($this->pendingMode!==''){$this->rememberPending($message);$this->active()->update($message);$this->trySwitch();return;}
        $desired=$this->desired($message);$old=$this->active();
        if($desired!=='' && $desired!==$this->mode && !$old->restoring){
            if($old->enabled){
                $this->pendingMode=$desired;$this->pendingUntil=microtime(true)+12;$this->pendingVolume=$old->savedVolume;
                $this->rememberPending($message);$old->disconnect('source_changed');
                // A zero mute and its restoration may already be acknowledged
                // by this very frame; processing it does not resume old audio.
                $old->update($message);$this->trySwitch();return;
            }
            $this->activate($desired);
        }
        $this->active()->update($message);
    }
    function connect(){if($this->pendingMode===''){if($this->mode==='radio')$this->makeRadio();$this->active()->connect();}}
    function disconnect($code='bridge_disconnected'){
        $this->pendingMode='';$this->pendingMessage=null;$this->pendingVolume=null;$this->active()->disconnect($code);
    }
    function tick(){if($this->pendingMode!==''){$this->trySwitch();return;}$this->active()->tick();}
    function voiceDuringWait($m){$this->active()->voiceDuringWait($m);}
    function connectionLost(){
        if($this->mode==='radio' || $this->pendingMode!=='')$this->disconnect('station_lost');
        else $this->music->connectionLost();
    }
}
