<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
class DunePluginFw{public static $instance;function get_out_type_code($op){return $op;}}
define('PLUGIN_OP_GET_FOLDER_VIEW','get_folder_view');define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','get_next_folder_view');define('PLUGIN_OP_HANDLE_USER_INPUT','handle_user_input');
require dirname(__FILE__).'/../plugin/main.php';
class Ui10 extends DubPluginFw{function initPaths(){}function start($r=false){}}
$u=new Ui10();$u->tmp=$argv[1];$u->data=$argv[1];$u->root=dirname(__FILE__).'/../plugin';$u->base='http://127.0.0.1/cgi-bin/plugins/yandex_dune_bridge/';dub_dir($u->tmp);
$id=str_repeat('a',32);$g=str_repeat('b',32);dub_write($u->tmp.'/queue-'.$id.'.json',array('slots'=>array($g),'ext'=>'bin','expires'=>time()+500,'titles'=>array('Title')));
$v=$u->vodInfo($id.':0');$keys=array('key_fwd','key_rew','key_slow','key_left','key_right','key_search','key_0','key_1','key_2','key_3','key_4','key_5','key_6','key_7','key_8','key_9');
foreach($keys as$k)if($v['actions'][$k]['params']['control_id']!=='music10_block_seek')throw new Exception('seek key not blocked '.$k);
if(empty($v['advert_mode']) || $v['actions']['key_pause']['params']['control_id']!=='music10_pause' || $v['actions']['key_play']['params']['control_id']!=='music10_play')throw new Exception('quiet VOD must retain explicit Pause/Play controls');
if($v['actions']['key_stop']['params']['control_id']!=='music10_stop')throw new Exception('STOP missing');
$u->handle(array('control_id'=>'music10_stop'));$r=dub_read($u->tmp.'/music10-control.json');if($r['command']!=='stop')throw new Exception('STOP not delivered');@unlink($u->tmp.'/music10-control.json');
foreach($keys as$k){$u->handle(array('control_id'=>'music10_block_seek'));if(is_file($u->tmp.'/music10-control.json'))throw new Exception('seek generated a command');}
$out=dub_json($u->call_plugin(json_encode(array('op_type_code'=>'get_vod_info','input_data'=>array('media_url'=>$id.':0')))));
if(!empty($out['is_error']) || empty($out['data']['series']))throw new Exception('SDK VOD dispatcher missing');
dub_write($u->tmp.'/active.json',array('generation'=>$g,'url'=>$u->base.'playlist/'.$id.'.m3u','kind'=>'playlist','expires'=>time()+30));$a=$u->play();if($a['handler_string_id']!=='playlist_play' || empty($a['data']['url']) || isset($a['data']['media_url']))throw new Exception('SDK VOD action must contain vod_info');
// A permanent discovery failure must not look like a twenty-second wait.
dub_write($u->tmp.'/status.json',array('service'=>true,'updated'=>time(),'account'=>true,'local_connected'=>false,'local_code'=>'STATION_ID_MISMATCH'));
$text='';foreach($u->detailDefs() as $row)$text.=dub_get(dub_get($row,'specific_def',array()),'caption','').' ';
if(strpos($text,'Выбранная Станция не найдена')===false || strpos($text,'Станция: подключение, подождите до 20 секунд')!==false)throw new Exception('discovery error hidden behind wait message');
require_once dirname(__FILE__).'/../plugin/lib/wire.php';
$endpoint=array('device_id'=>'aabbccdd-0011','platform'=>'yandexmidi','host'=>'192.168.1.9','port'=>1961);
$diag=DubDNS::identityDiagnostic(array('aabbccdd-0011'=>$endpoint),'aabbccdd0011','yandexmidi');
if($diag['matched'] || !$diag['candidates'][0]['separator_only_difference'])throw new Exception('diagnostic must identify format difference without silently selecting a speaker');
$safe=DubDebug::safe($diag);
if($safe['expected']['sha256']!==$diag['expected']['sha256'] || $safe['candidates'][0]['platform']!=='yandexmidi' || strpos(json_encode($safe),'aabbccdd')!==false || strpos(json_encode($safe),'192.168')!==false)throw new Exception('discovery diagnostic privacy or usefulness regression');
// Manual endpoint editing is bound to the selected cloud Station, never shared.
dub_config_patch($u->data,array('station'=>'cloud-a'));
$dialog=$u->handle(array('control_id'=>'station_ip_open'));
for($n=0;$n<4;$n++){$field=$dialog['data']['defs'][$n+1];if($field['name']!=='station_ip_'.$n || empty($field['specific_def']['numeric']) || !empty($field['specific_def']['has_osk']))throw new Exception('IP editor must use digits only');}
if($dialog['data']['actions']['key_return']['params']['control_id']!=='station_ip_save')throw new Exception('Return must save IP');
$action=$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-a','station_ip_0'=>'192','station_ip_1'=>'168','station_ip_2'=>'1','station_ip_3'=>'13'));
if(dub_get(dub_get($u->config(),'station_ips',array()),'cloud-a')!=='192.168.1.13' || $action['handler_string_id']!=='close_dialog_and_run')throw new Exception('manual address not saved or parent not refreshed');
$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-b','station_ip'=>'192.168.1.14'));
$saved=$u->config();if(isset($saved['station_ips']['cloud-b']))throw new Exception('stale keyboard changed another Station');
$invalid=$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-a','station_ip'=>'8.8.8.8'));
if($invalid['handler_string_id']!=='plugin_show_error' || dub_get(dub_get($u->config(),'station_ips',array()),'cloud-a')!=='192.168.1.13')throw new Exception('invalid endpoint saved');
$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-a','station_ip'=>''));
$saved=$u->config();if(isset($saved['station_ips']['cloud-a']))throw new Exception('automatic discovery not restored');
$scalar=dub_json($u->call_plugin(json_encode(array('op_type_code'=>'get_vod_info','input_data'=>$id.':0'))));
if(!empty($scalar['is_error']) || empty($scalar['data']['series']))throw new Exception('scalar SDK VOD context rejected');
$bad=dub_json($u->call_plugin(json_encode(array('op_type_code'=>'get_vod_info','input_data'=>'bridge_start'))));
$msg=implode(' ',$bad['error_action']['data']['msg_lines']);
if(empty($bad['is_error']) || strpos($msg,'очередь')===false || strpos($msg,'хранилищ')!==false)throw new Exception('queue failure mislabeled as storage');
$u->handle(array('control_id'=>'music10_pause'));$control=dub_read($u->tmp.'/music10-control.json');if($control['command']!=='pause')throw new Exception('Pause action lost');
$u->handle(array('control_id'=>'music10_play'));$control=dub_read($u->tmp.'/music10-control.json');if($control['command']!=='play')throw new Exception('Play action lost');
dub_write($u->tmp.'/status.json',array('service'=>true,'updated'=>time(),'account'=>true,'local_connected'=>true,'station_active'=>'cloud-a','stations'=>array(array('id'=>'cloud-a','name'=>'Midi'))));
$visible=false;foreach($u->accountDefs() as $row)if(dub_get($row,'name')==='station_ip_open')$visible=true;
if($visible)throw new Exception('working Station must not ask for IP');
$bad=$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-a','station_ip_0'=>'192','station_ip_1'=>'168','station_ip_2'=>'1','station_ip_3'=>'999'));
if($bad['handler_string_id']!=='plugin_show_error')throw new Exception('invalid numeric octet accepted');
$u->handle(array('control_id'=>'station_ip_save','station_id'=>'cloud-a','station_ip_0'=>'','station_ip_1'=>'','station_ip_2'=>'','station_ip_3'=>''));
$cfg=$u->config();if(isset($cfg['station_ips']['cloud-a']))throw new Exception('empty digits must restore automatic lookup');
echo json_encode(array('passed'=>true,'blocked_seek_keys'=>count($keys),'pause_enabled'=>true,'stop_delivered'=>true,'controlled_playback_action'=>true))."\n";
