"""Load the real worker and all production requires without a valid job or network."""
from pathlib import Path
import json,os,subprocess,tempfile
root=Path(__file__).resolve().parents[1];project=root.parents[1]
unit=Path(os.environ.get('M10_TEST_SOURCE',r'C:/workspace/bridge10-final-regression'))
assert (unit/'plugin/music10_worker.php').read_bytes()==(root/'plugin/music10_worker.php').read_bytes()
rows=[]
for runtime,folder in [('PHP53','php53'),('PHP84','php')]:
 binary=project/'.tools'/folder/'php.exe'
 args=[str(binary),'-d','realpath_cache_size=0','-d','extension_dir='+str(binary.parent/'ext')]
 for extension in ['curl','openssl','mbstring']:args+=['-d','extension=php_'+extension+'.dll']
 with tempfile.TemporaryDirectory(prefix='m10-worker-boot-',dir=r'C:/workspace')as td:
  env=dict(os.environ,DUB_DATA=td,DUB_TMP=td,DUB_AUDIO_JOB='invalid',DUB_MUSIC_KIND='audio',FS_PREFIX=td)
  p=subprocess.run(args+[str(unit/'plugin/music10_worker.php')],env=env,capture_output=True,timeout=60)
  assert p.returncode==2 and not p.stdout and not p.stderr,(runtime,p.returncode,p.stdout,p.stderr)
  assert not list(Path(td).rglob('*')),'An invalid job must not create files'
 rows.append(dict(runtime=runtime,passed=True,test='actual_worker_requires_and_invalid_job',network_used=False));print(runtime,'worker entry OK',flush=True)
(root/'tests10/WORKER_BOOT8.json').write_text(json.dumps(dict(passed=True,hardware_tested=False,results=rows),indent=2)+'\n',encoding='utf-8')
