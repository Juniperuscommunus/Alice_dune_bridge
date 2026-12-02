from pathlib import Path
import subprocess, tempfile, json, sys, argparse
ROOT=Path(__file__).resolve().parent.parent
TOOLS=Path(r'C:\Users\apogroms\OneDrive - TU Eindhoven\Documents\ChatGPT\Dunes software\.tools')
# cleanup213 imports the retired verbose logger contract (full HTTP replies).
# diagnostics310 covers the supported compact logger, its cap and redaction.
SUITE=['dialogs202.php','persistent_hifi.php','mp3_metadata.php','covers203.php','cover_worker203.php','buttons206.php','universal207.php','bridge_dialog209.php','wave213.php','screensaver213.php','skip215.php','external220.php','music300.php','cover_early221.php','radio303.php','cover_startup304.php','transitions305.php','eof306.php','playback306.php','startup307.php','diagnostics310.php','rollback317.php']
def run():
    ap=argparse.ArgumentParser();ap.add_argument('--runtime',action='append');ap.add_argument('--only',choices=SUITE);a=ap.parse_args()
    report={'version':'3.1.7','baseline':'3.0.7','hardware':'not run','results':[]}
    if a.only:report=json.loads((ROOT/'validation/RESULTS_3.1.7.json').read_text())
    for runtime in a.runtime or ['php53','php']:
        folder=TOOLS/runtime;cmd=[str(folder/'php.exe'),'-n','-d','extension_dir='+str(folder/'ext')]
        for module in ['php_curl.dll','php_openssl.dll','php_mbstring.dll']:
            if (folder/'ext'/module).exists():cmd+=['-d','extension='+module]
        for path in [] if a.only else sorted((ROOT/'plugin').rglob('*.php')):
            p=subprocess.run(cmd+['-l',str(path)],capture_output=True,text=True,errors='replace',timeout=30)
            report['results'].append({'runtime':runtime,'kind':'syntax','name':path.relative_to(ROOT).as_posix(),'passed':p.returncode==0,'output':p.stdout+p.stderr})
        print(runtime+': syntax checked',flush=True)
        for name in [a.only] if a.only else SUITE:
            if not (ROOT/'tests'/name).is_file():continue
            with tempfile.TemporaryDirectory(prefix='bridge317-',dir=r'C:\workspace') as td:
                p=subprocess.run(cmd+[str(ROOT/'tests'/name),td],capture_output=True,text=True,encoding='utf-8',errors='replace',timeout=100)
            row={'runtime':runtime,'kind':'behavior','name':name,'passed':p.returncode==0,'output':p.stdout+p.stderr}
            if a.only:report['results']=[x for x in report['results'] if not (x['runtime']==runtime and x['name']==name and x['kind']=='behavior')]
            report['results'].append(row);print(runtime+' '+name+': '+('PASS' if row['passed'] else 'FAIL'),flush=True)
            if not row['passed']:print(row['output'],flush=True)
    report['passed']=all(x['passed'] for x in report['results'])
    (ROOT/'validation').mkdir(exist_ok=True)
    (ROOT/'validation/RESULTS_3.1.7.json').write_text(json.dumps(report,indent=2)+'\n')
    print(json.dumps({'passed':report['passed'],'checks':len(report['results'])}),flush=True)
    return 0 if report['passed'] else 1
if __name__=='__main__':sys.exit(run())
