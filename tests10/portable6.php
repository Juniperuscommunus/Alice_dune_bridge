<?php
/* Fresh files per fixture: PHP 5.3 on Windows cannot emulate Linux atomic rename. */
error_reporting(E_ALL);date_default_timezone_set('UTC');
class DunePluginFw {public static $instance;}
require dirname(__FILE__).'/../plugin/main.php';require dirname(__FILE__).'/../plugin/lib/yandex.php';require dirname(__FILE__).'/../plugin/lib/bridge.php';
class PortableUi6 extends DubPluginFw {function initPaths(){}function start($r=false){}}
$count=0;
foreach(array('normal','hifi')as$mode){
 $u=new PortableUi6();$u->tmp=$argv[1].'/'.$mode;$u->data=$u->tmp;$u->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';dub_dir($u->tmp);
 $id=str_repeat('a',32);$g=str_repeat('b',32);$job=str_repeat('c',32);
 $q=array('id'=>$id,'hifi'=>$mode==='hifi','slots'=>array($g,str_repeat('d',32)),'ext'=>'bin','expires'=>time()+500,'titles'=>array('Title'));
 dub_write($u->tmp.'/queue-'.$id.'.json',$q);
 $v=$u->vodInfo($id.':0');$url=$v['series'][0]['playback_url'];
 if((strpos($url,'engine:3')!==false)!==($mode==='hifi'))throw new Exception('wrong decoder');
 if(trim($v['name'])==='' || trim($v['series'][1]['name'])==='')throw new Exception('blank VOD title prevents native launch');
 if(empty($v['advert_mode']) || $v['actions']['key_stop']['params']['control_id']!=='music10_stop' || $v['actions']['key_pause']['params']['control_id']!=='music10_pause')throw new Exception('player controls lost');
 $file=$u->tmp.'/art-'.$job.'.jpg';copy(dirname(__FILE__).'/cover.jpg',$file);
 m10_display_publish($u->tmp,$id,$g,$file,time()+500);
 $a=$u->coverTick(array('cover_queue'=>$id,'cover_shown'=>''));
 if($a['handler_string_id']!=='plugin_update_osd' || count($a['data']['components'])!==1 || $a['data']['components'][0]['image_url']!==$u->base.'cover/art-'.$job.'.jpg')throw new Exception('separate picture action missing');
 $post=$a['data']['post_action'];$shown=$post['data']['actions']['timer']['params']['cover_shown'];
 $same=$u->coverTick(array('cover_queue'=>$id,'cover_shown'=>$shown));
 if($same['handler_string_id']!=='change_behaviour' || isset($same['data']['actions']))throw new Exception('unchanged image unnecessarily rewrites controls');
 if(m10_display_image($u->tmp,'../auth.json')!=='')throw new Exception('image path traversal');
 $d=new DubDune($u->tmp,dirname(__FILE__).'/../plugin');$d->configureHifi(array('code'=>'DUNE_READY'));$d->musicPlayer=$mode;$d->selectSession('Track');
 if(!$d->nativeQueue || $d->hifi!==($mode==='hifi'))throw new Exception('wrong queue type');
 $count++;
}
$r=DubDune::assess(array('protocol_version'=>'6','player_state'=>'navigator','product_id'=>'realtek-fixture','firmware_version'=>'261205_0347_r25'));
if($r['code']!=='DUNE_READY')throw new Exception('capability fixture rejected');
echo json_encode(array('passed'=>true,'decoder_modes'=>$count,'php_int_size'=>PHP_INT_SIZE,'separate_image_action'=>true,'valid_transition_title'=>true,'realtek_hardware_tested'=>false))."\n";
