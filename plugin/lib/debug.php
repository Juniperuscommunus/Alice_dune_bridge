<?php
/* Opt-in USB diagnostics. PHP 5.3; never capture auth files, HTTP bodies or raw URLs. */
function dub_debug($event,$fields=array()) { return DubDebug::write($event,$fields); }
require_once dirname(__FILE__).'/network_journal.php';
class DubDebug {
    public static $data='',$tmp='',$lastSnapshot='',$lastSnapshotAt=0;
    const VERSION=DUB_VERSION;
    const LOG='yandex_dune_bridge.log';
    const MAX_BYTES=262144;
    public static $shutdownRegistered=false;
    static function init($data,$tmp) { self::$data=(string)$data; self::$tmp=(string)$tmp; if(!self::$shutdownRegistered){self::$shutdownRegistered=true;register_shutdown_function(array('DubDebug','shutdown'));} }
    static function settings() {
        if(self::$data==='') { $p=dub_paths(); self::init($p[0],$p[1]); }
        clearstatcache(); $p=self::$data.'/debug.json';
        if(!is_file($p)) return array();
        $s=@json_decode((string)@file_get_contents($p),true); return is_array($s)?$s:array();
    }
    static function enabled() { $s=self::settings(); return !empty($s['enabled']); }
    static function decodeMount($s) { return str_replace(array('\\040','\\011','\\134'),array(' ',"\t",'\\'),$s); }
    public static $scan=array(),$lastError='';
    static function localRoot($path,$prefix) {
        $path=str_replace('\\','/',$path);$prefix=str_replace('\\','/',$prefix);
        foreach(array($prefix.'/tmp/mnt/storage/','/tmp/mnt/storage/','/storage/','/mnt/media_rw/','/mnt/runtime/default/','/mnt/runtime/read/','/mnt/runtime/write/','/mnt/user/0/') as $base) {
            $relative=trim(substr($path,strlen($base)),'/');
            if(strpos($path,$base)===0 && $relative!=='' && $relative!=='.' && $relative!=='..' && strpos($relative,'/')===false && strpos($path,"\0")===false) return true;
        }
        return false;
    }
    static function canonical($path) { $real=realpath($path); return $real!==false?$real:(is_dir($path)?rtrim($path,'/'):false); }
    static function volumes() {
        clearstatcache();$prefix=(string)getenv('FS_PREFIX');$candidates=array();$rows=array();self::$scan=array('directories'=>0,'candidates'=>0,'volumes'=>0);
        // Directory names and volume labels are never used to identify USB.
        foreach(array($prefix.'/tmp/mnt/storage','/tmp/mnt/storage','/storage','/mnt/media_rw','/mnt/runtime/default','/mnt/runtime/read','/mnt/runtime/write','/mnt/user/0') as $parent) {
            $handle=@opendir($parent);if(!$handle)continue;self::$scan['directories']++;
            while(($name=readdir($handle))!==false) if($name!=='.' && $name!=='..')$candidates[$parent.'/'.$name]=3;
            closedir($handle);
        }
        // Dune's own storage registry supplies aliases even when directory enumeration differs.
        foreach(array($prefix.'/tmp/run/storage_list.xml','/tmp/run/storage_list.xml') as $registry) {
            $raw=(string)@file_get_contents($registry);if($raw==='' || strlen($raw)>1048576 || stripos($raw,'<!DOCTYPE')!==false || !function_exists('simplexml_load_string'))continue;
            $xml=@simplexml_load_string($raw,'SimpleXMLElement',LIBXML_NONET);if(!$xml)continue;
            $values=$xml->xpath('//@* | //*[not(*)]');if(!$values)continue;
            foreach($values as $value) { $path=trim((string)$value);if(self::localRoot($path,$prefix))$candidates[$path]=1; }
        }
        $mounts=@file_get_contents('/proc/self/mounts');if($mounts===false)$mounts=@file_get_contents('/proc/mounts');
        foreach(explode("\n",(string)$mounts) as $line) {
            $v=preg_split('/\s+/',trim($line));if(count($v)<4)continue;
            $mount=self::decodeMount($v[1]);$rows[$mount]=array(self::decodeMount($v[0]),$v[2],$v[3]);
            if(self::localRoot($mount,$prefix))$candidates[$mount]=2;
        }
        $network=DubNetworkJournal::labelledMounts(DubNetworkJournal::mounts());foreach($network as $v)$candidates[$v['root']]=5;
        self::$scan['candidates']=count($candidates);$out=array();
        foreach($candidates as $alias=>$priority) {
            $path=self::canonical($alias);if(!$path || !is_dir($path))continue;
            $normalized=str_replace('\\','/',$path);
            if(preg_match('~^/(?:storage/(?:emulated|self)|mnt/runtime/(?:default|read|write)/emulated|mnt/user/0/(?:emulated|self)|data/media|sdcard)(?:/|$)~',$normalized))continue;
            $source='';$opts='';$type='';$best=0;
            foreach($rows as $mount=>$row) if(($path===$mount || strpos($path,$mount.'/')===0 || $alias===$mount) && strlen($mount)>$best) {
                $source=$row[0];$type=$row[1];$opts=$row[2];$best=strlen($mount);
            }
            if(preg_match('/(^|,)ro(,|$)/',$opts) || $type==='tmpfs')continue;
            $sys=false;
            if(strpos($source,'/dev/')===0 && basename($source)!=='')$sys=realpath('/sys/class/block/'.basename($source));
            if(preg_match('/public:([0-9]+),([0-9]+)/',$source,$match))$sys=realpath('/sys/dev/block/'.$match[1].':'.$match[2]);
            // Virtual block/FUSE aliases are not evidence of a non-USB disk.
            if($sys && strpos($sys,'/usb')!==false)$priority=0;
            // Mounted local SATA/NVMe disks are valid journal destinations too.
            $stat=@stat($path);if(!$stat)continue;
            if(isset($out[$path]) && $out[$path]['priority']<$priority)continue;
            $out[$path]=array('root'=>$path,'dev'=>(string)$stat['dev'],'ino'=>(string)$stat['ino'],'priority'=>$priority);
        }
        foreach($network as $v){$p=self::canonical($v['root']);if($p && isset($out[$p]))$out[$p]=array_merge($out[$p],$v,array('root'=>$p));}
        $list=array_values($out);usort($list,array('DubDebug','compareVolumes'));self::$scan['volumes']=count($list);return $list;
    }
    static function compareVolumes($a,$b) { return $a['priority']===$b['priority']?strcmp($a['root'],$b['root']):($a['priority']<$b['priority']?-1:1); }
    static function rootAvailable($s) {
        $root=dub_get($s,'root',''); if($root==='' || !is_dir($root) || self::canonical($root)!==$root) return false;
        clearstatcache(); $st=@stat($root);
        if(!$st || (string)$st['dev']!==(string)dub_get($s,'dev') || (string)$st['ino']!==(string)dub_get($s,'ino'))return false;
        if(isset($s['folder'])){$f=self::canonical($s['folder']);if(!$f || !is_dir($f) || !self::inside($f,$root) || is_link($s['folder']))return false;}
        return true;
    }
    static function folder($s) {return dub_get($s,'folder',rtrim(dub_get($s,'root',''),'/\\').'/Alice');}
    static function inside($folder,$root) {
        $f=str_replace('\\','/',rtrim($folder,'/\\'));$r=str_replace('\\','/',rtrim($root,'/\\'));
        return $f===$r || strpos($f,$r.'/')===0;
    }
    static function selection() {
        self::settings();$c=dub_read(self::$data.'/config.json');return dub_get($c,'debug_location',array());
    }
    static function path() {
        $s=self::settings();if(empty($s['enabled']))$s=self::selection();
        return !empty($s['root'])?self::folder($s).'/'.self::LOG:'';
    }
    static function locationCaption() {
        $s=self::selection();if(!$s)return 'Автоматически: папка Alice на накопителе';
        $available=false;$folder=self::canonical(self::folder($s));
        $caption=self::folder($s);$found=false;
        foreach(self::volumes() as $v)if((!empty($s['network']) && dub_get($v,'mount_id')===dub_get($s,'mount_id')) || (empty($s['network']) && $v['root']===dub_get($s,'root'))){
            $found=true;
            if(!empty($s['network'])){
                $caption=dub_get($v,'caption',basename($v['root']));$rel=dub_get($s,'relative_folder','');
                if($rel!=='')$caption.=' / '.$rel;
                $folder=self::canonical($v['root'].($rel!==''?'/'.$rel:''));
            }
            $available=$folder && is_dir($folder) && self::inside($folder,$v['root']);break;
        }
        if(!empty($s['network']) && !$found && !empty($s['caption']))$caption=$s['caption'].(dub_get($s,'relative_folder','')!==''?' / '.$s['relative_folder']:'');
        return $caption.($available?'':' — недоступна');
    }
    static function selectFolder($root,$folder) {
        self::settings();$root=self::canonical($root);$folder=self::canonical($folder);
        if(!$root || !$folder || !is_dir($folder) || !self::inside($folder,$root) || is_link($folder))throw new Exception('LOG_FOLDER_INVALID');
        $volume=null;foreach(self::volumes() as $v)if($v['root']===$root){$volume=$v;break;}
        if(!$volume)throw new Exception('LOG_FOLDER_UNAVAILABLE');
        $probe=$folder.'/.alice-log-write-'.getmypid().'-'.dub_random(4);$f=@fopen($probe,'xb');
        if(!$f)throw new Exception('LOG_FOLDER_NOT_WRITABLE');$ok=@fwrite($f,'test')===4 && @fflush($f);fclose($f);@unlink($probe);
        if(!$ok || is_link($folder.'/'.self::LOG) || is_dir($folder.'/'.self::LOG))throw new Exception('LOG_FOLDER_NOT_WRITABLE');
        $volume['folder']=$folder;if(!empty($volume['network']))$volume['relative_folder']=ltrim(substr(str_replace('\\','/',$folder),strlen(str_replace('\\','/',$root))),'/');$old=self::settings();$config=dub_read(self::$data.'/config.json');$before=dub_get($config,'debug_location');
        dub_config_patch(self::$data,array('debug_location'=>$volume));
        if(!empty($old['enabled']) && !self::enable()) {
            dub_config_patch(self::$data,array('debug_location'=>$before));dub_write(self::$data.'/debug.json',$old,true);
            throw new Exception('LOG_FOLDER_NOT_WRITABLE');
        }
        return $volume;
    }

