<?php
/* Fixed native playlist slots; Station alone decides what fills the next slot. */
function dub_queue_ext($codec) { return $codec==='flac'?'flac':($codec==='mp3'?'mp3':($codec==='m3u8'?'m3u8':'mp4')); }
function dub_queue_body($q,$base) {
    $body="#EXTM3U\n";
    foreach($q['slots'] as $index=>$key) {
        $title=dub_media_text(dub_get(dub_get($q,'titles',array()),$index,''),$q['ext']==='m3u8'?'Радио':'Музыка');
        // A missing label makes the native player display the entire proxy
        // URL. Keep a real, non-whitespace fallback; native artwork/tags are
        // published independently after the audible track is confirmed.
        $params=!empty($q['hifi'])?'|||dune_params|||engine:3,show_in_recent:0,save_watch_history:0':'|||dune_params|||show_in_recent:0,save_watch_history:0';
        $body.='#EXTINF:-1,'.$title."\n".$base.'/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$q['ext'].$params."\n";
    }
    return $body;
}
function dub_queue_wait($tmp,$key,$seconds=120) {
    $path=$tmp.'/lease-'.$key.'.json'; $lease=dub_read($path);
    if(empty($lease['pending'])) return $lease;
    $id=dub_get($lease,'queue','');
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)) return array();
    $until=microtime(true)+$seconds;
    do {
        $lease=dub_read($path);
        if(empty($lease['pending'])) return $lease;
        $q=dub_read($tmp.'/queue-'.$id.'.json');
        if(dub_get($q,'expires',0)<time() || !in_array($key,(array)dub_get($q,'slots',array()),true)) return array();
        if(connection_aborted() || microtime(true)>=$until) return array();
        usleep(100000);
    } while(true);
}

function dub_queue_end_audio() {
    // A cancelled unresolved slot must become identifiable before a safe stop.
    // Two seconds of silence let the service observe its exact local URL;
    // it never sends STOP against an unidentified opening movie.
    $bytes=192000;
    header('Content-Type: audio/wav'); header('Cache-Control: no-store'); header('Content-Length: '.($bytes+44));
    if(dub_get($_SERVER,'REQUEST_METHOD')==='HEAD') return;
    echo 'RIFF'.pack('V',$bytes+36).'WAVEfmt '.pack('VvvVVvv',16,1,1,48000,96000,2,16).'data'.pack('V',$bytes);
    for($i=0;$i<$bytes;$i+=8000) echo str_repeat("\0",min(8000,$bytes-$i));
}
