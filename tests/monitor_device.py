"""Bounded, read-only IP Control monitor for device tests; never part of plugin runtime."""
import argparse
import json
import time
import urllib.request
from pathlib import Path

p = argparse.ArgumentParser()
p.add_argument('--host', required=True)
p.add_argument('--out', type=Path, required=True)
p.add_argument('--seconds', type=float, default=240)
a = p.parse_args()
if not 1 <= a.seconds <= 600:
    p.error('seconds must be between 1 and 600')
if any(c not in '0123456789.' for c in a.host):
    p.error('numeric IPv4 host required')
keys = ('player_state', 'playback_state', 'playback_position', 'playback_duration',
        'playback_is_buffering', 'playlist_index', 'is_video', 'audio_track.0.codec')
a.out.parent.mkdir(parents=True, exist_ok=True)
start = time.monotonic()
with a.out.open('x', encoding='utf-8') as f:
    while time.monotonic() - start < a.seconds:
        row = {'elapsed_ms': round((time.monotonic() - start) * 1000), 'epoch': time.time()}
        try:
            with urllib.request.urlopen('http://' + a.host + '/cgi-bin/do?cmd=status&result_syntax=json', timeout=4) as r:
                state = json.load(r)
            row.update({k: state[k] for k in keys if k in state})
        except Exception as e:
            row['read_error'] = type(e).__name__
        f.write(json.dumps(row, ensure_ascii=False) + '\n')
        f.flush()
        time.sleep(1)
