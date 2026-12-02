<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php'; require $base.'/plugin/lib/bridge.php'; require $base.'/plugin/lib/scenarios.php';
$dir=isset($argv[1])?$argv[1]:sys_get_temp_dir().'/dub-flow-'.getmypid(); dub_dir($dir); dub_dir($dir.'/data'); dub_dir($dir.'/tmp');
$checks=0; function check($ok,$name) { global $checks; if(!$ok) { fwrite(STDERR,'FAIL '.$name."\n"); exit(1); } $checks++; echo 'PASS '.$name."\n"; }
define('PLUGIN_OP_GET_FOLDER_VIEW','get_folder_view'); define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','get_next_folder_view'); define('PLUGIN_OP_HANDLE_USER_INPUT','handle_user_input'); define('PLUGIN_FOLDER_VIEW_CONTROLS','controls');
class DuneSystem { public static $properties; }
class DunePluginFw { public static $instance; function get_out_type_code($op) { return $op==='handle_user_input'?'gui_action':'plugin_folder_view'; } }
require $base.'/plugin/main.php';
class FlowUi extends DubPluginFw { function start($restart=false) {} }
$ui=new FlowUi(); $ui->data=$dir.'/data'; $ui->tmp=$dir.'/tmp'; $ui->root=$base.'/plugin'; $ui->base='http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/';
class FlowMusicHttp {
    public $requests=array(),$lastStatus=200;
    function json($method,$url,$data=null,$headers=array(),$json=false) {
        $this->requests[]=array($method,$url,$headers);
        if(strpos($url,'get-file-info?')===false) throw new Exception('unexpected_test_request');
        parse_str(parse_url($url,PHP_URL_QUERY),$p);
        return array('result'=>array('downloadInfo'=>array('url'=>'https://fixture.invalid/audio.mp4?sign=test-only','codec'=>$p['codecs'])));
    }
}
class FlowDuneHttp {
    public $state,$commands=array(),$ui,$launches=0,$lastStatus=200,$launchEnabled=true,$q=array(),$index=0;
    function __construct($ui) { $this->ui=$ui; $this->state=array('protocol_version'=>'6','product_id'=>'tv188b','firmware_version'=>'261101_0347_r25','player_state'=>'navigator'); }
    function advanceNative() {
        $this->index++; $this->openSlot();
    }
    function openSlot() {
        $key=$this->q['slots'][$this->index]; $lease=dub_read($this->ui->tmp.'/lease-'.$key.'.json');
        $this->state=array('protocol_version'=>'6','player_state'=>'file_playback','playback_caption'=>dub_get($lease,'title','Музыка'),
            'playback_url'=>'http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/audio/'.$key.'.'.$this->q['ext'],
            'playlist_index'=>(string)$this->index,'playback_is_buffering'=>'0','playback_position'=>'0','is_video'=>'0','audio_track.0.codec'=>'FLAC');
    }
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$p); $cmd=$p['cmd']; $this->commands[]=$p;
        if($cmd==='launch_media_url' && $this->launchEnabled) {
            if($p['media_url']!=='plugin_launcher://{name=yandex_dune_bridge}{ep_media_url=bridge_start}') throw new Exception('unexpected_launcher');
            $a=$this->ui->handle(array('control_id'=>'bridge_play')); $this->launches++;
            if($a['handler_string_id']==='playlist_play') {
                if(!preg_match('~/playlist/([a-f0-9]{32})\.m3u$~D',preg_replace('/\|\|\|dune_params\|\|\|.*$/','',$a['data']['url']),$m)) throw new Exception('unexpected_playlist');
                $this->q=dub_read($this->ui->tmp.'/queue-'.$m[1].'.json'); $this->index=0; $this->openSlot(); $this->state['playback_position']='1';
            } elseif($a['handler_string_id']==='launch_media_url' && $a['data']['internal_player_only']) {
                $this->state=array('protocol_version'=>'6','player_state'=>'file_playback','playback_caption'=>$a['data']['caption'],
                    'playback_url'=>$a['data']['url'],'playback_is_buffering'=>'0','playback_position'=>'1','is_video'=>'0','audio_track.0.codec'=>'FLAC');
            } else throw new Exception('wrong_sdk_action');
        }
        if($cmd==='start_playlist_playback') throw new Exception('unexpected_playlist_restart');
        if($cmd==='playback_action') {
            if($p['action']==='next') $this->advanceNative();
            elseif($p['action']==='stop') $this->state=array('protocol_version'=>'6','player_state'=>'navigator');
        }
        $out='<command_result>'; foreach(array_merge($this->state,$cmd==='status'?array():array('command_status'=>'ok')) as $k=>$v) $out.='<param name="'.htmlspecialchars($k,ENT_QUOTES,'UTF-8').'" value="'.htmlspecialchars($v,ENT_QUOTES,'UTF-8').'"/>'; return $out.'</command_result>';
    }
}
function cloudAction($action,$device='midi') { return array('operation'=>'update_states','message'=>json_encode(array('updated_devices'=>array(array('id'=>$device,'capabilities'=>array(array('type'=>'devices.capabilities.quasar.server_action','state'=>array('instance'=>'text_action','value'=>$action)))))))); }
$live=new DubScenarioLive(); $on=cloudAction('ничего не делай!'); $off=cloudAction('ничего не делай?');
check(!$live->receive($on,'midi',false) && !$live->active,'startup speaker snapshot cannot connect');
check(!$live->receive(cloudAction('ничего не делай!','other'),'midi',true),'live commands are bound to selected Midi');
$y=new DubYandex($dir.'/data',$base.'/plugin'); $y->auth=array('music_token'=>'test-only'); $mh=new FlowMusicHttp(); $y->http=$mh;
$d=new DubDune($dir.'/tmp',$base.'/plugin'); $d->nativeQueue=true; $dh=new FlowDuneHttp($ui); $d->http=$dh; $vol=array();
$b=new DubBridge($d,$y,function($p)use(&$vol){$vol[]=$p;},$dir.'/data',$dir.'/tmp','midi');
$state=array('volume'=>0.6,'playing'=>true,'aliceState'=>'IDLE','playerState'=>array('type'=>'Track','id'=>'31883152','title'=>'Test only','progress'=>12,'duration'=>200));
$b->update(array('state'=>$state)); $events=$live->receive($on,'midi',true);
check(count($events)===1 && $events[0]['source']==='live','selected speaker command is recognized without a history API call');
check(dub_apply_bridge_command($events[0],$b,true,true)==='SCENARIO_CONNECT_APPLIED','production dispatcher arms from a live event');
check(count($mh->requests)===1 && $b->trackId==='31883152','already playing track resolves immediately without waiting for another Station frame');
parse_str(parse_url($mh->requests[0][1],PHP_URL_QUERY),$signed);
$msg=$signed['ts'].$signed['trackId'].$signed['quality'].$signed['codecs'].$signed['transports'];
check($signed['quality']==='lossless' && $signed['codecs']==='flac-mp4' && $signed['sign']===rtrim(base64_encode(hash_hmac('sha256',$msg,'p93jhgh689SBReK6ghtw62',true)),'='),'Music request uses the upstream signing algorithm and FLAC-MP4 first');
check($dh->launches===1 && $b->pending && !$vol,'real DubDune start reaches native SDK action without premature mute');
$lease=dub_read($dir.'/tmp/lease-'.$b->generation.'.json'); check(isset($lease['url']) && strpos($dh->state['playback_url'],'fixture.invalid')===false,'signed upstream URL stays in the private lease and native player gets only a loopback URL');
check($ui->handle(array('control_id'=>'bridge_play'))===null,'duplicate native entry point cannot reopen the track');
$b->lastCheck=0; $b->tick(); check($b->pending && !$b->muted,'codec and a static nonzero position cannot prematurely mute Midi');
$dh->state['playback_position']='2'; $b->lastCheck=0; $b->tick(); check(!$b->pending && $b->muted && $b->decoder==='FLAC','owned decoder confirmation precedes muting Midi');
check(!$live->receive($on,'midi',true) && $dh->launches===1,'duplicate live notification does not start a second track');

