#!/bin/sh
# Interpreter is supplied by Dune firmware; no bundled ELF and no root escalation.
umask 077
INSTALL=$(CDPATH= cd "$(dirname "$0")/.." && pwd) || exit 1
case "$0" in /*) ;; *) exec sh "$INSTALL/bin/service.sh" "$@" ;; esac
export DUB_INSTALL="$INSTALL"
. "$INSTALL/bin/runtime.sh"
ROUTE="${FS_PREFIX}/config/plugins_data/yandex_dune_bridge"
DATA="${FS_PREFIX}/flashdata/plugins_data/yandex_dune_bridge"
TEMP="${FS_PREFIX}/tmp/plugins/yandex_dune_bridge"
# This file contains only shell-quoted SDK paths, written by main.php, no credentials.
[ -f "$ROUTE/paths.sh" ] && . "$ROUTE/paths.sh"
DATA=${2:-$DATA}
TEMP=${3:-$TEMP}
export DUB_DATA="$DATA" DUB_TMP="$TEMP" DUB_INSTALL="$INSTALL"
export DUB_MODE="$1"
CONTROL="$ROUTE/daemon"
export DUB_CONTROL="$CONTROL"
unset PHP_DEBUG
mkdir -p "$DATA" "$TEMP" "$CONTROL" || exit 1
chmod 700 "$DATA" "$TEMP" "$CONTROL"
PHP=
for php_candidate in "${FS_PREFIX}/firmware_ext/php/php-cgi" "${FS_PREFIX}/firmware/bin/php-cgi" "${FS_PREFIX}/firmware/bin/php" "${FS_PREFIX}/bin/php-cgi"; do
  if [ -x "$php_candidate" ]; then PHP="$php_candidate"; break; fi
done
export DUB_PHP="$PHP"
. "$INSTALL/bin/service_identity.sh"
boot_code() {
  printf '{"code":"%s","updated":%s}\n' "$1" "$(date +%s)" > "$TEMP/launch.json.$$.new"
  chmod 600 "$TEMP/launch.json.$$.new"
  mv -f "$TEMP/launch.json.$$.new" "$TEMP/launch.json"
}
if [ -f "$CONTROL/stopping.flag" ] && { [ "$1" = boot ] || [ "$1" = manual ]; }; then
  controller_pid=$(cat "$CONTROL/controller.pid" 2>/dev/null)
  if dub_controller_is_owned "$controller_pid"; then exit 0; fi
  # Recover an interrupted update after a crash/cold boot via the same bounded
  # stop path, rather than clearing a lock that another worker might own.
  set -- restart "$DATA" "$TEMP"
  export DUB_MODE=restart
fi
cleanup_handoff() {
  cleanup_owner=$(cat "$CONTROL/controller.pid" 2>/dev/null)
  if [ "$cleanup_owner" = "$$" ]; then rm -f "$CONTROL/stopping.flag" "$CONTROL/controller.pid"; fi
}
trap cleanup_handoff 0
[ "$1" = install ] && rm -f "$CONTROL/uninstall.flag" "$TEMP/uninstall.flag"
if [ "$1" = uninstall ]; then : > "$CONTROL/uninstall.flag"; : > "$TEMP/uninstall.flag"; fi
if [ "$1" != uninstall ] && { [ -f "$CONTROL/uninstall.flag" ] || [ -f "$TEMP/uninstall.flag" ]; }; then exit 0; fi
case "$1" in
  stop|uninstall|restart|install)
    # Block concurrent boot/manual starts throughout the handoff. These paths
    # survive SDK recreation of the temporary plugin directory.
    printf '%s\n' "$$" > "$CONTROL/controller.pid.$$.new"
    mv -f "$CONTROL/controller.pid.$$.new" "$CONTROL/controller.pid"
    : > "$CONTROL/stopping.flag"
    : > "$CONTROL/stop.flag"
    : > "$TEMP/stop.flag"
    stop_round=0
    stop_pids=$(dub_owned_workers)
    while [ -n "$stop_pids" ] && [ "$stop_round" -lt 8 ]; do
      sleep 1
      stop_round=$((stop_round+1))
      stop_pids=$(dub_owned_workers)
    done
    [ "$(cat "$CONTROL/controller.pid" 2>/dev/null)" = "$$" ] || exit 0
    # Migration from releases whose lock/PID lived in tmp: inspect every exact
    # worker invocation, not just the newest PID file. Never signal GUI PHP,
    # another plugin, or a process merely mentioning service.php in an argument.
    for stop_pid in $stop_pids; do
      if dub_worker_is_owned "$stop_pid"; then kill -TERM "$stop_pid" 2>/dev/null; fi
    done
    if [ -n "$stop_pids" ]; then sleep 2; fi
    stop_pids=$(dub_owned_workers)
    for stop_pid in $stop_pids; do
      if dub_worker_is_owned "$stop_pid"; then kill -KILL "$stop_pid" 2>/dev/null; fi
    done
    if [ -n "$stop_pids" ]; then sleep 1; fi
    if [ -n "$(dub_owned_workers)" ]; then boot_code SERVICE_STOP_FAILED; exit 1; fi
    [ "$(cat "$CONTROL/controller.pid" 2>/dev/null)" = "$$" ] || exit 0
    rm -f "$CONTROL/service.pid" "$TEMP/service.pid"
    # Restore only our own external artwork after the last old worker has exited.
    if [ -x "$PHP" ]; then
      (unset REQUEST_METHOD QUERY_STRING; export REDIRECT_STATUS=200 SCRIPT_FILENAME="$INSTALL/bin/artwork_cleanup.php"; "$PHP" -c "$INSTALL/bin" -f "$INSTALL/bin/artwork_cleanup.php" </dev/null >/dev/null 2>&1)
    fi
    # Also cancel CGI requests waiting on the old native queue if a worker
    # required forced termination and could not run endQueue itself.
    rm -f "$TEMP"/music10-job-*.json "$TEMP"/queue-*.json "$TEMP"/lease-*.json
    rm -f "$TEMP"/audio-job-*.json "$TEMP"/audio-ready-*.json "$TEMP"/audio-lock-* "$TEMP"/cache-* "$TEMP"/cover-*.id3 "$TEMP"/cover-used-*.flag "$TEMP"/art-*.jpg
    if [ "$1" = uninstall ]; then
      rm -f "$DATA/auth.json" "$DATA/cookies.txt" "$DATA/qr-auth.json" "$DATA/restore.json" "$DATA/station-endpoint.json" "$DATA/ynison-observer.json"
      rm -f "$TEMP/qr.png" "$TEMP/active.json" "$TEMP/ynison-probe.json" "$TEMP/queue-probe.json"
      rm -f "$ROUTE/paths.json" "$ROUTE/paths.sh"
      rm -f "$CONTROL/stopping.flag"
      sync
      exit 0
    fi
    rm -f "$CONTROL/stopping.flag" "$CONTROL/stop.flag" "$TEMP/stop.flag"
    [ "$1" = stop ] && exit 0
    ;;
esac
# A stop/update in progress owns the handoff; a manual window cannot clear it.
[ -f "$CONTROL/stopping.flag" ] && exit 0
# Already owned service: avoid another PHP preflight and duplicate worker.
case "$1" in
  boot|manual)
    if [ ! -f "$CONTROL/stop.flag" ] && [ ! -f "$TEMP/stop.flag" ]; then
      existing_service=$(cat "$CONTROL/service.pid" 2>/dev/null)
      if dub_service_is_owned "$existing_service"; then exit 0; fi
    fi
    ;;
esac
# Autostart is checked in PHP; shell never parses credential/config files.
[ -x "$PHP" ] || { boot_code PHP_NOT_FOUND; exit 1; }
cd "$INSTALL/bin" || exit 1
unset REQUEST_METHOD QUERY_STRING
export REDIRECT_STATUS=200
boot_code PHP_STARTING
rm -f "$TEMP/runtime.json"
export SCRIPT_FILENAME="$INSTALL/bin/preflight.php"
"$PHP" -c "$INSTALL/bin" -f "$INSTALL/bin/preflight.php" </dev/null >/dev/null 2>&1
RC=$?
if [ "$RC" -ne 0 ]; then
  if [ -f "$TEMP/runtime.json" ]; then boot_code PHP_MODULES_MISSING; else boot_code PHP_START_FAILED; fi
  exit 1
fi
if [ ! -f "$TEMP/runtime.json" ]; then boot_code PHP_START_FAILED; exit 1; fi
boot_code PHP_READY
export SCRIPT_FILENAME="$INSTALL/service.php"
"$PHP" -c "$INSTALL/bin" -f "$INSTALL/service.php" </dev/null >/dev/null 2>&1 &
exit 0
