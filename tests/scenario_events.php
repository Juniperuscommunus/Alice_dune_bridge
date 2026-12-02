<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/yandex.php';
$dir=isset($argv[1])?$argv[1]:sys_get_temp_dir().'/dub-scenario-'.getmypid(); dub_dir($dir);
$checks=0;
function check($ok,$name) { global $checks; if(!$ok) { fwrite(STDERR,'FAIL '.$name."\n"); exit(1); } $checks++; echo 'PASS '.$name."\n"; }
class ScenarioHistoryFixture {
    public $lastHeaders=array(),$rows=array(),$launches=array(),$requests=array(),$invalid=false;
    function json($method,$url) {
        $this->requests[]=array($method,$url);
        if(substr($url,-8)==='/history') return $this->invalid?array('status'=>'unexpected'):array('scenarios'=>$this->rows);
        $id=rawurldecode(substr($url,strrpos($url,'/')+1)); return array('launch'=>$this->launches[$id]);
    }
}
function voiceRow($id,$at,$trigger='scenario.trigger.voice') { return array('id'=>$id,'launch_time'=>gmdate('Y-m-d\TH:i:s\Z',$at),'trigger_type'=>$trigger); }
function launch($name,$command,$id='selected-midi') {
    $caps=array(); if($command!==null) $caps[]=array('type'=>'devices.capabilities.quasar.server_action','state'=>array('instance'=>'text_action','value'=>$command));
    return array('name'=>$name,'steps'=>array(array('parameters'=>array('items'=>array(array('id'=>$id,'type'=>'step.action.item.device','value'=>array('id'=>$id,'capabilities'=>$caps)))))));
}
$http=new ScenarioHistoryFixture(); $y=new DubYandex($dir,$base.'/plugin'); $y->http=$http;
// Deliberately differs from the computer clock: only API Date governs freshness.
$epoch=1700000000; $http->lastHeaders=array('date'=>gmdate('r',$epoch));
check(dub_scenario_marker('ничего не делай!')==='connect' && dub_scenario_marker(' НИЧЕГО не делай? ')==='disconnect','two punctuated actions are distinct and tolerate case/outer whitespace');
check(dub_scenario_marker('ничего не делай')===null && dub_scenario_marker('token=synthetic-secret')===null,'unrecognized commands cannot arm the bridge');
check(dub_scenario_hint(array('operation'=>'update_scenario_list','message'=>'{}'),'selected-midi'),'scenario list notification does not require one source spelling');
$body=array('updated_devices'=>array(array('id'=>'selected-midi','capabilities'=>array(array('type'=>'devices.capabilities.quasar.server_action','state'=>array('instance'=>'text_action','value'=>'ничего не делай!'))))));
check(dub_scenario_hint(array('operation'=>'update_states','message'=>json_encode($body)),'selected-midi'),'documented selected-speaker action notification wakes history processing');
check(!dub_scenario_hint(array('operation'=>'update_states','message'=>json_encode($body)),'another-midi'),'another speaker action cannot wake the selected-speaker path');
$http->rows=array(voiceRow('pre-boot',$epoch-1)); $seen=array(); $since=$y->primeHistory($seen);
check($since===$epoch+1 && isset($seen['pre-boot']),'boot baseline records existing launches before enabling reception');
$http->lastHeaders['date']=gmdate('r',$epoch+10); $http->rows=array(voiceRow('late-old',$epoch));
check(count($y->history($since,'selected-midi',$seen))===0,'late publication from the baseline second cannot rearm after boot');
$http->rows=array(voiceRow('renamed-connect',$epoch+2)); $http->launches['renamed-connect']=launch('Подключись к Дуне','ничего не делай!');
$events=$y->history($since,'selected-midi',$seen);
check(count($events)===1 && $events[0]['action']==='connect','renamed scenario without quasar_info is recognized at age eight seconds using server time');
check(count($y->history($since,'selected-midi',$seen))===0,'launch ID is applied only once across hint and fallback polls');
$http->rows=array(voiceRow('renamed-disconnect',$epoch+3)); $http->launches['renamed-disconnect']=launch('Отключись от Дуны','ничего не делай?');
$events=$y->history($since,'selected-midi',$seen); check(count($events)===1 && $events[0]['action']==='disconnect','disconnect marker works independently of scenario title');
$http->rows=array(voiceRow('wrong-device',$epoch+3)); $http->launches['wrong-device']=launch('Подключение','ничего не делай!','other-midi');
check(count($y->history($since,'selected-midi',$seen))===0 && $y->scenarioDiagnostic['code']==='SCENARIO_WRONG_DEVICE','history remains bound to the chosen speaker');
$http->rows=array(voiceRow('legacy',$epoch+3)); $http->launches['legacy']=launch('Dune: подключение',null);
$events=$y->history($since,'selected-midi',$seen); check(count($events)===1 && $events[0]['action']==='connect','exact legacy title remains supported with a selected-device binding');
$http->rows=array(voiceRow('russian-on',$epoch+3)); $http->launches['russian-on']=launch('Дуня подключение',null);
$events=$y->history($since,'selected-midi',$seen); check(count($events)===1 && $events[0]['action']==='connect','user Russian title Дуня подключение is accepted without Latin characters');
$http->rows=array(voiceRow('russian-off',$epoch+3)); $http->launches['russian-off']=launch('Дуня отключение',null);
$events=$y->history($since,'selected-midi',$seen); check(count($events)===1 && $events[0]['action']==='disconnect','user Russian title Дуня отключение is accepted without Latin characters');
$http->rows=array(voiceRow('conflict',$epoch+3)); $http->launches['conflict']=launch('Dune: подключение','ничего не делай?');
check(count($y->history($since,'selected-midi',$seen))===0 && $y->scenarioDiagnostic['code']==='SCENARIO_CONFLICT','conflicting title and action are rejected explicitly');
$http->rows=array(voiceRow('manual',$epoch+3,'scenario.trigger.manual'));
check(count($y->history($since,'selected-midi',$seen))===0,'manual history entries cannot masquerade as a voice command');
$http->rows=array(voiceRow('expired',$epoch-21));
check(count($y->history(0,'selected-midi',$seen))===0,'launches older than thirty seconds are rejected');
$http->rows=array(voiceRow('future',$epoch+13));
check(count($y->history($since,'selected-midi',$seen))===0,'future-dated launch outside tolerance is rejected');
$http->rows=array(voiceRow('pending',$epoch+3)); $http->launches['pending']=array('name'=>'Dune: подключение','steps'=>array());
check(count($y->history($since,'selected-midi',$seen))===0 && !isset($seen['pending']) && $y->scenarioDiagnostic['code']==='SCENARIO_LAUNCH_PENDING','incomplete launch can be retried without being deduplicated away');
$http->launches['pending']=launch('Подключение','ничего не делай!');
check(count($y->history($since,'selected-midi',$seen))===1,'later complete launch response is accepted');
$http->rows=array(voiceRow('unknown',$epoch+3)); $http->launches['unknown']=launch('Other scenario','обычный текст');
check(count($y->history($since,'selected-midi',$seen))===0 && $y->scenarioDiagnostic['code']==='SCENARIO_ACTION_UNRECOGNIZED','wrong scenario configuration has a visible reason');
$http->rows=array(voiceRow('off',$epoch+6),voiceRow('on',$epoch+5)); $http->launches['on']=launch('On','ничего не делай!'); $http->launches['off']=launch('Off','ничего не делай?');
$events=$y->history($since,'selected-midi',$seen); check(count($events)===2 && $events[0]['action']==='connect' && $events[1]['action']==='disconnect','several launches are applied in chronological order');
$http->invalid=true; try { $y->history($since,'selected-midi',$seen); $code=''; } catch(Exception $e) { $code=dub_scenario_error($e); }
check($code==='SCENARIO_RESPONSE_INVALID','unexpected history schema has a closed diagnostic'); $http->invalid=false;
$http->lastHeaders['date']=''; try { $y->primeHistory($seen); $code=''; } catch(Exception $e) { $code=dub_scenario_error($e); }
check($code==='SCENARIO_SERVER_DATE','baseline never substitutes an uncertain local clock for server time');
check(dub_scenario_error(new DubHttpException(429,0))==='SCENARIO_HTTP_429' && dub_scenario_error(new Exception('token=secret'))==='SCENARIO_INTERNAL','HTTP backoff classification cannot leak raw exceptions');

