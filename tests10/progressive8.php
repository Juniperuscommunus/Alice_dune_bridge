<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/yandex.php';require $base.'/plugin/lib/music10_progressive.php';
class M10ObservedDownload extends M10MusicDownload {
    public $logical=100,$firstReady=null,$states=array(),$failAt=0;
    function clock(){return $this->logical;}
    function publish($force=false){
        parent::publish($force);
        if(!empty($this->state['ready']) && $this->firstReady===null)$this->firstReady=array('bytes'=>$this->written,'length'=>$this->total,'time'=>$this->logical-100,'state'=>$this->state['state']);
    }
}
class M10ObservedSource extends M10RangeSource {
    function acceptResponse($ok,$errno,$status,$headers,$body,$at,$end){
        $bytes=parent::acceptResponse($ok,$errno,$status,$headers,$body,$at,$end);
        $this->owner->logical+=strlen($bytes)/200000;return $bytes;
    }
}
$tmp=$argv[1];dub_dir($tmp);$id=str_repeat('a',32);$url=$argv[2];$codec=$argv[3];$mode=$argv[4];$resolves=0;
$job=array('track'=>'123','duration'=>32,'expires'=>time()+600);dub_write($tmp.'/music10-job-'.$id.'.json',$job);
$resolve=function()use($url,$codec,$mode,&$resolves){$resolves++;return array('url'=>$url.'?token='.($resolves===1?'old':'fresh'),'codec'=>($mode==='changedcodec' && $resolves>1?'mp3':$codec));};
$d=new M10ObservedDownload($tmp,$base.'/plugin',$id,$job,$resolve,null,function($url){});
$d->sourceFactory=function($owner,$info){return new M10ObservedSource($owner,$info['url']);};$d->sleep=function($s){};
if($mode==='cancel')$d->cancel=function()use($d){return $d->written>1048576;};
if($mode==='resolvefail')$d->resolve=function(){throw new Exception('M10_AUTH_REQUIRED');};
if($mode==='storage')file_put_contents($tmp.'/cache-'.$id.'.flac','existing file');
$ok=$d->run();$s=m10_state($tmp,$id);
echo json_encode(array('ok'=>$ok,'state'=>$s['state'],'code'=>dub_get($s,'code',''),'bytes'=>dub_get($s,'bytes',0),'length'=>dub_get($s,'length',0),'ready'=>dub_get($s,'ready',false),'retries'=>dub_get($s,'retries',0),'file'=>dub_get($s,'file',''),'first_ready'=>$d->firstReady,'logical_full_download_seconds'=>$d->logical-100,'resolves'=>$resolves))."\n";
