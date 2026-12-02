# 3.0.2

Восстановлена синхронизация позиции первой песни со Станцией. FLAC-исправление 3.0.1 сохранено. В журнале 3.0.1 подтверждены шесть запусков FLAC без отказов. Подробности: FIX_3.0.2_RU.md.

# 3.0.1

Допуск округления временных шкал MP4 до одного movie tick и подробная диагностика trimmed_edit. Автоматическая начальная перемотка потоковой музыки отключена: первая песня теперь играет с начала файла. Подробнее: FIX_3.0.1_RU.md.

# 3.0.0 — потоковая музыка

Стабильная версия: 2.0.23. Проверочная версия 3 запрашивает FLAC, затем FLAC-in-MP4, затем MP3; начинает работу после подготовки метаданных, передаёт аудио через HTTP без полного скачивания. Радио остаётся на прежнем пути. Подробности, ограничения и проверка на устройстве: FIX_3.0.0_RU.md.

# 2.0.23

Показываются только обложки от 320×320: минимальный размер проверяется по обеим сторонам. Запрос 600×600, повторный запрос 320×320. Маленькие картинки не растягиваются. Подробнее: FIX_2.0.23_RU.md.

# 2.0.22

Обложка подтверждается после завершения буферизации и при первом подтверждённом движении позиции трека. Подробности: FIX_2.0.22_RU.md; результаты: validation-results.json. Нужна визуальная проверка на устройстве.

# Обновление 2.0.21

Изменены момент публикации отдельной обложки и выравнивание элементов главного окна; подробности FIX_2.0.21_RU.md.

# Дополнение 2.0.15

Исправлена синхронизация паузы/продолжения при фоновой подготовке нового файла на основе журнала пользователя. Внешние протоколы и зависимости не менялись. Разбор: FIX_2.0.15_RU.md.

# Дополнение 2.0.14 (2026-11-29)

Подготовка запуска использует документированную имитацию TOP MENU AE51BF00 вместо main_screen. Источник: https://dune-hd.com/support/ip_control/dune_ip_control_overview.txt . Используется как проверка гипотезы; аппаратное исправление не подтверждено. Разбор: FIX_2.0.14_RU.md.

# Дополнение 2.0.13 (2026-11-29)

Удалён автоматический сценарий «Моя волна». Для подготовки нового запуска из свободного интерфейса используется документированная команда main_screen: https://dune-hd.com/support/ip_control/dune_ip_control_overview.txt . Аппаратное подтверждение в этой сессии отсутствует. Аудит: AUDIT_2.0.13_RU.md.

# Исходники 2.0.12

Изменён способ записи отладочного файла на USB и сообщения о неудачном включении. Новых зависимостей нет.

# Исходники 2.0.11

Изменён только поиск хранилища для отладки и пояснение при ошибке. Новых зависимостей нет.

# Исходники 2.0.10

Добавлен собственный PHP-модуль lib/debug.php для управляемой записи журнала на USB. Новых сторонних библиотек нет. Список использованного ПО и лицензий ниже.

# Изменение 2.0.9

Только интерфейс ответа на команды включения/отключения моста. Новых зависимостей нет.

# Изменение 2.0.8

Заменена ссылка основного icon_url на уже поставлявшийся прозрачный PNG 200×200. Новых зависимостей нет.

# Изменения 2.0.7

Основа 2.0.6. Удалён модельный список допуска, общая логика Hi-Fi/MP3 включается после существующей проверки функций для любой модели/совместимой сборки. Никаких новых API, библиотек или runtime-процессов.

# Изменения 2.0.6

Основа — 2.0.3. Добавлены только две кнопки, вызывающие существующие обработчики включения и отключения моста. Новых зависимостей и протоколов нет.

# Дополнение 2.0.3

Основа 2.0.2. Добавлены собственные PHP-функции предварительной загрузки и проверки картинок и ID3/APIC, без новых сторонних runtime-зависимостей. HLS-метаданные сверены с исходниками FFmpeg 7.1: https://ffmpeg.org/doxygen/7.1/hls_8c_source.html . PC FFmpeg используется только в проверках и не включён в плагин.

