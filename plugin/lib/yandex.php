<?php
/* Protocol adaptation from AlexxIT/YandexStation (MIT), commit in SOURCES.md. */
class DubHttpException extends Exception {
    public $status,$curlCode;
    function __construct($status,$curlCode) { parent::__construct('http_failed'); $this->status=(int)$status; $this->curlCode=(int)$curlCode; }
}
class DubHttp {
    public static $pump = null;
    public static $cancel = false;
    public $cookie, $ca, $lastHeaders = array(), $lastStatus = 0, $lastUrl='', $lastRequest=0, $maxResponse=0;
    function __construct($cookie,$ca) { $this->cookie=$cookie; $this->ca=$ca; }
    function request($method,$url,$data=null,$headers=array(),$json=false,$redirect=true) {
        if(self::$cancel) throw new Exception('service_stopping');
        if(preg_match('~^https://[^/]*yandex\.(ru|net)/~',$url)) {
            $delay=$this->lastRequest+0.2-microtime(true); if($delay>0) usleep((int)($delay*1000000));
            $this->lastRequest=microtime(true);
        }
        // curl_init(url) avoids the Dune CURLOPT_URL rewrite/debug path.
        $c=curl_init($url); $this->lastHeaders=array(); $owner=$this;
        curl_setopt($c,CURLOPT_RETURNTRANSFER,true);
        $limited=$this->maxResponse>0;$limit=(int)$this->maxResponse;$bounded='';$overflow=false;
        if($limited) curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$chunk) use (&$bounded,&$overflow,$limit) {
            if(strlen($chunk)>$limit-strlen($bounded)) { $overflow=true;return 0; }
            $bounded.=$chunk;return strlen($chunk);
        });
        curl_setopt($c,CURLOPT_CONNECTTIMEOUT,4); curl_setopt($c,CURLOPT_TIMEOUT,6);
        curl_setopt($c,CURLOPT_FOLLOWLOCATION,$redirect); curl_setopt($c,CURLOPT_MAXREDIRS,3);
        curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true); curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2);
        curl_setopt($c,CURLOPT_CAINFO,$this->ca); curl_setopt($c,CURLOPT_VERBOSE,false);
        if(defined('CURLOPT_PROGRESSFUNCTION')) {
            curl_setopt($c,CURLOPT_NOPROGRESS,false);
            curl_setopt($c,CURLOPT_PROGRESSFUNCTION,function() { if(DubHttp::$pump) { $pump=DubHttp::$pump; $pump(); } return DubHttp::$cancel?1:0; });
        }
        curl_setopt($c,CURLOPT_COOKIEFILE,$this->cookie); curl_setopt($c,CURLOPT_COOKIEJAR,$this->cookie);
        curl_setopt($c,CURLOPT_USERAGENT,'DuneYandexBridge/0.1');
        curl_setopt($c,CURLOPT_HEADERFUNCTION,function($c,$line) use ($owner) {
            $p=strpos($line,':'); if($p!==false) $owner->lastHeaders[strtolower(trim(substr($line,0,$p)))]=trim(substr($line,$p+1));
            return strlen($line);
        });
        if($method!=='GET') {
            curl_setopt($c,CURLOPT_CUSTOMREQUEST,$method);
            if($data!==null) {
                $body=$json?json_encode($data):http_build_query($data,'','&');
                curl_setopt($c,CURLOPT_POSTFIELDS,$body);
                $headers[]=$json?'Content-Type: application/json':'Content-Type: application/x-www-form-urlencoded';
            }
        }
        curl_setopt($c,CURLOPT_HTTPHEADER,$headers);
        $debugStart=microtime(true);
        $s=curl_exec($c); $this->lastStatus=curl_getinfo($c,CURLINFO_HTTP_CODE); $this->lastUrl=curl_getinfo($c,CURLINFO_EFFECTIVE_URL);
        $errno=curl_errno($c); $bad=($s===false || $this->lastStatus<200 || $this->lastStatus>=400);
        dub_debug('http_result',array('method'=>$method,'host'=>(string)parse_url($url,PHP_URL_HOST),'http_status'=>$this->lastStatus,'curl_code'=>$errno,'bytes'=>is_string($s)?strlen($s):0,'elapsed_ms'=>round((microtime(true)-$debugStart)*1000)));
        curl_close($c); unset($c); @chmod($this->cookie,0600);
        if($overflow) throw new Exception('response_limit');
        if($bad) throw new DubHttpException($this->lastStatus,$errno);
        if($limited) $s=$bounded;
        return $s;
    }
    function json($method,$url,$data=null,$headers=array(),$json=false) {
        $reply=dub_json($this->request($method,$url,$data,$headers,$json));
        if(dub_get($reply,'status')==='error') {
            $code=dub_get($reply,'code','UNKNOWN');
            if(!is_string($code) || !preg_match('/^[A-Za-z0-9_]{1,80}$/D',$code))$code='UNKNOWN';
            dub_debug('api_error',array('method'=>$method,'host'=>(string)parse_url($url,PHP_URL_HOST),'code'=>$code,'http_status'=>$this->lastStatus));
        }
        return $reply;
    }
}
class DubYandex {
    public $http,$auth,$data,$root,$csrf=null,$loginPhase='starting',$onLoginStage=null;
    public $scenarioDiagnostic=array('code'=>'SCENARIO_WAITING');
    function __construct($data,$root) {
        $this->data=$data; $this->root=$root;
        $this->auth=dub_read($data.'/auth.json');
        $this->http=new DubHttp($data.'/cookies.txt',$root.'/certs/cacert.pem');
    }
    function save() { dub_write($this->data.'/auth.json',$this->auth,true); }
    function loginStage($phase) { $this->loginPhase=$phase; if($this->onLoginStage) { $f=$this->onLoginStage; $f($phase); } }
    function qrStart($tmp) {
        $this->loginStage('page');
        $s=$this->http->request('GET','https://passport.yandex.ru/pwl-yandex');
        if(!preg_match('/__CSRF__\s*=\s*["\']([^"\']+)/',$s,$m)) throw new Exception('QR_PAGE_CHANGED');
        $headers=array('X-CSRF-Token: '.$m[1]);
        $this->loginStage('submit');
        $auth=$this->http->json('POST','https://passport.yandex.ru/pwl-yandex/api/passport/auth/password/submit',array('retpath'=>'https://passport.yandex.ru/'),$headers,true);
        if(empty($auth['track_id']) || !is_string($auth['track_id'])) throw new Exception('QR_TRACK_MISSING');
        $this->loginStage('code');
        $r=$this->http->json('POST','https://passport.yandex.ru/pwl-yandex/api/passport/auth/magic/code',array('location_id'=>'0','magic_track_id'=>$auth['track_id'],'track_id'=>''),$headers);
        if(empty($r['link']) || !is_string($r['link'])) throw new Exception('QR_LINK_MISSING');
        if(parse_url($r['link'],PHP_URL_SCHEME)!=='https') throw new Exception('QR_LINK_INVALID');
        dub_write($this->data.'/qr-auth.json',array('auth'=>$auth,'csrf'=>$m[1],'expires'=>time()+180));
        $this->loginStage('image');
        dub_qr_png($r['link'],$tmp.'/qr.png',$this->root.'/vendor/qrcode.php');
    }
    function qrPoll() {
        $q=dub_read($this->data.'/qr-auth.json');
        if(!isset($q['auth']) || $q['expires']<time()) throw new Exception('qr_expired');
        $h=array('X-CSRF-Token: '.$q['csrf']);
        $this->loginPhase='confirm';
        $r=$this->http->json('POST','https://passport.yandex.ru/pwl-yandex/api/passport/auth/magic/code/status',$q['auth'],$h,true);
        if(dub_get($r,'state')!=='otp_auth_finished') return false;
        $this->loginPhase='session';
        $this->http->request('POST','https://passport.yandex.ru/pwl-yandex/api/passport/sessions/get_session',array('track_id'=>$r['trackId']),$h);
        $cookies=$this->passportCookies();
        $r=$this->http->json('POST','https://mobileproxy.passport.yandex.net/1/bundle/oauth/token_by_sessionid',array('client_id'=>'c0ebe342af7d48fbbbfcf2d2eedb8f9e','client_secret'=>'ad0a908f0aa341a182a37ecd75bc319e'),array('Ya-Client-Host: passport.yandex.ru','Ya-Client-Cookie: '.$cookies));
        if(!isset($r['access_token'])) throw new Exception('login_failed');
        $this->auth=array('x_token'=>$r['access_token']);
        $this->loginPhase='account';
        $u=$this->http->json('GET','https://mobileproxy.passport.yandex.net/1/bundle/account/short_info/?avatar_size=islands-300',null,array('Authorization: OAuth '.$r['access_token']));
        if(dub_get($u,'status')!=='ok') throw new Exception('login_failed');
        $this->auth['display_login']=dub_get($u,'display_login','Подключён'); $this->save();
        @unlink($this->data.'/qr-auth.json'); return true;
    }
    function passportCookies() {
        // cURL flushes its Netscape jar when the handle is destroyed.
        $out=array();
        foreach(explode("\n",(string)@file_get_contents($this->data.'/cookies.txt')) as $line) {
            if(strpos($line,'#HttpOnly_')===0) $line=substr($line,10);
            if($line==='' || $line[0]==='#') continue;
            $p=explode("\t",trim($line));
            if(count($p)===7 && preg_match('/(^|\.)yandex\.ru$/',$p[0])) $out[$p[5]]=$p[6];
        }
        if(!$out) throw new Exception('login_failed');
        $r=array(); foreach($out as $k=>$v) $r[]=$k.'='.$v; return implode('; ',$r);
    }
    function cookieHeader($url) {
        $host=parse_url($url,PHP_URL_HOST); $path=parse_url($url,PHP_URL_PATH); if(!$path) $path='/'; $out=array();
        foreach(explode("\n",(string)@file_get_contents($this->data.'/cookies.txt')) as $line) {
            if(strpos($line,'#HttpOnly_')===0) $line=substr($line,10);
            if($line==='' || $line[0]==='#') continue; $p=explode("\t",trim($line)); if(count($p)!==7) continue;
            $domain=ltrim($p[0],'.');
            if($host!==$domain && !($p[1]==='TRUE' && substr($host,-strlen('.'.$domain))==='.'. $domain)) continue;
            if($p[4]!=='0' && (float)$p[4]<time()) continue;
            if(strpos($path,$p[2])!==0) continue; $out[]=$p[5].'='.$p[6];
        } return implode('; ',$out);
    }
    function refreshCookies() {
        try { $r=$this->http->json('GET','https://yandex.ru/iot?storage=1'); if(!empty($r['storage']['user']['uid'])) return; } catch(Exception $e) {}
        if(empty($this->auth['x_token'])) throw new Exception('login_required');
        $r=$this->http->json('POST','https://mobileproxy.passport.yandex.net/1/bundle/auth/x_token/',array('type'=>'x-token','retpath'=>'https://www.yandex.ru'),array('Ya-Consumer-Authorization: OAuth '.$this->auth['x_token']));
        if(dub_get($r,'status')!=='ok' || !preg_match('~^https://(?:passport\.)?yandex\.(?:ru|com)$~',$r['passport_host'])) throw new Exception('login_required');
        $this->http->request('GET',$r['passport_host'].'/auth/session/?'.http_build_query(array('track_id'=>$r['track_id']),'','&'),null,array(),false,false);
        if(strpos(dub_get($this->http->lastHeaders,'location',''),'/auth/finish')===false) throw new Exception('login_required');
    }
    function musicGet($url,$extraHeaders=array(),$maxResponse=0) {
        for($i=0;$i<2;$i++) {
            if(empty($this->auth['music_token'])) {
                $r=$this->http->json('POST','https://oauth.mobile.yandex.net/1/token',array('client_secret'=>'53bc75238f0c4d08a118e51fe9203300','client_id'=>'23cabbbdc6cd418abb4b39c32c41195d','grant_type'=>'x-token','access_token'=>$this->auth['x_token']));
                if(!isset($r['access_token'])) throw new Exception('login_required');
                $this->auth['music_token']=$r['access_token']; $this->save();
            }
            $oldLimit=isset($this->http->maxResponse)?$this->http->maxResponse:0;$this->http->maxResponse=$maxResponse;
            try {
                $reply=$this->http->json('GET',$url,null,array_merge(array('Authorization: OAuth '.$this->auth['music_token'],'X-Yandex-Music-Client: YandexMusicAndroid/24023621'),$extraHeaders));
                $this->http->maxResponse=$oldLimit;return $reply;
            } catch(Exception $e) { $this->http->maxResponse=$oldLimit;if($e->getMessage()==='response_limit' || $this->http->lastStatus!==403) throw $e;unset($this->auth['music_token']); }
        }
        throw new Exception('music_denied');
    }
    function devices() {
        $r=$this->http->json('GET','https://iot.quasar.yandex.ru/m/v3/user/devices');
        if(dub_get($r,'status')!=='ok') throw new Exception('devices_failed');
        return $r;
    }
    function token($device) {
        $r=$this->musicGet('https://quasar.yandex.net/glagol/token?'.http_build_query(array('device_id'=>$device['device_id'],'platform'=>$device['platform']),'','&'));
        if(dub_get($r,'status')!=='ok' || empty($r['token'])) throw new Exception('station_token');
        return $r['token'];
    }
    function track($id,$codec) {
        if(!preg_match('/^\d+(?::\d+)?$/',(string)$id)) throw new Exception('unsupported_content');
        $p=array('ts'=>time(),'trackId'=>$id,'quality'=>'lossless','codecs'=>$codec,'transports'=>'raw');
        $msg=str_replace(',','',implode('',array_values($p)));
        $p['sign']=substr(base64_encode(hash_hmac('sha256',$msg,'p93jhgh689SBReK6ghtw62',true)),0,-1);
        $r=$this->musicGet('https://api.music.yandex.net/get-file-info?'.http_build_query($p,'','&'));
        $i=dub_get(dub_get($r,'result',array()),'downloadInfo',array());
        if(empty($i['url']) || !in_array(dub_get($i,'codec'),array('flac','flac-mp4','aac-mp4','mp3'),true)) throw new Exception('unsupported_content');
        dub_safe_upstream($i['url']); return $i;
    }
    function scenarioRows() {
        $r=$this->http->json('GET','https://iot.quasar.yandex.ru/m/user/scenarios/history');
        if(!isset($r['scenarios']) || !is_array($r['scenarios'])) throw new Exception('scenario_history_schema');
        return $r['scenarios'];
    }
    function scenarioServerTime() {
        $now=strtotime(dub_get($this->http->lastHeaders,'date',''));
        if(!$now) throw new Exception('scenario_server_date');
        return $now;
    }
    function primeHistory(&$seen) {
        $rows=$this->scenarioRows(); $now=$this->scenarioServerTime(); $seen=array();
        foreach(array_slice($rows,0,128) as $row) {
            $id=dub_get($row,'id',''); if(is_string($id) && $id!=='') $seen[$id]=true;
        }
        // Server Date has one-second resolution. Accept only a later second,
        // after the service has reported that its baseline is ready.
        $this->scenarioDiagnostic=array('code'=>'SCENARIO_READY');
        return $now+1;
    }
    function history($started,$deviceId,&$seen,$phoneTest=false) {
        $rows=$this->scenarioRows(); $now=$this->scenarioServerTime(); $events=array();
        $diag=array('code'=>'SCENARIO_WAITING','rows'=>count($rows),'nonvoice'=>0,'other'=>0,'old'=>0,'seen'=>0,'invalid'=>0,'fresh'=>0,'wrong_device'=>0,'unrecognized'=>0,'conflict'=>0,'incomplete'=>0,'matched'=>0);
        foreach(array_reverse(array_slice($rows,0,32)) as $s) {
            $nonvoice=dub_get($s,'trigger_type')!=='scenario.trigger.voice';
            if($nonvoice) { $diag['nonvoice']++; if(!$phoneTest) continue; }
            $ts=strtotime(dub_get($s,'launch_time','')); $id=dub_get($s,'id','');
            if(!is_string($id) || $id==='' || !$ts) { $diag['invalid']++; continue; }
            if(isset($seen[$id])) { $diag['seen']++; continue; }
            if($now-$ts>30 || $ts>$now+2 || $ts<$started) { $diag['old']++; continue; }
            $diag['fresh']++;
            $l=$this->http->json('GET','https://iot.quasar.yandex.ru/m/v4/user/scenarios/launches/'.rawurlencode($id));
            $launch=dub_get($l,'launch',array()); $name=dub_get($launch,'name','');
            if(!isset($launch['steps']) || !is_array($launch['steps']) || !$launch['steps']) { $diag['incomplete']++; continue; }
            $named=null;
            if(is_string($name) && preg_match('/^\s*(?:Dune\s*:\s*|Дуня\s+)подключение\s*$/ui',$name)) $named='connect';
            elseif(is_string($name) && preg_match('/^\s*(?:Dune\s*:\s*|Дуня\s+)отключение\s*$/ui',$name)) $named='disconnect';
            $selected=false; $markers=array();
            foreach(dub_get($launch,'steps',array()) as $step) foreach(dub_get(dub_get($step,'parameters',array()),'items',array()) as $item) {
                $v=dub_get($item,'value',array());
                if(dub_get($item,'type')!=='step.action.item.device' || dub_get($v,'id',dub_get($item,'id',''))!==$deviceId) continue;
                $selected=true;
                foreach(dub_get($v,'capabilities',array()) as $cap) {
                    $state=dub_get($cap,'state',array());
                    if(dub_get($cap,'type')!=='devices.capabilities.quasar.server_action' || dub_get($state,'instance')!=='text_action') continue;
                    $marker=dub_scenario_marker(dub_get($state,'value'));
                    if($marker) $markers[$marker]=true;
                }
            }
            $seen[$id]=true;
            if(!$selected) { $diag['wrong_device']++; continue; }
            $keys=array_keys($markers); $marker=$keys?$keys[0]:null;
            if(count($keys)>1 || ($marker && $named && $marker!==$named)) { $diag['conflict']++; continue; }
            if($nonvoice && !$marker && !$named) { $diag['other']++; continue; }
            $action=$marker?$marker:$named;
            if(!$action || ($nonvoice && (!$named || !$marker || $named!==$marker))) { $diag['unrecognized']++; continue; }
            $diag['matched']++; $events[]=array('ts'=>$ts,'action'=>$action,'via'=>$nonvoice?'phone':'history','order'=>count($events));
        }
        usort($events,function($a,$b){return $a['ts']==$b['ts']?($a['order']===$b['order']?0:($a['order']<$b['order']?-1:1)):($a['ts']<$b['ts']?-1:1);});
        if(count($seen)>128) $seen=array_slice($seen,-64,null,true);
        if($events) $diag['code']='SCENARIO_MATCHED';
        elseif($diag['conflict']) $diag['code']='SCENARIO_CONFLICT';
        elseif($diag['unrecognized']) $diag['code']='SCENARIO_ACTION_UNRECOGNIZED';
        elseif($diag['wrong_device']) $diag['code']='SCENARIO_WRONG_DEVICE';
        elseif($diag['incomplete']) $diag['code']='SCENARIO_LAUNCH_PENDING';
        $this->scenarioDiagnostic=$diag;
        return $events;
    }
}
function dub_scenario_marker($text) {
    if(!is_string($text) || !preg_match('/^\s*ничего\s+не\s+делай([!?])\s*$/ui',$text,$m)) return null;
    return $m[1]==='!'?'connect':'disconnect';
}
function dub_scenario_hint($msg,$deviceId) {
    $op=dub_get($msg,'operation','');
    // A list update is only a hint; history still confirms voice, time and device.
    if($op==='update_scenario_list') return true;
    if($op!=='update_states') return false;
    $body=dub_get($msg,'message','');
    if(is_string($body)) { try { $body=dub_json($body); } catch(Exception $e) { return false; } }
    if(!is_array($body)) return false;
    foreach(dub_get($body,'updated_devices',array()) as $dev) if(dub_get($dev,'id')===$deviceId)
        foreach(dub_get($dev,'capabilities',array()) as $cap) if(dub_get($cap,'type')==='devices.capabilities.quasar.server_action' && dub_get(dub_get($cap,'state',array()),'instance')==='text_action') return true;
    return false;
}
function dub_scenario_error($e) {
    if($e instanceof DubHttpException) return $e->status>=400 && $e->status<=599?'SCENARIO_HTTP_'.(int)$e->status:'SCENARIO_NETWORK';
    $map=array('scenario_history_schema'=>'SCENARIO_RESPONSE_INVALID','scenario_server_date'=>'SCENARIO_SERVER_DATE','json_invalid'=>'SCENARIO_RESPONSE_INVALID','station_unavailable'=>'SCENARIO_LOCAL_STATE_STALE');
    return dub_get($map,$e->getMessage(),'SCENARIO_INTERNAL');
}
function dub_safe_upstream($url) {
    $p=parse_url($url);
    if(!$p || !in_array(dub_get($p,'scheme'),array('http','https'),true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) throw new Exception('stream_invalid');
    // The upstream comes only from the authenticated Music API or Station's appState.
    if(filter_var($p['host'],FILTER_VALIDATE_IP) && !filter_var($p['host'],FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)) throw new Exception('stream_invalid');
    if(in_array(strtolower($p['host']),array('localhost','localhost.localdomain'),true)) throw new Exception('stream_invalid');
}
