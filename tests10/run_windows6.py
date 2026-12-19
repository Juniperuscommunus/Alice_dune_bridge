from pathlib import Path
import subprocess,tempfile,os,json,sys,hashlib,time,shutil
root=Path(__file__).resolve().parents[1]
reportroot=root;project=root.parents[1]
root=Path(os.environ.get('M10_TEST_ROOT',r'C:\workspace\bridge10-test10-unit'))
if root!=reportroot:shutil.copytree(reportroot,root,dirs_exist_ok=True,ignore=shutil.ignore_patterns('dist10','__pycache__'))
host_retry=os.environ.get('M10_TEST_RENAME_RETRY')=='1'
if host_retry:
 assert root!=reportroot,'Never patch the production common.php for host tests'
 common=root/'plugin/lib/common.php'
 source=common.read_text(encoding='utf-8')
 source=source.replace('<?php',"<?php\nrequire_once dirname(__FILE__).'/../../tests10/windows_fs.php';",1).replace('@rename($tmp, $path)','m10_test_rename($tmp, $path)')
 common.write_text(source,encoding='utf-8')
def input_snapshot():
 return {p.relative_to(root).as_posix():hashlib.sha256(p.read_bytes()).hexdigest()
         for folder in ['plugin','tests','tests10'] for p in (root/folder).rglob('*')
         if p.is_file() and p.suffix in ('.php','.jpg')}
inputs_before=input_snapshot()
tmpbase=Path(r'C:\workspace\bridge10-test10-tmp');tmpbase.mkdir(exist_ok=True)
rows=[]
for runtime,folder,extprefix in [('PHP53','php53','php_'),('PHP84','php','php_')]:
 php=project/'.tools'/folder/'php.exe'
 args=[str(php),'-d','realpath_cache_size=0','-d','extension_dir='+str(php.parent/'ext')]
 for ext in ['mbstring','openssl','curl']:args+=['-d','extension='+extprefix+ext+'.dll']
 version=subprocess.run(args+['-v'],capture_output=True,text=True).stdout.splitlines()[0]
 for f in sorted((root/'plugin').rglob('*.php')):
  p=subprocess.run(args+['-l',str(f)],capture_output=True,text=True,timeout=15);rows.append(dict(runtime=runtime,kind='syntax',test=f.relative_to(root).as_posix(),passed=p.returncode==0,output=p.stdout+p.stderr))
 print(runtime,'syntax completed',flush=True)
 names=['portable6.php','format6.php','format8.php','receipt8.php','playlist9.php','opening10.php','json.php'] if runtime=='PHP53' else ['engine.php','controls.php','cache.php','discovery.php','artwork5.php','artwork6.php','player6.php','format6.php','format8.php','receipt8.php','playlist9.php','opening10.php','json.php','dune_probe.php','dialogs202.php','bridge_dialog209.php','qr_login.php']
 for name in names:
  path=root/('tests' if name in ['json.php','dune_probe.php','dialogs202.php','bridge_dialog209.php','network319.php','qr_login.php'] else 'tests10')/name
  for mode in (['hifi','normal'] if name=='engine.php' else ['hifi']):
   print(runtime,name,mode,'START',flush=True)
   with tempfile.TemporaryDirectory(prefix='m10-v6-',dir=tmpbase) as td:
    try:p=subprocess.run(args+[str(path),td],capture_output=True,text=True,env=dict(os.environ,M10_PLAYER=mode),timeout=180)
    except subprocess.TimeoutExpired:p=subprocess.CompletedProcess(args,99,'','Test timed out on Windows host')
   rows.append(dict(runtime=runtime,kind='unit',test=name,mode=mode,passed=p.returncode==0,output=p.stdout+p.stderr));print(runtime,name,mode,'PASS' if not p.returncode else (p.stdout+p.stderr)[-3000:],flush=True)
 # Extensionless POSIX executability and process launch cannot be simulated by Windows.
immutable=['lib/music10_io.php','cgi/audio.php','lib/audio_cache.php','lib/mp4_flac.php','bin/music10.sh']
old=project/'bridge10-test5/source/plugin'
for name in immutable:
 ok=(old/name).read_bytes()==(root/'plugin'/name).read_bytes();rows.append(dict(kind='identity',test=name,passed=ok))
rows.append(dict(kind='source_snapshot',test='unchanged_inputs_during_run',passed=inputs_before==input_snapshot()))
passed=all(r['passed'] for r in rows)
report=dict(version='10.0.0-test10',passed=passed,hardware_tested=False,runtime='Windows PHP 5.3.29 x86 + PHP 8.4.28 x64',scope='PHP 5.3: all plugin syntax, read-only VOD/cover/control/firmware fixtures and JSON tests. PHP 8.4: full listed behavioral tests including 300 natural transitions in each decoder selection and Bridge-to-GUI image integration. Stateful PHP 5.3 tests could not run reliably on Windows: replacing an existing file via rename fails (storage_write); production Linux I/O was not altered to hide this host limitation. No physical Realtek decoder or television rendering verification. POSIX worker/layout and PCM transport results retained from earlier Linux baseline; not rerun here. Windows mountpoint fixture also excluded.',results=rows)
report['host_only_rename_retry']=host_retry
if host_retry:report['scope']+=' This run uses the explicit Windows-only rename retry adapter in the separate runtime copy; the production common.php is unchanged.'
(reportroot/'tests10/RESULTS.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
syntax=[r for r in rows if r.get('runtime')=='PHP53' and r['kind']=='syntax']
(reportroot/'tests10/PHP53_SYNTAX.json').write_text(json.dumps(dict(passed=all(r['passed'] for r in syntax),files=len(syntax),runtime='PHP 5.3.29 x86',results=syntax),indent=2),encoding='utf-8')
print(json.dumps(dict(passed=passed,checks=len(rows))),flush=True)
