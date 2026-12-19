#!/bin/sh
umask 077
INSTALL=$(CDPATH= cd "$(dirname "$0")/.." && pwd) || exit 1
export DUB_INSTALL="$INSTALL"
. "$INSTALL/bin/runtime.sh"
case "$1" in ''|*[!0-9a-f]*) exit 1;; esac
[ "${#1}" -eq 32 ] || exit 1
case "$2" in audio|cover) ;; *) exit 1;; esac
export DUB_AUDIO_JOB="$1" DUB_MUSIC_KIND="$2" DUB_DATA="$3" DUB_TMP="$4"
[ -x "$DUB_PHP" ] || exit 2
cd "$INSTALL/bin" || exit 2
unset REQUEST_METHOD QUERY_STRING PHP_DEBUG
export REDIRECT_STATUS=200 SCRIPT_FILENAME="$INSTALL/music10_worker.php"
exec "$DUB_PHP" -c "$INSTALL/bin" -f "$INSTALL/music10_worker.php" </dev/null >/dev/null 2>&1
