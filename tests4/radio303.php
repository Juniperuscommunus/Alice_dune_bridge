<?php
error_reporting(E_ALL & ~E_DEPRECATED);date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__));
require_once $base.'/plugin/lib/common.php';require_once $base.'/plugin/lib/yandex.php';
require_once $base.'/plugin/lib/wire.php';require_once $base.'/plugin/lib/bridge.php';require_once $base.'/plugin/lib/media_bridge.php';
$dir=$argv[1];dub_dir($dir);$checks=0;
function check($v,$why){global $checks;if(!$v)throw new Exception('FAIL '.$why);$checks++;}
function logoName($name){$r=dub_radio_logo(array($name));return dub_get($r,'station','');}
$rows=dub_read($base.'/plugin/radio/catalog.json');
check(count($rows)===81,'all 81 prepared station logos included');
foreach($rows as $row) {
    check(logoName($row['station'])===$row['station'],'canonical '.$row['station']);
    foreach($row['aliases'] as $alias)check(logoName($alias)===$row['station'],'alias '.$alias);
    $r=dub_radio_logo(array($row['station']));$image=dub_picture_info(file_get_contents($r['path']));
    check($image['mime']==='image/jpeg' && $image['width']===600 && $image['height']===600,'valid 600px Dune image '.$row['station']);
}
check(logoName('aVTo_RADIO')==='Авторадио','case and underscore');
check(logoName('авто радио')==='Авторадио','split Russian words');
check(logoName('Авторадио 90.3 FM')==='Авторадио','frequency suffix');
check(logoName('fm-radio:avtoradio')==='Авторадио','FM identifier namespace');
check(logoName('РАДИО__ЭНЕРДЖИ')==='Радио Energy','Cyrillic and Latin branding');
check(logoName('EUROPA_PLUS')==='Европа Плюс' && logoName('Европа+')==='Европа Плюс','translit and plus');
check(logoName('Radio_7')==='Радио 7','meaningful station number retained');
check(logoName('Радио 99.1 FM')==='Радио 99.1 FM' && logoName('106.9 FM')==='Радио 106.9 FM','frequencies distinguish stations');
check(logoName('Rock FM')==='Rock FM' && logoName('Rock Arsenal')==='Rock Arsenal','similar brands distinct');
check(logoName('Pilot Dance')==='' && logoName('Pilot Lounge')==='' && logoName('Pilot Secret')==='','no fuzzy subchannel substitution');
check(logoName('../unknown.png')==='' && logoName('An unrelated station')==='','unknown station cannot select arbitrary path');
$p=array('type'=>'FmRadio','id'=>'avtoradio','title'=>'Авторадио','subtitle'=>'');
$m=dub_radio_metadata($p);check($m['station']==='Авторадио' && $m['display']==='Авторадио' && $m['artist']==='','station-only fallback');
$p['subtitle']='Сплин — Выхода нет';$m=dub_radio_metadata($p);
check($m['title']==='Выхода нет' && $m['artist']==='Сплин' && $m['display']==='Авторадио — Выхода нет','Station subtitle song metadata');
$p['subtitle']='Прямой эфир';$m=dub_radio_metadata($p);check($m['title']==='' && $m['artist']==='','live label is not a song');
$p['subtitle']='Avtoradio';$m=dub_radio_metadata($p);check($m['title']==='' && $m['artist']==='','alternate station subtitle is not a song');
$p['subtitle']='';$p['extra']=array('currentTrack'=>array('title'=>'Орбит без сахара','artists'=>array(array('name'=>'Сплин'))));
$m=dub_radio_metadata($p);check($m['title']==='Орбит без сахара' && $m['artist']==='Сплин','structured current track');
$m=dub_radio_metadata(array('type'=>'FmRadio','title'=>'Выхода нет','subtitle'=>'Сплин','extra'=>array('stationName'=>'Авторадио')));
check($m['station']==='Авторадио' && $m['title']==='Выхода нет' && $m['artist']==='Сплин','explicit station allows normal title/artist fields');
$m=dub_radio_metadata(array('type'=>'FmRadio','title'=>'Jazz','subtitle'=>'Artist'),array(),'Авторадио');
check($m['station']==='Авторадио' && $m['title']==='Jazz' && $m['artist']==='Artist','song title matching another station cannot change station identity');
$p['extra']=array('currentTrack'=>array('title'=>"Bad\nline",'artist'=>"Artist\nsecond"));$m=dub_radio_metadata($p);
check(strpos($m['display'],"\n")===false && strpos($m['artist'],"\n")===false,'metadata cannot inject properties lines');
$p['extra']=array('currentTrack'=>array('title'=>'https://signed.invalid/private?token=secret','artist'=>'https://private.invalid/'));
$m=dub_radio_metadata($p);check($m['display']==='Авторадио' && $m['artist']==='','URLs are not display metadata');
function pb303($tag,$value){$n=strlen($value);$s='';do{$b=$n&127;$n=$n>>7;$s.=chr($b|($n?128:0));}while($n);return chr(($tag<<3)|2).$s.$value;}
$app=array('scenario_meta'=>array('currentTrack'=>array('title'=>'Романс','artist'=>'Сплин')));
$extra=array('appState'=>base64_encode(pb303(6,pb303(3,pb303(7,json_encode($app))))));
$p['extra']=array();$m=dub_radio_metadata($p,$extra);
check($m['title']==='Романс' && $m['artist']==='Сплин','radio appState named metadata decoded');
foreach(array('!invalid',base64_encode('broken')) as $bad){$m=dub_radio_metadata($p,array('appState'=>$bad));check($m['display']==='Авторадио','malformed appState does not prevent radio');}

