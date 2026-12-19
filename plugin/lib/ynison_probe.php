<?php
/* SPDX-License-Identifier: LGPL-3.0-only
 * Remote-control registration adapted from MarshalX/yandex-music-api,
 * ynison/messages.py build_full_state_request, commit
 * 9ca132e5c18a72aab779c1fc68c169380a9357d0. PHP adaptation and bounded observer,
 * 2026-11-22. See THIRD_PARTY.md and licenses/yandex-music-api-LGPL-3.0.txt.
 * No playback, volume, active-device or queue-update commands are sent.
 */
function dub_yn_get($row,$camel,$snake,$default=null) {
    if(!is_array($row)) return $default;
    if(isset($row[$camel]) && isset($row[$snake]) && $row[$camel]!==$row[$snake]) throw new Exception('yn_schema');
    return isset($row[$camel])?$row[$camel]:dub_get($row,$snake,$default);
}
function dub_yn_redirect_host($host) {
    if(!is_string($host) || strlen($host)>253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+(?:yandex\.net|yandex\.ru)(?::443)?$/iD',$host)) throw new Exception('yn_redirect_host');
    return strtolower($host);
}
function dub_yn_protocols($id,$redirect=null) {
    $info=array('Ynison-Device-Id'=>$id,'Ynison-Device-Info'=>json_encode(array('app_name'=>'Alice Dune queue observer','type'=>'1')));
    if($redirect!==null) {
        $ticket=dub_yn_get($redirect,'redirectTicket','redirect_ticket','');$session=dub_yn_get($redirect,'sessionId','session_id','');
        if(!is_string($ticket) || $ticket==='' || strlen($ticket)>8192 || !is_scalar($session) || !preg_match('/^[0-9]{1,19}$/D',(string)$session) || (string)$session==='0') throw new Exception('yn_redirect');
        $info['Ynison-Redirect-Ticket']=$ticket;$info['Ynison-Session-Id']=(string)$session;
    }
    return array('Bearer','v2',rawurlencode(json_encode($info)));
}
function dub_yn_registration($id) {
    if(!preg_match('/^[a-f0-9]{12}$/D',$id)) throw new Exception('yn_identity');
    $version=array('deviceId'=>$id,'version'=>'0','timestampMs'=>'0');
    return array('updateFullState'=>array(
        'playerState'=>array('playerQueue'=>array('currentPlayableIndex'=>-1,'playableList'=>array(),
            'options'=>array('repeatMode'=>'NONE'),'version'=>$version,'entityId'=>'','entityType'=>'VARIOUS',
            'entityContext'=>'BASED_ON_ENTITY_BY_DEFAULT','fromOptional'=>''),
            'status'=>array('paused'=>true,'playbackSpeed'=>1,'version'=>$version)),
        'device'=>array('capabilities'=>array('canBePlayer'=>false,'canBeRemoteController'=>true,'volumeGranularity'=>0),
            'info'=>array('deviceId'=>$id,'type'=>'WEB','title'=>'Alice Dune queue observer','appName'=>'Alice Dune bridge 10'),
            'volumeInfo'=>array('volume'=>0)),
        'isCurrentlyActive'=>false),
        'rid'=>dub_uuid(),'playerActionTimestampMs'=>'0','activityInterceptionType'=>'DO_NOT_INTERCEPT_BY_DEFAULT');
}
class DubYnisonProbe {
    public $active=false,$phase='idle',$report=array(),$current='',$prediction=null,$snapshot=null,$station='',$selectedIds=array();
    public $deadline=0,$phaseDeadline=0,$socket=null,$registered=false;
    private $y,$tmp,$root,$identity='',$redirect=null;
    function __construct($y,$tmp,$root) { $this->y=$y;$this->tmp=$tmp;$this->root=$root;$this->reset(); }
    function persist($report) { dub_write($this->tmp.'/ynison-probe.json',$report); }
    function closeSocket() { if($this->socket) { $this->socket->close();$this->socket=null; } }
    function reset() {
        $this->closeSocket();$this->active=false;$this->phase='idle';$this->prediction=null;$this->snapshot=null;$this->current='';$this->registered=false;$this->redirect=null;
        $this->report=array('code'=>'YN_IDLE','active'=>false,'frames'=>0,'changes'=>0,'matches'=>0,'misses'=>0,'devices'=>0,'speakers'=>0,'queue_size'=>0,
            'identity_verified'=>false,'current_matches'=>false,'registered'=>false,'current_track'=>'','next_track'=>'');$this->save();
    }
    function setYandex($y) { $this->y=$y;$this->reset(); }
    function save() {
        $this->report['active']=$this->active;$this->report['updated']=time();$this->report['registered']=$this->registered;
        $this->report['expires']=$this->active?(int)$this->deadline:0;
        try { $this->persist($this->report); } catch(Exception $error) {
            $this->closeSocket();$this->active=false;$this->phase='done';$this->report['active']=false;$this->report['code']='YN_STORAGE_FAILED';
        }
    }
    function finish($code) { $this->closeSocket();$this->redirect=null;$this->prediction=null;$this->snapshot=null;$this->active=false;$this->phase='done';$this->report['code']=$code;$this->save(); }
    function identity() {
        if($this->identity!=='') return $this->identity;
        $path=$this->y->data.'/ynison-observer.json';$saved=dub_read($path);$id=dub_get($saved,'device_id','');
        if(!is_string($id) || !preg_match('/^[a-f0-9]{12}$/D',$id)) { $id=dub_random(6);dub_write($path,array('device_id'=>$id),true); }
        $this->identity=$id;return $id;
    }
    function begin($station,$state,$bridgeActive,$connected,$now=null) {
        if($this->active) return;
        if($now===null) $now=microtime(true);
        $this->reset();
        if($bridgeActive) { $this->finish('YN_BRIDGE_ACTIVE');return; }
        if(!$connected || !is_array($station) || !isset($station['id'],$station['quasar_info']['device_id'])) { $this->finish('YN_STATION_REQUIRED');return; }
        if(empty($this->y->auth['music_token'])) { $this->finish('YN_AUTH_REQUIRED');return; }
        if(!is_string($station['id']) || !is_string($station['quasar_info']['device_id']) || strlen($station['id'])>256 || strlen($station['quasar_info']['device_id'])>256) { $this->finish('YN_STATION_REQUIRED');return; }
        $this->station=$station['id'];$this->selectedIds=array($station['id'],$station['quasar_info']['device_id']);
        $this->current=dub_queue_probe_track(array('id'=>dub_get(dub_get($state,'playerState',array()),'id','')));
        $this->deadline=$now+120;$this->phaseDeadline=$now+12;$this->active=true;$this->phase='redirect_open';$this->report['code']='YN_CONNECTING';$this->save();
    }
    function observe($message,$now=null) {
        if(!$this->active || !isset($message['state'])) return;
        if($now===null) $now=microtime(true);
        $id=dub_queue_probe_track(array('id'=>dub_get(dub_get($message['state'],'playerState',array()),'id','')));
        if($id==='' || $id===$this->current) return;
        if($this->current!=='') {
            $this->report['changes']++;
            if($this->prediction && $this->prediction['current']===$this->current && $this->prediction['at']<$now) {
                if($this->prediction['next']===$id) { $this->report['matches']++;$this->report['last_lead_until_event']=round($now-$this->prediction['at'],3); }
                else $this->report['misses']++;
            }
        }
        $this->current=$id;$this->prediction=null;$this->refreshCandidate();$this->save();
    }
    function refreshCandidate() {
        $this->report['next_track']='';$this->report['current_matches']=false;
        if(!$this->snapshot) return;
        $s=$this->snapshot;$this->report['current_track']=$s['current'];$this->report['queue_size']=$s['size'];$this->report['identity_verified']=$s['selected'];
        if($s['current']==='' || $s['current']!==$this->current) { $this->report['code']='YN_CURRENT_DIFFERS';return; }
        $this->report['current_matches']=true;
        if($s['order']!=='linear') { $this->prediction=null;$this->report['code']='YN_ORDER_UNVERIFIED';return; }
        if($s['next']==='') { $this->prediction=null;$this->report['code']='YN_NO_NEXT';return; }
        if(!$this->prediction || $this->prediction['current']!==$s['current'] || $this->prediction['next']!==$s['next'])
            $this->prediction=array('current'=>$s['current'],'next'=>$s['next'],'at'=>$s['at']);
        $this->report['next_track']=$s['next'];
        $this->report['code']=$s['selected']?'YN_SELECTED_CANDIDATE':'YN_UNVERIFIED_CANDIDATE';
    }
    function consume($frame,$now=null) {
        if($now===null) $now=microtime(true);
        if(isset($frame['error'])) throw new Exception('yn_server');
        if(!isset($frame['playerState']) && !isset($frame['player_state']) && !isset($frame['devices']) && !isset($frame['activeDeviceIdOptional']) && !isset($frame['active_device_id_optional'])) return false;
        $state=dub_yn_get($frame,'playerState','player_state',array());$devices=dub_get($frame,'devices',array());
        if(!is_array($state) || !is_array($devices) || count($devices)>128) throw new Exception('yn_schema');
        $this->report['frames']++;if($this->report['frames']>1000) throw new Exception('yn_limit');
        $active=dub_yn_get($frame,'activeDeviceIdOptional','active_device_id_optional','');
        if(!is_string($active) || strlen($active)>256) throw new Exception('yn_schema');
        $selected=false;$speakers=0;
        foreach($devices as $device) {
            $info=dub_get($device,'info',array());$id=dub_yn_get($info,'deviceId','device_id','');$type=dub_get($info,'type','UNSPECIFIED');
            if(!is_string($id) || strlen($id)>256) throw new Exception('yn_schema');
            if($type==='SMART_SPEAKER' || $type===4 || $type==='4') $speakers++;
            if($id!=='' && $id===$active && empty($device['isOffline']) && empty($device['is_offline']) && ($type==='SMART_SPEAKER' || $type===4 || $type==='4'))
                foreach($this->selectedIds as $wanted) if(DubDNS::canonicalId($wanted)===DubDNS::canonicalId($id)) $selected=true;
        }
        $this->report['devices']=count($devices);$this->report['speakers']=$speakers;
        $this->report['active_device_hash']=$active===''?'':substr(hash('sha256',$active),0,12);
        $queue=dub_yn_get($state,'playerQueue','player_queue',array());$tracks=dub_yn_get($queue,'playableList','playable_list',array());
        if(!is_array($queue) || !is_array($tracks) || count($tracks)>10000) throw new Exception('yn_schema');
        $index=dub_yn_get($queue,'currentPlayableIndex','current_playable_index',0);
        if(!is_int($index) || $index < -1 || ($index>=count($tracks) && $index!==-1 && count($tracks)!==0)) throw new Exception('yn_schema');
        $current='';$next='';
        if(isset($tracks[$index])) {
            $current=$this->track($tracks[$index]);if(isset($tracks[$index+1])) $next=$this->track($tracks[$index+1]);
        }
        $shuffle=dub_yn_get($queue,'shuffleOptional','shuffle_optional',array());
        $repeat=dub_yn_get(dub_get($queue,'options',array()),'repeatMode','repeat_mode','UNSPECIFIED');
        $inject=dub_yn_get($state,'playerQueueInjectOptional','player_queue_inject_optional',array());
        if(!is_array($shuffle) || !is_array($inject)) throw new Exception('yn_schema');
        $order=empty($shuffle) && empty($inject) && ($repeat==='NONE' || $repeat===1 || $repeat==='1')?'linear':'unverified';
        if($this->snapshot && $this->snapshot['active']!==$active) $this->prediction=null;
        $this->snapshot=array('current'=>$current,'next'=>$next,'selected'=>$selected,'size'=>count($tracks),'order'=>$order,'at'=>$now,'active'=>$active);
        $this->refreshCandidate();$this->save();return true;
    }
    function track($row) {
        $type=dub_yn_get($row,'playableType','playable_type','UNSPECIFIED');
        if($type!=='TRACK' && $type!==1 && $type!=='1') return '';
        return dub_queue_probe_track(array('id'=>dub_yn_get($row,'playableId','playable_id','')));
    }
    function connect($url,$redirect=null) {
        $keep=dub_yn_get($redirect,'keepAliveParams','keep_alive_params',array());
        $interval=dub_yn_get($keep,'keepAliveTimeSeconds','keep_alive_time_seconds',20);
        if(!is_int($interval) || $interval<1 || $interval>60) $interval=20;
        return new DubWebSocket($url,$this->root.'/certs/cacert.pem',false,'',array(
            'headers'=>array('Origin: https://music.yandex.ru','Authorization: OAuth '.$this->y->auth['music_token']),
            'protocols'=>dub_yn_protocols($this->identity(),$redirect),'ping_interval'=>$interval));
    }
    function tick($station,$bridgeActive,$connected,$now=null) {
        if(!$this->active) return;
        if($now===null) $now=microtime(true);
        if($bridgeActive) { $this->finish('YN_CANCELLED_FOR_BRIDGE');return; }
        if(!$connected || $station!==$this->station) { $this->finish('YN_STATION_CHANGED');return; }
        if(empty($this->y->auth['music_token'])) { $this->finish('YN_AUTH_REQUIRED');return; }
        if($now>=$this->deadline) { $this->finish('YN_FINISHED');return; }
        try {
            if($this->phase==='redirect_open') {
                $this->socket=$this->connect('wss://ynison.music.yandex.ru/redirector.YnisonRedirectService/GetRedirectToYnison');
                $this->phase='redirect_wait';$this->phaseDeadline=microtime(true)+12;
            } elseif($this->phase==='state_open') {
                $host=dub_yn_redirect_host(dub_get($this->redirect,'host'));
                $this->socket=$this->connect('wss://'.$host.'/ynison_state.YnisonStateService/PutYnisonState',$this->redirect);
                $this->redirect=null;$this->phase='passive_wait';$this->phaseDeadline=microtime(true)+4;$this->report['code']='YN_WAITING';
            } else {
                $frames=$this->socket->poll();if(count($frames)>64) throw new Exception('yn_limit');
                foreach($frames as $frame) {
                    if($this->phase==='redirect_wait') {
                        if(isset($frame['error'])) throw new Exception('yn_server');
                        dub_yn_redirect_host(dub_get($frame,'host'));dub_yn_protocols($this->identity(),$frame);
                        $this->redirect=$frame;$this->closeSocket();$this->phase='state_open';break;
                    }
                    if($this->consume($frame,$now)) $this->phase='watch';
                }
                if($this->phase==='redirect_wait' && $now>=$this->phaseDeadline) throw new Exception('yn_redirect_timeout');
                if($this->phase==='passive_wait' && $now>=$this->phaseDeadline) {
                    // Only the upstream inactive-remote registration is permitted.
                    $this->socket->send(dub_yn_registration($this->identity()));$this->registered=true;
                    $this->phase='state_wait';$this->phaseDeadline=$now+12;$this->report['code']='YN_REGISTERED_WAITING';
                } elseif($this->phase==='state_wait' && $now>=$this->phaseDeadline) throw new Exception('yn_state_timeout');
            }
        } catch(Exception $error) {
            $allowed=array('yn_schema'=>'YN_SCHEMA','yn_redirect_host'=>'YN_REDIRECT_REJECTED','yn_redirect'=>'YN_REDIRECT_INVALID',
                'yn_redirect_timeout'=>'YN_REDIRECT_TIMEOUT','yn_state_timeout'=>'YN_STATE_TIMEOUT','yn_server'=>'YN_SERVER_ERROR',
                'yn_limit'=>'YN_LIMIT','ws_large'=>'YN_RESPONSE_LIMIT','ws_connect'=>'YN_CONNECT_FAILED','ws_certificate'=>'YN_TLS_FAILED',
                'ws_protocol'=>'YN_PROTOCOL_FAILED','ws_handshake'=>'YN_HANDSHAKE_FAILED','ws_closed'=>'YN_CLOSED');
            $code=$error->getMessage()==='ws_handshake' && $error->getCode()>=400 && $error->getCode()<=599?'YN_HTTP_'.(int)$error->getCode():dub_get($allowed,$error->getMessage(),'YN_FAILED');
            $this->finish($code);return;
        }
        $this->save();
    }
}
