#!/bin/sh
umask 077
INSTALL=$(CDPATH= cd "$(dirname "$0")/.." && pwd) || exit 1
export DUB_INSTALL="$INSTALL"
case "$1" in ''|*[!0-9a-f]*) exit 1;; esac
[ "${#1}" -eq 32 ] || exit 1
export DUB_AUDIO_JOB="$1"
DIAG="$2/audio-shell-$1"
printf 'START %s\n' "$$" > "$DIAG"
. "$INSTALL/bin/runtime.sh"
PHP="${FS_PREFIX}/firmware_ext/php/php-cgi"
if [ ! -x "$PHP" ]; then printf 'PHP_MISSING\n' >> "$DIAG"; exit 1; fi
cd "$INSTALL/bin" || { printf 'CHDIR_FAILED\n' >> "$DIAG"; exit 1; }
unset REQUEST_METHOD QUERY_STRING PHP_DEBUG
export REDIRECT_STATUS=200 SCRIPT_FILENAME="$INSTALL/prepare_audio.php"
printf 'PHP_EXEC\n' >> "$DIAG"
(
  "$PHP" -c "$INSTALL/bin" -f "$INSTALL/prepare_audio.php" </dev/null >/dev/null
  RC=$?
  printf 'EXIT %s\n' "$RC" >> "$DIAG"
) 2>&1 | awk 'NR<=8 { code="STDERR_PRESENT"; if ($0 ~ /not found|No such file/) code="FILE_OR_LOADER_MISSING"; else if ($0 ~ /Permission denied/) code="PERMISSION_DENIED"; else if ($0 ~ /symbol|shared librar/) code="LIBRARY_ERROR"; else if ($0 ~ /Segmentation/) code="PROCESS_CRASH"; print code; fflush(); }' > "$2/audio-stderr-$1"
