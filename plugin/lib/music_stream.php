<?php
/* Music v3: bounded HTTP ranges, no complete-file cache or audio encoding. */
require_once dirname(__FILE__).'/mp4_flac.php';
require_once dirname(__FILE__).'/mp3_metadata.php';
class DubMusicSource {
    public $url,$ca,$cancel,$length=0,$downloaded=0,$cache=array(),$metadata=false;
    function __construct($url,$ca,$cancel=null) {dub_safe_upstream($url);$this->url=$url;$this->ca=$ca;$this->cancel=$cancel;}
    function cancelled() {return $this->cancel && call_user_func($this->cancel);}
    function fetch($at,$count) {
        if($at<0 || $count<1 || $count>8388608 || $at>2147483647-$count || $this->cancelled())throw new Exception('music_range_bounds');
        $owner=$this;$body='';$status=0;$headers=array();$end=$at+$count-1;
        if($this->length)$end=min($end,$this->length-1);
        if($end<$at)throw new Exception('music_range_bounds');
        $c=curl_init($this->url);
        curl_setopt($c,CURLOPT_HTTPHEADER,array('Range: bytes='.$at.'-'.$end,'Accept-Encoding: identity'));
        curl_setopt($c,CURLOPT_FOLLOWLOCATION,true);curl_setopt($c,CURLOPT_MAXREDIRS,3);
        if(defined('CURLOPT_PROTOCOLS'))curl_setopt($c,CURLOPT_PROTOCOLS,CURLPROTO_HTTP|CURLPROTO_HTTPS);
        if(defined('CURLOPT_REDIR_PROTOCOLS'))curl_setopt($c,CURLOPT_REDIR_PROTOCOLS,CURLPROTO_HTTP|CURLPROTO_HTTPS);
        curl_setopt($c,CURLOPT_SSL_VERIFYPEER,true);curl_setopt($c,CURLOPT_SSL_VERIFYHOST,2);curl_setopt($c,CURLOPT_CAINFO,$this->ca);
        curl_setopt($c,CURLOPT_CONNECTTIMEOUT,4);curl_setopt($c,CURLOPT_TIMEOUT,15);curl_setopt($c,CURLOPT_VERBOSE,false);
        curl_setopt($c,CURLOPT_HEADERFUNCTION,function($c,$line)use(&$status,&$headers){
            if(preg_match('~^HTTP/\S+ (\d+)~',$line,$m)){$status=(int)$m[1];$headers=array();}
            $p=strpos($line,':');if($p!==false)$headers[strtolower(trim(substr($line,0,$p)))]=trim(substr($line,$p+1));return strlen($line);
        });
        curl_setopt($c,CURLOPT_WRITEFUNCTION,function($c,$b)use(&$body,$count,$owner){
            if($owner->cancelled() || strlen($b)>$count-strlen($body))return 0;
            $body.=$b;return strlen($b);
        });
        curl_setopt($c,CURLOPT_NOPROGRESS,false);curl_setopt($c,CURLOPT_PROGRESSFUNCTION,function()use($owner){return $owner->cancelled()?1:0;});
        $ok=curl_exec($c);$errno=curl_errno($c);curl_close($c);$this->downloaded+=strlen($body);
        return $this->acceptResponse($ok,$errno,$status,$headers,$body,$at,$end);
    }
    function acceptResponse($ok,$errno,$status,$headers,$body,$at,$end) {
        if($ok===false || $status!==206 || !preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/D',dub_get($headers,'content-range',''),$m))throw new Exception('music_range_response_'.$errno.'_'.$status);
        $total=(float)$m[3];
        if($total<1 || $total>AliceMp4Flac::MAX_FILE || (float)$m[1]!== (float)$at || (float)$m[2]!==min((float)$end,$total-1) || strlen($body)!==(int)$m[2]-$at+1 || ($this->length && $this->length!==(int)$total))throw new Exception('music_range_response');
        if(isset($headers['content-encoding']) && strtolower($headers['content-encoding'])!=='identity')throw new Exception('music_range_encoding');
        $this->length=(int)$total;
        if($this->metadata && $this->downloaded>2097152)throw new Exception('music_metadata_limit');
        return $body;
    }
    function probe() {$bytes=$this->fetch(0,65536);$this->cache[0]=$bytes;return $bytes;}
    function read($at,$count) {
        if($at<0 || $count<0 || $count>8388608 || $at>$this->length-$count)throw new Exception('music_read_bounds');
        $out='';
        while($count>0) {
            $blockSize=$this->metadata?65536:1048576;$block=(int)(floor($at/$blockSize)*$blockSize);$inside=$at-$block;
            if(isset($this->cache[$block]) && strlen($this->cache[$block])<min($blockSize,$this->length-$block))unset($this->cache[$block]);
            if(!isset($this->cache[$block])) {
                if(count($this->cache)>=($this->metadata?16:2)){reset($this->cache);$old=key($this->cache);unset($this->cache[$old]);}
                $this->cache[$block]=$this->fetch($block,min($blockSize,$this->length-$block));
            }
            $n=min($count,strlen($this->cache[$block])-$inside);if($n<1)throw new Exception('music_read_bounds');
            $out.=substr($this->cache[$block],$inside,$n);$at+=$n;$count-=$n;
        }
        return $out;
    }
}
function dub_music_plan($source,$codec,$title='',$artist='') {
    $source->metadata=true;$prefix=$source->probe();
    if($codec==='flac-mp4') {
        $parser=new AliceMp4Flac();$p=$parser->plan($source->length,array($source,'read'));
        if(!$p['segments'])throw new Exception('music_empty');
        $first=$source->read($p['segments'][0]['source'],2);
        if(ord($first[0])!==255 || (ord($first[1])&254)!==248)throw new Exception('music_flac_sync');
        $p['codec']='flac';
    } else {
        if($codec==='flac' && substr($prefix,0,4)!=='fLaC')throw new Exception('music_flac_signature');
        if($codec==='mp3' && substr($prefix,0,3)!=='ID3' && !(strlen($prefix)>=2 && ord($prefix[0])===255 && (ord($prefix[1])&224)===224))throw new Exception('music_mp3_signature');
        if(!in_array($codec,array('flac','mp3'),true))throw new Exception('music_codec');
        if($codec==='flac') {
            $at=4;$blocks=array();$last=false;$streaminfo='';
            for($i=0;$i<128 && !$last;$i++) {
                $h=$source->read($at,4);$last=(ord($h[0])&128)!==0;$type=ord($h[0])&127;
                $n=ord($h[1])*65536+ord($h[2])*256+ord($h[3]);
                if($at>$source->length-$n-4 || $type===127 || ($i===0 && ($type!==0 || $n!==34)) || ($i>0 && $type===0))throw new Exception('music_flac_metadata');
                // Keep native audio and tags, but covers remain exclusively separate.
                if($type!==6){$b=$source->read($at+4,$n);if($type===0)$streaminfo=$b;$blocks[]=chr($type).substr($h,1).$b;}
                $at+=4+$n;
            }
            if(!$last || $at>=$source->length)throw new Exception('music_flac_metadata');
            $tail=count($blocks)-1;$blocks[$tail][0]=chr(ord($blocks[$tail][0])|128);$head='fLaC'.implode('',$blocks);
            $rate=ord($streaminfo[10])*4096+ord($streaminfo[11])*16+(ord($streaminfo[12])>>4);
            $p=array('header'=>base64_encode($head),'segments'=>array(array('source'=>$at,'length'=>$source->length-$at,'output'=>strlen($head))),'length'=>strlen($head)+$source->length-$at,'codec'=>'flac','sample_rate'=>$rate,'bits'=>((ord($streaminfo[12])&1)*16)+(ord($streaminfo[13])>>4)+1,'channels'=>((ord($streaminfo[12])>>1)&7)+1,'transcoded'=>false);
        } else {
            $at=0;
            if(substr($prefix,0,3)==='ID3') {
                if(strlen($prefix)<10 || !in_array(ord($prefix[3]),array(2,3,4),true))throw new Exception('music_mp3_tags');
                $n=0;for($i=6;$i<10;$i++){if(ord($prefix[$i])&128)throw new Exception('music_mp3_tags');$n=$n*128+ord($prefix[$i]);}
                $at=10+$n+((ord($prefix[3])===4 && (ord($prefix[5])&16))?10:0);
                if($at>$source->length-4 || $at>16777216)throw new Exception('music_mp3_tags');
            }
            $sync=$source->read($at,2);
            if(ord($sync[0])!==255 || (ord($sync[1])&224)!==224)throw new Exception('music_mp3_signature');
            $head=dub_audio_id3($title,$artist); // Text only; no upstream embedded artwork.
            $p=array('header'=>base64_encode($head),'segments'=>array(array('source'=>$at,'length'=>$source->length-$at,'output'=>strlen($head))),'length'=>strlen($head)+$source->length-$at,'codec'=>$codec,'transcoded'=>false);
        }
    }
    $source->metadata=false;$p['source_length']=$source->length;$p['preparation_bytes']=$source->downloaded;
    return $p;
}
function dub_music_range($range,$length) {
    if($length<1 || $length>AliceMp4Flac::MAX_FILE)throw new Exception('music_length');
    if($range==='')return array(0,$length-1,false);
    if(!preg_match('/^bytes=(\d*)-(\d*)$/D',$range,$m) || ($m[1]==='' && $m[2]===''))throw new Exception('music_range');
    if($m[1]===''){$n=(float)$m[2];if($n<1)throw new Exception('music_range');$start=(int)max(0,$length-$n);$end=$length-1;}
    else {$a=(float)$m[1];if($a>=$length)throw new Exception('music_range');$start=(int)$a;$end=$m[2]===''?$length-1:(int)min($length-1,(float)$m[2]);}
    if($end<$start)throw new Exception('music_range');return array($start,$end,true);
}
function dub_music_emit($plan,$source,$start,$end,$sink,$cancel=null) {
    $header=base64_decode(dub_get($plan,'header',''),true);if($header===false)throw new Exception('music_plan');
    $sent=0;
    if($start<strlen($header)) {
        if($cancel && call_user_func($cancel))return $sent;
        $b=substr($header,$start,min($end+1,strlen($header))-$start);call_user_func($sink,$b);$sent+=strlen($b);
    }
    foreach($plan['segments'] as $s) {
        $a=max($start,$s['output']);$z=min($end,$s['output']+$s['length']-1);
        while($a<=$z) {
            if($cancel && call_user_func($cancel))return $sent;
            $n=min(65536,$z-$a+1);$b=$source->read($s['source']+$a-$s['output'],$n);
            call_user_func($sink,$b);$sent+=strlen($b);$a+=$n;
        }
    }
    return $sent;
}
function dub_music_serve($lease,$tmp,$rootKey,$method,$range,$trace) {
    $p=dub_get($lease,'music_plan',array());$length=(int)dub_get($p,'length',0);
    try {$r=dub_music_range($range,$length);}catch(Exception $e){header('Status: 416 Range Not Satisfiable');header('Content-Range: bytes */'.$length);return;}
    if($r[2]){header('Status: 206 Partial Content');header('Content-Range: bytes '.$r[0].'-'.$r[1].'/'.$length);}
    header('Content-Type: '.($p['codec']==='flac'?'audio/flac':'audio/mpeg'));header('Content-Length: '.($r[1]-$r[0]+1));header('Accept-Ranges: bytes');header('Cache-Control: no-store');
    if($method==='HEAD')return;
    $path=$tmp.'/lease-'.$rootKey.'.json';$cancel=function()use($path){clearstatcache();$s=dub_read($path);return connection_aborted() || !$s || !empty($s['ended']) || dub_get($s,'expires',0)<time();};
    $source=new DubMusicSource($lease['url'],dirname(__FILE__).'/../certs/cacert.pem',$cancel);$source->length=$p['source_length'];
    dub_music_transfer($p,$source,$r,$trace,$cancel);
}
function dub_music_transfer($p,$source,$r,$trace,$cancel=null) {
    $sent=0;$status=$r[2]?206:200;$started=microtime(true);$reason='complete';$count=0;
    try {
        $count=dub_music_emit($p,$source,$r[0],$r[1],function($b)use(&$sent,$trace,$status){if(!$sent)$trace('data',$status,strlen($b),true);echo $b;@flush();$sent+=strlen($b);},$cancel);
        dub_debug('music_stream_complete',array('bytes'=>$count,'format'=>$p['codec'],'complete'=>$count===$r[1]-$r[0]+1));
    }catch(Exception $e){$reason=$e->getMessage();$trace('network',0,$sent,false,0,'music_range');dub_debug('music_stream_error',array('code'=>$reason));}
    if($sent!==$r[1]-$r[0]+1 && $reason==='complete')$reason='cancelled_or_incomplete';
    dub_debug('music_transfer',array('http_status'=>$status,'format'=>$p['codec'],'expected_bytes'=>$r[1]-$r[0]+1,'sent_bytes'=>$sent,'complete'=>$sent===$r[1]-$r[0]+1,'aborted'=>(bool)connection_aborted(),'cancelled'=>(bool)$source->cancelled(),'elapsed_ms'=>round((microtime(true)-$started)*1000),'code'=>$reason));
}
