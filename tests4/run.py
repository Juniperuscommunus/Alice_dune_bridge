from pathlib import Path
import subprocess,tempfile,os,json,sys
root=Path(__file__).resolve().parents[1];php=os.environ['PHP_BINARY'];rows=[]
def run(cmd,name,env=None,timeout=140):
 p=subprocess.run(cmd,capture_output=True,text=True,env=env,timeout=timeout)
 row=dict(test=name,passed=p.returncode==0,output=p.stdout+p.stderr);rows.append(row)
 print(name,'PASS' if row['passed'] else row['output'][-2500:],flush=True)
for p in sorted((root/'plugin').rglob('*.php')):run([php,'-l',str(p)],str(p.relative_to(root)))
for name in ['engine.php','controls.php','cache.php','compatibility.php','worker.php','discovery.php','artwork5.php','artwork6.php','player6.php','portable6.php','format6.php','format8.php','receipt8.php','playlist9.php','opening10.php']:
 for mode in (['hifi','normal'] if name=='engine.php' else ['hifi']):
  with tempfile.TemporaryDirectory(prefix='v4-test-') as td:run([php,str(root/'tests10'/name),td],name+' '+mode,dict(os.environ,DUB_PHP=php,M10_PLAYER=mode))
for folder,names in [('tests',['json.php','dune_probe.php','dialogs202.php','bridge_dialog209.php','qr_login.php']),('tests4',['radio319.php','radio_transport321.php','radio303.php','routing.php','ui.php'])]:
 for name in names:
  if not (root/folder/name).exists():continue
  with tempfile.TemporaryDirectory(prefix='v4-test-') as td:run([php,str(root/folder/name),td],folder+'/'+name,dict(os.environ,DUB_PHP=php))
report=dict(version='4.0.0',passed=all(r['passed'] for r in rows),runtime=subprocess.check_output([php,'-v'],text=True).splitlines()[0],hardware_tested=False,results=rows)
(root/'validation/RESULTS4.json').write_text(json.dumps(report,indent=2,ensure_ascii=False))
print(json.dumps(dict(passed=report['passed'],checks=len(rows))),flush=True);sys.exit(0 if report['passed'] else 1)
