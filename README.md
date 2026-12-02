# Alice Dune bridge 3.1.6

Standalone Yandex Station to Dune bridge, based on the user's attached 3.0.7.
Music uses native Hi-Fi with the existing progressive FLAC/MP3 transport.
Radio uses the ordinary native player and the original continuous HLS relay.
No segmented M4A radio transport is included.

Install the ZIP over the existing plugin. Account configuration is retained.
The entry is in Setup / Applications. Update checks use the repository's schema-2 feed.

Run the release checks with `python tests/run.py --php PATH_TO_PHP`, then
`python build.py`. The build command only creates artifacts; it never publishes.
The runner records the actual result in `validation/RESULTS_3.1.6.json`.
Older tests retained from 3.0.7 describe historical behavior; the previous
start-from-zero/seek expectations are superseded by `transitions315.php`.

See RELEASE_NOTES_3.1.6_RU.md and VALIDATION_3.1.6.md.

Entry points match the attached 3.0.7 manifest: Setup / Applications.
See regression316.php for delayed native status and radio metadata replays.
