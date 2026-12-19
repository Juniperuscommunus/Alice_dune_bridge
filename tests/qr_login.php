<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php'; require $base.'/plugin/lib/login.php';
$dir=isset($argv[1])?$argv[1]:sys_get_temp_dir().'/dub-qr-'.getmypid(); dub_dir($dir); dub_dir($dir.'/data'); dub_dir($dir.'/tmp');
$checks=0;
function check($ok,$name) { global $checks; if(!$ok) { fwrite(STDERR,'FAIL '.$name."\n"); exit(1); } $checks++; echo 'PASS '.$name."\n"; }
class QrHttpFixture {
    public $html='__CSRF__ = "synthetic-csrf";', $track=true,$link=true,$calls=array();
    function request($method,$url,$data=null,$headers=array(),$json=false) {
        $this->calls[]=array($method,$url,$data,$headers,$json); return $this->html;
    }
    function json($method,$url,$data=null,$headers=array(),$json=false) {
        $this->calls[]=array($method,$url,$data,$headers,$json);
        if(substr($url,-7)==='/submit') return $this->track?array('track_id'=>'synthetic-track','csrf_token'=>'synthetic-csrf'):array('errors'=>array('synthetic'));
        return $this->link?array('link'=>'https://passport.yandex.ru/auth/qr?track_id=synthetic-test'):array();
    }
}
$y=new DubYandex($dir.'/data',$base.'/plugin'); $fixture=new QrHttpFixture(); $y->http=$fixture; $phases=array();
$y->onLoginStage=function($p) use (&$phases) { $phases[]=$p; };
$y->qrStart($dir.'/tmp');
check(is_file($dir.'/tmp/qr.png'),'QR API flow produces a PNG before account confirmation');
check($phases===array('page','submit','code','image'),'QR progress includes every preparation step');
check(count($fixture->calls)===3 && $fixture->calls[1][2]===array('retpath'=>'https://passport.yandex.ru/'),'QR flow uses upstream endpoints without a password');
check($fixture->calls[2][2]===array('location_id'=>'0','magic_track_id'=>'synthetic-track','track_id'=>''),'QR request preserves upstream field names');
$fixture->html="__CSRF__='synthetic-csrf';"; $y->qrStart($dir.'/tmp'); check(is_file($dir.'/tmp/qr.png'),'CSRF parsing accepts equivalent spacing and quotes');
$fixture->html='unexpected page'; try { $y->qrStart($dir.'/tmp'); $code=''; } catch(Exception $e) { $code=dub_login_code($e); } check($code==='QR_PAGE_CHANGED','changed login page has an actionable safe error');
$fixture->html='__CSRF__ = "synthetic-csrf";'; $fixture->track=false; try { $y->qrStart($dir.'/tmp'); $code=''; } catch(Exception $e) { $code=dub_login_code($e); } check($code==='QR_TRACK_MISSING','missing login track has an explicit error');
$fixture->track=true; $fixture->link=false; try { $y->qrStart($dir.'/tmp'); $code=''; } catch(Exception $e) { $code=dub_login_code($e); } check($code==='QR_LINK_MISSING','missing QR link has an explicit error');
check(dub_login_code(new DubHttpException(403,0))==='AUTH_HTTP_403','HTTP errors keep status without response bodies');
check(dub_login_code(new DubHttpException(0,6))==='AUTH_DNS' && dub_login_code(new DubHttpException(0,28))==='AUTH_TIMEOUT' && dub_login_code(new DubHttpException(0,60))==='AUTH_TLS','network errors distinguish DNS timeout and TLS');
check(dub_login_code(new Exception('token=synthetic-secret cookie=secret'))==='AUTH_INTERNAL','raw exceptions cannot enter login diagnostics');
define('PLUGIN_OP_GET_FOLDER_VIEW','get_folder_view'); define('PLUGIN_OP_GET_NEXT_FOLDER_VIEW','get_next_folder_view'); define('PLUGIN_OP_HANDLE_USER_INPUT','handle_user_input'); define('PLUGIN_FOLDER_VIEW_CONTROLS','controls');
class DuneSystem { public static $properties; }
class DunePluginFw { public static $instance; function get_out_type_code($op) { return $op==='handle_user_input'?'gui_action':'plugin_folder_view'; } }
putenv('FS_PREFIX='.$dir.'/prefix');
DuneSystem::$properties=array('install_dir_path'=>$dir.'/native-plugin','data_dir_path'=>$dir.'/data','tmp_dir_path'=>$dir.'/tmp');
require $base.'/plugin/main.php';
class QrUiFixture extends DubPluginFw { public $starts=0; function start($restart=false) { $this->starts++; } }
$ui=new QrUiFixture(); $ui->initPaths(); $ui->request('login_start'); $req=dub_read($dir.'/tmp/login-ui.json');
check($req['op']==='login_start' && preg_match('/^[a-f0-9]{16}$/',$req['id']),'login click records a correlated request before starting the worker');
$before=count(glob($dir.'/tmp/request-*.json')); $ui->request('login_start'); check(count(glob($dir.'/tmp/request-*.json'))===$before,'double login click does not replace a pending request');
$defs=$ui->accountDefs();
$captions=''; foreach($defs as $def) $captions.=dub_get(dub_get($def,'specific_def',array()),'caption','');
check(strpos($captions,'Подготовка QR-кода')!==false,'pending login shows preparation rather than only disconnected account');
$space=0; foreach($defs as $def) if(dub_get($def,'kind')==='vgap') $space+=(int)$def['specific_def']['vgap'];
check($space>=436,'QR preparation reserves image space before the native dialog opens');
dub_login_progress($dir.'/tmp',$req['id'],'waiting','confirm');
$fixture->link=true; $y->qrStart($dir.'/tmp'); $defs=$ui->accountDefs(); $encoded=json_encode($defs);
check(strpos($encoded,'plugin_file:')!==false && strpos($encoded,'cgi-bin')===false,'QR uses a native Dune resource instead of CGI/HTTP');
check(is_file($ui->root.'/icons/login_qr_'.$req['id'].'.png'),'native QR image is present for the renderer');
$iconHeight=0; $reserved=0;
foreach($defs as $def) {
    $specific=dub_get($def,'specific_def',array());
    if(preg_match('/<icon[^>]*height="([0-9]+)"/',dub_get($specific,'caption',''),$m)) { $iconHeight=(int)$m[1]; continue; }
    if($iconHeight) {
        if(dub_get($def,'kind')==='vgap') $reserved+=(int)dub_get($specific,'vgap',0);
        else break;
    }
}
check($iconHeight>0 && $reserved>=$iconHeight+16,'tall QR reserves its full height before any following text or button');
check(strpos($encoded,'synthetic-test')===false && strpos($encoded,'synthetic-csrf')===false,'QR URL and CSRF are absent from UI action JSON');
$transition=$ui->poll('account');
check($transition['handler_string_id']==='reset_controls' && $transition['data']['post_action']['data']['timer']['delay_ms']===2000,'QR appearance updates controls without closing or reopening the dialog');
$hashDefs=$ui->accountDefs();
$poll=$ui->poll('account',sha1(json_encode($hashDefs)));
check($poll['handler_string_id']==='change_behaviour' && !isset($poll['data']['defs']) && $poll['data']['timer']['delay_ms']===2000,'unchanged QR rearms only the timer without repainting controls');
dub_login_progress($dir.'/tmp',$req['id'],'failed','page','AUTH_HTTP_403'); $defs=$ui->accountDefs(); $captions=''; foreach($defs as $def) $captions.=dub_get(dub_get($def,'specific_def',array()),'caption','');
check(strpos($captions,'AUTH_HTTP_403')!==false,'failed QR request shows its diagnostic code on screen');
$failedDialog=$ui->dialog('Account',$defs,'account'); check(!isset($failedDialog['data']['timer']),'login error remains readable without a timer');
$ui->request('login_start'); $req2=dub_read($dir.'/tmp/login-ui.json'); check($req2['id']!==$req['id'],'failed login can be retried immediately');
@unlink($dir.'/tmp/login-progress.json'); dub_write($dir.'/tmp/launch.json',array('code'=>'PHP_START_FAILED','updated'=>time()));
$defs=$ui->accountDefs(); $captions=''; foreach($defs as $def) $captions.=dub_get(dub_get($def,'specific_def',array()),'caption','');
check(strpos($captions,'PHP_START_FAILED')!==false,'worker startup failure cannot look like silent unconfirmed login');
$ui->request('login_cancel'); $cancel=dub_read($dir.'/tmp/login-ui.json'); check($cancel['op']==='login_cancel' && $cancel['id']===$req2['id'],'cancel targets the current QR session');
dub_clear_qr($ui->root,$ui->tmp); check(!is_file($dir.'/tmp/qr.png') && !glob($ui->root.'/icons/login_qr_*.png'),'cancel cleanup removes private and rendered QR images');
dub_write($ui->tmp.'/status.json',array('account'=>true,'service'=>true,'updated'=>time(),'local_code'=>'STATION_SELECT_REQUIRED','error'=>'runtime_probe_failed',
    'runtime_probe'=>array('code'=>'DUNE_HTTP_CONNECT','product'=>'tv188b','firmware'=>'261021_0117_r25','protocol'=>0,'port'=>80)));
