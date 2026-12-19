from pathlib import Path
import subprocess,tempfile,os,json,sys
root=Path(__file__).resolve().parents[1];php=os.environ.get('PHP_BINARY','php');rows=[]
for f in sorted((root/'plugin').rglob('*.php')):
 p=subprocess.run([php,'-l',str(f)],capture_output=True,text=True);rows.append(dict(kind='syntax',test=str(f.relative_to(root)),passed=p.returncode==0,output=p.stdout+p.stderr))
for name in ['engine.php','controls.php','cache.php','compatibility.php','worker.php','discovery.php','artwork5.php','artwork6.php','player6.php','portable6.php','format6.php']:
 with tempfile.TemporaryDirectory(prefix='m10-unit-') as td:
  env=dict(os.environ,DUB_PHP=php);p=subprocess.run([php,str(root/'tests10'/name),td],capture_output=True,text=True,env=env,timeout=30)
 rows.append(dict(kind='unit',test=name,passed=p.returncode==0,output=p.stdout+p.stderr));print(name, 'PASS' if not p.returncode else p.stdout+p.stderr,flush=True)
# Retained account/UI/HTTP/discovery helpers must still work with the independent identity.
for name in ['json.php','dune_probe.php','dialogs202.php','bridge_dialog209.php','network319.php','qr_login.php']:
 with tempfile.TemporaryDirectory(prefix='m10-retained-') as td:
  p=subprocess.run([php,str(root/'tests'/name),td],capture_output=True,text=True,timeout=45)
 rows.append(dict(kind='retained',test=name,passed=p.returncode==0,output=p.stdout+p.stderr));print(name,'PASS' if not p.returncode else p.stdout+p.stderr,flush=True)
p=subprocess.run([sys.executable,str(root/'tests10/run_transport.py')],capture_output=True,text=True,env=dict(os.environ,PHP_BINARY=php),timeout=120)
rows.append(dict(kind='transport',test='run_transport.py',passed=p.returncode==0,output=p.stdout+p.stderr));print('transport', 'PASS' if not p.returncode else p.stdout+p.stderr,flush=True)
passed=all(r['passed'] for r in rows)
report=dict(version='10.0.0-test10',passed=passed,hardware_tested=False,runtime=subprocess.check_output([php,'-v'],text=True).splitlines()[0],results=rows)
(root/'tests10/RESULTS.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n')
print(json.dumps(dict(passed=passed,results=len(rows))));sys.exit(0 if passed else 1)
