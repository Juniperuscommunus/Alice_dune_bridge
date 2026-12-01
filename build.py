"""Build the cleaned 3.0.7 package without local account data or diagnostics."""
from pathlib import Path
import argparse, hashlib, json, stat, subprocess, zipfile
import xml.etree.ElementTree as ET
ROOT=Path(__file__).resolve().parent
def build(php=None):
    plugin=ROOT/'plugin'
    if php:
        for p in sorted(plugin.rglob('*.php')):
            subprocess.run([php,'-l',str(p)],check=True,stdout=subprocess.DEVNULL)
    files={p.relative_to(plugin).as_posix():p.read_bytes() for p in plugin.rglob('*') if p.is_file()}
    manifest=ET.fromstring(files['dune_plugin.xml'])
    assert manifest.findtext('version')=='3.0.7'
    assert manifest.findtext('version_index')=='3007'
    assert len(manifest.findall('entry_points/entry_point'))==2
    assert 'lib/debug.php' not in files
    assert not any(n.startswith('radio/png/') or n.endswith(('.log','.jsonl','auth.json','cookies.txt')) for n in files)
    for row in json.loads(files['radio/catalog.json']):
        assert 'png' not in row
        picture=files['radio/logos/'+row['file']]
        assert picture.startswith(b'\xff\xd8') and picture.endswith(b'\xff\xd9')
    assert len(json.loads(files['radio/catalog.json']))==81
    for n,b in files.items():
        if n.endswith('.php'):
            assert b'DubDebug::' not in b and b'dub_debug(' not in b,n
        assert not b.startswith(b'\x7fELF'),n
    for name in ('README.md','LICENSE','SOURCES.md','THIRD_PARTY.md'):
        files[name]=(ROOT/name).read_bytes()
    out=ROOT/'dist'; out.mkdir(exist_ok=True)
    path=out/'dune_plugin_alice_dune_bridge_3.0.7_android11_php53.zip'
    def write(path):
        with zipfile.ZipFile(path,'w',zipfile.ZIP_DEFLATED,compresslevel=9) as z:
            for name,data in sorted(files.items()):
                info=zipfile.ZipInfo(name,(2026,12,1,0,0,0))
                info.create_system=3; info.compress_type=zipfile.ZIP_DEFLATED
                info.external_attr=(stat.S_IFREG | (0o755 if name.startswith(('bin/','www/cgi-bin/')) else 0o644))<<16
                z.writestr(info,data)
    write(path)
    with zipfile.ZipFile(path) as z: assert z.testzip() is None
    digest=hashlib.sha256(path.read_bytes()).hexdigest()
    (out/'SHA256SUMS.txt').write_text(digest+'  '+path.name+'\n',encoding='ascii')
    print(json.dumps({'package':str(path),'files':len(files),'bytes':path.stat().st_size,'sha256':digest}))
if __name__=='__main__':
    ap=argparse.ArgumentParser(); ap.add_argument('--php'); args=ap.parse_args(); build(args.php)
