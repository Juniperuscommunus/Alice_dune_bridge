import json,subprocess,threading,tempfile,hashlib,time,os
from pathlib import Path
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
root=Path(__file__).resolve().parents[1]
php=os.environ.get('PHP_BINARY','php')
fixtures=root/'tests10/generated';fixtures.mkdir(exist_ok=True)
source=fixtures/'source.wav'
subprocess.run(['ffmpeg','-y','-v','error','-f','lavfi','-i','anoisesrc=d=32:r=48000:seed=23','-ac','2','-c:a','pcm_s24le',str(source)],check=True)
for ext,args in [('flac',['-c:a','flac']),('mp4',['-strict','-2','-c:a','flac']),('mp3',['-c:a','libmp3lame','-b:a','320k'])]:
 subprocess.run(['ffmpeg','-y','-v','error','-i',str(source),*args,str(fixtures/('source.'+ext))],check=True)
req=[];mode='healthy';codec='flac';failed=False
class Handler(BaseHTTPRequestHandler):
 def log_message(self,*a):pass
 def do_GET(self):
  global failed
  data=(fixtures/('source.'+{'flac':'flac','flac-mp4':'mp4','mp3':'mp3'}[codec])).read_bytes()
  if mode=='redirect' and self.path=='/source':
   self.send_response(302);self.send_header('Location','/final');self.send_header('Content-Length','5');self.end_headers();self.wfile.write(b'moved');return
  start=int(self.headers['Range'].split('=')[1].split('-')[0]);req.append({'offset':start,'if_range':self.headers.get('If-Range')})
  if mode=='503' and not failed:
   failed=True;self.send_response(503);self.send_header('Content-Length','0');self.end_headers();return
  tag='"version-2"' if mode=='changed' and failed else '"version-1"'
  if mode=='ignored' and failed:
   self.send_response(200);self.send_header('Content-Length',str(len(data)));self.send_header('ETag',tag);self.end_headers()
   try:self.wfile.write(data)
   except (BrokenPipeError,ConnectionResetError):pass
   return
  end=min(len(data),start+262144) if mode=='capped' else len(data)
  self.send_response(206);self.send_header('Content-Length',str(end-start));self.send_header('Content-Range',f'bytes {start}-{end-1}/{len(data)}');self.send_header('ETag',tag);self.end_headers()
  if mode in ('disconnect','changed','ignored','slowresume') and not failed:
   failed=True;self.wfile.write(data[start:start+(1048576 if mode=='slowresume' else 200003)]);self.wfile.flush();self.close_connection=True;return
  if mode=='slowresume' and start:time.sleep(2.4)
  try:self.wfile.write(data[start:end])
  except (BrokenPipeError,ConnectionResetError):pass
server=ThreadingHTTPServer(('127.0.0.1',0),Handler);threading.Thread(target=server.serve_forever,daemon=True).start()
results=[]
def pcm(path):return hashlib.sha256(subprocess.check_output(['ffmpeg','-v','error','-i',str(path),'-f','s32le','-acodec','pcm_s32le','-'])).hexdigest()
try:
 for mode,codec in [('healthy','flac'),('healthy','mp3'),('healthy','flac-mp4'),('redirect','flac'),('capped','flac'),('503','flac'),('disconnect','flac'),('disconnect','mp3'),('changed','flac'),('ignored','flac')]:
  failed=False;req.clear()
  with tempfile.TemporaryDirectory(prefix='m10-net-') as td:
   result=subprocess.run([php,str(root/'tests10/transport.php'),td,f'http://127.0.0.1:{server.server_port}/source',codec],text=True,capture_output=True,timeout=40)
   assert result.returncode==0,(mode,codec,result.stderr,result.stdout)
   lines=[l for l in result.stdout.splitlines() if l.startswith('{')];assert lines,result.stdout;r=json.loads(lines[-1])
   r['case']=mode+'/'+codec;r['requests']=req.copy()
   if mode in ('changed','ignored'):
    assert not r['ok'] and r['code']=='M10_SOURCE_CHANGED',r
    assert r['bytes']==200003,'mismatched or ignored Range must not append a single new byte'
   else:
    assert r['ok'] and r['state']=='complete' and r['ready'] and r['bytes']==r['length'],r
    source=fixtures/('source.'+{'flac':'flac','flac-mp4':'mp4','mp3':'mp3'}[codec])
    assert pcm(r['file'])==pcm(source),'PCM changed'
    r['PCM_identical']=True
    if mode=='healthy' and codec!='flac-mp4':assert Path(r['file']).read_bytes()==source.read_bytes(),'native encoded bytes changed'
    if mode=='disconnect':assert req[1]['offset']==200003 and req[1]['if_range']=='"version-1"',req
    if mode=='503':assert len(req)==2 and r['retries']==1
   r.pop('file',None);results.append(r)
 # Real concurrent reader follows a growing disk spool through a resumed connection.
 mode='slowresume';codec='flac';failed=False;req.clear()
 with tempfile.TemporaryDirectory(prefix='m10-concurrent-') as td:
  producer=subprocess.Popen([php,str(root/'tests10/transport.php'),td,f'http://127.0.0.1:{server.server_port}/source',codec],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
  statefile=Path(td)/('music10-'+'a'*32+'.json');deadline=time.monotonic()+15
  while time.monotonic()<deadline:
   try: state=json.loads(statefile.read_text())
   except (FileNotFoundError,json.JSONDecodeError): state={}
   if state.get('ready'):break
   time.sleep(.01)
  assert state.get('ready') and state.get('state')=='downloading',state
  reader=subprocess.run([php,str(root/'tests10/consumer.php'),td,str(Path(td)/'heard.flac')],capture_output=True,text=True,timeout=20)
  out,err=producer.communicate(timeout=20);assert producer.returncode==0,(out,err)
  assert reader.returncode==0,(reader.stdout,reader.stderr)
  r=json.loads(reader.stdout);assert r['complete'] and r['waits']>0,r
  assert pcm(Path(td)/'heard.flac')==pcm(fixtures/'source.flac')
  results.append(dict(case='concurrent-reader/resume',PCM_identical=True,complete=True,waits=r['waits'],requests=req.copy()))
finally:server.shutdown();server.server_close()
(root/'tests10/transport_results.json').write_text(json.dumps({'passed':True,'hardware_tested':False,'cases':results},indent=2))
for r in results:print(json.dumps(r))
