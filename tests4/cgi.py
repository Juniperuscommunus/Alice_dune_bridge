"""Real CGI entry points, private 512-slot queues and radio HLS proxy.
The upstream is a local HTTP proxy fixture, never a Station or real radio CDN.
"""
from pathlib import Path
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
import os,subprocess,tempfile,json,time,threading,hashlib
root=Path(__file__).resolve().parents[1];cgi=os.environ['PHP_CGI'];checks=[]
def check(ok,why):
    checks.append(dict(test=why,passed=bool(ok)))
    assert ok,why
segment=b'\xff\xf1\x50\x80\x01\x7f\xfc'+b'x'*200
class Proxy(BaseHTTPRequestHandler):
    def log_message(self,*a):pass
    def do_GET(self):
        status=403 if 'expired' in self.path else 200
        if 'master' in self.path:body=b'#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=128000\nstream.m3u8\n'
        elif 'stream.m3u8' in self.path:body=b'#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6,\npart.aac\n'
        else:body=segment
        self.send_response(status);self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
server=ThreadingHTTPServer(('127.0.0.1',0),Proxy);threading.Thread(target=server.serve_forever,daemon=True).start()
with tempfile.TemporaryDirectory(prefix='v4-cgi-')as td:
    prefix=Path(td);data=prefix/'data';tmp=prefix/'tmp';data.mkdir();tmp.mkdir()
    route=prefix/'config/plugins_data/yandex_dune_bridge';route.mkdir(parents=True)
    (route/'paths.json').write_text(json.dumps(dict(data=str(data),tmp=str(tmp))))
    def request(script,path,method='GET',remote='127.0.0.1'):
        env=dict(os.environ,FS_PREFIX=str(prefix),DUB_DATA=str(data),DUB_TMP=str(tmp),HD_HTTP_LOCAL_PORT='80',
          SCRIPT_FILENAME=str(root/'plugin/cgi'/script),REQUEST_METHOD=method,REDIRECT_STATUS='200',GATEWAY_INTERFACE='CGI/1.1',
          SERVER_PROTOCOL='HTTP/1.1',REMOTE_ADDR=remote,PATH_INFO=path,QUERY_STRING='',
          http_proxy=f'http://127.0.0.1:{server.server_port}',no_proxy='',NO_PROXY='')
        p=subprocess.run([cgi],env=env,input=b'',capture_output=True,timeout=20)
        check(p.returncode==0,'CGI exits normally: '+script)
        assert b'\r\n\r\n' in p.stdout,(p.stdout,p.stderr)
        return p.stdout.split(b'\r\n\r\n',1)
    qid='a'*32;slots=[f'{i+1:032x}'for i in range(512)]
    q=dict(id=qid,slots=slots,hifi=True,embedded_metadata=True,ext='bin',expires=int(time.time())+600)
    def saveq():(tmp/f'queue-{qid}.json').write_text(json.dumps(q))
    saveq();h,b=request('playlist.php',f'/{qid}.m3u')
    check(b.count(b'#EXTINF:')==512 and all(s.encode()in b for s in slots),'all 512 immutable music slots are served')
    check(b'#EXTINF:-1,\n'not in b and b.count(b'engine:3')==512,'nonempty captions and Hi-Fi flags')
    hh,bb=request('playlist.php',f'/{qid}.m3u','HEAD');check(not bb and f'Content-Length: {len(b)}'.encode()in hh,'HEAD playlist length agrees')
    q['hifi']=False;q['ext']='m3u8';saveq();h,b=request('playlist.php',f'/{qid}.m3u')
    check(b'engine:3'not in b and b'.m3u8|||dune_params|||'in b,'radio playlist always ordinary and preserves no-history flags')
    check(b'plugin_vod'not in b and b'enable_seek:0'not in b and b'show_in_recent:0'in b,'native playlist has no seek prohibition or history pollution')
    q['slots']=slots+['f'*32];saveq();h,b=request('playlist.php',f'/{qid}.m3u');check(b'Status: 410'in h,'oversized queue rejected')
    q['slots']=slots;q['expires']=int(time.time())-1;saveq();h,b=request('playlist.php',f'/{qid}.m3u');check(b'Status: 410'in h,'expired queue rejected')
    h,b=request('playlist.php',f'/{qid}.m3u',remote='192.0.2.1');check(b'Status: 403'in h,'queue not exposed to LAN')
    g='c'*32;leasefile=tmp/f'lease-{g}.json';lease=dict(url='http://radio.invalid/master.m3u8',codec='m3u8',expires=int(time.time())+600)
    leasefile.write_text(json.dumps(lease));h,b=request('audio.php',f'/{g}.m3u8')
    check(b'#EXTM3U'in b and b'http://127.0.0.1:80/'in b,'radio master fetched and rewritten through real CGI')
    child=b.decode().splitlines()[-1].split('/audio/')[-1];h,b=request('audio.php','/'+child)
    check(b'#EXTINF:6,'in b and b'.aac'in b,'media manifest and AAC segment leases produced')
    part=b.decode().splitlines()[-1].split('/audio/')[-1];h,b=request('audio.php','/'+part)
    check(b==segment,'radio encoded AAC bytes are unchanged by CGI without cover prefix')
    lease['url']='http://radio.invalid/expired.m3u8';leasefile.write_text(json.dumps(lease));h,b=request('audio.php',f'/{g}.m3u8')
    check(b'Status: 502'in h,'expired upstream does not become a successful audio response')
    error=json.loads((tmp/f'stream-error-{g}.json').read_text());check(error['http']==403,'real upstream 403 reaches source-recovery status file')
server.shutdown();server.server_close()
report=dict(passed=True,hardware_tested=False,checks=checks)
(root/'validation/CGI4.json').write_text(json.dumps(report,indent=2));print(json.dumps(report))
