"""Build stable ZIP/TGZ and schema-2 update feed; publish only through CI."""
from pathlib import Path
import hashlib,json,zipfile,stat,io,tarfile,gzip,xml.etree.ElementTree as ET
ROOT=Path(__file__).resolve().parent;VERSION='4.0.0';INDEX='4001'
def sha(b):return hashlib.sha256(b).hexdigest()
def zipbytes(files):
    out=io.BytesIO()
    with zipfile.ZipFile(out,'w',zipfile.ZIP_DEFLATED,compresslevel=9)as z:
        for n,b in sorted(files.items()):
            i=zipfile.ZipInfo(n,(2026,12,19,0,0,0));i.create_system=3;i.compress_type=zipfile.ZIP_DEFLATED
            execute=n.endswith('.sh')or n.startswith('www/cgi-bin/')
            i.external_attr=(stat.S_IFREG|(0o755 if execute else 0o644))<<16;z.writestr(i,b)
    return out.getvalue()
def build():
    p=ROOT/'plugin';reports={}
    for n in ['RESULTS4.json','CGI4.json','WORKER4.json','PROVENANCE4.json','TRANSPORT4.json']:
        reports[n]=json.loads((ROOT/'validation'/n).read_text());assert reports[n]['passed'],n
    assert reports['RESULTS4.json']['version']==VERSION
    files={f.relative_to(p).as_posix():f.read_bytes()for f in p.rglob('*')if f.is_file()and f.name not in ['BUILD.json','BUILD_VALIDATION.json']}
    request=json.loads((ROOT/'RELEASE_4.0.0.json').read_text())
    assert {n:sha(b)for n,b in files.items()}==request['expected_plugin_sha256'],'Source differs from reviewed release request'
    baseline=json.loads((ROOT/'BASELINE_4.0.0.json').read_text())
    for n,h in baseline['original_logos'].items():assert sha(files[n])==h,n
    x=ET.fromstring(files['dune_plugin.xml']);assert x.findtext('name')=='yandex_dune_bridge'and x.findtext('version')==VERSION and x.findtext('version_index')==INDEX
    assert x.findtext('check_update/auto')=='yes'and x.findtext('check_update/schema')=='2'
    assert x.findtext('check_update/dont_ask_confirmations')=='no'and x.findtext('check_update/required')=='no'
    assert x.findtext('entry_points/entry_point/parent_media_url')=='setup://applications'
    assert len([n for n in files if n.startswith('radio/logos/')])==81
    for n,b in files.items():
        assert not b.startswith((b'\x7fELF',b'MZ')),n
        assert not n.endswith(('.log','auth.json','cookies.txt')),n
    validation=dict(version=VERSION,auto_update=True,hardware_tested=False,tests_passed=True,
        runtime=reports['RESULTS4.json']['runtime'],regression_runs=len(reports['RESULTS4.json']['results']),
        actual_cgi_checks=len(reports['CGI4.json']['checks']),radio_worker=reports['WORKER4.json'],
        music_baseline='10.0.0-test10 accepted by user',radio_baseline='v3.2.2 accepted by user',
        original_logos_verified=True,logos_count=81)
    ci=[]
    for f in sorted((ROOT/'validation/ci4').glob('**/RESULTS4.json')):
        r=json.loads(f.read_text());assert r['passed'];ci.append(dict(runtime=r['runtime'],passed=True))
    validation['ci']=ci
    files['README_RU.md']=(ROOT/'README.md').read_bytes()
    files['RELEASE_NOTES_4.0.0_RU.md']=(ROOT/'RELEASE_NOTES_4.0.0_RU.md').read_bytes()
    files['BUILD_VALIDATION.json']=json.dumps(validation,indent=2).encode()
    files['BUILD.json']=json.dumps(dict(version=VERSION,sha256={n:sha(b)for n,b in files.items()}),indent=2).encode()
    out=ROOT/'dist';out.mkdir(exist_ok=True)
    installer=out/f'dune_plugin_alice_dune_bridge_{VERSION}.zip';installer.write_bytes(zipbytes(files))
    tarpath=out/f'dune_plugin_alice_dune_bridge_{VERSION}.tar.gz'
    with tarpath.open('wb')as f:
        with gzip.GzipFile(filename='',mode='wb',fileobj=f,mtime=0)as g:
            with tarfile.open(fileobj=g,mode='w',format=tarfile.USTAR_FORMAT)as t:
                for n,b in sorted(files.items()):
                    i=tarfile.TarInfo(n);i.size=len(b);i.mtime=0;i.mode=0o755 if n.endswith('.sh')or n.startswith('www/cgi-bin/')else 0o644
                    t.addfile(i,io.BytesIO(b))
    with tarfile.open(tarpath)as t:assert {m.name:t.extractfile(m).read()for m in t.getmembers()}==files
    size=sum(((len(b)+4095)//4096)*4096 for b in files.values())+len({str(Path(n).parent)for n in files})*4096+65536
    feed=ET.Element('dune_plugin_update_info')
    for k,v in [('schema','2'),('name','yandex_dune_bridge'),('next_check_update_timeout','21600')]:ET.SubElement(feed,k).text=v
    d=ET.SubElement(feed,'plugin_version_descriptor')
    for k,v in [('version_index',INDEX),('version',VERSION),('beta','no'),('critical','no'),('url','https://raw.githubusercontent.com/Juniperuscommunus/Alice_dune_bridge/main/packages/'+tarpath.name),('md5',hashlib.md5(tarpath.read_bytes()).hexdigest()),('size',str(size)),('caption','Alice Dune bridge '+VERSION)]:ET.SubElement(d,k).text=v
    ET.indent(feed,space='  ');(ROOT/'update_info.xml').write_bytes(ET.tostring(feed,encoding='utf-8',xml_declaration=True)+b'\n')
    source={'plugin/'+n:b for n,b in files.items()}
    for folder in ['tests','tests10','tests4','validation','design']:
        for f in (ROOT/folder).rglob('*'):
            if f.is_file()and 'generated'not in f.parts and '__pycache__'not in f.parts and f.name!='BUILD_RECEIPT4.json'and f.suffix in ['.php','.py','.json','.md','.jpg']:
                source[f.relative_to(ROOT).as_posix()]=f.read_bytes()
    for n in ['README.md','RELEASE_NOTES_4.0.0_RU.md','build.py','LICENSE','SOURCES.md','THIRD_PARTY.md','BASELINE_4.0.0.json','RELEASE_4.0.0.json','update_info.xml']:
        source[n]=(ROOT/n).read_bytes()
    sources=out/f'alice_dune_bridge_{VERSION}_sources.zip';sources.write_bytes(zipbytes(source))
    receipt=[]
    for f in [installer,tarpath,sources]:
        if f.suffix=='.zip':
            with zipfile.ZipFile(f)as z:assert z.testzip()is None
        receipt.append(dict(file=str(f),name=f.name,bytes=f.stat().st_size,sha256=sha(f.read_bytes())))
    (out/'SHA256SUMS.txt').write_text(''.join(f"{r['sha256']}  {r['name']}\n"for r in receipt))
    (out/'BUILD_4.0.0.json').write_text(json.dumps(receipt,indent=2));print(json.dumps(receipt,indent=2))
if __name__=='__main__':build()
