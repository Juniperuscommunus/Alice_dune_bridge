# Alice Dune bridge 3.1.7

Restore the 3.0.7 playback implementation after regressions in 3.1.x. Music uses the persistent Hi-Fi queue and radio uses the ordinary native HLS player, as in 3.0.7. The first song uses the original one-time post-launch synchronization.

This release retains Settings entry points, the original icon configuration, JPG radio logos, compact opt-in diagnostics capped at 256 KiB, and online-update support. Closing confirmed playback disconnects the bridge and restores Station volume. Pause and intentional engine changes keep the bridge connected.

See [release notes](RELEASE_NOTES_3.1.7_RU.md) and [validation](VALIDATION_3.1.7.md). Hardware playback has **not** been tested for this build. Offline tests do not establish device stability.

Build after successful offline validation: `python build.py`. The ZIP installer, update archive, source archive and checksums are generated in `dist`.
