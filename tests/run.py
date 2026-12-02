"""Release 3.1.6 checks. Old from-zero/seek handoff replays are superseded by transitions315."""
from pathlib import Path
import argparse, json, subprocess, sys, tempfile
ROOT=Path(__file__).resolve().parent.parent
TESTS=('persistent_hifi.php','transitions315.php','transitions305.php','cover_startup304.php','eof306.php','radio303.php','mp3_metadata.php','music300.php','covers203.php','cover_worker203.php','external220.php','diagnostics310.php','regression316.php')
def php_command(php):
    args=[str(php)]
    if sys.platform=='win32' and (Path(php).resolve().parent/'ext/php_openssl.dll').is_file():
        args+=['-n','-d','extension_dir='+str(Path(php).resolve().parent/'ext')]
        for n in ('openssl','mbstring','curl'):args+=['-d','extension=php_'+n+'.dll']
    return args
def run(php,only=None):
    command=php_command(php);result={'version':'3.1.6','baseline':'attached 3.0.7','hardware':'not run','syntax':{},'tests':{}}
    if only:
        assert only in TESTS
        result=json.loads((ROOT/'validation/RESULTS_3.1.6.json').read_text(encoding='utf-8'))
    for path in sorted((ROOT/'plugin').rglob('*.php')):
        s=subprocess.run(command+['-l',str(path)],capture_output=True,text=True,errors='replace')
        result['syntax'][str(path.relative_to(ROOT))]=s.returncode==0
        if s.returncode:print(s.stdout+s.stderr)
    for n in (only,) if only else TESTS:
        with tempfile.TemporaryDirectory(prefix='alice315-') as td:
            s=subprocess.run(command+[str(ROOT/'tests'/n),td],capture_output=True,text=True,errors='replace')
        result['tests'][n]={'passed':s.returncode==0,'output':(s.stdout+s.stderr).strip()}
        print(n+': '+('PASS' if not s.returncode else 'FAIL'),flush=True)
        print((s.stdout+s.stderr).strip(),flush=True)
    result['passed']=all(result['syntax'].values()) and all(x['passed'] for x in result['tests'].values())
    (ROOT/'validation').mkdir(exist_ok=True)
    (ROOT/'validation/RESULTS_3.1.6.json').write_text(json.dumps(result,indent=2)+'\n',encoding='utf-8')
    if not result['passed']:raise SystemExit(1)
    print('All release checks passed',flush=True)
if __name__=='__main__':
    ap=argparse.ArgumentParser();ap.add_argument('--php',required=True);ap.add_argument('--only');args=ap.parse_args();run(args.php,args.only)
