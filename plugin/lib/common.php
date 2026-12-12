<?php
define('DUB_VERSION','3.2.3-test1');
/* PHP 5.3 compatible. Never pass credentials to a shell or a logger. */
function dub_get($a, $k, $default = null) { return is_array($a) && isset($a[$k]) ? $a[$k] : $default; }
function dub_json($raw) {
    if(!is_string($raw)) throw new Exception('json_invalid');
    // Dune's 32-bit PHP 5.3 saturates large JSON integers. Scan tokens without
    // PCRE: a repeated string regex can exhaust the firmware's native stack
    // on long appState/history strings, before PHP can report an error.
    $length=strlen($raw); $cursor=0; $copied=0; $safe='';
    while($cursor<$length) {
        $ch=$raw[$cursor];
        if($ch==='"') {
            $cursor++;
            while($cursor<$length) {
                // Skip a run in C; escaped bytes are kept unchanged for json_decode.
                $cursor+=strcspn($raw, "\\\"", $cursor);
                if($cursor>=$length) break;
                if($raw[$cursor]==='\\') $cursor+=2;
                else { $cursor++; break; }
            }
            continue;
        }
        $code=ord($ch);
        if($ch==='-' || ($code>=48 && $code<=57)) {
            $start=$cursor; $digits=$cursor+($ch==='-'?1:0);
            $count=$digits<$length?strspn($raw,'0123456789',$digits):0;
            $end=$digits+$count;
            if($count>=10 && $raw[$digits]!=='0') {
                $before=$start-1; $after=$end;
                while($before>=0 && strpos(" \t\r\n",$raw[$before])!==false) $before--;
                while($after<$length && strpos(" \t\r\n",$raw[$after])!==false) $after++;
                // Integers only: leave decimals/exponents and invalid syntax
                // untouched, so json_decode still rejects malformed JSON.
                if($before>=0 && strpos(':,[',$raw[$before])!==false &&
                   $after<$length && strpos(',}]',$raw[$after])!==false) {
                    $safe.=substr($raw,$copied,$start-$copied).'"'.substr($raw,$start,$end-$start).'"';
                    $copied=$end;
                }
            }
            $cursor=$end>$cursor?$end:$cursor+1;
            continue;
        }
        $cursor++;
    }
    $safe.=substr($raw,$copied);
    $v=json_decode($safe,true);
    if(!is_array($v)) throw new Exception('json_invalid');
    return $v;
}
function dub_read($path, $default = array()) {
    clearstatcache();
    if (!is_file($path)) return $default;
    try { return dub_json(file_get_contents($path)); } catch (Exception $e) { return $default; }
}
function dub_dir($path) {
    if (!is_dir($path) && !@mkdir($path, 0700, true)) throw new Exception('storage_unavailable');
    @chmod($path, 0700);
}
function dub_write($path, $value, $durable = false) {
    $tmp = $path . '.' . getmypid() . '.new';
    $f = @fopen($tmp, 'wb');
    if (!$f) throw new Exception('storage_write');
    @chmod($tmp, 0600);
    $raw = is_string($value) ? $value : json_encode($value);
    $ok = fwrite($f, $raw); fflush($f);
    if (function_exists('fsync')) @fsync($f);
    fclose($f);
    if ($ok !== strlen($raw) || !@rename($tmp, $path)) { @unlink($tmp); throw new Exception('storage_write'); }
    @chmod($path, 0600);
    if ($durable) dub_sync();
}
function dub_sync() { if(DIRECTORY_SEPARATOR==='/') @exec('sync >/dev/null 2>&1'); }
function dub_config_patch($data,$changes) {
    $f=@fopen($data.'/config.lock','c'); if(!$f || !flock($f,LOCK_EX)) throw new Exception('config_lock');
    @chmod($data.'/config.lock',0600);
    $c=dub_read($data.'/config.json',array('autostart'=>true,'station'=>''));
    foreach($changes as $k=>$v) $c[$k]=$v;
    dub_write($data.'/config.json',$c,true); flock($f,LOCK_UN); fclose($f); return $c;
}
function dub_random($n = 16) {
    $strong = false;
    $v = openssl_random_pseudo_bytes($n, $strong);
    if ($v === false || !$strong) throw new Exception('random_unavailable');
    return bin2hex($v);
}
function dub_media_text($text,$fallback='') {
    if(!is_string($text)) return $fallback;
    $text=mb_substr($text,0,240,'UTF-8');
    $text=trim(str_replace(array("\r","\n","\0"),array(' ',' ',''),$text));
    // API payloads/URLs are not display metadata and must never become captions.
    if($text==='' || strpos($text,'://')!==false) return $fallback;
    return $text;
}
function dub_media_title($player) {
    $radio=dub_get($player,'type')==='FmRadio';
    $title=dub_media_text(dub_get($player,'title',''),$radio?'Радио':'Музыка');
    $artist=dub_media_text(dub_get($player,'subtitle',''));
    return !$radio && $artist!=='' && $artist!==$title?$artist.' — '.$title:$title;
}
function dub_private_media_url($url) {
    $parts=explode('|||dune_params|||',$url,2);$params=array();
    if(isset($parts[1]))foreach(explode(',',$parts[1]) as $param) {
        $key=explode(':',$param,2);
        if($param!=='' && !in_array($key[0],array('show_in_recent','save_watch_history'),true))$params[]=$param;
    }
    $params[]='show_in_recent:0';$params[]='save_watch_history:0';
    return $parts[0].'|||dune_params|||'.implode(',',$params);
}
function dub_playlist_body($lease,$url) {
    $duration=(int)dub_get($lease,'duration',-1); if($duration<=0 || $duration>86400) $duration=-1;
    return "#EXTM3U\n#EXTINF:".$duration.','.dub_media_text(dub_get($lease,'title',''),'Музыка')."\n".dub_private_media_url($url)."\n";
}
function dub_is_loopback($addr) {
    if(!is_string($addr) || strlen($addr)>64) return false;
    $addr=strtolower($addr);
    if(substr($addr,0,1)==='[' && substr($addr,-1)===']') $addr=substr($addr,1,-1);
    return in_array($addr,array('127.0.0.1','::1','::ffff:127.0.0.1','0:0:0:0:0:0:0:1','0:0:0:0:0:ffff:7f00:1'),true);
}
function dub_status_error($bridgeError,$statusError) {
    // Account background warnings must not hide a player failure.
    if($bridgeError!=='' && !in_array($bridgeError,array('service_ready','bridge_waiting','player_starting','player_started','station_play','station_pause','volume_restored'),true)) return $bridgeError;
    return $statusError!==''?$statusError:$bridgeError;
}
function dub_track_id($value) { return is_scalar($value) && preg_match('/^\d+(?::\d+)?$/',(string)$value)?(string)$value:''; }
function dub_uuid() { $s = dub_random(); return substr($s,0,8).'-'.substr($s,8,4).'-4'.substr($s,13,3).'-a'.substr($s,17,3).'-'.substr($s,20); }
function dub_control_dir() {
    $explicit=getenv('DUB_CONTROL');
    return $explicit?$explicit:(string)getenv('FS_PREFIX').'/config/plugins_data/yandex_dune_bridge/daemon';
}
function dub_paths($data = null, $tmp = null) {
    $prefix = (string)getenv('FS_PREFIX');
    $route=dub_read($prefix.'/config/plugins_data/yandex_dune_bridge/paths.json');
    if(!$data && !empty($route['data'])) $data=$route['data'];
    if(!$tmp && !empty($route['tmp'])) $tmp=$route['tmp'];
    return array($data ? $data : $prefix.'/flashdata/plugins_data/yandex_dune_bridge',
                 $tmp ? $tmp : $prefix.'/tmp/plugins/yandex_dune_bridge');
}
function dub_diagnostic($tmp, $code, $format = '') {
    // Explicit allowlist: never log exception messages, URLs, payloads, names or HTTP bodies.
    $codes = array('service_ready','service_stopped','runtime_missing','network_retry','login_failed','login_ok',
        'station_connected','station_lost','cloud_connected','bridge_waiting','bridge_disconnected','player_busy',
        'player_starting','player_started','player_failed','ownership_lost','restore_pending','volume_restored',
        'unsupported_content','stream_failed','station_pause','station_play','track_changed','scenario_connect','scenario_disconnect','player_closed');
    if (!in_array($code, $codes, true)) $code = 'network_retry';
    if(!in_array($format,array('flac-mp4','flac','aac-mp4','mp3','m3u8'),true))$format='';
    dub_debug('bridge_event',array('code'=>$code,'format'=>$format));
}
function dub_png_chunk($type,$s) { return pack('N',strlen($s)).$type.$s.pack('N',crc32($type.$s)); }
function dub_qr_png($link,$dest,$vendor) {
    require_once $vendor;
    if (strlen($link)>1500) throw new Exception('qr_too_large');
    $qr = QRCode::getMinimumQRCode($link, QR_ERROR_CORRECT_LEVEL_M);
    $n=$qr->getModuleCount(); $scale=max(2,(int)floor(420/($n+8))); $size=($n+8)*$scale;
    $raw='';
    for($y=0;$y<$size;$y++) { $raw.="\0";
        for($x=0;$x<$size;$x++) { $row=(int)floor($y/$scale)-4; $col=(int)floor($x/$scale)-4;
            $raw.=($row>=0 && $col>=0 && $row<$n && $col<$n && $qr->isDark($row,$col))?"\0":"\1";
        }
    }
    $png="\x89PNG\r\n\x1a\n".dub_png_chunk('IHDR',pack('NNCCCCC',$size,$size,8,3,0,0,0));
    $png.=dub_png_chunk('PLTE',"\0\0\0\xff\xff\xff").dub_png_chunk('IDAT',gzcompress($raw,9)).dub_png_chunk('IEND','');
    dub_write($dest,$png);
}

require_once dirname(__FILE__).'/debug.php';

// An exact live worker identity is required before skipping a launcher call.
function dub_service_current($status,$root,$cmdline,$now=null) {
    if($now===null)$now=time();
    $updated=(int)dub_get($status,'updated',0);
    if(empty($status['service']) || dub_get($status,'version')!==DUB_VERSION || $updated<$now-20 || $updated>$now+2 || !is_string($cmdline))return false;
    $args=explode("\0",$cmdline);
    if(!in_array(basename(dub_get($args,0,'')),array('php-cgi','libxxx_php-cgi.so'),true))return false;
    for($i=1;$i<count($args);$i++)if($args[$i-1]==='-f' && $args[$i]===$root.'/service.php')return true;
    return false;
}
