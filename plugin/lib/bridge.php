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
        $lease=array('url'=>$info['url'],'codec'=>$info['codec'],'expires'=>time()+21600,'title'=>$caption,'duration'=>(int)dub_get($info,'duration',-1));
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
            if($previous!=='' && !$this->idleForLaunch($current) && !$this->owns($current,$previous) && !(dub_get($current,'playback_url','')==='' && dub_get($current,'is_video','0')!=='1' && dub_get($current,'playback_state')==='deinitializing')) throw new Exception('ownership_lost');
            $r=array('generation'=>$generation,'url'=>$url,'caption'=>$caption,'expires'=>time()+12,'previous'=>$previous);
            if(dub_get($current,'playback_state')==='deinitializing') $this->deferredLaunch=$r;
            else $this->launchDirect($r);
            return $generation;
        }
        if($previous==='' && !$this->idleForLaunch($current)) throw new Exception('ownership_lost');
        if($previous!=='' && !$this->owns($current,$previous) && !$this->idleForLaunch($current) && !$this->queuePending($current) && !$this->startupPending($current,$generation) && !( !empty($this->queue['launched']) && dub_get($current,'playback_url','')==='' && dub_get($current,'is_video','0')!=='1' && dub_get($current,'playback_state')==='deinitializing')) throw new Exception('ownership_lost');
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
                $this->command('start_playlist_playback',array('media_url'=>$playlist.'|||dune_params|||show_in_recent:0',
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
                'kind'=>'playlist','caption'=>$caption,'expires'=>time()+($this->hifi?45:12)));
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
        if(!$this->hifi || !$this->queue) return;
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
    public $nativeSeen=false,$playerExitAt=0,$nativePlaylistVersion='',$nativeDiagAt=0,$nativeDiagSignature='';
    public $handoffPhase='',$handoffTries=0,$handoffStarted=0,$muteDeadline=0;
    public $transitionMode='initial',$sourceTiming=array(),$lastVoiceActivity=0;
    public $tailWaiting=false,$tailDeadline=0,$tailCheckAt=0;
    public $startupMusic=false,$startupPositionWait=false;
    public $radioStation='',$radioMetadataHash='';
    public $initialHandoff=true,$trackType='',$switchUntil=0,$switchStopAt=0;
    public $radioWaitId='',$radioWaitUntil=0,$radioRetryAt=0;
    public $switchPreviousCaption='',$switchSourceUntil=0;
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
        if(in_array($code,array('player_starting','player_started','player_failed','ownership_lost','station_lost','player_closed'),true))
            dub_write($this->tmp.'/last-playback.json',array('code'=>$code,'failure'=>$this->failure,'format'=>$this->format,'decoder'=>$this->decoder,'handoff_target'=>$this->handoffTarget,'handoff_result'=>$this->handoffResult,'updated'=>time()));
    }
    function volume($v) {
        if($this->lastVolumeSent!==null && abs($v-$this->lastVolumeSent)<0.001 && microtime(true)-$this->lastVolumeAt<2) return;
        $send=$this->send; $send(array('command'=>'setVolume','volume'=>round($v,1)));
        $this->lastVolumeSent=$v; $this->lastVolumeAt=microtime(true);
    }
    function connect() {
        if($this->enabled) return; // Does not overwrite volume or reopen a playing track.
        if($this->restoring) return;
        if(!$this->state || microtime(true)-$this->stateTs>8) throw new Exception('station_unavailable');
        $s=$this->dune->status();
        $idle=method_exists($this->dune,'idleForLaunch')?$this->dune->idleForLaunch($s):$this->dune->idle($s);
        if(!$idle) {
            if(dub_get($s,'playback_state')==='deinitializing') { $this->failure='DUNE_STOPPING'; $this->stage='failed'; }
            $this->logCode('player_busy'); return;
        }
        $this->initialHandoff=true; $this->handoffPhase='';$this->handoffTries=0;$this->handoffStarted=0;$this->muteDeadline=0; $this->trackType=''; $this->switchUntil=0;
        $this->nativeSeen=false;$this->playerExitAt=0;$this->nativePlaylistVersion='';
        $this->sourceTiming=array();$this->transitionMode='initial';$this->lastVoiceActivity=0;
        $this->enabled=true; $this->savedVolume=isset($this->state['volume'])?(float)$this->state['volume']:null;
        if(method_exists($this->dune,'musicCandidates')) $this->candidates=$this->dune->musicCandidates();
        if(method_exists($this->dune,'selectSession')) $this->dune->selectSession(dub_get(dub_get($this->state,'playerState',array()),'type'));
        $this->trackId=null; $this->playing=null; $this->attempt=0; $this->failure=''; $this->stage='waiting'; $this->logCode('bridge_waiting');
        // Preserve the timestamp of this snapshot. Replaying a cached frame as
        // a new update loses its age and makes the initial seek lag the Station.
        $this->voiceVolume();
        $p=dub_get($this->state,'playerState',array());
        if($p && dub_get($this->state,'playing',false))$this->beginTrack($p);
    }
    function releaseRetired() {
        foreach($this->retiredGenerations as $generation) $this->dune->revoke($generation);
        $this->retiredGenerations=array();
        if(method_exists($this->dune,'cleanupQueues')) $this->dune->cleanupQueues();
    }
    function disconnect($code='bridge_disconnected') {
        $this->nativeSeen=false;$this->playerExitAt=0;$this->nativePlaylistVersion='';
        $this->radioWaitId='';$this->radioWaitUntil=0;$this->radioRetryAt=0;$this->switchStopAt=0;
        $this->switchPreviousCaption='';$this->switchSourceUntil=0;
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
        $this->state['_extra']=dub_get($message,'extra',dub_get($old,'_extra',array()));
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
        if($this->savedVolume===null && isset($this->state['volume'])) $this->savedVolume=(float)$this->state['volume'];
        $p=dub_get($this->state,'playerState'); $isPlaying=(bool)dub_get($this->state,'playing',false);
        if(in_array(dub_get($this->state,'aliceState'),array('LISTENING','SPEAKING','BUSY'),true))$this->lastVoiceActivity=microtime(true);
        if((string)dub_get($p,'id','')===$this->trackId)$this->rememberSource($p);
        if(!$p) { if($this->caption!=='' && !$this->pending && $this->playing!==false && $this->canControl()) { $this->dune->speed($this->caption,0); $this->playing=false; } $this->voiceVolume(); return; }
        if($this->stage==='switching') { $this->voiceVolume(); return; }
        $id=(string)dub_get($p,'id','');
        if($isPlaying && ($id!==$this->trackId || dub_get($p,'type','')!==$this->trackType)) {
            $this->transitionMode=$this->transitionFor($p);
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
        if(!$this->dune->idle($s) && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) { $this->disconnect('ownership_lost'); return; }
        $this->cancelLoading(); $this->dune->invalidate();
        // Preserve enabled state and the original Station volume across a
        // music/radio engine change. Never connect again with a zero volume.
        $this->nativeSeen=false;$this->playerExitAt=0;$this->nativePlaylistVersion='';
        $this->stage='switching'; $this->pending=false; $this->switchUntil=microtime(true)+12;$this->switchStopAt=microtime(true)+1;
        $this->dune->stop($this->caption);
        $this->dune->releasePendingSlots();
    }
    function checkSwitch() {
        if($this->stage!=='switching') return false;
        $s=$this->dune->status();
        if($this->dune->idleForLaunch($s)) {
            // The GUI can report the old radio URL again after the STOP/idle
            // snapshot, even while the new Hi-Fi decoder is already opening.
            $this->switchPreviousCaption=$this->caption;$this->switchSourceUntil=microtime(true)+45;
            $this->dune->revoke($this->generation); $this->releaseRetired(); $this->dune->endQueue();
            $this->caption=''; $this->previousCaption=$this->switchPreviousCaption; $this->generation=''; $this->trackId=null; $this->trackType='';
            $this->gapUntil=0; $this->lastOwnedAt=0; $this->switchUntil=0; $this->attempt=0; $this->stage='waiting';
            $p=dub_get($this->state,'playerState',array()); $this->dune->selectSession(dub_get($p,'type'));
            $this->initialHandoff=dub_get($p,'type')==='Track';$this->handoffPhase='';$this->handoffStarted=0;$this->muteDeadline=0;
            $this->transitionMode='initial';$this->sourceTiming=array();
            $this->voiceVolume();
            if($p && dub_get($this->state,'playing',false)) $this->beginTrack($p);
        } elseif(microtime(true)>$this->switchUntil) { $this->failure='DUNE_SWITCH_TIMEOUT'; $this->disconnect('player_failed'); }
        elseif(!$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s)) $this->disconnect('ownership_lost');
        elseif($this->dune->owns($s,$this->caption) && dub_get($s,'playback_state')!=='deinitializing' && microtime(true)>=$this->switchStopAt) {
            // STOP may have been requested while the old URL was still blank.
            // Recheck exact ownership when the native decoder finally appears.
            $this->switchStopAt=microtime(true)+1;$this->dune->stop($this->caption);
        } else $this->dune->stopEndingQueue($s);
        return true;
    }
    function beginTrack($p) {
        $s=$this->dune->status();
        if($this->watchPlayerClosed($s))return;
        // A second source change may arrive before the first replacement has
        // published its URL. Keep the exact still-visible bridge handle for
        // the engine-switch ownership check as well as ordinary track changes.
        if($this->pending && !$this->dune->owns($s,$this->caption) && $this->dune->owns($s,$this->previousCaption))$this->caption=$this->previousCaption;
        if(!empty($this->dune->hifiAvailable) && $this->caption!=='' && $this->dune->hifi!==(dub_get($p,'type')!=='FmRadio')) { $this->switchSession($p,$s); return; }
        if(dub_get($p,'type')!=='FmRadio'){$this->radioWaitId='';$this->radioWaitUntil=0;}
        if(dub_get($p,'type')==='FmRadio')$this->candidates=array('mp3'); // Preserve the stable radio retry policy.
        elseif($this->attempt===0 && ($this->caption==='' || $this->trackType==='FmRadio') && method_exists($this->dune,'musicCandidates'))$this->candidates=$this->dune->musicCandidates();
        if($this->initialHandoff && $this->caption==='' && !$this->initialMuted()){$this->voiceVolume();$this->stage='muting';return;}
        $this->cancelLoading();
        if($this->caption==='' && method_exists($this->dune,'selectSession') && !$this->dune->queue) $this->dune->selectSession(dub_get($p,'type'));
        $s=$this->dune->status();
        if(dub_get($s,'playback_state')==='deinitializing' && !$this->gapAllowed($s)) { $this->failure='DUNE_STOPPING'; $this->disconnect('player_failed'); return; }
        if($this->pending && !$this->dune->owns($s,$this->caption) && $this->dune->owns($s,$this->previousCaption)) $this->caption=$this->previousCaption;
        $idle=$this->dune->idle($s) || ($this->caption==='' && method_exists($this->dune,'idleForLaunch') && $this->dune->idleForLaunch($s));
        if(!$idle && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s) && !$this->switchEcho($s)) { $this->disconnect('ownership_lost'); return; }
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
            if(dub_get($p,'type')==='FmRadio' && $e->getMessage()==='radio_state') {
                if($this->radioWaitId!==$this->trackId || !$this->radioWaitUntil){
                    $this->radioWaitId=$this->trackId;$this->radioWaitUntil=microtime(true)+12;
                    dub_debug('handoff',array('phase'=>'radio_source_waiting'));
                }
                if(microtime(true)>$this->radioWaitUntil){$this->failure='RADIO_SOURCE_TIMEOUT';$this->disconnect('player_failed');return;}
                $this->stage='radio_waiting';$this->radioRetryAt=microtime(true)+0.75;return;
            }
            $this->failure=dub_playback_failure($e,'MUSIC');
            if(dub_get($p,'type')==='Track' && ++$this->attempt<count($this->candidates)) { $this->beginTrack($p); return; }
            $this->disconnect('player_failed'); return;
        }
        $this->radioWaitId='';$this->radioWaitUntil=0;$this->radioRetryAt=0;$this->failure='';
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
        $this->handoffPhase='';$this->handoffStarted=0;$this->handoffTries=0;
        $this->handoffVersion='';$this->handoffProgressVersion='';
        $this->startupMusic=!empty($info['music_stream']);$this->startupPositionWait=false;
        $this->cachedSeekable=!empty($info['music_stream']) || (!empty($info['file']) && dub_audio_cache_path($this->tmp,$info['file'])!=='');
        $this->previousCaption=$this->caption!==''?$this->caption:$this->switchPreviousCaption;
        if($this->generation!=='') $this->retiredGenerations[]=$this->generation;
        $this->generation=method_exists($this->dune,'reserve')?$this->dune->reserve($info):dub_random(); $this->gapUntil=0; $this->format=$info['codec']; $this->pending=true; $this->playing=true; $this->progressStart=null;
        $this->startupStartedAt=microtime(true); $this->streamSeen=false;$this->startupResumeAfter=0;
        $this->deadline=$this->startupStartedAt+(!empty($this->dune->hifi)?45:12); $this->stage='launching';
        if($this->initialHandoff && $this->trackType==='Track' && method_exists($this->dune,'supportsStartupPosition') && $this->dune->supportsStartupPosition()) {
            $live=dub_get($this->state,'playerState',$p);
            $position=max(0,(float)dub_get($live,'progress',0)+max(0,microtime(true)-$this->stateTs));
            $duration=(float)dub_get($live,'duration',0);
            if($duration>0)$position=min($position,max(0,$duration-1));
            $info['initial_position']=(int)$position;
            $this->handoffTarget=(int)$position;$this->handoffPhase='startup';$this->handoffResult='startup_requested';
        }
        try { $this->caption=$this->dune->start($info,dub_media_title($p),$this->generation,$this->previousCaption); }
        catch(Exception $e) { $this->failure=dub_playback_failure($e,'DUNE'); $this->disconnect('player_failed'); return; }
        $this->startupStartedAt=microtime(true);
        $this->deadline=$this->startupStartedAt+(!empty($this->dune->hifi)?45:(method_exists($this->dune,'launchDeferred') && $this->dune->launchDeferred($this->generation)?20:12));
        $this->logCode('player_starting');
    }
    function cancelLoading() {
        if($this->loadingJob!=='' && $this->dune->audioJobs) $this->dune->audioJobs->cancel($this->loadingJob);
        $this->loadingJob=''; $this->loadingInfo=null; $this->loadingPlayer=null; $this->loadingAt=0;
        $this->tailWaiting=false;$this->tailDeadline=0;$this->tailCheckAt=0;
    }
    function checkLoading() {
        if($this->loadingJob==='') return false;
        $p=dub_get($this->state,'playerState',array()); $s=$this->dune->status();
        if((string)dub_get($p,'id','')!==(string)dub_get($this->loadingPlayer,'id','')) { $this->cancelLoading(); $this->trackId=null; return true; }
        $idle=$this->dune->idle($s) || ($this->caption==='' && method_exists($this->dune,'idleForLaunch') && $this->dune->idleForLaunch($s));
        if(!$idle && !$this->dune->owns($s,$this->caption) && !$this->gapAllowed($s) && !$this->switchEcho($s)) { $this->disconnect('ownership_lost'); return true; }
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
            $player=$this->loadingPlayer; $this->cancelLoading();
            if(++$this->attempt<count($this->candidates)) $this->beginTrack($player);
            else { $this->failure='AUDIO_PREPARE_FAILED'; $this->disconnect('player_failed'); }
            return true;
        }
        if(!dub_get($this->state,'playing',false)) return true;
        if($this->initialHandoff && !$this->initialMuted()){$this->voiceVolume();return true;}
        if($this->transitionMode==='natural_end' && $this->caption!=='' && $this->dune->owns($s,$this->caption) &&
           !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true)) {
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
        $info=array_merge($this->loadingInfo,$r); $player=$this->loadingPlayer;
        $this->dune->audioJobs->take($this->loadingJob); $this->loadingJob=''; $this->loadingInfo=null; $this->loadingPlayer=null;$this->tailWaiting=false;$this->tailDeadline=0;$this->tailCheckAt=0;
        try { $this->startPreparedTrack($player,$info); }
        catch(Exception $e) { $file=dub_audio_cache_path($this->tmp,dub_get($info,'file','')); if($file!=='') @unlink($file); throw $e; }
        return true;
    }
    function voiceVolume() {
        if(!$this->enabled || $this->savedVolume===null) return;
        if($this->initialHandoff && ($this->caption!=='' || $this->loadingJob!=='' || dub_get($this->state,'playing',false))){
            if(!$this->muted || !isset($this->state['volume']) || (float)$this->state['volume']>0.01){
                dub_write($this->data.'/restore.json',array('device_id'=>$this->deviceId,'volume'=>$this->savedVolume),true);
                if(!$this->muteDeadline)$this->muteDeadline=microtime(true)+15;
                $this->volume(0.0);$this->muted=true;$this->muteArmed=true;
            }return;
        }
        if($this->caption==='')return;
        $alice=dub_get($this->state,'aliceState','UNKNOWN');
        $wantMute=($alice==='IDLE');
        if($wantMute && ($this->muteArmed || (!$this->pending && $this->stage==='playing')) && (!$this->muted || (float)dub_get($this->state,'volume',0)>0.01)) {
            // Journal BEFORE muting so a crash can restore the actual original value.
            dub_write($this->data.'/restore.json',array('device_id'=>$this->deviceId,'volume'=>$this->savedVolume),true);
            $this->volume(0.0); $this->muted=true; $this->muteArmed=true;
        } elseif(in_array($alice,array('SPEAKING','LISTENING','BUSY'),true) && $this->muted) { $this->volume($this->savedVolume); $this->muted=false; }
    }
    function voiceDuringWait($message) {
        // No player/HTTP commands: cURL progress callback may only update memory
        // and send an existing local WebSocket volume command.
        if(!isset($message['state']))return;
        $extra=dub_get($message,'extra',dub_get($this->state,'_extra',array()));
        $this->state=$message['state'];$this->state['_extra']=$extra;$this->stateTs=microtime(true);
        $this->voiceVolume();
    }
    function initialMuted() {
        return $this->savedVolume!==null && $this->muted && isset($this->state['volume']) && (float)$this->state['volume']<=0.01;
    }
    function observeNative($s) {
        $owns=$this->caption!=='' && $this->dune->owns($s,$this->caption);
        $version=(string)dub_get($s,'playlist_version','');
        if($owns && preg_match('/^[1-9][0-9]*$/D',$version))$this->nativePlaylistVersion=$version;
        // This is also the acknowledgement for an initial launch whose HTTP
        // reply timed out. Only an exact new bridge URL can establish it.
        if($owns && $this->pending && $this->caption===$this->generation &&
           (string)@file_get_contents($this->tmp.'/active.used')!==$this->generation)dub_write($this->tmp.'/active.used',$this->generation);
        $state=array('player_state'=>dub_get($s,'player_state',''),'playback_state'=>dub_get($s,'playback_state',''),
            'decoder'=>strtoupper((string)dub_get($s,'audio_track.0.codec','')),'owned'=>(bool)$owns,'previous_owned'=>$this->previousCaption!=='' && $this->dune->owns($s,$this->previousCaption),
            'has_url'=>dub_get($s,'playback_url','')!=='','buffering'=>(int)dub_get($s,'playback_is_buffering',-1));
        $signature=json_encode($state);$now=microtime(true);
        if($signature!==$this->nativeDiagSignature || (($this->pending || $this->loadingJob!=='') && $now-$this->nativeDiagAt>=10)) {
            $state['native_position']=(float)dub_get($s,'playback_position',0);$state['duration']=(float)dub_get($s,'playback_duration',0);
            $state['speed']=(int)dub_get($s,'playback_speed',0);$state['playlist_index']=(int)dub_get($s,'playlist_index',-1);
            dub_debug('native_state',$state);$this->nativeDiagAt=$now;$this->nativeDiagSignature=$signature;
        }
    }
    function resumePendingQueue($s) {
        if(!$this->pending || !dub_get($this->state,'playing',false) || microtime(true)<$this->startupResumeAfter)return false;
        if(empty($this->dune->nativeQueue) || empty($this->dune->queue) || $this->nativePlaylistVersion==='')return false;
        if(dub_get($s,'android_app_active','0')==='1' || dub_get($s,'is_video','0')==='1')return false;
        if(!in_array(dub_get($s,'player_state'),array('file_playback','osd_screen'),true))return false;
        if((string)dub_get($s,'playlist_version','')!==$this->nativePlaylistVersion ||
           (int)dub_get($s,'playlist_index',-1)!==$this->dune->queueIndex)return false;
        if(!in_array(dub_get($s,'playback_state'),array('paused','initializing'),true) || (int)dub_get($s,'playback_speed',256)!==0)return false;
        if(dub_get($s,'playback_url','')!=='' && !$this->dune->owns($s,$this->caption))return false;
        $this->startupResumeAfter=microtime(true)+1;
        $this->dune->command('set_playback_state',array('speed'=>256));
        dub_debug('handoff',array('phase'=>'resume_owned_queue'));return true;
    }
    function watchPlayerClosed($s=null) {
        if(!$this->enabled || in_array($this->stage,array('switching','stopping'),true))return false;
        if($s===null)$s=$this->dune->status();
        $this->observeNative($s);
        // A new engine is armed only after confirmed playback. A launch ACK or
        // a transient new URL is not evidence that its GUI has finished opening.
        if($this->caption!=='' && !$this->pending && $this->dune->owns($s,$this->caption))$this->nativeSeen=true;
        if(!$this->nativeSeen)return false; // Initial preparation is still allowed in navigator.
        $closed=method_exists($this->dune,'idleForLaunch')?$this->dune->idleForLaunch($s):$this->dune->idle($s);
        if(!$closed){$this->playerExitAt=0;return false;}
        if(!$this->playerExitAt)$this->playerExitAt=microtime(true);
        // Two status intervals distinguish a real close from a brief native
        // transition. Paused playback and an initializing next slot stay open.
        if(microtime(true)-$this->playerExitAt>=1.5)$this->disconnect('player_closed');
        return true;
    }
    function syncFirstTrack($s,$ready) {
        if(!$this->initialHandoff || $this->trackType!=='Track')return false;
        $now=microtime(true);$p=dub_get($this->state,'playerState',array());
        if(!$this->handoffStarted)$this->handoffStarted=$now;
        // Use the existing bounded decoder deadline, including its first-data
        // allowance. A second 35-second timer used to abort a valid cold start.
        if(!$this->dune->owns($s,$this->caption))return false;
        if($now>min($this->deadline,$this->startupStartedAt+60)){$this->failure='DUNE_SYNC_TIMEOUT';$this->handoffResult='failed';$this->disconnect('player_failed');return true;}
        if(!$this->initialMuted()){$this->voiceVolume();return true;}
        if((string)dub_get($p,'id','')!==$this->trackId || dub_get($p,'type')!=='Track' || !dub_get($this->state,'playing',false))return true;
        if($this->handoffPhase!=='startup'){$this->failure='DUNE_START_POSITION_UNAVAILABLE';$this->disconnect('player_failed');return true;}
        $position=(float)dub_get($s,'playback_position',0);$age=max(0,$now-$this->startupStartedAt);
        if(!$ready || dub_get($s,'playback_state')!=='playing')return true;
        if($position<$this->handoffTarget-2.5 || $position>$this->handoffTarget+$age+3){$this->progressStart=null;return true;}
        if($this->progressStart===null || $position<$this->progressStart){$this->progressStart=$position;return true;}
        if($position<=$this->progressStart)return true;
        $this->initialHandoff=false;$this->handoffPhase='done';$this->handoffResult='startup_confirmed';
        dub_debug('handoff',array('phase'=>'startup_confirmed','handoff_target'=>$this->handoffTarget,'native_position'=>$position));
        return false;
    }
    function canControl() {
        $s=$this->dune->status();
        return $this->dune->owns($s,$this->caption) && !in_array(dub_get($s,'playback_state'),array('deinitializing','stopped'),true);
    }
    function switchEcho($s) {
        return $this->switchPreviousCaption!=='' && microtime(true)<$this->switchSourceUntil &&
            dub_get($s,'android_app_active','0')!=='1' && dub_get($s,'is_video','0')!=='1' &&
            $this->dune->owns($s,$this->switchPreviousCaption);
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
        if(microtime(true)-$this->lastCheck<0.75) return; $this->lastCheck=microtime(true);
        if($this->watchPlayerClosed())return;
        $this->voiceVolume();
        if($this->stage==='muting' && $this->muteDeadline>0 && microtime(true)>$this->muteDeadline){$this->failure='STATION_MUTE_TIMEOUT';$this->disconnect('player_failed');return;}
        if($this->trackId===null && $this->loadingJob==='' && !$this->pending && $this->stage!=='switching'){
            $p=dub_get($this->state,'playerState',array());if($p && dub_get($this->state,'playing',false))$this->beginTrack($p);return;
        }
        if($this->pending && method_exists($this->dune,'extendArtworkOpening'))$this->dune->extendArtworkOpening($this->generation,$this->deadline);
        if($this->checkSwitch()) return;
        if($this->stage==='radio_waiting') {
            if(microtime(true)>$this->radioWaitUntil){$this->failure='RADIO_SOURCE_TIMEOUT';$this->disconnect('player_failed');return;}
            $p=dub_get($this->state,'playerState',array());
            if($p && dub_get($this->state,'playing',false) && microtime(true)>=$this->radioRetryAt)$this->beginTrack($p);
            return;
        }
        if($this->checkLoading()) return;
        if($this->pending && method_exists($this->dune,'advance')) {
            $deferred=method_exists($this->dune,'launchDeferred') && $this->dune->launchDeferred($this->generation);
            $this->dune->advance($this->generation);
            if($deferred && !$this->dune->launchDeferred($this->generation)) $this->deadline=microtime(true)+12;
        }
        $s=$this->dune->status(); $owns=$this->dune->owns($s,$this->caption);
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
            if($this->resumePendingQueue($s))return;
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
            if($this->syncFirstTrack($s,$ready))return;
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
                $this->switchPreviousCaption='';$this->switchSourceUntil=0;
                $this->pending=false;$this->gapUntil=0;$this->stage='playing';$this->lastOwnedAt=microtime(true);
                $this->lastOwnedPosition=$position;$this->lastOwnedDuration=(float)dub_get($s,'playback_duration',0);$this->failure='';$this->releaseRetired();
                $codec=strtoupper((string)dub_get($s,'audio_track.0.codec',''));
                $this->decoder=in_array($codec,array('FLAC','AAC','MP3','MPEG','PCM','OPUS','HE-AAC'),true)?$codec:'';
                $this->playing=(bool)dub_get($this->state,'playing',false);
                if(!$this->playing)$this->dune->speed($this->caption,0);
                if(method_exists($this->dune,'confirmArtwork'))$this->dune->confirmArtwork($this->generation,$s);
                $this->logCode('player_started');$this->voiceVolume();return;
            }
            if(!$owns && !$this->dune->idle($s) && !$this->dune->owns($s,$this->previousCaption)) {
                $opening=(method_exists($this->dune,'startupPending') && $this->dune->startupPending($s,$this->generation)) || $this->gapAllowed($s);
                if(!$opening) { $this->disconnect('ownership_lost'); return; }
            }
            if(microtime(true)>$this->deadline) {
                $trace=dub_read($this->tmp.'/stream-'.$this->generation.'.json');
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