check($dh->state['playback_caption']==='Test only' && $b->caption!==$dh->state['playback_caption'],'native caption contains real metadata and no ownership marker');
$oldGeneration=$b->generation; $oldLease=$dir.'/tmp/lease-'.$oldGeneration.'.json'; $beforeCommands=count($dh->commands); $beforeVol=count($vol);
$state['playerState']['id']='49584675'; $state['playerState']['title']='Next song'; $state['playerState']['subtitle']='Artist'; $state['playerState']['progress']=0;
$b->update(array('state'=>$state));
check($dh->launches===1 && $b->pending && $b->muted && count($vol)===$beforeVol,'next track retains mute and does not reopen the plugin');
$transitions=array_slice($dh->commands,$beforeCommands); $direct=0; $stops=0;
foreach($transitions as $cmd) { if($cmd['cmd']==='playback_action' && dub_get($cmd,'action')==='next') $direct++; if(($cmd['cmd']==='playback_action' && dub_get($cmd,'action')==='stop') || $cmd['cmd']==='launch_media_url' || $cmd['cmd']==='start_playlist_playback') $stops++; }
check($direct===1 && $stops===0,'next track advances the existing native playlist without stop or relaunch');
check(is_file($oldLease) && $dh->state['playback_caption']==='Artist — Next song','old stream stays valid until replacement decoder confirms and new caption is clean');
$b->lastCheck=0; $b->tick(); $dh->state['playback_position']='1'; $b->lastCheck=0; $b->tick();
check(!$b->pending && !is_file($oldLease) && $b->muted,'replacement confirmation revokes only the retired lease');
$foreign=$dh->state; $foreign['playback_url']='http://other.invalid/song.mp4'; $foreign['playback_caption']=$dh->state['playback_caption'];
check(!$d->owns($foreign,$b->caption),'same visible title cannot grant playback ownership');
check(dub_media_title(array('type'=>'FmRadio','title'=>'Радио Джаз','subtitle'=>'ignored'))==='Радио Джаз','radio station name is used without debug data');
$m3u=dub_playlist_body(array('title'=>"Artist\r\n#EXTINF:0,Injected",'duration'=>200,'url'=>'https://signed.invalid/?token=secret'),$dh->state['playback_url']);
check(substr_count($m3u,"\n")===3 && strpos($m3u,'signed.invalid')===false && strpos($m3u,'secret')===false,'playlist metadata cannot inject records or expose the upstream signed URL');


