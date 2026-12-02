# Release validation 3.1.6

Execution: Windows PHP 5.3, actual Bridge/Dune/cache-job code, scripted native
and Station I/O. See validation/RESULTS_3.1.6.json for the executed checks.

regression316.php is also executable against the previous 3.1.5 root. It
reproduces failures before the fix: initial stopped-OSD launch, engine stop
ending in stopped OSD, late owned decoder URL, delayed radio appState, and
the conflicting startup timeout. It explicitly replays the reported
radio-to-music case where an old radio snapshot appears after the new music
has started, and verifies that the new lease is not revoked. Foreign movie
protection is checked separately. Both complete playback and preparation
are checked for the stopped-OSD transition.

Cold-start response-loss tests execute the native start and then throw the
same HTTP-timeout exception as cURL. They verify the music lease stays alive,
the initial command is issued once, and only the exact new native URL can
acknowledge it. A timeout without native execution must fail within the launch
deadline; explicit HTTP rejection remains a failure. The inspected 3.1.5
native trace shows cold Hi-Fi preparation outlasting the six-second HTTP
client timeout; the new tests do not assume immediate command completion.

The runner retains the preceding twelve release groups and adds regression316.
Manifest build checks compare all entry points structurally with an exact
fixture from the user's attached 3.0.7, including icon/badge parameters.
The installation ZIP and updater TGZ must have identical contents and valid
checksums; radio PNG duplicates and the segmented-radio transport are absent.

Device evidence: read-only ADB/native IP status and filtered logcat from the
installed 3.1.5. The native log confirms initial position=3 was requested and
the Hi-Fi decoder started, followed by stream completion. It does not itself
prove which bridge branch caused the user's abort. New-build hardware testing
has not been performed; no current radio playback was interrupted.
