#!/bin/sh
umask 077
INSTALL=$(CDPATH= cd "$(dirname "$0")/.." && pwd) || exit 1
export DUB_INSTALL="$INSTALL"
. "$INSTALL/bin/runtime.sh"
case "$1" in ''|*[!0-9a-f]*) exit 1;; esac
[ "${#1}" -eq 32 ] || exit 1
export DUB_AUDIO_JOB="$1"
PHP="${FS_PREFIX}/firmware_ext/php/php-cgi"
[ -x "$PHP" ] || exit 1
cd "$INSTALL/bin" || exit 1
unset REQUEST_METHOD QUERY_STRING PHP_DEBUG
export REDIRECT_STATUS=200 SCRIPT_FILENAME="$INSTALL/prepare_audio.php"
exec "$PHP" -c "$INSTALL/bin" -f "$INSTALL/prepare_audio.php" </dev/null >/dev/null 2>&1
