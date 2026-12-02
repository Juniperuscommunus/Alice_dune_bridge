<?php
require dirname(__FILE__).'/debug210.php';$beforeChecks=$checks;
$second=$dir.'/tmp/mnt/storage/SECOND_VOLUME';dub_dir($second);$secondFile=$second.'/Alice/yandex_dune_bridge.log';
$volumes=DubDebug::volumes();check(count($volumes)===2,'both volumes accepted without USB in names');
check($volumes[0]['root']!==$volumes[1]['root'],'two different mount paths preserved');
mkdir($file);check(DubDebug::enable(),'second volume selected when first cannot open journal');
$settings=DubDebug::settings();check($settings['root']===realpath($second) && is_file($secondFile),'journal actually written on second volume');check(DubDebug::disable(),'second-volume journal can be closed');rmdir($file);
dub_dir($dir.'/tmp/run');
$xml='<storages><storage name="A completely different display label"><mount_path>'.htmlspecialchars($second,ENT_QUOTES,'UTF-8').'</mount_path></storage></storages>';
dub_write($dir.'/tmp/run/storage_list.xml',$xml);
$volumes=DubDebug::volumes();check($volumes[0]['root']===realpath($second),'Dune storage registry uses mount path, not display label');
check(DubDebug::enable() && DubDebug::settings()!==array(),'registry candidate is writable');
$settings=DubDebug::settings();check($settings['root']===realpath($second),'label cannot change selected mount');DubDebug::disable();
check(!DubDebug::localRoot('/tmp/mnt/storage/../config',$dir),'parent traversal rejected');
check(!DubDebug::localRoot('/tmp/mnt/storage/..',$dir),'trailing parent traversal rejected');
check(!DubDebug::localRoot('/tmp/mnt/storage/DISK/Music',$dir),'registry subfolder is not mistaken for disk root');
check(!DubDebug::localRoot('/data/internal',$dir),'internal directory not discovered through registry');
$oldSize=filesize($secondFile);dub_debug('test');clearstatcache();check(filesize($secondFile)===$oldSize,'USB selection fix preserves disabled logging');
echo 'TOTAL '.($checks-$beforeChecks)." USB 3.0.7 checks passed\n";
