<?php
function dub_resolve_url($base,$relative) {
    if(preg_match('~^https?://~',$relative)) return $relative;
    $p=parse_url($base); $origin=$p['scheme'].'://'.$p['host'].(isset($p['port'])?':'.$p['port']:'');
    if(strpos($relative,'//')===0) return $p['scheme'].':'.$relative;
    if(substr($relative,0,1)==='?') return $origin.dub_get($p,'path','/').$relative;
    $path=substr($relative,0,1)==='/'?$relative:preg_replace('~/[^/]*$~','/',dub_get($p,'path','/')).$relative;
    $parts=explode('?',$path,2); $out=array(); foreach(explode('/',$parts[0]) as $s) { if($s==='.' || $s==='') continue; if($s==='..') array_pop($out); else $out[]=$s; }
    return $origin.'/'.implode('/',$out).(isset($parts[1])?'?'.$parts[1]:'');
}
function dub_hls($body,$base,$tmp,$generation,$expires) {
    if(strlen($body)>1048576 || strpos($body,'#EXTM3U')!==0) throw new Exception('hls_invalid');
    $port=(int)getenv('HD_HTTP_LOCAL_PORT'); if(!$port) $port=80;
    $rewrite=function($uri,$playlist=false,$key=false,$art=false) use ($base,$tmp,$generation,$expires,$port) {
        $url=dub_resolve_url($base,trim($uri)); dub_safe_upstream($url);
        $path=parse_url($url,PHP_URL_PATH); $ext=$key?'bin':($playlist || preg_match('/\.m3u8$/i',$path)?'m3u8':(preg_match('/\.(m4s|mp4)$/i',$path)?'mp4':(preg_match('/\.aac$/i',$path)?'aac':'ts')));
        $id=$generation.'-'.substr(hash('sha256',$url),0,16);
        dub_write($tmp.'/lease-'.$id.'.json',array('url'=>$url,'codec'=>$ext,'expires'=>$expires,'art_eligible'=>$art && in_array($ext,array('aac','ts'),true)));
        return 'http://127.0.0.1:'.$port.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$id.'.'.$ext;
    };
    $lines=explode("\n",$body); $variant=false; $encrypted=false; $range=false;
    foreach($lines as $i=>$line) {
        $s=trim($line); if($s==='') continue;
        if($s[0]==='#') {
            if(strpos($s,'#EXT-X-KEY:')===0 || strpos($s,'#EXT-X-SESSION-KEY:')===0) $encrypted=strpos($s,'METHOD=NONE')===false;
            if(strpos($s,'#EXT-X-BYTERANGE:')===0) $range=true;
            $key=strpos($s,'#EXT-X-KEY:')===0 || strpos($s,'#EXT-X-SESSION-KEY:')===0;
            $pl=strpos($s,'#EXT-X-MEDIA:')===0 || strpos($s,'#EXT-X-I-FRAME-STREAM-INF:')===0;
            $lines[$i]=preg_replace_callback('/URI="([^"]+)"/',function($m) use($rewrite,$pl,$key) {return 'URI="'.$rewrite($m[1],$pl,$key).'"';},$line);
            if(strpos($s,'#EXT-X-STREAM-INF:')===0) $variant=true;
        } else { $lines[$i]=$rewrite($s,$variant,false,!$variant && !$encrypted && !$range); $variant=false; $range=false; }
    } return implode("\n",$lines);
}
