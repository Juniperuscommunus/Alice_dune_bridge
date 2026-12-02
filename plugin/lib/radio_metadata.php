<?php
/* Radio-only metadata and packaged artwork. PHP 5.3; no online logo search. */
function dub_radio_name_key($text) {
    if(!is_string($text) || strlen($text)>2048) return '';
    $text=html_entity_decode($text,ENT_QUOTES,'UTF-8');
    $text=mb_strtolower($text,'UTF-8');
    $text=strtr($text,array('а'=>'a','б'=>'b','в'=>'v','г'=>'g','д'=>'d','е'=>'e','ё'=>'e','ж'=>'zh','з'=>'z','и'=>'i','й'=>'i','к'=>'k','л'=>'l','м'=>'m','н'=>'n','о'=>'o','п'=>'p','р'=>'r','с'=>'s','т'=>'t','у'=>'u','ф'=>'f','х'=>'h','ц'=>'ts','ч'=>'ch','ш'=>'sh','щ'=>'sch','ъ'=>'','ы'=>'y','ь'=>'','э'=>'e','ю'=>'yu','я'=>'ya','+'=>'plus'));
    return preg_replace('/[^a-z0-9]/','',$text);
}
function dub_radio_name_keys($text) {
    $out=array();$key=dub_radio_name_key($text);if($key==='')return $out;
    $out[]=$key;
    // Remove an explicit frequency suffix, never meaningful station numbers.
    $short=preg_replace('/\s*\(?\d{2,3}[.,]\d{1,2}\s*(?:fm|фм)\)?\s*$/iu','',(string)$text);
    $short=dub_radio_name_key($short);if($short!=='' && $short!==$key)$out[]=$short;
    foreach($out as $value) {
        foreach(array('fmradio','radiostation','radio') as $prefix)
            if(strpos($value,$prefix)===0 && strlen($value)>strlen($prefix))$out[]=substr($value,strlen($prefix));
        if(strlen($value)>5 && substr($value,-5)==='radio')$out[]=substr($value,0,-5);
    }
    return array_values(array_unique($out));
}
function dub_radio_logo_catalog() {
    static $catalog=null;
    if($catalog!==null)return $catalog;
    $catalog=array();$rows=dub_read(dirname(__FILE__).'/../radio/catalog.json',array());
    foreach($rows as $row) {
        if(!is_array($row) || !preg_match('/^[a-z0-9-]+\.jpg$/D',(string)dub_get($row,'file','')))continue;
        foreach(array_merge(array(dub_get($row,'station','')),dub_get($row,'aliases',array())) as $alias)
            foreach(dub_radio_name_keys($alias) as $key) {
                // Ambiguous aliases fail closed instead of selecting a different station.
                if(!array_key_exists($key,$catalog))$catalog[$key]=$row;
                elseif($catalog[$key]!==false && $catalog[$key]['file']!==$row['file'])$catalog[$key]=false;
            }
    }
    return $catalog;
}
function dub_radio_logo($names) {
    $catalog=dub_radio_logo_catalog();
    foreach((array)$names as $name) foreach(dub_radio_name_keys($name) as $key) {
        if(empty($catalog[$key]))continue;
        $row=$catalog[$key];$base=realpath(dirname(__FILE__).'/../radio/logos');
        $path=$base===false?false:realpath($base.'/'.$row['file']);
        if($path!==false && dirname($path)===$base && is_file($path) && !is_link($path)) {
            $row['path']=$path;return $row;
        }
    }
    return array();
}
function dub_radio_text($value) {
    $text=dub_media_text($value);
    return $text!=='' && !preg_match('/^[\s\p{Pd}_.·]+$/u',$text)?$text:'';
}
function dub_radio_text_field($row,$keys) {
    foreach($keys as $key) {
        $text=dub_radio_text(dub_get($row,$key,''));
        if($text!=='')return $text;
    }
    return '';
}
function dub_radio_artist($row) {
    $artist=dub_radio_text_field($row,array('artist','artistName','artist_name','performer'));
    if($artist!=='')return $artist;
    $artists=dub_get($row,'artists',array());if(is_string($artists))return dub_radio_text($artists);
    $names=array();foreach((array)$artists as $value) {
        $name=is_string($value)?dub_radio_text($value):dub_radio_text_field($value,array('name','title'));
        if($name!=='' && !in_array($name,$names,true))$names[]=$name;
        if(count($names)>=8)break;
    }
    return dub_media_text(implode(', ',$names));
}
function dub_radio_app_metadata($extra) {
    static $last='',$cached=array();
    $raw=dub_get($extra,'appState','');
    if(!is_string($raw) || $raw==='' || strlen($raw)>1398104 || !function_exists('dub_pb_fields'))return array();
    $hash=sha1($raw);if($hash===$last)return $cached;
    $last=$hash;$cached=array();
    try {
        $s=base64_decode($raw,true);if($s===false)return $cached;
        // Same envelope already used by dub_radio() to resolve the radio stream.
        foreach(array(6,3,7) as $tag) {$f=dub_pb_fields($s);if(!isset($f[$tag]) || !is_string($f[$tag]))return $cached;$s=$f[$tag];}
        $meta=dub_json($s);$cached=dub_get($meta,'scenario_meta',array());
        if(!is_array($cached))$cached=array();
    } catch(Exception $ignored) {}
    return $cached;
}
function dub_radio_metadata($player,$extra=array(),$stationHint='') {
    $pe=dub_get($player,'extra',array());$app=dub_radio_app_metadata($extra);
    $containers=array($player,$pe,$extra,$app);
    foreach(array($pe,$extra,$app) as $source) {
        foreach(array('radio','radioInfo','radio_info','metadata') as $key) {
            $row=dub_get($source,$key);if(is_array($row))$containers[]=$row;
        }
    }
    $station='';$stationExplicit=false;
    foreach($containers as $row) {
        $station=dub_radio_text_field($row,array('stationName','station_name','radioStationName','radio_station_name'));
        $nested=dub_get($row,'station',array());
        if($station==='' && is_array($nested))$station=dub_radio_text_field($nested,array('name','title'));
        if($station!==''){$stationExplicit=true;break;}
    }
    $playerTitle=dub_media_text(dub_get($player,'title',''));
    if($station==='') {
        $known=dub_radio_logo(array($playerTitle));
        $station=$stationHint!==''?$stationHint:($known?$known['station']:$playerTitle);
    }
    if($station==='')$station='Радио';
    $title='';$artist='';$source='station';
    // Only named metadata containers are examined when supplied, never
    // arbitrary protobuf strings, signed URLs, queue IDs, or debug payloads.
    foreach($containers as $row) {
        foreach(array('currentTrack','current_track','nowPlaying','now_playing','track','song') as $key) {
            $track=dub_get($row,$key);if(!is_array($track))continue;
            $t=dub_radio_text_field($track,array('title','name','trackTitle','track_name','songTitle'));
            $a=dub_radio_artist($track);
            if($t!=='' || $a!==''){$title=$t;$artist=$a;$source='yandex_track';break 2;}
        }
    }
    if($source==='station') foreach($containers as $row) {
        $t=dub_radio_text_field($row,array('trackTitle','trackName','track_title','track_name','songTitle','song_name'));
        $a=dub_radio_artist($row);
        if($t==='' && $a!=='')$t=dub_radio_text_field($row,array('title','name'));
        if($t!=='' || $a!==''){$title=$t;$artist=$a;$source='yandex_fields';break;}
    }
    if($source==='station') {
        $subtitle=dub_radio_text(dub_get($player,'subtitle',''));
        $label=dub_radio_name_key($subtitle);
        $subtitleLogo=dub_radio_logo(array($subtitle));$stationLogo=dub_radio_logo(array($station));
        $titleLogo=dub_radio_logo(array($playerTitle));
        $titleIsStation=$titleLogo && $stationLogo && $titleLogo['file']===$stationLogo['file'];
        if(in_array($label,array('radio','fm','fmradio','pryamoiefir','pryamoyefir','live','moskva','moscow','rossiya','sanktpeterburg'),true) ||
           ($subtitleLogo && $stationLogo && $subtitleLogo['file']===$stationLogo['file']))$subtitle='';
        if($subtitle!=='' && dub_radio_name_key($subtitle)!==dub_radio_name_key($station) &&
           !preg_match('/(?:^|\s)\d{2,3}[.,]\d{1,2}\s*(?:fm|фм)\s*$/iu',$subtitle)) {
            if(($stationExplicit || $stationHint!=='') && $playerTitle!=='' && dub_radio_name_key($playerTitle)!==dub_radio_name_key($station) && !$titleIsStation) {
                $title=$playerTitle;$artist=$subtitle;
            } elseif(preg_match('/^(.+?)\s+(?:—|–|-)\s+(.+)$/u',$subtitle,$m)) {
                $artist=dub_media_text($m[1]);$title=dub_media_text($m[2]);
            } else $title=$subtitle;
            $source='yandex_player';
        }
    }
    if(dub_radio_name_key($title)===dub_radio_name_key($station))$title='';
    if(dub_radio_name_key($artist)===dub_radio_name_key($station))$artist='';
    $title=dub_radio_text($title);$artist=dub_radio_text($artist);
    $diagnostics=array('containers'=>count($containers),'app_metadata'=>!empty($app),'song_fields'=>false,'artist_fields'=>false,'subtitle_present'=>dub_radio_text(dub_get($player,'subtitle',''))!=='');
    foreach($containers as $row) {
        foreach(array('currentTrack','current_track','nowPlaying','now_playing','track','song','trackTitle','trackName','track_title','track_name','songTitle','song_name') as $key)
            if(array_key_exists($key,(array)$row))$diagnostics['song_fields']=true;
        foreach(array('artist','artists','artistName','artist_name','performer') as $key)
            if(array_key_exists($key,(array)$row))$diagnostics['artist_fields']=true;
    }
    $logo=dub_radio_logo(array($station,$playerTitle,dub_get($player,'id','')));
    $display=$title!==''?$station.' — '.$title:$station;
    return array('station'=>$station,'title'=>$title,'artist'=>$artist,'display'=>dub_media_text($display),
                 'source'=>$source,'logo'=>$logo,'diagnostics'=>$diagnostics);
}
function dub_radio_artwork_info($tmp,$info,$meta) {
    $logo=dub_get($meta,'logo',array());
    if(!empty($logo['path'])) {
        $bytes=@file_get_contents($logo['path']);
        $image=is_string($bytes)?dub_external_image_save($tmp,dub_random(),$bytes):'';
        if($image!=='')$info['artwork_file']=$image;
    }
    if(!array_key_exists('artwork_file',$info))$info['artwork_file']='';
    $info['artwork_title']=$meta['display'];$info['artwork_artist']=$meta['artist'];
    return $info;
}