// Dune can reach the queued next URL before the Station publishes its next ID.
$nativeNextBefore=0; foreach($dh->commands as $cmd) if($cmd['cmd']==='playback_action' && dub_get($cmd,'action')==='next') $nativeNextBefore++;
$state['playerState']['progress']=199; $b->state=$state; $b->stateTs=microtime(true); $dh->state['playback_position']='199'; $dh->state['playback_duration']='200';
$b->lastCheck=0; $b->tick();
$dh->state['playback_state']='stopped'; $b->lastCheck=0; $b->tick();
check($b->enabled && $b->stage==='between_tracks' && $b->muted,'EOF retaining the old URL is still a bounded transition rather than endless playing');
$dh->advanceNative(); $beforeVolumes=count($vol); $b->lastCheck=0; $b->tick();
check($b->enabled && $b->stage==='between_tracks' && $b->muted && count($vol)===$beforeVolumes,'native EOF waits for Station without returning music to Midi');
$state['playing']=false; $b->update(array('state'=>$state));
check($b->enabled && $b->muted,'transient stopped Station frame at EOF cannot pause a foreign or unfilled queue slot');
$state['playing']=true; $state['playerState']['id']='145800381'; $state['playerState']['title']='After EOF'; $state['playerState']['progress']=0; $b->update(array('state'=>$state));
$nativeNextAfter=0; foreach($dh->commands as $cmd) if($cmd['cmd']==='playback_action' && dub_get($cmd,'action')==='next') $nativeNextAfter++;
check($b->enabled && $b->pending && $nativeNextAfter===$nativeNextBefore && $dh->launches===1,'Station fills the native EOF slot without skipping twice or relaunching');
$b->lastCheck=0; $b->tick(); $dh->state['playback_position']='1'; $b->lastCheck=0; $b->tick();
check($b->enabled && !$b->pending && $b->muted,'track after natural EOF confirms inside the same native playlist');
// A voice reply may restore volume; IDLE must mute again even during the next open.
$state['aliceState']='SPEAKING'; $b->update(array('state'=>$state)); check(!$b->muted,'Alice response remains audible between queue transitions');
$state['aliceState']='IDLE'; $state['playerState']['id']='31883152'; $b->update(array('state'=>$state));
check($b->pending && $b->muted && dub_get(end($vol),'volume')==0.0,'IDLE re-mutes Station immediately during next-track initialization');
$b->lastCheck=0; $b->tick(); $dh->state['playback_position']='1'; $b->lastCheck=0; $b->tick();

