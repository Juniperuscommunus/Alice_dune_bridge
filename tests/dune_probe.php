<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));
require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php'; require $base.'/plugin/lib/bridge.php';
$checks=0;
function check($ok,$name) { global $checks; if(!$ok) { fwrite(STDERR,'FAIL '.$name."\n"); exit(1); } $checks++; echo 'PASS '.$name."\n"; }
function response($s) { $xml='<command_result>'; foreach($s as $k=>$v) $xml.='<param name="'.$k.'" value="'.htmlspecialchars($v,ENT_QUOTES,'UTF-8').'"/>'; return $xml.'</command_result>'; }
$valid=array('command_status'=>'ok','protocol_version'=>'6','product_id'=>'tv188b','firmware_version'=>'261021_0117_r25','player_state'=>'navigator');
$result=DubDune::assess(DubDune::parseResponse(response($valid),'status'));
check($result['code']==='DUNE_READY','documented XML fields pass the compatibility probe');
$snapshot=$valid; unset($snapshot['command_status']);
check(DubDune::parseResponse(response($snapshot),'status')===$snapshot,'read-only status snapshot does not require a command execution marker');
try { DubDune::parseResponse(response($snapshot),'playback_action'); $failed=false; } catch(Exception $e) { $failed=true; }
check($failed,'mutating commands still require explicit success or timeout');
$s=$valid; $s['command_status']='failed';
try { DubDune::parseResponse(response($s),'status'); $failed=false; } catch(Exception $e) { $failed=true; }
check($failed,'explicit failed status is never accepted');
$s=$valid; $s['product_id']='tv999x'; $r=DubDune::assess($s); check($r['code']==='DUNE_READY','unknown model admitted by actual capabilities');
$s=$valid; unset($s['product_id']); $r=DubDune::assess($s); check($r['code']==='DUNE_READY','missing product ID does not block capable Dune');
$s=$valid; $s['firmware_version']='261021_0117_r21'; $r=DubDune::assess($s); check($r['code']==='DUNE_FIRMWARE_OLD','firmware below r22 stays blocked');
$s=$valid; $s['firmware_version']='unknown'; $r=DubDune::assess($s); check($r['code']==='DUNE_FIRMWARE_FORMAT','unrecognized firmware branch stays blocked');
$s=$valid; unset($s['firmware_version']); $r=DubDune::assess($s); check($r['code']==='DUNE_FIRMWARE_MISSING','missing firmware has its own reason');
$s=$valid; $s['protocol_version']='4'; $r=DubDune::assess($s); check($r['code']==='DUNE_PROTOCOL_OLD','protocol below five stays blocked');
$ok=true; foreach(array('tv989a','tv688a','tv689a','tv788a','tv388a','tv288b','tv188b','tv188a') as $id) { $s=$valid; $s['product_id']=$id; $r=DubDune::assess($s); $ok=$ok && $r['code']==='DUNE_READY'; }
check($ok,'eight target identifiers are accepted by the classifier without claiming hardware validation');
class DuneProbeHttpFixture { public $error=null,$body='',$calls=array(); function request($method,$url) { $this->calls[]=array($method,$url); if($this->error) throw $this->error; return $this->body; } }
$dir=isset($argv[1])?$argv[1]:sys_get_temp_dir().'/dub-probe-'.getmypid(); dub_dir($dir);
$d=new DubDune($dir,$base.'/plugin'); $h=new DuneProbeHttpFixture(); $d->http=$h;
$h->error=new DubHttpException(403,0); $r=$d->probe(); check($r['code']==='DUNE_HTTP_403','local HTTP refusal is distinct from model validation');
$h->error=new DubHttpException(0,28); $r=$d->probe(); check($r['code']==='DUNE_HTTP_TIMEOUT','local timeout is distinct from firmware rejection');
$h->error=null; $h->body='<html>synthetic secret</html>'; $r=$d->probe(); check($r['code']==='DUNE_XML_INVALID' && strpos(json_encode($r),'secret')===false,'unexpected HTTP content never leaks into diagnostics');
$h->body=response($snapshot); $r=$d->probe(); parse_str(parse_url($h->calls[count($h->calls)-1][1],PHP_URL_QUERY),$q);
check($r['code']==='DUNE_READY' && $q['cmd']==='status' && !isset($q['media_url']),'probe only reads status and never starts or stops playback');
check(dub_station_error(new Exception('station_not_found'),'discovery')==='STATION_NOT_FOUND' && dub_station_error(new Exception('ws_handshake'),'socket')==='STATION_WSS_HANDSHAKE','discovery and local WebSocket failures remain distinguishable');
check(dub_station_error(new Exception('token=synthetic-secret'),'socket')==='STATION_INTERNAL','unrecognized Station errors do not leak exception messages');
check(DubDune::safeIdentity('https://signed.example/?token=secret')==='','identity diagnostics reject URL-shaped payloads');
echo 'TOTAL '.$checks." Dune probe checks passed\n";
