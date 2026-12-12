from pathlib import Path
import subprocess, tempfile, json, os, sys
ROOT=Path(__file__).resolve().parents[1]
SUITE=['startup319.php','radio319.php','journal318.php','transitions319.php','dialogs202.php','bridge_dialog209.php','mp3_metadata.php','covers203.php','cover_worker203.php','external220.php','music300.php','cover_early221.php','wave213.php','screensaver213.php','skip215.php','network319.php','transfer319.php','radio_wait320.php','radio_transport321.php','regressions319.php','recent319.php','optimization320.php','audio_diagnostic323.php']
def run():
    php=os.environ.get('PHP_BINARY','php'); rows=[]
    for p in sorted((ROOT/'plugin').rglob('*.php')):
        c=subprocess.run([php,'-l',str(p)],capture_output=True,text=True)
        rows.append(dict(kind='syntax',name=p.relative_to(ROOT).as_posix(),passed=c.returncode==0,output=c.stdout+c.stderr))
    for n in SUITE:
        with tempfile.TemporaryDirectory(prefix='dune319-',dir=str(ROOT.parent)) as td:
            c=subprocess.run([php,str(ROOT/'tests'/n),td],capture_output=True,text=True,timeout=180)
        rows.append(dict(kind='behavior',name=n,passed=c.returncode==0,output=c.stdout+c.stderr))
        print(n, 'PASS' if c.returncode==0 else c.stdout+c.stderr,flush=True)
    report=dict(version='3.2.3-test1',hardware='not run',runtime=subprocess.check_output([php,'-v'],text=True).splitlines()[0],passed=all(r['passed'] for r in rows),results=rows)
    (ROOT/'validation/RESULTS_3.2.3-test1.json').write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps(dict(passed=report['passed'],rows=len(rows))))
    return 0 if report['passed'] else 1
if __name__=='__main__':sys.exit(run())
