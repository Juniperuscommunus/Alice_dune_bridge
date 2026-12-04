<?php
/* Public radio CDN transport probing runs in the audio preparation worker. */
class DubRadioTransport {
    static function httpAlternative($url) {
        $p=@parse_url($url);
        if(!$p || dub_get($p,'scheme')!=='https' || isset($p['port']) || isset($p['user']) || isset($p['pass']) || isset($p['query']) || isset($p['fragment']))return false;
        $host=strtolower(dub_get($p,'host',''));
        if(!preg_match('/^(?:[a-z0-9-]+\.)+(?:hostingradio|emgsound)\.ru$/D',$host) || !preg_match('~\.m3u8$~D',dub_get($p,'path','')))return false;
        return 'http://'.substr($url,8);
    }
    static function refresh($info,$source) {
        $old=dub_get($info,'radio_source_url',dub_get($info,'url',''));
        $fallback=!empty($info['radio_http_fallback']) && parse_url($old,PHP_URL_HOST)===parse_url($source,PHP_URL_HOST);
        $http=$fallback?self::httpAlternative($source):false;
        $info['url']=$http?$http:$source;$info['radio_source_url']=$source;$info['radio_http_fallback']=(bool)$http;
        return $info;
    }
    static function playlist($fetch,$url) {
        $body=call_user_func($fetch,$url);
        if(!is_string($body) || strlen($body)>131072 || strpos(ltrim($body,"\xef\xbb\xbf\r\n \t"),'#EXTM3U')!==0)throw new Exception('radio_playlist_invalid');
    }
    static function prepare($url,$tmp,$ca,$fetch=null) {
        $base=array('url'=>$url,'radio_source_url'=>$url,'radio_http_fallback'=>false);
        $http=self::httpAlternative($url);if(!$http)return $base;
        if($fetch===null){
            // Separate cookie jar: no account authorization is sent to radio servers.
            $client=new DubHttp($tmp.'/radio-probe-cookies.txt',$ca);$client->maxResponse=131072;
            $fetch=function($target)use($client){
                $body=$client->request('GET',$target,null,array(),false,false);
                if($client->lastStatus<200 || $client->lastStatus>=300)throw new DubHttpException($client->lastStatus,0);
                return $body;
            };
        }
        $host=strtolower(parse_url($url,PHP_URL_HOST));$cache=$tmp.'/radio-transport-'.substr(hash('sha256',$host),0,24).'.json';
        $known=dub_read($cache);$httpFailed=false;
        if(dub_get($known,'expires',0)>time()){
            try{self::playlist($fetch,$http);return self::refresh(array('url'=>$url,'radio_source_url'=>$url,'radio_http_fallback'=>true),$url);}
            catch(Exception $e){$httpFailed=true;@unlink($cache);}
        }
        try{self::playlist($fetch,$url);return $base;}
        catch(Exception $e){
            if(!($e instanceof DubHttpException) || $e->status!==0 || !in_array($e->curlCode,array(7,28),true))throw $e;
            dub_debug('radio_source',array('phase'=>'https_connect_failed','host'=>$host,'http_status'=>$e->status,'curl_code'=>$e->curlCode));
            if($httpFailed)throw $e;
        }
        self::playlist($fetch,$http);
        dub_write($cache,array('expires'=>time()+300));
        dub_debug('radio_source',array('phase'=>'http_fallback_validated','host'=>$host,'http_status'=>200));
        return self::refresh(array('url'=>$url,'radio_source_url'=>$url,'radio_http_fallback'=>true),$url);
    }
}
