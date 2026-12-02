<?php
error_reporting(E_ALL & ~E_DEPRECATED); date_default_timezone_set('UTC');
$base=dirname(dirname(__FILE__)); require $base.'/plugin/lib/common.php'; require $base.'/plugin/lib/lease_gc.php';
$dir=$argv[1]; dub_dir($dir); $now=time(); $checks=0;
function check($ok,$why) { global $checks; if(!$ok) throw new Exception('FAIL '.$why); $checks++; }
foreach(array(array(),array('expires'=>null),array('expires'=>false),array('expires'=>true),array('expires'=>0),array('expires'=>-1),array('expires'=>'bad'),array('expires'=>array(1)),array('expires'=>1.5)) as $bad) check(dub_lease_expiry($bad)===null,'missing/unreadable/malformed expiry cannot prove expiration');
check(dub_lease_expiry(array('expires'=>(string)($now+1000)))>(float)$now,'JSON string timestamps work on 32-bit PHP');
function leaseFile($dir,$key,$value) { $file=$dir.'/lease-'.$key.'.json'; dub_write($file,$value); return $file; }
$live=leaseFile($dir,str_repeat('a',32),array('url'=>'https://fixture.invalid/live','expires'=>$now+1000));
if(!is_readable($live) && @file_get_contents($live)!==false) { echo "SKIP lease_gc: host filesystem reports a readable fixture as unreadable; use native Dune test\n";exit(0); }
$child=leaseFile($dir,str_repeat('a',32).'-'.str_repeat('b',16),array('url'=>'https://fixture.invalid/list.m3u8','expires'=>$now+1000));
$privateMode=@chmod($child,0000); clearstatcache(); $privateUnreadable=!is_readable($child);
$expired=leaseFile($dir,str_repeat('c',32),array('expires'=>$now-1));
$expiredChild=leaseFile($dir,str_repeat('c',32).'-'.str_repeat('d',16),array('expires'=>$now+1000));
$orphan=leaseFile($dir,str_repeat('e',32).'-'.str_repeat('f',16),array('expires'=>$now+1000));
$unknown=leaseFile($dir,str_repeat('1',32),array());
$badExpiry=leaseFile($dir,str_repeat('2',32),array('expires'=>'private-invalid-fixture'));
$unrelated=$dir.'/auth.json'; file_put_contents($unrelated,'private-test-only');
$badName=$dir.'/lease-not-a-nonce.json'; file_put_contents($badName,'{"expires":1}');
$stats=dub_collect_leases($dir,$now);
check(is_file($live) && is_file($child),'valid root and its private HLS child survive collection');
check(!is_file($expired) && !is_file($expiredChild),'positive root expiry removes root and its child');
check(!is_file($orphan),'orphan HLS child is removed without needing its private URL');
check(is_file($unknown) && is_file($badExpiry),'failed/invalid reads stay distinct from expired leases');
check(file_get_contents($unrelated)==='private-test-only' && is_file($badName),'collector is confined to exact lease names');
check($stats['removed_expired']===2 && $stats['removed_orphaned']===1,'collection counters reflect actual removals');
check($stats['kept_unknown']===2,'unknown files have an explicit safe counter');
if($privateUnreadable) {
    check(dub_get(@dub_read($child),'expires',0)<$now,'old expires-default-zero rule wrongly marks unreadable active child as expired');
    check($stats['kept_private']===1,'unreadable root-owned-equivalent child is retained');
    check((fileperms($child)&0777)===0,'collector never relaxes private file permissions');
} else echo "SKIP unreadable-file mode requires native POSIX uid; checked on Dune separately\n";
@chmod($child,0600); @unlink($live); @chmod($child,0000);
if(!$privateUnreadable) @chmod($child,0600); // Windows read-only is not a POSIX UID fixture.
$again=dub_collect_leases($dir,$now);
check(!is_file($child) && $again['removed_orphaned']===1,'disconnect allows cleanup of the unreadable child through its missing root');
echo 'TOTAL '.$checks." lease GC checks passed\n";
