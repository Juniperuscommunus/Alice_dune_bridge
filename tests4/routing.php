<?php
require dirname(__FILE__).'/fixtures318.php';
class RouteJobs extends M10Jobs {
    function launch($id,$kind){}
    function finish($id){$f=$this->tmp.'/cache-'.$id.'.flac';file_put_contents($f,'fLaC'.str_repeat('a',8192));m10_save($this->tmp,$id,array('state'=>'complete','bytes'=>8196,'length'=>8196,'ready'=>true,'file'=>$f,'codec'=>'flac'));}
}
class TestRouter extends DubMediaBridge {
    public $h,$jobs;
    function makeRadio(){parent::makeRadio();$this->radio->dune->http=$this->h;$this->radio->dune->audioJobs=$this->jobs;}
    function activate($mode){parent::activate($mode);$this->h->d=$this->active()->dune;}
}
function rtick($r){$r->active()->lastCheck=0;$r->tick();}
function rfixture($name,$choice='hifi'){
    global $dir,$base,$probe;
    $w=$dir.'/'.$name;dub_dir($w.'/data');dub_dir($w.'/tmp');dub_write($w.'/data/config.json',array('music_player'=>$choice));
    $d=new DubDune($w.'/tmp',$base.'/plugin');$d->configureHifi($probe);$h=new NativeAdapter();$h->d=$d;$d->http=$h;
    $v=new stdClass();$v->rows=array();
    $r=new TestRouter($d,new MusicAdapter(),function($p)use($v){$v->rows[]=$p;},$w.'/data',$w.'/tmp','midi');
    $r->h=$h;$r->jobs=new PreparedJobs($w.'/tmp',$base.'/plugin');$r->music->jobs=new RouteJobs($w.'/tmp',$w.'/data',$base.'/plugin');return array($r,$h,$v);
}
function readyRadio($r,$h){$r->jobs->ready($r->radio->loadingJob);rtick($r);rtick($r);$h->s['playback_position']='1';rtick($r);}
function readyMusic($r,$h){$r->music->jobs->finish($r->music->candidate['job']);rtick($r);$h->s['playback_position']='1';rtick($r);}
foreach(array('normal','hifi')as$choice){
    list($r,$h,$v)=rfixture('initial-'.$choice,$choice);
    $r->update(radio318('europe','https://radio.invalid/live.m3u8?ticket=a'));$r->connect();
    check($r->mode==='radio' && $r->enabled && !$r->dune->hifi,'radio always selects ordinary regardless of music choice');
    check(!$r->music->enabled && !$r->muted,'initial radio cannot enter music or mute before confirmation');
    readyRadio($r,$h);check($r->muted && $r->stage==='playing','radio confirms and mutes only after native progress');
    $g=$r->generation;$r->update(radio318('europe','https://radio.invalid/live.m3u8?ticket=b'));
    $lease=dub_read($r->tmp.'/lease-'.$g.'.json');check($lease['url']==='https://radio.invalid/live.m3u8?ticket=b','active router preserves live source refresh');
    $m=state('123');$m['state']['volume']=0;$r->update($m);
    check($r->pendingMode==='music' && !$r->radio->enabled && !$r->music->enabled,'switch waits for original volume restoration');
    $r->update(state('123'));
    check($r->mode==='music' && $r->enabled && $r->music->startupNextId==='123','radio to music enters accepted initial NEXT handoff');
    check(abs($r->savedVolume-.6)<.001 && $r->dune->hifi===($choice==='hifi'),'music preference and original volume survive switch');
    $r->update(state('124'));readyMusic($r,$h);
    check($r->music->confirmed && $r->muted,'music begins after radio and confirms normally');
    $m=radio318('other','https://radio.invalid/new.m3u8?ticket=c');$m['state']['volume']=0;$r->update($m);
    check($r->pendingMode==='radio' && !$r->music->enabled,'music to radio stops old music before handing over');
    $m=radio318('other','https://radio.invalid/new.m3u8?ticket=d');$r->update($m);readyRadio($r,$h);
    check($r->mode==='radio' && $r->stage==='playing' && !$r->dune->hifi && abs($r->savedVolume-.6)<.001,'radio after music uses ordinary and correct volume');
    $lease=dub_read($r->tmp.'/lease-'.$r->generation.'.json');check($lease['url']==='https://radio.invalid/new.m3u8?ticket=d','switch uses latest address while awaiting restoration');
    $r->disconnect();$r->update($m);check(!$r->enabled && !$r->restoring && !$r->music->enabled,'explicit disconnect restores and leaves both engines stopped');
}
list($r,$h,$v)=rfixture('cancel');$r->update(radio318('fm','https://radio.invalid/a.m3u8'));$r->connect();readyRadio($r,$h);
$m=state('201');$m['state']['volume']=0;$r->update($m);$r->disconnect();$r->update(state('201'));rtick($r);
check(!$r->enabled && $r->pendingMode==='' && !$r->music->enabled,'STOP during handoff cannot auto-open the replacement');
list($r,$h,$v)=rfixture('timeout');$r->update(radio318('fm','https://radio.invalid/a.m3u8'));$r->connect();readyRadio($r,$h);
$m=state('201');$m['state']['volume']=0;$r->update($m);$r->pendingUntil=microtime(true)-1;rtick($r);
check(!$r->enabled && $r->failure==='DUNE_SWITCH_TIMEOUT','handoff timeout terminates without a second player');
list($r,$h,$v)=rfixture('cold-paused');$m=radio318('fm','https://radio.invalid/a.m3u8');$m['state']['playing']=false;$r->update($m);$r->connect();
check($r->enabled && $r->radio->loadingJob==='' && !$r->muted && $h->launches===0,'cold stopped radio is never auto-played or muted');$r->disconnect();
echo 'TOTAL '.$checks." hybrid routing and restoration checks passed\n";
