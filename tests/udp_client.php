<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
require dirname(dirname(__FILE__)).'/plugin/lib/common.php';
require dirname(dirname(__FILE__)).'/plugin/lib/wire.php';
// The fixture redirects only test traffic to loopback; production sends mDNS.
class FixtureMDNSUdp extends DubMDNSUdp {
    public $fixturePort,$destinations=array();
    function __construct($port) { $this->fixturePort=(int)$port; parent::__construct(); }
    function send($packet,$host='224.0.0.251',$port=5353) { $this->destinations[]=$host; parent::send($packet,'127.0.0.1',$this->fixturePort); }
}
$udp=null;
try {
    $udp=new FixtureMDNSUdp($argv[1]); $hint=isset($argv[2]) && $argv[2]==='hint'?array('host'=>'192.168.1.9','port'=>1961,'device_id'=>'synthetic-midi','platform'=>'yandexmidi'):array(); $devices=DubDNS::collect($udp,1.0,'',$hint); $udp->close();
    echo json_encode(array('devices'=>$devices,'diagnostic'=>DubMDNSUdp::$last,'destinations'=>$udp?$udp->destinations:array()));
} catch(Exception $e) {
    if($udp) $udp->close();
    echo json_encode(array('error'=>in_array($e->getMessage(),array('mdns_socket','mdns_send'),true)?$e->getMessage():'internal','diagnostic'=>DubMDNSUdp::$last));
}
