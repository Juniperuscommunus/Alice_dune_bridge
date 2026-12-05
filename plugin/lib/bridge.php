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
        if($this->hifiAvailable && !$this->audioJobs) $this->audioJobs=new DubAudioJobs($this->tmp,dirname(__FILE__).'/..');
    }
    function selectSession($type) {
        if(!$this->hifiAvailable) return;
        $this->hifi=$type!=='FmRadio'; $this->nativeQueue=true; // Ordinary HLS radio also uses a persistent playlist.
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
        if(!$this->hifi) return dub_queue_ext($info['codec']);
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
            $slots=array(); for($i=0;$i<128;$i++) $slots[]=dub_random();
            $this->queue=array('id'=>dub_random(),'ext'=>$ext,'hifi'=>$this->hifi,'embedded_metadata'=>$this->hifi && !empty($info['tagged']),'slots'=>$slots,'titles'=>array(),'expires'=>time()+21600,'launched'=>false);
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
        if($index>=0 && $index<=$this->queueIndex+1) return true;
        // This permits waiting, not a stop/seek command: blank metadata cannot
        // establish ownership of a player which might be opening a movie.
        return $this->hifi && !empty($this->queue['launched']) &&
            in_array(dub_get($status,'player_state'),array('file_playback','osd_screen'),true) &&
            dub_get($status,'playback_url','')==='' && dub_get($status,'is_video','0')!=='1' &&
            in_array(dub_get($status,'playback_state'),array('initializing','deinitializing','stopped'),true);
    }
    function launchDeferred($generation) { return $this->deferredLaunch && $this->deferredLaunch['generation']===$generation; }
    function launchDirect($r) {
        dub_write($this->tmp.'/active.json',$r);
        $this->primeArtwork($r['generation']);
        $this->command('launch_media_url',array('media_url'=>dub_private_media_url('plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}')));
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
        if(!empty($info['music_stream']) || $info['codec']==='m3u8') {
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
            $this->command('launch_media_url',array('media_url'=>dub_private_media_url('plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}')));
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
class DubBridge {
    public $startupNextNeeded=true,$startupNextId=null,$startupNextUntil=0;
    public $nativeLogAt=0;
    public $startupOffsetUsed=false;
    public $radioAwaitId='',$radioAwaitUntil=0,$radioFresh=false,$radioRetries=0,$radioErrorAt=0;

    public $nativeSeen=false,$playerExitAt=0;

    public $audibleTrackId=null;
    public $transitionMode='initial',$sourceTiming=array(),$lastVoiceActivity=0;
    public $tailWaiting=false,$tailDeadline=0,$tailCheckAt=0;
    public $startupMusic=false,$startupPositionWait=false;
    public $radioStation='',$radioMetadataHash='';
    public $initialHandoff=true,$trackType='',$switchUntil=0;
    public $handoffTarget=null,$handoffResult='',$handoffAt=0,$cachedSeekable=false;
    public $handoffVersion='',$handoffProgressVersion='';
    public $startupStartedAt=0,$streamSeen=false,$startupResumeAfter=0;
    public $loadingJob='',$loadingInfo=null,$loadingPlayer=null,$loadingAt=0;
    public $enabled=false,$state=null,$stateTs=0,$savedVolume=null,$muted=false,$restoring=false;
    public $trackId=null,$generation='',$caption='',$previousCaption='',$pending=false,$playing=null,$format='',$decoder='',$deadline=0;
    public $attempt=0,$candidates=array('flac-mp4','aac-mp4','mp3'),$lastVolumeSent=null,$lastVolumeAt=0,$lastCheck=0;
    public $retiredGenerations=array(),$gapUntil=0,$lastOwnedAt=0,$lastOwnedPosition=0,$lastOwnedDuration=0,$muteArmed=false;
    public $stage='idle',$failure='',$retryPlayer=null,$progressStart=null,$stopWatchAt=0,$stopWatchCaption='';
    public $dune,$yandex,$send,$data,$tmp,$deviceId,$error='',$restoreDevice='';
    function __construct($dune,$yandex,$send,$data,$tmp,$deviceId) {
        $this->dune=$dune; $this->yandex=$yandex; $this->send=$send; $this->data=$data; $this->tmp=$tmp; $this->deviceId=$deviceId;
        $r=dub_read($data.'/restore.json');
        if(isset($r['volume']) && dub_get($r,'device_id')===$deviceId) { $this->savedVolume=$r['volume']; $this->restoring=true; }
    }
    function logCode($code) {
        $this->error=$code; dub_diagnostic($this->tmp,$code,$this->format);
        if(in_array($code,array('player_starting','player_started','player_failed','ownership_lost','station_lost'),true))
            dub_write($this->tmp.'/last-playback.json',array('code'=>$code,'failure'=>$this->failure,'format'=>$this->format,'decoder'=>$this->decoder,'handoff_target'=>$this->handoffTarget,'handoff_result'=>$this->handoffResult,'updated'=>time()));
    }
    function volume($v) {
        if($this->lastVolumeSent!==null && abs($v-$this->lastVolumeSent)<0.001 && microtime(true)-$this->lastVolumeAt<2) return;
        $send=$this->send; $send(array('command'=>'setVolume','volume'=>round($v,1)));
        $this->lastVolumeSent=$v; $this->lastVolumeAt=microtime(true);
    }
    function connect() {
        if($this->enabled) return; // Does not overwrite volume or reopen a playing track.
        $this->nativeSeen=false;$this->playerExitAt=0;$this->audibleTrackId=null;
        if($this->restoring) return;
        if(!$this->state || microtime(true)-$this->stateTs>8) throw new Exception('station_unavailable');
        $s=$this->dune->status();
        $idle=method_exists($this->dune,'idleForLaunch')?$this->dune->idleForLaunch($s):$this->dune->idle($s);
        if(!$idle) {
            if(dub_get($s,'playback_state')==='deinitializing') { $this->failure='DUNE_STOPPING'; $this->stage='failed'; }
            $this->logCode('player_busy'); return;
        }
        $this->initialHandoff=false; $this->startupNextNeeded=true;$this->startupNextId=null;$this->startupNextUntil=0; $this->trackType=''; $this->switchUntil=0;
        $this->sourceTiming=array();$this->transitionMode='initial';$this->lastVoiceActivity=0;
        $this->enabled=true; $this->savedVolume=isset($this->state['volume'])?(float)$this->state['volume']:null;
        if(method_exists($this->dune,'musicCandidates')) $this->candidates=$this->dune->musicCandidates();
        if(method_exists($this->dune,'selectSession')) $this->dune->selectSession(dub_get(dub_get($this->state,'playerState',array()),'type'));
        $this->trackId=null; $this->playing=null; $this->attempt=0; $this->failure=''; $this->stage='waiting'; $this->logCode('bridge_waiting');
        // Pick up an already playing track immediately; no new frame is needed.
        $p=dub_get($this->state,'playerState',array());
        if($p && dub_get($this->state,'playing',false))$this->beginTrack($p);
    }
    function releaseRetired() {
        foreach($this->retiredGenerations as $generation) $this->dune->revoke($generation);
        $this->retiredGenerations=array();
        if(method_exists($this->dune,'cleanupQueues')) $this->dune->cleanupQueues();
    }
    function disconnect($code='bridge_disconnected') {
        $this->startupNextId=null;$this->startupNextUntil=0;
        $this->nativeSeen=false;$this->playerExitAt=0;$this->audibleTrackId=null;
        $this->radioAwaitId='';$this->radioAwaitUntil=0;$this->radioRetries=0;
        $this->cancelLoading();
        $this->switchUntil=0; $this->trackType='';
        $this->enabled=false; $this->pending=false; $this->retryPlayer=null; $this->stage=$code==='player_failed'?'failed':'idle'; $this->dune->invalidate();
        if(is_file($this->data.'/restore.json') && $this->savedVolume!==null) {
            $this->restoring=true; try { $this->volume($this->savedVolume); } catch(Exception $e) { $this->logCode('restore_pending'); }
        } else { $this->savedVolume=null; $this->muted=false; }
        if($this->caption!=='') {
            $this->stopWatchAt=microtime(true)+8; $this->stopWatchCaption=$this->caption;
            try {
                $s=$this->dune->status(); $handle=$this->caption;
                if(!$this->dune->owns($s,$handle)) {
                    foreach(array_merge(array($this->previousCaption),$this->retiredGenerations) as $candidate)
                        if($candidate!=='' && $this->dune->owns($s,$candidate)) { $handle=$candidate; break; }
                }
                $this->stopWatchCaption=$handle; $this->dune->stop($handle);
            } catch(Exception $e) {}
        }
        $this->dune->revoke($this->generation); $this->releaseRetired(); if(method_exists($this->dune,'endQueue')) $this->dune->endQueue(!empty($this->dune->hifi)); $this->gapUntil=0; $this->muteArmed=false; $this->caption=''; $this->generation=''; $this->trackId=null;
        if(method_exists($this->dune,'releaseArtwork'))$this->dune->releaseArtwork();
        $this->logCode($code);
    }
    function rememberSource($p) {
        if(dub_get($p,'type')!=='Track')return;
        $this->sourceTiming=array('id'=>(string)dub_get($p,'id',''),'progress'=>(float)dub_get($p,'progress',0),
            'duration'=>(float)dub_get($p,'duration',0),'at'=>$this->stateTs,'playing'=>(bool)dub_get($this->state,'playing',false));
    }
    function transitionFor($p) {
        if($this->caption==='' || $this->trackType!==dub_get($p,'type'))return 'initial';
        if(dub_get($p,'type')==='FmRadio')return 'radio_change';
        $v=$this->sourceTiming;$age=microtime(true)-(float)dub_get($v,'at',0);
        $remaining=(float)dub_get($v,'duration',0)-(float)dub_get($v,'progress',0)-(!empty($v['playing'])?max(0,$age):0);
        // The local protocol reports state, not a distinct voice NEXT event.
        // EOF is inferred from the old Station clock; recent voice interaction
        // keeps a deliberate near-end voice skip immediate.
        $natural=dub_get($v,'id')===$this->trackId && (float)dub_get($v,'duration',0)>0 && $age>=0 && $age<=10 &&
            $remaining<=2 && $remaining>=-10 && (float)dub_get($p,'progress',0)<=10 && microtime(true)-$this->lastVoiceActivity>8;
        dub_debug('music_transition',array('source'=>$natural?'natural_end':'manual_change','source_progress'=>(float)dub_get($v,'progress',0),
            'source_duration'=>(float)dub_get($v,'duration',0),'remaining'=>$remaining,'elapsed_ms'=>round($age*1000)));
        return $natural?'natural_end':'manual_change';
    }
    function update($message) {
        if(!isset($message['state'])) return;
        $old=$this->state; $oldTs=$this->stateTs;
        $this->state=$message['state']; $this->stateTs=microtime(true);
        // Retain radio appState even when this frame acknowledges restored volume.
        // Keep it in memory only, never diagnostics.
        $newPlayer=dub_get($this->state,'playerState',array());$oldPlayer=dub_get($old,'playerState',array());
        $samePlayer=(string)dub_get($newPlayer,'id','')===(string)dub_get($oldPlayer,'id','') && dub_get($newPlayer,'type')===dub_get($oldPlayer,'type');
        $this->state['_extra']=array_merge($samePlayer?dub_get($old,'_extra',array()):array(),dub_get($message,'extra',array()));
        if($old) {
            $oldPlayer=dub_get($old,'playerState',array()); $newPlayer=dub_get($this->state,'playerState',array());
            if((string)dub_get($oldPlayer,'id','')!==(string)dub_get($newPlayer,'id','')) dub_diagnostic($this->tmp,'track_changed');
            if((bool)dub_get($old,'playing',false)!==(bool)dub_get($this->state,'playing',false)) dub_diagnostic($this->tmp,dub_get($this->state,'playing',false)?'station_play':'station_pause');
        }
        if($this->restoring) {
            if(isset($this->state['volume']) && abs((float)$this->state['volume']-$this->savedVolume)<0.051) {
                @unlink($this->data.'/restore.json'); dub_sync(); $this->restoring=false; $this->savedVolume=null; $this->muted=false; $this->logCode('volume_restored');
            } else { $this->volume($this->savedVolume); }
            return;
        }
        if(!$this->enabled) return;
        $incoming=dub_get($this->state,'playerState',array());
        dub_debug('station_state',array('player_type'=>dub_get($incoming,'type','none'),'playing'=>(bool)dub_get($this->state,'playing',false),'has_player'=>!empty($incoming),'hasPlay'=>dub_get($incoming,'hasPlay'),'hasPause'=>dub_get($incoming,'hasPause'),'has_app_state'=>isset($message['extra']['appState']),'source_present'=>isset($this->state['_extra']['appState'])));
        if($this->startupNextId!==null) {
            if(dub_get($incoming,'type')==='FmRadio'){$this->startupNextId=null;$this->startupNextUntil=0;}
            elseif(dub_get($incoming,'type')==='Track' && (string)dub_get($incoming,'id','')!=='' && (string)$incoming['id']!==$this->startupNextId && dub_get($this->state,'playing',false)) {
                $this->startupNextId=null;$this->startupNextUntil=0;$this->handoffResult='next_confirmed';
                dub_debug('handoff',array('phase'=>'next_confirmed','source_progress'=>(float)dub_get($incoming,'progress',0)));
            } else return;
        }
        $rp=dub_get($this->state,'playerState',array());
        if($this->radioAwaitId!=='' && (dub_get($rp,'type')!=='FmRadio' || (string)dub_get($rp,'id','')!==$this->radioAwaitId)){
            $this->radioAwaitId='';$this->radioAwaitUntil=0;$this->radioFresh=false;
        }
        if($this->radioAwaitId!=='' && dub_get($rp,'type')==='FmRadio' && (string)dub_get($rp,'id','')===$this->radioAwaitId && isset($message['extra']['appState'])) {
            try{dub_radio(array('extra'=>$message['extra']));$this->radioFresh=true;$this->radioAwaitId='';$this->beginTrack($rp);return;}catch(Exception $e){}
        }
        $this->refreshRadioSource();
        if($this->savedVolume===null && isset($this->state['volume'])) $this->savedVolume=(float)$this->state['volume'];
        $p=dub_get($this->state,'playerState'); $isPlaying=(bool)dub_get($this->state,'playing',false);
        if(in_array(dub_get($this->state,'aliceState'),array('LISTENING','SPEAKING','BUSY'),true))$this->lastVoiceActivity=microtime(true);
        if((string)dub_get($p,'id','')===$this->trackId)$this->rememberSource($p);
        if(!$p) { if($this->caption!=='' && !$this->pending && $this->playing!==false && $this->canControl()) { $this->dune->speed($this->caption,0); $this->playing=false; } $this->voiceVolume(); return; }
        if($this->stage==='switching') { $this->voiceVolume(); return; }
        if($this->radioAwaitId!=='' && (string)dub_get($p,'id','')===$this->radioAwaitId)return;
        $id=(string)dub_get($p,'id','');
        if($isPlaying && ($id!==$this->trackId || dub_get($p,'type','')!==$this->trackType)) {
            $this->transitionMode=$this->transitionFor($p);
            if($this->loadingJob!=='' && $this->audibleTrackId!==null && $this->audibleTrackId!==$this->trackId && dub_get($p,'type')==='Track')$this->transitionMode='catch_up';
            $this->attempt=0; $this->beginTrack($p); return;
        }
        if(!$this->pending && $this->loadingJob==='' && $isPlaying && $id===$this->trackId && dub_get($p,'type')==='Track' && $old) {
            $prev=dub_get($old,'playerState',array());
            $expected=(float)dub_get($prev,'progress',0)+(dub_get($old,'playing',false)?microtime(true)-$oldTs:0);
            if(abs((float)dub_get($p,'progress',0)-$expected)>5) {
                $s=$this->dune->status();
                if($this->dune->owns($s,$this->caption) && !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) $this->dune->seek($this->caption,(float)dub_get($p,'progress',0));
                elseif($this->dune->idle($s) || $this->gapAllowed($s)) { $this->attempt=0; $this->beginTrack($p); return; }
                else { $this->disconnect('ownership_lost'); return; }
            }
        }
        // Station may already play the replacement while its file is being
        // prepared. Never apply that resume to the still-owned previous file.
        if(!$this->pending && ($this->loadingJob==='' || !$isPlaying || $this->transitionMode==='natural_end') && $this->caption!=='' && $this->playing!==$isPlaying && $this->stage!=='between_tracks' && $this->dune->owns($this->dune->status(),$this->caption)) {
            $this->dune->speed($this->caption,$isPlaying?256:0); $this->playing=$isPlaying;
            $this->logCode($isPlaying?'station_play':'station_pause');
        }
        $this->refreshRadioMetadata();
        $this->voiceVolume();
    }
    function awaitRadioSource($p) {
        $this->cancelLoading();$this->pending=false;$this->nativeSeen=false;$this->playerExitAt=0;$this->audibleTrackId=null;
        $this->radioAwaitId=(string)dub_get($p,'id','');$this->radioAwaitUntil=microtime(true)+8;
        $this->stage='radio_source_waiting';$send=$this->send;$send(array('command'=>'ping'));
        dub_debug('radio_source',array('phase'=>'fresh_state_requested','attempt'=>$this->radioRetries));
    }
    function refreshRadioSource() {
        $p=dub_get($this->state,'playerState',array());
        if(!$this->enabled || $this->trackType!=='FmRadio' || $this->generation==='' ||
           dub_get($p,'type')!=='FmRadio' || (string)dub_get($p,'id','')!==$this->trackId)return false;
        try{$info=dub_radio(array('extra'=>dub_get($this->state,'_extra',array())));}catch(Exception $e){return false;}
        $path=$this->tmp.'/lease-'.$this->generation.'.json';$lease=dub_read($path);
        if(!$lease || dub_get($lease,'codec')!=='m3u8' || dub_get($lease,'radio_source_url',dub_get($lease,'url'))===$info['url'])return false;
        $lease=DubRadioTransport::refresh($lease,$info['url']);$lease['source_updated']=time();dub_write($path,$lease);
        dub_debug('radio_source',array('phase'=>'source_updated','sha256'=>substr(hash('sha256',$info['url']),0,16)));
        return true;
    }
    function checkRadioFailure() {
        if($this->trackType!=='FmRadio' || $this->generation==='')return false;
        // A later independent expiry can recover too, after a stable minute of audio.
        if($this->radioRetries>=1 && $this->stage==='playing' && $this->playing && microtime(true)-$this->startupStartedAt>=60)$this->radioRetries=0;
        if($this->radioRetries>=1)return false;
        $error=dub_read($this->tmp.'/stream-error-'.$this->generation.'.json');
        if(!$error || (float)dub_get($error,'updated',0)<$this->startupStartedAt || (float)dub_get($error,'updated',0)<=$this->radioErrorAt)return false;
        $progress=dub_read($this->tmp.'/stream-'.$this->generation.'.json');
        if(dub_get($progress,'code')==='data' && (int)dub_get($progress,'bytes',0)>0 && (float)dub_get($progress,'updated',0)>(float)$error['updated']){$this->radioErrorAt=(float)$error['updated'];return false;}
        $code=dub_get($error,'code');$http=(int)dub_get($error,'http',0);
        if(!in_array($code,array('network','hls_invalid','stream_invalid'),true) && $http<400)return false;
        $this->radioErrorAt=(float)$error['updated'];$this->radioRetries++;
        $p=dub_get($this->state,'playerState',array());
        if(dub_get($p,'type')!=='FmRadio')return false;
        $this->awaitRadioSource($p);return true;
    }

    function refreshRadioMetadata($status=null) {
        if(!$this->enabled || $this->trackType!=='FmRadio' || $this->pending || $this->loadingJob!=='' ||
           $this->generation==='' || $this->caption==='' || !method_exists($this->dune,'updateRadioMetadata'))return;
        $p=dub_get($this->state,'playerState',array());
        if(dub_get($p,'type')!=='FmRadio' || (string)dub_get($p,'id','')!==$this->trackId)return;
        $meta=dub_radio_metadata($p,dub_get($this->state,'_extra',array()),$this->radioStation);
        $hash=sha1($meta['station']."\0".$meta['display']."\0".$meta['artist']);
        if($hash===$this->radioMetadataHash)return;
        try {
            if($this->dune->updateRadioMetadata($this->generation,$meta['display'],$meta['artist'],$status)) {
                $this->radioStation=$meta['station'];$this->radioMetadataHash=$hash;
                dub_debug('radio_metadata_updated',array('source'=>$meta['source'],'has_track'=>$meta['title']!=='' || $meta['artist']!=='','file'=>dub_get($meta['logo'],'file',''),'metadata'=>$meta['diagnostics']));
            }
        } catch(Exception $e) {dub_debug('radio_metadata_error',array('code'=>$e->getMessage()));}
    }
    function switchSession($p,$s) {
        $this->nativeSeen=false;$this->playerExitAt=0;$this->audibleTrackId=null;
        if(!$this->dune->idle($s) && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) { $this->disconnect('ownership_lost'); return; }
        $this->cancelLoading(); $this->dune->invalidate();
        // Preserve enabled state and the original Station volume across a
        // music/radio engine change. Never connect again with a zero volume.
        $this->stage='switching'; $this->pending=false; $this->switchUntil=microtime(true)+12;
        $this->dune->stop($this->caption);
        $this->dune->releasePendingSlots();
    }
    function checkSwitch() {
        if($this->stage!=='switching') return false;
        $s=$this->dune->status();
        if($this->dune->idleForLaunch($s)) {
            $this->dune->revoke($this->generation); $this->releaseRetired(); $this->dune->endQueue();
            $this->caption=''; $this->previousCaption=''; $this->generation=''; $this->trackId=null; $this->trackType='';
            $this->gapUntil=0; $this->lastOwnedAt=0; $this->switchUntil=0; $this->attempt=0; $this->stage='waiting';
            $p=dub_get($this->state,'playerState',array()); $this->dune->selectSession(dub_get($p,'type'));
            $this->initialHandoff=false;$this->startupNextNeeded=dub_get($p,'type')==='Track';$this->transitionMode='initial';$this->sourceTiming=array();
            if($p && dub_get($this->state,'playing',false)) $this->beginTrack($p);
        } elseif(microtime(true)>$this->switchUntil) { $this->failure='DUNE_SWITCH_TIMEOUT'; $this->disconnect('player_failed'); }
        elseif(!$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) $this->disconnect('ownership_lost');
        else $this->dune->stopEndingQueue($s);
        return true;
    }
    function beginTrack($p) {
        $s=$this->dune->status();
        if($this->watchPlayerClosed($s))return;
        if(!empty($this->dune->hifiAvailable) && $this->caption!=='' && $this->dune->hifi!==(dub_get($p,'type')!=='FmRadio')) { $this->switchSession($p,$s); return; }
        if(dub_get($p,'type')==='Track' && $this->startupNextNeeded) {
            $id=(string)dub_get($p,'id','');if($id==='')return;
            $this->startupNextNeeded=false;$this->startupNextId=$id;$this->startupNextUntil=microtime(true)+12;
            $this->stage='waiting_next';$this->handoffResult='next_requested';
            dub_debug('handoff',array('phase'=>'next_requested'));
            $send=$this->send;$send(array('command'=>'next'));return;
        }
        if(dub_get($p,'type')==='FmRadio')$this->candidates=array('mp3'); // Preserve the stable radio retry policy.
        elseif($this->attempt===0 && ($this->caption==='' || $this->trackType==='FmRadio') && method_exists($this->dune,'musicCandidates'))$this->candidates=$this->dune->musicCandidates();
        if(dub_get($p,'type')==='FmRadio' && !$this->radioFresh) {
            if((string)dub_get($p,'id','')!==$this->trackId)$this->radioRetries=0;
            try{dub_radio(array('extra'=>dub_get($this->state,'_extra',array())));}
            catch(Exception $e){$this->awaitRadioSource($p);return;}
            dub_debug('radio_source',array('phase'=>'current_state_accepted','attempt'=>$this->radioRetries));
        }
        $this->radioFresh=false;
        $this->cancelLoading();
        if($this->caption==='' && method_exists($this->dune,'selectSession') && !$this->dune->queue) $this->dune->selectSession(dub_get($p,'type'));
        $s=$this->dune->status();
        if(dub_get($s,'playback_state')==='deinitializing' && !$this->gapAllowed($s)) { $this->failure='DUNE_STOPPING'; $this->disconnect('player_failed'); return; }
        if($this->pending && !$this->dune->owns($s,$this->caption) && $this->dune->owns($s,$this->previousCaption)) $this->caption=$this->previousCaption;
        $idle=$this->dune->idle($s) || ($this->caption==='' && method_exists($this->dune,'idleForLaunch') && $this->dune->idleForLaunch($s));
        if(!$idle && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) { $this->disconnect('ownership_lost'); return; }
        // Retain the old lease and mute during an owned track transition; restore on failure.
        if($this->muteArmed) $this->voiceVolume();
        $this->dune->invalidate();
        $this->trackId=(string)dub_get($p,'id',''); $this->trackType=(string)dub_get($p,'type',''); $this->stage='resolving';
        $this->rememberSource($p);
        if($this->trackType==='FmRadio'){$this->radioStation='';$this->radioMetadataHash='';}
        try {
            if(dub_get($p,'type')==='FmRadio') {
                if(!empty($this->dune->hifi)) throw new Exception('unsupported_content');
                $info=dub_radio(array('extra'=>dub_get($this->state,'_extra',array())));
            }
            elseif(dub_get($p,'type')==='Track') {
                if($this->attempt>=count($this->candidates)) throw new Exception('formats_failed');
                $info=$this->yandex->track($this->trackId,$this->candidates[$this->attempt]);
                if($info['codec']!==$this->candidates[$this->attempt]) throw new Exception('unsupported_content');
            } else { $this->disconnect('unsupported_content'); return; }
        } catch(Exception $e) {
            $this->failure=dub_playback_failure($e,'MUSIC');
            if(dub_get($p,'type')==='Track' && ++$this->attempt<count($this->candidates)) { $this->beginTrack($p); return; }
            $this->disconnect('player_failed'); return;
        }
        $this->failure='';
        $info['transition']=$this->transitionMode;
        $info['duration']=(int)dub_get($p,'duration',-1);
        $info['title']=dub_media_text(dub_get($p,'title',''),'Музыка');
        $info['artist']=dub_media_text(dub_get($p,'subtitle',''),'');
        $info['cover']=dub_cover_uri($p);
        if(dub_get($p,'type')==='FmRadio') {
            $radioMeta=dub_radio_metadata($p,dub_get($this->state,'_extra',array()));
            $this->radioStation=$radioMeta['station'];
            $info['title']=$radioMeta['display'];$info['artist']=$radioMeta['artist'];
            if(!empty($radioMeta['logo']))$info['cover']=''; // The shipped station logo needs no CDN request.
        }
        if(dub_get($p,'type')==='Track')$info['music_stream']=true;
        if(($info['codec']==='m3u8' || !empty($info['music_stream'])) && !$this->dune->audioJobs) $this->dune->audioJobs=new DubAudioJobs($this->tmp,dirname(__FILE__).'/..');
        if(($info['codec']==='m3u8' || !empty($info['music_stream']) || (!empty($this->dune->hifi) && in_array($info['codec'],array('flac-mp4','aac-mp4','mp3'),true))) && $this->dune->audioJobs) {
            try {
                $this->loadingJob=$this->dune->audioJobs->begin($info); $this->loadingInfo=$info; $this->loadingPlayer=$p;
                $this->loadingAt=microtime(true); $this->format=$info['codec']; $this->stage='preparing'; $this->pending=false; return;
            } catch(Exception $e) {
                if(++$this->attempt<count($this->candidates)) { $this->beginTrack($p); return; }
                $this->failure='AUDIO_PREPARE_FAILED'; $this->disconnect('player_failed'); return;
            }
        }
        $this->startPreparedTrack($p,$info);
    }
    function startPreparedTrack($p,$info) {
        if(dub_get($p,'type')==='FmRadio') {
            // Cover preparation must not freeze an older source URL. A volume
            // acknowledgement without appState retains the last same-station snapshot.
            try{$latest=dub_radio(array('extra'=>dub_get($this->state,'_extra',array())));$info=DubRadioTransport::refresh($info,$latest['url']);}catch(Exception $e){}
            $live=dub_get($this->state,'playerState',$p);
            if(dub_get($live,'type')!=='FmRadio' || (string)dub_get($live,'id','')!==(string)dub_get($p,'id',''))$live=$p;
            $meta=dub_radio_metadata($live,dub_get($this->state,'_extra',array()),$this->radioStation);
            $this->radioStation=$meta['station'];
            try {$info=dub_radio_artwork_info($this->tmp,$info,$meta);}
            catch(Exception $e) {dub_debug('radio_metadata_error',array('code'=>$e->getMessage()));}
            $this->radioMetadataHash=sha1($meta['station']."\0".$meta['display']."\0".$meta['artist']);
            dub_debug('radio_logo_selected',array('matched'=>!empty($meta['logo']),'has_track'=>$meta['title']!=='' || $meta['artist']!=='','file'=>dub_get($meta['logo'],'file',''),'source'=>$meta['source'],'metadata'=>$meta['diagnostics']));
        }
        $this->handoffTarget=null; $this->handoffResult=''; $this->handoffAt=0;
        $this->handoffVersion='';$this->handoffProgressVersion='';
        $this->startupMusic=!empty($info['music_stream']);$this->startupPositionWait=false;
        $this->cachedSeekable=!empty($info['music_stream']) || (!empty($info['file']) && dub_audio_cache_path($this->tmp,$info['file'])!=='');
        $this->previousCaption=$this->caption;
        if($this->generation!=='') $this->retiredGenerations[]=$this->generation;
        $this->generation=method_exists($this->dune,'reserve')?$this->dune->reserve($info):dub_random(); $this->gapUntil=0; $this->format=$info['codec']; $this->pending=true; $this->playing=true; $this->progressStart=null;
        $this->startupOffsetUsed=false;
        // Freshly selected song starts at zero; never perform an initial seek.
        $this->startupStartedAt=microtime(true); $this->streamSeen=false;$this->startupResumeAfter=0;
        $this->deadline=$this->startupStartedAt+((!empty($this->dune->hifi) || $this->trackType==='FmRadio')?45:12); $this->stage='launching';
        try { $this->caption=$this->dune->start($info,dub_media_title($p),$this->generation,$this->previousCaption); }
        catch(Exception $e) { $this->failure=dub_playback_failure($e,'DUNE'); $this->disconnect('player_failed'); return; }
        $this->startupStartedAt=microtime(true);
        $this->deadline=$this->startupStartedAt+((!empty($this->dune->hifi) || $this->trackType==='FmRadio')?45:(method_exists($this->dune,'launchDeferred') && $this->dune->launchDeferred($this->generation)?20:12));
        $this->logCode('player_starting');
    }
    function cancelLoading() {
        if($this->loadingJob!=='' && $this->dune->audioJobs) $this->dune->audioJobs->cancel($this->loadingJob);
        $this->loadingJob=''; $this->loadingInfo=null; $this->loadingPlayer=null; $this->loadingAt=0;
        $this->tailWaiting=false;$this->tailDeadline=0;$this->tailCheckAt=0;
    }
    function checkLoading($status=null) {
        if($this->loadingJob==='') return false;
        $p=dub_get($this->state,'playerState',array()); $s=$status===null?$this->dune->status():$status;
        if((string)dub_get($p,'id','')!==(string)dub_get($this->loadingPlayer,'id','')) { $this->cancelLoading(); $this->trackId=null; return true; }
        $idle=$this->dune->idle($s) || ($this->caption==='' && method_exists($this->dune,'idleForLaunch') && $this->dune->idleForLaunch($s));
        if(!$idle && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) { $this->disconnect('ownership_lost'); return true; }
        if($this->tailWaiting) {
            $now=microtime(true);
            if(!dub_get($this->state,'playing',false))$this->tailDeadline+=max(0,$now-$this->tailCheckAt);
            $this->tailCheckAt=$now;
            $jobPath=$this->tmp.'/audio-job-'.$this->loadingJob.'.json';$job=dub_read($jobPath);
            if($job && (int)dub_get($job,'expires',0)<$this->tailDeadline+30) {$job['expires']=(int)$this->tailDeadline+60;dub_write($jobPath,$job);}
        }
        $r=$this->dune->audioJobs->poll($this->loadingJob);
        if($r['state']==='waiting') return true;
        if($r['state']==='failed') {
            // Preserve the worker's reason before cancelLoading removes its result.
            $detail=array_merge(array('code'=>'AUDIO_PREPARE_FAILED','phase'=>'UNKNOWN','http'=>0,'curl'=>0),array_intersect_key($r,array_flip(array('code','phase','http','curl'))));
            $detail['updated']=time();
            try{dub_write($this->tmp.'/audio-last-failure.json',$detail);}catch(Exception $ignored){}
            dub_debug('audio_prepare_error',array('code'=>$detail['code'],'phase'=>$detail['phase'],'http_status'=>$detail['http'],'curl_code'=>$detail['curl']));
            $player=$this->loadingPlayer; $this->cancelLoading();
            if(dub_get($player,'type')==='FmRadio' && $this->radioRetries<1 && dub_get($r,'phase')==='RADIO'){
                $this->radioRetries++;$this->awaitRadioSource($player);return true;
            }
            if(++$this->attempt<count($this->candidates)) $this->beginTrack($player);
            else { $this->failure='AUDIO_PREPARE_FAILED'; $this->disconnect('player_failed'); }
            return true;
        }
        if(!dub_get($this->state,'playing',false)) return true;
        if($this->transitionMode==='natural_end' && $this->caption!=='' && $this->dune->owns($s,$this->caption) &&
           !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) {
            $remaining=max(0,(float)dub_get($s,'playback_duration',0)-(float)dub_get($s,'playback_position',0));
            if((float)dub_get($s,'playback_duration',0)>0 && $remaining>8) {
                // Bound drift without seeking or rebuilding the queue. Preparation
                // may itself take time, so evaluate against the live native clock.
                $this->transitionMode='catch_up';$this->loadingInfo['transition']='catch_up';
                $this->tailWaiting=false;
                dub_debug('music_catch_up',array('remaining'=>$remaining,'limit'=>8,'reason'=>'native_tail_exceeds_limit'));
            } else {
            // Keep the ready next stream private until native EOF. A subsequent
            // user skip can cancel it without reserving/skipping an extra slot.
            if(!$this->tailWaiting) {
                $remaining=max(0,(float)dub_get($s,'playback_duration',0)-(float)dub_get($s,'playback_position',0));
                $this->tailWaiting=true;$this->tailCheckAt=microtime(true);$this->tailDeadline=microtime(true)+min(900,max(45,$remaining+30));
                dub_debug('music_wait_native_eof',array('source'=>'natural_end','playback_position'=>(float)dub_get($s,'playback_position',0),
                    'playback_duration'=>(float)dub_get($s,'playback_duration',0),'remaining'=>$remaining));
            }
            // A temporary Station pause at its own EOF must not strand the tail
            // after Station starts the replacement. Never resume a manual skip.
            if($this->playing===false && dub_get($s,'playback_state')==='paused') {$this->dune->speed($this->caption,256);$this->playing=true;}
            if(microtime(true)>$this->tailDeadline) {$this->failure='DUNE_EOF_TIMEOUT';$this->disconnect('player_failed');}
            return true;
            }
        }
        $info=array_merge($this->loadingInfo,$r); $player=$this->loadingPlayer;
        $this->dune->audioJobs->take($this->loadingJob); $this->loadingJob=''; $this->loadingInfo=null; $this->loadingPlayer=null;$this->tailWaiting=false;$this->tailDeadline=0;$this->tailCheckAt=0;
        try { $this->startPreparedTrack($player,$info); }
        catch(Exception $e) { $file=dub_audio_cache_path($this->tmp,dub_get($info,'file','')); if($file!=='') @unlink($file); throw $e; }
        return true;
    }
    function voiceVolume() {
        if(!$this->enabled || $this->caption==='' || $this->savedVolume===null) return;
        $p=dub_get($this->state,'playerState',array());
        if(dub_get($p,'type')==='FmRadio' && !dub_get($this->state,'playing',false)) {
            // Radio is either loading or stopped. Keep the Station available
            // until it confirms playback; do not make a false frame mean PLAY.
            if($this->muted){$this->volume($this->savedVolume);$this->muted=false;}
            $this->muteArmed=false;return;
        }
        $alice=dub_get($this->state,'aliceState','UNKNOWN');
        $wantMute=($alice==='IDLE');
        if($wantMute && ($this->muteArmed || (!$this->pending && $this->stage==='playing')) && (!$this->muted || (float)dub_get($this->state,'volume',0)>0.01)) {
            // Journal BEFORE muting so a crash can restore the actual original value.
            dub_write($this->data.'/restore.json',array('device_id'=>$this->deviceId,'volume'=>$this->savedVolume),true);
            $this->volume(0.0); $this->muted=true; $this->muteArmed=true;
        } elseif(in_array($alice,array('SPEAKING','LISTENING','BUSY'),true) && $this->muted) { $this->volume($this->savedVolume); $this->muted=false; }
    }
    function voiceDuringWait($message) {
        // No HTTP or player commands here: safe inside libcurl's progress callback.
        if(!$this->state || !isset($message['state'])) return;
        foreach(array('aliceState','volume') as $key) if(isset($message['state'][$key])) $this->state[$key]=$message['state'][$key];
        $this->voiceVolume();
    }
    function canControl() {
        $s=$this->dune->status();
        return $this->dune->owns($s,$this->caption) && !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true);
    }
    function gapAllowed($s) {
        if(dub_get($s,'android_app_active','0')==='1' || dub_get($s,'is_video','0')==='1') return false;
        if($this->caption!=='' && ($this->trackType==='FmRadio' || $this->stage==='switching') && (dub_get($s,'playback_url','')==='' || $this->dune->owns($s,$this->caption)) &&
            in_array(dub_get($s,'player_state'),array('file_playback','osd_screen'),true) && $this->lastOwnedAt>0 &&
            ($this->gapUntil>microtime(true) || $this->lastOwnedAt>microtime(true)-15)) return true;
        if(method_exists($this->dune,'queuePending') && $this->dune->queuePending($s)) return true;
        $p=dub_get($this->state,'playerState',array());
        $nearEnd=$this->lastOwnedDuration>0 && $this->lastOwnedDuration-$this->lastOwnedPosition<12;
        $stationEnd=dub_get($p,'type')==='Track' && (float)dub_get($p,'duration',0)>0 && (float) $p['duration']-(float)dub_get($p,'progress',0)<12;
        $empty=dub_get($s,'playback_url','')==='';
        $same=$this->dune->owns($s,$this->caption);
        return ($this->dune->idle($s) || (($empty || $same) && in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true))) &&
            ($this->gapUntil>microtime(true) || ($this->lastOwnedAt>microtime(true)-3 && ($nearEnd || $stationEnd)));
    }
    // Only confirmed playback arms this observer. It never issues a launch,
    // seek, resume or format change; intentional engine switches are excluded.
    function watchPlayerClosed($s) {
        if(!$this->enabled || in_array($this->stage,array('switching','stopping'),true))return false;
        if($this->caption!=='' && !$this->pending && $this->dune->owns($s,$this->caption))$this->nativeSeen=true;
        if(!$this->nativeSeen)return false;
        $stopped=dub_get($s,'playback_state')==='stopped' && dub_get($s,'is_video','0')!=='1' &&
            dub_get($s,'android_app_active','0')!=='1' && ($this->dune->owns($s,$this->caption) ||
            ($this->previousCaption!=='' && $this->dune->owns($s,$this->previousCaption)) ||
            (dub_get($s,'playback_url','')==='' && in_array(dub_get($s,'player_state'),array('file_playback','osd_screen'),true)));
        if(!$this->dune->idleForLaunch($s) && !$stopped){$this->playerExitAt=0;return false;}
        // Queue membership is not proof of playback. In particular blank stopped
        // OSD was accepted by queuePending indefinitely, masking the user's Stop.
        if(!$this->playerExitAt)$this->playerExitAt=microtime(true);
        $nearEnd=$this->lastOwnedDuration>0 && $this->lastOwnedDuration-$this->lastOwnedPosition<=12;
        $grace=($nearEnd || $this->pending || $this->loadingJob!=='')?5:1.5;
        if(microtime(true)-$this->playerExitAt>=$grace)$this->disconnect('player_closed');
        return true;
    }
    function pollInterval() { return ($this->pending || $this->loadingJob!=='')?0.2:0.75; }
    function tick() {
        if(!$this->enabled) {
            if($this->stopWatchAt && microtime(true)<$this->stopWatchAt && method_exists($this->dune,'stopEndingQueue')) {
                $this->dune->stopEndingQueue($this->dune->status());
            }
            if($this->stopWatchAt && microtime(true)>$this->stopWatchAt) {
                $this->stopWatchAt=0; $s=$this->dune->status();
                if($this->dune->owns($s,$this->stopWatchCaption) && dub_get($s,'playback_state')==='deinitializing') { $this->failure='DUNE_STOPPING'; $this->stage='failed'; }
                $this->stopWatchCaption='';
            }
            return;
        }
        if(microtime(true)-$this->stateTs>10) { $this->disconnect('station_lost'); return; }
        if(microtime(true)-$this->lastCheck<$this->pollInterval()) return; $this->lastCheck=microtime(true);
        if($this->pending && method_exists($this->dune,'extendArtworkOpening'))$this->dune->extendArtworkOpening($this->generation,$this->deadline);
        if($this->startupNextId!==null) {
            if(microtime(true)>$this->startupNextUntil){$this->failure='STATION_NEXT_TIMEOUT';$this->disconnect('player_failed');}
            return;
        }
        if($this->checkSwitch()) return;
        if($this->radioAwaitId!==''){
            if(microtime(true)>$this->radioAwaitUntil){$this->failure='RADIO_SOURCE_TIMEOUT';$this->disconnect('player_failed');}
            return;
        }
        if($this->checkRadioFailure())return;
        // Reuse only this iteration's snapshot; never cache across player commands.
        $loadingStatus=null;
        if($this->nativeSeen && ($this->loadingJob!=='' || $this->tailWaiting)) {
            $loadingStatus=$this->dune->status();
            if($this->watchPlayerClosed($loadingStatus))return;
        }
        if($this->checkLoading($loadingStatus)) return;
        if($this->pending && method_exists($this->dune,'advance')) {
            $deferred=method_exists($this->dune,'launchDeferred') && $this->dune->launchDeferred($this->generation);
            $this->dune->advance($this->generation);
            if($deferred && !$this->dune->launchDeferred($this->generation)) $this->deadline=microtime(true)+12;
        }
        $s=$this->dune->status();
        if($this->watchPlayerClosed($s))return;
        $owns=$this->dune->owns($s,$this->caption);
        if(($this->pending || $this->stage==='between_tracks') && microtime(true)-$this->nativeLogAt>=3){
            $this->nativeLogAt=microtime(true);
            $fields=array('stage'=>$this->stage,'owned'=>$owns,'player_state'=>dub_get($s,'player_state',''),'playback_state'=>dub_get($s,'playback_state',''),'playback_position'=>(float)dub_get($s,'playback_position',0),'playback_duration'=>(float)dub_get($s,'playback_duration',0),'buffering'=>dub_get($s,'playback_is_buffering',''),'decoder'=>dub_get($s,'audio_track.0.codec',''));
            dub_debug('native_state',$fields);
        }
        if($owns && !$this->pending)$this->refreshRadioMetadata($s);
        if($owns && !$this->pending && $this->stage==='between_tracks' && !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) { $this->stage='playing'; $this->gapUntil=0; }
        if($owns && !$this->pending && $this->handoffResult!=='requested' && method_exists($this->dune,'confirmArtwork'))$this->dune->confirmArtwork($this->generation,$s);
        if($owns && !$this->pending && !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) { $this->lastOwnedAt=microtime(true); $this->lastOwnedPosition=(float)dub_get($s,'playback_position',0); $this->lastOwnedDuration=(float)dub_get($s,'playback_duration',0); }
        if(!$this->pending && $owns && in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) $owns=false;
        if($this->stage==='stopping') {
            if($this->dune->idle($s)) { $p=$this->retryPlayer; $this->retryPlayer=null; $this->beginTrack($p); }
            elseif(microtime(true)>$this->deadline) { $this->failure='DUNE_STOPPING'; $this->disconnect('player_failed'); }
            elseif(!$owns && dub_get($s,'playback_state')!=='deinitializing') $this->disconnect('ownership_lost');
            return;
        }
        if($this->pending) {
            // NEXT while paused can leave the native replacement paused too.
            // Resume only after its exact new URL is visible, never the old URL.
            if($owns && dub_get($this->state,'playing',false) && dub_get($s,'playback_state')==='paused' && microtime(true)>=$this->startupResumeAfter) {
                $this->startupResumeAfter=microtime(true)+1;
                $this->dune->speed($this->caption,256);$this->progressStart=null;
            }
            if(!$this->streamSeen) {
                $firstBytes=dub_read($this->tmp.'/stream-'.$this->generation.'.json');
                if(dub_get($firstBytes,'code')==='data' && (int)dub_get($firstBytes,'bytes',0)>0) {
                    $this->streamSeen=true;
                    if(!empty($this->dune->hifi)) $this->deadline=min($this->startupStartedAt+60,max($this->deadline,microtime(true)+15));
                }
            }
            $position=(float)dub_get($s,'playback_position',0);
            $ready=$owns && !in_array(dub_get($s,'playback_state'),array('initializing','deinitializing'),true) && dub_get($s,'playback_is_buffering','1')==='0' && dub_get($s,'is_video','0')==='0';
            // An unseeked new file cannot already be farther along than the
            // entire startup interval. Dune sometimes echoes the old position
            // (7/15 seconds in the device trace) after changing the URL.
            if($ready && ($this->startupMusic || $this->trackType==='FmRadio') && $this->handoffTarget===null && $position>max(5,microtime(true)-$this->startupStartedAt+1)) {
                $ready=false;
                if(!$this->startupPositionWait) {
                    $this->startupPositionWait=true;
                    dub_debug('startup_position_wait',array('playback_position'=>$position,'elapsed_ms'=>round((microtime(true)-$this->startupStartedAt)*1000)));
                }
            }
            if($this->handoffResult==='requested') {
                $elapsed=max(0,microtime(true)-$this->handoffAt);
                $version=(string)dub_get($s,'playback_position_version','');
                if($elapsed>20) {
                    $this->handoffResult='unconfirmed';$this->progressStart=null;
                    dub_debug('music_sync_settled',array('code'=>'seek_unconfirmed','playback_position'=>$position,'handoff_target'=>$this->handoffTarget));
                } else {
                    // A successful command reply is not a completed seek. Wait
                    // for fresh post-seek metadata, no buffering, and movement.
                    if(!$ready || ($this->handoffVersion!=='' && $version===$this->handoffVersion) ||
                       $position<$this->handoffTarget-0.5 || $position>$this->handoffTarget+$elapsed+3)$ready=false;
                    if($ready && $version!==$this->handoffProgressVersion) {
                        $this->handoffProgressVersion=$version;$this->progressStart=null;
                    }
                }
            }
            // The new URL can precede the native position reset. An old track's
            // position must not become an unreachable baseline for the new one.
            if(!$ready) $this->progressStart=null;
            elseif($this->progressStart===null || $position<$this->progressStart) $this->progressStart=$position;
            $advancing=$this->progressStart!==null && $position>$this->progressStart;
            if($ready && $advancing) {
                $p=dub_get($this->state,'playerState',array());
                $pos=(float)dub_get($p,'progress',0)+(dub_get($this->state,'playing',false)?max(0,microtime(true)-$this->stateTs):0);
                $stream=dub_read($this->tmp.'/stream-'.$this->generation.'.json');
                $this->initialHandoff=false;
                if($this->startupOffsetUsed){
                    $this->handoffResult=abs($position-$this->handoffTarget)<=max(4,microtime(true)-$this->startupStartedAt+2)?'startup_confirmed':'startup_offset_unverified';
                    dub_debug('handoff',array('phase'=>$this->handoffResult,'handoff_target'=>$this->handoffTarget,'playback_position'=>$position));
                }
                $this->audibleTrackId=$this->trackId;
                $this->nativeSeen=true;$this->pending=false;$this->gapUntil=0;$this->stage='playing';$this->lastOwnedAt=microtime(true);
                $this->lastOwnedPosition=$position;$this->lastOwnedDuration=(float)dub_get($s,'playback_duration',0);$this->failure='';$this->releaseRetired();
                $codec=strtoupper((string)dub_get($s,'audio_track.0.codec',''));
                $this->decoder=in_array($codec,array('FLAC','AAC','MP3','MPEG','PCM','OPUS','HE-AAC'),true)?$codec:'';
                $this->playing=(bool)dub_get($this->state,'playing',false);
                if(!$this->playing)$this->dune->speed($this->caption,0);
                $this->voiceVolume();$this->logCode('player_started');
                if(method_exists($this->dune,'confirmArtwork'))$this->dune->confirmArtwork($this->generation,$s);
                return;
            }
            if(!$owns && !$this->dune->idle($s) && !$this->dune->owns($s,$this->previousCaption)) {
                $opening=(method_exists($this->dune,'startupPending') && $this->dune->startupPending($s,$this->generation)) || $this->gapAllowed($s);
                if(!$opening) { $this->disconnect('ownership_lost'); return; }
            }
            if(microtime(true)>$this->deadline) {
                $trace=dub_read($this->tmp.'/stream-'.$this->generation.'.json');
                if(!$trace)$trace=dub_read($this->tmp.'/stream-probe-'.$this->generation.'.json');
                $used=(string)@file_get_contents($this->tmp.'/active.used');
                if($used!==$this->generation && !$owns) $this->failure='DUNE_LAUNCH_NOT_RECEIVED';
                elseif(!$trace) $this->failure='STREAM_NOT_REQUESTED';
                elseif((int)dub_get($trace,'http',0)>=400) $this->failure='STREAM_HTTP_'.(int)$trace['http'];
                elseif(dub_get($trace,'code')==='network') $this->failure='STREAM_NETWORK';
                else $this->failure='DUNE_DECODER_TIMEOUT';
                if($this->failure==='DUNE_LAUNCH_NOT_RECEIVED') { $this->disconnect('player_failed'); return; }
                if(!$owns && !$this->dune->idle($s)) { $this->disconnect('player_failed'); return; }
                if($owns) $this->dune->stop($this->caption);
                $this->dune->invalidate(); $this->dune->revoke($this->generation); $this->pending=false;
                if(method_exists($this->dune,'endQueue')) $this->dune->endQueue();
                $p=dub_get($this->state,'playerState',array());
                if(dub_get($p,'type')==='Track' && ++$this->attempt<count($this->candidates)) {
                    $after=$this->dune->status();
                    if($this->dune->idle($after)) $this->beginTrack($p);
                    else { $this->stage='stopping'; $this->retryPlayer=$p; $this->deadline=microtime(true)+8; }
                }
                else $this->disconnect('player_failed');
            }
        } elseif($this->caption!=='' && !$owns) {
            if($this->gapAllowed($s)) {
                if(!$this->gapUntil) $this->gapUntil=microtime(true)+($this->trackType==='FmRadio'?15:(!empty($this->dune->hifi)?120:25));
                if(microtime(true)>$this->gapUntil) { $this->failure='DUNE_NEXT_TRACK_TIMEOUT'; $this->disconnect('player_failed'); }
                else $this->stage='between_tracks';
                $this->voiceVolume();
            } else $this->disconnect('ownership_lost');
        }
    }
}