# Источники и привязка реализации

Изучено 20 ноября 2026 года. Снимки исходников AlexxIT для аудита сохранены в `reference/yandex/` в архиве исходников. Справочник Dune использован с его собственными ограничениями уровней доказательности: наблюдение на tv188b не означает проверки на восьми моделях.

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

## Исправление 0.1.1

В `runtime.sh` явно задаётся `LD_LIBRARY_PATH=$FS_PREFIX/firmware/lib:/lib:/usr/lib` с сохранением унаследованных путей: основание — php-environment §3.11 и §4.1 (наблюдения CGI tv188b r25 и async_worker r24). Это исправляет зависимость запуска от случайного окружения родителя; на пользовательской Dune причина старого отказа без её диагностики пока не установлена. Для `php-cgi` используются каталог `-c <bin>`, `SCRIPT_FILENAME` и `REDIRECT_STATUS=200`, по описанным CGI-обёрткам и примерам поставщиков. QR больше не зависит от CGI-обёртки: GUI получает обычный `plugin_file://` PNG.

20 ноября 2026 выполнены три реальных анонимных запроса к PWL API (страница, submit, magic/code): все HTTP 200, ссылка QR получена. Содержимое cookies, CSRF, track_id и QR-ссылки в отчёт не записывалось. Вход пользователя и музыкальный токен этим не проверены.

## Исправление раскладки 0.1.2

Основание — фотография пользователя с версии 0.1.1: PNG загружен, последующие контролы накладываются на изображение. По официальному SDK smart label является одной строкой. Добавлен документированный GuiVGapDef.vgap (kind=vgap), равный высоте QR с запасом; инструкция размещена перед изображением. Источник: https://files.dune-hd.com/sdk/doc/html/plugins.html — Label и VGap. Новых полей API не введено.

## Диагностика после входа, 0.1.3

Официальный IP Control: https://dune-hd.com/support/ip_control/dune_ip_control_overview.txt — cmd=status, XML command_result/param, protocol_version, player_state, product_id, firmware_version. Проверка использует только status. Для валидного read-only снимка разрешено отсутствие command_status; это совместимость клиента, не утверждение о захваченном ответе пользовательской Dune. У неё точная причина пока неизвестна. Изменяющие команды продолжают требовать явный command_status. Коды DUNE_* и STATION_* — собственная локальная диагностика, не поля API Яндекса/Dune.

## Окна 0.1.4

ShowDialog без GuiTimerDef используется для обычного состояния аккаунта и выбора колонки. Таймер только в ходе QR-входа; ChangeBehaviourActionData.actions/timer перевыставляет одноразовый timer без ResetControls для неизменившегося QR. Закрытия диалога из timer больше нет, место под QR резервируется VGap ещё в состоянии подготовки. Основание: официальный SDK plugins.html — ShowDialog, ResetControls, ChangeBehaviour, VGap. Поля и сетевые протоколы не добавлены.

## UDP 0.1.5

