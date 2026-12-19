"""Loopback HTTP tests of production PHP MP4-to-FLAC spooling. No Dune playback."""
from pathlib import Path
import hashlib,json,os,subprocess,tempfile,threading,time
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from urllib.parse import urlparse,parse_qs
SOURCE=Path(__file__).resolve().parents[1]
PROJECT=SOURCE.parents[1]
RUNTIME_SOURCE=Path(os.environ.get('M10_TEST_SOURCE',str(SOURCE)))
TESTED_FILES=['music10_progressive.php','music10_range_source.php','music10_io.php','mp4_flac.php','mp3_metadata.php']
for name in TESTED_FILES:assert (SOURCE/'plugin/lib'/name).read_bytes()==(RUNTIME_SOURCE/'plugin/lib'/name).read_bytes(),name
original_common=(SOURCE/'plugin/lib/common.php').read_text(encoding='utf-8')
runtime_common=(RUNTIME_SOURCE/'plugin/lib/common.php').read_text(encoding='utf-8')
adapter_common=original_common.replace('<?php','<?php\nrequire_once dirname(__FILE__).\'/../../tests10/windows_fs.php\';',1).replace('@rename($tmp, $path)','m10_test_rename($tmp, $path)')
assert runtime_common in (original_common,adapter_common),'Unexpected test-only production changes'
host_diagnostics=[]
FF=PROJECT/'.tools/gapless-encoding/ffmpeg.exe'
BASE=Path(r'C:/workspace/bridge10-progressive-tests');BASE.mkdir(exist_ok=True)
fixtures=BASE/'fixtures';fixtures.mkdir(exist_ok=True)
for name,signal in [('source','anoisesrc=d=32:r=48000:seed=23'),('changed','sine=frequency=880:sample_rate=48000:duration=32')]:
 p=fixtures/(name+'.mp4')
 if not p.exists():subprocess.run([str(FF),'-nostdin','-v','error','-f','lavfi','-i',signal,'-ac','2','-c:a','flac','-strict','-2',str(p)],check=True,timeout=45)
SOURCE_BYTES=(fixtures/'source.mp4').read_bytes();CHANGED_BYTES=(fixtures/'changed.mp4').read_bytes()
assert len(SOURCE_BYTES)>2097152
mode='healthy';codec='flac-mp4';requests=[];failed=False
class Handler(BaseHTTPRequestHandler):
 def log_message(self,*a):pass
 def do_GET(self):
  global failed
  u=urlparse(self.path);fresh=parse_qs(u.query).get('token',[''])[0]=='fresh'
  data=CHANGED_BYTES if mode=='changedplan' and fresh else SOURCE_BYTES
  if codec!='flac-mp4':data=(fixtures/('raw.'+codec)).read_bytes()
  a,b=self.headers['Range'].split('=')[1].split('-');start=int(a);end=min(int(b) if b else len(data)-1,len(data)-1)
  requests.append(dict(start=start,end=end,fresh=fresh))
  large=end-start+1>65536
  if ((mode in ('expired','changedrefresh','changedplan','changedcodec','noetag') and large and start>=1048576) or mode=='expiredfirst') and not fresh:
   self.send_response(403);self.send_header('Content-Length','0');self.end_headers();return
  if large and ((mode=='503' and not failed) or mode=='unavailable'):
   failed=True;self.send_response(503);self.send_header('Content-Length','0');self.end_headers();return
  tag='"version-2"' if (mode=='changedrefresh' and fresh) or (mode=='changed' and large and start>=1048576) else '"version-1"'
  if mode=='ignored' and large:
   self.send_response(200);self.send_header('Content-Length',str(len(data)));self.end_headers()
   try:self.wfile.write(data)
   except (ConnectionResetError,BrokenPipeError,ConnectionAbortedError):pass
   return
  self.send_response(206);self.send_header('Content-Length',str(end-start+1));self.send_header('Content-Range',f'bytes {start+(1 if mode=="wrongrange" and large else 0)}-{end}/{len(data)}')
  if mode!='noetag':self.send_header('ETag',tag)
  self.end_headers()
  if mode=='disconnect' and large and not failed:
   failed=True;self.wfile.write(data[start:start+100003]);self.wfile.flush();self.close_connection=True;return
  if mode=='concurrent' and large:time.sleep(.12)
  try:self.wfile.write(data[start:end+1])
  except (ConnectionResetError,BrokenPipeError,ConnectionAbortedError):pass
