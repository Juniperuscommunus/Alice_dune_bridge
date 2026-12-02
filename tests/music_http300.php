<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';require_once $base.'/plugin/lib/music_stream.php';
// Loopback fixture injection only; production URL validation is unchanged.
class FixtureHttp300 extends DubMusicSource {function __construct($url){$this->url=$url;$this->ca='';}}
class FixtureFile300 extends DubMusicSource {
    function __construct($path){$this->url=substr($path,5);}
    function fetch($at,$count){
        $total=filesize($this->url);$end=min($at+$count-1,$total-1);$f=fopen($this->url,'rb');fseek($f,$at);$b='';
        while(strlen($b)<$end-$at+1){$v=fread($f,min(65536,$end-$at+1-strlen($b)));if($v==='')break;$b.=$v;usleep(1000);}fclose($f);
        $this->downloaded+=strlen($b);return $this->acceptResponse(true,0,206,array('content-range'=>'bytes '.$at.'-'.$end.'/'.$total),$b,$at,$end);
    }
}
$kind=substr($argv[1],0,5)==='file:'?'FixtureFile300':'FixtureHttp300';
$source=new $kind($argv[1]);$plan=dub_music_plan($source,$argv[2]);
echo json_encode(array('ready'=>true,'plan'=>$plan))."\n";flush();
$out=fopen($argv[3],'wb');$source=new $kind($argv[1]);$source->length=$plan['source_length'];$chunks=0;
$sent=dub_music_emit($plan,$source,0,$plan['length']-1,function($b)use($out,&$chunks){fwrite($out,$b);$chunks++;},function()use(&$chunks,$argv){return isset($argv[4]) && $chunks>=3;});fclose($out);
echo json_encode(array('sent'=>$sent,'downloaded'=>$source->downloaded,'chunks'=>$chunks))."\n";
