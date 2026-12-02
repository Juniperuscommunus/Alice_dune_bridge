<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));require $base.'/plugin/lib/common.php';require $base.'/plugin/lib/yandex.php';
$dir=$argv[1];dub_dir($dir);DubDebug::init($dir,$dir);$checks=0;
function check($ok,$why) {global $checks;if(!$ok)throw new Exception($why);$checks++;}
check(DUB_VERSION==='3.0.7' && DubDebug::VERSION===DUB_VERSION,'shared runtime version');
check(!method_exists('DubYandex','ensureMusicAlias'),'no automatic scenario creation method');
$actual='/data/data/com.dunehd.app/flashdata/plugins/yandex_dune_bridge';
$status=dub_read('/data/data/com.dunehd.app/tmp/plugins/yandex_dune_bridge/status.json');
$pid=(string)dub_get($status,'pid','');$cmdline=preg_match('/^[1-9][0-9]{0,9}$/D',$pid)?@file_get_contents('/proc/'.$pid.'/cmdline'):false;
if($cmdline!==false && !empty($status['service']) && time()-(int)dub_get($status,'updated',0)<20) {
    $version=$status['version'];$status['version']=DUB_VERSION;
    check(dub_service_current($status,$actual,$cmdline),'real Dune process identity satisfies optimized GUI startup check');
    $status['version']='older-version';check(!dub_service_current($status,$actual,$cmdline),'version mismatch requires launcher fallback');
    echo 'OBSERVED_WORKER_VERSION '.$version."\n";
}
$safe=DubDebug::safe(array('curl'=>'7.67.0','audio_track.0.codec'=>'MPEG','playback_url'=>'http://private.invalid/?token=secret'));
check($safe['curl']==='7.67.0' && $safe['audio_track.0.codec']==='MPEG','diagnostic versions and codec retained');
check(strpos($safe['playback_url'],'secret')===false,'stream URL remains private');
echo 'TOTAL '.$checks." native cleanup checks passed\n";
