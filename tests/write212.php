<?php
require dirname(__FILE__).'/usb211.php';$beforeChecks=$checks;
// Model the Dune USB wrapper: ordinary read/write/append works, c+ and flock do not.
class LegacyUsb212 {
    public $context,$handle;
    public static $file='',$modes=array(),$locks=0,$quota=-1;
    function stream_open($path,$mode,$options,&$opened) {
        self::$modes[]=$mode;if(!in_array($mode,array('rb','wb','ab'),true))return false;
        $this->handle=fopen(self::$file,$mode);return $this->handle!==false;
    }
    function stream_write($s) { if(self::$quota===0)return 0;if(self::$quota>0)$s=substr($s,0,self::$quota);return fwrite($this->handle,$s); }
    function stream_read($n) { return fread($this->handle,$n); }
    function stream_seek($offset,$whence) { return fseek($this->handle,$offset,$whence)===0; }
    function stream_tell() { return ftell($this->handle); }
    function stream_eof() { return feof($this->handle); }
    function stream_stat() { return fstat($this->handle); }
    function url_stat($path,$flags) { return @stat(self::$file); }
    function stream_flush() { return fflush($this->handle); }
    function stream_close() { fclose($this->handle); }
    function stream_lock($op) { self::$locks++;return false; }
}
LegacyUsb212::$file=$dir.'/wrapper-journal.log';stream_wrapper_register('legacyusb212','LegacyUsb212');$url='legacyusb212://disk/journal.log';
check(@fopen($url,'c+b')===false,'old USB open mode fails in fixture');
$f=fopen($url,'ab');check(!@flock($f,LOCK_EX|LOCK_NB),'USB file lock unsupported in fixture');fclose($f);
LegacyUsb212::$locks=0;LegacyUsb212::$modes=array();
check(DubDebug::appendFile($url,"first\n"),'new logger writes on append-only compatible USB wrapper');
check(LegacyUsb212::$locks===0 && LegacyUsb212::$modes===array('ab'),'USB no longer requires flock or c+');
LegacyUsb212::$quota=3;check(DubDebug::appendFile($url,"partial writes are retried\n"),'partial writes are completed');
check(file_get_contents(LegacyUsb212::$file)==="first\npartial writes are retried\n",'append preserves earlier records');
LegacyUsb212::$quota=0;check(!DubDebug::appendFile($url,"no-space\n") && DubDebug::$lastError==='USB_WRITE','write failure has its own diagnostic code');
DubDebug::$scan=array('volumes'=>2);$message=DubDebug::errorMessage();
check(strpos($message,'USB_WRITE')!==false && strpos($message,'путей к накопителям: 2')!==false && strpos($message,'Не найден подключённый')===false,'found USB and write failure cannot be reported as no USB');
LegacyUsb212::$quota=-1;$f=fopen(LegacyUsb212::$file,'ab');fwrite($f,str_repeat("{\"event\":\"fixture\"}\n",500000));fclose($f);
check(DubDebug::appendFile($url,"last\n"),'size limiting works with rb/wb/ab only');clearstatcache();
check(filesize(LegacyUsb212::$file)<8*1024*1024 && LegacyUsb212::$locks===0,'bounded log never locks USB stream');
stream_wrapper_unregister('legacyusb212');
echo 'TOTAL '.($checks-$beforeChecks)." USB write 3.0.7 checks passed\n";
