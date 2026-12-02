"""Real CA and SAN verification, with no authorization sent to untrusted peers."""
import argparse
import base64
import hashlib
from pathlib import Path
import socket
import ssl
import subprocess
import tempfile
import threading

ROOT = Path(__file__).resolve().parents[1]


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', required=True)
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--legacy-tls-fixture', action='store_true')
    args = ap.parse_args()
    with tempfile.TemporaryDirectory(prefix='tls-identity-') as td:
        td = Path(td)
        cmd = [args.php, *args.php_arg]
        subprocess.run([*cmd, str(ROOT / 'tests/make_tls_identity.php'), str(td)], capture_output=True, check=True, timeout=20)
        for mode in ('good', 'wrong-name', 'untrusted-ca'):
            listener = socket.socket()
            listener.bind(('127.0.0.1', 0))
            listener.listen()
            listener.settimeout(8)
            received, errors = [], []

            def serve():
                try:
                    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                    if args.legacy_tls_fixture:
                        context.minimum_version = ssl.TLSVersion.TLSv1
                        context.set_ciphers('ALL:@SECLEVEL=0')
                    cert = 'wrong' if mode == 'wrong-name' else 'good'
                    context.load_cert_chain(td / f'{cert}-cert.pem', td / f'{cert}-key.pem')
                    conn, _ = listener.accept()
                    try:
                        with context.wrap_socket(conn, server_side=True) as s:
                            s.settimeout(4)
                            data = b''
                            while b'\r\n\r\n' not in data:
                                chunk = s.recv(2048)
                                if not chunk:
                                    break
                                data += chunk
                                assert len(data) < 32768
                            if not data:
                                return
                            received.append(data)
                            key = next(l.split(b':', 1)[1].strip() for l in data.split(b'\r\n') if l.lower().startswith(b'sec-websocket-key:'))
                            accept = base64.b64encode(hashlib.sha1(key + b'258EAFA5-E914-47DA-95CA-C5AB0DC85B11').digest())
                            s.sendall(b'HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Protocol: v2\r\nSec-WebSocket-Accept: ' + accept + b'\r\n\r\n')
                    except (ssl.SSLError, ConnectionResetError, ConnectionAbortedError):
                        if mode == 'good':
                            raise
                except Exception as exc:
                    errors.append(str(exc))

            worker = threading.Thread(target=serve, daemon=True)
            worker.start()
            ca = td / ('other-ca.pem' if mode == 'untrusted-ca' else 'ca.pem')
            result = subprocess.run([*cmd, str(ROOT / 'tests/tls_identity_client.php'), f'wss://localhost:{listener.getsockname()[1]}/', str(ca), mode], capture_output=True, timeout=10)
            worker.join(timeout=6)
            listener.close()
            assert result.returncode == 0 and not errors and not worker.is_alive(), (mode, result.stdout, result.stderr, errors)
            if mode == 'good':
                assert len(received) == 1 and b'Authorization: OAuth TEST_ONLY\r\n' in received[0]
            else:
                assert not received, 'Credentials reached a peer with wrong identity or untrusted CA'
            print('PASS verified TLS identity:', mode)
    print('TOTAL 3 strict TLS identity checks passed')


if __name__ == '__main__':
    main()
