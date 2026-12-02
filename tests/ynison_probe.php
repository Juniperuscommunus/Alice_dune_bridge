<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
require_once dirname(__FILE__).'/../plugin/lib/common.php';
require_once dirname(__FILE__).'/../plugin/lib/yandex.php';
require_once dirname(__FILE__).'/../plugin/lib/wire.php';
require_once dirname(__FILE__).'/../plugin/lib/queue_probe.php';
require_once dirname(__FILE__).'/../plugin/lib/ynison_probe.php';
$tmp=$argv[1];dub_dir($tmp);$checks=0;$at=microtime(true);
function yn_check($ok,$why) { global $checks;if(!$ok){fwrite(STDERR,$why."\n");exit(1);}$checks++; }
function yn_rejects($f,$code) { try{$f();return false;}catch(Exception $e){return $e->getMessage()===$code;} }
class YnFakeSocket {
    public $incoming=array(),$sent=array(),$closed=false;
    function poll(){return array_shift($this->incoming)?:array();}
    function send($m){$this->sent[]=$m;}
    function close(){$this->closed=true;}
}
class YnTestProbe extends DubYnisonProbe {
    public $saved=array(),$opens=array(),$sockets=array(),$failWrite=false;
    function persist($r){if($this->failWrite)throw new Exception('test_private_storage_error');if(getenv('YN_TEST_REAL_FS')==='1')parent::persist($r);else $this->saved[]=$r;}
    function identity(){return '012345abcdef';}
    function connect($url,$r=null){$this->opens[]=array($url,$r);return array_shift($this->sockets);}
}
$station=array('id'=>'iot-station','quasar_info'=>array('device_id'=>'ABCD1234-ABCD'));
function yn_state($id){return array('playing'=>true,'playerState'=>array('id'=>$id));}
function yn_begin($tmp,$id='10') {
    $y=(object)array('auth'=>array('music_token'=>'TEST_ONLY_SECRET'),'data'=>$tmp);
    $p=new YnTestProbe($y,$tmp,dirname(__FILE__).'/../plugin');$p->begin($GLOBALS['station'],yn_state($id),false,true,$GLOBALS['at']);return $p;
}
function yn_frame($current='10',$next='20',$active='abcd1234-abcd') {
    return array('playerState'=>array('playerQueue'=>array('playableList'=>array(
        array('playableId'=>$current,'playableType'=>'TRACK'),array('playableId'=>$next,'playableType'=>'TRACK')),
        'options'=>array('repeatMode'=>'NONE'))),
        'devices'=>array(array('info'=>array('deviceId'=>'abcd1234-abcd','type'=>'SMART_SPEAKER','title'=>'TEST_PRIVATE_NAME'))),
        'activeDeviceIdOptional'=>$active,'timestampMs'=>'123456789012345678');
}
yn_check(DubWebSocket::extraHeaders(array())==='','Default WebSocket request unchanged');
$h=DubWebSocket::extraHeaders(array('headers'=>array('Origin: https://music.yandex.ru','Authorization: OAuth TEST_ONLY'), 'protocols'=>array('Bearer','v2','%7B%7D'),'ping_interval'=>20));
yn_check(strpos($h,"Sec-WebSocket-Protocol: Bearer, v2, %7B%7D\r\n")!==false,'Exact three offered subprotocols');
foreach(array(array('headers'=>array("Authorization: token\r\nInjected: x")),array('headers'=>array('Host: foreign')),
    array('headers'=>array('Origin: a','Origin: b')),array('protocols'=>array('a,b')),array('protocols'=>array(str_repeat('A',17000))),array('ping_interval'=>0),array('ping_interval'=>'20')) as $bad)
    yn_check(yn_rejects(function() use($bad){DubWebSocket::extraHeaders($bad);},'ws_headers'),'Invalid request option rejected');
foreach(array('ynison.example.yandex.net:443','ynison.music.yandex.ru','YNISON.MUSIC.YANDEX.RU') as $host) yn_check(dub_yn_redirect_host($host)===strtolower($host),'Allowed TLS destination');
foreach(array('evil.invalid','ynison.yandex.net.evil.invalid','user@ynison.yandex.net','ynison.yandex.net:80','127.0.0.1','ynison.yandex.net/path','yandex.net') as $host)
    yn_check(yn_rejects(function() use($host){dub_yn_redirect_host($host);},'yn_redirect_host'),'Untrusted redirect rejected');
