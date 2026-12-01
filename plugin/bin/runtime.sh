# Sourced by the launcher and CGI wrappers. Uses only Dune firmware components.
if [ -z "$FS_PREFIX" ]; then
  case "$DUB_INSTALL" in
    */flashdata/plugins/*) FS_PREFIX=${DUB_INSTALL%%/flashdata/plugins/*} ;;
    */firmware_ext/plugins/*) FS_PREFIX=${DUB_INSTALL%%/firmware_ext/plugins/*} ;;
  esac
fi
export FS_PREFIX
# This is the firmware-library environment documented for Dune PHP CGI.
LD_LIBRARY_PATH="${FS_PREFIX}/firmware/lib:/lib:/usr/lib${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"
PATH="${FS_PREFIX}/firmware/bin:${FS_PREFIX}/bin:/bin:/usr/bin${PATH:+:$PATH}"
export LD_LIBRARY_PATH PATH
unset PHP_DEBUG