server=ThreadingHTTPServer(('127.0.0.1',0),Handler);threading.Thread(target=server.serve_forever,daemon=True).start()
def command(runtime,script,*args):
 folder='php53' if runtime=='PHP53' else 'php';binary=PROJECT/'.tools'/folder/'php.exe'
 return [str(binary),'-d','realpath_cache_size=0','-d','extension_dir='+str(binary.parent/'ext'),'-d','extension=php_curl.dll','-d','extension=php_openssl.dll','-d','extension=php_mbstring.dll',str(script),*map(str,args)]
def php(runtime,script,*args,timeout=45):
 if runtime=='PHP53':timeout=max(timeout,90)
 p=subprocess.run(command(runtime,script,*args),capture_output=True,timeout=timeout)
 assert p.returncode==0,(runtime,p.stdout,p.stderr)
 if p.stderr:host_diagnostics.append(dict(runtime=runtime,stderr=p.stderr.decode(errors='replace')))
 return p.stdout.decode(errors='replace')
def pcm(path):
 return subprocess.check_output([str(FF),'-nostdin','-v','error','-i',str(path),'-f','s32le','-acodec','pcm_s32le','-'],timeout=45)
identity={name:hashlib.sha256((SOURCE/'plugin/lib'/name).read_bytes()).hexdigest()for name in TESTED_FILES}
test_identity={name:hashlib.sha256((SOURCE/'tests10'/name).read_bytes()).hexdigest()for name in ['progressive8.py','progressive8.php','consumer.php']}
checkpoint=SOURCE/'tests10/PROGRESSIVE_FLAC8.partial.json'
rows=[];checkpoint_history=[]
if checkpoint.exists():
 previous=json.loads(checkpoint.read_text(encoding='utf-8'))
 if previous.get('source_sha256')==identity and previous.get('test_sha256')==test_identity and previous.get('host_only_rename_retry')==(runtime_common!=original_common):
  rows=previous['cases'];host_diagnostics=previous.get('host_diagnostics',[]);checkpoint_history=previous.get('checkpoint_history',[])
def save_checkpoint():
 checkpoint.write_text(json.dumps(dict(passed=False,hardware_tested=False,source_sha256=identity,test_sha256=test_identity,host_only_rename_retry=runtime_common!=original_common,host_diagnostics=host_diagnostics,checkpoint_history=checkpoint_history,cases=rows),indent=2)+'\n',encoding='utf-8')
