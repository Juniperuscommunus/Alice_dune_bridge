<?php
/* Minimal RFC 6455 client. All connections live in the background process. */
class DubWebSocket {
    public $s,$buffer='',$fragment='',$fragmentOp=0,$lastRead,$lastPing,$pingInterval=25;
    function __construct($url,$ca,$local=false,$cookie='',$options=array()) {
        $p=parse_url($url); if(!$p || dub_get($p,'scheme')!=='wss') throw new Exception('ws_url');
        $host=$p['host']; $port=dub_get($p,'port',443);
        $extra=self::extraHeaders($options);if(isset($options['ping_interval'])) $this->pingInterval=(float)$options['ping_interval'];
        if($local && !filter_var($host,FILTER_VALIDATE_IP)) throw new Exception('ws_local');
        // PHP 5.3 CN_match ignores SAN; the explicit certMatches check below
        // validates DNS identity after the CA-verified handshake, before HTTP.
        $ssl=array('verify_peer'=>!$local,'verify_peer_name'=>!$local,'allow_self_signed'=>$local,
            'cafile'=>$ca,'peer_name'=>$host,'SNI_enabled'=>true,'SNI_server_name'=>$host,'capture_peer_cert'=>true);
        $ctx=stream_context_create(array('ssl'=>$ssl)); $errno=0; $err='';
        $this->s=@stream_socket_client('ssl://'.$host.':'.$port,$errno,$err,4,STREAM_CLIENT_CONNECT,$ctx);
        if(!$this->s) throw new Exception('ws_connect');
        stream_set_timeout($this->s,4);
        if(!$local) {
            // PHP 5.3 has no reliable modern verify_peer_name; verify SAN/CN explicitly too.
            $opts=stream_context_get_options($this->s);
            $cert=openssl_x509_parse($opts['ssl']['peer_certificate']);
            if(!self::certMatches($cert,$host)) { $this->close(); throw new Exception('ws_certificate'); }
        }
        $key=base64_encode(pack('H*',dub_random()));
        $path=dub_get($p,'path','/'); if($path==='') $path='/'; if(isset($p['query'])) $path.='?'.$p['query'];
        $req="GET ".$path." HTTP/1.1\r\nHost: ".$host.':'.$port."\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Key: ".$key."\r\nSec-WebSocket-Version: 13\r\n";
        if($cookie!=='') $req.='Cookie: '.$cookie."\r\n";
        $req.=$extra;
        $this->writeAll($req."\r\n"); $h='';
        while(strpos($h,"\r\n\r\n")===false) { $b=fread($this->s,2048); if($b===false || $b==='') throw new Exception('ws_handshake'); $h.=$b; if(strlen($h)>32768) throw new Exception('ws_header'); }
        $split=explode("\r\n\r\n",$h,2); $this->buffer=$split[1];
        if(!preg_match('~^HTTP/1\.[01] 101 ~',$split[0]) || !preg_match('/Sec-WebSocket-Accept:\s*([^\r\n]+)/i',$split[0],$m) || trim($m[1])!==base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11',true))) { preg_match('~^HTTP/1\.[01] ([0-9]{3}) ~',$split[0],$status);$code=isset($status[1])?(int)$status[1]:0;$this->close();throw new Exception('ws_handshake',$code); }
        if(!empty($options['protocols']) && preg_match('/Sec-WebSocket-Protocol:\s*([^\r\n]+)/i',$split[0],$sp) && !in_array(trim($sp[1]),(array)dub_get($options,'protocols',array()),true)) { $this->close();throw new Exception('ws_protocol'); }
        stream_set_blocking($this->s,false); $this->lastRead=microtime(true); $this->lastPing=$this->lastRead;
    }
    static function extraHeaders($options) {
        if(isset($options['ping_interval']) && ((!is_int($options['ping_interval']) && !is_float($options['ping_interval'])) || $options['ping_interval']<1 || $options['ping_interval']>60)) throw new Exception('ws_headers');
        $raw='';$seen=array();
        foreach((array)dub_get($options,'headers',array()) as $header) {
            if(!is_string($header) || strlen($header)>16384 || preg_match('/[\r\n\x00]/',$header) || strpos($header,':')===false) throw new Exception('ws_headers');
            $parts=explode(':',$header,2);$name=strtolower(trim($parts[0]));
            if(!in_array($name,array('origin','authorization'),true) || isset($seen[$name])) throw new Exception('ws_headers');
            $seen[$name]=true;$raw.=$header."\r\n";
        }
        $protocols=(array)dub_get($options,'protocols',array());
        if(count($protocols)>3) throw new Exception('ws_headers');
        foreach($protocols as $protocol) if(!is_string($protocol) || !preg_match('/^[A-Za-z0-9%._~-]{1,16384}$/D',$protocol)) throw new Exception('ws_headers');
        if($protocols) $raw.='Sec-WebSocket-Protocol: '.implode(', ',$protocols)."\r\n";
        return $raw;
    }
    static function certMatches($cert,$host) {
        $names=array(); $san=dub_get(dub_get($cert,'extensions',array()),'subjectAltName','');
        foreach(explode(',',$san) as $s) if(strpos(trim($s),'DNS:')===0) $names[]=substr(trim($s),4);
        if(!$names) $names[]=dub_get(dub_get($cert,'subject',array()),'CN','');
        foreach($names as $n) { $n=strtolower($n); $h=strtolower($host);
            if($n===$h || (strpos($n,'*.')===0 && strpos($h,'.')!==false && substr($h,strpos($h,'.'))===substr($n,1))) return true;
        } return false;
    }
    function writeAll($raw) {
        $off=0; $deadline=microtime(true)+2;
        while($off<strlen($raw)) { $n=@fwrite($this->s,substr($raw,$off));
            if($n===false || microtime(true)>$deadline) throw new Exception('ws_write');
            if($n===0) { usleep(10000); continue; } $off+=$n;
        }
    }
    function sendFrame($data,$op=1) {
        $n=strlen($data); $head=chr(128|$op);
        if($n<126) $head.=chr(128|$n); elseif($n<65536) $head.=chr(254).pack('n',$n); else $head.=chr(255).pack('NN',0,$n);
        $mask=pack('H*',dub_random(4)); $body=''; for($i=0;$i<$n;$i++) $body.=$data[$i]^$mask[$i%4];
        $this->writeAll($head.$mask.$body);
    }
    function send($data) { dub_debug('station_command',array('command'=>dub_get(dub_get($data,'payload',array()),'command',dub_get($data,'command','message')))); $this->sendFrame(json_encode($data)); }
    function poll() {
        if(!$this->s || feof($this->s)) throw new Exception('ws_closed');
        $s=@fread($this->s,65536); if($s===false) throw new Exception('ws_read'); $this->buffer.=$s;
        if(strlen($this->buffer)>2097152) throw new Exception('ws_large');
        $messages=array();
        while(strlen($this->buffer)>=2) {
            $b0=ord($this->buffer[0]); $b1=ord($this->buffer[1]); $op=$b0&15; $fin=($b0&128)!==0; $n=$b1&127; $pos=2;
            if(($b0&112)!==0 || ($b1&128)!==0) throw new Exception('ws_frame');
            if($n===126) { if(strlen($this->buffer)<4) break; $v=unpack('nlen',substr($this->buffer,2,2)); $n=$v['len']; $pos=4; }
            elseif($n===127) { if(strlen($this->buffer)<10) break; $v=unpack('Nhi/Nlo',substr($this->buffer,2,8)); if($v['hi']!==0 || $v['lo']>1048576) throw new Exception('ws_large'); $n=$v['lo']; $pos=10; }
            if($n>1048576) throw new Exception('ws_large');
            if($op>=8 && (!$fin || $n>125)) throw new Exception('ws_control');
            if(strlen($this->buffer)<$pos+$n) break;
            $data=substr($this->buffer,$pos,$n); $this->buffer=substr($this->buffer,$pos+$n); $this->lastRead=microtime(true);
            if($op===8) throw new Exception('ws_closed');
            if($op===9) { $this->sendFrame($data,10); continue; } if($op===10) continue;
            if($op===0) { if(!$this->fragmentOp) throw new Exception('ws_fragment'); $this->fragment.=$data; if(strlen($this->fragment)>1048576) throw new Exception('ws_large'); if($fin) { if($this->fragmentOp===1) $messages[]=dub_json($this->fragment); $this->fragment=''; $this->fragmentOp=0; } }
            elseif($op===1 || $op===2) { if($this->fragmentOp) throw new Exception('ws_fragment'); if($fin) { if($op===1) $messages[]=dub_json($data); } else { $this->fragment=$data; $this->fragmentOp=$op; } }
            else throw new Exception('ws_opcode');
        }
        if(microtime(true)-$this->lastPing>$this->pingInterval) { $this->sendFrame('',9); $this->lastPing=microtime(true); }
        if(microtime(true)-$this->lastRead>75) throw new Exception('ws_stale');
        return $messages;
    }
    function close() { if(is_resource($this->s)) @fclose($this->s); $this->s=null; }
}
class DubMDNSUdp {
    public static $last=array();
    public $socket=null,$backend='none';
    function __construct($forceStream=false) {
        self::$last=array('backend'=>'none','socket_state'=>'unavailable','socket_errno'=>0,'stream_state'=>'not_tried','stream_errno'=>0,'ttl_255'=>false);
        $native=true;
        foreach(array('socket_create','socket_bind','socket_set_nonblock','socket_sendto','socket_recvfrom','socket_close','socket_last_error') as $f) if(!function_exists($f)) $native=false;
        if($native && !$forceStream) {
            // Protocol 0 selects UDP for SOCK_DGRAM; no dependency on SOL_UDP.
            $s=@socket_create(defined('AF_INET')?constant('AF_INET'):2,defined('SOCK_DGRAM')?constant('SOCK_DGRAM'):2,0);
            self::$last['socket_state']='create_failed';
            if($s!==false && $s!==null) {
                $bound=@socket_bind($s,'0.0.0.0',0);
                if($bound && @socket_set_nonblock($s)) {
                    if(function_exists('socket_set_option')) self::$last['ttl_255']=(bool)@socket_set_option($s,defined('IPPROTO_IP')?constant('IPPROTO_IP'):0,defined('IP_MULTICAST_TTL')?constant('IP_MULTICAST_TTL'):33,255);
                    $this->socket=$s; $this->backend='sockets'; self::$last['backend']='sockets'; self::$last['socket_state']='ready'; return;
                }
                self::$last['socket_state']=$bound?'nonblock_failed':'bind_failed'; self::$last['socket_errno']=(int)@socket_last_error($s); @socket_close($s);
            } else self::$last['socket_errno']=(int)@socket_last_error();
        }
        // An unconnected, ephemeral UDP stream receives unicast responses from
        // the Station's address, rather than filtering for the multicast address.
        foreach(array('stream_socket_server','stream_socket_sendto','stream_socket_recvfrom','stream_set_blocking') as $f) if(!function_exists($f)) {
            self::$last['stream_state']='unavailable'; throw new Exception('mdns_socket');
        }
        if(!defined('STREAM_SERVER_BIND')) { self::$last['stream_state']='unavailable'; throw new Exception('mdns_socket'); }
        $errno=0; $message='';
        $s=@stream_socket_server('udp://0.0.0.0:0',$errno,$message,STREAM_SERVER_BIND);
        self::$last['stream_errno']=(int)$errno;
        if(!$s) { self::$last['stream_state']='bind_failed'; throw new Exception('mdns_socket'); }
        if(!@stream_set_blocking($s,0)) { fclose($s); self::$last['stream_state']='nonblock_failed'; throw new Exception('mdns_socket'); }
        $this->socket=$s; $this->backend='stream'; self::$last['backend']='stream'; self::$last['stream_state']='ready';
    }
    function send($packet,$host='224.0.0.251',$port=5353) {
        if($this->backend==='sockets') $n=@socket_sendto($this->socket,$packet,strlen($packet),0,$host,$port);
        else $n=@stream_socket_sendto($this->socket,$packet,0,$host.':'.$port);
        if($n!==strlen($packet)) {
            if($this->backend==='sockets') { self::$last['socket_state']='send_failed'; self::$last['socket_errno']=(int)@socket_last_error($this->socket); }
            else self::$last['stream_state']='send_failed';
            throw new Exception('mdns_send');
        }
    }
    function receive() {
        $packet=''; $from=''; $port=0;
        if($this->backend==='sockets') { $n=@socket_recvfrom($this->socket,$packet,65535,0,$from,$port); return $n>0?$packet:''; }
        $packet=@stream_socket_recvfrom($this->socket,65535,0,$from); return is_string($packet)?$packet:'';
    }
    function close() {
        if($this->socket!==null) { if($this->backend==='sockets') @socket_close($this->socket); else @fclose($this->socket); $this->socket=null; }
    }
    function __destruct() { $this->close(); }
}
class DubDNS {
    public static $last=array();
    static function name($s,&$pos,$depth=0) {
        if($depth>16) throw new Exception('dns_pointer'); $out=array(); $n=strlen($s);
        for($steps=0;$steps<128;$steps++) {
            if($pos>=$n) throw new Exception('dns_truncated'); $len=ord($s[$pos++]);
            if($len===0) return implode('.',$out).'.';
            if(($len&192)===192) { if($pos>=$n) throw new Exception('dns_truncated'); $target=(($len&63)<<8)|ord($s[$pos++]); $out[]=rtrim(self::name($s,$target,$depth+1),'.'); return implode('.',$out).'.'; }
            if($len>63 || $pos+$len>$n) throw new Exception('dns_label'); $out[]=substr($s,$pos,$len); $pos+=$len;
        } throw new Exception('dns_long');
    }
    static function query($name,$type) {
        $s=pack('nnnnnn',0,0,1,0,0,0); foreach(explode('.',rtrim($name,'.')) as $p) $s.=chr(strlen($p)).$p;
        return $s."\0".pack('nn',$type,32769); // QU: unicast responses; works without multicast listener privileges.
    }
    static function parse($s,&$cache) {
        if(strlen($s)<12) return; $h=unpack('nid/nflags/nq/na/nns/nar',substr($s,0,12)); $pos=12;
        if($h['q']+$h['a']+$h['ns']+$h['ar']>200) return;
        for($i=0;$i<$h['q'];$i++) { self::name($s,$pos); $pos+=4; }
        for($i=0;$i<$h['a']+$h['ns']+$h['ar'];$i++) {
            $name=strtolower(self::name($s,$pos)); if($pos+10>strlen($s)) throw new Exception('dns_truncated');
            $r=unpack('ntype/nclass/Nttl/nlen',substr($s,$pos,10)); $pos+=10; $end=$pos+$r['len']; if($end>strlen($s)) throw new Exception('dns_truncated');
            if($r['ttl']===0) { unset($cache[$name]); $pos=$end; continue; }
            if($r['type']===1 && $r['len']===4) { $v=unpack('C4',substr($s,$pos,4)); $cache[$name]['ip']=implode('.',array_values($v)); }
            elseif($r['type']===12) { $at=$pos; $cache[strtolower(self::name($s,$at))]['service']=true; }
            elseif($r['type']===33 && $r['len']>=6) { $v=unpack('npriority/nweight/nport',substr($s,$pos,6)); $at=$pos+6; $cache[$name]['port']=$v['port']; $cache[$name]['target']=strtolower(self::name($s,$at)); }
            elseif($r['type']===16) { $at=$pos; while($at<$end) { $n=ord($s[$at++]); if($at+$n>$end) break; $v=explode('=',substr($s,$at,$n),2); if(count($v)===2) $cache[$name]['txt'][$v[0]]=$v[1]; $at+=$n; } }
            $pos=$end;
        }
    }
    static function canonicalId($id) {
        $id=trim((string)$id);
        return preg_match('/^[a-fA-F0-9-]{8,128}$/D',$id)?strtolower($id):$id;
    }
    static function matchDevice($devices,$wanted) {
        if(isset($devices[$wanted])) return $devices[$wanted];
        $key=self::canonicalId($wanted);
        foreach($devices as $id=>$device) if(self::canonicalId($id)===$key) return $device;
        return null;
    }
    static function identityDiagnostic($devices,$wanted,$platform) {
        $key=self::canonicalId($wanted);$rows=array();
        foreach($devices as $id=>$d) {
            $candidate=self::canonicalId($id);
            $rows[]=array('sha256'=>substr(hash('sha256',$candidate),0,16),'length'=>strlen($candidate),
                'matches'=>$candidate===$key,'same_platform'=>dub_get($d,'platform','')===$platform,
                'platform'=>dub_get($d,'platform',''),'endpoint_valid'=>self::validEndpoint($d),
                'separator_only_difference'=>preg_match('/^[a-f0-9-]+$/D',$key) && preg_match('/^[a-f0-9-]+$/D',$candidate) && str_replace('-','',$key)===str_replace('-','',$candidate));
        }
        return array('code'=>'STATION_DISCOVERY_IDENTITY','expected'=>array('sha256'=>substr(hash('sha256',$key),0,16),'length'=>strlen($key),'platform'=>$platform),
            'devices'=>count($devices),'matched'=>self::matchDevice($devices,$wanted)!==null,'candidates'=>$rows);
    }
    static function validEndpoint($d) {
        $ip=dub_get($d,'host',''); $p=explode('.',$ip);
        if(count($p)!==4) return false;
        foreach($p as $part) if(!preg_match('/^[0-9]{1,3}$/D',$part) || (int)$part>255 || (string)(int)$part!==$part) return false;
        return ($p[0]==='10' || ($p[0]==='192' && $p[1]==='168') || ($p[0]==='172' && (int)$p[1]>=16 && (int)$p[1]<=31) || ($p[0]==='169' && $p[1]==='254')) &&
            (int)dub_get($d,'port',0)>0 && (int)$d['port']<65536 && isset($d['device_id'],$d['platform']);
    }
    static function configuredHint($config,$station) {
        $host=dub_get(dub_get($config,'station_ips',array()),dub_get($station,'id',''),'');
        $info=dub_get($station,'quasar_info',array());
        $hint=array('host'=>$host,'port'=>1961,'device_id'=>dub_get($info,'device_id',''),'platform'=>dub_get($info,'platform',''));
        return $hint['device_id']!=='' && $hint['platform']!=='' && self::validEndpoint($hint)?$hint:array();
    }
    static function discover($seconds=4,$wanted='',$hint=array()) {
        $all=array(); self::$last=array('devices'=>0,'matched'=>false,'packets'=>0,'attempts'=>0);
        foreach(array(false,true) as $stream) {
            $udp=null;
            try {
                $udp=new DubMDNSUdp($stream); self::$last['attempts']++;
                $out=self::collect($udp,$seconds/2,$wanted,$hint); foreach($out as $id=>$d) $all[$id]=$d;
                $udp->close();
            } catch(Exception $e) { if($udp) $udp->close(); if($stream && !$all) throw $e; }
            if($wanted!=='' && self::matchDevice($all,$wanted)) break;
            if($wanted==='' && $all) break;
        }
        self::$last['devices']=count($all); self::$last['matched']=$wanted!=='' && self::matchDevice($all,$wanted)!==null;
        return $all;
    }
    static function collect($udp,$seconds,$wanted='',$hint=array()) {
        $cache=array(); $sent=array(); $until=microtime(true)+$seconds; $ptrAt=0;
        $send=function($name,$type) use ($udp,$hint) {
            $packet=DubDNS::query($name,$type); $ok=false;
            try { $udp->send($packet); $ok=true; } catch(Exception $e) {}
            if(DubDNS::validEndpoint($hint)) { try { $udp->send($packet,$hint['host'],5353); $ok=true; } catch(Exception $e) {} }
            if(!$ok) throw new Exception('mdns_send');
        };
        while(microtime(true)<$until) {
            $now=microtime(true);
            if($now>=$ptrAt) { $send('_yandexio._tcp.local.',12); $ptrAt=$now+0.6; }
            for($i=0;$i<16;$i++) {
                $packet=$udp->receive(); if($packet==='') break;
                self::$last['packets']=(int)dub_get(self::$last,'packets',0)+1;
                try { self::parse($packet,$cache); } catch(Exception $e) {}
            }
            foreach($cache as $name=>$r) {
                if(isset($r['service'])) foreach(array(33,16) as $t) if(!isset($sent[$name.$t]) || $now-$sent[$name.$t]>0.6) { $send($name,$t); $sent[$name.$t]=$now; }
                if(isset($r['target']) && !isset($cache[$r['target']]['ip']) && (!isset($sent[$r['target']]) || $now-$sent[$r['target']]>0.6)) { $send($r['target'],1); $sent[$r['target']]=$now; }
            }
            if($wanted!=='') {
                $ready=self::devices($cache); if(self::matchDevice($ready,$wanted)) return $ready;
            }
            usleep(20000);
        }
        return self::devices($cache);
    }
    static function devices($cache) {
        $out=array();
        foreach($cache as $r) if(isset($r['txt']['deviceId'],$r['txt']['platform'],$r['target'],$r['port'],$cache[$r['target']]['ip'])) {
            $out[$r['txt']['deviceId']]=array('device_id'=>$r['txt']['deviceId'],'platform'=>$r['txt']['platform'],'host'=>$cache[$r['target']]['ip'],'port'=>$r['port']);
        }
        return $out;
    }

}
function dub_pb_varint($s,&$p) {
    $v=0.0; $factor=1.0;
    for($i=0;$i<10;$i++) { if($p>=strlen($s)) throw new Exception('pb_short'); $b=ord($s[$p++]); $v+=($b&127)*$factor; if(!($b&128)) return $v; $factor*=128; }
    throw new Exception('pb_varint');
}
function dub_pb_fields($s) {
    $p=0; $out=array();
    while($p<strlen($s)) {
        $tag=dub_pb_varint($s,$p); $field=(int)floor($tag/8); $wire=((int)$tag)&7; if(!$field) throw new Exception('pb_tag');
        if($wire===0) $v=dub_pb_varint($s,$p);
        elseif($wire===1 || $wire===5 || $wire===2) { $n=$wire===2?dub_pb_varint($s,$p):($wire===1?8:4); if($n>1048576 || $p+$n>strlen($s)) throw new Exception('pb_short'); $v=substr($s,$p,(int)$n); $p+=(int)$n; }
        else throw new Exception('pb_wire');
        $out[$field]=$v;
    } return $out;
}
function dub_radio($data) {
    // AlexxIT utils.get_radio_info: appState[6][3][7] -> scenario_meta.queue_item[7][1].
    $s=base64_decode($data['extra']['appState'],true); if($s===false) throw new Exception('radio_state');
    foreach(array(6,3,7) as $tag) { $f=dub_pb_fields($s); if(!isset($f[$tag])) throw new Exception('radio_state'); $s=$f[$tag]; }
    $meta=dub_json($s); $s=base64_decode($meta['scenario_meta']['queue_item'],true);
    foreach(array(7,1) as $tag) { $f=dub_pb_fields($s); if(!isset($f[$tag])) throw new Exception('radio_state'); $s=$f[$tag]; }
    dub_safe_upstream($s); return array('url'=>$s,'codec'=>'m3u8');
}
