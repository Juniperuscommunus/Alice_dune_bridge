<?php
require dirname(__FILE__).'/fixtures318.php';$beforeChecks=$checks;
class PausedNext215 extends NativeAdapter {
    public $held=null,$resumes=array();
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$p);$old=$this->s;
        $r=parent::request($method,$url);
        if($p['cmd']==='playback_action' && $p['action']==='next') {
            $this->held=$this->s;$this->held['playback_state']='paused';$this->s=$old;
        }
        if($p['cmd']==='set_playback_state' && isset($p['speed'])) {
            if((int)$p['speed']===256)$this->resumes[]=dub_get($this->s,'playback_url','');
            $this->s['playback_state']=(int)$p['speed']===0?'paused':'playing';
        }
        return $r;
    }
}
$tmp=$dir.'/skip-tmp';$data=$dir.'/skip-data';dub_dir($tmp);dub_dir($data);
$d=new DubDune($tmp,$base.'/plugin');$h=new PausedNext215();$h->d=$d;$d->http=$h;$d->configureHifi($probe);$d->audioJobs=new PreparedJobs($tmp,$base.'/plugin');
$m=new MusicAdapter();$m->codec='mp3';$b=new DubBridge($d,$m,function($v){},$data,$tmp,'midi');
$b->update(state('9000'));connect319($b);$d->audioJobs->ready($b->loadingJob);step($b);step($b);$h->s['playback_position']=(string)(($b->handoffTarget===null?0:$b->handoffTarget)+1);step($b);
check(!$b->pending && $b->stage==='playing','fixture starts confirmed first song');
$oldUrl=$h->s['playback_url'];
// Observed Station sequence: pause/empty ID, then replacement starts playing.
$b->update(state('',false));check($h->s['playback_state']==='paused','Station transition pauses native old file');
$b->update(state('9001'));$job=$b->loadingJob;check($job!=='' && $b->stage==='preparing','replacement prepares after Station chooses new song');
$b->update(state('9001'));$b->update(state('9001'));
check(!$h->resumes && $h->s['playback_url']===$oldUrl && $h->s['playback_state']==='paused','repeated playing snapshots cannot resume old song during download');
$b->update(state('9001',false));$d->audioJobs->ready($job);step($b);
check(!$h->nexts && !$h->resumes,'explicit pause before preparation completes defers next and resume');
$b->update(state('9001'));step($b);
check($h->nexts===1 && $h->s['playback_url']===$oldUrl && !$h->resumes,'native next acknowledgement with old URL cannot resume old file');
step($b);check(!$h->resumes,'pending tick still cannot resume previous URL');
$h->s=$h->held;$newUrl=$h->s['playback_url'];$h->held=null;step($b);
check(count($h->resumes)===1 && $h->resumes[0]===$newUrl && $newUrl!==$oldUrl,'only identified paused replacement receives resume');
step($b);$h->s['playback_position']=(string)(($b->handoffTarget===null?0:$b->handoffTarget)+1);step($b);
check(!$b->pending && $b->enabled && $h->launches===1,'replacement starts in the original Hi-Fi session');
$b->update(state('9001',false));check($h->s['playback_state']==='paused','ordinary pause still controls current file');
$b->update(state('9001'));check($h->s['playback_state']==='playing' && end($h->resumes)===$newUrl,'ordinary continue still resumes current file');
check(!in_array($oldUrl,$h->resumes,true),'old song never receives a resume throughout skip');
$b->update(state('9002'));check($b->loadingJob!=='' && $h->s['playback_state']==='playing','phone-style next can prepare while previous song plays');
$b->update(state('9002',false));check($h->s['playback_state']==='paused','explicit pause during background preparation still pauses old file');
$count=count($h->resumes);$b->update(state('9002'));check(count($h->resumes)===$count && $h->s['playback_state']==='paused','resume for replacement remains deferred after explicit pause');
$d->audioJobs->ready($b->loadingJob);step($b);$h->s=$h->held;$h->held=null;$b->deadline=0;step($b);
check(!$b->enabled && $b->stage==='failed','paused replacement recovery cannot bypass startup deadline');
echo 'TOTAL '.($checks-$beforeChecks)." manual skip 3.0.7 checks passed\n";
