<?php
require dirname(__FILE__).'/fixtures318.php';require_once $base.'/plugin/lib/scenarios.php';$beforeChecks=$checks;
class SaverAdapter213 extends NativeAdapter {
    public $wakeCount=0;
    function request($method,$url) {
        parse_str(parse_url($url,PHP_URL_QUERY),$params);
        if($params['cmd']==='main_screen') throw new Exception('destructive main_screen in startup');
        if($params['cmd']==='ir_code') { check($params['ir_code']==='AE51BF00','only TOP MENU wakes idle GUI');$this->wakeCount++;$this->s=array('protocol_version'=>'6','player_state'=>'navigator','android_app_active'=>'0'); }
        return parent::request($method,$url);
    }
}
$tmp=$dir.'/saver-tmp';$data=$dir.'/saver-data';dub_dir($tmp);dub_dir($data);
$d=new DubDune($tmp,$base.'/plugin');$h=new SaverAdapter213();$h->d=$d;$d->http=$h;$d->configureHifi($probe);$d->audioJobs=new PreparedJobs($tmp,$base.'/plugin');
$music=new MusicAdapter();$music->codec='mp3';$vol=array();
$b=new DubBridge($d,$music,function($v)use(&$vol){$vol[]=$v;},$data,$tmp,'midi');$b->update(state('4000',false));
$emptySaver=array('protocol_version'=>'6','player_state'=>'osd_screen','android_app_active'=>'0','playback_url'=>'','playback_state'=>'stopped','is_video'=>'0');$h->s=$emptySaver;
$code=dub_apply_bridge_command(array('action'=>'connect','source'=>'live'),$b,true,true);
check($code==='SCENARIO_CONNECT_APPLIED' && $b->enabled && $b->stage==='waiting' && $h->wakeCount===0,'live voice connection enables waiting bridge without touching GUI');
check(!$h->launches && !$vol,'wake does not launch a selected GUI item or mute Station without music');
$b->update(state('4000-first'));check($b->stage==='waiting_next','music from screensaver first requests Station NEXT');
$b->update(state('4001'));$h->s=$emptySaver;$d->audioJobs->ready($b->loadingJob);step($b);
check($b->enabled && $b->pending && $h->launches===1 && $h->wakeCount===1,'saver appearing during initial preparation is cleared once before native launch');
step($b);$h->s['playback_position']=(string)(($b->handoffTarget===null?0:$b->handoffTarget)+1);step($b);check($b->muted && !$b->pending,'playback from saver is confirmed before muting Station');
$wake=$h->wakeCount;$b->connect();check($h->wakeCount===$wake,'duplicate connect cannot reset a playing session');
$b->update(state('4002'));$d->audioJobs->ready($b->loadingJob);step($b);check($h->launches===1 && $h->wakeCount===$wake,'track change keeps native playlist without waking GUI again');$b->disconnect();
foreach(array(
 array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>'smb://fixture.invalid/movie.mkv','is_video'=>'1'),
 array('player_state'=>'osd_screen','playback_state'=>'paused','playback_url'=>'smb://fixture.invalid/movie.mkv','is_video'=>'1'),
 array('player_state'=>'osd_screen','playback_state'=>'initializing','playback_url'=>'','is_video'=>'0'),
 array('player_state'=>'osd_screen','playback_state'=>'stopped','playback_url'=>'','android_app_active'=>'1'),
 array('player_state'=>'standby')) as $busy) {
 $h->s=array_merge(array('protocol_version'=>'6'),$busy);$wake=$h->wakeCount;$before=$h->s;$after=$d->prepareForBridge();
 check($wake===$h->wakeCount && $before===$after,'occupied player, active Android app or standby cannot receive wake command');
}
echo 'TOTAL '.($checks-$beforeChecks)." screensaver startup 3.0.7 checks passed\n";
