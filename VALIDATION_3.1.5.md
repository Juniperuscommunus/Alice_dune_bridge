# Release validation 3.1.5

The authoritative execution result is `validation/RESULTS_3.1.5.json`.
Tests run on Windows PHP 5.3 with local files and simulated native HTTP/Station
adapters. No live account, Dune installation or actual radio playback is used.

The release runner checks PHP syntax and twelve test groups: persistent music
queue, direct initial offset, mute acknowledgement and timeout, offset ignored
by firmware, both engine transitions, intentional stop versus user close,
pause, cancellation during preparation, cover timing, natural EOF, radio
metadata/logos/relay, MP3 tags, music mapping and artwork workers, and bounded
privacy-preserving diagnostics. New transition scenarios use actual Bridge,
Dune, audio-job and queue implementations, with only external I/O simulated.

The former 3.0.7 tests that expect a first-track seek are historical and are
superseded by `transitions315.php`. This does not claim all historical scripts
pass unchanged. The lease-GC host check reports a filesystem limitation and
is not counted as a passing release test.

Build checks validate version 3015, updater URL/checksum, no radio PNGs or M4A
transport, all 81 JPEG catalog references, archive CRC, equal ZIP/TGZ payloads,
shell file endings and modes, absence of credentials/logs/native executables,
and reproducible ZIP bytes. Hardware behavior and real first-offset accuracy
remain to be checked on the user's Dune.