$defs=$ui->detailDefs(); $captions=''; foreach($defs as $def) $captions.=dub_get(dub_get($def,'specific_def',array()),'caption','');
check(strpos($captions,'IP Control')!==false && strpos($captions,'status-red.png')!==false && strpos($captions,'DUNE_HTTP_CONNECT')===false,'connected account shows a user-facing Dune failure without internal codes');
$stable=$ui->dialog('Account',$defs,'account'); check(!isset($stable['data']['timer']),'connected account status never refreshes or closes itself');
dub_write($ui->tmp.'/status.json',array('account'=>true,'runtime_probe'=>array('code'=>'DUNE_READY','port'=>80,'protocol'=>6),
    'stations'=>array(array('id'=>'synthetic-midi','name'=>'Midi','platform'=>'yandexmidi'))));
$manual=$ui->handle(array('control_id'=>'account_refresh')); $encoded=json_encode($manual);
check(strpos($encoded,'station_select')!==false && strpos($encoded,'DUNE_READY')===false && !isset($manual['data']['post_action']['data']['timer']),'manual refresh shows the latest stored status and stays open');
$picker=$ui->dialog('Station',$ui->accountDefs(),'station'); check(!isset($picker['data']['timer']),'Station selector has no timer that could interrupt its dropdown');
dub_config_patch($ui->data,array('autostart'=>false));
$choice=$ui->handle(array('control_id'=>'station_select','station_select'=>'synthetic-midi')); $cfg=$ui->config(); $encoded=json_encode($choice);
check($cfg['station']==='synthetic-midi' && $cfg['autostart']===false && strpos($encoded,'synthetic-midi')!==false && !isset($choice['data']['post_action']['data']['timer']),'Station selection persists immediately without changing autostart or scheduling a dialog replacement');
dub_write($ui->tmp.'/status.json',array('account'=>true,'local_code'=>'STATION_NOT_FOUND','discovery'=>array('backend'=>'stream','socket_state'=>'create_failed','socket_errno'=>93,'stream_state'=>'ready','stream_errno'=>0)));
$encoded=json_encode($ui->detailDefs());
check(strpos($encoded,'errno')===false && strpos($encoded,'socket_state')===false,'UDP fallback diagnostics expose only backend enums and numeric errors');
dub_write($ui->tmp.'/status.json',array('account'=>true,'scenario_code'=>'SCENARIO_CONNECT_APPLIED','scenario_hints'=>2,'scenario_checks'=>3,'scenario_action'=>'connect','scenario_action_age'=>5));
$encoded=json_encode($ui->detailDefs());
check(strpos($encoded,'SCENARIO_CONNECT_APPLIED')===false && strpos($encoded,'cgi-bin')===false,'voice receipt and application are visible in the stable status window');
dub_write($ui->tmp.'/status.json',array('account'=>true,'local_code'=>'secret cookie','runtime_probe'=>array('code'=>'https://signed.example/?token=secret','product'=>'https://signed.example/'),
    'discovery'=>array('backend'=>'stream','socket_state'=>'secret cookie','stream_state'=>'ready','socket_errno'=>'secret'),
    'scenario_code'=>'https://signed.example/?token=secret','scenario_action'=>'secret'));
$encoded=json_encode($ui->accountDefs());
check(strpos($encoded,'secret')===false && strpos($encoded,'signed.example')===false,'runtime diagnostics cannot render arbitrary codes or URL-shaped identities');
echo 'TOTAL '.$checks." QR regression checks passed\n";
