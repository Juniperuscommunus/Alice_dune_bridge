<?php
require dirname(__FILE__).'/../plugin/lib/common.php';
require dirname(__FILE__).'/../plugin/lib/yandex.php';
require dirname(__FILE__).'/../plugin/lib/audio_cache.php';
$tmp=$argv[1].'/tmp/plugins/yandex_dune_bridge'; $mode=isset($argv[2])?$argv[2]:'flac'; $aac=$mode==='aac' || $mode==='cancel-aac'; $mp3=$mode==='mp3' || $mode==='mp3-tags' || $mode==='cancel-mp3'; $id=str_repeat($mp3?'f':($aac?'e':'d'),32);
if($mode==='cancel-aac' || $mode==='cancel-mp3') { $jobs=new DubAudioJobs($tmp,dirname(__FILE__).'/../plugin'); $jobs->cancel($id); exit; }
dub_write($tmp.'/status.json',array('service'=>true,'updated'=>time()));
dub_write($tmp.'/audio-job-'.$id.'.json',array('id'=>$id,'url'=>'http://fixture.invalid/'.($mp3?'real-mp3.mp3':($aac?'real-aac.mp4':'real-flac.mp4')).'?sign=test-only','codec'=>$mp3?'mp3':($aac?'aac-mp4':'flac-mp4'),'expires'=>time()+30));
if($mode==='mp3-tags') { $job=dub_read($tmp.'/audio-job-'.$id.'.json'); $job['title']='Название теста'; $job['artist']='Исполнитель теста'; dub_write($tmp.'/audio-job-'.$id.'.json',$job); }
if(!dub_prepare_flac_job($tmp,dirname(__FILE__).'/../plugin',$id,$argv[1].'/control')) exit(1);
