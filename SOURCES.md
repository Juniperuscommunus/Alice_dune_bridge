# Источники и протоколы

## Зафиксированные версии

- [AlexxIT/YandexStation](https://github.com/AlexxIT/YandexStation), commit **`5c460f6abd9ff88ffc72a3b53179d405a75f1ac4`**, от 2026-11-13. README, `config_flow.py`, `yandex_session.py`, `yandex_glagol.py`, `yandex_quasar.py`, `yandex_music.py`, `yandex_station.py`, `protobuf.py`, `utils.py`, `quasar_info.py`, `stream.py`. MIT, полный текст лицензии приложен.
- [QRCode for PHP5, Kazuhiko Arase](https://github.com/kazuhikoarase/qrcode-generator), commit **`83b7e8fe3fddd3b0368dbafd6ce56995bd25e3c8`**. MIT. В трёх служебных методах `QRCode` добавлен `static`, чтобы один и тот же код работал и на PHP 5.3, и в локальных тестах PHP 8. PNG формируется собственной функцией без GD.
- [CA bundle curl/Mozilla](https://curl.se/docs/caextract.html), данные Mozilla от **2026-11-05**, получено 2026-11-20. SHA-256 поставляемого PEM: `427c064216761a1e72a8b30f0d954d08cb6e4435a82091fb865afd20c8497285`. Лицензия MPL 2.0 приложена.

## Изученные документы Dune

- [Неофициальный справочник](https://dunehd-plugin-notes.pages.dev/): quick-start, php-environment, php-http, plugin-operations, plugin-packaging, plugin-signing, plugin-recipes-network, ip-control, playback, controls-reference, platform-models, platform-firmware и compat-matrix.
- [Официальный SDK плагинов](https://files.dune-hd.com/sdk/doc/html/plugins.html): манифест, `DunePluginFw`, контролы, действия, `global_actions`, размещение запускаемых файлов, установка и подпись.
- [Окружение и различия платформ](https://files.dune-hd.com/sdk/doc/html/dune_devel_info.html): `FS_PREFIX`, Android 11+, запуск shell через интерпретатор, запрет поставки собственных бинарных программ на этой платформе.
- [Официальный IP Control](https://dune-hd.com/firmware/ip_control/dune_ip_control_overview.txt): protocol 1–5, XML-ответ, `status`, `launch_media_url`, `set_playback_state`, `playback_action=stop`, параметры версий/модели.
- Прочитан официальный пример [demo2](https://files.dune-hd.com/sdk/plugins/dune_plugin_demo2.2011_12_22.zip): структура, `DefaultDunePluginFw`, `ControlFactory`, `DemoSetupScreen`. Проверены манифест, `plugin_env.sh` и `daemon-ctl` из [linux_code_demo](https://files.dune-hd.com/sdk/plugins/dune_plugin_linux_code_demo.2014_03_20.zip); его скрипты в пакет не копировались.
- [Linux UAPI v6.12, in.h](https://github.com/torvalds/linux/blob/v6.12/include/uapi/linux/in.h): числовые константы `IPPROTO_IP=0`, `IP_MULTICAST_TTL=33` для Android/Linux, если PHP 5.3 не экспортирует имена.
- [Справка Яндекса по музыке](https://alice.yandex.ru/support/ru/station/audio) и [управлению очередью](https://alice.yandex.ru/support/ru/station/skills/audio-settings.html): обычные музыкальные команды остаются задачей Алисы.

## Фактические интерфейсы

| Звено | Реализация в AlexxIT / документации | Использовано здесь |
|---|---|---|
| QR | `YandexSession.get_qr/login_qr/login_cookies` | `pwl-yandex`, `__CSRF__`, `password/submit` без пароля, `magic/code`, `magic/code/status`, `sessions/get_session`, `token_by_sessionid` |
| Сохранённая сессия | `refresh_cookies/login_token/get_music_token` | Проверка `iot?storage=1`, x-token → cookies / music-token; реальные client ID из MIT-исходника |
| Список устройств | `YandexQuasar.init` | `GET /m/v3/user/devices`, `households[].all[]`, `quasar_info` |
| Локальная колонка | `YandexIOListener`, `YandexGlagol` | `_yandexio._tcp.local.`, TXT `deviceId/platform`, SRV host/port; `GET glagol/token`; WSS по обнаруженному адресу |
| Команда Миди | `YandexGlagol.send/ping` | `conversationToken`, UUID `id`, `payload`, `sentTime` в миллисекундах; `softwareVersion`, `ping`, `setVolume` |
| Состояние Миди | `YandexStationBase.async_set_state` | `state.playing`, `state.aliceState`, `state.volume`, `state.playerState.id/type/progress/duration/title` |
| Подключение и отключение | README «Получение команд от станции»; `YandexQuasar.connect/get_voice_trigger`, `YandexStationBase.on_update` | WSS `updates_url`, `update_scenario_list`, `update_states`, история `/m/user/scenarios/history`, запуск `/m/v4/user/scenarios/launches/{id}`; прямой server_action/text_action выбранного устройства с разными !/?; запасная история, свежесть и дедупликация |
| Музыкальный псевдоним | `scenario_speaker_action`, `YandexSession.request`, `YandexQuasar.send/add_scenario` | `scenario.trigger.voice`, `scenarios.steps.actions.v2`, `devices.capabilities.quasar.server_action`, `text_action`; CSRF из `iot`, POST/PUT `/m/v4/user/scenarios` |
| Поток трека | `yandex_music.get_file_info/sign` | `GET api.music.yandex.net/get-file-info`, `ts/trackId/quality/codecs/transports/sign`, `result.downloadInfo.url/codec` |
| FM / интернет-радио | `utils.get_radio_info`, `protobuf.py` | base64 protobuf `extra.appState[6][3][7]`, JSON `scenario_meta.queue_item`, protobuf `[7][1]`, HLS |
| Поток штатному плееру | IP Control + SDK `LaunchMediaUrlActionData` | `plugin_launcher` к скрытой точке входа → SDK `launch_media_url`, локальный HTTP URL, `caption`, `internal_player_only` |
| Пауза/продолжение/позиция | IP Control protocol 1, остановка protocol 5 | `set_playback_state(speed=0/256,position=...)`, `playback_action(action=stop)` после проверки собственной подписи |
| Меню и запуск | SDK + quick-start / async-worker справочника | `setup://applications`, контролы, `boot_end/gui_start/install/update/uninstall`, отдельный встроенный `php-cgi -f` |

`DubWebSocket`, локальный CGI-прокси, файлы запросов и метка владения — собственная реализация. Их URL и поля не выдаются за API Яндекса. Публичные неофициальные интерфейсы Яндекса могут меняться; QR/локальная связь ранее подтверждены пользователем, а в 0.1.9 на Dune проверены разрешение настоящего трека аккаунта и данные через локальный прокси. Для ранней 0.1.9 полный перенос ещё не был подтверждён; последующие аппаратные результаты 1.0.11 вынесены в DEVICE_RESULTS_1.0.11_RU.md.

Сохранение `LaunchMediaUrlActionData.caption` в IP Control `playback_caption`, нативная визуализация, окружение `php-cgi` и декодеры — **гипотезы интеграции, защищённые проверками во время работы**, требующие оборудования. Это не результаты испытания Dune.


## Версия 3.1.0

Онлайн-обновления: https://dunehd-plugin-notes.pages.dev/online-upgrade/ (CC BY 4.0, примеры MIT-0).
HLS: https://www.rfc-editor.org/rfc/rfc8216. Нативное извлечение AAC из MPEG-TS и ADTS, без FFmpeg на устройстве. Тестовые AAC/TS-файлы — синтетический тон, сформированный FFmpeg; при извлечении кадры сравниваются побайтно.

Версии и хеши сторонних исходников сохранены в UPSTREAM_LOCK.json. Лицензии: THIRD_PARTY.md и plugin/licenses. Журналы устройств и результаты локальной отладки в дистрибутив не входят.
