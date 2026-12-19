from pathlib import Path
import hashlib,json
r=Path(__file__).resolve().parents[1];p=r/'plugin';base=json.loads((r/'BASELINE_4.0.0.json').read_text())
for n,row in base['files'].items():assert hashlib.sha256((p/n).read_bytes()).hexdigest()==row['sha256'],n
for n,sha in base['original_logos'].items():assert hashlib.sha256((p/n).read_bytes()).hexdigest()==sha,n
report=dict(passed=True,version='4.0.0',music_baseline='10.0.0-test10 accepted by user',radio_baseline='v3.2.2',original_logos_verified=True,logos_count=81,files=base['files'])
(r/'validation/PROVENANCE4.json').write_text(json.dumps(report,indent=2));print('Accepted music, public radio and all 81 original logos verified')
