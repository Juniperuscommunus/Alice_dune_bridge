<?php
/* Native Dune SDK controls. Network work is performed only by service.php. */
require_once dirname(__FILE__).'/lib/common.php';
require_once dirname(__FILE__).'/lib/login.php';
require_once dirname(__FILE__).'/lib/music10_display.php';
function dub_action($type,$data=null,$params=null) { return array('handler_string_id'=>$type,'data'=>$data,'params'=>$params); }
function dub_input($id,$extra=array()) { return dub_action('plugin_handle_user_input',null,array_merge(array('control_id'=>$id),$extra)); }
function dub_label($text,$smart=false) { return array('name'=>'','title'=>null,'kind'=>'label','specific_def'=>array('caption'=>$text),'params'=>$smart?array('smart'=>'1'):array('max_lines'=>'4')); }
function dub_vgap($pixels) { return array('kind'=>'vgap','specific_def'=>array('vgap'=>(int)$pixels)); }
function dub_button($id,$caption,$title=null) { return array('name'=>$id,'title'=>$title===null?'':$title,'kind'=>'button','specific_def'=>array('caption'=>$caption,'width'=>650,'push_action'=>dub_input($id))); }
function dub_combo($id,$title,$value,$pairs) { return array('name'=>$id,'title'=>$title,'kind'=>'combobox','specific_def'=>array('initial_value'=>$value,'value_caption_pairs'=>$pairs,'width'=>650,'confirm_action'=>dub_input($id))); }
class DubPluginFw extends DunePluginFw {
    public $data,$tmp,$root,$base;
    function initPaths() {
        $p=DuneSystem::$properties;
        $this->root=$p['install_dir_path']; $this->data=dub_get($p,'data_dir_path'); $this->tmp=$p['tmp_dir_path'];
        if(!$this->data) throw new Exception('storage_unavailable');
        dub_dir($this->data); dub_dir($this->tmp);
        DubDebug::init($this->data,$this->tmp);
        $port=(int)getenv('HD_HTTP_LOCAL_PORT'); if(!$port) $port=80;
        $this->base='http://127.0.0.1:'.$port.'/cgi-bin/plugins/yandex_dune_bridge/';
        // Persist the SDK's authoritative paths for boot/CGI, which have no DuneSystem.
        $routeDir=(string)getenv('FS_PREFIX').'/config/plugins_data/yandex_dune_bridge';
        $route=dub_read($routeDir.'/paths.json');
        if(dub_get($route,'data')!==$this->data || dub_get($route,'tmp')!==$this->tmp) {
            $previous=dub_paths();
            dub_dir($routeDir);
            dub_write($routeDir.'/paths.json',array('data'=>$this->data,'tmp'=>$this->tmp),true);
            dub_write($routeDir.'/paths.sh','DATA='.escapeshellarg($this->data)."\nTEMP=".escapeshellarg($this->tmp)."\n",true);
            if(DIRECTORY_SEPARATOR==='/' && ($previous[0]!==$this->data || $previous[1]!==$this->tmp)) $this->start(true);
        }
    }
    function config() { return dub_read($this->data.'/config.json',array('autostart'=>true,'station'=>'')); }
    function status() { return dub_read($this->tmp.'/status.json'); }
    function start($restart=false) {
        if(!$restart && !is_file($this->tmp.'/stop.flag') && !is_file($this->tmp.'/uninstall.flag') && !is_file(dub_control_dir().'/stop.flag') && !is_file(dub_control_dir().'/stopping.flag') && !is_file(dub_control_dir().'/uninstall.flag')) {
            $status=$this->status();$pid=(string)dub_get($status,'pid','');
            $cmdline=preg_match('/^[1-9][0-9]{0,9}$/D',$pid)?@file_get_contents('/proc/'.$pid.'/cmdline'):false;
            if(dub_service_current($status,$this->root,$cmdline))return;
        }
        $cmd='sh '.escapeshellarg($this->root.'/bin/service.sh').($restart?' restart':' manual').' '.escapeshellarg($this->data).' '.escapeshellarg($this->tmp).' </dev/null >/dev/null 2>&1 &';
        dub_debug('service_launch',array('restart'=>$restart));
        @shell_exec($cmd);
    }
    function request($op,$id='') {
        dub_debug('request_queued',array('command'=>$op));
        $requestId=dub_random(8);
        if($op==='login_start' || $op==='login_cancel') {
            $ui=dub_read($this->tmp.'/login-ui.json'); $progress=dub_read($this->tmp.'/login-progress.json');
            $oldState=dub_get($progress,'id')===dub_get($ui,'id')?dub_get($progress,'state','loading'):'loading';
            if($op==='login_start' && dub_get($ui,'op')==='login_start' && dub_get($ui,'created',0)>time()-30 && !in_array($oldState,array('failed','expired','cancelled','connected'),true)) return;
            if($op==='login_cancel' && preg_match('/^[a-f0-9]{16}$/',dub_get($ui,'id',''))) $requestId=$ui['id'];
            dub_write($this->tmp.'/login-ui.json',array('id'=>$requestId,'op'=>$op,'created'=>time()));
        }
        dub_write($this->tmp.'/request-'.dub_random(8).'.json',array('op'=>$op,'id'=>$id,'request_id'=>$requestId));
        $this->start();
    }
    function rootDefs() {
        $c=$this->config();
        return array(dub_button('account','Открыть','Аккаунт и Станция'),
            dub_combo('autostart','Автозапуск',!empty($c['autostart'])?'yes':'no',array('yes'=>'Включён','no'=>'Выключен')),
            dub_button('information','Открыть','Информация'),dub_vgap(72),
            dub_button('debug_toggle',DubDebug::enabled()?'Выключить':'Включить','Режим отладки'),
            dub_button('debug_folder',DubDebug::locationCaption(),'Папка журнала'));
    }
    function accountDefs() {
        clearstatcache();
        $s=$this->status(); $defs=array();
        $live=!empty($s['service']) && dub_get($s,'updated',0)>time()-20;
        $defs[]=dub_label('Alice Dune bridge '.DUB_VERSION);
        $defs[]=dub_label(!empty($s['account'])?'Аккаунт: '.dub_media_text(dub_get($s,'display_login','Подключён'),'Подключён'):'Аккаунт не подключён');
        $ui=dub_read($this->tmp.'/login-ui.json'); $p=dub_read($this->tmp.'/login-progress.json');
        $launch=dub_read($this->tmp.'/launch.json'); $runtime=dub_read($this->tmp.'/runtime.json');
        if(empty($s['account']) && dub_get($ui,'op')==='login_start') {
            $match=dub_get($p,'id')===dub_get($ui,'id'); $state=$match?dub_get($p,'state'):'loading';
            if($state==='waiting') {
                try {
                    $url=$this->qrImage($ui['id']);
                    $defs=array(dub_label('Alice Dune bridge '.DUB_VERSION),dub_label('Отсканируйте QR и подтвердите вход на телефоне. Подождите до 30 секунд; окно обновится само.'));
                    $defs[]=dub_label('<icon width="420" height="420" dy="0">'.$url.'</icon>',true);
                    // SDK smart labels occupy one text row even for a tall icon.
                    // Reserve its full height plus padding before the next control.
                    $defs[]=dub_vgap(436);
                    if(!empty($p['code'])) $defs[]=dub_label($this->loginErrorText($p['code']));
                    $defs[]=dub_button('login_cancel','Отменить вход'); return $defs;
                } catch(Exception $e) { $state='failed'; $p['code']='QR_IMAGE_WRITE'; dub_login_progress($this->tmp,$ui['id'],'failed','image','QR_IMAGE_WRITE'); }
            }
            if($state==='loading') {
                $code=dub_get($launch,'code','');
                if(!$live && in_array($code,array('PHP_NOT_FOUND','PHP_START_FAILED','PHP_MODULES_MISSING','PHP_SERVICE_FAILED'),true)) {
                    $defs[]=dub_label($this->loginErrorText($code).' ('.$code.')');
                    $this->runtimeMissingLabel($defs,$runtime);
                } elseif(!$match && dub_get($ui,'created',0)<time()-25) $defs[]=dub_label('Служба не ответила на запрос входа (SERVICE_NO_RESPONSE).');
                else {
                    $defs[]=dub_label('Подождите до 30 секунд. Подготовка QR-кода: '.$this->loginPhaseText($match?dub_get($p,'phase'):'starting'));
                    // Allocate the image area before QR arrives: no timer has to reopen the dialog.
                    $defs[]=dub_vgap(436); $defs[]=dub_button('login_cancel','Отменить вход'); return $defs;
                }
            } elseif($state==='failed' || $state==='expired') {
                $code=dub_get($p,'code','AUTH_INTERNAL');
                $defs[]=dub_label($this->loginErrorText($code).' ('.$code.'; '.$this->loginPhaseText(dub_get($p,'phase','starting')).')');
            } elseif($state==='connected') {
                $finishing=dub_label('Вход подтверждён. Подождите до 30 секунд: получаем аккаунт и колонки…'); $finishing['name']='login_finishing';
                return array(dub_label('Alice Dune bridge '.DUB_VERSION),$finishing);
            }
            $defs[]=dub_button('login_start','Повторить вход по QR-коду'); return $defs;
        }
        if(!empty($s['account'])) {
            $pairs=array(); foreach(dub_get($s,'stations',array()) as $d) $pairs[$d['id']]=dub_media_text($d['name'],'Станция');
            $selected=dub_get($this->config(),'station','');
            if(!$pairs) $pairs=array(''=>'Подождите 20 секунд; откройте окно заново');
            elseif(!isset($pairs[$selected])){$selected='';$pairs=array(''=>'Выберите Станцию')+$pairs;}
            $defs[]=dub_combo('station_select','Яндекс Станция',$selected,$pairs);
            if($selected!=='' && (empty($s['local_connected']) || dub_get($s,'station_active','')!==$selected))$defs[]=dub_button('station_ip_open','IP Станции: '.dub_get(dub_get($this->config(),'station_ips',array()),$selected,'автоматически'));
            $defs[]=dub_combo('music_player','Плеер для музыки',dub_get($this->config(),'music_player','hifi'),array('hifi'=>'Внутренний (Hi-Fi)','normal'=>'Внутренний (обычный)'));
            $defs[]=dub_label('Радио всегда воспроизводится обычным внутренним плеером.');
            $defs[]=dub_button('details','Состояние');
            $defs[]=dub_button('bridge_connect','Включить мост');
            $defs[]=dub_button('bridge_disconnect','Отключить мост');
            $defs[]=dub_button('logout','Выйти из аккаунта Яндекс');
        } else {
            if(!$live) $defs[]=dub_label('Подождите 10 секунд: запускается служба. Затем откройте окно заново.');
            $defs[]=dub_button('login_start','Войти по QR-коду');
            $defs[]=dub_button('account_refresh','Обновить');
        }
        return $defs;
    }