$protocol=dub_yn_protocols('012345abcdef',array('redirectTicket'=>'TEST_ONLY_TICKET','sessionId'=>'1234567890123456789'));
$info=json_decode(rawurldecode($protocol[2]),true);
yn_check($protocol[0]==='Bearer' && $protocol[1]==='v2','Pinned Ynison subprotocol ordering');
$nested=json_decode($info['Ynison-Device-Info'],true);yn_check(is_string($info['Ynison-Device-Info']) && $nested['type']==='1','Nested device info JSON');
yn_check($info['Ynison-Session-Id']==='1234567890123456789','Large session ID stays exact');
yn_check(yn_rejects(function(){dub_yn_protocols('id',array('redirectTicket'=>'','sessionId'=>'1'));},'yn_redirect'),'Missing ticket rejected');
$r=dub_yn_registration('012345abcdef');$u=$r['updateFullState'];
yn_check($u['isCurrentlyActive']===false && $u['device']['capabilities']['canBePlayer']===false && $u['device']['capabilities']['canBeRemoteController']===true,'Inactive controller, never player');
yn_check($r['activityInterceptionType']==='DO_NOT_INTERCEPT_BY_DEFAULT','No activity interception');
yn_check($u['playerState']['playerQueue']['currentPlayableIndex']===-1 && !$u['playerState']['playerQueue']['playableList'],'Only own empty registration queue');
yn_check(count($r)===4 && !array_intersect(array_keys($r),array('updateActiveDevice','updatePlayingStatus','updateVolume','updatePlayerState')),'No control message fields');
$p=yn_begin($tmp);$p->consume(yn_frame(),$at+1);
yn_check($p->report['identity_verified'] && $p->report['current_matches'] && $p->report['next_track']==='20','Exact active selected speaker and current track matched');
yn_check($p->report['queue_size']===2 && $p->report['speakers']===1,'Bounded state summary');
yn_check(strpos(json_encode($p->report),'TEST_PRIVATE')===false && strpos(json_encode($p->report),'TEST_ONLY')===false && strpos(json_encode($p->report),'abcd1234')===false,'Private names, raw device IDs and tokens excluded');
$p->consume(yn_frame('20','30'),$at+2);$p->observe(array('state'=>yn_state('20')),$at+3);
yn_check($p->report['matches']===1 && $p->report['next_track']==='30','Ynison arriving before Glagol retains earlier prediction');
yn_check($p->report['last_lead_until_event']===2.0,'Lead measures event receipt, not audio boundary');
$p->observe(array('state'=>yn_state('99')),$at+4);yn_check($p->report['misses']===1,'Unexpected actual transition is a mismatch');
$p=yn_begin($tmp);$p->consume(yn_frame('10','20','other-device'),$at+1);
yn_check(!$p->report['identity_verified'] && $p->report['code']==='YN_UNVERIFIED_CANDIDATE','Coincidence does not identify selected speaker');
$p->consume(yn_frame('10','20','abcd1234-abcd'),$at+2);$f=yn_frame('10','30');$f['playerState']['playerQueue']['shuffleOptional']=array('playableIndices'=>array(1,0));$p->consume($f,$at+3);
yn_check(!$p->prediction && $p->report['code']==='YN_ORDER_UNVERIFIED','Unknown shuffle prevents next prediction');
foreach(array('ONE','ALL','UNSPECIFIED') as $mode) {$p=yn_begin($tmp);$f=yn_frame();$f['playerState']['playerQueue']['options']['repeatMode']=$mode;$p->consume($f,$at+1);yn_check(!$p->prediction,'Unqualified repeat is not guessed');}
$p=yn_begin($tmp);$f=yn_frame();$f['playerState']['playerQueueInjectOptional']=array('playables'=>array('TEST_ONLY'));$p->consume($f,$at+1);yn_check(!$p->prediction,'Injected queue is not guessed');
$p=yn_begin($tmp,'9223372036854775806');$p->consume(yn_frame('9223372036854775806','9223372036854775805'),$at+1);yn_check($p->report['next_track']==='9223372036854775805','Large playable IDs preserve precision');
$p=yn_begin($tmp);$f=yn_frame();unset($f['playerState']['playerQueue']['playableList'][1]);$p->consume($f,$at+1);yn_check($p->report['code']==='YN_NO_NEXT','One real current track is not a future queue');
$p=yn_begin($tmp);$f=yn_frame();$f['playerState']['playerQueue']['playableList'][1]['playableType']='LOCAL_TRACK';$p->consume($f,$at+1);yn_check(!$p->prediction,'Local and unsupported media types are not numeric music predictions');
$p=yn_begin($tmp);$f=array('player_state'=>array('player_queue'=>array('current_playable_index'=>0,'playable_list'=>array(
    array('playable_id'=>'10','playable_type'=>1),array('playable_id'=>'20','playable_type'=>1)),'options'=>array('repeat_mode'=>1))),
    'devices'=>array(array('info'=>array('device_id'=>'ABCD1234-ABCD','type'=>4))),'active_device_id_optional'=>'ABCD1234-ABCD');