$dh->state['player_state']='osd_screen'; $b->lastCheck=0; $b->tick(); check($b->enabled && $d->owns($dh->state,$b->caption),'observed r25 OSD screen retains bridge ownership');
check(DubDune::validStatus($dh->state),'read-only r25 OSD response without command_status remains valid');
$state['playing']=false; $b->update(array('state'=>$state)); check($b->playing===false && dub_get(end($dh->commands),'speed')==0,'Station pause reaches the actual IP Control command builder');
$state['playing']=true; $state['aliceState']='SPEAKING'; $b->update(array('state'=>$state)); check(!$b->muted && dub_get(end($vol),'volume')==0.6,'voice reply restores original Midi volume');
$events=$live->receive($off,'midi',true); check(count($events)===1 && dub_apply_bridge_command($events[0],$b,true,true)==='SCENARIO_DISCONNECT_APPLIED' && !$b->enabled,'distinct disconnect event stops owned native playback');
$dh->state=array('protocol_version'=>'6','player_state'=>'file_playback','playback_caption'=>'Movie'); $before=count($dh->commands); $b->disconnect(); check(count($dh->commands)===$before,'disconnect cannot stop a movie which replaced the bridge');
// Explicit UI closes, without cancelling already authorised background operations.
dub_write($ui->tmp.'/status.json',array('service'=>true,'updated'=>time(),'account'=>true,'stations'=>array(array('id'=>'midi','name'=>'Midi','platform'=>'yandexmidi'))));
$defs=$ui->accountDefs(); $names=array(); foreach($defs as $def) $names[]=dub_get($def,'name');
check(in_array('station_select',$names,true) && in_array('logout',$names,true),'account and Station selector share one native window');
$dlg=$ui->dialog('Setup',$defs,'account'); $last=end($dlg['data']['defs']); check($last['name']==='logout' && $dlg['data']['close_by_return']===true && !isset($dlg['data']['timer']),'stable combined account window closes with Return and has no auto-close timer');
check(dub_get($ui->handle(array('control_id'=>'dialog_ok')),'handler_string_id')==='close_dialog_and_run','OK closes through Dune SDK');
$click=$ui->handle(array('control_id'=>'bridge_connect')); $uiReqs=glob($ui->tmp.'/request-*.json'); $found=false; foreach($uiReqs as $f) if(dub_get(dub_read($f),'op')==='bridge_connect') $found=true;
check($found && strpos(json_encode($click),'120')!==false && strpos(json_encode($click),'details')!==false,'manual transfer queues work and explicitly distinguishes preparation and player startup waits');
$pending=$ui->dialog('Login',array(dub_button('login_cancel','Отменить вход')),'account'); check(dub_get(end($pending['data']['defs']),'name')==='login_cancel' && $pending['data']['close_by_return']===true,'QR window retains explicit cancel and Return close');
check(strpos($ui->failureText('https://signed.invalid/?token=test-only'),'test-only')===false,'playback failure UI cannot expose an arbitrary URL or secret');
$deinit=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'deinitializing','playback_caption'=>'owned'); $dh->state=$deinit; $before=count($dh->commands); $d->stop('owned'); check(count($dh->commands)===$before+1,'already deinitializing player is not sent another stop');
$b->restoring=false; $b->update(array('state'=>$state)); $b->connect(); check(!$b->enabled && $b->failure==='DUNE_STOPPING','stuck deinitialization blocks further native launches with an explicit reason');
$b->stopWatchAt=microtime(true)-1; $b->stopWatchCaption='owned'; $b->tick(); check($b->failure==='DUNE_STOPPING' && $b->stage==='failed','read-only stop watchdog reports a stuck native shutdown');
check(dub_track_id('https://signed.invalid/?token=test-only')==='' && dub_track_id('31883152')==='31883152','only numeric track IDs can enter status diagnostics');

