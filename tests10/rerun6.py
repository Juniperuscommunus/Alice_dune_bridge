from pathlib import Path
import subprocess,shutil,os,tempfile,json
root=Path(__file__).resolve().parents[1];project=root.parents[1];unit=Path(r'C:\workspace\bridge10-test6-unit');shutil.copytree(root,unit,dirs_exist_ok=True,ignore=shutil.ignore_patterns('dist10','__pycache__'))
report=json.loads((root/'tests10/RESULTS.json').read_text(encoding='utf-8'))
for row in report['results']:
 if row['passed']:continue
 php=project/'.tools'/('php53' if row.get('runtime')=='PHP53' else 'php')/'php.exe'
 args=[str(php),'-d','extension_dir='+str(php.parent/'ext')]
 for ext in ['mbstring','openssl','curl']:args+=['-d','extension=php_'+ext+'.dll']
 path=unit/('tests' if row['test'] in ['dialogs202.php','bridge_dialog209.php'] else 'tests10')/row['test']
 with tempfile.TemporaryDirectory(prefix='m10-rerun-',dir=r'C:\workspace\bridge10-test6-tmp')as td:
  p=subprocess.run(args+[str(path),td],capture_output=True,text=True,env=dict(os.environ,M10_PLAYER=row.get('mode','hifi')),timeout=60)
 row['previous_attempt']=dict(passed=row['passed'],output=row['output']);row['passed']=p.returncode==0;row['output']=p.stdout+p.stderr
 print(row.get('runtime'),row['test'],row.get('mode'),'PASS' if row['passed'] else row['output'],flush=True)
report['passed']=all(r['passed']for r in report['results'])
(root/'tests10/RESULTS.json').write_text(json.dumps(report,indent=2,ensure_ascii=False)+'\n',encoding='utf-8')
print('ALL_PASSED',report['passed'],flush=True)
