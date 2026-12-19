<?php
/* Test-host adapter only. Never copied into the installed plugin. Windows
 * scanners can temporarily deny replacement of an existing file. Preserve
 * replace semantics and contents; only retry the same OS operation. */
function m10_test_rename($from,$to) {
 $first=null;
 for($i=0;$i<20;$i++){
  if(@rename($from,$to)){
   if($i)fwrite(STDERR,json_encode(array('windows_rename_retry'=>$i,'first_error'=>$first))."\n");
   return true;
  }
  if($first===null){$e=error_get_last();$first=isset($e['message'])?$e['message']:'unknown';}
  usleep(20000);clearstatcache();
 }
 fwrite(STDERR,json_encode(array('windows_rename_failed'=>true,'first_error'=>$first))."\n");
 return false;
}