$ui->handle(array('control_id'=>'phone_test_start')); $phoneQueued=false;
foreach(glob($ui->tmp.'/request-*.json') as $f) if(dub_get(dub_read($f),'op')==='phone_test_start') $phoneQueued=true;
check($phoneQueued,'phone test is an explicit asynchronous action instead of a persistent setting');
dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'phone_test_remaining'=>170,'phone_test_ready'=>true));
check(strpos(json_encode($ui->phoneDefs()),'170')!==false,'ready phone test displays its remaining reception window');
$dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); $dh->launchEnabled=false;
$b3=new DubBridge($d,$y,function($p){},$dir.'/new-data',$dir.'/tmp','midi'); dub_dir($dir.'/new-data');
$b3->update(array('state'=>$state)); $b3->connect(); $firstLaunchCount=count($dh->commands); $b3->deadline=microtime(true)-1; $b3->lastCheck=0; $b3->tick();
check(!$b3->enabled && $b3->failure==='DUNE_LAUNCH_NOT_RECEIVED' && $b3->attempt===0,'missing native callback ends the attempt without three repeated application popups');


foreach(array('127.0.0.1','::1','::ffff:127.0.0.1','[::ffff:127.0.0.1]','[::1]') as $addr)
    check(dub_is_loopback($addr),'CGI accepts legitimate loopback representation '.$addr);
foreach(array('192.168.1.188','[::ffff:192.168.1.188]','127.0.0.1.attacker.invalid','127.0.0.1:1234','[[::1]]','') as $addr)
    check(!dub_is_loopback($addr),'CGI rejects LAN or malformed address');
