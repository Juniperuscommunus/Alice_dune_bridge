"""Offline decoder fixture. FFmpeg runs only on the laptop, never in the plugin."""
from pathlib import Path
import subprocess,tempfile,json,os,hashlib
root=Path(__file__).resolve().parents[1];project=root.parents[1];ff=project/'.tools/gapless-encoding/ffmpeg.exe';rows=[]
with tempfile.TemporaryDirectory(prefix='m10-flac-',dir=r'C:\workspace\bridge10-test6-tmp')as td:
 base=Path(td);src=base/'source.mp4'
 p=subprocess.run([str(ff),'-nostdin','-v','error','-f','lavfi','-i','sine=frequency=997:sample_rate=44100:duration=1','-c:a','flac','-strict','-2',str(src)],capture_output=True,timeout=45);assert p.returncode==0,p.stderr
 def pcm(file):
  p=subprocess.run([str(ff),'-nostdin','-v','error','-i',str(file),'-f','s16le','-acodec','pcm_s16le','-'],capture_output=True,timeout=45);assert p.returncode==0,p.stderr;return p.stdout
 expected=pcm(src);assert len(expected)==88200
 runner=base/'convert.php';runner.write_text('<?php require '+json.dumps(r'C:/workspace/bridge10-test6-unit/plugin/lib/mp4_flac.php')+'; $p=new AliceMp4Flac();$p->convert($argv[1],$argv[2]);',encoding='utf-8')
 for runtime,folder in [('PHP53','php53'),('PHP84','php')]:
  dest=base/(runtime+'.flac');p=subprocess.run([str(project/'.tools'/folder/'php.exe'),str(runner),str(src),str(dest)],capture_output=True,timeout=45)
  ok=p.returncode==0 and dest.is_file() and dest.read_bytes().startswith(b'fLaC') and pcm(dest)==expected
  row=dict(runtime=runtime,kind='offline',test='flac_mp4_php_remux',passed=ok,pcm_bytes=len(expected),pcm_sha256=hashlib.sha256(expected).hexdigest(),native_plugin_tools=False,output=(p.stdout+p.stderr).decode(errors='replace'));rows.append(row);print(row,flush=True)
report=json.loads((root/'tests10/RESULTS.json').read_text(encoding='utf-8'));report['results']=[r for r in report['results']if r['test']!='flac_mp4_php_remux']+rows;report['passed']=all(r['passed']for r in report['results']);(root/'tests10/RESULTS.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
assert report['passed']
p=subprocess.run([os.sys.executable,str(root/'build10.py')],capture_output=True,text=True,timeout=30);print(p.stdout,p.stderr,flush=True);assert p.returncode==0
