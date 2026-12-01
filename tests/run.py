"""Run offline behavioral tests; requires PHP with curl, openssl and mbstring."""
from pathlib import Path
import argparse,subprocess,tempfile,sys
ROOT=Path(__file__).resolve().parent.parent
TESTS=('persistent_hifi.php','startup307.php','playback306.php','eof306.php','transitions305.php','cover_startup304.php','radio303.php','handoff310.php','player_close310.php','hls_aac310.php','hls_http310.php','diagnostics310.php')
def php_command(php):
    args=[str(php)]
    if sys.platform=='win32' and (Path(php).resolve().parent/'ext/php_openssl.dll').is_file():
        args+=['-n','-d','extension_dir='+str(Path(php).resolve().parent/'ext')]
        for name in ('openssl','mbstring','curl'):args+=['-d','extension=php_'+name+'.dll']
    return args
def run(php):
    command=php_command(php);failed=[]
    for path in sorted((ROOT/'plugin').rglob('*.php')):
        p=subprocess.run(command+['-l',str(path)],capture_output=True,text=True,encoding='utf-8',errors='replace')
        if p.returncode:print(p.stdout+p.stderr);failed.append(path.name)
    if failed:raise SystemExit(1)
    print('PHP syntax: OK')
    for name in TESTS:
        with tempfile.TemporaryDirectory(prefix='alice-test-') as td:
            p=subprocess.run(command+[str(ROOT/'tests'/name),td],capture_output=True,text=True,encoding='utf-8',errors='replace')
            print(name+': '+('PASS' if not p.returncode else 'FAIL'))
            print((p.stdout+p.stderr).strip())
            if p.returncode:failed.append(name)
    if failed:raise SystemExit(1)
    print('All offline tests passed')
if __name__=='__main__':
    ap=argparse.ArgumentParser();ap.add_argument('--php',required=True);run(ap.parse_args().php)
