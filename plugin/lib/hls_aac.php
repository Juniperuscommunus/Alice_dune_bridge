<?php
/* RFC 8216 live HLS -> unchanged AAC ADTS frames. No encoder or FFmpeg.
 * One output codec only. Unsupported containers fail explicitly. */
require_once dirname(__FILE__).'/hls.php';
require_once dirname(__FILE__).'/yandex.php';
class DubAacFrames {
    public $buffer='',$config='';
    function feed($bytes) {
        $this->buffer.=$bytes;$out='';
        while(strlen($this->buffer)>=7) {
            $b=$this->buffer;
            if(ord($b[0])!==255 || (ord($b[1])&246)!==240)throw new Exception('HLS_AAC_FRAME');
            $rate=(ord($b[2])>>2)&15;$channels=((ord($b[2])&1)<<2)|(ord($b[3])>>6);
            $length=((ord($b[3])&3)<<11)|(ord($b[4])<<3)|(ord($b[5])>>5);
            $header=(ord($b[1])&1)?7:9;
            if($rate>12 || !$channels || $length<$header || $length>8191)throw new Exception('HLS_AAC_HEADER');
            if(strlen($b)<$length)break;
            $config=(ord($b[1])&8).':'.(ord($b[2])>>6).':'.$rate.':'.$channels;
            if($this->config!=='' && $this->config!==$config)throw new Exception('HLS_AAC_CONFIG_CHANGE');
            $this->config=$config;$out.=substr($b,0,$length);$this->buffer=(string)substr($b,$length);
        }
        if(strlen($this->buffer)>8191)throw new Exception('HLS_AAC_FRAME');
        return $out;
    }
    function finish() {if($this->buffer!=='')throw new Exception('HLS_AAC_TRUNCATED');}
}
class DubTsAac {
    public $pmt=null,$pid=null,$psi=array(),$continuity=array(),$lastPacket=array(),$pes='',$frames,$output='';
    function __construct($frames) {$this->frames=$frames;}
    function section($pid,$payload,$start) {
        if($start) {
            if($payload==='')return;
            $pointer=ord($payload[0]);if($pointer>strlen($payload)-1)throw new Exception('HLS_TS_PSI');
            if($pointer && !empty($this->psi[$pid]))$this->psi[$pid].=substr($payload,1,$pointer);
            if(!empty($this->psi[$pid]))$this->parseSections($pid);
            $this->psi[$pid]=substr($payload,1+$pointer);
        } elseif(isset($this->psi[$pid]))$this->psi[$pid].=$payload;
        $this->parseSections($pid);
    }
    function parseSections($pid) {
        while(isset($this->psi[$pid]) && strlen($this->psi[$pid])>=3) {
            $s=$this->psi[$pid];if(ord($s[0])===255){$this->psi[$pid]='';return;}
            $length=3+((ord($s[1])&15)<<8)+ord($s[2]);
            if($length<12 || $length>1024)throw new Exception('HLS_TS_PSI');
            if(strlen($s)<$length)return;
            $s=substr($s,0,$length);$this->psi[$pid]=substr($this->psi[$pid],$length);
            if(!(ord($s[5])&1))continue;
            if($pid===0 && ord($s[0])===0) {
                for($i=8;$i+4<=$length-4;$i+=4) {
                    if(ord($s[$i]) || ord($s[$i+1])){$this->pmt=((ord($s[$i+2])&31)<<8)|ord($s[$i+3]);break;}
                }
            } elseif($pid===$this->pmt && ord($s[0])===2) {
                $i=12+((ord($s[10])&15)<<8)+ord($s[11]);$found=null;
                while($i+5<=$length-4) {
                    $type=ord($s[$i]);$epid=((ord($s[$i+1])&31)<<8)|ord($s[$i+2]);
                    $extra=((ord($s[$i+3])&15)<<8)|ord($s[$i+4]);
                    if($i+5+$extra>$length-4)throw new Exception('HLS_TS_PMT');
                    if($type===15 && $found===null)$found=$epid;
                    $i+=5+$extra;
                }
                if($found===null)throw new Exception('HLS_AAC_NOT_FOUND');
                if($this->pid!==null && $this->pid!==$found && $this->pes!=='')throw new Exception('HLS_TS_PID_CHANGE');
                $this->pid=$found;
            }
        }
    }
    function flushPes($complete=false) {
        if($this->pes==='')return;
        $b=$this->pes;$n=strlen($b);
        if($n<9 || substr($b,0,3)!=="\0\0\1" || (ord($b[3])&224)!==192 || (ord($b[6])&192)!==128)throw new Exception('HLS_TS_PES');
        $length=(ord($b[4])<<8)|ord($b[5]);$header=9+ord($b[8]);
        if($length && $n<$length+6){if($complete)throw new Exception('HLS_TS_TRUNCATED');return;}
        if($length)$b=substr($b,0,$length+6);
        if($header>strlen($b))throw new Exception('HLS_TS_PES');
        $this->output.=$this->frames->feed(substr($b,$header));$this->pes='';
    }
    function feed($bytes) {
        if(strlen($bytes)%188!==0)throw new Exception('HLS_TS_PACKET_SIZE');
        $this->output='';
        for($i=0,$n=strlen($bytes);$i<$n;$i+=188) {
            $p=substr($bytes,$i,188);if(ord($p[0])!==71)throw new Exception('HLS_TS_SYNC');
            $pid=((ord($p[1])&31)<<8)|ord($p[2]);$start=(ord($p[1])&64)!==0;
            if($pid!==0 && $pid!==$this->pmt && $pid!==$this->pid)continue;
            if((ord($p[1])&128) || (ord($p[3])&192))throw new Exception('HLS_TS_TRANSPORT');
            $control=(ord($p[3])>>4)&3;$at=4;$discontinuity=false;
            if(!$control)throw new Exception('HLS_TS_ADAPTATION');
            if($control&2){$len=ord($p[4]);if($len>183)throw new Exception('HLS_TS_ADAPTATION');if($len)$discontinuity=(ord($p[5])&128)!==0;$at=5+$len;}
            if(!($control&1) || $at>=188)continue;
            $cc=ord($p[3])&15;
            if(!$discontinuity && isset($this->continuity[$pid])) {
                if($cc===$this->continuity[$pid] && isset($this->lastPacket[$pid]) && $p===$this->lastPacket[$pid])continue;
                if($cc!==($this->continuity[$pid]+1)%16)throw new Exception('HLS_TS_PACKET_LOSS');
            }
            $this->continuity[$pid]=$cc;$this->lastPacket[$pid]=$p;$payload=substr($p,$at);
            if($pid===0 || $pid===$this->pmt){$this->section($pid,$payload,$start);continue;}
            if($pid===$this->pid) {
                if($start){$this->flushPes(true);$this->pes=$payload;}
                elseif($this->pes!=='')$this->pes.=$payload;
                if(strlen($this->pes)>2097152)throw new Exception('HLS_TS_PES_LIMIT');
                if(strlen($this->pes)>=6){$len=(ord($this->pes[4])<<8)|ord($this->pes[5]);if($len && strlen($this->pes)>=$len+6)$this->flushPes();}
            }
        }
        $out=$this->output;$this->output='';return $out;
    }
    function finish() {$this->output='';$this->flushPes(true);$this->frames->finish();return $this->output;}
}
class DubHlsAac {
    public $frames,$ts,$mode='';
    function __construct() {$this->frames=new DubAacFrames();$this->ts=new DubTsAac($this->frames);}
    static function stripId3($body) {
        while(substr($body,0,3)==='ID3') {
            if(strlen($body)<10)throw new Exception('HLS_ID3');$size=0;
            for($i=6;$i<10;$i++){if(ord($body[$i])&128)throw new Exception('HLS_ID3');$size=($size<<7)|ord($body[$i]);}
            $size+=10+(ord($body[5])&16?10:0);if($size>strlen($body))throw new Exception('HLS_ID3');$body=(string)substr($body,$size);
        }return $body;
    }
    function discontinuity() {
        // A discontinuity must end at complete frames; never splice half a PES.
        $tail=$this->mode==='ts'?$this->ts->finish():'';$this->frames->finish();
        $this->ts=new DubTsAac($this->frames);$this->mode='';return $tail;
    }
    function segment($body) {
        $body=self::stripId3($body);if($body==='')return '';
        if(substr($body,4,4)==='ftyp' || substr($body,4,4)==='styp' || substr($body,4,4)==='moof')throw new Exception('HLS_AAC_FMP4_UNSUPPORTED');
        $mode=$this->mode!==''?$this->mode:(ord($body[0])===71?'ts':'adts');
        $this->mode=$mode;return $mode==='ts'?$this->ts->feed($body):$this->frames->feed($body);
    }
    function finish() {$out=$this->mode==='ts'?$this->ts->finish():'';$this->frames->finish();return $out;}
}
function dub_hls_attributes($s) {
    $out=array();preg_match_all('/([A-Z0-9-]+)=("[^"]*"|[^,]*)/',$s,$matches,PREG_SET_ORDER);
    foreach($matches as $m)$out[$m[1]]=trim($m[2],'"');return $out;
}
function dub_hls_aac_playlist($body,$base) {
    if(strlen($body)>1048576 || strpos($body,'#EXTM3U')!==0)throw new Exception('HLS_PLAYLIST');
    $r=array('variants'=>array(),'segments'=>array(),'sequence'=>0.0,'target'=>4,'end'=>false);
    $variant=null;$key=null;$discontinuity=false;$sequence=0.0;
    foreach(explode("\n",$body) as $line) {
        $line=trim($line);if($line==='')continue;
        if(strpos($line,'#EXT-X-MEDIA-SEQUENCE:')===0){$v=substr($line,22);if(!preg_match('/^[0-9]{1,15}$/D',$v))throw new Exception('HLS_SEQUENCE');$r['sequence']=$sequence=(float)$v;}
        elseif(strpos($line,'#EXT-X-TARGETDURATION:')===0)$r['target']=max(1,min(30,(int)substr($line,22)));
        elseif(strpos($line,'#EXT-X-STREAM-INF:')===0)$variant=dub_hls_attributes(substr($line,18));
        elseif(strpos($line,'#EXT-X-KEY:')===0) {
            $a=dub_hls_attributes(substr($line,11));$method=dub_get($a,'METHOD','');
            if($method==='NONE')$key=null;
            elseif($method==='AES-128' && dub_get($a,'KEYFORMAT','identity')==='identity' && isset($a['URI'])) {
                $key=array('url'=>dub_resolve_url($base,$a['URI']),'iv'=>dub_get($a,'IV',''));dub_safe_upstream($key['url']);
                if($key['iv']!=='' && !preg_match('/^0x[a-fA-F0-9]{32}$/D',$key['iv']))throw new Exception('HLS_AES_IV');
            } else throw new Exception('HLS_ENCRYPTION_UNSUPPORTED');
        }
        elseif(strpos($line,'#EXT-X-BYTERANGE:')===0)throw new Exception('HLS_BYTERANGE_UNSUPPORTED');
        elseif(strpos($line,'#EXT-X-MAP:')===0)throw new Exception('HLS_AAC_FMP4_UNSUPPORTED');
        elseif($line==='#EXT-X-DISCONTINUITY')$discontinuity=true;
        elseif($line==='#EXT-X-ENDLIST')$r['end']=true;
        elseif($line[0]!=='#') {
            $url=dub_resolve_url($base,$line);dub_safe_upstream($url);
            if($variant!==null){$r['variants'][]=array('url'=>$url,'bandwidth'=>(int)dub_get($variant,'BANDWIDTH',0),'codecs'=>dub_get($variant,'CODECS',''));$variant=null;}
            else {$r['segments'][]=array('url'=>$url,'sequence'=>$sequence,'key'=>$key,'discontinuity'=>$discontinuity);$sequence++;$discontinuity=false;}
            if(count($r['segments'])>2000 || count($r['variants'])>32)throw new Exception('HLS_PLAYLIST_LIMIT');
        }
    }return $r;
}
function dub_hls_aac_iv($sequence) {
    $s='';for($i=0;$i<16;$i++){$s=chr((int)fmod($sequence,256)).$s;$sequence=floor($sequence/256);}return $s;
}
function dub_hls_aac_serve($lease,$tmp,$rootKey,$method,$range,$trace,$http=null) {
    if($range!=='' && !in_array($range,array('bytes=0-','bytes=0-0'),true)){header('Status: 416 Range Not Satisfiable');return;}
    $headers=function(){header('Content-Type: audio/aac');header('Cache-Control: no-store');header('Accept-Ranges: none');header('X-Content-Type-Options: nosniff');};
    if($method==='HEAD'){$headers();return;}
    $path=$tmp.'/lease-'.$rootKey.'.json';if($http===null)$http=new DubHttp($tmp.'/radio-cookies.txt',dirname(__FILE__).'/../certs/cacert.pem');
    $cancelled=function() use($path){clearstatcache();$current=dub_read($path);return connection_aborted() || empty($current['url']) || !empty($current['ended']) || dub_get($current,'expires',0)<time();};
    $http->maxResponse=1048576;$url=$lease['url'];$demux=new DubHlsAac();$next=null;$sent=false;$bytes=0;$waitSince=microtime(true);$keyCache=array();
    try {
        dub_debug('hls_start',array('format'=>'aac','source'=>'hls'));
        while(!$cancelled()) {
            $http->maxResponse=1048576;$body=$http->request('GET',$url);$base=$http->lastUrl;$list=dub_hls_aac_playlist($body,$base);
            for($depth=0;$list['variants'];$depth++) {
                if($depth>=3)throw new Exception('HLS_MASTER_DEPTH');$choice=null;
                foreach($list['variants'] as $v) {
                    if($v['codecs']!=='' && strpos($v['codecs'],'mp4a')===false)continue;
                    if($choice===null || $v['bandwidth']>$choice['bandwidth'])$choice=$v;
                }
                if(!$choice)throw new Exception('HLS_AAC_NOT_FOUND');$url=$choice['url'];
                $body=$http->request('GET',$url);$list=dub_hls_aac_playlist($body,$http->lastUrl);
            }
            $segments=$list['segments'];if(!$segments)throw new Exception('HLS_EMPTY');
            if($next===null)$next=$segments[$list['end']?0:max(0,count($segments)-2)]['sequence'];
            if($segments[0]['sequence']>$next)throw new Exception('HLS_SEQUENCE_GAP');
            $advanced=false;
            foreach($segments as $segment) {
                if($cancelled())break;
                if($segment['sequence']<$next)continue;
                if($segment['sequence']!==$next)throw new Exception('HLS_SEQUENCE_GAP');
                $http->maxResponse=4194304;$media=$http->request('GET',$segment['url']);
                if($segment['key']) {
                    if(!function_exists('openssl_decrypt'))throw new Exception('HLS_AES_UNAVAILABLE');
                    $key=$segment['key'];$cacheKey=sha1($key['url']);
                    if(!isset($keyCache[$cacheKey])){$http->maxResponse=16;$keyCache=array($cacheKey=>$http->request('GET',$key['url']));}
                    if(strlen($keyCache[$cacheKey])!==16)throw new Exception('HLS_AES_KEY');
                    $iv=$key['iv']!==''?pack('H*',substr($key['iv'],2)):dub_hls_aac_iv($segment['sequence']);
                    $media=openssl_decrypt($media,'AES-128-CBC',$keyCache[$cacheKey],1,$iv);if($media===false)throw new Exception('HLS_AES_DECRYPT');
                }
                $output=$segment['discontinuity']?$demux->discontinuity():'';$output.=$demux->segment($media);
                if($output!=='') {
                    if(!$sent){$headers();$sent=true;$trace('data',200,strlen($output));}
                    echo $output;@flush();$bytes+=strlen($output);$waitSince=microtime(true);
                }
                $next++;$advanced=true;
            }
            if($list['end']) { $tail=$demux->finish();if($tail!==''){if(!$sent){$headers();$trace('data',200,strlen($tail));$sent=true;}echo $tail;@flush();}break; }
            if(microtime(true)-$waitSince>max(25,$list['target']*4))throw new Exception('HLS_STALLED');
            $until=microtime(true)+max(0.5,min(2,$list['target']/2));
            do {if($cancelled())break;usleep(100000);}while(microtime(true)<$until);
        }
    } catch(Exception $e) {
        $code=$e instanceof DubHttpException?'HLS_NETWORK':$e->getMessage();
        if(!preg_match('/^HLS_[A-Z0-9_]{1,48}$/D',$code))$code='HLS_AAC_FAILED';
        $trace('network',502,0);dub_debug('hls_error',array('code'=>$code,'bytes'=>$bytes));
        if(!$sent)header('Status: 502 Bad Gateway');
    }
}
