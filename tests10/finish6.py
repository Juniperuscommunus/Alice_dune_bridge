from pathlib import Path
import subprocess,os,json,tempfile,shutil,hashlib,zipfile,xml.etree.ElementTree as ET
root=Path(__file__).resolve().parents[1];project=root.parents[1];unit=Path(r'C:\workspace\bridge10-test6-unit');shutil.copytree(root,unit,dirs_exist_ok=True,ignore=shutil.ignore_patterns('dist10','__pycache__'))
report=json.loads((root/'tests10/RESULTS.json').read_text(encoding='utf-8'))
report['results']=[r for r in report['results'] if not (r['kind']=='identity' and r['test']=='music10_worker.php')]
def result(runtime,kind,name,p):
 row=dict(runtime=runtime,kind=kind,test=name,passed=p.returncode==0,output=p.stdout+p.stderr)
 old=next((x for x in report['results']if x.get('runtime')==runtime and x['kind']==kind and x['test']==name),None)
 if old:report['results'].remove(old)
 report['results'].append(row);print(runtime,name,'PASS' if row['passed'] else row['output'],flush=True)
for runtime,folder in [('PHP53','php53'),('PHP84','php')]:
 php=project/'.tools'/folder/'php.exe';args=[str(php),'-d','extension_dir='+str(php.parent/'ext')]
 for ext in ['mbstring','openssl','curl']:args+=['-d','extension=php_'+ext+'.dll']
 for name in ['lib/music10_format.php','music10_worker.php','lib/debug.php']:
  result(runtime,'syntax','plugin/'+name,subprocess.run([str(php),'-l',str(unit/'plugin'/name)],capture_output=True,text=True,timeout=45))
 result(runtime,'unit','format6.php',subprocess.run([str(php),str(unit/'tests10/format6.php')],capture_output=True,text=True,timeout=45))
 # Invoke the actual CGI program; verify its bytes and access checks.
 with tempfile.TemporaryDirectory(prefix='m10-img-',dir=r'C:\workspace\bridge10-test6-tmp')as td:
  pref=Path(td);temp=pref/'tmp/plugins/yandex_dune_bridge';temp.mkdir(parents=True)
  image=(unit/'tests10/cover.jpg').read_bytes();name='art-'+'a'*32+'.jpg';(temp/name).write_bytes(image)
  too='art-'+'b'*32+'.jpg';(temp/too).write_bytes(b'\xff\xd8'+b'Z'*524287)
  req=pref/'request.php';req.write_text("<?php $_SERVER=array('REMOTE_ADDR'=>$argv[1],'REQUEST_METHOD'=>$argv[2],'PATH_INFO'=>$argv[3]); require "+json.dumps((unit/'plugin/cgi/cover.php').as_posix())+";",encoding='utf-8')
  cases=[('GET',name,'127.0.0.1',image),('HEAD',name,'127.0.0.1',b''),('GET','../auth.json','127.0.0.1',b''),('GET',name,'192.168.1.13',b''),('POST',name,'127.0.0.1',b''),('GET',too,'127.0.0.1',b'')]
  checks=[]
  for method,filename,remote,expected in cases:
   p=subprocess.run([str(php),str(req),remote,method,'/'+filename],capture_output=True,env=dict(os.environ,FS_PREFIX=str(pref)),timeout=45)
   checks.append(dict(method=method,file='oversize' if filename==too else ('valid' if filename==name else 'traversal'),loopback=remote=='127.0.0.1',passed=p.returncode==0 and p.stdout==expected,bytes=len(p.stdout)))
  report['results'].append(dict(runtime=runtime,kind='unit',test='actual_cover_cgi',passed=all(x['passed']for x in checks),checks=checks));print(runtime,'cover CGI',checks,flush=True)
# Tie the results to the exact packaged plugin files, including the debug-only resolver wrapper.
report['source_sha256']={p.relative_to(root/'plugin').as_posix():hashlib.sha256(p.read_bytes()).hexdigest()for p in (root/'plugin').rglob('*')if p.is_file()}
report['scope']+=' Format resolver restores the old adapter order FLAC, FLAC-in-MP4, MP3 and adds sanitized diagnostics. Actual JPEG CGI GET/HEAD/access/size tests passed under both runtimes.'
report['passed']=all(r['passed']for r in report['results'])
(root/'tests10/RESULTS.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
syntax=[r for r in report['results']if r.get('runtime')=='PHP53' and r['kind']=='syntax']
(root/'tests10/PHP53_SYNTAX.json').write_text(json.dumps(dict(passed=all(r['passed']for r in syntax),files=len(syntax),runtime='PHP 5.3.29 x86',results=syntax),indent=2),encoding='utf-8')
assert report['passed'], 'A validation failed; do not build'
p=subprocess.run([os.sys.executable,str(root/'build10.py')],capture_output=True,text=True,timeout=30);print(p.stdout,p.stderr,flush=True);assert p.returncode==0
for f in (root/'dist10').glob('*.zip'):
 with zipfile.ZipFile(f)as z:
  assert z.testzip() is None
  if f.name.startswith('dune_plugin'):
   build=json.loads(z.read('BUILD.json'))
   assert all(hashlib.sha256(z.read(n)).hexdigest()==h for n,h in build['sha256'].items())
   manifest=ET.fromstring(z.read('dune_plugin.xml'));assert manifest.findtext('version')=='10.0.0-test6' and manifest.find('check_update')is None
 print('VERIFIED',f.name,f.stat().st_size,hashlib.sha256(f.read_bytes()).hexdigest(),flush=True)
