# Validation of 3.1.7

Playback baseline: 3.0.7. This release reverts the 3.1.x startup-position and switching changes. It adds an isolated player-close observer to the 3.0.7 bridge and retains compact diagnostics from 3.1.6.

Run `python tests/run317.py` on the development computer. The runner checks PHP syntax and behavior using both installed PHP 5.3 and PHP 8 runtimes. Detailed results are in `validation/RESULTS_3.1.7.json`.

`startup307.php`, `persistent_hifi.php`, `transitions305.php`, `eof306.php` and `playback306.php` exercise the original playback behavior. `rollback317.php` exercises close detection, initial navigator preparation, pause, blank next-track metadata, ready-job cancellation, concurrent source updates and both engine transitions. `diagnostics310.php` verifies the 256 KiB log bound, suppression of repetitive/verbose records and credential redaction.

The legacy `cleanup213.php` chain requires full HTTP replies and verbose diagnostic events; that logging contract was retired by compact diagnostics. It remains as historical test source but is not part of this release's test suite. UI release-number expectations are updated to 3.1.7. Playback tests retain their original assertions.

Hardware testing: NOT RUN. No installation, reboot, audible playback, gapless or radio reliability result is claimed for 3.1.7. Tests use adapters and cannot certify firmware behavior or Yandex responses. Remaining device checks: cold music start; already-playing music; natural next; manual next; music-to-radio; radio-to-music; station change; closing both players; volume restoration; covers.
