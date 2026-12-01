<?php
/* CGI may run as root while the resident service runs as system. A failed
 * read is not evidence of expiry; signed upstream URLs remain mode 0600. */
function dub_lease_expiry($lease) {
    $value=dub_get($lease,'expires');
    if((!is_int($value) && !is_string($value)) || !preg_match('/^[1-9][0-9]{0,10}$/D',(string)$value)) return null;
    return (float)$value;
}
function dub_collect_leases($tmp,$now) {
    $stats=array('checked'=>0,'removed_expired'=>0,'removed_orphaned'=>0,'kept_private'=>0,'kept_unknown'=>0);
    foreach((array)glob($tmp.'/lease-*.json') as $path) {
        if(!preg_match('/^lease-([a-f0-9]{32})(?:-([a-f0-9]{16}))?\\.json$/D',basename($path),$m)) continue;
        $stats['checked']++; clearstatcache();
        if(isset($m[2]) && $m[2]!=='') {
            $parent=$tmp.'/lease-'.$m[1].'.json';
            // The service owns root leases and removes them on disconnect.
            // No child is usable without its root, even if its URL file is private.
            if(!is_file($parent)) { if(@unlink($path)) $stats['removed_orphaned']++; continue; }
            $parentExpiry=is_readable($parent)?dub_lease_expiry(dub_read($parent)):null;
            if($parentExpiry!==null && $parentExpiry<$now) { if(@unlink($path)) $stats['removed_expired']++; continue; }
        }
        if(!is_readable($path)) { $stats['kept_private']++; continue; }
        $expiry=dub_lease_expiry(dub_read($path));
        if($expiry===null) { $stats['kept_unknown']++; continue; }
        if($expiry<$now && @unlink($path)) $stats['removed_expired']++;
    }
    return $stats;
}
