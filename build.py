"""Build ZIP/TGZ and schema-2 update feed without publishing anything."""
from pathlib import Path
import gzip, hashlib, io, json, stat, tarfile, zipfile
import xml.etree.ElementTree as ET
ROOT=Path(__file__).resolve().parent
VERSION='3.1.8'
def sha(b):return hashlib.sha256(b).hexdigest()
def build():
    p=ROOT/'plugin';out=ROOT/'dist';out.mkdir(exist_ok=True)
    validation=json.loads((ROOT/'validation/RESULTS_3.1.8.json').read_text(encoding='utf-8'))
    assert validation['passed'] and validation['hardware']=='not run'
    files={f.relative_to(p).as_posix():f.read_bytes() for f in p.rglob('*') if f.is_file()}
    for n in list(files):
        if n.endswith('.md'):files.pop(n)
    for old in ['COLOR_ANALYSIS_RU.md','DEVICE_TEST_PROTOCOL.md','FIX_3.0.7_RU.md','HISTORY_RU.md','README_RU.md','STABLE_2.0.23.json','validation-results.json','VALIDATION_RU.md']:
        files.pop(old,None)
    files.pop('BUILD_VALIDATION.json',None)
    files=dict(sorted(files.items()))
    files['BUILD.json']=json.dumps({'version':VERSION,'baseline':'3.0.7','hardware_verified':[],'purpose':'Stable release of test4: startup track handoff, radio transport recovery, network journal selection, bounded diagnostics','sha256':{n:sha(b) for n,b in files.items() if n!='BUILD.json'}},indent=2).encode()+b'\n'
    x=ET.fromstring(files['dune_plugin.xml'])
    assert x.findtext('version')==VERSION and x.findtext('version_index')=='3022'
    assert x.findtext('check_update/auto')=='yes' and x.findtext('check_update/schema')=='2'
    assert x.findtext('check_update/required')=='no' and x.findtext('check_update/dont_ask_confirmations')=='no'
    assert x.findtext('entry_points/entry_point/parent_media_url')=='setup://applications'
    assert x.findtext('entry_points/entry_point/icon_url')=='plugin_file://icons/cover-transparent.png'
    expected=json.loads((ROOT/'tests/fixtures/manifest307_entries.json').read_text(encoding='utf-8'))
    def shape(e):return [e.tag,(e.text or '').strip(),[shape(c) for c in e]]
    assert shape(x.find('entry_points'))==expected,'Entry points must match attached 3.0.7'
    assert not any(n.startswith('radio/') and n.lower().endswith('.png') for n in files)
    assert 'lib/radio_buffer.php' not in files and 'lib/aac_mp4.php' not in files
    assert b'const MAX_BYTES=262144' in files['lib/debug.php']
    assert b'dub_vgap(72)' in files['main.php']
    assert b"$this->hifi=$type!=='FmRadio'" in files['lib/bridge.php']
    rows=json.loads(files['radio/catalog.json']);assert len(rows)==81
    for r in rows:
        assert 'png' not in r and files['radio/logos/'+r['file']].startswith(b'\xff\xd8')
    for n,b in files.items():
        assert not n.endswith(('.log','.jsonl','auth.json','cookies.txt')),n
        assert not b.startswith((b'\x7fELF',b'MZ')),n
        if n.startswith(('bin/','www/cgi-bin/')) and n.endswith('.sh'):
            assert b'\r' not in b,n
            if not n.endswith('runtime.sh'):assert b.startswith(b'#!/bin/sh\n'),n
    for n in ['README.md','RELEASE_NOTES_3.1.8_RU.md','VALIDATION_3.1.8.md']:
        files[n]=(ROOT/n).read_bytes()
    files['BUILD_VALIDATION.json']=json.dumps({'version':VERSION,'offline_tests':'passed','hardware_radio':'not run','baseline_sha256':json.loads((ROOT/'BASELINE_3.1.8.json').read_text())['baseline_sha256']},indent=2).encode()+b'\n'
    def zipbytes(content):
        b=io.BytesIO()
        with zipfile.ZipFile(b,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
            for n,data in sorted(content.items()):
                i=zipfile.ZipInfo(n,(2026,12,2,0,0,0));i.create_system=3;i.compress_type=zipfile.ZIP_DEFLATED
                i.external_attr=(stat.S_IFREG | (0o755 if n.startswith(('bin/','www/cgi-bin/')) else 0o644))<<16
                z.writestr(i,data)
        return b.getvalue()
    zb=zipbytes(files);assert zb==zipbytes(files)
    installer=out/('dune_plugin_alice_dune_bridge_'+VERSION+'.zip');installer.write_bytes(zb)
    with zipfile.ZipFile(installer) as z:assert z.testzip() is None
    tgz=out/('dune_plugin_alice_dune_bridge_'+VERSION+'.tar.gz')
    with tgz.open('wb') as f:
        with gzip.GzipFile(filename='',mode='wb',fileobj=f,mtime=0) as g:
            with tarfile.open(fileobj=g,mode='w',format=tarfile.USTAR_FORMAT) as t:
                for n,data in sorted(files.items()):
                    i=tarfile.TarInfo(n);i.size=len(data);i.mtime=0;i.mode=0o755 if n.startswith(('bin/','www/cgi-bin/')) else 0o644;t.addfile(i,io.BytesIO(data))
    with tarfile.open(tgz,'r:gz') as t:assert {m.name:t.extractfile(m).read() for m in t.getmembers()}==files
    size=sum(((len(b)+4095)//4096)*4096 for b in files.values())+len({str(Path(n).parent) for n in files})*4096+65536
    feed=ET.Element('dune_plugin_update_info')
    for k,v in [('schema','2'),('name','yandex_dune_bridge'),('next_check_update_timeout','21600')]:ET.SubElement(feed,k).text=v
    d=ET.SubElement(feed,'plugin_version_descriptor')
    for k,v in [('version_index','3022'),('version',VERSION),('beta','no'),('critical','no'),('url','https://raw.githubusercontent.com/Juniperuscommunus/Alice_dune_bridge/main/packages/'+tgz.name),('md5',hashlib.md5(tgz.read_bytes()).hexdigest()),('size',str(size)),('caption','Alice Dune bridge '+VERSION)]:ET.SubElement(d,k).text=v
    ET.indent(feed,space='  ');(ROOT/'update_info.xml').write_bytes(ET.tostring(feed,encoding='utf-8',xml_declaration=True)+b'\n')
    source={f.relative_to(ROOT).as_posix():f.read_bytes() for parent in ['plugin','tests','validation'] for f in (ROOT/parent).rglob('*') if f.is_file() and '__pycache__' not in f.parts}
    for n in ['build.py','README.md','RELEASE_NOTES_3.1.8_RU.md','VALIDATION_3.1.8.md','BASELINE_3.1.8.json','LICENSE','SOURCES.md','THIRD_PARTY.md','update_info.xml']:source[n]=(ROOT/n).read_bytes()
    sources=out/('alice_dune_bridge_'+VERSION+'_sources.zip');sources.write_bytes(zipbytes(source))
    (out/'SHA256SUMS.txt').write_text(''.join(sha(f.read_bytes())+'  '+f.name+'\n' for f in [installer,tgz,sources]),encoding='ascii')
    summary={'version':VERSION,'installer':str(installer),'installer_bytes':len(zb),'installer_sha256':sha(zb),'baseline_installer_bytes':14053999,'reduction_percent':round((1-len(zb)/14053999)*100,1),'sources':str(sources),'tar_gz':str(tgz),'deterministic_zip':True,'hardware':'not run'}
    (out/'BUILD_3.1.8.json').write_text(json.dumps(summary,indent=2)+'\n',encoding='utf-8');print(json.dumps(summary))
if __name__=='__main__':build()
