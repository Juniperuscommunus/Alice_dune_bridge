"""Run the real cached-audio CGI via pipes: no listening socket or network."""
import argparse, hashlib, json, os
from pathlib import Path
import subprocess, tempfile, time

ROOT=Path(__file__).resolve().parents[1]

def main():
    ap=argparse.ArgumentParser()
    ap.add_argument('--php',type=Path,required=True)
    ap.add_argument('--php-arg',action='append',default=[])
    args=ap.parse_args();checks=0
    with tempfile.TemporaryDirectory(prefix='dub-cgi214-') as temp:
        base=Path(temp);data=base/'data';tmp=base/'tmp';volume=base/'volume';prefix=base/'prefix'
        for path in (data,tmp,volume/'Alice',prefix/'config/plugins_data/yandex_dune_bridge'):path.mkdir(parents=True)
        route={'data':data.as_posix(),'tmp':tmp.as_posix()}
        (prefix/'config/plugins_data/yandex_dune_bridge/paths.json').write_text(json.dumps(route))
        setup=base/'setup.php'
        setup.write_text('<?php $p=realpath($argv[1]);$s=stat($p);echo json_encode(array("enabled"=>true,"session"=>"fixture214","root"=>$p,"dev"=>(string)$s["dev"],"ino"=>(string)$s["ino"]));',encoding='utf-8')
        metadata=subprocess.run([str(args.php.with_name('php.exe')),*args.php_arg,str(setup),str(volume)],capture_output=True,check=True)
        (data/'debug.json').write_bytes(metadata.stdout)
        key='a'*32;payload=bytes(range(256))*701+b'END214'
        cache=tmp/('cache-'+key+'.mp3');cache.write_bytes(payload)
        lease=tmp/('lease-'+key+'.json')
        lease.write_text(json.dumps({'url':'https://fixture.invalid/private?token=NEVER_LOG214','codec':'mp3','file':cache.as_posix(),'expires':int(time.time())+3600}))
        def request(method='GET',byte_range='',remote='127.0.0.1',path=None):
            env=dict(os.environ,FS_PREFIX=prefix.as_posix(),SCRIPT_FILENAME=str(ROOT/'plugin/cgi/audio.php'),REDIRECT_STATUS='200',REQUEST_METHOD=method,QUERY_STRING='',REMOTE_ADDR=remote,PATH_INFO=path or '/'+key+'.mp3',HTTP_RANGE=byte_range)
            p=subprocess.run([str(args.php),*args.php_arg],env=env,input=b'',capture_output=True,timeout=15)
            assert p.returncode==0,(p.returncode,p.stderr,p.stdout[:300])
            head,sep,body=p.stdout.partition(b'\r\n\r\n')
            if not sep:head,sep,body=p.stdout.partition(b'\n\n')
            assert sep,p.stdout[:300]
            headers={}
            for line in head.decode('latin1').splitlines():
                if ':' in line:
                    name,value=line.split(':',1);headers[name.lower()]=value.strip()
            assert b'Warning:' not in p.stdout and b'Fatal error:' not in p.stdout and not p.stderr,p.stderr
            return int(headers.get('status','200').split()[0]),headers,body
        cases=[('',200,payload),('bytes=0-65535',206,payload[:65536]),('bytes=65536-',206,payload[65536:]),('bytes=-7',206,payload[-7:]),('bytes=0-0',206,payload[:1])]
        for ran,status,expected in cases:
            code,h,body=request(byte_range=ran)
            assert code==status and body==expected,(ran,code,len(body),len(expected));checks+=1
            assert h['content-type']=='audio/mpeg' and int(h['content-length'])==len(body) and h['accept-ranges']=='bytes';checks+=1
            if status==206:assert h['content-range'].endswith('/'+str(len(payload)));checks+=1
        code,h,body=request(method='HEAD');assert code==200 and not body and int(h['content-length'])==len(payload);checks+=1
        for ran in ('bytes=9999999-','bytes=7-2','bytes=0-1,4-5','private-header214'):
            code,h,body=request(byte_range=ran);assert code==416 and not body;checks+=1
        code,h,body=request(remote='192.168.1.22');assert code==403 and not body;checks+=1
        code,h,body=request(path='/invalid.mp3');assert code==404 and not body;checks+=1
        records=[json.loads(x) for x in (volume/'Alice/yandex_dune_bridge.log').read_text().splitlines()]
        completed=[x['fields'] for x in records if x['event']=='audio_transfer']
        assert len(completed)==len(cases) and all(x['complete'] and not x['read_error'] and x['sent_bytes']==x['expected_bytes'] for x in completed);checks+=1
        responses=[x['fields'] for x in records if x['event']=='audio_response']
        assert len(responses)==len(cases)+1 and all(x['sha256']==hashlib.sha256(key.encode()).hexdigest()[:16] for x in responses);checks+=1
        assert any(x['range']=='bytes=0-65535' and x['range_start']==0 and x['response_bytes']==65536 for x in responses);checks+=1
        raw=(volume/'Alice/yandex_dune_bridge.log').read_text();assert all(secret not in raw for secret in ('NEVER_LOG214','private-header214','fixture.invalid'));checks+=1
        lease.unlink();code,h,body=request();assert code==410 and not body;checks+=1
    print('TOTAL',checks,'cached CGI 2.0.14 checks passed')

if __name__=='__main__':main()