check(dub_status_error('ownership_lost','alias_setup_needed')==='ownership_lost','alias warning cannot mask playback failure');
check(dub_status_error('player_started','alias_setup_needed')==='alias_setup_needed','background warning remains visible when there is no player failure');
$dh->launchEnabled=true; $dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); dub_dir($dir.'/opening-data'); $vol4=array();
$b4=new DubBridge($d,$y,function($p)use(&$vol4){$vol4[]=$p;},$dir.'/opening-data',$dir.'/tmp','midi');
$state['playing']=true; $state['volume']=0.6; $state['aliceState']='IDLE'; $b4->update(array('state'=>$state)); $b4->connect();
$ownUrl=$dh->state['playback_url']; $ownCaption=$b4->caption;
dub_write($dir.'/tmp/stream-'.$b4->generation.'.json',array('seekable'=>false,'http'=>200));
$seekBefore=0; foreach($dh->commands as $cmd) if(isset($cmd['position'])) $seekBefore++;
$dh->state=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0');
$b4->lastCheck=0; $b4->tick();
check($b4->enabled && $b4->pending && !$vol4,'real r25 opening with empty metadata waits instead of immediate ownership_lost');
$dh->state=array('protocol_version'=>'6','player_state'=>'file_playback','playback_url'=>$ownUrl,'playback_is_buffering'=>'0','playback_position'=>'1','is_video'=>'0','audio_track.0.codec'=>'FLAC');
$b4->lastCheck=0; $b4->tick(); $dh->state['playback_position']='2'; $b4->lastCheck=0; $b4->tick();
check($b4->enabled && !$b4->pending && $b4->muted,'exact generation URL confirms real playback even if caption is absent');
$seekAfter=0; foreach($dh->commands as $cmd) if(isset($cmd['position'])) $seekAfter++; check($seekAfter===$seekBefore,'unconfirmed byte range support does not trigger automatic handoff seek');
$dh->state['playback_url']=str_replace(':80/','/',$ownUrl).'|||dune_params|||engine:1';
check($d->owns($dh->state,$ownCaption),'URL identity tolerates default HTTP port and documented Dune parameters');
$dh->state['playback_url']='smb://movies.invalid/film.mkv'; $dh->state['playback_caption']=$ownCaption; $dh->state['is_video']='1';
$commandsBefore=count($dh->commands); $b4->lastCheck=0; $b4->tick();
check(!$b4->enabled && $dh->state['playback_url']==='smb://movies.invalid/film.mkv','different movie URL revokes ownership even if stale caption matches');
$last=dub_read($dir.'/tmp/last-playback.json'); check($last['code']==='ownership_lost' && !isset($last['url']),'last playback result survives disconnect without storing any music URL');
check(DubDune::urlIdentity('http://127.0.0.1:80/cgi-bin/plugins/yandex_dune_bridge/audio/'.str_repeat('a',32).'.mp4')!=='' && DubDune::urlIdentity('http://public.invalid/cgi-bin/plugins/yandex_dune_bridge/audio/'.str_repeat('a',32).'.mp4')==='','ownership cannot be forged by an external host using the same path');


dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'version'=>'0.1.9','pid'=>1234,'started'=>time()-50));
$show=json_encode($ui->accountDefs());
check(strpos($show,DUB_VERSION)!==false && strpos($show,'0.1.9')===false,'normal UI shows installed release version without service details');
$show=json_encode($ui->detailDefs());check(strpos($show,'1234')===false && strpos($show,'0.1.9')===false,'service PID and internal service version stay out of user dialogs');
dub_write($ui->tmp.'/status.json',array('account'=>true,'version'=>'https://signed.invalid/?token=private','pid'=>'private'));
check(strpos(json_encode($ui->accountDefs()),'private')===false && strpos(json_encode($ui->detailDefs()),'signed.invalid')===false,'service identity diagnostics cannot expose malformed versions or arbitrary values');

dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time()-60,'version'=>'0.1.12','pid'=>1234,'local_connected'=>true,'cloud_connected'=>true,'bridge'=>true,'stage'=>'playing','station_playing'=>true,'station_track'=>'123456789','scenario_code'=>'SCENARIO_READY','runtime_probe'=>array('code'=>'DUNE_READY')));
$show=json_encode($ui->accountDefs());
check(strpos($show,'SERVICE_NO_HEARTBEAT')===false && strpos($show,'DUNE_READY')===false && strpos($show,'bridge_connect')!==false && strpos($show,'bridge_disconnect')!==false,'account retains explicit queued controls without displaying stale readiness');
$show=json_encode($ui->detailDefs());
check(strpos($show,'SERVICE_NO_HEARTBEAT')===false && strpos($show,'SCENARIO_READY')===false && strpos($show,'123456789')===false && substr_count($show,'status-green.png')===1,'stale detail snapshot hides old Station readiness and track identity');


dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'version'=>'1.0','pid'=>1234,'bridge'=>true,'stage'=>'playing','format'=>'flac-mp4','station_track'=>'123456789','scenario_code'=>'SCENARIO_READY','scenario_checks'=>700,'runtime_probe'=>array('code'=>'DUNE_READY')));
$normal=json_encode($ui->accountDefs()); $details=json_encode($ui->detailDefs());
check(strpos($normal,'SCENARIO_READY')===false && strpos($normal,'flac-mp4')===false && strpos($normal,'123456789')===false && strpos($normal,'PID')===false && strpos($details,'FLAC')!==false,'account hides technical data while status retains readable audio format');
check(strpos($details,'1234')===false && strpos($details,'123456789')===false,'simplified status hides service PID and numeric track identity');


// Failure while a replacement is pending must also stop the still-owned old stream.
$dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); dub_dir($dir.'/pending-data'); $pendingVol=array();
$pendingBridge=new DubBridge($d,$y,function($p)use(&$pendingVol){$pendingVol[]=$p;},$dir.'/pending-data',$dir.'/tmp','midi');
$state['playing']=true; $state['aliceState']='IDLE'; $pendingBridge->update(array('state'=>$state)); $pendingBridge->connect();
$pendingBridge->lastCheck=0; $pendingBridge->tick(); $dh->state['playback_position']='2'; $pendingBridge->lastCheck=0; $pendingBridge->tick();
$retiredState=$dh->state; $retiredGeneration=$pendingBridge->generation;
$state['playerState']['id']='999123'; $pendingBridge->update(array('state'=>$state)); $newGeneration=$pendingBridge->generation;
$dh->state=$retiredState; $pendingBridge->failure='STREAM_NETWORK'; $pendingBridge->disconnect('player_failed');
check($dh->state['player_state']==='navigator' && !$pendingBridge->enabled && dub_get(end($pendingVol),'volume')==0.6,'failed pending transition stops still-owned old stream and restores Station sound');
check(!is_file($dir.'/tmp/lease-'.$retiredGeneration.'.json') && !is_file($dir.'/tmp/lease-'.$newGeneration.'.json'),'failed pending transition revokes current and retired stream leases');


$dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); dub_dir($dir.'/late-data');
$late=new DubBridge($d,$y,function($p){},$dir.'/late-data',$dir.'/tmp','midi');
$state['playing']=true; $state['aliceState']='IDLE'; $state['playerState']['id']='12345'; $late->update(array('state'=>$state)); $late->connect();
$late->lastCheck=0; $late->tick(); $dh->state['playback_position']='199'; $dh->state['playback_duration']='200'; $late->lastCheck=0; $late->tick();
$dh->state=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'deinitializing','playback_url'=>'','is_video'=>'0');
$late->lastCheck=0; $late->tick(); check($late->enabled && $late->stage==='between_tracks' && $late->muted,'native end-of-file deinitialization with empty metadata is a bounded transition');
$state['playerState']['id']='12346'; $late->update(array('state'=>$state)); check($late->enabled && $late->pending,'next Station track can be queued during native deinitialization');
$dh->advanceNative(); $late->lastCheck=0; $late->tick(); $dh->state['playback_position']='1'; $late->lastCheck=0; $late->tick();
check(!$late->pending && $late->enabled,'deinitialization resolves into the queued next track');
$dh->advanceNative(); $late->gapUntil=microtime(true)-1; $late->lastCheck=0; $late->tick();
check(!$late->enabled && $late->failure==='DUNE_NEXT_TRACK_TIMEOUT' && $dh->state['player_state']==='navigator','missing next Station track has a finite wait and stops only its own waiting playlist');
check(!glob($dir.'/tmp/queue-*.json'),'disconnect removes active and retired native queues');
$state['playerState']['id']='12347'; $dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); dub_dir($dir.'/codec-data');
$codec=new DubBridge($d,$y,function($p){},$dir.'/codec-data',$dir.'/tmp','midi'); $codec->update(array('state'=>$state)); $codec->connect();
$launchCount=$dh->launches; dub_write($dir.'/tmp/stream-'.$codec->generation.'.json',array('code'=>'data','http'=>200)); $codec->deadline=0; $codec->lastCheck=0; $codec->tick();
check($codec->enabled && $codec->pending && $codec->format==='aac-mp4' && $dh->launches===$launchCount+1 && !$codec->muted,'decoder fallback explicitly starts a fresh queue without prematurely muting Station');
$codec->disconnect();


