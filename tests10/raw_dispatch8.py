"""Verify that the new dispatcher preserves the existing raw FLAC/MP3 transport."""
from pathlib import Path
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
from urllib.parse import urlparse,parse_qs
import json,os,subprocess,tempfile,threading
root=Path(__file__).resolve().parents[1];project=root.parents[1]
unit=Path(r'C:/workspace/bridge10-progressive-source');fixtures=Path(r'C:/workspace/bridge10-progressive-tests/fixtures')
for name in ['music10_io.php','music10_progressive.php']:assert (root/'plugin/lib'/name).read_bytes()==(unit/'plugin/lib'/name).read_bytes()
mode='healthy';codec='flac';failed=False;requests=[]
class Handler(BaseHTTPRequestHandler):
 def log_message(self,*a):pass
 def do_GET(self):
  global failed
  data=(fixtures/('raw.'+codec)).read_bytes();fresh=parse_qs(urlparse(self.path).query).get('token',[''])[0]=='fresh'
  at=int(self.headers['Range'].split('=')[1].split('-')[0]);requests.append(dict(at=at,fresh=fresh,if_range=self.headers.get('If-Range')))
  if (mode=='503' and not failed) or (mode=='expired' and failed and not fresh):
   failed=True;self.send_response(503 if mode=='503' else 403);self.send_header('Content-Length','0');self.end_headers();return
  tag='"version-2"' if mode=='changed' and failed else '"version-1"'
  if mode=='ignored' and failed:
   self.send_response(200);self.send_header('Content-Length',str(len(data)));self.send_header('ETag',tag);self.end_headers()
   try:self.wfile.write(data)
   except (ConnectionResetError,BrokenPipeError,ConnectionAbortedError):pass
   return
  end=min(len(data),at+262144) if mode=='capped' else len(data)
  self.send_response(206);self.send_header('Content-Length',str(end-at));self.send_header('Content-Range',f'bytes {at}-{end-1}/{len(data)}');self.send_header('ETag',tag);self.end_headers()
  if mode in ('disconnect','expired','changed','ignored') and not failed:
   failed=True;self.wfile.write(data[at:at+100003]);self.wfile.flush();self.close_connection=True;return
  try:self.wfile.write(data[at:end])
  except (ConnectionResetError,BrokenPipeError,ConnectionAbortedError):pass
server=ThreadingHTTPServer(('127.0.0.1',0),Handler);threading.Thread(target=server.serve_forever,daemon=True).start()
rows=[]
try:
 for runtime,folder in [('PHP84','php'),('PHP53','php53')]:
  binary=project/'.tools'/folder/'php.exe';args=[str(binary),'-d','realpath_cache_size=0','-d','extension_dir='+str(binary.parent/'ext')]
  for extension in ['curl','openssl','mbstring']:args+=['-d','extension=php_'+extension+'.dll']
  for codec in ['flac','mp3']:
   for mode in ['healthy','disconnect','expired','changed','ignored','capped','503']:
    failed=False;requests.clear()
    with tempfile.TemporaryDirectory(prefix='m10-raw-',dir=r'C:/workspace')as td:
     p=subprocess.run(args+[str(unit/'tests10/progressive8.php'),td,f'http://127.0.0.1:{server.server_port}/source',codec,mode],capture_output=True,timeout=90)
     assert p.returncode==0,(runtime,p.stdout,p.stderr)
     r=json.loads([x for x in p.stdout.decode(errors='replace').splitlines()if x.startswith('{')][-1])
     if mode in ('changed','ignored'):
      assert not r['ok'] and r['code']=='M10_SOURCE_CHANGED' and r['bytes']==100003,r
     else:
      assert r['ok'] and r['state']=='complete' and Path(r['file']).read_bytes()==(fixtures/('raw.'+codec)).read_bytes(),r
      assert r['resolves']==(2 if mode=='expired' else 1),r
      if mode in ('disconnect','expired'):assert requests[1]['at']==100003 and requests[1]['if_range']=='"version-1"',requests
     r.pop('file',None);r.update(runtime=runtime,case=mode+'/'+codec,passed=True,requests=requests.copy());rows.append(r)
     print(runtime,mode,codec,'OK',flush=True)
finally:server.shutdown();server.server_close()
(root/'tests10/RAW_DISPATCH8.json').write_text(json.dumps(dict(passed=True,hardware_tested=False,host_only_rename_retry=True,cases=rows),indent=2)+'\n',encoding='utf-8')
print('Passed',len(rows),'raw transport cases',flush=True)
