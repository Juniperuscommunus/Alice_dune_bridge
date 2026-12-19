# Third-party notices

This distribution adapts protocol and synchronization logic from AlexxIT/YandexStation, commit `5c460f6abd9ff88ffc72a3b53179d405a75f1ac4`, Copyright (c) 2020 AlexxIT, MIT License. Full text: `licenses/YandexStation-MIT.txt` in the installation package and `plugin/licenses/YandexStation-MIT.txt` in the source package. The implementation is a PHP adaptation, without a dependency on Home Assistant, aiohttp, PyJWT or Python on the device.

`vendor/qrcode.php` is QRCode for PHP5 by Kazuhiko Arase, Copyright (c) 2009 Kazuhiko Arase, MIT License, source commit `83b7e8fe3fddd3b0368dbafd6ce56995bd25e3c8`. Full license: `licenses/qrcode-MIT.txt`. Modifications: `QRCode::createNullArray`, `createData`, `createBytes` explicitly declared static for modern PHP test compatibility. The original copyright header is retained. GD image generation is unused.

`certs/cacert.pem` contains the curl CA certificate bundle derived from Mozilla certificate data, MPL 2.0. Full license: `licenses/Mozilla-MPL-2.0.txt`; sources and retrieval hash: `SOURCES.md`. No changes were made to this certificate bundle.

The official Dune SDK examples were read as interface documentation. Their helper framework is not copied into this package. Names of APIs, message fields, protocol constants and service endpoints are identified in `SOURCES.md`.

Yandex and Dune HD names identify interoperated services/devices. This prototype is not an official product of either company.

## 1.0.3 queue interface research

MarshalX/yandex-music-api was consulted at commit 9ca132e5c18a72aab779c1fc68c169380a9357d0 (GNU LGPL version 3). Only interface facts were used: the two GET endpoints, X-Yandex-Music-Device schema and queue/track wire field names. No Python implementation, models or source files from that project are copied or incorporated in this distribution. The new PHP probe and its state handling are original code under this project's license. Pinned file hashes are recorded in UPSTREAM_LOCK.json. Repository and license: https://github.com/MarshalX/yandex-music-api/tree/9ca132e5c18a72aab779c1fc68c169380a9357d0 and https://github.com/MarshalX/yandex-music-api/blob/9ca132e5c18a72aab779c1fc68c169380a9357d0/LICENSE .

## Ynison observer in 1.0.4

lib/ynison_probe.php adapts the initial inactive remote-control registration from MarshalX/yandex-music-api, ynison/messages.py build_full_state_request, commit 9ca132e5c18a72aab779c1fc68c169380a9357d0. The module is distributed under LGPL-3.0-only. Changes dated 2026-11-22: PHP implementation, bounded passive-first observer, sanitized diagnostic report and correlation with Glagol. It does not include playback/volume/queue-control builders. Full license texts: licenses/yandex-music-api-LGPL-3.0.txt and licenses/GPL-3.0.txt. Corresponding source is this plain-text PHP file; the complete application source, tests and build.py are provided in the source archive.

Users may replace or modify this module and rebuild using Python 3 build.py without a proprietary compiler, key or bundled executable. The plugin does not prohibit replacement or reverse engineering for debugging such modifications. No warranty is provided. Other original project files retain the MIT license; the existing QR/CA/AlexxIT notices remain applicable.