// Production default returns to the previously hardware-confirmed direct SDK launch.
$directDune=new DubDune($dir.'/tmp',$base.'/plugin'); $directDune->http=$dh;
$dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); dub_dir($dir.'/direct-data'); $directVolumes=array();
$directBridge=new DubBridge($directDune,$y,function($v)use(&$directVolumes){$directVolumes[]=$v;},$dir.'/direct-data',$dir.'/tmp','midi');
$state['playing']=true; $state['aliceState']='IDLE'; $state['playerState']['id']='88801'; $directBridge->update(array('state'=>$state)); $directBridge->connect();
check(!$directDune->nativeQueue && $directBridge->pending && strpos($dh->state['playback_url'],'/audio/')!==false && !$directVolumes,'production first transfer uses direct native audio and does not mute before confirmation');
$directBridge->lastCheck=0; $directBridge->tick(); $dh->state['playback_position']='2'; $directBridge->lastCheck=0; $directBridge->tick();
check($directBridge->muted && !$directBridge->pending,'direct native path confirms audio before muting Midi');
$dh->state['playback_position']='199'; $dh->state['playback_duration']='200'; $directBridge->lastCheck=0; $directBridge->tick();
$dh->state['playback_state']='stopped'; $directBridge->lastCheck=0; $directBridge->tick();
check($directBridge->enabled && $directBridge->muted && $directBridge->stage==='between_tracks','direct mode retains bridge and mute when EOF keeps the old URL');
$dh->state['playback_state']='deinitializing';
$directBridge->lastCheck=0; $directBridge->tick(); $state['playerState']['id']='88802'; $beforeLaunch=$dh->launches; $directBridge->update(array('state'=>$state));
check($directBridge->enabled && $directBridge->pending && $directDune->launchDeferred($directBridge->generation) && $dh->launches===$beforeLaunch,'direct fallback waits for native EOF shutdown instead of launching into deinitializing');
$dh->state=array('protocol_version'=>'6','player_state'=>'navigator'); $directBridge->lastCheck=0; $directBridge->tick();
check($directBridge->pending && $dh->launches===$beforeLaunch+1 && !$directDune->launchDeferred($directBridge->generation) && $directBridge->muted,'direct transfer resumes after native shutdown while holding Midi mute');
$directBridge->disconnect();


dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'version'=>'1.0.14','pid'=>1234,'format'=>'m3u8','lease_gc'=>array('kept_private'=>4)));
$gcExpected=substr(json_encode('Радио: защищённые файлы сохранены: 4.'),1,-1);
check(dub_get(dub_get($ui->status(),'lease_gc',array()),'kept_private')===4 && strpos(json_encode($ui->detailDefs()),$gcExpected)===false && strpos(json_encode($ui->accountDefs()),$gcExpected)===false,'HLS counter remains cached without cluttering user dialogs');
dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'format'=>'m3u8','lease_gc'=>array('kept_private'=>'https://signed.invalid/?token=private')));
check(strpos(json_encode($ui->detailDefs()),'signed.invalid')===false,'HLS counter cannot display an injected URL');

echo 'TOTAL '.$checks." flow checks passed\n";
