<?php
require_once dirname(__FILE__).'/queue.php';
require_once dirname(__FILE__).'/audio_cache.php';
require_once dirname(__FILE__).'/radio_metadata.php';
function dub_station_error($e,$phase) {
    if($e instanceof DubHttpException && $phase==='token') {
        if($e->status>=400 && $e->status<=599) return 'STATION_TOKEN_HTTP_'.(int)$e->status;
        return 'STATION_TOKEN_NETWORK';
    }
    $map=array('station_id_mismatch'=>'STATION_ID_MISMATCH','station_not_found'=>'STATION_NOT_FOUND','station_platform'=>'STATION_PLATFORM',
        'mdns_socket'=>'STATION_DISCOVERY_SOCKET','mdns_send'=>'STATION_DISCOVERY_SEND','station_token'=>'STATION_TOKEN_REJECTED',
        'ws_connect'=>'STATION_WSS_CONNECT','ws_certificate'=>'STATION_WSS_CERTIFICATE',
        'ws_handshake'=>'STATION_WSS_HANDSHAKE','ws_header'=>'STATION_WSS_HANDSHAKE','ws_write'=>'STATION_WSS_WRITE');
    return dub_get($map,$e->getMessage(),'STATION_INTERNAL');
}
function dub_playback_failure($e,$stage) {
    if($e instanceof DubHttpException) {
        if($e->status>=400 && $e->status<=599) return $stage.'_HTTP_'.(int)$e->status;
        if($e->curlCode===28) return $stage.'_TIMEOUT';
        return $stage.'_NETWORK';
    }
    $map=array('dune_switch_timeout'=>'DUNE_TIMEOUT','ownership_lost'=>'DUNE_OWNERSHIP_LOST','dune_failed'=>'DUNE_LAUNCH_REJECTED','dune_response'=>'DUNE_RESPONSE_INVALID',
        'queue_exhausted'=>'DUNE_QUEUE_EXHAUSTED','unsupported_content'=>'MUSIC_FORMAT_UNAVAILABLE','music_denied'=>'MUSIC_ACCESS_DENIED','login_required'=>'MUSIC_LOGIN_REQUIRED');
    return dub_get($map,$e->getMessage(),$stage.'_RESPONSE_INVALID');
}
class DubDune {
    public $artworkOpeningGeneration='',$artworkOpeningUntil=0;
    public $artworkDeferred=array(),$transitionModes=array();
    public $externalArtwork=null,$artworkGeneration='',$artworkRetryAt=0,$artworkPrimed='',$artworkPrimeUntil=0,$artworkPhase=0,$artworkPosition=null;
    // Music uses the native Hi-Fi queue after a successful capability probe.
    public $nativeQueue=false,$deferredLaunch=null;
    public $queueOpeningUntil=0;
    public $musicPlayer='hifi';
    public $hifiAvailable=false,$hifi=false,$audioJobs=null,$endingUrls=array();
    public $tmp,$base,$http,$playbacks=array(),$queue=array(),$retiredQueues=array(),$queueIndex=-1,$advanceAt=0;
    function __construct($tmp,$root) {
        $this->tmp=$tmp; $port=(int)getenv('HD_HTTP_LOCAL_PORT'); if(!$port) $port=80;
        $this->base='http://127.0.0.1:'.$port;
        $this->http=new DubHttp($tmp.'/local-cookies.txt',$root.'/certs/cacert.pem');
    }
    function command($cmd,$params=array()) {
        $p=array_merge(array('cmd'=>$cmd,'timeout'=>1),$params);
        $started=microtime(true); dub_debug('dune_command',array('command'=>$cmd,'params'=>$params));
        try {
            $raw=$this->http->request('GET',$this->base.'/cgi-bin/do?'.http_build_query($p,'','&'));
            try { $result=self::parseResponse($raw,$cmd); }
            catch(Exception $e) { dub_debug('dune_invalid_response',array('command'=>$cmd,'bytes'=>strlen($raw),'sha256'=>hash('sha256',$raw))); throw $e; }
            dub_debug('dune_response',array('command'=>$cmd,'elapsed_ms'=>round((microtime(true)-$started)*1000)));
            return $result;
        } catch(Exception $e) { DubDebug::exception('dune_error',$e,array('command'=>$cmd,'elapsed_ms'=>round((microtime(true)-$started)*1000))); throw $e; }
    }
    static function parseResponse($raw,$cmd) {
        if(!function_exists('simplexml_load_string')) throw new Exception('dune_xml_missing');
        if(stripos($raw,'<!DOCTYPE')!==false) throw new Exception('dune_response');
        $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET); if(!$xml || $xml->getName()!=='command_result') throw new Exception('dune_response');
        $out=array(); foreach($xml->param as $param) $out[(string)$param['name']]=(string)$param['value'];
        dub_debug('dune_reply',array('command'=>$cmd,'response'=>$out));
        // A read-only status snapshot can omit the command result marker.
        // Never infer successful execution of a mutating command this way.
        if(!isset($out['command_status']) && $cmd==='status' && self::validStatus($out)) return $out;
        if(!in_array(dub_get($out,'command_status'),array('ok','timeout'),true)) throw new Exception('dune_failed');
        return $out;
    }
    static function validStatus($s) {
        return preg_match('/^[0-9]+$/',(string)dub_get($s,'protocol_version','')) && in_array(dub_get($s,'player_state'),array('file_playback','dvd_playback','bluray_playback','black_screen','standby','navigator','osd_screen'),true);
    }
    static function safeIdentity($value) {
        return is_scalar($value) && preg_match('/^[A-Za-z0-9_.+ -]{1,96}$/',(string)$value)?(string)$value:'';
    }
    static function assess($s) {
        $r=array('code'=>'DUNE_READY','product'=>self::safeIdentity(dub_get($s,'product_id','')),'firmware'=>self::safeIdentity(dub_get($s,'firmware_version','')),'protocol'=>(int)dub_get($s,'protocol_version',0));
        if(!self::validStatus($s)) $r['code']='DUNE_STATUS_INVALID';
        elseif($r['protocol']<5) $r['code']='DUNE_PROTOCOL_OLD';
        elseif($r['firmware']==='') $r['code']='DUNE_FIRMWARE_MISSING';
        elseif(!preg_match('/_r(\d+)(?:\D|$)/',$r['firmware'],$m)) $r['code']='DUNE_FIRMWARE_FORMAT';
        elseif((int)$m[1]<22) $r['code']='DUNE_FIRMWARE_OLD';
        return $r;
    }
    function probe() {
        try { $r=self::assess($this->status()); }
        catch(Exception $e) {
            $code='DUNE_INTERNAL';
            if($e instanceof DubHttpException) {
                if($e->curlCode===7) $code='DUNE_HTTP_CONNECT';
                elseif($e->curlCode===28) $code='DUNE_HTTP_TIMEOUT';
                elseif($e->status>=400 && $e->status<=599) $code='DUNE_HTTP_'.(int)$e->status;
                else $code='DUNE_HTTP_FAILED';
            } else {
                $codes=array('dune_xml_missing'=>'DUNE_XML_MISSING','dune_response'=>'DUNE_XML_INVALID','dune_failed'=>'DUNE_COMMAND_FAILED');
                $code=dub_get($codes,$e->getMessage(),$code);
            }
            $r=array('code'=>$code,'product'=>'','firmware'=>'','protocol'=>0);
        }
        $r['port']=(int)parse_url($this->base,PHP_URL_PORT); $r['updated']=time();
        dub_debug('dune_probe',$r);
        return $r;
    }
    function status() { $s=$this->command('status');$this->syncArtwork($s);return $s; }
    function releaseArtwork() {
        try {
            if($this->externalArtwork===null) $this->externalArtwork=new DubExternalArtwork($this->tmp);
            $this->externalArtwork->restore();
        } catch(Exception $e) {dub_debug('external_cover_error',array('code'=>$e->getMessage()));}
        $this->artworkGeneration='';$this->artworkPrimed='';$this->artworkPrimeUntil=0;$this->artworkPhase=0;$this->artworkPosition=null;
        $this->artworkOpeningGeneration='';$this->artworkOpeningUntil=0;
    }
    function publishArtwork($generation,$prime=false) {
        if(!preg_match('/^[a-f0-9]{32}$/D',(string)$generation) || microtime(true)<$this->artworkRetryAt)return false;
        $lease=dub_read($this->tmp.'/lease-'.$generation.'.json');
        if(dub_get($lease,'expires',0)<time() || !array_key_exists('artwork_file',$lease))return false;
        try {
            if($this->externalArtwork===null)$this->externalArtwork=new DubExternalArtwork($this->tmp);
            $image=dub_external_image_path($this->tmp,$lease['artwork_file']);
            $this->externalArtwork->publish($image,dub_get($lease,'artwork_title',''),dub_get($lease,'artwork_artist',''),$generation);
            if($this->artworkGeneration!==$generation){
                $this->artworkPhase=0;$this->artworkPosition=null;
                if($this->artworkOpeningGeneration!==$generation){$this->artworkOpeningGeneration='';$this->artworkOpeningUntil=0;}
            }
            $this->artworkGeneration=$generation;
            $this->artworkPrimed=$prime?$generation:'';$this->artworkPrimeUntil=$prime?microtime(true)+3:0;
            return true;
        } catch(Exception $e) {$this->artworkRetryAt=microtime(true)+5;dub_debug('external_cover_error',array('code'=>$e->getMessage()));}
        return false;
    }
    // Music artwork becomes visible only after Bridge confirms the new decoder
    // and its position. Preparing an image is not evidence of playback readiness.
    function confirmArtwork($generation,$status) {
        if(!isset($this->artworkDeferred[$generation]) || !$this->owns($status,$generation) ||
           !in_array(dub_get($status,'playback_state'),array('playing','paused'),true) ||
           dub_get($status,'playback_is_buffering','1')!=='0' || dub_get($status,'is_video','0')==='1')return;
        if(!$this->publishArtwork($generation))return;
        unset($this->artworkDeferred[$generation]);
        $this->artworkPhase=2;$this->artworkPosition=(float)dub_get($status,'playback_position',0);
        $this->artworkOpeningGeneration='';$this->artworkOpeningUntil=0;
    }
    function primeArtwork($generation,$opening=false) {
        if(isset($this->artworkDeferred[$generation]))return;
        if($this->artworkGeneration===$generation || !$this->publishArtwork($generation,true))return;
        if($opening && $this->hifi) {
            $this->artworkOpeningGeneration=$generation;$this->artworkOpeningUntil=microtime(true)+45;
        }
    }
    function extendArtworkOpening($generation,$deadline) {
        if($this->artworkOpeningGeneration!==$generation)return;
        // Follow the bridge's existing startup deadline, never a moving grace
        // period renewed by status polling. Only the initial music launch arms it.
        $this->artworkOpeningUntil=min(microtime(true)+60,max(0,(float)$deadline));
    }
    function updateRadioMetadata($generation,$title,$artist,$status=null) {
        if(!preg_match('/^[a-f0-9]{32}$/D',(string)$generation) || !isset($this->playbacks[$generation]))return false;
        if($status===null)$status=$this->status();
        if(!$this->owns($status,$generation))return false;
        $path=$this->tmp.'/lease-'.$generation.'.json';$lease=dub_read($path);
        if(dub_get($lease,'codec')!=='m3u8' || dub_get($lease,'expires',0)<time())return false;
        $lease['artwork_title']=dub_media_text($title);$lease['artwork_artist']=dub_media_text($artist);
        // Keep the stream identity and its title handle stable. Only the external
        // display tags change; no NEXT, seek, stop, or player relaunch is issued.
        dub_write($path,$lease);
        return $this->publishArtwork($generation);
    }
    function syncArtwork($s) {
        $url=dub_get($s,'playback_url','');$identity=self::urlIdentity($url);
        $opening=$this->artworkOpeningGeneration!=='' && microtime(true)<$this->artworkOpeningUntil;
        if(($opening || ($this->artworkPrimed!=='' && microtime(true)<$this->artworkPrimeUntil)) && $url==='' &&
           dub_get($s,'android_app_active','0')!=='1' && dub_get($s,'is_video','0')!=='1' &&
           in_array(dub_get($s,'player_state'),array('navigator','black_screen','file_playback','osd_screen'),true) &&
            ($opening || in_array(dub_get($s,'playback_state',''),array('','stopped','initializing','deinitializing'),true)))return;
        if(dub_get($s,'android_app_active','0')==='1' || dub_get($s,'is_video','0')==='1' ||
           !in_array(dub_get($s,'player_state'),array('file_playback','osd_screen'),true) || ($url!=='' && $identity==='')) {
            if($this->artworkGeneration!=='') {
                dub_debug('external_cover_release',array('phase'=>$this->artworkOpeningGeneration!=='' && microtime(true)>=$this->artworkOpeningUntil && $url===''?'opening_timeout':'foreign_state','player_state'=>dub_get($s,'player_state',''),'playback_state'=>dub_get($s,'playback_state','')));
                $this->releaseArtwork();
            }return;
        }
        if(!in_array(dub_get($s,'playback_state'),array('initializing','playing','paused'),true) || $identity==='')return;
        if(!preg_match('~/audio/([a-f0-9]{32})\.[a-z0-9]+$~D',$identity,$m))return;
        $generation=$m[1];
        if(!isset($this->playbacks[$generation]) || $identity!==self::urlIdentity($this->playbacks[$generation])) {
            if($this->artworkGeneration!=='')$this->releaseArtwork();return;
        }
        // The new URL may still carry the old position and precede a UI reset.
        // Bridge explicitly commits music artwork after progress/initial seek.
        if(isset($this->artworkDeferred[$generation]))return;
        // A late status reply may still name the old file just after NEXT.
        if($this->artworkPrimed!=='' && $generation!==$this->artworkPrimed && microtime(true)<$this->artworkPrimeUntil)return;
        if($generation===$this->artworkPrimed) {
            // Reassert after native initialization, which may clear the displayed image.
            $this->artworkPrimed='';$this->artworkGeneration='';$this->artworkPrimeUntil=0;
        }
        $phase=0;
        if(in_array(dub_get($s,'playback_state'),array('playing','paused'),true) &&
           dub_get($s,'playback_is_buffering','1')==='0') {
            $position=(float)dub_get($s,'playback_position',0);
            $same=$generation===$this->artworkGeneration;
            $moving=$same && $this->artworkPosition!==null && $position>$this->artworkPosition;
            $phase=($same && $this->artworkPhase===2) || $moving?2:1;
            if(!$same || $this->artworkPosition===null || $position<$this->artworkPosition)$this->artworkPosition=$position;
        }
        // Initialization can finish before the native UI resets its placeholder.
        // Reassert at decoder readiness and first positive position, once each.
        if($phase===2 && $generation===$this->artworkOpeningGeneration){$this->artworkOpeningGeneration='';$this->artworkOpeningUntil=0;}
        if($generation!==$this->artworkGeneration || $phase>$this->artworkPhase) {
            if($this->publishArtwork($generation)) {
                $this->artworkPhase=$phase;
                if($phase>0 && $this->artworkPosition===null)$this->artworkPosition=(float)dub_get($s,'playback_position',0);
            }
        }
    }
    function configureHifi($probe) {
        // Shared playback policy for every Dune passing the capability probe.
        $this->hifiAvailable=dub_get($probe,'code')==='DUNE_READY';
        // Music workers are owned by the v10 controller, independently of chipset.
    }
    function selectSession($type) {
        if(!$this->hifiAvailable) return;
        $this->hifi=$type!=='FmRadio' && $this->musicPlayer!=='normal'; $this->nativeQueue=true; // Ordinary HLS radio also uses a persistent playlist.
    }
    function supportsStartupPosition() {return $this->nativeQueue && $this->hifi;}
    function musicCandidates() {return array('flac','flac-mp4','mp3');}
    static function urlIdentity($url) {
        if(!is_string($url)) return '';
        $parts=explode('|||dune_params|||',$url,2); $url=$parts[0];
        $url=str_replace('http://mp4://','http://',$url);
        $p=parse_url($url);
        if(!$p || dub_get($p,'scheme')!=='http' || !in_array(dub_get($p,'host'),array('127.0.0.1','[::1]'),true)) return '';
        if(isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment'])) return '';
        $path=dub_get($p,'path','');
        // HLS exposes a child playlist/segment URL on some native snapshots.
        // Canonicalize only our nonce-scoped loopback children to their parent.
        if(preg_match('~^(/cgi-bin/plugins/yandex_dune_bridge/audio/[a-f0-9]{32})-[a-f0-9]{16}\\.(?:m3u8|ts|aac|mp4)$~D',$path,$m)) $path=$m[1].'.m3u8';
        if(!preg_match('~^/cgi-bin/plugins/yandex_dune_bridge/audio/[a-f0-9]{32}\\.(?:mp4|mp3|m3u8|flac|bin)$~D',$path)) return '';
        return (int)dub_get($p,'port',80).$path;
    }
    function owns($status,$caption) {
        if(dub_get($status,'android_app_active','0')==='1') return false;
        // caption is an opaque in-memory handle, never the displayed song title.
        if($caption==='' || !isset($this->playbacks[$caption]) || !in_array(dub_get($status,'player_state'),array('file_playback','osd_screen'),true)) return false;
        $id=self::urlIdentity(dub_get($status,'playback_url',''));
        return $id!=='' && $id===self::urlIdentity($this->playbacks[$caption]);
    }
    function startupPending($status,$generation) {
        if((string)@file_get_contents($this->tmp.'/active.used')!==$generation) return false;
        if(!in_array(dub_get($status,'player_state'),array('file_playback','osd_screen'),true)) return false;
        if(dub_get($status,'playback_url','')!=='' || dub_get($status,'is_video','0')==='1') return false;
        // The native handler has acknowledged this generation. Empty metadata
        // during open is neither proof of ownership nor proof of a new movie.
        return in_array(dub_get($status,'playback_state',''),array('','initializing'),true);
    }
    function idle($s) { return dub_get($s,'android_app_active','0')!=='1' && in_array(dub_get($s,'player_state'),array('navigator','black_screen'),true); }
    function idleForLaunch($s) {
        if($this->idle($s)) return true;
        return dub_get($s,'android_app_active','0')!=='1' && dub_get($s,'player_state')==='osd_screen' &&
            dub_get($s,'playback_url','')==='' && dub_get($s,'is_video','0')!=='1' &&
            in_array(dub_get($s,'playback_state',''),array('','stopped'),true);
    }
    function prepareForBridge() {
        $s=$this->status();
        if(!$this->idleForLaunch($s)) return $s;
        // Wake the GUI once, only when the first file is ready. main_screen is
        // a playback-stop command and must not precede a new Hi-Fi session.
        // TOP MENU cannot activate the selected browser item (unlike ENTER).
        $this->command('ir_code',array('ir_code'=>'AE51BF00'));
        $until=microtime(true)+2;
        do {
            $s=$this->status();
            if($this->idle($s)) return $s;
            if(dub_get($s,'android_app_active','0')==='1' || dub_get($s,'playback_url','')!=='' ||
               !in_array(dub_get($s,'playback_state',''),array('','stopped'),true)) return $s;
            if(microtime(true)>=$until) return $s;
            usleep(100000);
        } while(true);
    }
    function streamExtension($info) {
        // Both native players sniff the actual audio format. A neutral suffix
        // keeps a mixed FLAC/MP3 music session in one immutable playlist.
        if(!$this->hifi && $info['codec']==='m3u8') return 'm3u8';
        if($this->queue) return $this->queue['ext'];
        // HPlayer reads MP3 tags through HTTP only with a .mp3 media suffix
        // on the qualified build. Keep mixed-format sessions neutral.
        return $this->musicCandidates()===array('mp3')?'mp3':'bin';
    }
    function reserve($info) {
        if(!$this->nativeQueue) return dub_random();
        $ext=$this->streamExtension($info);
        if($this->hifi && $this->queue && $this->queueIndex+1>=count($this->queue['slots'])) throw new Exception('queue_exhausted');
        if(!$this->queue || $this->queue['ext']!==$ext || (!$this->hifi && ($this->queueIndex+1>=count($this->queue['slots']) || $this->queue['expires']<time()+120))) {
            // A fresh native session is needed only initially, for a changed
            // container, or when this bounded six-hour queue is exhausted.
            $this->retiredQueues[]=$this->queue;
            $slots=array(); for($i=0;$i<512;$i++) $slots[]=dub_random();
            $this->queue=array('id'=>dub_random(),'ext'=>$ext,'hifi'=>$this->hifi,'embedded_metadata'=>!empty($info['music10_job']) || ($this->hifi && !empty($info['tagged'])),'slots'=>$slots,'titles'=>array(),'expires'=>time()+21600,'launched'=>false);
            $this->queueIndex=-1;
            dub_write($this->tmp.'/queue-'.$this->queue['id'].'.json',$this->queue);
            foreach($slots as $key) dub_write($this->tmp.'/lease-'.$key.'.json',array('pending'=>true,'queue'=>$this->queue['id'],'expires'=>$this->queue['expires']));
        }
        return $this->queue['slots'][$this->queueIndex+1];
    }
    function queueUrlIndex($status) {
        if(!$this->queue || dub_get($status,'is_video','0')==='1' || !in_array(dub_get($status,'player_state'),array('file_playback','osd_screen'),true)) return -1;
        $url=dub_get($status,'playback_url','');
        foreach($this->queue['slots'] as $index=>$key) if(self::urlIdentity($url)===self::urlIdentity($this->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$this->queue['ext'])) return $index;
        return -1;
    }
    function queuePending($status) {
        if(dub_get($status,'android_app_active','0')==='1') return false;
        $index=$this->queueUrlIndex($status);
        if($index>=0 && $index<=$this->queueIndex+1) {
            // Only confirmed progress of the newly published slot rearms the
            // budget. An old URL echoed during opening cannot extend it.
            if($index===$this->queueIndex &&
               in_array(dub_get($status,'playback_state'),array('playing','paused'),true) &&
               dub_get($status,'playback_is_buffering','1')==='0' &&
               (float)dub_get($status,'playback_position',0)>0)$this->queueOpeningUntil=0;
            return true;
        }
        // This permits waiting, not a stop/seek command: blank metadata cannot
        // establish ownership of a player which might be opening a movie.
        $opening=!empty($this->queue['launched']) &&
            in_array(dub_get($status,'player_state'),array('file_playback','osd_screen'),true) &&
            dub_get($status,'playback_url','')==='' && dub_get($status,'is_video','0')!=='1' &&
            in_array(dub_get($status,'playback_state'),array('initializing','deinitializing','stopped'),true);
        if(!$opening)return false;
        $now=$this->transitionNow();
        if(!$this->queueOpeningUntil)$this->queueOpeningUntil=$now+45;
        return $now<$this->queueOpeningUntil;
    }
    function transitionNow() {return microtime(true);}
    function launchDeferred($generation) { return $this->deferredLaunch && $this->deferredLaunch['generation']===$generation; }
    function launchDirect($r) {
        dub_write($this->tmp.'/active.json',$r);
        $this->primeArtwork($r['generation']);
        $this->command('launch_media_url',array('media_url'=>'plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}'));
    }
    function advance($generation) {
        if(!$this->nativeQueue) {
            if(!$this->launchDeferred($generation)) return;
            $s=$this->status();
            if(dub_get($s,'playback_state')==='deinitializing') return;
            if(!$this->idle($s) && !$this->owns($s,$this->deferredLaunch['previous'])) throw new Exception('ownership_lost');
            $r=$this->deferredLaunch; $this->deferredLaunch=null; $r['expires']=time()+12; $this->launchDirect($r); return;
        }
        if(!$this->queue || !$this->queue['launched'] || !isset($this->queue['slots'][$this->queueIndex]) || $this->queue['slots'][$this->queueIndex]!==$generation) return;
        $s=$this->status();
        if(dub_get($s,'android_app_active','0')==='1') return;
        $index=$this->queueUrlIndex($s);
        // -1 means unidentified, never a real previous slot (including slot 0).
        // During opening the native player legitimately reports an empty URL.
        if($index<0) {
            if(dub_get($s,'playback_url','')==='' && dub_get($s,'is_video','0')!=='1' && in_array(dub_get($s,'playback_state'),array('initializing','deinitializing'),true))$this->primeArtwork($generation);
            return;
        }
        if($index===$this->queueIndex) return; // Native EOF already advanced: never skip twice.
        if($index!==$this->queueIndex-1)return;
        if(dub_get($this->transitionModes,$generation)==='natural_end')return; // Only native EOF may advance this music transition.
        if(dub_get($s,'playback_state')==='deinitializing'){$this->primeArtwork($generation);return;}
        if(microtime(true)<$this->advanceAt)return;
        // Let native EOF finish the final notes. A manual skip earlier in the
        // song (or while paused) still advances immediately once the file is ready.
        $remaining=(float)dub_get($s,'playback_duration',0)-(float)dub_get($s,'playback_position',0);
        if(!isset($this->transitionModes[$generation]) && dub_get($s,'playback_state')==='playing' && dub_get($s,'playback_is_buffering','1')==='0' && $remaining>0 && $remaining<=3) return;
        $this->advanceAt=microtime(true)+12;
        $this->primeArtwork($generation);
        dub_debug('queue_advance',array('source'=>dub_get($this->transitionModes,$generation,'station_track_change'),'playback_position'=>(float)dub_get($s,'playback_position',0),'playback_duration'=>(float)dub_get($s,'playback_duration',0),'playback_state'=>dub_get($s,'playback_state',''),'remaining'=>$remaining));
        $this->command('playback_action',array('action'=>'next'));
    }
    function start($info,$title,$generation,$previous='') {
        $caption=dub_media_text($title,'Музыка'); $ext=$this->streamExtension($info);
        $url=$this->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$generation.'.'.$ext;
        $this->playbacks[$generation]=$url;
        if(isset($info['transition']))$this->transitionModes[$generation]=$info['transition'];
        if(count($this->playbacks)>8) $this->playbacks=array_slice($this->playbacks,-8,null,true);
        // Keep HLS requests inside the proxy so expired sources produce an observable
        // HTTP error and can be replaced from a fresh Station state.
        $lease=array('native_hls'=>false,'url'=>$info['url'],'codec'=>$info['codec'],'expires'=>time()+21600,'title'=>$caption,'duration'=>(int)dub_get($info,'duration',-1));
        if($info['codec']==='m3u8'){$lease['radio_source_url']=dub_get($info,'radio_source_url',$info['url']);$lease['radio_http_fallback']=!empty($info['radio_http_fallback']);}
        if(!empty($info['music_stream']))$lease['music_plan']=$info['music_plan'];
        if(!empty($info['music10_job']))$lease['music10_job']=$info['music10_job'];
        if(!empty($info['file'])) {
            $file=dub_audio_cache_path($this->tmp,$info['file']); if($file==='') throw new Exception('audio_cache_missing');
            $lease['file']=$file;
        }
        if(!empty($info['cover_tag'])) $lease['cover_tag']=dub_cover_install($this->tmp,$info['cover_tag'],$generation);
        if(array_key_exists('artwork_file',$info)) {
            $lease['artwork_file']=dub_external_image_path($this->tmp,$info['artwork_file']);
            $lease['artwork_title']=dub_media_text(dub_get($info,'artwork_title',''));
            $lease['artwork_artist']=dub_media_text(dub_get($info,'artwork_artist',''));
        }
        dub_write($this->tmp.'/lease-'.$generation.'.json',$lease);
        if(!empty($info['music_stream']) || !empty($info['music10_job']) || $info['codec']==='m3u8') {
            $this->artworkDeferred[$generation]=true;
            $this->artworkOpeningGeneration=$generation;$this->artworkOpeningUntil=microtime(true)+45;
        }
        $current=$previous===''?$this->prepareForBridge():$this->status();
        if(!$this->nativeQueue) {
            if($previous==='' && !$this->idleForLaunch($current)) throw new Exception('ownership_lost');
            if($previous!=='' && !$this->idle($current) && !$this->owns($current,$previous) && !(dub_get($current,'playback_url','')==='' && dub_get($current,'is_video','0')!=='1' && dub_get($current,'playback_state')==='deinitializing')) throw new Exception('ownership_lost');
            $r=array('generation'=>$generation,'url'=>$url,'caption'=>$caption,'expires'=>time()+12,'previous'=>$previous);
            if(dub_get($current,'playback_state')==='deinitializing') $this->deferredLaunch=$r;
            else $this->launchDirect($r);
            return $generation;
        }
        if($previous==='' && !$this->idleForLaunch($current)) throw new Exception('ownership_lost');
        if($previous!=='' && !$this->owns($current,$previous) && !$this->idle($current) && !$this->queuePending($current) && !$this->startupPending($current,$generation) && !( !empty($this->queue['launched']) && dub_get($current,'playback_url','')==='' && dub_get($current,'is_video','0')!=='1' && dub_get($current,'playback_state')==='deinitializing')) throw new Exception('ownership_lost');
        $index=array_search($generation,$this->queue['slots'],true);
        if($index===false) throw new Exception('queue_slot');
        $this->queueIndex=$index; $this->queue['titles'][$index]=$caption; $this->queue['expires']=time()+21600;
        dub_write($this->tmp.'/queue-'.$this->queue['id'].'.json',$this->queue);
        if(isset($info['initial_position']) && $this->supportsStartupPosition()) {
            // IP Control exposes a documented initial position; playlist_play
            // in the GUI API exposes only start_index. Keep engine:3 on items.
            $position=max(0,(int)$info['initial_position']);
            $playlist=$this->base.'/cgi-bin/plugins/yandex_dune_bridge/playlist/'.$this->queue['id'].'.m3u';
            $this->primeArtwork($generation,true);
            $acknowledged=true;
            try {
                $this->command('start_playlist_playback',array('media_url'=>dub_private_media_url($playlist),
                    'start_index'=>$index,'position'=>$position,'speed'=>256));
            } catch(DubHttpException $e) {
                // A cold Hi-Fi start can outlast the HTTP transport deadline.
                // The native action may already be running: revoking its lease
                // here cuts off audio that starts just after the lost response.
                if($e->curlCode!==28 || ($e->status!==0 && ($e->status<200 || $e->status>=300)))throw $e;
                $acknowledged=false;
                dub_debug('handoff',array('phase'=>'startup_response_pending','code'=>'DUNE_HTTP_TIMEOUT'));
            }
            $this->queue['launched']=true;
            dub_write($this->tmp.'/queue-'.$this->queue['id'].'.json',$this->queue);
            if($acknowledged)dub_write($this->tmp.'/active.used',$generation);
            dub_debug('handoff',array('phase'=>'startup_position','handoff_target'=>$position,'playlist_index'=>$index));
        } elseif(!$this->queue['launched']) {
            dub_write($this->tmp.'/active.json',array('generation'=>$generation,'url'=>$this->base.'/cgi-bin/plugins/yandex_dune_bridge/playlist/'.$this->queue['id'].'.m3u',
                'kind'=>'playlist','caption'=>$caption,'expires'=>time()+(($this->hifi || $info['codec']==='m3u8')?45:12)));
            $this->primeArtwork($generation,true);
            $this->command('launch_media_url',array('media_url'=>'plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}'));
            $this->queue['launched']=true;
        } else {
            $this->advanceAt=0; $this->advance($generation);
            dub_write($this->tmp.'/active.used',$generation);
        }
        return $generation;
    }
    function cleanupQueues() {
        foreach($this->retiredQueues as $q) {
            if(empty($q['id'])) continue;
            @unlink($this->tmp.'/queue-'.$q['id'].'.json');
            foreach($q['slots'] as $key) $this->revoke($key);
        }
        $this->retiredQueues=array();
    }
    function refreshQueue() {
        if(!$this->queue) return;
        if(!$this->hifi && $this->queue['expires']>time()+3600)return;
        $this->queue['expires']=time()+21600;
        dub_write($this->tmp.'/queue-'.$this->queue['id'].'.json',$this->queue);
        foreach($this->queue['slots'] as $key) {
            $path=$this->tmp.'/lease-'.$key.'.json'; $lease=dub_read($path);
            if(!$lease) continue;
            $lease['expires']=$this->queue['expires']; dub_write($path,$lease);
        }
    }
    function releasePendingSlots() {
        if(!$this->queue) return;
        foreach($this->queue['slots'] as $key) {
            $path=$this->tmp.'/lease-'.$key.'.json'; $lease=dub_read($path);
            if(empty($lease['pending'])) continue;
            // Unblock a waiting native GET without revoking the playing file.
            dub_write($path,array('ended'=>true,'expires'=>time()+20));
            $id=self::urlIdentity($this->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$this->queue['ext']);
            if($id!=='') $this->endingUrls[$id]=true;
        }
    }
    function endQueue($grace=false) {
        $this->queueOpeningUntil=0;
        $this->cleanupQueues();
        if(!$this->queue) return;
        foreach($this->queue['slots'] as $key) {
            $this->revoke($key);
            if($grace && $this->hifi) {
                $id=self::urlIdentity($this->base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$this->queue['ext']);
                if($id!=='') $this->endingUrls[$id]=true;
                dub_write($this->tmp.'/lease-'.$key.'.json',array('ended'=>true,'expires'=>time()+20));
            }
        }
        @unlink($this->tmp.'/queue-'.$this->queue['id'].'.json');
        $this->queue=array(); $this->queueIndex=-1;
    }
    function invalidate() { $this->deferredLaunch=null; @unlink($this->tmp.'/active.json'); }
    function revoke($generation) {
        if(!preg_match('/^[a-f0-9]{32}$/',(string)$generation)) return;
        unset($this->artworkDeferred[$generation],$this->transitionModes[$generation]);
        $path=$this->tmp.'/lease-'.$generation.'.json'; $lease=dub_read($path);
        $cached=dub_audio_cache_path($this->tmp,dub_get($lease,'file','')); if($cached!=='') @unlink($cached);
        $image=dub_external_image_path($this->tmp,dub_get($lease,'artwork_file',''));if($image!=='')@unlink($image);
        @unlink($path); @unlink($this->tmp.'/cover-'.$generation.'.id3'); @unlink($this->tmp.'/cover-used-'.$generation.'.flag');
    }
    function stop($caption) { $s=$this->status(); if(dub_get($s,'android_app_active','0')==='1' || dub_get($s,'playback_state')==='deinitializing') return; if($this->owns($s,$caption) || $this->queueUrlIndex($s)>=0) $this->command('playback_action',array('action'=>'stop')); }
    function stopEndingQueue($s) {
        if(dub_get($s,'android_app_active','0')==='1') return false;
        $id=self::urlIdentity(dub_get($s,'playback_url',''));
        if($id!=='' && isset($this->endingUrls[$id]) && in_array(dub_get($s,'player_state'),array('file_playback','osd_screen'),true) && dub_get($s,'is_video','0')!=='1' && dub_get($s,'playback_state')!=='deinitializing') {
            $this->command('playback_action',array('action'=>'stop')); unset($this->endingUrls[$id]); return true;
        }
        return false;
    }
    function speed($caption,$speed) { $s=$this->status(); if(!$this->owns($s,$caption)) throw new Exception('ownership_lost'); return $this->command('set_playback_state',array('speed'=>$speed)); }
    function seek($caption,$pos) { $s=$this->status(); if(!$this->owns($s,$caption)) throw new Exception('ownership_lost'); return $this->command('set_playback_state',array('position'=>max(0,(int)$pos))); }
}
require_once dirname(__FILE__).'/music10.php';