try:
 expected_pcm=pcm(fixtures/'source.mp4');reference=BASE/'reference.flac';convert=BASE/'convert.php'
 convert.write_text('<?php require '+json.dumps(str(RUNTIME_SOURCE/'plugin/lib/mp4_flac.php').replace('\\','/'))+'; $p=new AliceMp4Flac();$p->convert($argv[1],$argv[2]);',encoding='utf-8')
 if reference.exists():reference.unlink()
 php('PHP84',convert,fixtures/'source.mp4',reference);expected=reference.read_bytes();assert pcm(reference)==expected_pcm
 (fixtures/'raw.flac').write_bytes(expected)
 if not (fixtures/'raw.mp3').exists():subprocess.run([str(FF),'-nostdin','-v','error','-i',str(fixtures/'source.mp4'),'-c:a','libmp3lame','-b:a','320k',str(fixtures/'raw.mp3')],check=True,timeout=45)
 for runtime in ['PHP84','PHP53']:
  for mode,codec in [('healthy','flac-mp4'),('503','flac-mp4'),('disconnect','flac-mp4'),('expired','flac-mp4'),('expiredfirst','flac-mp4'),('changedrefresh','flac-mp4'),('changedplan','flac-mp4'),('changedcodec','flac-mp4'),('noetag','flac-mp4'),('changed','flac-mp4'),('ignored','flac-mp4'),('wrongrange','flac-mp4'),('unavailable','flac-mp4'),('storage','flac-mp4'),('cancel','flac-mp4'),('resolvefail','flac-mp4'),('healthy','flac'),('healthy','mp3')]:
   if any(r['runtime']==runtime and r['case']==mode+'/'+codec for r in rows):continue
   requests.clear();failed=False
   with tempfile.TemporaryDirectory(prefix='case-',dir=BASE)as td:
    started=time.monotonic();print(runtime,mode+'/'+codec,'START',flush=True)
    out=php(runtime,RUNTIME_SOURCE/'tests10/progressive8.php',td,f'http://127.0.0.1:{server.server_port}/source',codec,mode)
    lines=[x for x in out.splitlines() if x.startswith('{')];assert lines,out;r=json.loads(lines[-1])
    r.update(runtime=runtime,case=mode+'/'+codec,requests=len(requests))
    if mode in ('healthy','503','disconnect','expired','expiredfirst'):
     assert r['ok'] and r['state']=='complete' and r['bytes']==r['length'],r
     target=expected if codec=='flac-mp4' else (fixtures/('raw.'+codec)).read_bytes()
     assert Path(r['file']).read_bytes()==target,r
     r['encoded_bytes_identical']=True
     if codec=='flac-mp4':
      assert pcm(Path(r['file']))==expected_pcm;r['PCM_identical']=True
      assert 0<r['first_ready']['bytes']<r['length'],r
      assert r['first_ready']['time']<10<r['logical_full_download_seconds'],r
     else:assert r['resolves']==1,r
     if mode in ('expired','expiredfirst'):assert r['resolves']==2,r
     if mode in ('503','disconnect'):assert r['retries']==1,r
    else:
     expected_code={'changedrefresh':'M10_SOURCE_CHANGED','changedplan':'M10_SOURCE_CHANGED','changedcodec':'M10_SOURCE_CHANGED','noetag':'M10_HTTP_403','changed':'M10_SOURCE_CHANGED','ignored':'M10_SOURCE_CHANGED','wrongrange':'M10_SOURCE_CHANGED','unavailable':'M10_NETWORK','storage':'M10_STORAGE','cancel':'M10_CANCELLED','resolvefail':'M10_AUTH_REQUIRED'}[mode]
     assert not r['ok'] and r['code']==expected_code,r
     if mode=='noetag':assert r['resolves']==1,r
     if r['file'] and Path(r['file']).exists():
      if mode=='storage':assert Path(r['file']).read_bytes()==b'existing file',r
      else:assert expected.startswith(Path(r['file']).read_bytes()),r
    r.pop('file',None);r['elapsed_seconds']=round(time.monotonic()-started,3);rows.append(r);save_checkpoint();print(runtime,r['case'],r['code'] or 'OK',r['elapsed_seconds'],flush=True)
 # Actual concurrent consumer must wait for more bytes, then receive every FLAC byte.
 mode='concurrent';codec='flac-mp4';requests.clear();failed=False
 with tempfile.TemporaryDirectory(prefix='reader-',dir=BASE)as td:
  producer=subprocess.Popen(command('PHP84',RUNTIME_SOURCE/'tests10/progressive8.php',td,f'http://127.0.0.1:{server.server_port}/source',codec,mode),stdout=subprocess.PIPE,stderr=subprocess.PIPE)
  statefile=Path(td)/('music10-'+'a'*32+'.json');deadline=time.monotonic()+15
  while time.monotonic()<deadline:
   try:s=json.loads(statefile.read_text())
   except (FileNotFoundError,PermissionError,json.JSONDecodeError):s={}
   if s.get('ready'):break
   time.sleep(.005)
  assert s.get('ready') and s.get('state')=='downloading',s
  reader=php('PHP84',RUNTIME_SOURCE/'tests10/consumer.php',td,Path(td)/'heard.flac');r=json.loads(reader)
  stdout,stderr=producer.communicate(timeout=30);assert producer.returncode==0,(stdout,stderr)
  assert r['complete'] and r['waits']>0 and (Path(td)/'heard.flac').read_bytes()==expected,r
  rows.append(dict(runtime='PHP84',case='concurrent-reader/flac-mp4',complete=True,waits=r['waits'],encoded_bytes_identical=True))
finally:save_checkpoint();server.shutdown();server.server_close()
report=dict(version='10.0.0-test10',passed=True,hardware_tested=False,host_only_rename_retry=runtime_common!=original_common,host_diagnostics=host_diagnostics,checkpoint_history=checkpoint_history,public_reader='v3.2.2',source_sha256=identity,test_sha256=test_identity,source_bytes=len(SOURCE_BYTES),output_bytes=len(expected),pcm_sha256=hashlib.sha256(expected_pcm).hexdigest(),cases=rows)
(SOURCE/'tests10/PROGRESSIVE_FLAC8.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print('Passed',len(rows),'loopback transport cases',flush=True)
