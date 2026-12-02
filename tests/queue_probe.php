<?php
date_default_timezone_set('UTC');
require_once dirname(__FILE__).'/../plugin/lib/common.php';
require_once dirname(__FILE__).'/../plugin/lib/yandex.php';
require_once dirname(__FILE__).'/../plugin/lib/queue_probe.php';
$tmp=$argv[1];dub_dir($tmp);$checks=0;
function qp_check($condition,$message) { global $checks;if(!$condition) { fwrite(STDERR,$message."\n");exit(1); }$checks++; }
class QpTestProbe extends DubQueueProbe {
    public $journal=array(),$failWrite=false;
    function persist($report) {
        if($this->failWrite) throw new Exception('test_storage_failure');
        if(getenv('QUEUE_TEST_REAL_FS')==='1') parent::persist($report);
        else $this->journal[]=$report;
    }
}
class QpFakeMusic {
    public $auth=array('x_token'=>'TEST_ONLY_X'),$responses=array(),$calls=array(),$during=null;
    function musicGet($url,$headers=array(),$limit=0) {
        $this->calls[]=array($url,$headers,$limit);
        if($this->during) { $f=$this->during;$this->during=null;$f(); }
        if(!$this->responses) throw new Exception('test_response_missing');
        $reply=array_shift($this->responses);
        if($reply instanceof Exception) throw $reply;
        return $reply;
    }
}
function qp_state($id) { return array('playerState'=>array('id'=>$id),'playing'=>true); }
function qp_list($ids) { $rows=array();foreach($ids as $id) $rows[]=array('id'=>$id,'modified'=>'2026-11-22T20:00:00Z');return array('result'=>array('queues'=>$rows)); }
function qp_detail($current,$next,$snake=false) {
    return array('result'=>array($snake?'current_index':'currentIndex'=>0,
        'tracks'=>array(array($snake?'track_id':'trackId'=>$current),array($snake?'track_id':'trackId'=>$next)),
        'context'=>array('description'=>'TEST_PRIVATE_CONTEXT')));
}
function qp_begin($y,$tmp,$id='10') {
    $p=new QpTestProbe($y,$tmp);$p->begin('station',qp_state($id),false,true,$GLOBALS['at']);
    return $p;
}
function qp_two($p,$at) { $p->tick('station',false,true,$at);$p->tick('station',false,true,$at+1); }
$at=microtime(true);
foreach(array(array('trackId'=>'12','id'=>'99'),array('track_id'=>'12'),array('id'=>'12:34')) as $row) qp_check(dub_queue_probe_track($row)==='12','Track ID normalization');
qp_check(dub_queue_probe_track(array('trackId'=>'0','id'=>'13'))==='13','Zero trackId falls back to id');
qp_check(dub_queue_probe_track(array('id'=>'0'))==='','Zero is not a track');
qp_check(dub_queue_probe_track(array('trackId'=>str_repeat('9',65)))==='','Track ID size bound');
qp_check(dub_queue_probe_track(array('trackId'=>'9223372036854775806'))==='9223372036854775806','Large ID stays a string');
foreach(array(false,true) as $snake) {
    $y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),qp_detail('10','20',$snake));
    $p=qp_begin($y,$tmp);qp_two($p,$at);
    qp_check($p->report['candidate_count']===1,'Candidate recognized');
    qp_check($p->report['identity_verified']===false,'Device identity is not invented');
    qp_check($p->report['code']==='QUEUE_CANDIDATE_ONLY','Candidate is not a confirmed queue');
    qp_check($p->report['candidates'][0]['next_track']==='20','Actual following track');
    qp_check($y->calls[0][0]==='https://api.music.yandex.net/queues','Exact list endpoint');
    qp_check($y->calls[1][0]==='https://api.music.yandex.net/queues/q1','Exact queue endpoint');
    qp_check($y->calls[0][2]===262144 && $y->calls[1][2]===262144,'Response bounds');
    qp_check(strpos($y->calls[0][1][0],'X-Yandex-Music-Device: ')===0,'Documented device header');
    qp_check(strpos(json_encode($p->report),'TEST_')===false,'No auth or API context in report');
    $p->observe(array('state'=>qp_state('20')),$at+5);
    qp_check($p->report['matches']===1 && $p->report['changes']===1,'Next track correlates with observed event');
    qp_check($p->report['last_lead_until_event']>0,'Lead is measured until receipt, not claimed sample timing');
    qp_check($p->report['candidate_count']===0,'Old candidates cleared on transition');
    $p->tick('station',false,true,$at+121);
    qp_check(!$p->active && $p->report['code']==='QUEUE_CORRELATED','Bounded completion preserves evidence');
}
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),qp_detail('10','20'));
$p=qp_begin($y,$tmp);qp_two($p,$at);$p->observe(array('state'=>qp_state('30')),$at+5);
qp_check($p->report['misses']===1 && $p->report['matches']===0,'Wrong prediction is a miss');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),qp_detail('999','20'));
$p=qp_begin($y,$tmp);qp_two($p,$at);
qp_check($p->report['candidate_count']===0,'Different current track rejected');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),array('result'=>array('currentIndex'=>0,'tracks'=>array(array('trackId'=>'10')))));
$p=qp_begin($y,$tmp);qp_two($p,$at);
qp_check($p->report['candidate_count']===0,'No next item does not manufacture one');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),qp_detail('10','20'));
$p=qp_begin($y,$tmp);$p->tick('station',false,true,$at);
$y->during=function() use ($p,$at) { $p->observe(array('state'=>qp_state('20')),$at+2); };
$p->tick('station',false,true,$at+1);
qp_check($p->report['stale']===1 && $p->report['candidate_count']===0,'Snapshot arriving during a transition is not preloaded evidence');
qp_check($p->phase==='list','Stale read does not clobber rescan state');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp);$p->begin('station',qp_state('10'),false,true);
qp_check($p->calls===0 && $p->active,'Repeated begin is idempotent');
$p->tick('station',true,true,$at);
qp_check(!$p->active && $p->report['code']==='QUEUE_CANCELLED_FOR_BRIDGE' && !$y->calls,'Bridge use cancels probe without HTTP');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp);$p->tick('different',false,true,$at);
qp_check(!$p->active && !$y->calls,'Station change cancels probe');
$y=new QpFakeMusic();$p=new QpTestProbe($y,$tmp);$p->begin('station',qp_state('10'),true,true);
qp_check(!$p->active && $p->report['code']==='QUEUE_BRIDGE_ACTIVE','Active bridge prevents diagnostic');
$y=new QpFakeMusic();$p=new QpTestProbe($y,$tmp);$p->begin('station',qp_state('10'),false,false);
qp_check(!$p->active && $p->report['code']==='QUEUE_STATION_REQUIRED','No local Station prevents diagnostic');
$y=new QpFakeMusic();$y->auth=array();$p=qp_begin($y,$tmp);
qp_check(!$p->active && $p->report['code']==='QUEUE_AUTH_REQUIRED','No account prevents diagnostic');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp,'');
qp_check($p->report['code']==='QUEUE_WAITING_FOR_MUSIC','Wait for actual current music ID');
$p->tick('station',false,true,$at);
qp_check(!$y->calls,'No fabricated current track');
foreach(array(new DubHttpException(429,0),new Exception('response_limit'),new Exception('queue_schema'),new Exception('private signed URL TEST_SECRET')) as $error) {
    $y=new QpFakeMusic();$y->responses=array($error);$p=qp_begin($y,$tmp);$p->tick('station',false,true,$at);
    qp_check(!$p->active,'API failure is bounded');
    qp_check(strpos(json_encode($p->report),'TEST_SECRET')===false,'Exception body not exposed');
}
$y=new QpFakeMusic();$y->responses=array(array('result'=>array('bad'=>array())));$p=qp_begin($y,$tmp);$p->tick('station',false,true,$at);
qp_check($p->report['code']==='QUEUE_SCHEMA','Malformed list is not a false empty queue');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),array('result'=>array('currentIndex'=>0,'current_index'=>1,'tracks'=>array(array('trackId'=>'10')))));
$p=qp_begin($y,$tmp);qp_two($p,$at);
qp_check($p->report['code']==='QUEUE_SCHEMA','Conflicting wire/model field names rejected');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1','q2','q3','q4')));$p=qp_begin($y,$tmp);$p->tick('station',false,true,$at);
qp_check($p->report['limited']===true && count($p->items)===3,'Detail scan is bounded and reported');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp);$p->calls=12;$p->tick('station',false,true,$at+2);
qp_check(!$y->calls,'API request count bound');
$p->tick('station',false,true,$at+121);
qp_check(!$p->active,'Deadline ends probe even after request cap');
$y=new QpFakeMusic();$y->responses=array(qp_list(array('q1')),qp_detail('10','20'));$p=qp_begin($y,$tmp);qp_two($p,$at);
$new=new QpFakeMusic();$new->auth=array();$p->setYandex($new);
qp_check(!$p->active && !$p->candidates && $p->report['candidate_count']===0,'Logout discards old account correlation');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp);$p->failWrite=true;$p->save();
qp_check(!$p->active && $p->report['code']==='QUEUE_STORAGE_FAILED','Diagnostic I/O failure does not throw into playback service');
$p->tick('station',false,true,$at);qp_check(!$y->calls,'I/O failure prevents further API reads');
$y=new QpFakeMusic();$p=qp_begin($y,$tmp);
$a=array('state'=>qp_state('20'));$b=array('state'=>qp_state('30'));$c=array('state'=>qp_state('40'));
$p->observe($a);$p->observe($b);$drained=dub_queue_probe_drain($p,array($a,$b),array($c));
qp_check($p->current==='40' && $p->report['changes']===3,'HTTP-pumped frames are not replayed as new track changes');
qp_check($drained===array($a,$b,$c),'Bridge still receives all buffered and fresh frames in order');
class QpHTTPMock {
    public $maxResponse=13,$lastStatus=200,$seen=array(),$error=null;
    function json($method,$url,$data,$headers) { $this->seen[]=array($method,$headers,$this->maxResponse);if($this->error) throw $this->error;return array('result'=>array('queues'=>array())); }
}
$yy=new DubYandex($tmp,dirname(__FILE__).'/../plugin');$yy->auth=array('x_token'=>'TEST_ONLY_X','music_token'=>'TEST_ONLY_MUSIC');$hh=new QpHTTPMock();$yy->http=$hh;
$yy->musicGet('https://api.music.yandex.net/queues',array('X-Yandex-Music-Device: test'),262144);
qp_check($hh->seen[0][0]==='GET' && $hh->seen[0][2]===262144,'Queue request uses bounded GET');
qp_check($hh->maxResponse===13,'HTTP response limit restored');
qp_check(in_array('Authorization: OAuth TEST_ONLY_MUSIC',$hh->seen[0][1],true),'Existing authorization mechanism retained');
$hh->error=new Exception('response_limit');$hh->lastStatus=403;
try { $yy->musicGet('https://api.music.yandex.net/queues',array(),262144);qp_check(false,'Expected size failure'); } catch(Exception $e) { qp_check($e->getMessage()==='response_limit','Size limit does not masquerade as auth failure'); }
qp_check($hh->maxResponse===13 && isset($yy->auth['music_token']),'Failure restores limit and preserves cached token');
echo json_encode(array('queue_probe_checks'=>$checks,'passed'=>true))."\n";
