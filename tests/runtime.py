"""Exercise actual CGI preflight, background worker IPC and process locking."""
import argparse
import http.server
import json
import os
from pathlib import Path
import subprocess
import tempfile
import threading
import time
import xml.etree.ElementTree as ET

ROOT = Path(__file__).resolve().parents[1]
VERSION = ET.parse(ROOT / 'plugin/dune_plugin.xml').findtext('version').split('-')[0]


class DuneFixture(http.server.BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        body = b'<command_result><param name="protocol_version" value="5"/><param name="product_id" value="tv188b"/><param name="firmware_version" value="261021_0117_r25"/><param name="player_state" value="navigator"/></command_result>'
        self.send_response(200)
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def write_request(path, value):
    # Match production IPC: publish a complete JSON file by atomic replacement.
    # A direct write exposes an empty file to the concurrently polling worker.
    pending = path.with_name(path.name + '.pending')
    pending.write_text(json.dumps(value), encoding='utf-8')
    pending.replace(path)


def wait_json(path, predicate, timeout=8):
    end = time.monotonic() + timeout
    while time.monotonic() < end:
        try:
            value = json.loads(path.read_text())
            if predicate(value):
                return value
        except (FileNotFoundError, PermissionError, json.JSONDecodeError):
            pass
        time.sleep(0.05)
    raise AssertionError('Timed out waiting for ' + path.name)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--php-cgi', required=True)
    ap.add_argument('--php-arg', action='append', default=[])
    ap.add_argument('--shell', help='Optional POSIX shell executable for launcher checks')
    ap.add_argument('--shell-arg', action='append', default=[])
    args = ap.parse_args()
    if args.shell:
        for name in ('bin/service.sh', 'bin/service_identity.sh', 'bin/runtime.sh', 'www/cgi-bin/audio', 'www/cgi-bin/qr', 'www/cgi-bin/playlist'):
            subprocess.run([args.shell, *args.shell_arg, '-n', str(ROOT / 'plugin' / name)], check=True, capture_output=True, timeout=10)
        print('PASS POSIX syntax for launcher runtime and CGI wrappers')
        script = 'DUB_INSTALL="$1"; FS_PREFIX="$2"; LD_LIBRARY_PATH=; . "$1/bin/runtime.sh"; [ "$LD_LIBRARY_PATH" = "$2/firmware/lib:/lib:/usr/lib" ]'
        subprocess.run([args.shell, *args.shell_arg, '-c', script, 'runtime-test', str(ROOT / 'plugin'), '/fixture-prefix'], check=True, capture_output=True, timeout=10)
        print('PASS empty inherited loader environment is repaired')
        script = 'DUB_INSTALL="$2/flashdata/plugins/yandex_dune_bridge"; unset FS_PREFIX; . "$1/bin/runtime.sh"; [ "$FS_PREFIX" = "$2" ]'
        subprocess.run([args.shell, *args.shell_arg, '-c', script, 'runtime-test', str(ROOT / 'plugin'), '/fixture-prefix'], check=True, capture_output=True, timeout=10)
        print('PASS absent FS_PREFIX is recovered from actual installation layout')
        identity = '''. "$1/bin/service_identity.sh"
expected_php=/fixture/php-cgi
expected_script=/fixture/yandex/service.php
good=$(printf '%s\\n' "$expected_php" -c /fixture/bin -f "$expected_script")
dub_cmdline_matches "$good" "$expected_php" "$expected_script" || exit 1
bad=$(printf '%s\\n' /fixture/python -f "$expected_script")
! dub_cmdline_matches "$bad" "$expected_php" "$expected_script" || exit 2
bad=$(printf '%s\\n' "$expected_php" -f /fixture/other/service.php)
! dub_cmdline_matches "$bad" "$expected_php" "$expected_script" || exit 3
bad=$(printf '%s\\n' "$expected_php" -f "$expected_script.backup")
! dub_cmdline_matches "$bad" "$expected_php" "$expected_script" || exit 4
bad=$(printf '%s\\n' "$expected_php" --help "$expected_script")
! dub_cmdline_matches "$bad" "$expected_php" "$expected_script" || exit 5
bad=$(printf '%s\\n' "$expected_php" -f /fixture/other.php "echo $expected_script")
! dub_cmdline_matches "$bad" "$expected_php" "$expected_script" || exit 6
'''
        subprocess.run([args.shell, *args.shell_arg, '-c', identity, 'identity-test', str(ROOT / 'plugin')], check=True, capture_output=True, timeout=10)
        print('PASS worker identity accepts only the interpreter with its exact -f script argument')
        # Run the real stop launcher with an isolated empty worker inventory.
        # This checks the handoff PID and EXIT cleanup, not PHP service logic.
        with tempfile.TemporaryDirectory(prefix='dub-launcher-') as launcher_td:
            fixture = Path(launcher_td)
            install = fixture / 'prefix/flashdata/plugins/yandex_dune_bridge'
            (install / 'bin').mkdir(parents=True)
            for source_name in ('service.sh', 'runtime.sh'):
                (install / 'bin' / source_name).write_bytes((ROOT / 'plugin/bin' / source_name).read_bytes())
            (install / 'bin/service_identity.sh').write_text(
                'dub_owned_workers() { cat "$CONTROL/controller.pid" >> "$CONTROL/observed.pid"; }\n'
                'dub_worker_is_owned() { return 1; }\n'
                'dub_controller_is_owned() { return 1; }\n'
                # Filesystem flush is outside this isolated cleanup test.
                'sync() { :; }\n', encoding='utf-8')
            launcher = (install / 'bin/service.sh').as_posix()
            # BusyBox on Windows resolves /Users/... on the current drive;
            # retain a leading slash so the Linux launcher sees an absolute $0.
            if os.name == 'nt':
                launcher = launcher[2:]
            environment = {**os.environ, 'FS_PREFIX': str(fixture / 'prefix')}
            queue_tmp = fixture / 'prefix/tmp/plugins/yandex_dune_bridge'
            queue_tmp.mkdir(parents=True)
            (queue_tmp / 'queue-test.json').write_text('{}')
            (queue_tmp / 'lease-test.json').write_text('{}')
            (queue_tmp / 'keep.json').write_text('{}')
            result = subprocess.run([args.shell, *args.shell_arg, launcher, 'stop'],
                                    env=environment, capture_output=True, timeout=15)
            assert result.returncode == 0, 'Launcher stop failed'
            control_path = fixture / 'prefix/config/plugins_data/yandex_dune_bridge/daemon'
            observed = (control_path / 'observed.pid').read_text().splitlines()
            assert observed and all(value.isdigit() and int(value) > 0 for value in observed), 'Controller PID is not numeric'
            assert len(set(observed)) == 1, 'Handoff changed controller identity'
            assert not (control_path / 'controller.pid').exists(), 'Controller PID leaked after exit'
            assert not (control_path / 'stopping.flag').exists(), 'Stop handoff leaked after exit'
            assert not list(queue_tmp.glob('queue-*.json')) and not list(queue_tmp.glob('lease-*.json')), 'Old CGI waits survived controller stop'
            assert (queue_tmp / 'keep.json').exists(), 'Unrelated temporary data removed'
            plugin_data = fixture / 'prefix/flashdata/plugins_data/yandex_dune_bridge'
            plugin_data.mkdir(parents=True, exist_ok=True)
            (plugin_data / 'station-endpoint.json').write_text('{}')
            (plugin_data / 'ynison-observer.json').write_text('{}')
            (plugin_data / 'config.json').write_text('{"autostart":false}')
            removed = subprocess.run([args.shell, *args.shell_arg, launcher, 'uninstall'], env=environment, capture_output=True, timeout=15)
            assert removed.returncode == 0 and not (plugin_data / 'station-endpoint.json').exists() and not (plugin_data / 'ynison-observer.json').exists(), 'Uninstall retained own cached state'
            assert (control_path / 'uninstall.flag').exists(), 'Uninstall did not prevent late restart'
        print('PASS actual stop launcher records numeric PID, cleans handoff and cancels old queue leases')
    with tempfile.TemporaryDirectory(prefix='dub-runtime-') as td:
        td = Path(td)
        data, tmp = td / 'data', td / 'tmp'
        data.mkdir()
        tmp.mkdir()
        control = td / 'prefix/config/plugins_data/yandex_dune_bridge/daemon'
        env = {**os.environ, 'DUB_DATA': str(data), 'DUB_TMP': str(tmp), 'DUB_MODE': 'manual',
               'FS_PREFIX': str(td / 'prefix'), 'SCRIPT_FILENAME': str(ROOT / 'plugin/bin/preflight.php'), 'REDIRECT_STATUS': '200'}
        preflight = [args.php_cgi, '-c', str(ROOT / 'plugin/bin'), *args.php_arg, '-f', str(ROOT / 'plugin/bin/preflight.php')]
        result = subprocess.run(preflight, env=env, capture_output=True, timeout=10)
        assert result.returncode == 0, 'Full preflight failed'
        assert json.loads((tmp / 'runtime.json').read_text())['code'] == 'PHP_READY'
        print('PASS actual php-cgi preflight writes ready state')
        result = subprocess.run([args.php_cgi, '-n', '-f', str(ROOT / 'plugin/bin/preflight.php')], env=env, capture_output=True, timeout=10)
        state = json.loads((tmp / 'runtime.json').read_text())
        assert result.returncode == 1 and state['code'] == 'PHP_MODULES_MISSING' and 'curl_init' in state['missing']
        print('PASS missing CGI extensions produce safe module diagnostics')
        origin = http.server.ThreadingHTTPServer(('127.0.0.1', 0), DuneFixture)
        threading.Thread(target=origin.serve_forever, daemon=True).start()
        env.update(SCRIPT_FILENAME=str(ROOT / 'plugin/service.php'), HD_HTTP_LOCAL_PORT=str(origin.server_port), no_proxy='127.0.0.1', NO_PROXY='127.0.0.1')
        worker_cmd = [args.php_cgi, '-c', str(ROOT / 'plugin/bin'), *args.php_arg, '-f', str(ROOT / 'plugin/service.php')]
        gc_unknown = tmp / ('lease-' + 'a' * 32 + '.json')
        gc_expired = tmp / ('lease-' + 'b' * 32 + '.json')
        gc_unknown.write_text('{}')
        gc_expired.write_text(json.dumps({'expires': int(time.time()) - 1}))
        worker_log = open(td / 'worker-test.log', 'w+b')
        worker = subprocess.Popen(worker_cmd, env=env, stdout=worker_log, stderr=worker_log)
        try:
            status = wait_json(tmp / 'status.json', lambda s: s.get('service') and s.get('version') == VERSION)
            assert not status['account'] and not status['bridge']
            assert status.get('ynison_probe_code') == 'YN_IDLE' and status.get('queue_probe_code') == 'QUEUE_IDLE'
            assert status['runtime_probe']['code'] == 'DUNE_READY' and status['runtime_probe']['port'] == origin.server_port
            print('PASS real background worker starts without an account or playback')
            gc_status = wait_json(tmp / 'status.json', lambda s: isinstance(s.get('lease_gc'), dict) and s['lease_gc'].get('kept_unknown') == 1)
            assert gc_unknown.exists() and not gc_expired.exists() and gc_status['lease_gc']['removed_expired'] == 1
            print('PASS actual service collection retains unreadable-shaped data instead of treating it as expired')
            original_pid = (control / 'service.pid').read_text()
            assert status['pid'] == int(original_pid) and (control / 'service.lock').exists() and not (tmp / 'service.lock').exists()
            print('PASS singleton lock and authoritative PID survive outside the SDK temporary directory')
            other = subprocess.run(worker_cmd, env=env, capture_output=True, timeout=10)
            assert other.returncode == 0 and worker.poll() is None and (tmp / 'service.pid').read_text() == original_pid
            print('PASS second actual CGI worker cannot take the singleton lock')
            replacement_tmp = td / 'sdk-recreated-tmp'
            replacement_tmp.mkdir()
            replacement_env = {**env, 'DUB_TMP': str(replacement_tmp)}
            other = subprocess.run(worker_cmd, env=replacement_env, capture_output=True, timeout=10)
            assert other.returncode == 0 and worker.poll() is None and not (replacement_tmp / 'service.pid').exists()
            assert (control / 'service.pid').read_text() == original_pid
            print('PASS replacing the whole SDK temp path cannot create a second service')
            (tmp / 'service.pid').unlink()
            other = subprocess.run(worker_cmd, env=env, capture_output=True, timeout=10)
            assert other.returncode == 0 and worker.poll() is None and (control / 'service.pid').read_text() == original_pid
            print('PASS deletion of the old temporary PID cannot bypass the durable singleton')
            write_request(tmp / 'request-phone-start.json', {'op': 'phone_test_start'})
            phone = wait_json(tmp / 'status.json', lambda s: s.get('phone_test_remaining', 0) > 0)
            assert 170 <= phone['phone_test_remaining'] <= 180 and not phone['phone_test_ready']
            print('PASS real worker arms bounded phone test but never reports ready without account history')
            write_request(tmp / 'request-phone-end.json', {'op': 'phone_test_end'})
            wait_json(tmp / 'status.json', lambda s: s.get('phone_test_remaining', 0) == 0)
            print('PASS real worker disarms the phone test through IPC')
            rid = 'c' * 16
            write_request(tmp / 'login-ui.json', {'id': rid, 'op': 'login_cancel', 'created': int(time.time())})
            write_request(tmp / 'request-cancel.json', {'op': 'login_cancel', 'request_id': rid})
            progress = wait_json(tmp / 'login-progress.json', lambda p: p.get('state') == 'cancelled')
            assert progress['id'] == rid
            print('PASS actual worker consumes correlated login request files')
        except Exception:
            worker_log.flush()
            worker_log.seek(0)
            print('WORKER TEST DIAGNOSTIC:', worker_log.read()[-2500:].decode(errors='replace'))
            raise
        finally:
            (control / 'stop.flag').write_text('')
            try:
                worker.wait(timeout=10)
            except subprocess.TimeoutExpired:
                worker.terminate()
                worker.wait(timeout=5)
            origin.shutdown()
            worker_log.close()
        assert not (tmp / 'service.pid').exists() and not (control / 'service.pid').exists()
        assert json.loads((tmp / 'status.json').read_text())['service'] is False
        print('PASS worker stop removes PID and reports stopped state')
        (control / 'stopping.flag').write_text('')
        other = subprocess.run(worker_cmd, env=env, capture_output=True, timeout=10)
        assert other.returncode == 0 and (control / 'stopping.flag').exists() and not (control / 'service.pid').exists()
        print('PASS manual startup cannot clear an in-progress update handoff')
        print('TOTAL 13 CGI runtime checks passed')


if __name__ == '__main__':
    main()
