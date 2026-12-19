"""Real PHP-CGI contract for the long native music queue. No Dune/account."""
from pathlib import Path
import os,subprocess,tempfile,json,time,shutil,hashlib
root=Path(__file__).resolve().parents[1]
project=root.parents[1]
php=project/'.tools/php/php-cgi.exe'
checks=[]
def check(ok,name):
 checks.append({'test':name,'passed':bool(ok)})
 assert ok,name
with tempfile.TemporaryDirectory(prefix='playlist9-',dir='C:/workspace') as td:
 prefix=Path(td);tmp=prefix/'plugin-tmp';tmp.mkdir();data=prefix/'data';data.mkdir()
 # Run the CGI from the local scratch volume, as the other transport fixtures
 # do, rather than a redirected OneDrive directory.
 plugin=prefix/'plugin';shutil.copytree(root/'plugin',plugin)
 check(all(hashlib.sha256(p.read_bytes()).digest()==hashlib.sha256((plugin/p.relative_to(root/'plugin')).read_bytes()).digest() for p in (root/'plugin').rglob('*') if p.is_file()),'CGI copy matches package sources byte for byte')
 route=prefix/'config/plugins_data/yandex_dune_bridge';route.mkdir(parents=True)
 (route/'paths.json').write_text(json.dumps({'tmp':str(tmp),'data':str(data)}))
 qid='a'*32;slots=[f'{i+1:032x}' for i in range(512)]
 q={'id':qid,'slots':slots,'hifi':True,'embedded_metadata':True,'ext':'bin','expires':int(time.time())+600}
 diag=prefix/'diagnostic.php';error=prefix/'fatal.json'
 diag.write_text("<?php register_shutdown_function(function(){ $e=error_get_last(); if($e)file_put_contents("+repr(error.as_posix())+",json_encode($e)); });")
 # In genuine CGI mode this Windows PHP ignores command-line ini overrides.
 # PHPRC provides the native settings plus the host's dynamic extensions.
 ini=prefix/'host.ini'
 ini.write_text((plugin/'bin/php.ini').read_text()+'\nextension_dir="'+(php.parent/'ext').as_posix()+'"\nextension=php_mbstring.dll\nextension=php_openssl.dll\nextension=php_curl.dll\nauto_prepend_file="'+diag.as_posix()+'"\n')
 def request(method='GET',remote='127.0.0.1'):
  (tmp/f'queue-{qid}.json').write_text(json.dumps(q))
  env=dict(os.environ,PHPRC=str(ini),FS_PREFIX=str(prefix),HD_HTTP_LOCAL_PORT='80',SCRIPT_FILENAME=(plugin/'cgi/playlist.php').as_posix(),REQUEST_METHOD=method,REDIRECT_STATUS='200',GATEWAY_INTERFACE='CGI/1.1',SERVER_PROTOCOL='HTTP/1.1',REMOTE_ADDR=remote,PATH_INFO=f'/{qid}.m3u',QUERY_STRING='')
  p=subprocess.run([str(php),'-c',str(plugin/'bin/php.ini'),'-d','auto_prepend_file='+diag.as_posix(),'-d','realpath_cache_size=0','-d','extension_dir='+str(php.parent/'ext'),'-d','extension=php_mbstring.dll','-d','extension=php_openssl.dll','-d','extension=php_curl.dll'],env=env,input=b'',capture_output=True,timeout=30)
  if p.returncode:raise RuntimeError((p.returncode,p.stdout,p.stderr,error.read_text() if error.exists() else 'no PHP fatal diagnostic'))
  check(p.returncode==0,'CGI exits normally')
  return p.stdout.split(b'\r\n\r\n',1)
 h,b=request();check(b.startswith(b'#EXTM3U\n') and b'Status: 410' not in h,'actual 512-slot queue is accepted')
 check(b.count(b'#EXTINF:')==512 and all(s.encode() in b for s in slots),'all immutable slot URLs reach native player')
 check(b.count(b'#EXTINF:-1,\n')==0,'native queue has no empty title or whitespace workaround')
 check(b.count(b'engine:3')==512 and b.count(b'show_in_recent:0')==512,'Hi-Fi and history flags survive CGI')
 check(b'plugin_vod' not in b and b'enable_seek:0' not in b,'native music has no VOD or seek prohibition')
 hh,bb=request('HEAD');check(bb==b'' and f'Content-Length: {len(b)}'.encode() in hh,'HEAD agrees with GET')
 q['hifi']=False;h,b=request();check(b.count(b'#EXTINF:')==512 and b'engine:3' not in b,'ordinary player receives same full queue')
 q['ext']='flac';h,b=request();check(b'.flac|||dune_params|||' in b,'legacy direct FLAC suffix accepted')
 q['slots']=slots+['f'*32];h,b=request();check(b'Status: 410' in h and not b,'oversized queue rejected')
 q['slots']=slots;q['expires']=int(time.time())-1;h,b=request();check(b'Status: 410' in h,'expired queue rejected')
 h,b=request(remote='192.0.2.1');check(b'Status: 403' in h,'LAN requests cannot read private queue')
result=dict(passed=True,hardware_tested=False,checks=checks)
(root/'tests10/PLAYLIST_CGI9.json').write_text(json.dumps(result,indent=2)+'\n')
print(json.dumps(result),flush=True)
