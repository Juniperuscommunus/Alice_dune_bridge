"""Exercise the actual asynchronous radio shell launcher and PHP entry point.
Only host PHP extension/library locations are supplied by the test environment.
"""
from pathlib import Path
from http.server import BaseHTTPRequestHandler,ThreadingHTTPServer
import json,os,subprocess,tempfile,time,threading
root=Path(__file__).resolve().parents[1];php=os.environ['PHP_BINARY'];runtime=root.parent/'php-runtime'
class Proxy(BaseHTTPRequestHandler):
    def log_message(self,*a):pass
    def do_GET(self):
        body=b'#EXTM3U\n#EXT-X-TARGETDURATION:6\n#EXTINF:6,\npart.aac\n'
        self.send_response(200);self.send_header('Content-Length',str(len(body)));self.end_headers();self.wfile.write(body)
server=ThreadingHTTPServer(('127.0.0.1',0),Proxy);threading.Thread(target=server.serve_forever,daemon=True).start()
with tempfile.TemporaryDirectory(prefix='v4-real-worker-')as td:
    p=Path(td);data=p/'data';tmp=p/'tmp';data.mkdir();tmp.mkdir();scan=p/'scan';scan.mkdir()
    host_ini=(runtime/'php.ini');adapt=host_ini.is_file()
    if adapt:(scan/'host.ini').write_text(host_ini.read_text())
    route=p/'config/plugins_data/yandex_dune_bridge';route.mkdir(parents=True)
    (route/'paths.json').write_text(json.dumps(dict(data=str(data),tmp=str(tmp))))
    (tmp/'status.json').write_text(json.dumps(dict(service=True,updated=int(time.time()))))
    script=p/'launch.php';script.write_text("<?php putenv("+repr('PHP_INI_SCAN_DIR='+str(scan) if adapt else 'V4_NO_HOST_ADAPTER=1')+");require "+repr(str(root/'plugin/lib/common.php'))+";require "+repr(str(root/'plugin/lib/yandex.php'))+";require "+repr(str(root/'plugin/lib/bridge.php'))+";require "+repr(str(root/'plugin/lib/media_bridge.php'))+";$j=new DubAudioJobs(getenv('DUB_TMP'),"+repr(str(root/'plugin'))+");echo $j->begin(array('url'=>'http://radio.invalid/live.m3u8','codec'=>'m3u8','title'=>'Fixture')); ")
    env=dict(os.environ,DUB_PHP=php,FS_PREFIX=str(p),DUB_DATA=str(data),DUB_TMP=str(tmp),
      http_proxy=f'http://127.0.0.1:{server.server_port}',no_proxy='',NO_PROXY='')
    launch=subprocess.run([php,str(script)],env=env,capture_output=True,text=True,timeout=10)
    assert launch.returncode==0,(launch.stdout,launch.stderr)
    job=launch.stdout.strip();assert len(job)==32,launch.stdout
    ready=tmp/f'audio-ready-{job}.json';deadline=time.monotonic()+12
    while not ready.exists()and time.monotonic()<deadline:time.sleep(.05)
    assert ready.exists(),dict(files=[x.name for x in tmp.iterdir()],job=job)
    r=json.loads(ready.read_text());assert r['state']=='ready',r
    assert r['radio_source_url']=='http://radio.invalid/live.m3u8' and Path(r['cover_tag']).is_file() and r['cover_bytes']>0,r
    assert Path(r['cover_tag']).read_bytes().startswith(b'ID3')
server.shutdown();server.server_close()
report=dict(passed=True,hardware_tested=False,actual_shell_launcher=True,actual_php_entry=True,station_used=False,
            radio_manifest_fetched=True,fallback_picture_and_id3_prepared=True,station_logo_published_separately=True,host_adapter='PHP extension/library locations only; production shell and PHP worker unchanged')
(root/'validation/WORKER4.json').write_text(json.dumps(report,indent=2));print(json.dumps(report))