    static function enable($properties=array()) {
        self::$lastError=''; self::settings(); $selected=self::selection();
        if(!empty($selected['network'])){
            $path=DubNetworkJournal::destination($selected);if(!$path){self::$lastError='LOG_FOLDER_UNAVAILABLE';return false;}
            $f=@fopen($path,'ab');if(!$f){self::$lastError='USB_OPEN';return false;}fclose($f);
            $old=self::settings();$session=!empty($old['network']) && dub_get($old,'mount_id')===dub_get($selected,'mount_id') && dub_get($old,'relative_folder')===dub_get($selected,'relative_folder')?dub_get($old,'session',uniqid('debug-',true)):uniqid('debug-',true);
            $s=array_merge($selected,array('enabled'=>true,'session'=>$session));dub_write(self::$data.'/debug.json',$s,true);
            self::write('debug_enabled',array('version'=>self::VERSION,'mode'=>'network_buffered'));DubNetworkJournal::kick();return true;
        }
        $volumes=self::volumes();
        if($selected){
            $current=null;foreach($volumes as $v)if($v['root']===dub_get($selected,'root')){$current=$v;break;}
            $folder=self::canonical(self::folder($selected));
            if(!$current || !$folder || !is_dir($folder) || !self::inside($folder,$current['root'])){self::$lastError='LOG_FOLDER_UNAVAILABLE';return false;}
            $current['folder']=$folder;$volumes=array($current);
        }
        if(!$volumes)self::$lastError='USB_NOT_FOUND';
        foreach($volumes as $volume) {
            $folder=self::folder($volume);$file=$folder.'/'.self::LOG;
            if(!empty($volume['network'])){$volume['folder']=$folder;$volume['relative_folder']=ltrim(substr($folder,strlen($volume['root'])),'/');}
            if(is_link($folder) || is_link($file)) { self::$lastError='USB_LINK';continue; }
            if(!is_dir($folder) && !@mkdir($folder,0700)) { self::$lastError='USB_FOLDER';continue; }
            $existed=is_file($file);$f=@fopen($file,'ab'); if(!$f) { self::$lastError='USB_OPEN';continue; } fclose($f);
            $s=array_merge($volume,array('enabled'=>true,'session'=>uniqid('debug-',true)));
            try { dub_write(self::$data.'/debug.json',$s,true); }
            catch(Exception $e) { self::$lastError='CONFIG_WRITE';if(!$existed)@unlink($file);return false; }
            self::$lastSnapshot='';self::$lastSnapshotAt=0;
            $cv=function_exists('curl_version')?curl_version():array();
            $properties=array_intersect_key($properties,array_flip(array('product_id','firmware_version','platform_kind','android_platform','product','firmware')));
            foreach(explode("\n",(string)@file_get_contents((string)getenv('FS_PREFIX').'/tmp/sysinfo.txt')) as $line) {
                if(preg_match('/^\s*(product_id|firmware_version|product|firmware)\s*=\s*(.*?)\s*$/i',$line,$match)) $properties[strtolower($match[1])]=trim($match[2]," \t\"'");
            }
            if(!self::write('debug_enabled',array('version'=>self::VERSION,'php'=>PHP_VERSION,'sapi'=>php_sapi_name(),'os'=>php_uname('s').' '.php_uname('r'),'curl'=>dub_get($cv,'version',''),'ssl'=>dub_get($cv,'ssl_version',''),'properties'=>$properties))) {
                $failure=self::$lastError;self::disable();self::$lastError=$failure;if(!$existed)@unlink($file);continue;
            }
            self::write('storage_selected',array('root_path'=>$volume['root'],'storage_paths'=>self::$scan['volumes']));
            foreach(array('/system/build.prop','/vendor/build.prop') as $prop) {
                $values=array(); foreach(explode("\n",(string)@file_get_contents($prop)) as $line) {
                    $pair=explode('=',$line,2); if(count($pair)===2 && in_array(trim($pair[0]),array('ro.product.model','ro.product.device','ro.build.version.release','ro.build.version.sdk'),true)) $values[trim($pair[0])]=trim($pair[1]);
                }
                if($values) self::write('android_version',array('properties'=>$values));
            }
            self::snapshot(self::$tmp,true); self::$lastError='';return true;
        }
        return false;
    }
    static function disable() {
        self::write('debug_disabled');
        // Serialize with appenders, then make every process re-read the disabled flag.
        $lock=@fopen(self::$data.'/debug.lock','c'); if(!$lock || !@flock($lock,LOCK_EX)) { if($lock) fclose($lock); return false; }
        $old=self::settings();$off=!empty($old['network'])?array_merge($old,array('enabled'=>false)):array('enabled'=>false);
        try { dub_write(self::$data.'/debug.json',$off,true); }
        catch(Exception $e) { flock($lock,LOCK_UN);fclose($lock);return false; }
        flock($lock,LOCK_UN);fclose($lock); dub_sync(); if(!empty($old['network']))DubNetworkJournal::kick();return true;
    }
    static function resumeSelected() {
        // Rebind the chosen mount at worker startup: device numbers may change
        // across reboot. During a live session rootAvailable remains strict.
        $s=self::settings();if(!empty($s['enabled']) && !empty($s['network'])){DubNetworkJournal::kick();return true;}if(!empty($s['enabled']))return self::enable();return true;
    }
    static function safe($v,$key='',$depth=0) {
        if($depth>5) return '[depth]';
        if($key==='missing' && is_array($v)) { $out=array();foreach(array_slice($v,0,20) as $name)if(is_string($name) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D',$name))$out[]=$name;return $out; }
        if(preg_match('/token|cookie|password|secret|authorization|csrf|title|subtitle|caption|device_id|station_active|display_login/i',$key)) return '[omitted]';
        if(is_array($v)) { $out=array();$n=0;foreach($v as $k=>$item) { if(++$n>80)break; $k=(string)$k;if(!preg_match('/^[A-Za-z0-9_.-]{0,64}$/D',$k))continue; $out[$k]=self::safe($item,$k,$depth+1); }return $out; }
        if(is_bool($v) || is_int($v) || is_float($v) || $v===null) return $v;
        $s=(string)$v;
        if($key==='range') return ($s==='' || $s==='none')?'none':(preg_match('/^bytes=[0-9]{0,10}-[0-9]{0,10}$/D',$s)?$s:'invalid');
        if(strpos($s,'://')!==false || preg_match('/(?:^|_)(?:url|uri|path)$/i',$key)) return '[location sha256='.substr(hash('sha256',$s),0,16).']';
        $keys=array('platform','version','php','sapi','os','curl','ssl','command','code','format','codec','audio_track.0.codec','error_kind','phase','state','decoder','stage','failure','error','product','firmware','product_id','firmware_version','protocol_version','protocol','mode','class','file','sha256','host','player_state','playback_state','command_status','handoff_result','phase','socket_state','backend','stream_state','dns_state','handoff_result','local_code','scenario_code','login_state','method','ro.product.model','ro.product.device','ro.build.version.release','ro.build.version.sdk','engine','action','source','player_type','buffering');
        $functions=array('json_encode','json_decode','curl_init','curl_exec','openssl_random_pseudo_bytes','hash_hmac','gzcompress','flock','mb_convert_encoding','stream_socket_client','mb_substr','CURLOPT_PROGRESSFUNCTION');
        if(in_array($key,$keys,true) || (is_numeric($key) && in_array($s,$functions,true)) || preg_match('/^-?[0-9]+(?:\.[0-9]+)?$/D',$s)) {
            $s=(string)substr($s,0,160); return preg_match('/^[A-Za-z0-9_.:+ ()\/-]*$/D',$s)?$s:'[omitted]';
        }
        return '[omitted]';
    }
    static function write($event,$fields=array()) {
        $allowed=array('music10_format','music10_cover_osd','external_cover_published','external_cover_error','external_cover_release','station_discovery','music10','debug_enabled','debug_disabled','storage_selected','preflight','service_launch','service_start','service_exit','service_fatal','request_queued','bridge_event','dune_probe','dune_command','dune_error','service_exception','ui_error','audio_prepare_error','handoff','hls_start','hls_ready','hls_error','hls_request','hls_end','hls_playlist','native_state','status','radio_metadata_error','radio_logo_selected','radio_metadata_updated','queue_advance','stream_error','audio_request','audio_stream','music_stream_error','radio_source','music_sync_requested','music_sync_settled','music_transition','music_catch_up','music_wait_native_eof','startup_position_wait','station_state','music_transfer');
        if(!in_array($event,$allowed,true))return false;
        $s=self::settings();if(empty($s['enabled']))return false;
        if(!empty($s['network'])){$path=DubNetworkJournal::spool($s);}
        else{
            if(!self::rootAvailable($s))return false;
            $folder=self::folder($s);$path=$folder.'/'.self::LOG;
            if(!is_dir($folder) || is_link($folder) || is_link($path))return false;
        }
        $safe=self::safe($fields);$encoded=json_encode($safe);if($encoded===false)return false;
        $lock=@fopen(self::$data.'/debug.lock','c');if(!$lock)return false;
        if(!@flock($lock,LOCK_EX|LOCK_NB)){fclose($lock);return false;}
        $current=self::settings();
        if(empty($current['enabled']) || dub_get($current,'session')!==dub_get($s,'session')){flock($lock,LOCK_UN);fclose($lock);return false;}
        $now=microtime(true);$metaPath=self::$tmp.'/debug-rate.json';$meta=dub_read($metaPath);
        if(dub_get($meta,'session')!==$s['session'])$meta=array('session'=>$s['session'],'events'=>array());
        $key=$event.':'.(string)dub_get($safe,'code',dub_get($safe,'command',''));
        $last=dub_get(dub_get($meta,'events',array()),$key,array());$signature=sha1($encoded);
        $interval=in_array($event,array('status','dune_probe'),true)?60:30;
        if($signature===dub_get($last,'hash') && $now-(float)dub_get($last,'at',0)<$interval){flock($lock,LOCK_UN);fclose($lock);return true;}
        if($now-(float)dub_get($meta,'window',0)>=1){$meta['window']=$now;$meta['count']=0;}
        if((int)dub_get($meta,'count',0)>=6 && !in_array($event,array('service_fatal','dune_error','audio_prepare_error','hls_error','stream_error','handoff','radio_source','station_state','native_state','music_transfer','music10_format'),true)){flock($lock,LOCK_UN);fclose($lock);return true;}
        $meta['count']=(int)dub_get($meta,'count',0)+1;
        $meta['events'][$key]=array('hash'=>$signature,'at'=>$now);
        if(count($meta['events'])>80)$meta['events']=array_slice($meta['events'],-60,null,true);
        $record=array('time'=>gmdate('c'),'version'=>self::VERSION,'event'=>$event,'fields'=>$safe);
        $line=json_encode($record);$ok=is_string($line) && self::appendFile($path,$line."\n");
        try{dub_write($metaPath,$meta);}catch(Exception $e){}
        flock($lock,LOCK_UN);fclose($lock);if(!empty($s['network']))DubNetworkJournal::kick();return $ok;
    }
    static function shutdown() {
        $e=error_get_last();if(!$e || !in_array($e['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR),true))return;
        $code='PHP_FATAL';$missing='';
        if(preg_match('/undefined function ([A-Za-z0-9_]+)\(/i',$e['message'],$m)){$code='PHP_FUNCTION_MISSING';$missing=$m[1];}
        self::write('service_fatal',array('code'=>$code,'file'=>basename($e['file']),'line'=>$e['line'],'missing'=>array($missing)));
    }
    static function writeAll($f,$text) {
        $at=0;$length=strlen($text);
        while($at<$length) { $n=@fwrite($f,substr($text,$at));if($n===false || $n===0)return false;$at+=$n; }
        return true;
    }
    static function appendFile($path,$line) {
        if(strlen($line)>2048)return false;
        clearstatcache();$size=@filesize($path);
        if($size!==false && $size+strlen($line)>self::MAX_BYTES) {
            $f=@fopen($path,'rb');if(!$f)return false;
            if($size>131072)@fseek($f,-131072,SEEK_END);
            if($size>131072)fgets($f,2048);
            $tail=stream_get_contents($f,131072);fclose($f);
            $f=@fopen($path,'wb');if(!$f)return false;
            $ok=self::writeAll($f,"{\"event\":\"older_entries_removed\"}\n".(string)$tail);fclose($f);if(!$ok)return false;
        }
        $f=@fopen($path,'ab');if(!$f)return false;
        $ok=self::writeAll($f,$line);$flushed=@fflush($f);fclose($f);return $ok && $flushed;
    }
    static function errorMessage() {
        $code=self::$lastError!==''?self::$lastError:'USB_WRITE';
        $messages=array('LOG_FOLDER_UNAVAILABLE'=>'Выбранная папка журнала недоступна. Подключите накопитель или выберите другую папку.', 'USB_NOT_FOUND'=>'Не найден подключённый накопитель. Откройте его в «Источниках» и повторите.',
            'USB_FOLDER'=>'Не удалось создать или открыть каталог Alice на накопителе.',
            'USB_LINK'=>'Каталог Alice или файл журнала является символической ссылкой.',
            'USB_OPEN'=>'Не удалось открыть файл Alice/yandex_dune_bridge.log для записи.',
            'USB_WRITE'=>'Не удалось записать данные в файл журнала. Проверьте свободное место и доступ для записи.',
            'USB_FLUSH'=>'Не удалось завершить запись файла журнала.',
            'USB_READ'=>'Не удалось прочитать журнал при ограничении его размера.',
            'USB_CHANGED'=>'Путь накопителя изменился или стал недоступен после обнаружения.',
            'SESSION_CHANGED'=>'Не удалось подтвердить включение отладки: изменились настройки или доступ к накопителю.',
            'CONFIG_WRITE'=>'Не удалось сохранить настройки отладки во внутреннем хранилище плагина.',
            'LOCK_OPEN'=>'Не удалось открыть служебный файл блокировки во внутреннем хранилище плагина.',
            'LOCK_BUSY'=>'Служебный файл журнала занят другим процессом. Повторите включение.');
        return 'Не удалось включить отладку. '.dub_get($messages,$code,$messages['USB_WRITE']).' Найдено путей к накопителям: '.(int)dub_get(self::$scan,'volumes',0).'. Код: '.$code.'.';
    }
    static function exception($event,$e,$fields=array()) {
        if(!self::enabled())return;
        $code=$e->getMessage();if(!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,79}$/D',$code))$code='unclassified';
        $fields['code']=$code;$fields['class']=get_class($e);$fields['file']=basename($e->getFile());$fields['line']=$e->getLine();
        if($e instanceof DubHttpException) { $fields['http_status']=$e->status;$fields['curl_code']=$e->curlCode; }
        self::write($event,$fields);
    }
    static function snapshot($tmp,$force=false) {
        if(!self::enabled())return;
        $s=dub_read($tmp.'/status.json');$out=array();
        foreach(array('service','account','local_connected','cloud_connected','local_code','stage','failure','format','decoder','handoff_result') as $k)$out[$k]=dub_get($s,$k);
        $out['runtime_probe']=array_intersect_key(dub_get($s,'runtime_probe',array()),array_flip(array('code','product','firmware','protocol','port')));
        $out['discovery']=array_intersect_key(dub_get($s,'discovery',array()),array_flip(array('backend','socket_state','stream_state','dns_state','socket_errno','packets','answers')));
        $out['launch']=array_intersect_key(dub_read($tmp.'/launch.json'),array_flip(array('code')));
        $out['missing']=dub_get($s,'stream_missing',array());
        self::write('status',$out);
    }
}