    function phoneDefs() {
        $s=$this->status(); $left=(int)dub_get($s,'phone_test_remaining',0);
        $defs=array(dub_label('Alice Dune bridge '.DUB_VERSION.' — проверка без голоса'));
        if($left>0) $defs[]=dub_label(!empty($s['phone_test_ready'])?'ГОТОВ. Запускайте сценарии кнопкой ▶ на телефоне. Осталось '.$left.' сек.':'Подождите 10 секунд, затем «Обновить». Сначала фиксируем прежние запуски.');
        else $defs[]=dub_label('Нажмите «Начать проверку». После надписи ГОТОВ доступны новые запуски на 3 минуты.');
        $action=dub_get($s,'scenario_action','');
        if(in_array($action,array('connect','disconnect'),true)) $defs[]=dub_label('Последняя команда: '.($action==='connect'?'подключение':'отключение').'');
        $code=$this->safeDiagnosticCode(dub_get($s,'scenario_code','SCENARIO_WAITING'),'SCENARIO');
        $defs[]=dub_label(($left>0 && $code==='SCENARIO_READY'?'Ожидаем новый запуск сценария с телефона':$this->scenarioText($code)));
        $defs[]=dub_label($this->stageText($s));
        if(!empty($s['failure'])) $defs[]=dub_label($this->failureText($s['failure'],false));
        $defs[]=dub_button('phone_refresh','Обновить');
        $defs[]=dub_button($left>0?'phone_test_end':'phone_test_start',$left>0?'Завершить проверку':'Начать проверку — 3 минуты');
        return $defs;
    }
    function detailDefs() {
        $s=$this->status(); $live=!empty($s['service']) && dub_get($s,'updated',0)>time()-20;
        if(!$live) $s=array_merge($s,array('local_connected'=>false,'scenario_live_ready'=>false,'bridge'=>false,'stage'=>'idle','runtime_probe'=>array()));
        $defs=array($this->statusLine($live?'green':'yellow',$live?'Служба работает':'Запуск службы: подождите 20 секунд и обновите'));
        $defs[]=$this->statusLine(!empty($s['account'])?'green':'red',!empty($s['account'])?'Аккаунт подключён':'Войдите в аккаунт Яндекс');
        $stationCode=dub_get($s,'local_code','');
        $stationErrors=array('STATION_ID_MISMATCH'=>'Выбранная Станция не найдена среди обнаруженных устройств. Включите журнал и нажмите «Обновить» через 15 секунд.',
            'STATION_NOT_FOUND'=>'Станция не обнаружена в локальной сети. Проверьте её питание и подключение к сети.',
            'STATION_SELECT_REQUIRED'=>'Выберите Станцию в настройках.', 'STATION_NO_DEVICES'=>'В аккаунте не найдены поддерживаемые Станции.',
            'STATION_AUTH_REQUIRED'=>'Для связи со Станцией войдите в аккаунт Яндекс.');
        $stationText=dub_get($stationErrors,$stationCode,'Станция: подключение, подождите до 20 секунд');
        $defs[]=$this->statusLine(!empty($s['local_connected'])?'green':(isset($stationErrors[$stationCode])?'red':'yellow'),!empty($s['local_connected'])?'Станция на связи':$stationText);
        $defs[]=$this->statusLine(!empty($s['scenario_live_ready'])?'green':'yellow',!empty($s['scenario_live_ready'])?'Сценарии: приём команд готов':'Сценарии: подключение, подождите 10 секунд');
        $probe=dub_get(dub_get($s,'runtime_probe',array()),'code','');
        $defs[]=$this->statusLine($probe==='DUNE_READY'?'green':($probe===''?'yellow':'red'),$probe==='DUNE_READY'?'Dune готова':($probe===''?'Dune: ожидаем проверку':$this->duneErrorText($probe)));
        $stage=dub_get($s,'stage','idle'); $failed=!empty($s['failure']) || $stage==='failed';
        $defs[]=$this->statusLine($failed?'red':(!empty($s['bridge'])?'green':'yellow'),$this->stageText($s));
        if($failed) $defs[]=dub_label($this->failureText(dub_get($s,'failure',''),false));
        $formats=array('mp3'=>'MP3','flac'=>'FLAC','flac-mp4'=>'FLAC / MP4','aac-mp4'=>'AAC / MP4','m3u8'=>'HLS / радио');
        if(!empty($s['bridge']) && isset($formats[dub_get($s,'format','')])) $defs[]=dub_label('Плеер: '.($s['format']==='m3u8'?'Внутренний':'Внутренний (Hi-Fi)').'. Формат: '.$formats[$s['format']]);
        if(!empty($s['bridge']) && !empty($s['now_playing'])) $defs[]=dub_label(dub_media_text($s['now_playing'],''));
        $defs[]=dub_button('details_refresh','Обновить');
        return $defs;
    }
    function statusLine($color,$text) {
        if(!in_array($color,array('green','yellow','red'),true)) $color='yellow';
        return dub_label('<icon width="20" height="20" dy="0">plugin_file://icons/status-'.$color.'.png</icon><gap width="12"/><text>'.htmlspecialchars($text,ENT_QUOTES,'UTF-8').'</text>',true);
    }
    function informationDefs() {
        return array(dub_label('Alice Dune bridge '.DUB_VERSION),
            dub_label('Когда мост включён, скажите: «Алиса, запусти мою волну». Отдельный сценарий для музыки не нужен.'),
            dub_label('В приложении «Дом с Алисой» (Яндекс Умный дом) создайте два сценария. В обоих выберите ту же Станцию, что в плагине.'),
            dub_label('1. Название: «Подключение к Дуне». Если → Я скажу: «Подключись к Дуне». Тогда → Станция → Выполнить команду: «ничего не делай!»'),
            dub_label('2. Название: «Отключение от Дуни». Если → Я скажу: «Отключись от Дуни». Тогда → Станция → Выполнить команду: «ничего не делай?»'),
            dub_label('Знаки ! и ? в конце команд обязательны: они различают подключение и отключение. Сохраните оба сценария.'),
            dub_label('Произнесите фразу подключения или запустите сценарий кнопкой ▶ на телефоне. Затем включайте музыку, Мою волну или радиостанции обычными командами Алисе.'),
            dub_label('После перезагрузки мост ждёт нового подключения. Return — закрыть это окно.'));
    }
    function stageText($s) {
        $stage=dub_get($s,'stage','idle');
        if($stage==='waiting_next')return 'Жду следующую песню от Станции (до 12 секунд).';
        if($stage==='radio_source_waiting')return 'Жду данные радиостанции от Станции (до 8 секунд).';
        $map=array('idle'=>'Мост выключен. Музыка остаётся на Станции.','waiting'=>'Мост включён. Ожидаем музыку на Станции.',
            'switching'=>'Подождите до 12 секунд: переключаем музыку и радио. Мост остаётся включён.',
            'stopping'=>'Подождите до 8 секунд: завершаем предыдущий поток перед сменой формата.','resolving'=>'Подождите: получаем аудиопоток Яндекса (до 20 секунд).',
            'launching'=>'Подождите: проверяем запуск Dune. Для Hi-Fi — до 60 секунд на формат; для обычного плеера — до 20 секунд.',
            'preparing'=>'Подождите до 120 секунд: загружаем и подготавливаем аудио на Dune. Можно отключить мост.',
            'between_tracks'=>'Подождите: Станция выбирает следующий трек (до 120 секунд).','playing'=>'Dune подтвердила воспроизведение.', 'failed'=>'Запуск Dune не удался. Звук оставлен / возвращён на Станции.');
        $text=dub_get($map,$stage,$map['idle']);
        return $text;
    }
    function failureText($code,$diagnostic=true) {
        $music10=array('M10_STATION_CLOCK_UNCONFIRMED'=>'Станция не подтвердила синхронизацию. Музыка на Дуне продолжается; сохраните журнал.','M10_WORKER_NO_ACK'=>'Не удалось запустить фоновую загрузку музыки. Сохраните журнал.','M10_PHP_NOT_FOUND'=>'Не найден PHP-интерпретатор прошивки.','M10_STORAGE'=>'Недостаточно места для музыкального буфера.','M10_AUTH_REQUIRED'=>'Войдите в аккаунт Яндекс в настройках плагина.','M10_SOURCE_CHANGED'=>'Источник изменился при загрузке. Смешивание аудиоданных остановлено.','M10_NETWORK'=>'Не удалось продолжить загрузку музыки после повторных попыток.');
        if(isset($music10[$code]))return $music10[$code];
        if($code==='STATION_NEXT_TIMEOUT')return 'Станция не подтвердила смену песни. Отключите и подключите мост повторно.';
        if($code==='RADIO_SOURCE_TIMEOUT')return 'Станция не передала доступную ссылку на радиопоток. Повторите выбор станции.';
        $m=array('DUNE_NEXT_TRACK_TIMEOUT'=>'Не получен следующий трек; звук возвращён на Станцию','DUNE_STOPPING'=>'Штатный плеер не завершил остановку. Если часы не исчезают, перезагрузите Dune',
            'DUNE_LAUNCH_NOT_RECEIVED'=>'Dune не вызвала внутренний обработчик запуска',
            'DUNE_LAUNCH_REJECTED'=>'IP Control отклонил запуск','STREAM_NOT_REQUESTED'=>'Нет отметки о запросе текущего аудиопотока',
            'STREAM_NETWORK'=>'Не удалось передать аудио с сервера Яндекса','DUNE_DECODER_TIMEOUT'=>'Декодер не подтвердил воспроизведение',
            'MUSIC_ACCESS_DENIED'=>'Нет доступа к аудио в этом аккаунте','MUSIC_LOGIN_REQUIRED'=>'Требуется повторный вход',
            'MUSIC_FORMAT_UNAVAILABLE'=>'Запрошенный формат недоступен','MUSIC_NETWORK'=>'Нет ответа Яндекс Музыки',
            'MUSIC_TIMEOUT'=>'Тайм-аут Яндекс Музыки','MUSIC_RESPONSE_INVALID'=>'Неожиданный ответ Яндекс Музыки',
            'DUNE_NETWORK'=>'Нет ответа IP Control при запуске','DUNE_TIMEOUT'=>'Тайм-аут IP Control',
            'AUDIO_PREPARE_FAILED'=>'Не удалось подготовить аудио. Звук возвращён на Станцию',
            'DUNE_QUEUE_EXHAUSTED'=>'Достигнут предел 128 треков. Подключите мост заново',
            'DUNE_RESPONSE_INVALID'=>'Неожиданный ответ IP Control');
        if(preg_match('/^(MUSIC|DUNE|STREAM)_HTTP_([45][0-9]{2})$/',(string)$code,$match)) return $match[1].': HTTP '.$match[2].($diagnostic?' ('.$code.')':'');
        return isset($m[$code])?$m[$code].($diagnostic?' ('.$code.')':''):'Ошибка этапа воспроизведения';
    }
    function runtimeMissingLabel(&$defs,$r) {
        $safe=array_intersect((array)dub_get($r,'missing',array()),array('json_encode','json_decode','curl_init','curl_exec','openssl_random_pseudo_bytes','hash_hmac','gzcompress','flock','mb_convert_encoding'));
        if($safe) $defs[]=dub_label('Отсутствуют функции PHP: '.implode(', ',$safe));
    }
    function scenarioText($code) {
        $map=array('SCENARIO_CONNECT_WAITING'=>'ожидание локальной связи, до 10 секунд','SCENARIO_WAITING'=>'ожидание','SCENARIO_BASELINE'=>'подготовка приёма новых команд','SCENARIO_READY'=>'готов к новой голосовой команде',
            'SCENARIO_CLOUD_LOST'=>'облачный канал переподключается','SCENARIO_PLAYER_FAILED'=>'команда получена, запуск аудио завершился ошибкой','SCENARIO_MATCHED'=>'команда распознана',
            'SCENARIO_ACTION_UNRECOGNIZED'=>'не узнаны команды !/? или название сценария','SCENARIO_WRONG_DEVICE'=>'сценарий обращается к другой колонке',
            'SCENARIO_CONFLICT'=>'название и команда сценария противоречат друг другу','SCENARIO_LAUNCH_PENDING'=>'ожидаем полные сведения о запуске',
            'SCENARIO_CONNECT_APPLIED'=>'подключение получено и мост включён','SCENARIO_DISCONNECT_APPLIED'=>'отключение получено',
            'SCENARIO_LOCAL_NOT_READY'=>'команда получена, локальная связь ещё не готова','SCENARIO_DUNE_NOT_READY'=>'команда получена, Dune не прошла проверку',
            'SCENARIO_DUNE_BUSY'=>'команда получена, плеер Dune занят','SCENARIO_RESTORE_PENDING'=>'команда получена, восстанавливаем громкость',
            'SCENARIO_LOCAL_STATE_STALE'=>'команда получена, нет свежего состояния Станция','SCENARIO_NETWORK'=>'нет ответа истории сценариев',
            'SCENARIO_RESPONSE_INVALID'=>'неожиданный ответ истории сценариев','SCENARIO_SERVER_DATE'=>'в истории нет корректной серверной даты');
        if(preg_match('/^SCENARIO_HTTP_[45][0-9]{2}$/',$code)) return 'история сценариев: HTTP '.substr($code,-3);
        return dub_get($map,$code,'обработка не завершена');
    }
    function safeDiagnosticCode($code,$prefix) {
        return preg_match('/^'.preg_quote($prefix,'/').'_[A-Z_0-9]{1,64}$/',(string)$code)?$code:$prefix.'_WAITING';
    }
    function duneErrorText($code) {
        $m=array('DUNE_READY'=>'проверка пройдена','DUNE_HTTP_CONNECT'=>'локальный IP Control не принимает соединение',
            'DUNE_HTTP_TIMEOUT'=>'локальный IP Control не ответил вовремя','DUNE_HTTP_FAILED'=>'ошибка локального HTTP',
            'DUNE_XML_MISSING'=>'в PHP отсутствует SimpleXML','DUNE_XML_INVALID'=>'IP Control вернул неожиданный XML',
            'DUNE_COMMAND_FAILED'=>'IP Control не подтвердил команду status','DUNE_STATUS_INVALID'=>'в status нет корректных полей протокола и состояния',
            'DUNE_PROTOCOL_OLD'=>'нужен IP Control версии 5 или выше','DUNE_MODEL_MISSING'=>'в status не получен product_id',
            'DUNE_MODEL_UNSUPPORTED'=>'product_id отсутствует в списке целевых моделей','DUNE_FIRMWARE_MISSING'=>'в status не получена версия прошивки',
            'DUNE_FIRMWARE_FORMAT'=>'не удалось определить ветку r прошивки','DUNE_FIRMWARE_OLD'=>'нужна ветка r22 или выше');
        if(preg_match('/^DUNE_HTTP_[45][0-9]{2}$/',$code)) return 'локальный IP Control вернул HTTP '.substr($code,-3);
        return dub_get($m,$code,'проверка ещё не завершена');
    }
    function loginPhaseText($phase) {
        $map=array('starting'=>'запуск службы','page'=>'страница Яндекса','submit'=>'создание сеанса','code'=>'получение ссылки','image'=>'создание изображения','confirm'=>'подтверждение на телефоне','session'=>'создание сессии','account'=>'проверка аккаунта','ready'=>'готово');
        return dub_get($map,$phase,'подготовка');
    }
    function loginErrorText($code) {
        $m=array('PHP_NOT_FOUND'=>'В прошивке не найден встроенный PHP CGI','PHP_START_FAILED'=>'Не удалось запустить PHP CGI: проверьте совместимость прошивки',
            'PHP_MODULES_MISSING'=>'В PHP CGI отсутствуют нужные модули','PHP_SERVICE_FAILED'=>'Фоновый PHP завершился с ошибкой',
            'AUTH_DNS'=>'Dune не смогла найти сервер Яндекса: проверьте DNS и интернет','AUTH_CONNECT'=>'Нет соединения с Яндексом: проверьте интернет',
            'AUTH_TIMEOUT'=>'Яндекс не ответил вовремя. Повторите вход','AUTH_TLS'=>'Не удалось проверить HTTPS: проверьте дату и время Dune',
            'QR_PAGE_CHANGED'=>'Страница входа Яндекса изменилась или требует дополнительной проверки','QR_TRACK_MISSING'=>'Яндекс не создал сеанс входа',
            'QR_LINK_MISSING'=>'Яндекс не выдал ссылку для QR-кода','QR_LINK_INVALID'=>'Яндекс вернул неподдерживаемую ссылку',
            'QR_IMAGE_WRITE'=>'Не удалось подготовить изображение QR для экрана','qr_expired'=>'Срок QR-кода истёк. Начните вход заново',
            'json_invalid'=>'Получен неожиданный ответ Яндекса','storage_write'=>'Нет доступа для записи данных входа','storage_unavailable'=>'Недоступен каталог данных плагина');
        if(preg_match('/^AUTH_HTTP_[45][0-9]{2}$/',$code)) return 'Сервер Яндекса отклонил запрос: HTTP '.substr($code,-3);
        return dub_get($m,$code,'Не удалось подготовить вход. Повторите попытку');
    }
    function qrImage($id) {
        if(!preg_match('/^[a-f0-9]{16}$/',$id)) throw new Exception('qr_image');
        $src=$this->tmp.'/qr.png'; clearstatcache();
        if(!is_file($src) || filemtime($src)<time()-180) throw new Exception('qr_image');
        $dest=$this->root.'/icons/login_qr_'.$id.'.png';
        if(!is_file($dest)) {
            $png=file_get_contents($src); if(substr($png,0,8)!=="\x89PNG\r\n\x1a\n" || strlen($png)>524288) throw new Exception('qr_image');
            dub_dir($this->root.'/icons'); dub_write($dest,$png);
        }
        return 'plugin_file://icons/login_qr_'.$id.'.png';
    }
    function loginPolling($defs) {
        foreach($defs as $def) if(in_array(dub_get($def,'name'),array('login_cancel','login_finishing'),true)) return true;
        return false;
    }
    function loginBehaviour($defs) {
        $data=array('actions'=>array());
        if($this->loginPolling($defs)) {
            $data['actions']['timer']=dub_input('poll',array('page'=>'account','view_hash'=>sha1(json_encode($defs))));
            $data['timer']=array('delay_ms'=>2000);
        }
        return $data;
    }
    function dialog($title,$defs,$page) {
        $data=array('title'=>$title,'defs'=>$defs,'close_by_return'=>true,'preferred_width'=>$page==='information'?1700:1100); 
        if($page==='account' && $this->loginPolling($defs)) $data=array_merge($data,$this->loginBehaviour($defs));
        return dub_action('show_dialog',$data);
    }
    function poll($page,$viewHash='') {
        if($page==='station') $page='account';
        $defs=$page==='details'?$this->detailDefs():($page==='phone'?$this->phoneDefs():$this->accountDefs());
        $behaviour=dub_action('change_behaviour',$page==='account'?$this->loginBehaviour($defs):array('actions'=>array()));
        // An unchanged QR is left on screen. Status and picker are manual snapshots.
        if($page==='account' && $this->loginPolling($defs) && $viewHash===sha1(json_encode($defs))) return $behaviour;
        return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>-1,
            'post_action'=>$behaviour));
    }
    function play() {
        $r=dub_read($this->tmp.'/active.json');
        if(empty($r['generation']) || !preg_match('/^[a-f0-9]{32}$/',$r['generation']) || dub_get($r,'expires',0)<time()) return null;
        $used=(string)@file_get_contents($this->tmp.'/active.used');
        $receipt=dub_get($r,'launch_token',$r['generation']);
        if(!is_string($receipt) || !preg_match('/^[a-f0-9]{32}$/D',$receipt))return null;
        if($used===$receipt) return null;
        $playlist=dub_get($r,'kind')==='playlist';
        if($playlist) {
            $path=substr(dub_get($r,'url',''),strlen($this->base));
            if(strpos(dub_get($r,'url',''),$this->base)!==0 || !preg_match('~^playlist/[a-f0-9]{32}\.m3u$~D',$path)) return null;
        } elseif(strpos(dub_get($r,'url',''),$this->base.'audio/'.$r['generation'].'.')!==0) return null;
        dub_write($this->tmp.'/active.used',$receipt);
        // The caption contains only music metadata. Ownership uses the unique loopback URL.
        if($playlist) {
            // Use the same native music context as the public release. The
            // service publishes separate JPEG/tags; VOD OSD and key maps do
            // not participate in music playback.
            return dub_action('playlist_play',array('url'=>dub_private_media_url($r['url']),
                'start_index'=>(int)dub_get($r,'start_index',0)));
        }
        return dub_action('launch_media_url',array('url'=>dub_private_media_url($r['url']),'caption'=>$r['caption'],'play_in_background'=>false,'internal_player_only'=>true));
    }
    function vodInfo($media) {
        if(!preg_match('/^([a-f0-9]{32}):([0-9]{1,3})$/D',(string)$media,$m))throw new Exception('M10_QUEUE');
        $q=dub_read($this->tmp.'/queue-'.$m[1].'.json');$start=(int)$m[2];
        if(dub_get($q,'expires',0)<time() || !isset($q['slots'][$start]))throw new Exception('M10_QUEUE');
        $series=array();foreach($q['slots'] as $i=>$key){
            $params=!empty($q['hifi'])?'engine:3,show_in_recent:0,save_watch_history:0':'show_in_recent:0,save_watch_history:0';
            $url=$this->base.'audio/'.$key.'.'.$q['ext'].'|||dune_params|||'.$params;
            $series[]=array('name'=>dub_get(dub_get($q,'titles',array()),$i,'Музыка'),'playback_url'=>$url,'playback_url_is_stream_url'=>true);
        }
        // Native r25 rejects a whitespace VOD title before opening any stream.
        // Keep a valid music caption; never use the application name here.
        return array('name'=>'Музыка','series'=>$series,'initial_series_ndx'=>$start,'initial_position_ms'=>0,'advert_mode'=>true,'actions'=>$this->musicActions($m[1],''),'timer'=>array('delay_ms'=>300),'ip_address_required'=>true,'valid_time_required'=>false);
    }
    function musicActions($queue,$shown) {
        $actions=array();foreach(array('key_fwd','key_rew','key_slow','key_left','key_right','key_search','key_0','key_1','key_2','key_3','key_4','key_5','key_6','key_7','key_8','key_9') as$key)$actions[$key]=dub_input('music10_block_seek');
        $actions['key_pause']=dub_input('music10_pause');$actions['key_play']=dub_input('music10_play');$actions['key_stop']=dub_input('music10_stop');$actions['key_return']=dub_input('music10_stop');$actions['key_top_menu']=dub_input('music10_stop');$actions['key_next']=dub_input('music10_next');$actions['key_prev']=dub_input('music10_prev');
        $actions['timer']=dub_input('music10_cover_tick',array('cover_queue'=>$queue,'cover_shown'=>$shown));
        return $actions;
    }
    function coverTick($in) {
        clearstatcache();
        $queue=(string)dub_get($in,'cover_queue','');$shown=(string)dub_get($in,'cover_shown','');
        if(!preg_match('/^[a-f0-9]{32}$/D',$queue))return null;
        $q=dub_read($this->tmp.'/queue-'.$queue.'.json');
        if(dub_get($q,'expires',0)<time())return dub_action('plugin_update_osd',array('components'=>array()));
        $row=dub_read($this->tmp.'/music10-display.json');$name='';$generation='';
        if(dub_get($row,'queue')===$queue && dub_get($row,'expires',0)>=time() && in_array(dub_get($row,'generation'),(array)dub_get($q,'slots',array()),true)) {
            $generation=dub_get($row,'generation','');
            if(m10_display_image($this->tmp,dub_get($row,'image',''))!=='')$name=$row['image'];
        }
        $key=$generation.':'.$name;
        if($key===$shown)return dub_action('change_behaviour',array('timer'=>array('delay_ms'=>500)));
        $post=dub_action('change_behaviour',array('timer'=>array('delay_ms'=>500),'actions'=>$this->musicActions($queue,$key)));
        $components=array();
        if($name!=='')$components[]=array('x'=>690,'y'=>180,'image_url'=>$this->base.'cover/'.$name,'image_width'=>540,'image_height'=>540);
        dub_debug('music10_cover_osd',array('ready'=>$name!=='','generation'=>$generation));
        return dub_action('plugin_update_osd',array('components'=>$components,'post_action'=>$post));
    }
    function queueProbeDefs() {
        $s=dub_read($this->tmp.'/queue-probe.json');
        if(dub_get($this->status(),'queue_probe_code')==='QUEUE_STORAGE_FAILED') $s=array('code'=>'QUEUE_STORAGE_FAILED');
        $code=dub_get($s,'code','QUEUE_IDLE');
        $messages=array('QUEUE_IDLE'=>'Проверка не запущена.','QUEUE_READING'=>'Читаем очереди. Подождите 10 секунд и нажмите «Обновить».',
            'QUEUE_WAITING_FOR_MUSIC'=>'Включите музыку на Миди. Мост оставьте выключенным.',
            'QUEUE_EMPTY'=>'API вернул пустой список очередей. Наблюдение продолжается.',
            'QUEUE_CANDIDATE_ONLY'=>'Есть кандидат следующего трека; принадлежность Миди не подтверждена.',
            'QUEUE_CORRELATED'=>'Предсказанный трек совпал с последующим событием Миди.',
            'QUEUE_NO_MATCH'=>'Совпадающая очередь не найдена в пределах проверки.',
            'QUEUE_BRIDGE_ACTIVE'=>'Сначала отключите мост. Воспроизведение не менялось.',
            'QUEUE_CANCELLED_FOR_BRIDGE'=>'Проверка завершена: включён мост.',
            'QUEUE_STATION_REQUIRED'=>'Дождитесь подключения выбранной Станции.',
            'QUEUE_STATION_CHANGED'=>'Проверка завершена: изменилась Станция или потеряна связь.',
            'QUEUE_AUTH_REQUIRED'=>'Аккаунт не подключён.',
            'QUEUE_STOPPED'=>'Проверка завершена.',
            'QUEUE_STORAGE_FAILED'=>'Не удалось записать диагностику. Обычная служба продолжает работу.',
            'QUEUE_RESPONSE_LIMIT'=>'Ответ API превысил ограничение размера.',
            'QUEUE_SCHEMA'=>'Формат ответа API не распознан.',
            'QUEUE_API_FAILED'=>'Не удалось прочитать очередь.');
        $text=dub_get($messages,$code,preg_match('/^QUEUE_HTTP_[0-9]{3}$/D',$code)?'Ошибка API: '.$code:'Проверка завершена.');
        $remaining=max(0,(int)dub_get($s,'expires',0)-time());
        $heading=!empty($s['active']) && $remaining>0?'Только чтение. Осталось '.$remaining.' с.':'Только чтение. Проверка неактивна.';
        $defs=array(dub_label($heading),dub_label($text));
        $defs[]=dub_label('Очередей: '.(int)dub_get($s,'queue_count',0).'; прочитано: '.(int)dub_get($s,'scanned',0).'; запросов: '.(int)dub_get($s,'calls',0).'.');
        $defs[]=dub_label('Смен трека: '.(int)dub_get($s,'changes',0).'; совпадений: '.(int)dub_get($s,'matches',0).'; несовпадений: '.(int)dub_get($s,'misses',0).'.');
        foreach(array_slice((array)dub_get($s,'candidates',array()),0,2) as $candidate) {
            $current=dub_track_id(dub_get($candidate,'current_track',''));$next=dub_track_id(dub_get($candidate,'next_track',''));
            if($current!=='' && $next!=='') $defs[]=dub_label('Кандидат: текущий '.$current.'; следующий '.$next.'.');
        }
        if(isset($s['last_lead_until_event'])) $defs[]=dub_label('До получения события смены трека: '.round((float)$s['last_lead_until_event'],1).' с.');
        $defs[]=dub_label('HTTP API не сообщает устройство очереди. Совпадение треков ещё не доказывает её принадлежность Миди.');
        $defs[]=dub_button('queue_probe_refresh','Обновить');$defs[]=dub_button('queue_probe_close','ОК');
        return $defs;
    }
    function queueProbeDialog() { return dub_action('show_dialog',array('title'=>'Диагностика очереди','defs'=>$this->queueProbeDefs(),'close_by_return'=>false,'preferred_width'=>1100)); }
    function ynisonDefs($starting=false) {
        $s=$starting?array('code'=>'YN_PENDING'):dub_read($this->tmp.'/ynison-probe.json');
        if(!$starting && dub_get($this->status(),'ynison_probe_code')==='YN_STORAGE_FAILED') $s=array('code'=>'YN_STORAGE_FAILED');
        $code=dub_get($s,'code','YN_IDLE');
        $messages=array('YN_PENDING'=>'Запуск запрошен. Подождите 10 секунд и нажмите «Обновить».',
            'YN_IDLE'=>'Проверка не запущена.','YN_CONNECTING'=>'Соединение с Ynison. Подождите 10 секунд и обновите.',
            'YN_WAITING'=>'Ожидаем состояние. Подождите 10 секунд и обновите.',
            'YN_REGISTERED_WAITING'=>'Неактивный пульт зарегистрирован. Подождите 10 секунд и обновите.',
            'YN_SELECTED_CANDIDATE'=>'Следующий ID получен; активное устройство совпало с выбранной Станцией.',
            'YN_UNVERIFIED_CANDIDATE'=>'Есть следующий ID; принадлежность очереди Миди не подтверждена.',
            'YN_CURRENT_DIFFERS'=>'Текущий трек Ynison отличается от Миди или очередь пуста.',
            'YN_ORDER_UNVERIFIED'=>'Очередь видна, порядок shuffle/repeat/вставок пока не подтверждён.',
            'YN_NO_NEXT'=>'Текущий трек совпал, следующего в списке пока нет.',
            'YN_BRIDGE_ACTIVE'=>'Сначала отключите мост.','YN_CANCELLED_FOR_BRIDGE'=>'Проверка завершена: включён мост.',
            'YN_STATION_REQUIRED'=>'Дождитесь связи с выбранной Станцией.',
            'YN_STATION_CHANGED'=>'Проверка завершена: Станция изменилась или потеряна связь.',
            'YN_AUTH_REQUIRED'=>'Музыкальная авторизация пока недоступна.',
            'YN_FINISHED'=>'Две минуты истекли. Соединение закрыто.','YN_STOPPED'=>'Проверка завершена.',
            'YN_STORAGE_FAILED'=>'Не удалось записать диагностику.','YN_CONNECT_FAILED'=>'Не удалось соединиться с Ynison.',
            'YN_TLS_FAILED'=>'TLS-сертификат Ynison не подтверждён.','YN_HANDSHAKE_FAILED'=>'Сервер не принял WebSocket-подключение.',
            'YN_PROTOCOL_FAILED'=>'Сервер выбрал неподдерживаемый протокол.','YN_CLOSED'=>'Сервер закрыл соединение.',
            'YN_SERVER_ERROR'=>'Сервер Ynison вернул ошибку.','YN_REDIRECT_REJECTED'=>'Адрес перенаправления не прошёл проверку.',
            'YN_REDIRECT_INVALID'=>'Ответ перенаправления неполный.','YN_REDIRECT_TIMEOUT'=>'Истекло ожидание перенаправления.',
            'YN_STATE_TIMEOUT'=>'Сервер не прислал состояние после регистрации.',
            'YN_RESPONSE_LIMIT'=>'Состояние превысило ограничение размера.','YN_SCHEMA'=>'Формат состояния не распознан.',
            'YN_LIMIT'=>'Достигнут предел сообщений.','YN_FAILED'=>'Проверка завершена с ошибкой.');
        $remaining=max(0,(int)dub_get($s,'expires',0)-time());
        $defs=array(dub_label(!empty($s['active']) && $remaining>0?'Наблюдение Ynison. Осталось '.$remaining.' с.':'Наблюдение Ynison неактивно.'),
            dub_label(dub_get($messages,$code,preg_match('/^YN_HTTP_[45][0-9]{2}$/D',$code)?'Сервер отклонил соединение: '.$code:'Проверка завершена с ошибкой.')));
        $defs[]=dub_label('Сообщений: '.(int)dub_get($s,'frames',0).'; устройств: '.(int)dub_get($s,'devices',0).'; колонок: '.(int)dub_get($s,'speakers',0).'; треков: '.(int)dub_get($s,'queue_size',0).'.');
        $current=dub_track_id(dub_get($s,'current_track',''));$next=dub_track_id(dub_get($s,'next_track',''));
        if($current!=='') $defs[]=dub_label('Текущий ID: '.$current.($next!==''?'; следующий: '.$next:'.'));
        $defs[]=dub_label('Смен трека: '.(int)dub_get($s,'changes',0).'; совпадений: '.(int)dub_get($s,'matches',0).'; несовпадений: '.(int)dub_get($s,'misses',0).'.');
        if(isset($s['last_lead_until_event'])) $defs[]=dub_label('До получения события смены: '.round((float)$s['last_lead_until_event'],1).' с.');
        $defs[]=dub_label('Музыка должна оставаться на Миди. Подключение моста не нажимайте.');
        $defs[]=dub_button('ynison_probe_refresh','Обновить');$defs[]=dub_button('ynison_probe_close','ОК');
        return $defs;
    }
    function ynisonDialog() { return dub_action('show_dialog',array('title'=>'Очередь Миди — Ynison','defs'=>$this->ynisonDefs(true),'close_by_return'=>false,'preferred_width'=>1100)); }
    function debugFolderDefs($folder='',$root='') {
        $volumes=DubDebug::volumes();$items=array();$defs=array();
        if($folder!=='' && $root!=='') {
            $folder=DubDebug::canonical($folder);$root=DubDebug::canonical($root);
            if(!$folder || !$root || !DubDebug::inside($folder,$root)){$folder='';$root='';}
        }
        if($folder==='') {
            $defs[]=dub_label('Выберите накопитель для журнала.');
            if(!$volumes)$defs[]=dub_label('Доступные накопители не найдены.');
            $defs[]=dub_label('Сетевые папки SMB/NFS: сначала откройте нужную папку во вкладке «Файлы» Дуни, затем обновите этот список.');
            $defs[]=dub_button('debug_folder_refresh','Обновить список');
            foreach($volumes as $v)$items[]=array('root'=>$v['root'],'folder'=>$v['root'],'caption'=>dub_get($v,'caption',basename($v['root'])));
        } else {
            $display=$folder;foreach($volumes as $v)if($v['root']===$root && !empty($v['network'])){$rel=ltrim(substr($folder,strlen($root)),'/');$display=dub_get($v,'caption',basename($root)).($rel!==''?' / '.$rel:'');break;}
            $defs[]=dub_label($display);
            $defs[]=dub_button('debug_folder_choose','Сохранять журнал здесь');
            $items[]=array('root'=>'','folder'=>'','caption'=>'Все накопители');
            if($folder!==$root)$items[]=array('root'=>$root,'folder'=>dirname($folder),'caption'=>'На уровень выше');
            $names=@scandir($folder);if(is_array($names))foreach($names as $n) {
                if($n==='.' || $n==='..' || substr($n,0,1)==='.')continue;
                $p=DubDebug::canonical($folder.'/'.$n);
                if($p && is_dir($p) && DubDebug::inside($p,$root) && !is_link($folder.'/'.$n))$items[]=array('root'=>$root,'folder'=>$p,'caption'=>$n);
                if(count($items)>=100){$defs[]=dub_label('Показаны первые 100 папок.');break;}
            }
        }
        foreach($items as $i=>$item) {
            $button=dub_button('debug_folder_open',$item['caption']);$button['specific_def']['push_action']=dub_input('debug_folder_open',array('folder_index'=>$i));$defs[]=$button;
        }
        dub_write($this->tmp.'/debug-folder-ui.json',array('root'=>$root,'folder'=>$folder,'items'=>$items));
        return $defs;
    }

    function debugFolderDialog($defs) {
        $defs[]=dub_button('debug_folder_close','ОК');
        return dub_action('show_dialog',array('title'=>'Папка журнала','defs'=>$defs,'close_by_return'=>false,'preferred_width'=>1100));
    }

    function handle($in) {
        $m10id=dub_get($in,'control_id','');
        if($m10id==='music10_block_seek')return null;
        if($m10id==='music10_cover_tick')return $this->coverTick($in);
        if(in_array($m10id,array('music10_stop','music10_next','music10_prev','music10_pause','music10_play'),true)){dub_write($this->tmp.'/music10-control.json',array('command'=>substr($m10id,8)));return null;}
        $id=dub_get($in,'control_id','');
        DubDebug::init($this->data,$this->tmp);
        if($id==='debug_folder_refresh'){$defs=$this->debugFolderDefs();$defs[]=dub_button('debug_folder_close','ОК');return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>-1));}
        if($id==='debug_folder')return $this->debugFolderDialog($this->debugFolderDefs());
        if($id==='debug_folder_open') {
            $state=dub_read($this->tmp.'/debug-folder-ui.json');$items=dub_get($state,'items',array());$i=dub_get($in,'folder_index',-1);
            if(!is_numeric($i) || !isset($items[(int)$i]))return null;$item=$items[(int)$i];
            $defs=$this->debugFolderDefs($item['folder'],$item['root']);$defs[]=dub_button('debug_folder_close','ОК');
            return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        }
        if($id==='debug_folder_choose') {
            $state=dub_read($this->tmp.'/debug-folder-ui.json');
            try{DubDebug::selectFolder(dub_get($state,'root',''),dub_get($state,'folder',''));$message='Папка сохранена. Файл журнала: '.DubDebug::path();}
            catch(Exception $e){$message='Папка недоступна или запись невозможна. Выберите другую папку.';}
            return dub_action('reset_controls',array('defs'=>array(dub_label($message),dub_button('debug_folder_close','ОК')),'keep_inner_state'=>false,'initial_sel_ndx'=>0));
        }
        if($id==='debug_folder_close')return dub_action('close_dialog_and_run',array('post_action'=>dub_input('debug_folder_root_refresh')));
        if($id==='debug_folder_root_refresh')return dub_action('reset_controls',array('defs'=>$this->rootDefs(),'keep_inner_state'=>false,'initial_sel_ndx'=>4));
        if($id==='debug_toggle') {
            if(DubDebug::enabled()) {
                $logPath=DubDebug::path();$ok=DubDebug::disable();
                $message=$ok?'Файл журнала: '.$logPath:'Не удалось выключить отладку. Проверьте доступность хранилища настроек и повторите.';
            } else {
                $ok=DubDebug::enable(class_exists('DuneSystem')?DuneSystem::$properties:array());
                $message=$ok?'Файл журнала: '.DubDebug::path():DubDebug::errorMessage();
            }
            $info=$this->dialog('Режим отладки',array(dub_label($message)),'debug');
            return dub_action('reset_controls',array('defs'=>$this->rootDefs(),'keep_inner_state'=>false,'initial_sel_ndx'=>3,'post_action'=>$info));
        }
        dub_debug('ui_command',array('command'=>$id));
        if($id==='bridge_play') return $this->play();
        if($id==='ynison_probe_open') { $this->request('ynison_probe_start');return $this->ynisonDialog(); }
        if($id==='ynison_probe_refresh') return dub_action('reset_controls',array('defs'=>$this->ynisonDefs(),'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        if($id==='ynison_probe_close') { $this->request('ynison_probe_stop');return dub_action('close_dialog_and_run',array()); }
        if($id==='queue_probe_open') { $this->request('queue_probe_start');return $this->queueProbeDialog(); }
        if($id==='queue_probe_refresh') return dub_action('reset_controls',array('defs'=>$this->queueProbeDefs(),'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        if($id==='queue_probe_close') { $this->request('queue_probe_stop');return dub_action('close_dialog_and_run',array()); }
        if($id==='information') return $this->dialog('Информация',$this->informationDefs(),'information');
        if($id==='dialog_ok') return dub_action('close_dialog_and_run',array());
        if($id==='account') { $this->start(); return $this->dialog('Аккаунт и Станция',$this->accountDefs(),'account'); }
        if($id==='station') { $this->request('station_refresh'); return $this->dialog('Аккаунт и Станция',$this->accountDefs(),'account'); }
        if($id==='phone_test') return $this->dialog('Проверка сценариев с телефона',$this->phoneDefs(),'phone');
        if($id==='phone_refresh') return $this->poll('phone');
        if($id==='details') return $this->dialog('Состояние моста',$this->detailDefs(),'details');
        if($id==='details_refresh') return $this->poll('details');
        if($id==='poll') return $this->poll(dub_get($in,'page','account'),dub_get($in,'view_hash',''));
        if($id==='account_refresh' || $id==='station_status') return $this->poll('account');
        if($id==='music_player') {
            $value=dub_get($in,'music_player','');
            if(!in_array($value,array('hifi','normal'),true))return null;
            dub_config_patch($this->data,array('music_player'=>$value));
            return dub_action('reset_controls',array('defs'=>$this->accountDefs(),'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        }
        if($id==='autostart') {
            $c=dub_config_patch($this->data,array('autostart'=>dub_get($in,'autostart','yes')==='yes'));
            if($c['autostart']) $this->start();
            return dub_action('reset_controls',array('defs'=>$this->rootDefs(),'initial_sel_ndx'=>1));
        }
        if(in_array($id,array('login_start','login_cancel','logout'),true)) {
            $this->request($id);
            return $this->poll('account');
        }
        if($id==='phone_test_start' || $id==='phone_test_end') {
            $this->request($id); $defs=$this->phoneDefs();
            array_unshift($defs,dub_label($id==='phone_test_start'?'Подождите 10 секунд и нажмите «Обновить». Начинайте запуск с телефона только после надписи «ГОТОВ».':'Проверка завершается. Подождите 5 секунд и нажмите «Обновить».'));
            return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        }
        if($id==='bridge_connect' || $id==='bridge_disconnect') {
            $this->request($id);
            $message=$id==='bridge_connect'
                ?'Запрос на включение моста отправлен. Подождите: подготовка аудио может занять до 120 секунд. Для проверки нажмите «Состояние».'
                :'Запрос на отключение моста отправлен. Подождите до 5 секунд: останавливаем мост и возвращаем звук Станции. Для проверки нажмите «Состояние».';
            $defs=array(dub_label($message),dub_button('details','Состояние'));
            return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>1));
        }
        if($id==='station_retry') {
            $this->request($id); $defs=$this->accountDefs();
            array_unshift($defs,dub_label('Запрос отправлен. Подождите до 10 секунд и нажмите «Обновить». Входить в аккаунт заново не нужно.'));
            return dub_action('reset_controls',array('defs'=>$defs,'keep_inner_state'=>false,'initial_sel_ndx'=>-1));
        }
        if($id==='station_refresh') { $this->request($id); return $this->poll('account'); }
        if($id==='station_ip_open') {
            $stationId=dub_get($this->config(),'station','');$ip=dub_get(dub_get($this->config(),'station_ips',array()),$stationId,'');$parts=$ip!==''?explode('.',$ip):array('','','','');
            $defs=array(dub_label('Адрес запоминается для выбранной Станции. Четыре числа IPv4: вводите цифры пультом, Enter подтверждает число. Return  сохранить и выйти. Все поля пустые  автоматический поиск.'));
            foreach(array('Первое число','Второе число','Третье число','Четвёртое число') as $n=>$label)
                $defs[]=array('name'=>'station_ip_'.$n,'title'=>$label,'kind'=>'text_field','specific_def'=>array('initial_value'=>dub_get($parts,$n,''),'numeric'=>true,'password'=>false,'has_osk'=>false,'width'=>180));
            $data=array('title'=>'Адрес Станции','defs'=>$defs,'close_by_return'=>false,'preferred_width'=>1100,'actions'=>array('key_return'=>dub_input('station_ip_save',array('station_id'=>$stationId))));
            return dub_action('show_dialog',$data);
        }
        if($id==='station_ip_save') {
            require_once dirname(__FILE__).'/lib/wire.php';
            $stationId=dub_get($in,'station_id','');$ip=trim((string)dub_get($in,'station_ip',''));
            if(array_key_exists('station_ip_0',$in)){
                $parts=array();$empty=true;$valid=true;
                for($n=0;$n<4;$n++){$part=trim((string)dub_get($in,'station_ip_'.$n,''));if($part!=='')$empty=false;if(!preg_match('/^[0-9]{1,3}$/D',$part) || (int)$part>255)$valid=false;$parts[]=(string)(int)$part;}
                $ip=$empty?'':($valid?implode('.',$parts):'invalid');
            }
            if($stationId==='' || $stationId!==dub_get($this->config(),'station',''))return null;
            if($ip!=='' && !DubDNS::validEndpoint(array('host'=>$ip,'port'=>1961,'device_id'=>'validation','platform'=>'validation')))
                return dub_action('plugin_show_error',array('fatal'=>false,'title'=>'Адрес Станции','msg_lines'=>array('Введите четыре числа от 0 до 255 для локального IP. Для автоматического поиска оставьте все четыре поля пустыми.')));
            $ips=dub_get($this->config(),'station_ips',array());if($ip==='')unset($ips[$stationId]);else $ips[$stationId]=$ip;
            dub_config_patch($this->data,array('station_ips'=>$ips));$this->request('station_ip_update',$stationId);return dub_action('close_dialog_and_run',array('post_action'=>dub_input('account_refresh')));
        }
        if($id==='station_select') {
            $selected=dub_get($in,'station_select',''); $known=false;
            foreach(dub_get($this->status(),'stations',array()) as $station) if($station['id']===$selected) $known=true;
            if($known) {
                dub_config_patch($this->data,array('station'=>$selected));
                $this->request($id,$selected);
            }
            return $this->poll('station');
        }
        return null;
    }
    public function call_plugin($call_ctx_json) {
        $ctx=json_decode($call_ctx_json,true); $out=null; $op=dub_get($ctx,'op_type_code'); $error=null;
        try {
            $this->initPaths();
            if($op===PLUGIN_OP_GET_FOLDER_VIEW || $op===PLUGIN_OP_GET_NEXT_FOLDER_VIEW) {
                $out=array('multiple_views_supported'=>false,'archive'=>null,'view_kind'=>PLUGIN_FOLDER_VIEW_CONTROLS,
                    'data'=>array('defs'=>$this->rootDefs(),'initial_sel_ndx'=>0));
            } elseif($op==='get_vod_info') { $input=dub_get($ctx,'input_data','');$out=$this->vodInfo(is_array($input)?dub_get($input,'media_url',''):$input); }
            elseif($op===PLUGIN_OP_HANDLE_USER_INPUT) $out=$this->handle(dub_get($ctx,'input_data',array()));
        } catch(Exception $e) { DubDebug::exception('ui_error',$e); $error=dub_action('plugin_show_error',array('fatal'=>false,'title'=>'Alice Dune bridge','msg_lines'=>array($e->getMessage()==='M10_QUEUE'?'Не удалось открыть музыкальную очередь. Сохраните журнал.':(in_array($e->getMessage(),array('storage_write','storage_unavailable','config_lock'),true)?'Нет доступа к хранилищу настроек плагина.':'Ошибка плагина. Сохраните журнал для диагностики.')))); }
        $r=array('has_data'=>$out!==null,'plugin_cookies'=>dub_get($ctx,'plugin_cookies'), 'is_error'=>$error!==null,'error_action'=>$error);
        if($out!==null) { $r['data_type']=$this->get_out_type_code($op); $r['data']=$out; }
        return json_encode($r);
    }
}
DunePluginFw::$instance=new DubPluginFw();
