<?php
/* Network I/O is only performed by a separate writer, never by audio/control logging. */
class DubNetworkJournal {
    static function savedFolders($text=null) {
        if($text===null)$text=@file_get_contents((string)getenv('FS_PREFIX').'/config/network_folders.properties');
        if(strlen((string)$text)>1048576)return array();
        $rows=array();
        foreach(explode("\n",(string)$text) as $line){
            // Read only the fields needed for captions. SMB credentials never enter the result.
            if(!preg_match('/^\s*(name|server|directory)\.([0-9]+)\s*=\s*(.*?)\s*$/D',$line,$m))continue;
            if(!isset($rows[$m[2]]))$rows[$m[2]]=array();
            $rows[$m[2]][$m[1]]=$m[3];
        }
        $out=array();foreach($rows as $r)if(!empty($r['name']) && !empty($r['server']) && !empty($r['directory'])){
            $r['name']=preg_replace('/[\x00-\x1f\x7f]/',' ',substr($r['name'],0,512));
            $out[]=$r;
        }
        return $out;
    }
    static function endpoint($source,$type) {
        if(in_array($type,array('cifs','smbfs','fuse.smbnetfs','fuse.smb'),true)){
            if(!preg_match('~^(?:smb:)?//([^/]+)/(.+)$~i',$source,$m))return false;
            $host=preg_replace('/^.*@/','',$m[1]);$path=strtolower(trim($m[2],'/'));$protocol='smb';
        }else{
            if(!preg_match('~^(\[[^\]]+\]|[^/:]+):(/.*)$~',$source,$m))return false;
            $host=$m[1];$path=trim($m[2],'/');$protocol='nfs';
        }
        return array('host'=>strtolower(rtrim(trim($host,'[]'),'.')),'path'=>$path,'protocol'=>$protocol);
    }
    static function mountRegistry($text=null) {
        if($text===null)$text=@file_get_contents((string)getenv('FS_PREFIX').'/tmp/run/network_mount_list.xml');
        if(!$text || strlen($text)>1048576 || stripos($text,'<!DOCTYPE')!==false || !function_exists('simplexml_load_string'))return array();
        $xml=@simplexml_load_string($text,'SimpleXMLElement',LIBXML_NONET);if(!$xml)return array();
        $out=array();foreach($xml->xpath('//mount')as$m){
            $root=(string)$m['path'];if($root==='')continue;
            $out[$root]=array('server'=>(string)$m['server'],'directory'=>(string)$m['dir'],'address'=>(string)$m['server_ipaddr']);
        }
        return $out;
    }
    static function labelledMounts($mounts,$folders=null,$resolver=null,$registry=null) {
        if($folders===null)$folders=self::savedFolders();if($registry===null)$registry=self::mountRegistry();$cache=array();
        foreach($mounts as $i=>$mount){
            $ep=dub_get($mount,'endpoint',false);if(!$ep)continue;
            $mounts[$i]['caption']=$ep['host'].' / '.$ep['path'];
            foreach($folders as $folder){
                $path=trim(str_replace('\\','/',$folder['directory']),'/');
                if($ep['protocol']==='smb')$path=strtolower($path);
                if($path!==$ep['path'])continue;
                $host=strtolower(rtrim(trim($folder['server'],'[]'),'.'));
                $match=$host===$ep['host'];
                $native=dub_get($registry,$mount['root'],array());
                $nativePath=trim(str_replace('\\','/',dub_get($native,'directory','')),'/');
                if($ep['protocol']==='smb')$nativePath=strtolower($nativePath);
                // Dune resolves NetBIOS names itself. Check its mapping against the live mount,
                // so a stale record cannot label a different server reusing the same mountpoint.
                if(!$match && $nativePath===$path && strtolower(trim(dub_get($native,'address',''),'[]'))===$ep['host'])
                    $match=strtolower(rtrim(trim(dub_get($native,'server',''),'[]'),'.'))===$host;
                if(!$match){
                    // This lookup runs only while listing destinations, never in the journal writer.
                    if(!isset($cache[$host]))$cache[$host]=$resolver?call_user_func($resolver,$host):(array)@gethostbynamel($host);
                    $match=in_array($ep['host'],$cache[$host],true);
                }
                if($match){$mounts[$i]['caption']=$folder['name'];break;}
            }
            unset($mounts[$i]['endpoint']);
        }
        return $mounts;
    }
    static function mounts($text=null) {
        if($text===null){$text=@file_get_contents('/proc/self/mounts');if($text===false)$text=@file_get_contents('/proc/mounts');}
        $out=array();
        foreach(explode("\n",(string)$text) as $line){
            $v=preg_split('/\s+/',trim($line));if(count($v)<4)continue;
            $type=strtolower($v[2]);$source=DubDebug::decodeMount($v[0]);$root=DubDebug::decodeMount($v[1]);
            if(!in_array($type,array('nfs','nfs4','cifs','smbfs','fuse.smbnetfs','fuse.smb'),true))continue;
            if(preg_match('/(^|,)ro(,|$)/',$v[3]))continue;
            // Identity is used for reconnecting the SAME share; never fall back to a bare mount directory.
            $out[]=array('root'=>$root,'network'=>true,'mount_type'=>$type,'mount_id'=>hash('sha256',$type."\n".$source),'priority'=>5,'endpoint'=>self::endpoint($source,$type));
        }
        return $out;
    }
    static function spool($s){return DubDebug::$tmp.'/network-journal-'.substr(hash('sha256',dub_get($s,'session','')),0,24).'.log';}
    static function kick(){
        if(DIRECTORY_SEPARATOR!=='/')return;
        $s=DubDebug::settings();if(empty($s['network']))return;
        if(empty($s['enabled']) && !is_file(self::spool($s)) && !is_file(self::spool($s).'.pending'))return;
        $gate=@fopen(DubDebug::$tmp.'/network-writer-gate.lock','c');if(!$gate)return;
        if(!@flock($gate,LOCK_EX|LOCK_NB)){fclose($gate);return;}
        $path=DubDebug::$tmp.'/network-writer-launch.json';$v=dub_read($path);
        if(dub_get($v,'at',0)>time()-5){flock($gate,LOCK_UN);fclose($gate);return;}
        $busy=@fopen(DubDebug::$tmp.'/network-writer.lock','c');
        if(!$busy || !@flock($busy,LOCK_EX|LOCK_NB)){if($busy)fclose($busy);flock($gate,LOCK_UN);fclose($gate);return;}
        flock($busy,LOCK_UN);fclose($busy);
        try{dub_write($path,array('at'=>time()));}catch(Exception $e){flock($gate,LOCK_UN);fclose($gate);return;}
        $root=dirname(dirname(__FILE__));@exec('sh '.escapeshellarg($root.'/bin/write_network_log.sh').' >/dev/null 2>&1 &');
        flock($gate,LOCK_UN);fclose($gate);
    }
    static function destination($s,$mounts=null){
        if($mounts===null)$mounts=self::mounts();
        foreach($mounts as $m)if(dub_get($m,'mount_id')===dub_get($s,'mount_id') && !empty($s['mount_id'])){
            $root=DubDebug::canonical($m['root']);if(!$root || !is_dir($root))return false;
            $rel=dub_get($s,'relative_folder','');
            if(strpos($rel,"\0")!==false || preg_match('~(?:^|/)\.\.(?:/|$)~',$rel))return false;
            $folder=DubDebug::canonical($root.($rel!==''?'/'.$rel:''));
            if(!$folder || !is_dir($folder) || !DubDebug::inside($folder,$root) || is_link($folder.'/'.DubDebug::LOG))return false;
            return $folder.'/'.DubDebug::LOG;
        }
        return false;
    }
    static function drain($mounts=null){
        $s=DubDebug::settings();if(empty($s['network']))return false;
        $worker=@fopen(DubDebug::$tmp.'/network-writer.lock','c');if(!$worker)return false;
        if(!@flock($worker,LOCK_EX|LOCK_NB)){fclose($worker);return false;}
        $spool=self::spool($s);$pending=$spool.'.pending';
        $lock=@fopen(DubDebug::$data.'/debug.lock','c');
        if(!$lock || !@flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);flock($worker,LOCK_UN);fclose($worker);return false;}
        $current=DubDebug::settings();
        if(dub_get($current,'session')!==dub_get($s,'session')){flock($lock,LOCK_UN);fclose($lock);flock($worker,LOCK_UN);fclose($worker);return false;}
        if(!is_file($pending) && is_file($spool))@rename($spool,$pending);
        flock($lock,LOCK_UN);fclose($lock);
        // All potentially blocking filesystem calls on the NAS are below, outside the playback log lock.
        $path=self::destination($s,$mounts);$ok=false;
        if($path && is_file($pending)){
            $f=@fopen($pending,'rb');$ok=$f!==false;
            if($f){while(($line=fgets($f,2049))!==false){if(substr($line,-1)!=="\n")continue;if(!DubDebug::appendFile($path,$line)){$ok=false;break;}}fclose($f);}
            if($ok)@unlink($pending); // Failed writes retain a bounded batch for a later retry; duplicates are possible.
        }
        $status=array('available'=>(bool)$path,'written'=>$ok,'updated'=>time());
        try{dub_write(DubDebug::$tmp.'/network-journal-status.json',$status);}catch(Exception $e){}
        flock($worker,LOCK_UN);fclose($worker);return $ok;
    }
}
