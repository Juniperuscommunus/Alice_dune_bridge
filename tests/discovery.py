"""Real loopback UDP exchange through native sockets and the stream fallback."""
import argparse
import json
from pathlib import Path
import socket
import struct
import subprocess
import threading

ROOT = Path(__file__).resolve().parents[1]
SERVICE = '_yandexio._tcp.local.'
INSTANCE = 'fixture.' + SERVICE
HOST = 'fixture.local.'


def name(value):
    return b''.join(bytes([len(v)]) + v.encode() for v in value.rstrip('.').split('.')) + b'\0'


def answer(qname, kind, payload):
    return struct.pack('!6H', 0, 0x8400, 0, 1, 0, 0) + name(qname) + struct.pack('!HHIH', kind, 1, 120, len(payload)) + payload


def question(packet):
    pos, labels = 12, []
    while packet[pos]:
        length = packet[pos]
        pos += 1
        labels.append(packet[pos:pos+length].decode())
        pos += length
    kind, cls = struct.unpack('!HH', packet[pos+1:pos+5])
    assert cls == 0x8001, 'mDNS query must request a unicast response'
    return '.'.join(labels) + '.', kind


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php', required=True)
    ap.add_argument('--php-arg', action='append', default=[])
    args = ap.parse_args()
    total = 0
    for mode, disabled, backend in [('sockets', '', 'sockets'), ('fallback', 'socket_create', 'stream'),
                                    ('unavailable', 'socket_create,stream_socket_server', 'none'),
                                    ('lossy', '', 'sockets'), ('mixed-case', '', 'sockets'), ('hint', '', 'sockets')]:
        udp = socket.socket(socket.AF_INET, socket.SOCK_DGRAM)
        udp.bind(('127.0.0.1', 0))
        udp.settimeout(0.1)
        stop = threading.Event()
        queries, errors = [], []

        def serve():
            while not stop.is_set():
                try:
                    packet, peer = udp.recvfrom(65535)
                except socket.timeout:
                    continue
                try:
                    qname, kind = question(packet)
                    queries.append((qname, kind))
                    if mode == 'lossy' and (qname, kind) == (SERVICE, 12) and queries.count((qname, kind)) == 1:
                        continue
                    if (qname, kind) == (SERVICE, 12):
                        payload = name(INSTANCE)
                    elif (qname, kind) == (INSTANCE, 33):
                        payload = struct.pack('!HHH', 0, 0, 1961) + name(HOST)
                    elif (qname, kind) == (INSTANCE, 16):
                        fields = [b'deviceId=synthetic-midi', b'platform=yandexmidi']
                        payload = b''.join(bytes([len(v)]) + v for v in fields)
                    elif (qname, kind) == (HOST, 1):
                        payload = socket.inet_aton('127.0.0.2')
                    else:
                        raise AssertionError('Unexpected query')
                    owner = qname.upper() if mode == 'mixed-case' and kind in (33, 16) else qname
                    if mode == 'mixed-case' and kind == 33:
                        payload = struct.pack('!HHH', 0, 0, 1961) + name(HOST.upper())
                    udp.sendto(answer(owner, kind, payload), peer)
                except Exception as exc:
                    errors.append(str(exc))

        worker = threading.Thread(target=serve, daemon=True)
        worker.start()
        cli = [args.php, *args.php_arg]
        if disabled:
            cli += ['-d', 'disable_functions=' + disabled]
        try:
            result = subprocess.run(cli + [str(ROOT / 'tests/udp_client.php'), str(udp.getsockname()[1]), mode], capture_output=True, text=True, timeout=8)
            assert result.returncode == 0, result.stderr
            value = json.loads(result.stdout)
            assert value['diagnostic']['backend'] == backend, value
            assert not errors, errors
            if mode == 'unavailable':
                assert value['error'] == 'mdns_socket' and not queries, value
                print('PASS unavailable UDP backends report numeric/enum diagnostics without raw errors')
            else:
                device = value['devices']['synthetic-midi']
                assert device == {'device_id': 'synthetic-midi', 'platform': 'yandexmidi', 'host': '127.0.0.2', 'port': 1961}, device
                assert set(queries) == {(SERVICE, 12), (INSTANCE, 33), (INSTANCE, 16), (HOST, 1)}, queries
                if mode == 'lossy':
                    assert queries.count((SERVICE, 12)) >= 2
                if mode == 'hint':
                    assert '192.168.1.9' in value['destinations']
                print('PASS real UDP PTR/SRV/TXT/A discovery via ' + backend + ' / ' + mode)
            total += 1
        finally:
            stop.set()
            worker.join(timeout=2)
            udp.close()
    print('TOTAL', total, 'UDP discovery checks passed')


if __name__ == '__main__':
    main()
