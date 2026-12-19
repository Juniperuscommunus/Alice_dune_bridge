<?php
/* Spool FLAC frames directly from the public v3.2.2 MP4 range reader.
 * Raw FLAC/MP3 keep M10Download's original transport. No audio encoding. */
require_once dirname(__FILE__).'/music10_io.php';
require_once dirname(__FILE__).'/music10_range_source.php';
class M10RangeSource extends DubMusicSource {
    public $owner,$etag='',$status=0,$error=0;
    function __construct($owner,$url){
        $this->owner=$owner;$this->url=$url;$this->ca=$owner->root.'/certs/cacert.pem';
        $this->cancel=array($owner,'sourceCancelled');
    }
    function acceptResponse($ok,$errno,$status,$headers,$body,$at,$end){
        $this->status=$status;$this->error=$errno;
        if(in_array($status,array(401,403),true))throw new Exception('M10_URL_EXPIRED');
        if($status===200)throw new Exception('M10_SOURCE_CHANGED');
        $tag=dub_get($headers,'etag','');
        if($status===206 && (strlen($tag)>256 || strpos($tag,"\r")!==false || strpos($tag,"\n")!==false || ($this->etag!=='' && $tag!==$this->etag)))throw new Exception('M10_SOURCE_CHANGED');
        if($ok===false && in_array($status,array(0,206),true))throw new Exception('M10_RANGE_NETWORK');
        // Old firmware libcurl may report success for a truncated response.
        // Retry only a short body whose range and identity still match.
        if($status===206 && preg_match('/^bytes (\d+)-(\d+)\/(\d+)$/D',dub_get($headers,'content-range',''),$m)
            && (float)$m[1]===(float)$at && (float)$m[2]===min((float)$end,(float)$m[3]-1)
            && (!$this->length || (float)$m[3]===(float)$this->length)
            && strtolower(dub_get($headers,'content-encoding','identity'))==='identity'
            && strlen($body)<(float)$m[2]-$at+1)throw new Exception('M10_RANGE_NETWORK');
        $bytes=parent::acceptResponse($ok,$errno,$status,$headers,$body,$at,$end);
        if($this->etag==='' && $tag!=='' && strpos($tag,'W/')!==0)$this->etag=$tag;
        return $bytes;
    }
    function fetch($at,$count){
        $attempt=0;
        while(true){
            if($this->owner->sourceCancelled())throw new Exception($this->owner->cancelled()?'M10_CANCELLED':'M10_NETWORK');
            $this->status=0;$this->error=0;
            try{$bytes=parent::fetch($at,$count);$this->owner->lastSuccess=$this->owner->clock();return $bytes;}
            catch(Exception$e){
                if($this->owner->cancelled())throw new Exception('M10_CANCELLED');
                $code=$e->getMessage();
                if(in_array($code,array('M10_URL_EXPIRED','M10_SOURCE_CHANGED'),true))throw $e;
                if(!in_array($this->status,array(0,408,429,500,502,503,504),true) && $code!=='M10_RANGE_NETWORK')throw new Exception($this->status>=400?'M10_HTTP_'.$this->status:'M10_SOURCE_CHANGED');
                if(++$attempt>6 || $this->owner->clock()-$this->owner->lastSuccess>=30)throw new Exception('M10_NETWORK');
                $this->owner->state['retries']++;$this->owner->state['http']=$this->status;$this->owner->state['curl']=$this->error;$this->owner->publish(true);
                $this->owner->backoff($attempt);
            }
        }
    }
}
class M10MusicDownload extends M10Download {
    public $sourceFactory=null,$refreshed=false,$planSignature='';
    function sourceCancelled(){ $this->publish();return $this->cancelled() || $this->clock()-$this->lastSuccess>30; }
    function backoff($attempt){$delay=min(2,0.2*$attempt);if($this->sleep)call_user_func($this->sleep,$delay);else usleep((int)($delay*1000000));}
    function source($info){return $this->sourceFactory?call_user_func($this->sourceFactory,$this,$info):new M10RangeSource($this,$info['url']);}
    function fingerprint($p){return hash('sha256',json_encode(array($p['header'],$p['segments'],$p['length'],$p['source_length'])));}
    function refreshedPlan($old,$expected){
        if($this->refreshed || ($this->written>0 && $old->etag===''))throw new Exception('M10_HTTP_403');
        $this->refreshed=true;$info=$this->getInfo();if($info['codec']!=='flac-mp4')throw new Exception('M10_SOURCE_CHANGED');
        $source=$this->source($info);$plan=dub_music_plan($source,'flac-mp4');
        if(($old->etag!=='' && $old->etag!==$source->etag) || ($expected!=='' && $expected!==$this->fingerprint($plan)))throw new Exception('M10_SOURCE_CHANGED');
        return array($source,$plan);
    }
    function put($out,$bytes){
        if($this->cancelled())throw new Exception('M10_CANCELLED');
        $at=0;$length=strlen($bytes);if($length>$this->total-$this->written)throw new Exception('M10_LENGTH');
        while($at<$length){$n=fwrite($out,substr($bytes,$at));if(!$n)throw new Exception('M10_STORAGE');$at+=$n;$this->written+=$n;}
        if(strlen($this->signature)<10)$this->signature.=substr($bytes,0,10-strlen($this->signature));
        if(!fflush($out))throw new Exception('M10_STORAGE');$this->publish(empty($this->state['ready']));
    }
    function run(){
        $this->state=array('state'=>'resolving','ready'=>false,'bytes'=>0,'pid'=>getmypid(),'retries'=>0);$this->publish(true);$out=null;
        try{
            $info=$this->getInfo();
            if($info['codec']!=='flac-mp4'){
                $original=$this->resolve;$pending=true;
                $this->resolve=function()use($original,$info,&$pending){if($pending){$pending=false;return $info;}return call_user_func($original);};
                return parent::run();
            }
            $this->lastSuccess=$this->clock();$source=$this->source($info);
            $this->state['state']='downloading';$this->publish(true);
            try{$plan=dub_music_plan($source,'flac-mp4');}catch(Exception$e){if($e->getMessage()!=='M10_URL_EXPIRED')throw $e;list($source,$plan)=$this->refreshedPlan($source,'');}
            $this->planSignature=$this->fingerprint($plan);$header=base64_decode($plan['header'],true);
            $this->total=(int)$plan['length'];$this->codec='flac';
            if($header===false || substr($header,0,4)!=='fLaC' || $this->total<=strlen($header) || $this->total>self::MAX_FILE)throw new Exception('M10_FORMAT');
            $free=@disk_free_space($this->tmp);if($free!==false && $free<$this->total+8388608)throw new Exception('M10_STORAGE');
            $this->file=$this->tmp.'/cache-'.$this->id.'.flac';$out=fopen($this->file,'xb');if(!$out)throw new Exception('M10_STORAGE');@chmod($this->file,0600);
            $this->put($out,$header);$buffer='';
            foreach($plan['segments']as$segment){
                if($segment['output']!==$this->written+strlen($buffer))throw new Exception('M10_LENGTH');
                $at=$segment['source'];$left=$segment['length'];
                while($left>0){
                    if($this->cancelled())throw new Exception('M10_CANCELLED');$n=min(65536,$left);
                    try{$bytes=$source->read($at,$n);}catch(Exception$e){if($e->getMessage()!=='M10_URL_EXPIRED')throw $e;list($source,$checked)=$this->refreshedPlan($source,$this->planSignature);$bytes=$source->read($at,$n);}
                    if(strlen($bytes)!==$n)throw new Exception('M10_LENGTH');$buffer.=$bytes;$at+=$n;$left-=$n;
                    while(strlen($buffer)>=65536){$this->put($out,substr($buffer,0,65536));$buffer=substr($buffer,65536);}
                }
            }
            if($buffer!=='')$this->put($out,$buffer);
            if($this->written!==$this->total || !$this->signatureOK())throw new Exception('M10_LENGTH');
            if($this->cancelled())throw new Exception('M10_CANCELLED');fclose($out);$out=null;
            $this->state['state']='complete';$this->publish(true);return true;
        }catch(Exception$e){
            if(is_resource($out))fclose($out);$code=$e->getMessage();if(!preg_match('/^M10_[A-Z0-9_]+$/D',$code))$code='M10_PREPARE';
            $this->state['state']='failed';$this->state['code']=$code;$this->publish(true);dub_debug('music10',array('phase'=>'download_failed','code'=>$code,'bytes'=>$this->written));return false;
        }
    }
}
