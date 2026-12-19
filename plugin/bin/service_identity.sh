#!/bin/sh
# Functions only. Match an interpreter and its exact -f script argument.
dub_cmdline_matches() {
  match_lines=$1
  match_php=$2
  match_script=$3
  match_first=$(printf '%s\n' "$match_lines" | head -n 1)
  [ "$match_first" = "$match_php" ] || return 1
  match_previous=
  while IFS= read -r match_arg; do
    if [ "$match_previous" = -f ] && [ "$match_arg" = "$match_script" ]; then return 0; fi
    match_previous=$match_arg
  done <<EOF_ARGS
$match_lines
EOF_ARGS
  return 1
}
dub_owned_workers() {
  for scan_file in /proc/[0-9]*/cmdline; do
    [ -r "$scan_file" ] || continue
    scan_lines=$(tr '\000' '\n' < "$scan_file" 2>/dev/null) || continue
    if dub_cmdline_matches "$scan_lines" "$PHP" "$INSTALL/service.php" || dub_cmdline_matches "$scan_lines" "$PHP" "$INSTALL/prepare_audio.php" || dub_cmdline_matches "$scan_lines" "$PHP" "$INSTALL/music10_worker.php"; then
      scan_dir=${scan_file%/cmdline}
      printf '%s\n' "${scan_dir##*/}"
    fi
  done
}
dub_worker_is_owned() {
  case "$1" in ''|*[!0-9]*) return 1 ;; esac
  [ -r "/proc/$1/cmdline" ] || return 1
  verify_lines=$(tr '\000' '\n' < "/proc/$1/cmdline" 2>/dev/null) || return 1
  dub_cmdline_matches "$verify_lines" "$PHP" "$INSTALL/service.php" || dub_cmdline_matches "$verify_lines" "$PHP" "$INSTALL/prepare_audio.php" || dub_cmdline_matches "$verify_lines" "$PHP" "$INSTALL/music10_worker.php"
}

dub_controller_is_owned() {
  case "$1" in ''|*[!0-9]*) return 1 ;; esac
  [ -r "/proc/$1/cmdline" ] || return 1
  controller_lines=$(tr '\000' '\n' < "/proc/$1/cmdline" 2>/dev/null) || return 1
  controller_first=$(printf '%s\n' "$controller_lines" | head -n 1)
  case "$controller_first" in sh|*/sh|ash|*/ash) ;; *) return 1 ;; esac
  printf '%s\n' "$controller_lines" | grep -F -x -q "$INSTALL/bin/service.sh"
}

dub_service_is_owned() {
  case "$1" in ''|*[!0-9]*) return 1 ;; esac
  [ -r "/proc/$1/cmdline" ] || return 1
  service_lines=$(tr '\000' '\n' < "/proc/$1/cmdline" 2>/dev/null) || return 1
  dub_cmdline_matches "$service_lines" "$PHP" "$INSTALL/service.php"
}
