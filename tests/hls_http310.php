<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/hls_aac.php';
$dir=$argv[1];dub_dir($dir);$root=str_repeat('a',32);$lease=array('url'=>'https://radio.yandex.net/master.m3u8','expires'=>time()+60);dub_write($dir.'/lease-'.$root.'.json',$lease);
class HlsHttp310 {
    public $maxResponse=0,$lastUrl='',$calls=array(),$files=array(),$lists=array();
    function request($method,$url) {
        $this->lastUrl=$url;$this->calls[]=$url;
        if(isset($this->lists[$url])){$body=$this->lists[$url][0];if(count($this->lists[$url])>1)array_shift($this->lists[$url]);}
        elseif(isset($this->files[$url]))$body=$this->files[$url];
        else throw new Exception('missing_fixture');
        if(strlen($body)>$this->maxResponse)throw new Exception('response_limit');return $body;
    }
}
$checks=0;function httpcheck310($v,$why){global $checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
$aac=file_get_contents($base.'/tests/fixtures/radio310.aac');$ts=file_get_contents($base.'/tests/fixtures/radio310.ts');$trace=array();$record=function($code,$http,$bytes)use(&$trace){$trace[]=array($code,$http,$bytes);};
$http=new HlsHttp310();$http->files=array(
    'https://radio.yandex.net/master.m3u8'=>"#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=128000,CODECS=\"mp4a.40.2\"\nlist.m3u8\n",
    'https://radio.yandex.net/list.m3u8'=>"#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:10\n#EXTINF:2,\na.ts\n#EXTINF:2,\nb.ts\n#EXT-X-ENDLIST\n",
    'https://radio.yandex.net/a.ts'=>substr($ts,0,188*170),'https://radio.yandex.net/b.ts'=>substr($ts,188*170));
ob_start();dub_hls_aac_serve($lease,$dir,$root,'GET','',$record,$http);$out=ob_get_clean();
httpcheck310($out===$aac,'master playlist and two TS segments produce exact uninterrupted reference AAC');
httpcheck310($trace && $trace[0][0]==='data' && $trace[0][1]===200,'startup trace confirms audio bytes, not just playlist download');
$http=new HlsHttp310();$url=$lease['url'];$http->lists[$url]=array(
    "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXT-X-MEDIA-SEQUENCE:100\n#EXTINF:1,\n100.aac\n#EXTINF:1,\n101.aac\n#EXTINF:1,\n102.aac\n",
    "#EXTM3U\n#EXT-X-TARGETDURATION:1\n#EXT-X-MEDIA-SEQUENCE:101\n#EXTINF:1,\n101.aac\n#EXTINF:1,\n102.aac\n#EXTINF:1,\n103.aac\n#EXT-X-ENDLIST\n");
foreach(array(100,101,102,103) as $i)$http->files['https://radio.yandex.net/'.$i.'.aac']=$aac;
ob_start();dub_hls_aac_serve($lease,$dir,$root,'GET','bytes=0-',$record,$http);$out=ob_get_clean();
httpcheck310($out===$aac.$aac.$aac,'sliding live playlist begins near live edge and never duplicates overlapping segments');
httpcheck310(!in_array('https://radio.yandex.net/100.aac',$http->calls,true) && count(array_keys($http->calls,'https://radio.yandex.net/102.aac',true))===1,'old and repeated live segments are not requested');
$http=new HlsHttp310();$key='0123456789abcdef';$iv=dub_hls_aac_iv(42);
$http->files=array($url=>"#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:42\n#EXT-X-KEY:METHOD=AES-128,URI=\"key\"\n#EXTINF:3,\na.aac\n#EXT-X-ENDLIST\n",'https://radio.yandex.net/key'=>$key,'https://radio.yandex.net/a.aac'=>openssl_encrypt($aac,'AES-128-CBC',$key,1,$iv));
ob_start();dub_hls_aac_serve($lease,$dir,$root,'GET','',$record,$http);$out=ob_get_clean();
httpcheck310($out===$aac,'AES-128 media is decrypted and emitted with unchanged AAC frames');
$http=new HlsHttp310();ob_start();dub_hls_aac_serve($lease,$dir,$root,'HEAD','',$record,$http);$out=ob_get_clean();httpcheck310($out==='' && !$http->calls,'HEAD never opens an endless upstream stream');
echo 'TOTAL '.$checks." HLS HTTP flow checks passed\n";
