<?php
require dirname(__FILE__).'/buttons206.php';
$matrixChecks=$checks;
$variants=array(array('tv188b','261101_0347_r25'),array('tv188b','261021_0117_r25'),array('tv388a','261101_0347_r25'),array('new-dune','260101_0000_r22'),array('','270101_0101_r26'));
foreach($variants as $index=>$variant) {
    $native=array('protocol_version'=>'6','player_state'=>'navigator','product_id'=>$variant[0],'firmware_version'=>$variant[1]);
    $assessment=DubDune::assess($native);
    check($assessment['code']==='DUNE_READY','variant '.$index.' passes capability assessment');
    $matrixTmp=$dir.'/matrix-'.$index; $matrixData=$dir.'/matrix-data-'.$index;dub_dir($matrixTmp);dub_dir($matrixData);
    $device=new DubDune($matrixTmp,$base.'/plugin');$device->configureHifi($assessment);
    check($device->hifiAvailable && $device->audioJobs instanceof DubAudioJobs,'variant '.$index.' enables shared prepared music policy');
    check($device->musicCandidates()===array('flac','flac-mp4','mp3'),'variant '.$index.' requests only MP3');
    $adapter=new NativeAdapter();$adapter->d=$device;$device->http=$adapter;
    $prepared=new PreparedJobs($matrixTmp,$base.'/plugin');$device->audioJobs=$prepared;
    $source=new MusicAdapter();$source->codec='mp3';
    $controller=new DubBridge($device,$source,function($p){},$matrixData,$matrixTmp,'midi');
    $controller->update(state('9900'));$controller->connect();
    check($controller->loadingJob!=='' && $source->requested===array('flac','flac-mp4','mp3') && $adapter->launches===0,'variant '.$index.' prepares before launching');
    $prepared->ready($controller->loadingJob);step($controller);step($controller);$adapter->s['playback_position']='1';step($controller);
    check($device->hifi && $device->nativeQueue && $device->queue['ext']==='bin' && $adapter->launches===1,'variant '.$index.' uses the same Hi-Fi MP3 queue');
    $playlist=dub_queue_body($device->queue,$device->base);
    check(substr_count($playlist,'engine:3,show_in_recent:0')===128,'variant '.$index.' retains original Hi-Fi engine parameters');
    dub_apply_bridge_command(array('action'=>'disconnect','source'=>'button'),$controller,true,true);
    $device->selectSession('FmRadio');
    check(!$device->hifi && $device->nativeQueue,'variant '.$index.' keeps radio in ordinary-player playlist');
    $device->selectSession('Track');
    check($device->hifi && $device->nativeQueue,'variant '.$index.' returns music to shared Hi-Fi mode');
}
$invalid=new DubDune($dir.'/invalid-policy',$base.'/plugin');
$invalid->configureHifi(array('code'=>'DUNE_PROTOCOL_OLD'));
check(!$invalid->hifiAvailable && !$invalid->audioJobs,'failed capability probe never enables music policy');
echo 'TOTAL '.($checks-$matrixChecks)." universal 2.0.7 checks passed\n";
