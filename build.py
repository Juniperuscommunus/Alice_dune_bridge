"""Build matching ZIP/TGZ packages and the Dune schema-2 update descriptor."""
from pathlib import Path
import argparse, hashlib, json, stat, subprocess, zipfile, tarfile, gzip, io
import xml.etree.ElementTree as ET
ROOT=Path(__file__).resolve().parent
def build(php=None):
    plugin=ROOT/'plugin'
    if php:
        for p in sorted(plugin.rglob('*.php')):
            subprocess.run([php,'-l',str(p)],check=True,stdout=subprocess.DEVNULL)
    files={p.relative_to(plugin).as_posix():p.read_bytes() for p in plugin.rglob('*') if p.is_file()}
    manifest=ET.fromstring(files['dune_plugin.xml'])
    assert manifest.findtext('version')=='3.1.0'
    assert manifest.findtext('version_index')=='3010'
    assert manifest.findtext('check_update/schema')=='2'
    assert manifest.findtext('check_update/auto')=='yes'
    assert manifest.findtext('check_update/required')=='no'
    assert len(manifest.findall('entry_points/entry_point'))==2
    assert 'lib/debug.php' in files and b'const MAX_BYTES=262144' in files['lib/debug.php']
    assert not any(n.startswith('radio/png/') or n.endswith(('.log','.jsonl','auth.json','cookies.txt')) for n in files)
    for row in json.loads(files['radio/catalog.json']):
        assert 'png' not in row
        picture=files['radio/logos/'+row['file']]
        assert picture.startswith(b'\xff\xd8') and picture.endswith(b'\xff\xd9')
    assert len(json.loads(files['radio/catalog.json']))==81
    for n,b in files.items():
        assert not b.startswith(b'\x7fELF'),n
    for name in ('README.md','LICENSE','SOURCES.md','THIRD_PARTY.md'):
        files[name]=(ROOT/name).read_bytes()
    out=ROOT/'dist'; out.mkdir(exist_ok=True)
    path=out/'dune_plugin_alice_dune_bridge_3.1.0.zip'
    def write(path):
        with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
            for name,data in sorted(files.items()):
                info=zipfile.ZipInfo(name,(2026,12,1,0,0,0))
                info.create_system=3; info.compress_type=zipfile.ZIP_DEFLATED
                info.external_attr=(stat.S_IFREG | (0o755 if name.startswith(('bin/','www/cgi-bin/')) else 0o644))<<16
                z.writestr(info,data)
    write(path)
    with zipfile.ZipFile(path) as z: assert z.testzip() is None
    tgz=out/'dune_plugin_alice_dune_bridge_3.1.0.tar.gz'
    with tgz.open('wb') as raw:
        with gzip.GzipFile(filename='',mode='wb',fileobj=raw,mtime=0) as compressed:
            with tarfile.open(fileobj=compressed,mode='w',format=tarfile.USTAR_FORMAT) as tar:
                for name,data in sorted(files.items()):
                    info=tarfile.TarInfo(name);info.size=len(data);info.mtime=0
                    info.mode=0o755 if name.startswith(('bin/','www/cgi-bin/')) else 0o644
                    tar.addfile(info,io.BytesIO(data))
    with tarfile.open(tgz,'r:gz') as tar:
        assert {m.name:tar.extractfile(m).read() for m in tar.getmembers()}==files
    dirs={str(Path(n).parent) for n in files}
    size=sum(((len(b)+4095)//4096)*4096 for b in files.values())+len(dirs)*4096+65536
    update=ET.Element('dune_plugin_update_info')
    for k,v in (('schema','2'),('name','yandex_dune_bridge'),('next_check_update_timeout','21600')):ET.SubElement(update,k).text=v
    descriptor=ET.SubElement(update,'plugin_version_descriptor')
    for k,v in (('version_index','3010'),('version','3.1.0'),('beta','no'),('critical','no'),('url','https://raw.githubusercontent.com/Juniperuscommunus/Alice_dune_bridge/main/packages/'+tgz.name),('md5',hashlib.md5(tgz.read_bytes()).hexdigest()),('size',str(size)),('caption','Alice Dune bridge 3.1.0')):ET.SubElement(descriptor,k).text=v
    ET.indent(update,space='  ')
    (ROOT/'update_info.xml').write_bytes(ET.tostring(update,encoding='utf-8',xml_declaration=True)+b'\n')
    digest=hashlib.sha256(path.read_bytes()).hexdigest()
    (out/'SHA256SUMS.txt').write_text(''.join(hashlib.sha256(p.read_bytes()).hexdigest()+'  '+p.name+'\n' for p in (path,tgz)),encoding='ascii')
    print(json.dumps({'package':str(path),'files':len(files),'bytes':path.stat().st_size,'sha256':digest}))
if __name__=='__main__':
    ap=argparse.ArgumentParser(); ap.add_argument('--php'); args=ap.parse_args(); build(args.php)
