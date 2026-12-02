import subprocess,threading,time,json,hashlib,sys,tempfile
from pathlib import Path
from http.server import ThreadingHTTPServer,BaseHTTPRequestHandler
root=Path(__file__).resolve().parents[1];home=root.parent
tool=Path('C:/Users/apogroms/OneDrive - TU Eindhoven/Documents/ChatGPT/Dunes software/.tools')
ffmpeg=tool/'gapless-encoding/ffmpeg.exe'
offline='--offline' in sys.argv
checks=[];requests=[]
def check(ok,name):
 assert ok,name
 checks.append(name)
with tempfile.TemporaryDirectory(prefix='http-',dir=home) as td:
 work=Path(td);assert work.resolve().is_relative_to(Path('C:/workspace'))
 wav=work/'source.wav';mp4=work/'source.mp4';native=work/'native.flac';mp3=work/'source.mp3'
 subprocess.run([str(ffmpeg),'-v','error','-f','lavfi','-i','anoisesrc=d=32:r=48000:seed=23','-ac','2','-c:a','pcm_s24le',str(wav)],check=True)
 for dest,args in [(mp4,['-strict','-2','-c:a','flac']),(native,['-c:a','flac']),(mp3,['-c:a','libmp3lame','-b:a','320k'])]:
  subprocess.run([str(ffmpeg),'-v','error','-i',str(wav),*args,str(dest)],check=True)
 payloads={'/mp4':mp4.read_bytes(),'/flac':native.read_bytes(),'/mp3':mp3.read_bytes()}
 class Handler(BaseHTTPRequestHandler):
  def log_message(self,*a):pass
  def do_GET(self):
   data=payloads.get(self.path,payloads['/flac']);rng=self.headers.get('Range','');a,z=map(int,rng.removeprefix('bytes=').split('-'));z=min(z,len(data)-1)
   requests.append((self.path,a,z))
   if self.path=='/ignored':self.send_response(200);body=data
   else:self.send_response(206);self.send_header('Content-Range',f'bytes {a}-{z}/{len(data)}');body=data[a:z+1]
   self.send_header('Content-Length',str(len(body)));self.end_headers()
   try:
    for k in range(0,len(body),65536):
     if k%262144==0:time.sleep(0.01)
     self.wfile.write(body[k:k+65536]);self.wfile.flush()
   except (BrokenPipeError,ConnectionResetError):pass
 server=ThreadingHTTPServer(('127.0.0.1',0),Handler);thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
 try:
  def command(rt,path,codec,dest,cancel=False):
   php=tool/rt/'php.exe';cmd=[str(php),'-d','extension_dir='+str(tool/rt/'ext')]
   for ext in ['mbstring','curl','openssl']:cmd+=['-d','extension=php_'+ext+'.dll']
   url=('file:'+str({'/mp4':mp4,'/flac':native,'/mp3':mp3}[path])) if offline else f'http://127.0.0.1:{server.server_port}'+path
   return cmd+[str(root/'tests/music_http300.php'),url,codec,str(dest)]+(['cancel'] if cancel else [])
  def pcm(p):return subprocess.check_output([str(ffmpeg),'-v','error','-i',str(p),'-f','md5','-'],text=True).strip()
  source_pcm=pcm(wav)
  for rt in ['php53','php']:
   for path,codec in [('/mp4','flac-mp4'),('/flac','flac'),('/mp3','mp3')]:
    dest=work/(rt+path.replace('/','-')+('.mp3' if codec=='mp3' else '.flac'));before=len(requests)
    proc=subprocess.Popen(command(rt,path,codec,dest),stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    first=proc.stdout.readline()
    while first.strip()=='' and proc.poll() is None:first=proc.stdout.readline()
    if not first.lstrip().startswith('{'):
     rest,err=proc.communicate(timeout=20);raise RuntimeError((rt,path,first,rest,err))
    ready=json.loads(first);plan=ready['plan']
    check(plan['preparation_bytes']<len(payloads[path])/2,rt+path+' readiness before half of source fetched')
    rest,err=proc.communicate(timeout=50);check(proc.returncode==0,(rt,path,err,rest));done=json.loads(rest.strip())
    check(done['sent']==plan['length'] and dest.stat().st_size==plan['length'],rt+path+' complete declared response length')
    if not offline:check(max(z-a+1 for _,a,z in requests[before:])<=1048576,rt+path+' read-ahead bounded to 1 MiB')
    if codec=='mp3':check(pcm(dest)==pcm(mp3),rt+' MP3 decoded PCM identity')
    else:check(pcm(dest)==source_pcm,rt+path+' decoded 24bit stereo PCM identity')
   dest=work/(rt+'-cancel.flac');proc=subprocess.run(command(rt,'/mp4','flac-mp4',dest,True),capture_output=True,text=True,timeout=30)
   lines=proc.stdout.splitlines();check(proc.returncode==0,(rt,'cancel',proc.stderr));p=json.loads(lines[0])['plan'];done=json.loads(lines[1]);check(done['sent']<p['length'] and done['downloaded']<=1048576,rt+' cancellation stops read-ahead')
   if not offline:
    proc=subprocess.run(command(rt,'/ignored','flac',work/'bad'),capture_output=True,text=True,timeout=20)
    check(proc.returncode!=0 and not (work/'bad').exists(),rt+' ignored Range rejected before audio launch')
 finally:server.shutdown();server.server_close()
 report=dict(passed=True,network_tested=not offline,network_limitation='PHP curl could not connect to loopback fixture: error 7' if offline else None,checks=checks,request_count=len(requests),fixture_bytes={k:len(v) for k,v in payloads.items()},pcm=source_pcm,hardware_tested=False)
 (home/'http-validation.json').write_text(json.dumps(report,indent=2))
 print(json.dumps(report))
