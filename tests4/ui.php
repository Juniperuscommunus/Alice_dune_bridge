<?php
require dirname(__FILE__).'/../tests/dialogs202.php';
$defs=$ui->accountDefs();
$buttons=array_merge($ui->rootDefs(),$defs);
foreach($buttons as$d)if(dub_get($d,'kind')==='button')check(is_string($d['title']) && $d['specific_def']['width']===650,'buttons use an explicit title column and consistent width');
dub_write($dir.'/config.json',array('station'=>''));
dub_write($dir.'/status.json',array('account'=>true,'stations'=>array(array('id'=>'first','name'=>'Первая'),array('id'=>'second','name'=>'Вторая'))));
$defs=$ui->accountDefs();$c=null;$player=null;$text='';foreach($defs as$d){if(dub_get($d,'name')==='station_select')$c=$d;if(dub_get($d,'name')==='music_player')$player=$d;$text.=dub_get(dub_get($d,'specific_def',array()),'caption','');}
check($c['specific_def']['initial_value']==='' && isset($c['specific_def']['value_caption_pairs']['']),'first visible Station cannot impersonate a saved selection');
$ui->handle(array('control_id'=>'station_select','station_select'=>'first'));check(dub_get($ui->config(),'station')==='first','first Station can be saved directly without selecting second');
check($player['title']==='Плеер для музыки' && strpos($text,'обычным внутренним плеером')!==false,'decoder choice is explicitly music-only');
echo 'TOTAL '.$checks." UI checks passed\n";
