"""Loopback-only real TLS/WebSocket check: synthetic credentials and messages."""
import argparse
import base64
import hashlib
import json
from pathlib import Path
import socket
import ssl
import struct
import subprocess
import tempfile
import threading

ROOT = Path(__file__).resolve().parents[1]


def read_exact(s, count):
    value = b''
    while len(value) < count:
        chunk = s.recv(count - len(value))
        if not chunk:
            raise AssertionError('Early EOF')
        value += chunk
    return value


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', required=True)
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--legacy-tls-fixture', action='store_true')
    args = ap.parse_args()
    with tempfile.TemporaryDirectory(prefix='yn-tls-') as td:
        td = Path(td)
        conf = td / 'openssl.cnf'
        conf.write_text('[req]\ndistinguished_name = dn\n[dn]\nCN = localhost\n')
        subprocess.run([args.php, *args.php_arg, str(ROOT / 'tests/make_cert.php'), str(td), str(conf)], check=True, capture_output=True, timeout=10)
        for mode in ('good', 'protocol', 'auth'):
            listener = socket.socket()
            listener.bind(('127.0.0.1', 0))
            listener.listen()
            listener.settimeout(8)
            errors, captured = [], []

            def serve():
                try:
                    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                    if args.legacy_tls_fixture:
                        context.minimum_version = ssl.TLSVersion.TLSv1
                        context.set_ciphers('ALL:@SECLEVEL=0')
                    context.load_cert_chain(td / 'cert.pem', td / 'key.pem')
                    conn, _ = listener.accept()
                    with context.wrap_socket(conn, server_side=True) as s:
                        s.settimeout(5)
                        header = b''
                        while b'\r\n\r\n' not in header:
                            header += read_exact(s, 1)
                            assert len(header) < 32768
                        headers = dict(line.split(b':', 1) for line in header.split(b'\r\n')[1:] if b':' in line)
                        headers = {k.lower(): v.strip() for k, v in headers.items()}
                        assert headers[b'origin'] == b'https://music.yandex.ru'
                        assert headers[b'authorization'] == b'OAuth TEST_ONLY'
                        protocols = headers[b'sec-websocket-protocol'].split(b', ')
                        assert protocols[:2] == [b'Bearer', b'v2'] and protocols[2].startswith(b'%7B')
                        if mode == 'auth':
                            s.sendall(b'HTTP/1.1 401 Unauthorized\r\nContent-Length: 0\r\nConnection: close\r\n\r\n')
                            return
                        accept = base64.b64encode(hashlib.sha1(headers[b'sec-websocket-key'] + b'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest())
                        protocol = b'v2' if mode == 'good' else b'not-offered'
                        s.sendall(b'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: ' + accept + b'\r\nSec-WebSocket-Protocol: ' + protocol + b'\r\n\r\n')
                        if mode != 'good':
                            return
                        body = b'{"playerState":{"playerQueue":{"playableList":[{"playableId":9223372036854775806}]}}}'
                        s.sendall(bytes([129, len(body)]) + body)
                        head = read_exact(s, 2)
                        assert head[0] == 129 and head[1] & 128
                        length = head[1] & 127
                        if length == 126:
                            length = struct.unpack('!H', read_exact(s, 2))[0]
                        elif length == 127:
                            length = struct.unpack('!Q', read_exact(s, 8))[0]
                        assert length < 10000
                        mask = read_exact(s, 4)
                        payload = read_exact(s, length)
                        captured.append(json.loads(bytes(v ^ mask[i % 4] for i, v in enumerate(payload))))
                except Exception as exc:
                    errors.append(str(exc))

            worker = threading.Thread(target=serve, daemon=True)
            worker.start()
            result = subprocess.run([args.php, *args.php_arg, str(ROOT / 'tests/ynison_transport_client.php'), f'wss://127.0.0.1:{listener.getsockname()[1]}', str(td / 'cert.pem'), mode], capture_output=True, timeout=10)
            worker.join(timeout=6)
            listener.close()
            assert result.returncode == 0 and not worker.is_alive() and not errors, (mode, result.stdout, result.stderr, errors)
            if mode == 'good':
                msg = captured[0]
                assert msg['updateFullState']['isCurrentlyActive'] is False
                assert msg['updateFullState']['device']['capabilities']['canBePlayer'] is False
                assert msg['activityInterceptionType'] == 'DO_NOT_INTERCEPT_BY_DEFAULT'
            print('PASS Ynison TLS transport:', mode)
    print('TOTAL 3 Ynison transport checks passed')


if __name__ == '__main__':
    main()
