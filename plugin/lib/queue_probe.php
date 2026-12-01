<?php
/*
 * Read-only queue correlation experiment. HTTP protocol fields are grounded in
 * MarshalX/yandex-music-api 9ca132e5c18a72aab779c1fc68c169380a9357d0.
 * No Python implementation is incorporated. This never controls playback.
 */
function dub_queue_probe_alias($row,$camel,$snake,$default=null) {
    if(!is_array($row)) return $default;
    if(isset($row[$camel]) && isset($row[$snake]) && (!is_scalar($row[$camel]) || !is_scalar($row[$snake]) || (string)$row[$camel] !== (string)$row[$snake])) throw new Exception('queue_schema');
    return isset($row[$camel])?$row[$camel]:dub_get($row,$snake,$default);
}
// Frames observed by the HTTP pump must not be observed again on buffered replay.
function dub_queue_probe_drain($probe,$buffered,$fresh) {
    foreach($fresh as $message) $probe->observe($message);
    return array_merge($buffered,$fresh);
}
function dub_queue_probe_track($row) {
    if(!is_array($row)) return '';
    $id=dub_queue_probe_alias($row,'trackId','track_id');
    if($id===null || (string)$id==='0') $id=dub_get($row,'id','');
    if(!is_scalar($id) || strlen((string)$id)>64) return '';
    $id=dub_track_id($id);
    if($id==='') return '';
    $parts=explode(':',$id);
    return $parts[0]==='0'?'':$parts[0];
}
class DubQueueProbe {
    public $active=false,$phase='idle',$current='',$sequence=0,$deadline=0,$nextAt=0,$calls=0,$rounds=0;
    public $station='',$items=array(),$index=0,$candidates=array(),$report=array();
    private $y,$tmp;
    function __construct($y,$tmp) { $this->y=$y;$this->tmp=$tmp;$this->reset(); }
    function reset() {
        $this->active=false;$this->phase='idle';$this->current='';$this->sequence=0;
        $this->candidates=array();$this->items=array();$this->index=0;$this->calls=0;$this->rounds=0;
        $this->report=array('code'=>'QUEUE_IDLE','updated'=>time(),'active'=>false,'queue_count'=>0,'scanned'=>0,
            'candidate_count'=>0,'changes'=>0,'matches'=>0,'misses'=>0,'stale'=>0,'identity_verified'=>false,'candidates'=>array());
        $this->save();
    }
    function setYandex($y) { $this->y=$y;$this->reset(); }
    function persist($report) { dub_write($this->tmp.'/queue-probe.json',$report); }
    function save() {
        $this->report['active']=$this->active;$this->report['updated']=time();$this->report['calls']=$this->calls;
        $this->report['expires']=$this->active?(int)$this->deadline:0;
        $this->report['remaining']=$this->active?max(0,(int)ceil($this->deadline-microtime(true))):0;
        $public=array();
        foreach($this->candidates as $candidate) $public[]=array('queue_hash'=>$candidate['hash'],'current_track'=>$candidate['current'],'next_track'=>$candidate['next']);
        $this->report['candidates']=$public;$this->report['candidate_count']=count($public);
        try { $this->persist($this->report); } catch(Exception $error) {
            $this->active=false;$this->phase='done';$this->candidates=array();
            $this->report['active']=false;$this->report['code']='QUEUE_STORAGE_FAILED';
            $this->report['candidates']=array();$this->report['candidate_count']=0;
        }
    }
    function finish($code) { $this->active=false;$this->phase='done';$this->items=array();$this->report['code']=$code;$this->save(); }
    function begin($station,$state,$bridgeActive,$connected,$now=null) {
        if($this->active) return;
        if($now===null) $now=microtime(true);
        $this->reset();$this->station=$station;
        if($bridgeActive) { $this->finish('QUEUE_BRIDGE_ACTIVE');return; }
        if(!$connected || $station==='') { $this->finish('QUEUE_STATION_REQUIRED');return; }
        if(empty($this->y->auth['x_token'])) { $this->finish('QUEUE_AUTH_REQUIRED');return; }
        $this->active=true;$this->phase='list';$this->deadline=$now+120;$this->nextAt=$now;
        $this->current=dub_queue_probe_track(array('id'=>dub_get(dub_get($state,'playerState',array()),'id','')));
        $this->report['code']=$this->current===''?'QUEUE_WAITING_FOR_MUSIC':'QUEUE_READING';
        $this->save();
    }
    function observe($message,$now=null) {
        if(!$this->active || !isset($message['state'])) return;
        if($now===null) $now=microtime(true);
        $id=dub_queue_probe_track(array('id'=>dub_get(dub_get($message['state'],'playerState',array()),'id','')));
        if($id==='' || $id===$this->current) return;
        if($this->current!=='') {
            $this->report['changes']++;
            foreach($this->candidates as $candidate) {
                if($candidate['current']!==$this->current || $candidate['available_at']>=$now) continue;
                if($candidate['next']===$id) {
                    $this->report['matches']++;
                    $this->report['last_lead_until_event']=round($now-$candidate['available_at'],3);
                    $this->report['code']='QUEUE_CORRELATED';
                } else $this->report['misses']++;
            }
        }
        $this->current=$id;$this->sequence++;$this->candidates=array();$this->phase='list';$this->nextAt=$now;
        $this->save();
    }
    function read($url) {
        // Client metadata follows the documented X-Yandex-Music-Device schema.
        // It identifies this diagnostic; it never impersonates the Station.
        $device='os=PHP; os_version=5.3; manufacturer=DuneHD; model=AliceDuneBridgeProbe; clid=; device_id=alice-dune-bridge-probe; uuid=alice-dune-bridge-probe';
        $this->calls++;
        return $this->y->musicGet($url,array('X-Yandex-Music-Device: '.$device),262144);
    }
    function tick($station,$bridgeActive,$connected,$now=null) {
        if(!$this->active) return;
        if($now===null) $now=microtime(true);
        if($bridgeActive) { $this->finish('QUEUE_CANCELLED_FOR_BRIDGE');return; }
        if(!$connected || $station!==$this->station) { $this->finish('QUEUE_STATION_CHANGED');return; }
        if(empty($this->y->auth['x_token'])) { $this->finish('QUEUE_AUTH_REQUIRED');return; }
        if($now>=$this->deadline) {
            $this->finish($this->report['matches']?'QUEUE_CORRELATED':(count($this->candidates)?'QUEUE_CANDIDATE_ONLY':'QUEUE_NO_MATCH'));
            return;
        }
        if($this->current==='' || $now<$this->nextAt || $this->calls>=12) return;
        if($this->phase==='watch') {
            if($this->rounds>=3) return;
            $this->phase='list';
        }
        try {
            if($this->phase==='list') {
                $raw=$this->read('https://api.music.yandex.net/queues');
                $result=dub_get($raw,'result');
                if(!is_array($result) || !isset($result['queues']) || !is_array($result['queues'])) throw new Exception('queue_schema');
                $rows=array();
                foreach($result['queues'] as $item) {
                    $id=dub_get($item,'id');
                    if(!is_string($id) || $id==='' || strlen($id)>256) throw new Exception('queue_schema');
                    $rows[]=array('id'=>$id,'modified'=>(int)strtotime(dub_get($item,'modified','')));
                }
                usort($rows,function($a,$b) { return $a['modified']===$b['modified']?strcmp($a['id'],$b['id']):($a['modified']>$b['modified']?-1:1); });
                $this->report['queue_count']=count($rows);$this->report['limited']=count($rows)>3;
                $this->items=array_slice($rows,0,3);$this->index=0;$this->rounds++;
                $this->phase=count($this->items)?'detail':'watch';$this->nextAt=$now+(count($this->items)?0.5:10);
                if(!$this->items) $this->report['code']='QUEUE_EMPTY';
                elseif(!$this->report['matches']) $this->report['code']='QUEUE_READING';
            } elseif($this->phase==='detail') {
                $item=$this->items[$this->index];$sequence=$this->sequence;
                $raw=$this->read('https://api.music.yandex.net/queues/'.rawurlencode($item['id']));
                $detail=dub_get($raw,'result');
                if(!is_array($detail) || !isset($detail['tracks']) || !is_array($detail['tracks'])) throw new Exception('queue_schema');
                $index=dub_queue_probe_alias($detail,'currentIndex','current_index');
                if((!is_int($index) && !(is_string($index) && preg_match('/^[0-9]{1,5}$/D',$index))) ||
                   $index<0 || $index>=count($detail['tracks']) || count($detail['tracks'])>10000) throw new Exception('queue_schema');
                $this->report['scanned']++;
                if($sequence!==$this->sequence) { $this->report['stale']++;$this->save();return; }
                else {
                    $current=dub_queue_probe_track($detail['tracks'][(int)$index]);
                    $next=isset($detail['tracks'][(int)$index+1])?dub_queue_probe_track($detail['tracks'][(int)$index+1]):'';
                    if($current!=='' && $current===$this->current && $next!=='') {
                        $hash=substr(hash('sha256',$item['id']),0,12);
                        $this->candidates[$hash]=array('hash'=>$hash,'current'=>$current,'next'=>$next,'available_at'=>microtime(true));
                        $this->report['code']=$this->report['matches']?'QUEUE_CORRELATED':'QUEUE_CANDIDATE_ONLY';
                    }
                }
                $this->index++;
                if($this->index>=count($this->items)) { $this->phase='watch';$this->nextAt=$now+10; }
                else $this->nextAt=$now+0.5;
            }
        } catch(Exception $error) {
            if($error instanceof DubHttpException) $code='QUEUE_HTTP_'.(int)$error->status;
            elseif($error->getMessage()==='response_limit') $code='QUEUE_RESPONSE_LIMIT';
            elseif($error->getMessage()==='queue_schema') $code='QUEUE_SCHEMA';
            else $code='QUEUE_API_FAILED';
            $this->finish($code);return;
        }
        $this->save();
    }
}
