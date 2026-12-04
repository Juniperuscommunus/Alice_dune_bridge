"""Exercise the actual radio CGI using an injected upstream client, without network."""
from pathlib import Path
import tempfile,shutil,subprocess,os,json,time
ROOT=Path(__file__).resolve().parents[1]
TOOLS=Path(r'C:\Users\apogroms\OneDrive - TU Eindhoven\Documents\ChatGPT\Dunes software\.tools')
checks=[]
with tempfile.TemporaryDirectory(prefix='radio-cgi318-',dir=r'C:\workspace') as td:
    work=Path(td);plugin=work/'plugin';shutil.copytree(ROOT/'plugin',plugin)
    original=(plugin/'lib/yandex.php').read_text(encoding='utf-8');safe=original[original.index('function dub_safe_upstream'):]
    fake='''<?php
class DubHttpException extends Exception {public $status,$curlCode;function __construct($s,$c){parent::__construct('http_failed');$this->status=$s;$this->curlCode=$c;}}
class DubHttp {public $lastStatus=0,$lastUrl='';function __construct($cookie,$ca){}function request($method,$url){$p=dub_paths();$f=dub_read($p[1].'/upstream-fixture.json');$this->lastStatus=$f['status'];$this->lastUrl=$url;if($f['error'])throw new DubHttpException($f['status'],$f['curl']);return $f['body'];}}
'''
    (plugin/'lib/yandex.php').write_text(fake+safe,encoding='utf-8')
    for rt in ['php53','php']:
        prefix=work/rt;data=prefix/'data';tmp=prefix/'tmp';route=prefix/'config/plugins_data/yandex_dune_bridge'
        for p in [data,tmp,route]:p.mkdir(parents=True,exist_ok=True)
        (route/'paths.json').write_text(json.dumps({'data':data.as_posix(),'tmp':tmp.as_posix()}))
        logdir=prefix/'journal';logdir.mkdir();st=logdir.stat()
        # PHP 5.3 on Windows can expose narrower stat fields than Python.
        # Generate the identity with the same PHP runtime that validates it.
        init='$root=realpath($argv[1]);$s=stat($root);file_put_contents($argv[2],json_encode(array("enabled"=>true,"session"=>"radio-cgi318","root"=>$root,"dev"=>(string)$s["dev"],"ino"=>(string)$s["ino"])));'
        subprocess.run([str(TOOLS/rt/'php.exe'),'-n','-r',init,str(logdir),str(data/'debug.json')],check=True,capture_output=True)
        (logdir/'Alice').mkdir()
        def request(index,method,status,body,error=False,curl=0,native=False):
            key=('%032x'%index)
            (tmp/('lease-'+key+'.json')).write_text(json.dumps({'url':'https://radio.invalid/live.m3u8?private=SECRET318','codec':'m3u8','native_hls':native,'expires':int(time.time())+600}))
            (tmp/'upstream-fixture.json').write_text(json.dumps({'status':status,'body':body,'error':error,'curl':curl}))
            env=dict(os.environ,FS_PREFIX=prefix.as_posix(),SCRIPT_FILENAME=str(plugin/'cgi/audio.php'),REDIRECT_STATUS='200',REQUEST_METHOD=method,QUERY_STRING='',REMOTE_ADDR='127.0.0.1',PATH_INFO='/'+key+'.m3u8')
            cmd=[str(TOOLS/rt/'php-cgi.exe'),'-n','-d','extension_dir='+str(TOOLS/rt/'ext')]
            for ext in ['curl','openssl','mbstring']:cmd+=['-d','extension=php_'+ext+'.dll']
            p=subprocess.run(cmd,env=env,input=b'',capture_output=True,timeout=30)
            h,sep,b=p.stdout.partition(b'\r\n\r\n');assert sep,(rt,p.stdout,p.stderr)
            headers={k.lower():v.strip() for k,v in (x.split(':',1) for x in h.decode('latin1').splitlines() if ':' in x)}
            code=int(headers.get('status','200').split()[0]);return key,code,headers,b
        key,code,h,b=request(1,'HEAD',403,'',True)
        probe=json.loads((tmp/('stream-probe-'+key+'.json')).read_text());error=json.loads((tmp/('stream-error-'+key+'.json')).read_text())
        assert code==502 and not b and probe['http']==403 and error['method']=='HEAD' and not(tmp/('stream-'+key+'.json')).exists()
        checks.append(rt+' real CGI HEAD 403 is recorded before playback timeout')
        key,code,h,b=request(2,'GET',200,'#EXTM3U\n#EXTINF:5,\nhttps://radio.invalid/part.ts?private=SECRET318\n')
        trace=json.loads((tmp/('stream-'+key+'.json')).read_text())
        assert code==200 and b'/audio/' in b and b'SECRET318' not in b and trace['code']=='data' and trace['bytes']>0
        checks.append(rt+' real CGI rewrites valid HLS and records GET bytes')
        key,code,h,b=request(3,'GET',200,'not a playlist')
        error=json.loads((tmp/('stream-error-'+key+'.json')).read_text());assert code==502 and error['code']=='hls_invalid' and error['http']==200
        checks.append(rt+' malformed HLS is distinguished from HTTP failure')
        key,code,h,b=request(4,'HEAD',0,'',True,28)
        error=json.loads((tmp/('stream-error-'+key+'.json')).read_text());assert code==502 and error['curl']==28 and error['phase']=='playlist'
        checks.append(rt+' real CGI records cURL timeout and request stage')
        for index,method in [(5,'GET'),(6,'HEAD')]:
            key,code,h,b=request(index,method,503,'',True,28,native=True)
            status_file=tmp/(('stream-probe-' if method=='HEAD' else 'stream-')+key+'.json')
            trace=json.loads(status_file.read_text())
            assert code==302 and not b and h['location']=='https://radio.invalid/live.m3u8?private=SECRET318'
            assert trace['code']=='redirect' and trace['http']==302 and not (tmp/('stream-error-'+key+'.json')).exists()
            checks.append(rt+' native HLS '+method+' delegates HTTPS to player without contacting upstream PHP client')
        text=(logdir/'Alice/yandex_dune_bridge.log').read_text();assert 'SECRET318' not in text and 'stream_error' in text and '403' in text
        checks.append(rt+' diagnostic log preserves codes and excludes signed URLs')
report={'passed':True,'hardware_tested':False,'upstream':'test client injected into a temporary copy; no network','checks':checks}
(ROOT/'validation').mkdir(exist_ok=True);(ROOT/'validation/RADIO_CGI_3.1.8.json').write_text(json.dumps(report,indent=2)+'\n');print(json.dumps(report))
