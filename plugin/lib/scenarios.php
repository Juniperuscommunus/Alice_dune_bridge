<?php
/* Live update_states/device.capabilities path used by upstream yandex_speaker.
 * No inventory snapshots are fed here. Startup frames are drained before arm.
 */
class DubScenarioLive {
    public $active=false,$received=0,$lastAction='',$lastAt=0;
    function receive($msg,$deviceId,$ready) {
        if(!$ready || dub_get($msg,'operation')!=='update_states') return array();
        $body=dub_get($msg,'message');
        if(is_string($body)) { try { $body=dub_json($body); } catch(Exception $e) { return array(); } }
        if(!is_array($body)) return array();
        $actions=array();
        foreach(dub_get($body,'updated_devices',array()) as $device) {
            if(dub_get($device,'id')!==$deviceId) continue;
            foreach(dub_get($device,'capabilities',array()) as $cap) {
                $state=dub_get($cap,'state',array());
                if(dub_get($cap,'type')!=='devices.capabilities.quasar.server_action' || dub_get($state,'instance')!=='text_action') continue;
                $action=dub_scenario_marker(dub_get($state,'value'));
                if($action) $actions[$action]=true;
            }
        }
        if(count($actions)!==1) return array();
        $keys=array_keys($actions); $action=$keys[0]; $now=microtime(true);
        $this->active=true; $this->received++;
        if($this->lastAction===$action && $now-$this->lastAt<2) return array();
        $this->lastAction=$action; $this->lastAt=$now;
        return array(array('action'=>$action,'source'=>'live'));
    }
}

function dub_apply_bridge_command($event,$bridge,$localReady,$runtimeOK) {
    if(!$bridge || !$localReady) return 'SCENARIO_LOCAL_NOT_READY';
    if($event['action']==='disconnect') { $bridge->disconnect(); return 'SCENARIO_DISCONNECT_APPLIED'; }
    if(!$runtimeOK) return 'SCENARIO_DUNE_NOT_READY';
    $bridge->connect();
    if($bridge->enabled) return 'SCENARIO_CONNECT_APPLIED';
    if($bridge->restoring) return 'SCENARIO_RESTORE_PENDING';
    if($bridge->stage==='failed') return 'SCENARIO_PLAYER_FAILED';
    return 'SCENARIO_DUNE_BUSY';
}

/* One fresh explicit connect can wait briefly for the first Station frame. */
class DubPendingConnect {
    public $event=null,$until=0,$expired=false;
    function defer($event) { $this->event=$event; $this->until=microtime(true)+10; $this->expired=false; }
    function cancel() { $this->event=null; $this->until=0; $this->expired=false; }
    function take($bridge,$localOK) {
        if(!$this->event) return null;
        if(microtime(true)>$this->until) { $this->event=null; $this->expired=true; return null; }
        if(!$localOK || !$bridge || !$bridge->state || microtime(true)-$bridge->stateTs>8) return null;
        $event=$this->event; $this->cancel(); return $event;
    }
}
