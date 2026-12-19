<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
require dirname(__FILE__).'/../plugin/lib/common.php';
require dirname(__FILE__).'/../plugin/lib/wire.php';
function dns10name($name){$out='';foreach(explode('.',rtrim($name,'.'))as$p)$out.=chr(strlen($p)).$p;return $out."\0";}
function dns10record($name,$type,$body){return dns10name($name).pack('nnNn',$type,1,120,strlen($body)).$body;}
function dns10answer($id){
    $name='midi._yandexio._tcp.local.';$target='midi.local.';$txt='';
    foreach(array('deviceId='.$id,'platform=cucumber')as$v)$txt.=chr(strlen($v)).$v;
    return pack('nnnnnn',0,33792,0,3,0,0).dns10record($name,33,pack('nnn',0,0,1961).dns10name($target)).dns10record($name,16,$txt).dns10record($target,1,pack('C4',192,168,1,13));
}
// Replay a LAN where other columns answer multicast, but the wanted Midi
// answers only the query addressed directly to its IP. All parsing is real PHP.
class Mdns10Fixture {
    public $pending=array(),$destinations=array(),$sentOther=false,$sentWanted=false,$wrong=false;
    function send($packet,$host='224.0.0.251',$port=5353){
        $this->destinations[]=$host;
        if($host==='224.0.0.251' && !$this->sentOther){$this->pending[]=dns10answer('other-00000001');$this->sentOther=true;}
        if($host==='192.168.1.13' && !$this->sentWanted){$this->pending[]=dns10answer($this->wrong?'other-00000001':'wanted00000001');$this->sentWanted=true;}
    }
    function receive(){return $this->pending?array_shift($this->pending):'';}
}
$station=array('id'=>'cloud-a','quasar_info'=>array('device_id'=>'wanted00000001','platform'=>'cucumber'));
$config=array('station_ips'=>array('cloud-a'=>'192.168.1.13'));
$hint=DubDNS::configuredHint($config,$station);
if(!$hint || $hint['device_id']!=='wanted00000001')throw new Exception('manual address must retain selected identity');
$auto=new Mdns10Fixture();$devices=DubDNS::collect($auto,.08,$station['quasar_info']['device_id']);
if(count($devices)!==1 || DubDNS::matchDevice($devices,'wanted00000001'))throw new Exception('multicast-only failure not reproduced');
$direct=new Mdns10Fixture();$devices=DubDNS::collect($direct,.08,'wanted00000001',$hint);$match=DubDNS::matchDevice($devices,'wanted00000001');
if(!$match || $match['host']!=='192.168.1.13' || !in_array('192.168.1.13',$direct->destinations,true))throw new Exception('direct query did not recover exact Station');
$wrong=new Mdns10Fixture();$wrong->wrong=true;$devices=DubDNS::collect($wrong,.08,'wanted00000001',$hint);
if(DubDNS::matchDevice($devices,'wanted00000001'))throw new Exception('wrong Station at configured IP accepted');
$station['id']='cloud-b';if(DubDNS::configuredHint($config,$station))throw new Exception('address leaked to another Station');
foreach(array('8.8.8.8','127.0.0.1','192.168.1.13:1961','192.168.1.999','http://192.168.1.13','192.168.1.013')as$ip){
    $config['station_ips']['cloud-b']=$ip;if(DubDNS::configuredHint($config,$station))throw new Exception('invalid manual address accepted');
}
echo json_encode(array('passed'=>true,'multicast_failure_reproduced'=>true,'targeted_query_matches_identity'=>true,'wrong_identity_rejected'=>true))."\n";
