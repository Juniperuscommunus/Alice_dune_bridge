from pathlib import Path
import subprocess,tempfile,json,sys,argparse
ROOT=Path(__file__).resolve().parents[1]
TOOLS=Path(r'C:\Users\apogroms\OneDrive - TU Eindhoven\Documents\ChatGPT\Dunes software\.tools')
SUITE=['startup319.php','radio319.php','journal318.php','transitions319.php','dialogs202.php','bridge_dialog209.php','mp3_metadata.php','covers203.php','cover_worker203.php','external220.php','music300.php','cover_early221.php','wave213.php','screensaver213.php','skip215.php','network319.php','transfer319.php','radio_wait320.php','radio_transport321.php']
def run():
    ap=argparse.ArgumentParser();ap.add_argument('--runtime',action='append');ap.add_argument('--only',choices=SUITE);a=ap.parse_args()
    target=ROOT/'validation/RESULTS_3.1.8-test4.json'
    report=json.loads(target.read_text()) if a.only and target.exists() else {'version':'3.1.8-test4','hardware':'not run','scope':'local test build; not published to GitHub','results':[]}
    for rt in a.runtime or ['php53','php']:
        folder=TOOLS/rt;cmd=[str(folder/'php.exe'),'-n','-d','extension_dir='+str(folder/'ext')]
        for module in ['php_curl.dll','php_openssl.dll','php_mbstring.dll']:
            if(folder/'ext'/module).exists():cmd+=['-d','extension='+module]
        for path in sorted((ROOT/'plugin').rglob('*.php')):
            p=subprocess.run(cmd+['-l',str(path)],capture_output=True,text=True,errors='replace',timeout=30)
            row={'runtime':rt,'kind':'syntax','name':path.relative_to(ROOT).as_posix(),'passed':p.returncode==0,'output':p.stdout+p.stderr}
            report['results']=[x for x in report['results'] if not(x['runtime']==rt and x['name']==row['name'] and x['kind']=='syntax')];report['results'].append(row)
            if p.returncode:print(row['output'],flush=True)
        for name in [a.only] if a.only else SUITE:
            with tempfile.TemporaryDirectory(prefix='bridge318-',dir=r'C:\workspace') as td:
                try:p=subprocess.run(cmd+[str(ROOT/'tests'/name),td],capture_output=True,text=True,encoding='utf-8',errors='replace',timeout=180);code=p.returncode;output=p.stdout+p.stderr
                except subprocess.TimeoutExpired as e:code=1;output='TIMEOUT '+str(e)
            row={'runtime':rt,'kind':'behavior','name':name,'passed':code==0,'output':output}
            report['results']=[x for x in report['results'] if not(x['runtime']==rt and x['name']==name and x['kind']=='behavior')];report['results'].append(row)
            print(rt+' '+name+': '+('PASS' if not code else 'FAIL'),flush=True)
            if code:print(output,flush=True)
    report['passed']=all(x['passed'] for x in report['results']);target.parent.mkdir(exist_ok=True);target.write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps({'passed':report['passed'],'results':len(report['results'])}),flush=True);return 0 if report['passed'] else 1
if __name__=='__main__':sys.exit(run())