Фото пользователя: tv188b/261101_0347_r25, DUNE_READY/IP Control 6/порт 80, STATION_DISCOVERY_SOCKET. Наблюдаемое звено отказа — создание UDP-сокета; errno прежняя версия не сохраняла. Применены стандартные socket_create(AF_INET, SOCK_DGRAM, 0) и запасные stream_socket_server(udp://0.0.0.0:0, STREAM_SERVER_BIND), stream_socket_sendto, stream_socket_recvfrom, stream_set_blocking. Документация: https://www.php.net/manual/en/function.socket-create.php ; https://www.php.net/manual/en/function.stream-socket-server.php ; https://www.php.net/manual/en/function.stream-socket-sendto.php ; https://www.php.net/manual/en/function.stream-socket-recvfrom.php . Адрес сервиса и TXT-поля остаются из закреплённого AlexxIT. Никаких новых API Яндекса не добавлено. Потоковый запасной путь не задаёт multicast TTL; реальная совместимость с Миди проверяется отдельно.

## Сценарии 0.1.6

Повторно сверены get_voice_trigger, connect, scenario_speaker_action в сохранённом yandex_quasar.py и «Получение команд от станции» README AlexxIT на закреплённом commit. Используются те же GET /m/user/scenarios/history, /m/v4/user/scenarios/launches/{id}, trigger_type, launch_time, launch.steps.parameters.items, item.type/value.id, server_action/state.instance/value. Условие quasar_info у выбранного ID больше не обязательно: upstream нуждается в нём для распознавания произвольных устройств, а плагин уже знает выбранную колонку. Собственные baseline, 30-секундное окно, дедупликация, резервный опрос и SCENARIO_* — логика клиента, а не новые события/API Яндекса. Потеря уведомления и конкретный фильтр на пользовательской Dune пока не измерены.

Уточнение пользователя: приложение отвергает латиницу в названиях; фактические имена «Дуня подключение» и «Дуня отключение». Обязательные латинские имена были ошибкой клиента 0.1.5. В 0.1.6 эти русские имена явно проверяются вместе с маркерами; добавлены отдельные regression cases для обоих направлений без латиницы.

## Проверка и изменения 0.1.7, 22 ноября 2026

Прямой путь сверён со снимком core/yandex_quasar.py (connect → update_states → updated_devices → dispatch_update) и core/yandex_station.py (YandexStationBase.on_update → devices.capabilities.quasar.server_action → item.state). Значение text_action читается из скалярного state.value. Готовые HA-события по сети не ожидаются. История из get_voice_trigger сохранена как запасной путь с дополнительными ограничениями на повтор/время. Commit не менялся.

Реальная tv188b / 261101_0347_r25, IP Control 6: прочитан status без command_status; выполнен start_file_playback с внешним MP3; определён MPEG, is_video=0, позиция 0 → 1. Слышимость пользователь не подтвердил. На set_playback_state наблюдалось player_state=osd_screen; остановка зависла в playback_state=deinitializing, последующие команды отвечали timeout. После ручной перезагрузки снова navigator. Значение osd_screen — наблюдение только на этой связке, отсутствующее в старом перечне protocol 1, не заявленная универсальная особенность всех прошивок.

Тестовые источники, не включённые в плагин: короткий MP3 из https://www.w3schools.com/html/html5_audio.asp и музыкальный пример из https://www.soundhelix.com/audio-examples. Второй запрос не загрузился после зависания остановки первого. WAV временного тестового сервера не был запрошен Dune; причина доступа не установлена. Эти адреса не используются как заглушки Яндекс-потока в production.

## Исправление 0.1.8 и тест с телефона

Справочник quick-start (§2.3), firmware-bugs и IP Control перепроверены по сохранённым материалам 22 ноября. У скрытой bridge_start отсутствовал icon_url; атрибут добавлен, show_by_default=no сохранён. Это вероятная причина окна прямого запуска, не подтверждённая чтением регистрационного журнала данного плагина на устройстве. Документированный plugin_launcher/ep_media_url сохранён; произвольная схема запуска не введена. Проверка ZIP теперь требует иконку у этой точки, а не её отсутствие.

Обычная история по-прежнему требует scenario.trigger.voice. Только временное окно проверки с телефона разрешает иной trigger_type, при точном известном имени и совпадающем маркере действия выбранной колонки. Имена якобы существующего manual API/типа события не предполагаются: обрабатывается фактический launch по уже используемому интерфейсу AlexxIT. Новый прогон сначала фиксирует baseline; повторы ID и старые записи не принимаются.

На tv188b / 261101_0347_r25 в этой сессии выполнен только read-only status: navigator, protocol 6. Запуск аудио и изменение настроек устройства не выполнялись. Фото пользователя подтверждает окно «Приложение не может быть запущено напрямую» на 0.1.7; успех исправления и ручной сценарий должны пройти A/B-план.

## 0.1.9: фактическая диагностика tv188b / 261101_0347_r25

Собственный журнал службы подтвердил преждевременный ownership_lost сразу после player_starting при native callback и отсутствии stream-запросов. Фактический CGI REMOTE_ADDR оказался bracketed IPv4-mapped loopback [::ffff:127.0.0.1]. PATH_INFO присутствует. Исправленный прокси проверен на устройстве с одноразовым lease настоящего трека: HTTP 200, audio/mp4, flac-mp4 и 64 байта MP4 с ftyp. Авторизация и подписанный URL остались на устройстве. На Range получен 200; автоматический handoff-seek теперь требует 206. Это собственные наблюдения, не сведения SDK.

URL-владение основано на том же локальном уникальном поколении и документированном playback_url; суффикс |||dune_params||| нормализуется по SDK/справочнику. Аутентификационные поля Яндекса и протокол Station не изменены. Сценарная пауза Миди остаётся отдельным наблюдаемым вопросом; её причина не подменяется придуманным API. Временные диагностические изменения файлов отменены с проверкой SHA-256.

## 0.1.10: singleton и обновление

На tv188b / 261101_0347_r25 без повышения прав прочитаны две команды php-cgi -c <bin> -f <точный service.php>. Новый read-only matcher по интерпретатору и аргументу -f выбрал обе; сигналов не посылал. Это собственное наблюдение, не API Яндекса. Перенос flock/PID/stop в постоянный config/plugins_data и защита handoff — собственная реализация. Замена tmp воспроизведена только в локальном тесте; событие удаления tmp установщиком на оборудовании не измерялось.

Официальный SDK plugins.html, раздел Global plugin actions, повторно сверен 22 ноября 2026: install/update запускаются после записи файлов, uninstall до удаления; пример использует фоновый run_string с &amp;. В 0.1.10 boot_end/gui_start/install/update оставляют сетевой цикл и ограниченную остановку отдельному shell/PHP-процессу. Uninstall ждёт завершения перед удалением своих файлов. Протоколы авторизации, событий и музыки не менялись; commit AlexxIT прежний. Миграционная остановка, новая установка и звук на Dune ещё не проверены.

## 0.1.11: исправление run_string

Официальный SDK, PluginSystemAction: к run_string добавляется путь установки плагина; пример bin/script.sh, а не sh bin/script.sh. Сохранённый справочник plugin-packaging §3 и migration-r25 §4 подтверждает на tv188b r25 формирование system(sh <абсолютный путь скрипта>) самой оболочкой. Начальный sh в манифесте клиента был ошибкой и удалён во всех global_actions. Реальная проверка после установки 0.1.10 нашла три worker; после полной перезагрузки пользователя не осталось ни одного и автоматический старт не произошёл. Это не результат испытания 0.1.11. Первый токен global run_string теперь проверяется на наличие в ZIP; негативная проверка прежнего префикса включена в tests/packaging.py.

## 0.1.12: падение PCRE и большие JSON

После успешного запуска одной службы 0.1.11 PID 5888 завершился с SIGSEGV; logcat без root показывает рекурсивную цепочку libphp5.so match. Плеер не запускался: stale-снимок не подтверждал играющий трек, и тест был остановлен до connect. Точный JSON не выгружался. Вероятный источник — повторяющееся строковое выражение в собственном dub_json. Оно на синтетической строке 256 КиБ локально даёт PCRE_RECURSION_LIMIT_ERROR (3) с пределом 256. Новый сканер не использует PCRE; точность длинных ID сохранена.

Официальный PHP manual https://www.php.net/manual/en/pcre.configuration.php (прочитан 22 ноября 2026) предупреждает, что высокий pcre.recursion_limit может исчерпать native stack и уронить PHP. Оставшимся коротким выражениям задан 256; production TLS/Яндекс API не менялись. Добавлены 10 тестов JSON и большой appState через реальный TLS WebSocket; stale-диагностика не объявляет прежнее соединение живым. Исправление нативного падения и аудио на устройстве ещё требуют испытания.

## Аппаратный прогон 0.1.12 после выпуска пакета

На tv188b / 261101_0347_r25 прошли установка с автоматическим стартом одного worker, более 18 минут работы, слышимый FLAC-MP4 штатным плеером, пауза/продолжение/следующий с телефона, отключение и повторное подключение пользовательскими сценариями в режиме проверки телефона. Декодер FLAC и рост позиции подтверждены IP Control; пользователь подтвердил звук Dune и отсутствие музыки Миди при переносе, затем возврат звука Миди при отключении. Обычная навигация UI во время музыки не останавливала поток. Это собственные наблюдения на одной модели/прошивке, не универсальные свойства платформы. Голос и холодный boot 0.1.12 ещё не испытаны. Актуальные результаты сохранены отдельно от неизменных выпущенных ZIP.

## Alice Dune bridge 1.0, 22 ноября 2026

Первое открытие остаётся через SDK LaunchMediaUrlActionData. Смена трека использует официальный IP Control start_playlist_playback(media_url, start_index=0): https://dune-hd.com/support/ip_control/dune_ip_control_overview.txt . Локальный M3U: EXTINF с title/subtitle из playerState и уникальный loopback URL; чужих API и собственных музыкальных заглушек нет. Caption больше не является меткой владения: только точный URL активного поколения. Старый lease сохраняется до подтверждения нового декодера.

На установленной 0.1.12 на tv188b/r25 исследованы внутренние set_next_url и light_stop. Первое не обеспечило немедленную смену после next, второе с прежним жизненным циклом не сохранило воспроизведение. Эти команды не включены в production; никакой гарантии gapless по их наличию не делается. Новый публичный путь 1.0 требует испытания после установки. Копии системных библиотек использовались только для локального исследования и не входят в исходники или установочный ZIP.

Мини-платформы сверены с core/quasar_info.py: yandexmini, yandexmini_2, bergamot, pickle. Обложка: core/yandex_station.py использует playerState.extra.coverURI; type=FmRadio использует title для названия. Получение coverURI не доказывает возможность внешней обложки в Dune. playback_picture в официальном status — чтение, не setter; передача обложки не реализована.

## 1.0.1 — одна нативная очередь

SDK PlaylistPlayActionData.url/start_index и IP Control playback_action(action=next) повторно проверены по официальным plugins.html и dune_ip_control_overview.txt 22 ноября. Вместо смены однопунктового M3U каждый раз один M3U резервирует уникальные локальные адреса. Ожидание/заполнение пунктов — собственный CGI-клиентский механизм; это не новый API Яндекса и не предположение о будущих рекомендациях. Выбор и ID всегда приходят от Станции. На аппаратуре этот путь ещё не испытан; предзапросы и экран требуют проверки.

## 1.0.2 — восстановление соединения

По живому ui_state/status и ps: один worker, DUNE_READY, облачная команда получена, но STATION_NOT_FOUND/SCENARIO_LOCAL_NOT_READY. mDNS в отдельном настоящем PHP 5.3.6 на Dune находит устройства; отличие от контекста службы пока не установлено. Введены повторные запросы, канонические DNS-имена, второй UDP backend, повторная верификация кэша и короткое ожидание только новой явной команды. RFC 6762: https://www.rfc-editor.org/rfc/rfc6762.html . Глагол/идентификатор/платформа остаются из закреплённого AlexxIT; чужая найденная колонка не подставляется.

Production возвращён к уже слышимому на прежних версиях SDK LaunchMediaUrlActionData (launch_media_url, internal_player_only). Native queue по умолчанию отключена до отдельной квалификации. Это означает сохранение возможного переоткрытия экрана, а не подтверждённый gapless. На ARM PHP выполнены изолированные flow/scenario/JSON тесты; они не подменяют аппаратное прослушивание. Временные публичные библиотеки прошивки не входят в ZIP.

## 1.0.3 — пассивная проверка очереди, 22 ноября 2026

Источник интерфейса: MarshalX/yandex-music-api commit 9ca132e5c18a72aab779c1fc68c169380a9357d0, LGPL-3.0. Реализация Python не скопирована. Закреплённые файлы и SHA256 — UPSTREAM_LOCK.json, queue_protocol.

- yandex_music/_client/queue.py: GET https://api.music.yandex.net/queues → result.queues, GET /queues/{queue_id} → result; обязательный X-Yandex-Music-Device. Методы создания/изменения очереди не используются.
- yandex_music/queue/queue.py: tracks и current_index; base.py преобразует camelCase, поэтому сырой currentIndex соответствует полю модели. При конфликте aliases ответ отвергается.
- yandex_music/landing/track_id.py: track_id / raw trackId, fallback id; альбомный суффикс не используется как идентификатор трека.
- queue_item.py и context.py не дают идентичность колонки. Совпадение с Glagol playerState.id является корреляцией, не доказательством принадлежности. Собственный заголовок клиента не имитирует Миди.

Результаты не влияют на выбор музыки/громкость/плеер. Скрытый SDK entrypoint queue_probe вызывается только явно штатным IP Control launch_media_url с plugin_launcher. Двухминутный тест, ограниченный размер, безопасные коды, отмена при активном мосте/смене аккаунта.

Отдельное исследование Hi-Fi не входит в рабочий тракт 1.0.3: официальный https://dune-hd.com/firmware/provision4ksolo/ документирует dune_param engine:3; на конкретной tv188b/r25 выбор HPlayer подтверждён logcat. M3U entry URL содержит штатный суффикс |||dune_params|||engine:3. Это не перенос вывода с другой модели без испытания: фактический WAV/native-FLAC HTTP тест проведён на данной модели. FLAC-in-MP4 не начал играть, native FLAC после перепаковки играл бесшовно на слух. Кодековые рамки не изменялись. Точный r25 также опубликован в https://dune-hd.com/firmware/alpha/; HDMI-ограничение native sample rate описано в https://dune-hd.com/firmware/pro8kplus/.

## 1.0.4 — Ynison remote observer

Фактическая проверка 1.0.3: GET /queues четыре раза вернул пустой список, Glagol сообщил смену трека, пользователь подтвердил Миди. Это результат данной сессии аккаунта, не вывод об отсутствии внутренней очереди колонки.

Ynison изучен в MarshalX/yandex-music-api commit 9ca132e5c18a72aab779c1fc68c169380a9357d0, ссылки: https://github.com/MarshalX/yandex-music-api/tree/9ca132e5c18a72aab779c1fc68c169380a9357d0/yandex_music/ynison .

- _base.py / client.py / _transport.py: WSS redirector.YnisonRedirectService/GetRedirectToYnison, затем выданный host + ynison_state.YnisonStateService/PutYnisonState. Origin https://music.yandex.ru, Authorization OAuth music_token, subprotocols Bearer / v2 / URL-encoded JSON device info. Вложенный Ynison-Device-Info — JSON-строка; ticket/session передаются второму соединению.
- messages.py build_full_state_request: единственная допустимая регистрация неактивного remote-controller. Её PHP-адаптация в lib/ynison_probe.php лицензирована LGPL-3.0-only; обе лицензии LGPL/GPL включены, полный модифицируемый source предоставлен. Код управления музыкой не перенесён.
- models/ynison_state.py: PutYnisonStateResponse.player_state/devices/active_device_id_optional, PlayerQueue.playable_list/current_playable_index/options/shuffle_optional, Playable.playable_id/playable_type. Proto3 JSON имеет camelCase, int64 как строки; нулевой индекс может отсутствовать. Тип TRACK=1, SMART_SPEAKER=4, repeat NONE=1; прежние guessed-enum значения не используются.
- DEFAULT_PING_INTERVAL=20, параметры keep_alive_params из redirect при наличии. Системные сертификаты/CA и hostname verification сохранены; авторизационные поля не журналируются.

Наблюдатель сначала четыре секунды слушает без прикладной регистрации; при отсутствии состояния отправляет ровно один собственный inactive remote UpdateFullState по исходнику. Это осознанная диагностическая проба, не заявление о полностью беззаписном API. Текущее устройство и очередь Миди должны быть доказаны реальным прогоном. Никакие кандидаты не передаются плееру.

Хэши изученных файлов: UPSTREAM_LOCK.json, ynison. LGPL-текст получен из того же pinned LICENSE; полный GPLv3 license text — COPYING.GPLv3 официального FFmpeg commit b08d7969c550a804a59511c7b83f2dd8cc0499b8. Из FFmpeg в этот пакет включён только текст лицензии, не код или исполняемый файл.

## 1.0.5 — PHP 5.3 CN_match/SAN

На реальной 1.0.4 окно показало YN_TLS_FAILED; музыка Миди не менялась по подтверждению пользователя. Публичный TLS изолированно проверен штатным PHP 5.3.6 без авторизации. CN_match блокирует корректный SAN-only для ожидаемого host сертификат до capture_peer_cert. Удалён только этот CN-only фильтр; chain/CA verification и certMatches(SAN/host) перед HTTP сохранены. Неверный CA и host отвергнуты, исправленный реальный WSS Upgrade на Dune успешен без токена и без регистрации.

Первичный исходник: https://github.com/php/php-src/blob/php-5.3.6/ext/openssl/openssl.c , php_openssl_apply_verification_policy, CN_match / NID_commonName. SHA256 4cbd6db19ebe7dd7ed1b15fc16d61b392ae3b0b8d76d73b1a5382cfa50142831. PHP-код из этого источника не копировался. Manual: https://www.php.net/manual/en/context.ssl.php — verify_peer, cafile, capture_peer_cert; современная документация не заменяет испытание старой сборки.

Новая регрессия tests/tls_identity.py использует настоящий CA→leaf TLS: отличающийся CN/правильный SAN принимается, неверный SAN/чужой CA отвергаются до HTTP-авторизации. Public test evidence сохранён вне пакета в research/gapless_2026-11-22/ynison/tls; там нет токенов или redirect tickets.

## Изменения 1.0.6

Собственный PHP-перепаковщик FLAC-in-MP4, фоновые задания и постоянная очередь. Форматные ссылки: https://www.xiph.org/flac/format.html и ISO BMFF; FFmpeg-код не копировался. Тестовые MP4 созданы из собственных синтетических WAV. HTTP Range и запуск плейлиста используют существующие интерфейсы SDK/IP Control. Иконка взята из пользовательского 1---Copy.png без изменения байтов.


## Изменения 1.0.12 и метаданные

23 ноября 2026 повторно сверены официальный SDK (badge_icon_url / override_default_badge) и первичные спецификации ID3:

- https://files.dune-hd.com/sdk/doc/html/plugins.html — фон/badge точки входа, без дополнительного foreground-рисунка.
- https://id3.org/id3v2.3.0 — ID3v2.3, TIT2/TPE1, UTF-16 с BOM, размеры frames и syncsafe заголовок.
- https://id3.org/id3v2.4.0-structure — размер старого тега и дополнительный footer при его удалении из локальной копии MP3.

mp3_metadata.php — собственная реализация копирования MPEG-потока с заменой начального тега; чужой код для неё не копировался. Звуковой поток не перекодируется. Отдельный аппаратный ID3-тест подтвердил чтение исполнителя Hi-Fi; интеграция новой сборки остаётся неиспытанной.

Радио по-прежнему разрешается только через уже реализованный appState protobuf из закреплённого AlexxIT commit. Изменены жизненный цикл режима и проверка владения собственными HLS-дочерними URL; нового API Яндекса нет. Нативная команда остановки/перехода выполняется только для идентифицированного своего воспроизведения.


## Исправление 1.0.13

Поля и API не менялись. На tv188b / 261101_0347_r25 экспериментально различены HTTP CGI .bin и .mp3 с ID3: первый показывает URL, второй исполнителя. Для временного MP3-профиля изменён только выбор расширения локальных слотов. Существующая сессия сохраняет своё расширение; смешанные тесты остаются на .bin. Аппаратный динамический тест подтвердил чтение тегов второго файла, подготовленного после открытия плейлиста. Полная установка 1.0.13 ещё требует испытания.


## Исправление 1.0.14

На tv188b/261101_0347_r25 публичная таблица процессов показывает httpd от root и фоновую службу от system. Код очистки lease в1.0.13 трактовал неудачный dub_read как expires0. Собственный lease_gc.php разделяет положительно истёкшие файлы, нечитаемые/неизвестные и дочерние файлы без родителя. Новых API Яндекса или Dune нет. Права0600 не расширяются.

Изолированный тест на штатном PHP5.3.6 Dune под непривилегированным adb shell воспроизводит старое правило для нечитаемого файла и проверяет21 случай нового сборщика. Реальный root-owned HLS-файл через ADB не читался. Связь исправления с длительным радио подтверждается только будущим полным прогоном1.0.14.