$p->consume($f,$at+1);yn_check($p->report['next_track']==='20' && $p->report['identity_verified'],'Protocol model aliases and numeric enums accepted');
$p=yn_begin($tmp);$f=yn_frame();$f['playerState']['playerQueue']['currentPlayableIndex']=99;
yn_check(yn_rejects(function()use($p,$f){$p->consume($f);},'yn_schema'),'Out-of-range index rejected');
$p=yn_begin($tmp);yn_check($p->consume(array('rid'=>'TEST_ACK'))===false,'Ack alone is not a full state');
$f=yn_frame();$f['player_state']=array();yn_check(yn_rejects(function()use($p,$f){$p->consume($f);},'yn_schema'),'Conflicting aliases rejected');
function yn_open_pair($tmp) {
    $p=yn_begin($tmp);$r=new YnFakeSocket();$s=new YnFakeSocket();
    $r->incoming=array(array(array('host'=>'ynison.test.yandex.net:443','redirectTicket'=>'TEST_ONLY_TICKET','sessionId'=>'1')));
    $p->sockets=array($r,$s);$p->tick('iot-station',false,true,$GLOBALS['at']);$p->tick('iot-station',false,true,$GLOBALS['at']+0.1);$p->tick('iot-station',false,true,$GLOBALS['at']+0.2);
    return array($p,$r,$s);
}
$pair=yn_open_pair($tmp);$p=$pair[0];$r=$pair[1];$s=$pair[2];
yn_check($r->closed && !$s->sent && $p->phase==='passive_wait','Redirect closes before passive state observation');
yn_check(count($p->opens)===2 && strpos($p->opens[0][0],'/redirector.YnisonRedirectService/GetRedirectToYnison')!==false && strpos($p->opens[1][0],'/ynison_state.YnisonStateService/PutYnisonState')!==false,'Exact pinned endpoints; no extra connections');
$s->incoming=array(array(yn_frame()));$p->tick('iot-station',false,true,$at+1);
yn_check($p->phase==='watch' && !$s->sent && !$p->registered,'Immediate server state needs no registration');
$p->tick('iot-station',false,true,$at+121);yn_check(!$p->active && $s->closed && $p->report['code']==='YN_FINISHED','Bounded lifetime closes socket');
$pair=yn_open_pair($tmp);$p=$pair[0];$s=$pair[2];$p->phaseDeadline=$at+4;$p->tick('iot-station',false,true,$at+5);
yn_check(count($s->sent)===1 && $p->registered && $p->phase==='state_wait','Exactly one inactive registration after passive wait');
$s->incoming=array(array(yn_frame()));$p->tick('iot-station',false,true,$at+6);$p->tick('iot-station',false,true,$at+7);
yn_check(count($s->sent)===1 && $p->phase==='watch','Observing state never emits controls or additional registrations');
$p->tick('iot-station',true,true,$at+8);yn_check(!$p->active && $s->closed && $p->report['code']==='YN_CANCELLED_FOR_BRIDGE','Bridge start cancels observer');
$pair=yn_open_pair($tmp);$p=$pair[0];$s=$pair[2];$p->phaseDeadline=$at+4;$p->tick('iot-station',false,true,$at+5);$p->tick('iot-station',false,true,$at+18);
yn_check(!$p->active && $s->closed && $p->report['code']==='YN_STATE_TIMEOUT','Missing state has finite timeout and no reconnect loop');
$pair=yn_open_pair($tmp);$p=$pair[0];$p->tick('different-station',false,true,$at+1);yn_check(!$p->active && $pair[2]->closed,'Changing selected Station closes observer');
$pair=yn_open_pair($tmp);$p=$pair[0];$p->setYandex((object)array('auth'=>array(),'data'=>$tmp));yn_check(!$p->active && $pair[2]->closed && !$p->snapshot,'Logout drops old client and state');
$pair=yn_open_pair($tmp);$p=$pair[0];$pair[2]->incoming=array(array(array('error'=>array('message'=>'TEST_ONLY_PRIVATE_URL'))));$p->tick('iot-station',false,true,$at+1);
yn_check(!$p->active && $p->report['code']==='YN_SERVER_ERROR' && strpos(json_encode($p->report),'TEST_ONLY')===false,'Server errors do not expose payload or ticket');
$pair=yn_open_pair($tmp);$p=$pair[0];$p->failWrite=true;$p->save();yn_check(!$p->active && $pair[2]->closed && $p->report['code']==='YN_STORAGE_FAILED','Optional storage failure is isolated');
$p=new YnTestProbe((object)array('auth'=>array('music_token'=>'TEST_ONLY'),'data'=>$tmp),$tmp,'.');$p->tick('iot-station',false,true,$at);yn_check(!$p->opens && !$p->active,'Startup is idle with no network calls');
$p->begin($station,yn_state('10'),true,true,$at);yn_check(!$p->active && !$p->opens && $p->report['code']==='YN_BRIDGE_ACTIVE','Active bridge blocks new observer');
$p=yn_begin($tmp);$p->begin($station,yn_state('20'),false,true,$at+1);yn_check($p->current==='10' && $p->deadline===$at+120,'Repeated open is idempotent');
echo json_encode(array('ynison_checks'=>$checks,'passed'=>true))."\n";
