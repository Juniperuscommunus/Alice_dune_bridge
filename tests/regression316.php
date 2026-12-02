<?php
$testRoot=isset($argv[2])?$argv[2]:dirname(dirname(__FILE__));
require $testRoot.'/tests/persistent_hifi.php';
$before316=$checks;$cases316=array();
function verify316($ok,$name){global $cases316;$cases316[$name]=(bool)$ok;echo ($ok?'PASS ':'FAIL ').$name."\n";}
class Native316 extends NativeAdapter {
    public $stopToOsd=false,$startResponse='normal';
    function request($method,$url){
        parse_str(parse_url($url,PHP_URL_QUERY),$p);
        if(dub_get($p,'cmd')==='start_playlist_playback' && $this->startResponse==='timeout-before'){$this->commands[]=$p;throw new DubHttpException(0,28);}
        $r=parent::request($method,$url);
        if(dub_get($p,'cmd')==='start_playlist_playback' && $this->startResponse==='timeout-after')throw new DubHttpException(0,28);
        if(dub_get($p,'cmd')==='start_playlist_playback' && $this->startResponse==='rejected')throw new DubHttpException(500,0);
        if($this->stopToOsd && dub_get($p,'cmd')==='playback_action' && dub_get($p,'action')==='stop')$this->s=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');
        return $r;
    }
}
function make316($name){
    global $dir,$base,$probe;$work=$dir.'/case316-'.$name;dub_dir($work);dub_dir($work.'/tmp');dub_dir($work.'/data');
    $d=new DubDune($work.'/tmp',$base.'/plugin');$h=new Native316();$h->d=$d;$d->http=$h;$d->configureHifi($probe);$j=new PreparedJobs($work.'/tmp',$base.'/plugin');$d->audioJobs=$j;
    $m=new MusicAdapter();$m->codec='flac';$vol=new stdClass();$vol->sent=array();$b=new DubBridge($d,$m,function($v)use($vol){$vol->sent[]=$v;},$work.'/data',$work.'/tmp','midi');
    return array($b,$d,$h,$j,$vol);
}
function play316($name,$radio=false){
    list($b,$d,$h,$j,$v)=make316($name);$b->update($radio?radio316('radio-'.$name):state('music-'.$name));$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);
    for($i=0;$i<6 && $b->pending;$i++){$h->s['playback_position']=(string)($b->handoffTarget+$i);step($b);}
    check($b->enabled && !$b->pending,'regression fixture starts music');return array($b,$d,$h,$j,$v);
}
function radio316($id,$withExtra=true){
    global $radioApp;$m=array('state'=>array('playing'=>true,'volume'=>0,'aliceState'=>'IDLE','playerState'=>array('id'=>$id,'type'=>'FmRadio','title'=>'Radio')));
    if($withExtra)$m['extra']=array('appState'=>$radioApp);return $m;
}
list($b,$d,$h,$j,$v)=make316('start-osd');
$h->s=array('protocol_version'=>'6','player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');
$b->update(state('first-from-osd'));$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);
verify316($b->enabled && $b->pending && $h->launches===1,'first music launches from stopped OSD');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('switch-osd');$h->stopToOsd=true;$b->update(radio316('osd-radio'));step($b);
verify316($b->enabled && !$d->hifi && $b->loadingJob!=='','music-to-radio accepts stopped OSD after STOP');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('osd-complete');$h->stopToOsd=true;$b->update(radio316('osd-radio-complete'));step($b);
if($b->loadingJob!==''){$j->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);}
verify316($b->enabled && !$b->pending && !$d->hifi && $b->stage==='playing','stopped OSD transition completes radio playback, not only preparation');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('late-owned');$owned=$h->s;
$h->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0','android_app_active'=>'0');
$b->update(radio316('late-radio'));$before=count($h->commands);$h->s=$owned;$b->switchStopAt=0;step($b);step($b);
$stops=0;foreach(array_slice($h->commands,$before) as $c)if($c['cmd']==='playback_action' && dub_get($c,'action')==='stop')$stops++;
verify316($stops===1 && $b->enabled && !$d->hifi && $b->loadingJob!=='','engine switch stops a late owned decoder once its URL appears');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('late-radio-source');$b->update(radio316('late-source',false));step($b);
$waiting=$b->enabled && $b->stage==='radio_waiting' && $b->loadingJob==='';
$b->update(radio316('late-source',true));$b->radioRetryAt=0;step($b);
verify316($waiting && $b->enabled && $b->loadingJob!=='' && !$d->hifi,'radio selection waits for delayed appState then starts same station');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('source-timeout');$b->update(radio316('never-ready',false));step($b);$b->radioWaitUntil=microtime(true)-1;step($b);
verify316(!$b->enabled && $b->failure==='RADIO_SOURCE_TIMEOUT' && dub_get(end($v->sent),'volume')===0.6,'missing radio source has bounded timeout and restores Station');
list($b,$d,$h,$j,$v)=play316('foreign-during-switch');$b->update(radio316('foreign-radio'));
$h->s=array('protocol_version'=>'6','player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>'smb://foreign.example/movie.mkv','is_video'=>'1','android_app_active'=>'0');$before=count($h->commands);step($b);
$stops=0;foreach(array_slice($h->commands,$before) as $c)if($c['cmd']==='playback_action' && dub_get($c,'action')==='stop')$stops++;
verify316(!$b->enabled && !$stops,'engine switch never stops a foreign movie');
list($b,$d,$h,$j,$v)=make316('cold-start-deadline');$b->update(state('cold-start'));$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);
$b->handoffStarted=microtime(true)-36;$b->deadline=microtime(true)+5;$h->s['playback_is_buffering']='1';step($b);
verify316($b->enabled && $b->pending,'cold startup uses decoder deadline instead of conflicting 35-second timeout');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('old-radio-during-prepare',true);$oldRadio=$h->s;
$m=state('new-music-prepare');$m['state']['volume']=0;$m['state']['playerState']['progress']=70;$b->update($m);step($b);$h->s=$oldRadio;step($b);
$preparing=$b->enabled && $b->loadingJob!=='';
if($preparing){$j->ready($b->loadingJob);step($b);}
verify316($preparing && $b->enabled && $b->pending && $d->hifi,'radio-to-music allows exact old radio status during preparation and launch');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('old-radio-after-launch',true);$oldRadio=$h->s;
$m=state('new-music-buffered');$m['state']['volume']=0;$m['state']['playerState']['progress']=70;$b->update($m);step($b);
if($b->loadingJob!==''){$j->ready($b->loadingJob);step($b);}
$newMusic=$h->s;$newGeneration=$b->generation;$h->s=$oldRadio;step($b);
$alive=$b->enabled && $b->pending && is_file($d->tmp.'/lease-'.$newGeneration.'.json');
if($alive){$h->s=$newMusic;step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);}
verify316($alive && $b->enabled && !$b->pending && $d->hifi,'late old radio snapshot cannot revoke an already-started music stream');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('reverse-during-startup',true);$oldRadio=$h->s;
$m=state('music-before-reverse');$m['state']['volume']=0;$b->update($m);step($b);
if($b->loadingJob!==''){$j->ready($b->loadingJob);step($b);}
$h->s=$oldRadio;$b->update(radio316('reverse-radio'));step($b);
if($b->loadingJob!==''){$j->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']='1';step($b);}
verify316($b->enabled && !$b->pending && !$d->hifi && $b->stage==='playing','radio-to-music-to-radio survives stale previous URL during first startup');$b->disconnect();
list($b,$d,$h,$j,$v)=play316('cold-http-response',true);$oldRadio=$h->s;$h->startResponse='timeout-after';
$m=state('music-with-lost-reply');$m['state']['volume']=0;$m['state']['playerState']['progress']=70;$b->update($m);step($b);
if($b->loadingJob!==''){$j->ready($b->loadingJob);step($b);}
$newMusic=$h->s;$g=$b->generation;$pending=$b->enabled && $b->pending && is_file($d->tmp.'/lease-'.$g.'.json');
if($pending){$h->s=$oldRadio;step($b);$h->s=$newMusic;step($b);$h->s['playback_position']=(string)($b->handoffTarget+1);step($b);}
$starts=0;foreach($h->commands as $c)if($c['cmd']==='start_playlist_playback')$starts++;
verify316($pending && $b->enabled && !$b->pending && $d->hifi && $starts===1 && is_file($d->tmp.'/lease-'.$g.'.json'),'cold Hi-Fi HTTP timeout after execution never revokes or launches music twice');
verify316((string)@file_get_contents($d->tmp.'/active.used')===$g,'exact native music URL acknowledges a launch with a lost HTTP reply');$b->disconnect();
list($b,$d,$h,$j,$v)=make316('missing-start');$h->startResponse='timeout-before';$b->update(state('never-started'));$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);
$waiting=$b->enabled && $b->pending;$b->deadline=microtime(true)-1;step($b);$starts=0;foreach($h->commands as $c)if($c['cmd']==='start_playlist_playback')$starts++;
verify316($waiting && !$b->enabled && $b->failure==='DUNE_LAUNCH_NOT_RECEIVED' && $starts===1,'timed-out unexecuted launch waits boundedly and never repeats initial command');
list($b,$d,$h,$j,$v)=make316('rejected-start');$h->startResponse='rejected';$b->update(state('rejected-start'));$b->connect();ackMute($b);$j->ready($b->loadingJob);step($b);
verify316(!$b->enabled && !$b->pending,'explicit HTTP launch rejection is not treated as an uncertain timeout');
echo 'REGRESSION316 '.json_encode($cases316)."\n";
if(in_array(false,$cases316,true))exit(1);
