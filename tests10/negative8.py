"""The new regression checks must reject the actual previous production code."""
from pathlib import Path
import os, subprocess, tempfile, json
root=Path(__file__).resolve().parents[1]
project=root.parents[1]
baseline=Path('C:/workspace/bridge10-test7-unit/plugin')
php=project/'.tools/php/php.exe'
args=[str(php),'-d','realpath_cache_size=0','-d','extension_dir='+str(php.parent/'ext')]
for ext in ['mbstring','openssl','curl']:args+=['-d','extension=php_'+ext+'.dll']
rows=[]
with tempfile.TemporaryDirectory(prefix='negative8-',dir='C:/workspace') as directory:
 base=Path(directory)
 for name,message in [('format8.php','MP3 downgrade bypassed lossless candidate'),('receipt8.php','fresh GUI reopen receipt rejected')]:
  script=base/name
  source=(root/'tests10'/name).read_text(encoding='utf-8')
  if name=='format8.php':source=source.replace("dirname(__FILE__).'/../plugin/lib/music10_format.php'",repr((baseline/'lib/music10_format.php').as_posix()))
  script.write_text(source,encoding='utf-8')
  destination=base/name.replace('.php','');destination.mkdir()
  p=subprocess.run(args+[str(script),str(destination)],env=dict(os.environ,M10_PLUGIN_ROOT=str(baseline)),capture_output=True,text=True,timeout=120)
  output=p.stdout+p.stderr
  rows.append(dict(test=name,baseline='10.0.0-test7',passed=p.returncode!=0 and message in output,exit_code=p.returncode,output=output))
report=dict(version='10.0.0-test10',passed=all(r['passed'] for r in rows),results=rows)
(root/'tests10/NEGATIVE_REGRESSIONS8.json').write_text(json.dumps(report,indent=2)+'\n',encoding='utf-8')
print(json.dumps(report),flush=True)
assert report['passed']
