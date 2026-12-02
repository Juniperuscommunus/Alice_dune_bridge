<?php
/* PHP 5.3. Images are fetched by the preparation worker, never by the player.
 * No redirects, credentials, image URLs in tags, or runtime image encoders. */
define('DUB_COVER_MAX_BYTES',524288);
define('DUB_COVER_MAX_SIDE',600);
define('DUB_COVER_MIN_SIDE',320);
function dub_cover_displayable($info) {return dub_get($info,'width',0)>=DUB_COVER_MIN_SIDE && dub_get($info,'height',0)>=DUB_COVER_MIN_SIDE;}
function dub_cover_uri($player) {
    $url=dub_get(dub_get($player,'extra',array()),'coverURI','');
    if(!is_string($url) || strlen($url)>2048 || preg_match('/[\x00-\x20]/',$url)) return '';
    if($url!=='' && strpos($url,'://')===false) $url='https://'.$url;
    $parts=@parse_url($url);
    if(!$parts || dub_get($parts,'scheme')!=='https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return '';
    $host=strtolower(dub_get($parts,'host',''));
    if(!preg_match('/(?:^|\.)(?:yandex\.net|yandex\.ru|yastatic\.net)$/D',$host)) return '';
    $url=str_replace('%%','600x600',$url);
    return preg_replace('~/(?:[0-9]{1,4}x[0-9]{1,4}|orig)(?=\?|$)~','/600x600',$url);
}
function dub_picture_info($body) {
    $size=strlen($body); if($size<24 || $size>DUB_COVER_MAX_BYTES) return array();
    if(substr($body,0,8)==="\x89PNG\r\n\x1a\n") {
        $at=8; $dimensions=array(); $idat=false; $end=false; $compressed='';
        while($at+12<=$size) {
            $n=unpack('Nsize',substr($body,$at,4)); $n=$n['size'];
            if($n<0 || $n>$size-$at-12) return array();
            $kind=substr($body,$at+4,4); $chunk=substr($body,$at+4,4+$n);
            if(pack('N',crc32($chunk))!==substr($body,$at+8+$n,4)) return array();
            if($at===8 && ($kind!=='IHDR' || $n!==13)) return array();
            if($kind==='IHDR') {
                $dimensions=unpack('Nwidth/Nheight',substr($body,$at+8,8));
                $depth=ord($body[$at+16]); $color=ord($body[$at+17]);
                if(!in_array($depth,array(8,16),true) || !in_array($color,array(0,2,3,4,6),true) || ($color===3 && $depth!==8) || substr($body,$at+18,3)!=="\0\0\0") return array();
                if($dimensions['width']<1 || $dimensions['height']<1 || $dimensions['width']>DUB_COVER_MAX_SIDE || $dimensions['height']>DUB_COVER_MAX_SIDE) return array();
            }
            if(in_array($kind,array('acTL','fcTL','fdAT'),true)) return array();
            if($kind==='IDAT') { $idat=true; $compressed.=substr($body,$at+8,$n); }
            $at+=12+$n;
            if($kind==='IEND') { $end=$n===0 && $at===$size; break; }
        }
        if(!$end || !$idat || !$dimensions) return array();
        $channels=array(0=>1,2=>3,3=>1,4=>2,6=>4);
        $row=(int)ceil($dimensions['width']*$channels[$color]*$depth/8.0)+1;
        $expected=$row*$dimensions['height']; $decoded=@gzuncompress($compressed,$expected+1);
        if(!is_string($decoded) || strlen($decoded)!==$expected) return array();
        for($scan=0;$scan<$expected;$scan+=$row) if(ord($decoded[$scan])>4) return array();
        $dimensions['mime']='image/png';
    } elseif(substr($body,0,2)==="\xff\xd8" && substr($body,-2)==="\xff\xd9") {
        $at=2; $dimensions=array();
        while($at+4<$size) {
            if(ord($body[$at++])!==255) return array();
            while($at<$size && ord($body[$at])===255) $at++;
            if($at+2>=$size) return array(); $marker=ord($body[$at++]);
            if($marker===218) break;
            if($marker===1 || ($marker>=208 && $marker<=215)) continue;
            $n=unpack('n',substr($body,$at,2)); $n=$n[1];
            if($n<2 || $at+$n>$size) return array();
            if(in_array($marker,array(192,193,194),true) && $n>=8) {
                $dimensions=unpack('nheight/nwidth',substr($body,$at+3,4)); $dimensions['mime']='image/jpeg';
            }
            $at+=$n;
        }
        if(!$dimensions) return array();
    } else return array();
    if($dimensions['width']<1 || $dimensions['height']<1 || $dimensions['width']>DUB_COVER_MAX_SIDE || $dimensions['height']>DUB_COVER_MAX_SIDE) return array();
    $dimensions['bytes']=$size; return $dimensions;
}
function dub_picture_mime($body) { $info=dub_picture_info($body); return dub_get($info,'mime',''); }
function dub_cover_fallback($root) {
    $bytes=@file_get_contents($root.'/icons/cover-transparent.png');
    if(!is_string($bytes) || dub_picture_mime($bytes)!=='image/png') throw new Exception('cover_fallback_missing');
    return $bytes;
}
function dub_cover_prepare($url,$root,$cancelled,$fetcher=null) {
    $url=dub_cover_uri(array('extra'=>array('coverURI'=>$url)));
    if($url!=='') {
        foreach(array($url,preg_replace('~/600x600(?=\?|$)~','/320x320',$url)) as $candidate) {
            if($cancelled && call_user_func($cancelled)) throw new Exception('audio_cancelled');
            if($fetcher) $body=call_user_func($fetcher,$candidate);
            else {
                $body=''; $c=curl_init($candidate);
                curl_setopt($c,CURLOPT_FOLLOWLOCATION,false);
                curl_setopt($c,CURLOPT_CONNECTTIMEOUT,2); curl_setopt($c,CURLOPT_TIMEOUT,3);
                curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true); curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2);
                curl_setopt($c,CURLOPT_CAINFO,$root.'/certs/cacert.pem'); curl_setopt($c,CURLOPT_VERBOSE,false);
                curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$chunk) use (&$body,$cancelled) {
                    if(($cancelled && call_user_func($cancelled)) || strlen($chunk)>DUB_COVER_MAX_BYTES-strlen($body)) return 0;
                    $body.=$chunk; return strlen($chunk);
                });
                curl_setopt($c,CURLOPT_NOPROGRESS,false);
                curl_setopt($c,CURLOPT_PROGRESSFUNCTION,function() use ($cancelled) { return $cancelled && call_user_func($cancelled)?1:0; });
                $ok=curl_exec($c); $status=(int)curl_getinfo($c,CURLINFO_HTTP_CODE); curl_close($c);
                if($ok===false || $status!==200) $body='';
            }
            if(is_string($body) && dub_cover_displayable(dub_picture_info($body))) return $body;
        }
    }
    if($cancelled && call_user_func($cancelled)) throw new Exception('audio_cancelled');
    return dub_cover_fallback($root);
}
function dub_cover_tag_path($tmp,$path) {
    if(!is_string($path) || !preg_match('/^cover-[a-f0-9]{32}\.id3$/D',basename($path))) return '';
    $base=realpath($tmp); $file=realpath($path);
    return $base!==false && $file!==false && dirname($file)===$base && is_file($file)?$file:'';
}
function dub_cover_install($tmp,$path,$generation) {
    if(!preg_match('/^[a-f0-9]{32}$/D',$generation)) throw new Exception('cover_generation');
    $path=dub_cover_tag_path($tmp,$path); if($path==='') throw new Exception('cover_not_ready');
    $bytes=@file_get_contents($path);
    if(!is_string($bytes) || substr($bytes,0,3)!=='ID3' || strlen($bytes)>49152+4096) throw new Exception('cover_not_ready');
    $destination=$tmp.'/cover-'.$generation.'.id3';
    if($path!==$destination) { dub_write($destination,$bytes); @unlink($path); }
    return $destination;
}
function dub_cover_collect($tmp) {
    if(function_exists('dub_external_image_collect'))dub_external_image_collect($tmp);
    foreach((array)glob($tmp.'/cover-*.id3') as $file) {
        if(!preg_match('/^cover-([a-f0-9]{32})\.id3$/D',basename($file),$m)) continue;
        if(!is_file($tmp.'/lease-'.$m[1].'.json') && !is_file($tmp.'/audio-job-'.$m[1].'.json') && !is_file($tmp.'/audio-ready-'.$m[1].'.json') && filemtime($file)<time()-600) @unlink($file);
    }
    foreach((array)glob($tmp.'/cover-used-*.flag') as $file) {
        if(preg_match('/^cover-used-([a-f0-9]{32})\.flag$/D',basename($file),$m) && !is_file($tmp.'/lease-'.$m[1].'.json')) @unlink($file);
    }
}