$http->lastHeaders['date']=gmdate('r',$epoch+10); $http->rows=array(voiceRow('phone-on',$epoch+3,'fixture.nonvoice'));
$http->launches['phone-on']=launch('Дуня подключение','ничего не делай!'); $seen=array();
check(count($y->history($since,'selected-midi',$seen))===0,'phone launches remain disabled outside the explicit test window');
$events=$y->history($since,'selected-midi',$seen,true);
check(count($events)===1 && $events[0]['action']==='connect' && $events[0]['via']==='phone','armed phone history accepts the real documented launch fields without inventing a manual trigger enum');
check(count($y->history($since,'selected-midi',$seen,true))===0,'phone history cannot replay a launch');
$http->rows=array(voiceRow('phone-off',$epoch+4,'fixture.nonvoice')); $http->launches['phone-off']=launch('Дуня отключение','ничего не делай?');
$events=$y->history($since,'selected-midi',$seen,true); check(count($events)===1 && $events[0]['action']==='disconnect','phone disconnect remains distinguishable');
$http->rows=array(voiceRow('phone-renamed',$epoch+5,'fixture.nonvoice')); $http->launches['phone-renamed']=launch('Different name','ничего не делай!');
check(count($y->history($since,'selected-midi',$seen,true))===0,'nonvoice test requires both the exact known name and the matching marker');
$http->rows=array(voiceRow('phone-wrong',$epoch+5,'fixture.nonvoice')); $http->launches['phone-wrong']=launch('Дуня подключение','ничего не делай!','another-midi');
check(count($y->history($since,'selected-midi',$seen,true))===0,'phone test remains bound to the selected speaker');
$http->rows=array(voiceRow('phone-wave',$epoch+5,'fixture.nonvoice')); $http->launches['phone-wave']=launch('Дуня Моя волна','включи Мою волну');
check(count($y->history($since,'selected-midi',$seen,true))===0 && $y->scenarioDiagnostic['code']==='SCENARIO_WAITING','music scenario is ignored by bridge control rather than reported as a broken connect');
$http->rows=array(voiceRow('phone-old',$epoch-21,'fixture.nonvoice')); $http->launches['phone-old']=launch('Дуня подключение','ничего не делай!');
check(count($y->history($since,'selected-midi',$seen,true))===0,'phone test cannot replay old or pre-baseline history');


require_once $base.'/plugin/lib/scenarios.php';
$wait=new DubPendingConnect(); check($wait->take(null,false)===null && !$wait->event,'boot does not retain or replay a pending connect');
$event=array('action'=>'connect','source'=>'button'); $wait->defer($event);
check($wait->take(null,false)===null && $wait->event!==null,'fresh explicit connect waits for local Station readiness');
$fresh=new stdClass(); $fresh->state=array('playing'=>true); $fresh->stateTs=microtime(true);
check($wait->take($fresh,true)===$event && $wait->take($fresh,true)===null,'first fresh Station state releases exactly one pending connect');
$wait->defer($event); $wait->cancel(); check($wait->take($fresh,true)===null,'disconnect or account change cancels deferred connect');
$wait->defer($event); $wait->until=microtime(true)-1; check($wait->take($fresh,true)===null && $wait->expired && !$wait->event,'expired connect cannot turn on the bridge later');
$wait->defer($event); $fresh->stateTs=microtime(true)-20; check($wait->take($fresh,true)===null && $wait->event!==null,'stale Station state cannot release a waiting connect');

echo 'TOTAL '.$checks." scenario checks passed\n";
