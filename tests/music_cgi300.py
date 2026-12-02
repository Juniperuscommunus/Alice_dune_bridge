"""Exercise the real v3 CGI headers and range routing without a listening socket."""
from pathlib import Path
import tempfile,subprocess,os,time,json
root=Path(__file__).resolve().parents[1];home=root.parent
tool=Path('C:/Users/apogroms/OneDrive - TU Eindhoven/Documents/ChatGPT/Dunes software/.tools')
checks=[]
with tempfile.TemporaryDirectory(prefix='cgi3-',dir=home)as td:
 prefix=Path(td);assert prefix.resolve().is_relative_to(Path('C:/workspace'))
 data=prefix/'data';tmp=prefix/'tmp';route=prefix/'config/plugins_data/yandex_dune_bridge'
 for p in [data,tmp,route]:p.mkdir(parents=True,exist_ok=True)
 (route/'paths.json').write_text(json.dumps(dict(data=data.as_posix(),tmp=tmp.as_posix())))
 key='a'*32;lease=tmp/('lease-'+key+'.json');total=1234567
 plan=dict(header='',codec='flac',length=total,source_length=total,segments=[dict(source=0,output=0,length=total)])
 def write(expires):lease.write_text(json.dumps(dict(url='https://fixture.invalid/no-network',codec='flac',music_plan=plan,expires=expires)))
 for rt in ['php53','php']:
  write(int(time.time())+300)
  def request(method='HEAD',rng='',remote='127.0.0.1'):
   env=dict(os.environ,FS_PREFIX=prefix.as_posix(),SCRIPT_FILENAME=str(root/'plugin/cgi/audio.php'),REDIRECT_STATUS='200',REQUEST_METHOD=method,QUERY_STRING='',REMOTE_ADDR=remote,PATH_INFO='/'+key+'.bin',HTTP_RANGE=rng)
   cmd=[str(tool/rt/'php-cgi.exe'),'-d','extension_dir='+str(tool/rt/'ext')]
   for ext in ['mbstring','curl','openssl']:cmd+=['-d','extension=php_'+ext+'.dll']
   p=subprocess.run(cmd,env=env,input=b'',capture_output=True,timeout=15);assert p.returncode==0,(p.stderr,p.stdout[:500])
   head,sep,body=p.stdout.partition(b'\r\n\r\n');assert sep,p.stdout
   headers={k.lower():v.strip()for k,v in (x.split(':',1)for x in head.decode('latin1').splitlines()if ':'in x)}
   return int(headers.get('status','200').split()[0]),headers,body
  code,h,b=request();assert code==200 and not b and h['content-type']=='audio/flac' and int(h['content-length'])==total;checks.append(rt+' HEAD: FLAC MIME and full virtual length without upstream access')
  code,h,b=request(rng='bytes=39-99');assert code==206 and not b and h['content-range']==f'bytes 39-99/{total}' and h['content-length']=='61';checks.append(rt+' HEAD Range: virtual output offsets')
  for rng in ['bytes=-0','bytes=99999999999999999-','bytes=0-1,3-4']:
   code,h,b=request('GET',rng);assert code==416 and not b;checks.append(rt+' invalid range: 416 before network')
  code,h,b=request(remote='192.168.1.77');assert code==403 and not b;checks.append(rt+' non-loopback request refused')
  write(int(time.time())-1);code,h,b=request();assert code==410 and not b;checks.append(rt+' expired lease refused')
 report=dict(passed=True,checks=checks)
 (home/'cgi-validation.json').write_text(json.dumps(report,indent=2));print(json.dumps(report))
