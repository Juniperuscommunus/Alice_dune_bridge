<?php
/* Synthetic protocol fixtures and fake adapters exist only in this test file. */
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));
require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php';
require $base.'/plugin/lib/wire.php'; require $base.'/plugin/lib/bridge.php'; require $base.'/plugin/lib/hls.php';
$testDir=isset($argv[1])?$argv[1]:sys_get_temp_dir().'/dub-tests-'.getmypid(); dub_dir($testDir); dub_dir($testDir.'/data'); dub_dir($testDir.'/tmp');
$checks=0;
function lastVolume($sent) { $v=end($sent->values); return $v['volume']; }
function check($ok,$name) { global $checks; if(!$ok) { fwrite(STDERR,'FAIL '.$name."\n"); exit(1); } $checks++; echo 'PASS '.$name."\n"; }
class TestDune {
    public $s=array('player_state'=>'navigator'),$starts=0,$stops=0,$speeds=array(),$seeks=array(),$revoked=array();
    function status() { return $this->s; }
    function idle($s) { return dub_get($s,'player_state')==='navigator'; }
    function owns($s,$caption) { return $caption!=='' && dub_get($s,'player_state')==='file_playback' && dub_get($s,'playback_caption')===$caption; }
    function start($i,$t,$g) { $this->starts++; $this->s=array('player_state'=>'file_playback','playback_caption'=>'owned-'.$g,'playback_is_buffering'=>'1','playback_position'=>'0','is_video'=>'0'); return 'owned-'.$g; }
    function invalidate() {}
    function revoke($g) { $this->revoked[]=$g; }
    function stop($caption) { if($this->owns($this->s,$caption)) { $this->stops++; $this->s=array('player_state'=>'navigator'); } }
    function speed($caption,$speed) { if(!$this->owns($this->s,$caption)) throw new Exception('ownership_lost'); $this->speeds[]=$speed; }
    function seek($caption,$p) { if(!$this->owns($this->s,$caption)) throw new Exception('ownership_lost'); $this->seeks[]=$p; }
}
class TestYandex {
    public $requests=array(),$fail=array();
    function track($id,$codec) { $this->requests[]=array($id,$codec); if(in_array($codec,$this->fail,true)) throw new Exception('unavailable'); return array('url'=>'https://music.invalid/synthetic','codec'=>$codec); }
}
function message($id='1234567890123',$playing=true,$volume=0.6,$alice='IDLE',$progress=20) {
    return array('state'=>array('playing'=>$playing,'volume'=>$volume,'aliceState'=>$alice,'playerState'=>array('id'=>$id,'type'=>'Track','title'=>'Test','progress'=>$progress,'duration'=>180)));
}
function engine($suffix) {
    global $testDir; $data=$testDir.'/data/'.$suffix; $tmp=$testDir.'/tmp/'.$suffix; dub_dir($data); dub_dir($tmp);
    $d=new TestDune(); $y=new TestYandex(); $sent=new stdClass(); $sent->values=array();
    $b=new DubBridge($d,$y,function($v) use ($sent) { $sent->values[]=$v; },$data,$tmp,'station-1'); return array($b,$d,$y,$sent);
}
function opened($b,$d) { dub_write($b->tmp.'/stream-'.$b->generation.'.json',array('seekable'=>true)); $d->s['playback_position']='0'; $d->s['playback_is_buffering']='0'; $b->lastCheck=0; $b->tick(); $d->s['playback_position']='1'; $b->lastCheck=0; $b->tick(); }
$v=dub_json('{"id":123456789012345678,"nested":[1234567890123],"title":"x:1234567890, ok","progress":20,"float":1.234567890123e12}');
check($v['id']==='123456789012345678' && $v['nested'][0]==='1234567890123','large IDs preserved on 32-bit PHP');
check($v['title']==='x:1234567890, ok' && $v['progress']===20,'JSON string contents unchanged');
list($b,$d,$y,$sent)=engine('life');
$b->update(message()); $b->tick(); check($d->starts===0 && count($sent->values)===0,'boot and disabled bridge leave playback and Station untouched');
$b->connect(); $b->update(message()); check($d->starts===1 && $b->pending && count($sent->values)===0,'connect requests one track without premature muting');
$b->connect(); $b->update(message()); check($d->starts===1 && $b->savedVolume===0.6,'duplicate connect is idempotent');
opened($b,$d); check(!$b->pending && $b->muted && lastVolume($sent)===0.0,'mute only after owned playback progresses');
$b->update(message('1234567890123',true,0.0)); $b->connect(); check($b->savedVolume===0.6 && $d->starts===1,'connect while muted does not save zero');
check(count($d->seeks)===1 && $d->seeks[0]>=20 && $d->seeks[0]<23,'handoff seeks near current Station position');
$b->update(message('1234567890123',false,0.0)); check(end($d->speeds)===0,'Station pause reaches Dune');
$b->update(message('1234567890123',true,0.0)); check(end($d->speeds)===256,'Station resume reaches Dune');
$b->update(message('1234567890123',true,0.0,'SPEAKING')); check(!$b->muted && lastVolume($sent)===0.6,'Alice answer restores Station sound');
$b->lastVolumeAt=0; $b->update(message('1234567890123',true,0.6,'IDLE')); check($b->muted && lastVolume($sent)===0.0,'return to idle mutes Station music');
$b->update(message('9988776655443',true,0.0)); check($d->starts===2 && $y->requests[1][0]==='9988776655443','next track comes from Station ID');
opened($b,$d); $b->disconnect(); check(!$b->enabled && $d->stops===1 && lastVolume($sent)===0.6,'disconnect stops owned audio and restores original volume');
$b->disconnect(); check($d->stops===1,'duplicate disconnect does not stop twice');
$b->update(message('9988776655443',true,0.6)); check(!$b->restoring && !is_file($b->data.'/restore.json'),'volume restore journal cleared only after observed confirmation');
list($b,$d,$y,$sent)=engine('silent'); $s=message(); unset($s['state']['playerState']); $s['state']['playing']=false; $b->update($s); $b->connect(); $b->tick();
check($b->enabled && $d->starts===0 && !$sent->values,'connect in silence waits without muting');
$b->update(message()); check($d->starts===1,'first music command after silence starts Dune');
list($b,$d,$y,$sent)=engine('busy'); $b->update(message()); $d->s=array('player_state'=>'file_playback','playback_caption'=>'Film','is_video'=>'1'); $b->connect();
check(!$b->enabled && $d->starts===0 && !$sent->values,'busy movie prevents takeover');
list($b,$d,$y,$sent)=engine('ownership'); $b->update(message()); $b->connect(); $b->update(message()); opened($b,$d);
$d->s=array('player_state'=>'file_playback','playback_caption'=>'Film','is_video'=>'1'); $b->lastCheck=0; $b->tick();
check(!$b->enabled && $d->stops===0 && lastVolume($sent)===0.6,'user movie revokes ownership without being stopped');
list($b,$d,$y,$sent)=engine('fallback'); $y->fail=array('flac-mp4','aac-mp4'); $b->update(message()); $b->connect(); $b->update(message());
check(count($y->requests)===3 && $b->format==='mp3' && $d->starts===1,'resolver failures fall back FLAC-MP4 then AAC-MP4 then MP3');
list($b,$d,$y,$sent)=engine('decoder'); $b->update(message()); $b->connect(); $b->update(message()); $b->deadline=0; $b->lastCheck=0; $b->tick();
check($d->starts===2 && $b->format==='aac-mp4' && !$b->muted,'decoder startup timeout tries next format without muting Station');
$b->deadline=0; $b->lastCheck=0; $b->tick(); $b->deadline=0; $b->lastCheck=0; $b->tick();
check(!$b->enabled && !$b->muted,'all decoder failures return to Station');
list($b,$d,$y,$sent)=engine('lost'); $b->update(message()); $b->connect(); $b->update(message()); opened($b,$d); $b->stateTs=microtime(true)-20; $b->tick();
check(!$b->enabled && $d->stops===1 && $b->restoring,'lost Station connection releases owned playback and retains restore journal');
$b2=new DubBridge($d,$y,function($v)use($sent){$sent->values[]=$v;},$b->data,$b->tmp,'station-1');
check(!$b2->enabled && $b2->restoring && $b2->savedVolume===0.6,'restart restores volume only and never rearms bridge');
list($b,$d,$y,$sent)=engine('zero'); $b->update(message('1',true,0.0)); $b->connect(); $b->update(message('1',true,0.0)); opened($b,$d); $b->connect(); $b->disconnect();
check(lastVolume($sent)===0.0,'original zero volume is preserved');
list($b,$d,$y,$sent)=engine('repeat'); $b->update(message('42',true,0.6,'IDLE',175)); $b->connect(); $b->update(message('42',true,0.6,'IDLE',175)); opened($b,$d);
$d->s=array('player_state'=>'navigator'); $b->update(message('42',true,0.0,'IDLE',0));
check($b->enabled && $d->starts===2,'repeat of same Station track ID starts a new native playback');
opened($b,$d); $starts=$d->starts; $b->voiceDuringWait(message('42',true,0.0,'SPEAKING',1));
check(!$b->muted && lastVolume($sent)===0.6 && $d->starts===$starts && $d->stops===0,'HTTP wait voice pump restores replies without player actions');
// Signature vector independently precomputed from the published algorithm.
$signed=base64_encode(hash_hmac('sha256','170000000012345losslessflac-mp4raw','p93jhgh689SBReK6ghtw62',true));
check($signed==='CM1J5CGX++XuMG6kR5p/9xssMAgwctsk6RbLxvSXDzk=','Music signing vector');
$dns=pack('nnnnnn',0,33792,0,1,0,0)."\x04host\x05local\0".pack('nnNn',1,1,120,4)."\xc0\xa8\x01\x2a"; $cache=array(); DubDNS::parse($dns,$cache);
check($cache['host.local.']['ip']==='192.168.1.42','mDNS A record parsing');
$pos=0; try { DubDNS::name("\xc0\x00",$pos); $bad=false; } catch(Exception $e) { $bad=true; } check($bad,'cyclic DNS compression rejected');
check(DubWebSocket::certMatches(array('extensions'=>array('subjectAltName'=>'DNS:*.yandex.ru')),'iot.yandex.ru'),'TLS wildcard hostname');
check(!DubWebSocket::certMatches(array('extensions'=>array('subjectAltName'=>'DNS:*.yandex.ru')),'a.b.yandex.ru'),'TLS wildcard does not match multiple labels');
check(!DubWebSocket::certMatches(array('extensions'=>array('subjectAltName'=>'DNS:evil.ru'),'subject'=>array('CN'=>'yandex.ru')),'yandex.ru'),'SAN takes precedence over CN');
function pb($tag,$s) { $raw=chr(($tag<<3)|2); $n=strlen($s); while($n>=128) { $raw.=chr(128|($n&127)); $n>>=7; } return $raw.chr($n).$s; }
$queue=base64_encode(pb(7,pb(1,'https://radio.invalid/live.m3u8')));
$app=base64_encode(pb(6,pb(3,pb(7,json_encode(array('scenario_meta'=>array('queue_item'=>$queue)))))));
$radio=dub_radio(array('extra'=>array('appState'=>$app))); check($radio['url']==='https://radio.invalid/live.m3u8' && $radio['codec']==='m3u8','FmRadio protobuf path matches upstream implementation');
$hls="#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"../key\"\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:5,\naudio/1.aac\n";
$r=dub_hls($hls,'https://radio.invalid/folder/list.m3u8',$testDir.'/tmp',str_repeat('a',32),time()+100);
check(strpos($r,'https://radio.invalid')===false && substr_count($r,'/cgi-bin/plugins/yandex_dune_bridge/audio/')===3,'HLS media and key URLs remain behind local proxy');
check(dub_resolve_url('https://a.invalid/a/b/c.m3u8?q=1','../x.ts')==='https://a.invalid/a/x.ts','HLS relative URI resolution');
dub_qr_png('https://example.org/dune-test',$testDir.'/qr.png',$base.'/plugin/vendor/qrcode.php'); $png=file_get_contents($testDir.'/qr.png'); $ih=unpack('Nw/Nh',substr($png,16,8));
check(substr($png,0,8)==="\x89PNG\r\n\x1a\n" && $ih['w']===$ih['h'] && $ih['w']>=300,'QR PNG generated without GD');
$http=new DubHttp($testDir.'/data/testcookies',$base.'/plugin/certs/cacert.pem');
$y=new DubYandex($testDir.'/data',$base.'/plugin');
dub_write($testDir.'/data/cookies.txt',"# Netscape HTTP Cookie File\n.yandex.ru\tTRUE\t/\tTRUE\t0\tSession_id\tsynthetic\n.evil.ru\tTRUE\t/\tTRUE\t0\tx\tsecret\n");
check($y->cookieHeader('wss://iot.quasar.yandex.ru/updates')==='Session_id=synthetic','WebSocket cookies are restricted to matching domains');
check($y->cookieHeader('wss://other.invalid/')==='','cookies are not sent to unrelated domains');
DubDebug::init($testDir.'/data',$testDir.'/tmp');
dub_diagnostic($testDir.'/tmp','https://signed.invalid/?token=secret','secret');
check(!is_file($testDir.'/tmp/diagnostic.log') && !is_file($testDir.'/data/debug.json'),'disabled diagnostics create no legacy log or configuration');
if(getenv('DUB_SKIP_SOCKET_TESTS')==='1') { echo "SKIP 4 loopback transport checks: disabled explicitly by test runner\n"; }
else {
class TestWS extends DubWebSocket { function __construct($s) { $this->s=$s; stream_set_blocking($s,false); $this->lastRead=microtime(true); $this->lastPing=microtime(true); } }
$server=stream_socket_server('tcp://127.0.0.1:0',$errno,$err); check($server!==false,'loopback TCP fixture available');
$addr=stream_socket_get_name($server,false); $client=stream_socket_client('tcp://'.$addr); $peer=stream_socket_accept($server,2); $ws=new TestWS($client);
fwrite($peer,chr(1).chr(7).'{"state'.chr(128).chr(7).'":{}}  '); usleep(10000); $msg=$ws->poll();
check(count($msg)===1 && isset($msg[0]['state']),'WebSocket fragmented JSON frames');
fwrite($peer,chr(137).chr(2).'hi'); usleep(10000); $ws->poll(); stream_set_timeout($peer,1); $pong=fread($peer,128);
check(ord($pong[0])===138 && (ord($pong[1])&128)!==0,'WebSocket ping receives masked pong');
$ws->send(array('payload'=>array('command'=>'ping'))); $frame=fread($peer,512); $len=ord($frame[1])&127; $mask=substr($frame,2,4); $decoded=''; for($i=0;$i<$len;$i++) $decoded.=$frame[6+$i]^$mask[$i%4];
check(dub_json($decoded)===array('payload'=>array('command'=>'ping')),'WebSocket outgoing JSON uses client masking');
fwrite($peer,chr(136).chr(0)); usleep(10000); try { $ws->poll(); $closed=false; } catch(Exception $e) { $closed=true; }
check($closed,'WebSocket close frame triggers reconnect path'); $ws->close(); fclose($peer); fclose($server);
}
class TestHistoryHttp {
    public $lastHeaders,$scenarios,$launches,$requests=array();
    function __construct() { $this->lastHeaders=array('date'=>gmdate('D, d M Y H:i:s').' GMT'); }
    function json($method,$url,$data=null,$headers=array(),$json=false) {
        $this->requests[]=array($method,$url,$data);
        if(substr($url,-8)==='/history') return array('scenarios'=>$this->scenarios);
        $id=substr($url,strrpos($url,'/')+1); return array('launch'=>$this->launches[$id]);
    }
}
$h=new TestHistoryHttp(); $h->scenarios=array(array('id'=>'launch-off','trigger_type'=>'scenario.trigger.voice','launch_time'=>gmdate('Y-m-d\TH:i:s\Z',time()-1)),array('id'=>'launch-on','trigger_type'=>'scenario.trigger.voice','launch_time'=>gmdate('Y-m-d\TH:i:s\Z',time()-2)));
$step=array('parameters'=>array('items'=>array(array('type'=>'step.action.item.device','value'=>array('id'=>'station-1','quasar_info'=>array('device_id'=>'local-1'))))));
$h->launches=array('launch-on'=>array('name'=>'Dune: подключение','steps'=>array($step)),'launch-off'=>array('name'=>'Dune: отключение','steps'=>array($step)));
$y->http=$h; $seen=array(); $events=$y->history(time()-10,'station-1',$seen);
check(count($events)===2 && $events[0]['action']==='connect' && $events[1]['action']==='disconnect','two distinct scenario history events preserve order');
check(count($y->history(time()-10,'station-1',$seen))===0,'scenario launch IDs are deduplicated');
$seen=array(); check(count($y->history(time()-10,'another-station',$seen))===0,'scenario events are bound to selected Station');
$seen=array(); check(count($y->history(time()+10,'station-1',$seen))===0,'pre-start scenario history cannot rearm bridge');
check(!method_exists('DubYandex','ensureMusicAlias'),'music commands require no automatic scenario creation');
// SDK shape fixture: only the platform supplies these symbols in production.
define('PLUGIN_OP_GET_FOLDER_VIEW','get_folder_view'); define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','get_next_folder_view'); define('PLUGIN_OP_HANDLE_USER_INPUT','handle_user_input'); define('PLUGIN_FOLDER_VIEW_CONTROLS','controls');
class DuneSystem { public static $properties; }
class DunePluginFw { public static $instance; function get_out_type_code($op) { return $op==='handle_user_input'?'gui_action':'plugin_folder_view'; } }
DuneSystem::$properties=array('install_dir_path'=>$base.'/plugin','data_dir_path'=>$testDir.'/ui-data','tmp_dir_path'=>$testDir.'/ui-tmp');
putenv('FS_PREFIX='.$testDir.'/ui-prefix');
require $base.'/plugin/main.php'; $ui=DunePluginFw::$instance;
$view=dub_json($ui->call_plugin(json_encode(array('op_type_code'=>'get_folder_view','input_data'=>array('media_url'=>'settings'),'plugin_cookies'=>array()))));
$defs=$view['data']['data']['defs']; check(count($defs)===6 && $defs[0]['name']==='account' && $defs[1]['name']==='autostart' && $defs[5]['name']==='debug_toggle','native settings combine account and Station with autostart');
$out=$ui->call_plugin(json_encode(array('op_type_code'=>'handle_user_input','input_data'=>array('control_id'=>'autostart','autostart'=>'no'))));
$ui2=new DubPluginFw(); $ui2->initPaths(); $cfg=$ui2->config(); check($cfg['autostart']===false,'autostart off persists across GUI instances');
$cfg=dub_config_patch($ui2->data,array('station'=>'station-new'));
check($cfg['autostart']===false && $cfg['station']==='station-new','service config update preserves GUI autostart preference');
$paths=dub_paths(); check($paths[0]===$ui2->data && $paths[1]===$ui2->tmp,'boot and CGI resolve authoritative SDK paths');
$r=array('generation'=>str_repeat('b',32),'url'=>$ui2->base.'audio/'.str_repeat('b',32).'.mp4','caption'=>'synthetic owner','expires'=>time()+10); dub_write($ui2->tmp.'/active.json',$r);
$play=$ui2->play(); check($play['handler_string_id']==='launch_media_url' && $play['data']['internal_player_only']===true,'play action requests native player only');
check($ui2->play()===null,'delayed duplicate launcher cannot open track twice');
$r['generation']=str_repeat('c',32); $r['expires']=time()-1; dub_write($ui2->tmp.'/active.json',$r); check($ui2->play()===null,'expired player request is rejected');

$endpoint=array('host'=>'192.168.1.13','port'=>1961,'device_id'=>'AABBCCDD-0011','platform'=>'cucumber');
check(DubDNS::validEndpoint($endpoint),'cached Station address is restricted to a valid private IPv4 endpoint');
$badEndpoint=$endpoint; $badEndpoint['host']='8.8.8.8'; check(!DubDNS::validEndpoint($badEndpoint),'cached discovery hint cannot send device queries to a public address');
$badEndpoint=$endpoint; $badEndpoint['host']='192.168.1.999'; check(!DubDNS::validEndpoint($badEndpoint),'malformed cached IPv4 address is rejected');
$badEndpoint=$endpoint; $badEndpoint['port']=70000; check(!DubDNS::validEndpoint($badEndpoint),'invalid cached Station port is rejected');
check(DubDNS::matchDevice(array('aabbccdd-0011'=>$endpoint),'AABBCCDD-0011')!==null && DubDNS::matchDevice(array('aabbccdd-0011'=>$endpoint),'DEADBEEF-0011')===null,'hexadecimal identity casing is tolerated without selecting a different speaker');

echo 'TOTAL '.$checks." passed\n";
