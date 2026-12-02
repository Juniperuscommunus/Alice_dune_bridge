"""Real loopback HTTP/CGI and TLS/WebSocket transports; synthetic media only."""
import argparse
import base64
import hashlib
import http.server
import json
import os
from pathlib import Path
import socket
import ssl
import struct
import subprocess
import tempfile
import threading
import time
import urllib.parse

ROOT = Path(__file__).resolve().parents[1]
MEDIA = bytes(range(256)) * 257


class Origin(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_HEAD(self):
        self.do_GET()

    def do_GET(self):
        # libcurl uses this fixture as an HTTP proxy. No external DNS or network.
        path = urllib.parse.urlsplit(self.path).path
        if path in ('/real-flac.mp4', '/real-aac.mp4', '/real-mp3.mp3'):
            assets = {'/real-flac.mp4': 'part_01.mp4', '/real-aac.mp4': 'aac_probe.mp4', '/real-mp3.mp3': 'mp3_probe.mp3'}
            data = (ROOT / 'tests/fixtures' / assets[path]).read_bytes()
            self.send_response(200)
            self.send_header('Content-Type', 'audio/mpeg' if path == '/real-mp3.mp3' else 'audio/mp4')
            self.send_header('Content-Length', str(len(data)))
            self.end_headers()
            if self.command != 'HEAD':
                self.wfile.write(data)
            return
        if path == '/redirect':
            self.send_response(302)
            self.send_header('Location', 'http://fixture.invalid/new/path/radio.m3u8')
            self.end_headers()
            return
        if path.endswith('radio.m3u8'):
            body = b'#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI="../key"\n#EXTINF:5,\naudio.aac\n'
            mime = 'application/vnd.apple.mpegurl'
        elif path.endswith('/key'):
            body, mime = b'0123456789abcdef', 'application/octet-stream'
        else:
            body, mime = MEDIA, 'audio/mpeg'
        status = 200
        total = len(body)
        value = self.headers.get('Range')
        if value:
            start, end = value.removeprefix('bytes=').split('-')
            lo, hi = int(start or 0), int(end or total - 1)
            body = body[lo:hi + 1]
            status = 206
        self.send_response(status)
        self.send_header('Content-Type', mime)
        self.send_header('Content-Length', str(len(body)))
        self.send_header('Accept-Ranges', 'bytes')
        if status == 206:
            self.send_header('Content-Range', f'bytes {lo}-{hi}/{total}')
        self.end_headers()
        if self.command != 'HEAD':
            self.wfile.write(body)


def run(args, argv, **kw):
    p = subprocess.run([str(args.php), *args.php_arg, *map(str, argv)], capture_output=True, timeout=20, **kw)
    if p.returncode:
        raise AssertionError(p.stdout.decode(errors='replace') + p.stderr.decode(errors='replace'))
    return p.stdout


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', required=True, type=Path)
    ap.add_argument('--php-cgi', required=True, type=Path)
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--legacy-tls-fixture', action='store_true', help='Allow TLS 1.0 ONLY in this isolated test server for the Windows PHP 5.3/OpenSSL 0.9.8 test runtime')
    args = ap.parse_args()
    with tempfile.TemporaryDirectory(prefix='dub-integration-') as td:
        td = Path(td)
        conf = td / 'openssl.cnf'
        conf.write_text('[req]\ndistinguished_name = dn\n[dn]\nCN = localhost\n')
        run(args, [ROOT / 'tests/make_cert.php', td, conf])
        origin = http.server.ThreadingHTTPServer(('127.0.0.1', 0), Origin)
        threading.Thread(target=origin.serve_forever, daemon=True).start()
        env = {**os.environ, 'http_proxy': f'http://127.0.0.1:{origin.server_port}', 'no_proxy': ''}
        run(args, [ROOT / 'tests/http_client.php', 'http://fixture.invalid/audio.mp3', td], env=env)
        print('PASS HTTP progress pump and cancellation during background requests')
        tmp = td / 'tmp/plugins/yandex_dune_bridge'
        tmp.mkdir(parents=True)
        generation = 'a' * 32
        lease = tmp / f'lease-{generation}.json'
        lease.write_text(json.dumps({'url': 'http://fixture.invalid/audio.mp3?token=synthetic-secret', 'codec': 'mp3', 'expires': 2147483600}))

        def cgi(path, method='GET', remote='127.0.0.1', byte_range='', script='audio'):
            env = {**os.environ, 'FS_PREFIX': str(td).replace('\\', '/'), 'SCRIPT_FILENAME': str(ROOT / f'plugin/cgi/{script}.php'),
                   'REQUEST_METHOD': method, 'REMOTE_ADDR': remote, 'REDIRECT_STATUS': '200', 'PATH_INFO': path,
                   'http_proxy': f'http://127.0.0.1:{origin.server_port}', 'no_proxy': '', 'HTTP_RANGE': byte_range}
            argv = [str(args.php_cgi), '-c', str(ROOT / 'plugin/bin/php.ini'), *args.php_arg]
            p = subprocess.run(argv, env=env, capture_output=True, timeout=20)
            assert p.returncode == 0, p.stderr.decode(errors='replace')
            raw = p.stdout.replace(b'\r\n', b'\n', 0)  # Preserve binary body.
            sep = b'\r\n\r\n' if b'\r\n\r\n' in raw else b'\n\n'
            headers, body = raw.split(sep, 1)
            return headers.lower(), body

        headers, body = cgi(f'/{generation}.mp3')
        assert body == MEDIA and b'audio/mpeg' in headers
        print('PASS real CGI full stream proxy')
        headers, body = cgi(f'/{generation}.mp3', remote='[::ffff:127.0.0.1]')
        assert body == MEDIA and b'audio/mpeg' in headers
        print('PASS real CGI accepts observed bracketed mapped loopback')
        headers, body = cgi(f'/{generation}.mp3', byte_range='bytes=100-199')
        assert body == MEDIA[100:200] and b'206 partial content' in headers and b'bytes 100-199/' in headers
        trace = json.loads((tmp / f'stream-{generation}.json').read_text())
        assert trace['seekable'] is True
        print('PASS real CGI byte Range proxy')
        headers, body = cgi(f'/{generation}.mp3', method='HEAD')
        assert not body and b'content-length: 65792' in headers
        print('PASS real CGI HEAD proxy')
        cache = tmp / ('cache-' + 'c' * 32 + '.flac')
        cache.write_bytes(b'fLaC' + MEDIA)
        lease.write_text(json.dumps({'url': 'https://fixture.invalid/private?sign=test', 'codec': 'flac', 'file': str(cache), 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert body == cache.read_bytes() and b'audio/flac' in headers and b'accept-ranges: bytes' in headers
        print('PASS cached FLAC via neutral slot has full length and correct MIME')
        headers, body = cgi(f'/{generation}.bin', byte_range='bytes=2-19')
        assert body == cache.read_bytes()[2:20] and b'206 partial content' in headers and b'content-range: bytes 2-19/' in headers
        print('PASS cached FLAC byte Range is exact')
        headers, body = cgi(f'/{generation}.bin', byte_range='bytes=-8')
        assert body == cache.read_bytes()[-8:] and b'206 partial content' in headers
        print('PASS cached FLAC suffix Range is exact')
        headers, body = cgi(f'/{generation}.bin', method='HEAD')
        assert not body and b'content-length:' in headers and b'accept-ranges: bytes' in headers
        print('PASS cached FLAC HEAD has no body')
        headers, body = cgi(f'/{generation}.bin', byte_range='bytes=999999999-')
        assert not body and b'416 range not satisfiable' in headers
        print('PASS cached FLAC invalid Range fails closed')
        outside = tmp.parent / cache.name
        outside.write_bytes(b'private-file')
        lease.write_text(json.dumps({'url': 'https://fixture.invalid/audio', 'codec': 'flac', 'file': str(outside), 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert not body and b'410 gone' in headers
        print('PASS cached FLAC cannot expose a file outside its private directory')
        lease.write_text(json.dumps({'ended': True, 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert b'audio/wav' in headers and body[:4] == b'RIFF' and len(body) == 192044 and not any(body[44:])
        print('PASS cancelled unresolved slot produces a bounded graceful end')
        run(args, [ROOT / 'tests/prepare_job.php', td], env=env)
        prepared = json.loads((tmp / ('audio-ready-' + 'd' * 32 + '.json')).read_text())
        assert prepared['state'] == 'ready' and Path(prepared['file']).read_bytes().startswith(b'fLaC')
        assert not (tmp / ('cache-' + 'd' * 32 + '.mp4.part')).exists()
        print('PASS real cURL download-to-file and production PHP lossless remux job')
        saved_audio = Path(prepared['file']).read_bytes()
        run(args, [ROOT / 'tests/prepare_job.php', td], env=env)
        assert Path(prepared['file']).read_bytes() == saved_audio
        print('PASS duplicate preparation worker preserves the completed audio')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'aac'], env=env)
        aac_ready = json.loads((tmp / ('audio-ready-' + 'e' * 32 + '.json')).read_text())
        aac_file = Path(aac_ready['file'])
        aac_bytes = (ROOT / 'tests/fixtures/aac_probe.mp4').read_bytes()
        assert aac_ready['state'] == 'ready' and aac_file.suffix == '.mp4' and aac_file.read_bytes() == aac_bytes
        assert aac_bytes.index(b'moov') > aac_bytes.index(b'mdat')
        print('PASS real AAC download preserves a complete MP4 with moov at end byte for byte')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'aac'], env=env)
        assert aac_file.read_bytes() == aac_bytes
        print('PASS duplicate AAC worker preserves completed cache')
        lease.write_text(json.dumps({'url': 'https://expired.invalid/unavailable', 'codec': 'aac-mp4', 'file': str(aac_file), 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert body == aac_bytes and b'audio/mp4' in headers and b'accept-ranges: bytes' in headers
        print('PASS cached AAC is served completely without accessing its upstream URL')
        moov_start = aac_bytes.index(b'moov') - 4
        headers, body = cgi(f'/{generation}.bin', byte_range=f'bytes={moov_start}-')
        assert body == aac_bytes[moov_start:] and b'206 partial content' in headers and b'content-range: bytes ' in headers
        print('PASS cached AAC tail Range returns exact moov metadata')
        headers, body = cgi(f'/{generation}.bin', method='HEAD')
        assert not body and b'audio/mp4' in headers and b'content-length: ' + str(len(aac_bytes)).encode() in headers
        print('PASS cached AAC HEAD has complete length and no body')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'cancel-aac'], env=env)
        headers, body = cgi(f'/{generation}.bin')
        assert not aac_file.exists() and not body and b'410 gone' in headers
        print('PASS cancelling AAC deletes its cache and revokes serving')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'mp3'], env=env)
        mp3_ready = json.loads((tmp / ('audio-ready-' + 'f' * 32 + '.json')).read_text())
        mp3_file = Path(mp3_ready['file'])
        mp3_bytes = (ROOT / 'tests/fixtures/mp3_probe.mp3').read_bytes()
        assert mp3_ready['state'] == 'ready' and mp3_file.suffix == '.mp3' and mp3_file.read_bytes() == mp3_bytes
        print('PASS MP3 background download preserves original audio bytes')
        lease.write_text(json.dumps({'url': 'https://expired.invalid/unavailable', 'codec': 'mp3', 'file': str(mp3_file), 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert body == mp3_bytes and b'audio/mpeg' in headers and b'accept-ranges: bytes' in headers
        print('PASS cached MP3 uses local complete stream and MPEG MIME')
        headers, body = cgi(f'/{generation}.bin', byte_range='bytes=100-199')
        assert body == mp3_bytes[100:200] and b'206 partial content' in headers
        print('PASS cached MP3 Range is exact for native seeking')
        headers, body = cgi(f'/{generation}.bin', method='HEAD')
        assert not body and b'content-length: ' + str(len(mp3_bytes)).encode() in headers
        print('PASS cached MP3 HEAD reports complete length')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'cancel-mp3'], env=env)
        headers, body = cgi(f'/{generation}.bin')
        assert not mp3_file.exists() and not body and b'410 gone' in headers
        print('PASS cancelling MP3 deletes cache and revokes serving')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'mp3-tags'], env=env)
        tagged_ready = json.loads((tmp / ('audio-ready-' + 'f' * 32 + '.json')).read_text())
        tagged = Path(tagged_ready['file']).read_bytes()
        def audio_offset(data):
            if data[:3] != b'ID3':
                return 0
            size = 0
            for byte in data[6:10]:
                size = size * 128 + byte
            return size + 10 + (10 if data[3] == 4 and data[5] & 16 else 0)
        assert tagged_ready['tagged'] is True and tagged[:4] == b'ID3\x03'
        assert 'Название теста'.encode('utf-16-le') in tagged and 'Исполнитель теста'.encode('utf-16-le') in tagged
        print('PASS actual MP3 job embeds Station title and artist in ID3v2.3')
        assert tagged[audio_offset(tagged):] == mp3_bytes[audio_offset(mp3_bytes):]
        print('PASS tagged MP3 job preserves every MPEG audio byte including encoder timing data')
        lease.write_text(json.dumps({'url': 'https://expired.invalid/unavailable', 'codec': 'mp3', 'file': tagged_ready['file'], 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.bin')
        assert body == tagged and b'audio/mpeg' in headers
        print('PASS actual neutral-slot CGI serves per-track ID3 metadata with complete audio')
        headers, body = cgi(f'/{generation}.mp3')
        assert body == tagged and b'audio/mpeg' in headers and b'content-length: ' + str(len(tagged)).encode() in headers
        print('PASS actual qualified MP3-slot CGI preserves ID3 tags, MPEG MIME and full length')
        run(args, [ROOT / 'tests/prepare_job.php', td, 'cancel-mp3'], env=env)
        lease.write_text(json.dumps({'url': 'http://fixture.invalid/audio.mp3?token=synthetic-secret', 'codec': 'mp3', 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.mp3', remote='192.168.1.9')
        assert b'403 forbidden' in headers and not body
        print('PASS real CGI rejects LAN callers')
        headers, body = cgi(f'/{generation}.mp3', remote='[::ffff:192.168.1.9]')
        assert b'403 forbidden' in headers and not body
        print('PASS real CGI rejects bracketed mapped LAN address')
        lease.write_text(json.dumps({'url': 'http://fixture.invalid/redirect', 'codec': 'm3u8', 'expires': 2147483600}))
        headers, body = cgi(f'/{generation}.m3u8')
        assert body.startswith(b'#EXTM3U') and b'fixture.invalid' not in body
        children = [json.loads(p.read_text()) for p in tmp.glob(f'lease-{generation}-*.json')]
        assert {c['url'] for c in children} == {'http://fixture.invalid/new/key', 'http://fixture.invalid/new/path/audio.aac'}
        print('PASS real CGI HLS redirects and relative key/media URLs')
        lease.write_text(json.dumps({'url': 'https://signed.invalid/secret?token=private', 'codec': 'mp3', 'expires': 2147483600, 'title': 'Artist — Song', 'duration': 200}))
        headers, body = cgi(f'/{generation}.m3u', script='playlist')
        assert body.decode('utf-8').startswith('#EXTM3U\n#EXTINF:200,Artist — Song\n') and b'/audio/' in body and b'signed.invalid' not in body and b'private' not in body
        print('PASS real CGI native playlist contains clean metadata and only local media URL')
        headers, body = cgi(f'/{generation}.m3u', script='playlist', method='HEAD')
        assert not body and b'content-length:' in headers
        print('PASS real CGI playlist HEAD')
        headers, body = cgi(f'/{generation}.m3u', script='playlist', remote='192.168.1.9')
        assert b'403 forbidden' in headers and not body
        print('PASS real CGI playlist rejects LAN access')
        lease.unlink()
        headers, body = cgi(f'/{generation}.mp3')
        assert b'410 gone' in headers
        print('PASS real CGI rejects revoked playback lease')
        headers, body = cgi(f'/{generation}.m3u', script='playlist')
        assert b'410 gone' in headers and not body
        print('PASS real CGI playlist rejects revoked lease')
        qid, future = 'b' * 32, 'c' * 32
        qpath = tmp / f'queue-{qid}.json'
        q = {'id': qid, 'ext': 'mp4', 'slots': [generation, future], 'titles': {'0': 'Artist — Song'}, 'expires': 2147483600}
        qpath.write_text(json.dumps(q))
        pending = tmp / f'lease-{future}.json'
        stub = {'pending': True, 'queue': qid, 'expires': 2147483600}
        pending.write_text(json.dumps(stub))
        headers, body = cgi(f'/{qid}.m3u', script='playlist')
        assert body.count(b'/audio/') == 2 and b'private' not in body and 'Artist — Song'.encode() in body and 'Музыка'.encode() in body
        print('PASS real CGI persistent native playlist has reserved future slots without guessed tracks')
        headers, body = cgi(f'/{qid}.m3u', script='playlist', remote='192.168.1.9')
        assert b'403 forbidden' in headers and not body
        print('PASS real CGI persistent playlist remains loopback only')
        started = time.monotonic()
        headers, body = cgi(f'/{future}.mp4', method='HEAD')
        assert b'audio/mp4' in headers and not body and time.monotonic() - started < 3
        print('PASS future slot HEAD does not wait for Station or block metadata scans')
        waiting, errors = [], []
        def request_future():
            try:
                waiting.append(cgi(f'/{future}.mp4'))
            except Exception as exc:
                errors.append(type(exc).__name__)
        thread = threading.Thread(target=request_future)
        thread.start()
        time.sleep(0.3)
        assert thread.is_alive(), 'Future slot returned before Station selection'
        ready = tmp / 'ready.tmp'
        ready.write_text(json.dumps({'url': 'http://fixture.invalid/audio.mp4?token=synthetic-secret', 'codec': 'flac-mp4', 'expires': 2147483600}))
        os.replace(ready, pending)
        thread.join(timeout=6)
        assert not thread.is_alive() and not errors and waiting and waiting[0][1] == MEDIA
        print('PASS real future slot GET waits and streams only after Station fills its lease')
        pending.write_text(json.dumps(stub))
        waiting.clear()
        thread = threading.Thread(target=request_future)
        thread.start()
        time.sleep(0.3)
        assert thread.is_alive()
        qpath.unlink()
        thread.join(timeout=6)
        assert not thread.is_alive() and not errors and b'410 gone' in waiting[0][0] and not waiting[0][1]
        print('PASS disconnect cancels an actual waiting CGI slot without serving stale music')
        q['expires'] = 1
        qpath.write_text(json.dumps(q))
        headers, body = cgi(f'/{qid}.m3u', script='playlist')
        assert b'410 gone' in headers and not body
        print('PASS real CGI rejects expired native queue')
        origin.shutdown()

        listener = socket.socket()
        listener.bind(('127.0.0.1', 0))
        listener.listen()
        received, errors = [], []

        def ws_fixture():
            try:
                context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                if args.legacy_tls_fixture:
                    context.minimum_version = ssl.TLSVersion.TLSv1
                    context.set_ciphers('ALL:@SECLEVEL=0')
                context.load_cert_chain(td / 'cert.pem', td / 'key.pem')
                conn, _ = listener.accept()
                with context.wrap_socket(conn, server_side=True) as s:
                    s.settimeout(5)
                    data = b''
                    while b'\r\n\r\n' not in data:
                        data += s.recv(4096)
                    key = next(l.split(b':', 1)[1].strip() for l in data.split(b'\r\n') if l.lower().startswith(b'sec-websocket-key:'))
                    accept = base64.b64encode(hashlib.sha1(key + b'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest())
                    s.sendall(b'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + accept + b'\r\n\r\n')
                    body = b'{"state":{"playing":true,"playerState":{"id":123456789012345678}},"extra":{"appState":"' + b'A' * 262144 + b'"}}'
                    s.sendall(bytes([129, 127]) + struct.pack('!Q', len(body)) + body)
                    data = s.recv(4096)
                    n, pos = data[1] & 127, 2
                    if n == 126:
                        n, pos = struct.unpack('!H', data[2:4])[0], 4
                    while len(data) < pos + 4 + n:
                        data += s.recv(4096)
                    mask = data[pos:pos + 4]
                    decoded = bytes(v ^ mask[i % 4] for i, v in enumerate(data[pos + 4:pos + 4 + n]))
                    received.append(json.loads(decoded))
            except Exception as exc:
                errors.append(str(exc))

        worker = threading.Thread(target=ws_fixture, daemon=True)
        worker.start()
        out = run(args, [ROOT / 'tests/ws_client.php', f'wss://127.0.0.1:{listener.getsockname()[1]}', td / 'cert.pem'])
        worker.join(timeout=6)
        listener.close()
        assert not errors, errors
        assert received and received[0]['payload'] == {'command': 'softwareVersion'}
        assert received[0]['conversationToken'] == 'synthetic-device-token'
        assert isinstance(received[0]['sentTime'], (int, float))
        print('PASS real TLS WebSocket handshake, masked Glagol envelope, 64-bit track ID and 256 KiB appState')
        print('TOTAL 44 transport integration checks passed')


if __name__ == '__main__':
    main()