// Exercise the real bridge, real lease updates and real external-cover publisher.
dub_dir($dir.'/data');dub_dir($dir.'/system');dub_dir($dir.'/system/tmp');putenv('FS_PREFIX='.$dir.'/system');
$system=$dir.'/system/tmp';file_put_contents($system.'/audio_player_cover.jpg','original cover');file_put_contents($system.'/audio_player_tags.properties','original tags');
class RadioDune303 extends DubRadioDune {
    public $s=array('player_state'=>'navigator'),$commands=array(),$launchPicture='';
    function command($cmd,$params=array()) {
        $this->commands[]=array($cmd,$params);
        if($cmd==='launch_media_url')$this->launchPicture=@file_get_contents((string)getenv('FS_PREFIX').'/tmp/audio_player_cover.jpg');
        return $this->s;
    }
}
$d=new RadioDune303($dir,$base.'/plugin');$y=new DubYandex($dir.'/data',$base.'/plugin');
$b=new DubRadioBridge($d,$y,function($unused){},$dir.'/data',$dir,'fixture');
$p=array('type'=>'FmRadio','id'=>'avtoradio','title'=>'Авторадио','subtitle'=>'');
$b->enabled=true;$b->state=array('playing'=>true,'playerState'=>$p,'_extra'=>array());$b->stateTs=microtime(true);$b->trackId='avtoradio';$b->trackType='FmRadio';
$b->startPreparedTrack($p,array('url'=>'https://radio.invalid/live.m3u8','codec'=>'m3u8'));
$generation=$b->generation;$lease=dub_read($dir.'/lease-'.$generation.'.json');
check($d->launchPicture==='original cover','radio does not publish its logo before native launch');
check($lease['artwork_title']==='Авторадио' && $lease['artwork_artist']==='','initial station caption correct');
$d->s=array('player_state'=>'file_playback','playback_state'=>'playing','playback_url'=>$d->playbacks[$generation],'playback_position'=>'2','playback_is_buffering'=>'0','is_video'=>'0');
$b->pending=false;$b->stage='playing';$b->playing=true;$d->confirmArtwork($generation,$d->s);
$before=$lease;$d->commands=array();$picture=file_get_contents($system.'/audio_player_cover.jpg');
$p['extra']=array('currentTrack'=>array('title'=>'Выхода нет','artist'=>'Сплин'));
$b->update(array('state'=>array('playing'=>true,'playerState'=>$p)));
$tags=file_get_contents($system.'/audio_player_tags.properties');$lease=dub_read($dir.'/lease-'.$generation.'.json');
check(strpos($tags,'Авторадио — Выхода нет')!==false && strpos($tags,'artist = Сплин')!==false,'same-station song update reaches actual Dune properties');
check($b->generation===$generation && $lease['url']===$before['url'] && $lease['title']===$before['title'],'song update preserves stream and ownership identity');
foreach($d->commands as $cmd)check($cmd[0]==='status','metadata never sends audio control commands');
check(file_get_contents($system.'/audio_player_cover.jpg')===$picture,'station logo unchanged across song update');
$state=file_get_contents($dir.'/external-artwork.json');$b->update(array('state'=>array('playing'=>true,'playerState'=>$p)));
check(file_get_contents($dir.'/external-artwork.json')===$state,'unchanged metadata does not republish');
$p['extra']=array();$b->update(array('state'=>array('playing'=>true,'playerState'=>$p)));
$tags=file_get_contents($system.'/audio_player_tags.properties');
check(strpos($tags,'title = Авторадио'."\n")!==false && strpos($tags,'artist = '."\n")!==false && strpos($tags,'Сплин')===false,'missing metadata clears previous song');
$d->s['is_video']='1';$d->s['playback_url']='http://movie.invalid/video.mp4';
$p['extra']=array('currentTrack'=>array('title'=>'Another song','artist'=>'Another artist'));
$b->update(array('state'=>array('playing'=>true,'playerState'=>$p)));
check(file_get_contents($system.'/audio_player_cover.jpg')==='original cover' && file_get_contents($system.'/audio_player_tags.properties')==='original tags','foreign playback restores prior artwork and cannot be overwritten by radio');
$b->trackType='Track';$d->commands=array();$b->refreshRadioMetadata();check(!$d->commands,'radio updater has no music side effects');
echo 'TOTAL '.$checks." radio 3.0.7 checks passed\n";
