#!/bin/sh
umask 077
INSTALL=$(CDPATH= cd "$(dirname "$0")/.." && pwd) || exit 1
export DUB_INSTALL="$INSTALL"
. "$INSTALL/bin/runtime.sh"
PHP="${FS_PREFIX}/firmware_ext/php/php-cgi"
[ -x "$PHP" ] || exit 1
cd "$INSTALL/bin" || exit 1
unset REQUEST_METHOD QUERY_STRING PHP_DEBUG
export REDIRECT_STATUS=200 SCRIPT_FILENAME="$INSTALL/write_network_log.php"
exec "$PHP" -c "$INSTALL/bin" -f "$INSTALL/write_network_log.php" </dev/null >/dev/null 2>&1
