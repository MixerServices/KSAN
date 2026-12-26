<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Только известные прикладные параметры. Имена PHP-классов и пути БД не принимаются из веба. */
final class SystemSettingsSchema
{
    public const GROUPS=['rates'=>'Курсы валют и шаблоны Вексы','media'=>'Изображения и загрузка','search'=>'Поиск и Векса','ai'=>'Подключение ИИ','parser'=>'Сканеры страниц','links'=>'Доступность ссылок','captcha'=>'Распознавание CAPTCHA','statistics'=>'Статистика','limits'=>'Нагрузка и кеш','admin'=>'Безопасность панели','backup'=>'Резервные копии','admin_ai'=>'Личный ИИ администратора','support'=>'Обращения посетителей'];
    public static function fields(): array
    {
        $out=[];
        $add=function(string $id,string $path,string $group,string $label,string $help,string $type='text',array $extra=[])use(&$out){
            $out[$id]=compact('path','group','label','help','type')+$extra;
        };
        $add('KSAN_ONION_URL','ksan.onion_url','search','Tor-адрес KSAN','Полный http(s) адрес собственного v3 onion-сервиса. Пусто — заголовок выключен. Не создаёт Tor-сервис.','onion',['empty'=>true]);
        $add('KSAN_RATES_ENABLED','ksan.currency.enabled','rates','Курсы в диалоге без ИИ','Планировщик обновляет локальный кеш каждые 10 минут. Coinbase; резерв — ExchangeRate-API (дневные котировки) и Kraken. Прямых запросов к ЦБ нет.','bool');
        $add('KSAN_RATES_DEFAULT_QUOTE','ksan.currency.default_quote','rates','Валюта ответа по умолчанию','Прямо указанная посетителем валюта имеет приоритет.','enum',['choices'=>['RUB'=>'Российский рубль','USD'=>'Доллар США']]);
        $add('KSAN_RATES_TIMEOUT','ksan.currency.timeout','rates','Тайм-аут источника, секунд','Сбой не обнуляет последний успешный курс.','int',['min'=>5,'max'=>60]);
        $add('KSAN_RATES_PROXY','ksan.currency.proxy','rates','Прокси источников курсов','Пусто — прямое HTTPS-соединение; допустим socks5h://host:port.','proxy',['empty'=>true]);
        $add('KSAN_RATES_ALIASES','ksan.currency.aliases','rates','Названия валют и разговорные варианты (JSON)','Объект USD, RUB, BYN, EUR, UAH, KZT, BTC, USDT; значения — массивы слов и словосочетаний.','json');
        $add('KSAN_RATES_PATTERNS','ksan.currency.patterns','rates','Шаблоны запросов (JSON)','Массив фраз: «курс {from}», «переведи {amount} {from} в {to}». Это обычный текст, не regex.','json');
        $add('KSAN_RATES_ANSWER_TEMPLATE','ksan.currency.answer_template','rates','Шаблон ответа','Поля: {amount}, {from}, {value}, {to}, {source}, {updated}, {stale}. Происхождение и устаревание не скрываются.','text');
        $add('KSAN_MEDIA_WATERMARK_ENABLED','ksan.media_watermark.enabled','media','Водяной знак на изображениях','PHP выдаёт отдельную копию. Оригинал не меняется. Нужен GD; без него показывается исходное изображение.','bool');
        $add('KSAN_MEDIA_WATERMARK_TEXT','ksan.media_watermark.text','media','Текст водяного знака','По умолчанию KSAN.AI: полупрозрачная надпись по диагонали без подложки. Для кириллицы нужен GD с FreeType и системный DejaVu Sans.','text',['max'=>80]);
        $add('KSAN_PARSER_MEDIA_ASYNC','ksan-parser.media_async','media','Загружать фотографии отдельным процессом','Сканер сохраняет карточки и задания. Запустите php artisan ksan:media:work; без работника задания ждут в очереди.','bool');
        $add('KSAN_MEDIA_HEADLESS','ksan-parser.media_headless','media','Скрытый браузер загрузчика','По умолчанию включён: отдельный работник проверяет вход через Chrome без окна. Профиль и cookies сохраняются. Выключайте только когда процессу доступен экран DISPLAY.','bool');
        $add('KSAN_MEDIA_JOB_TTL','ksan-parser.media_job_ttl','media','Срок ожидания задания изображений, секунд','Срок задания в очереди. Работник подтверждает вход в том же аккаунте и берёт свежие cookies; старый снимок не даёт права на анонимное скачивание. После срока нужен новый сбор.','int',['min'=>300,'max'=>86400]);
        $add('KSAN_MEDIA_JOB_ATTEMPTS','ksan-parser.media_job_attempts','media','Попыток скачивания изображения','Повторы сетевых ошибок с паузой. Вход и CAPTCHA проходят в том же профиле; занятый профиль ждёт без расхода попытки.','int',['min'=>1,'max'=>10]);
        $add('KSAN_LINK_PROXY_FIRST','ksan-parser.link_proxy_first','links','Первый порт SOCKS5h','Проверяем ссылки напрямую и через прокси на 127.0.0.1. Для .onion используем только прокси.','int',['min'=>1,'max'=>65535]);
        $add('KSAN_LINK_PROXY_LAST','ksan-parser.link_proxy_last','links','Последний порт SOCKS5h','Включительно. Не более 32 последовательных портов. Должны быть настоящими SOCKS-портами, не управляющими портами Tor.','int',['min'=>1,'max'=>65535]);
        $add('KSAN_LINK_CONCURRENCY','ksan-parser.link_concurrency','links','Одновременных соединений','По умолчанию 5. Прямой запрос и запрос через прокси занимают по одному месту.','int',['min'=>1,'max'=>20]);
        $add('KSAN_LINK_CONNECT_TIMEOUT','ksan-parser.link_connect_timeout','links','Соединение на одном порту, секунд','Максимальное ожидание подключения через один SOCKS5h-порт.','int',['min'=>1,'max'=>120]);
        $add('KSAN_LINK_TIMEOUT','ksan-parser.link_timeout','links','Одна попытка через порт, секунд','GET и не более трёх редиректов в пределах исходного сайта. Весь перебор может занять это время × число портов.','int',['min'=>1,'max'=>180]);
        $add('KSAN_LINK_INTERVAL','ksan-parser.link_interval','links','Проверять обычные ссылки каждые, секунд','По умолчанию 600 (10 минут), отсчёт от последней завершённой проверки. Все включённые ссылки всех маркетплейсов.','int',['min'=>60,'max'=>86400]);
        $add('KSAN_LINK_DEAD_AFTER','ksan-parser.link_dead_after','links','Считать мёртвой после недоступности, секунд','По умолчанию 1800 (30 минут). Нужны повторные неудачные проверки; 0 — с первой. Отказ локального пула не считается доказанным отказом сайта.','int',['min'=>0,'max'=>604800]);
        $add('KSAN_LINK_DEAD_INTERVAL','ksan-parser.link_dead_interval','links','Перепроверять мёртвые ссылки каждые, секунд','По умолчанию 1800 (30 минут). Первая проверка от отметки смерти, последующие — от предыдущей проверки. Успех возвращает обычный интервал.','int',['min'=>60,'max'=>86400]);
        $add('KSAN_LINK_TTL','ksan-parser.link_ttl','links','Актуальность успешного результата, секунд','Публичные ссылки скрываются при устаревшем результате. Эффективный срок не меньше интервала обычной проверки плюс 60 секунд.','int',['min'=>60,'max'=>172800]);
        $add('KSAN_PARSER_DOMAIN_CONNECT_TIMEOUT','ksan-parser.domain_connect_timeout','parser','Соединение при проверке домена, секунд','Для диагностики проверяются оба маршрута, кроме .onion. Настройка подключения самого сканера сохраняется.','int',['min'=>1,'max'=>120]);
        $add('KSAN_PARSER_DOMAIN_TIMEOUT','ksan-parser.domain_timeout','parser','Вся проверка одного домена, секунд','Включает GET и до трёх редиректов внутри того же домена. Публичный поиск сеть не ожидает.','int',['min'=>1,'max'=>180]);
        $add('KSAN_PARSER_DOMAIN_TTL','ksan-parser.domain_ttl','parser','Актуальность успешной проверки, секунд','После этого срока публичные ссылки на проверяемый домен скрываются до следующего успешного измерения.','int',['min'=>30,'max'=>86400]);
        $add('KSAN_PARSER_DOMAIN_RECHECK','ksan-parser.domain_recheck','parser','Повтор проверки домена перед сканированием, секунд','Кеш предварительной проверки парсера. Общий мониторинг ссылок настраивается отдельно в разделе «Доступность ссылок».','int',['min'=>15,'max'=>86400]);
        $add('KSAN_PARSER_DOMAIN_RETRY','ksan-parser.domain_retry','parser','Пауза после неудачной проверки, секунд','После паузы недоступный домен снова участвует в проверках. Ручное отключение не отменяется.','int',['min'=>5,'max'=>3600]);
        $add('KSAN_PARSER_DOMAIN_ATTEMPTS','ksan-parser.domain_attempts','parser','Доменов проверить перед запуском','Максимум новых сетевых проверок за запуск. Доступные результаты кеша не расходуют этот предел.','int',['min'=>1,'max'=>30]);
        $add('KSAN_PARSER_DOMAIN_BATCH','ksan-parser.domain_batch','parser','Размер партии старого проверяющего модуля','Совместимость с вызовами v20. Новый ksan:links:check проверяет все ожидающие ссылки; ограничение задаётся явно через --limit.','int',['min'=>1,'max'=>200]);
        $add('KSAN_TITLE','ksan.title','search','Название проекта','Отображается в публичном поиске.');
        $add('OFFLINE','ksan.offline','search','Только локальный поиск','Не обращаться к внешней модели. Поиск по каталогу остаётся доступен.','bool');
        $add('KSAN_AI_ENABLED','ksan.ai.enabled','search','Использовать ИИ','Выключение не останавливает локальный поиск.','bool');
        $add('KSAN_AI_CACHE_WHEN_OFFLINE','ksan.allow_ai_cache_when_offline','search','Сохранённые ответы при выключенном ИИ','Разрешить уже проверенные ответы из кеша без новых обращений.','bool');
        $add('KSAN_VERIFY_NARRATIVE','ksan.ai.verify','search','Проверять объяснения Вексы','Дополнительная проверка текста по фактам; может увеличить расход API.','bool');
        foreach([
            'KSAN_SEARCH_PAGE_SIZE'=>['page_size','Карточек за одну выдачу',1,50,'Размер обычной выдачи и её продолжений. По умолчанию 10. Для общего обзора «Покажи каталог» есть отдельный размер ниже.'],
            'KSAN_CATALOG_PAGE_SIZE'=>['catalog_page_size','Карточек в обзоре каталога',1,50,'Для «Покажи каталог» и его продолжений. По умолчанию 3; «Показать ещё» появляется только при наличии следующих опубликованных результатов.'],
            'KSAN_SELLER_PREVIEW_SIZE'=>['seller_preview_size','Товаров внутри магазина',1,50,'Число мини-карточек по фильтрам запроса. Явное число пользователя имеет приоритет в пределах 50.'],
            'KSAN_SEARCH_SUGGESTION_COUNT'=>['suggestion_count','Сколько означает «несколько»',1,10,'Размер дополнительной подборки, когда пользователь не назвал число.'],
            'KSAN_SEARCH_CANDIDATES'=>['candidate_limit','Окно кандидатов для ранжирования',50,2000,'Больше кандидатов — шире выбор по рейтингу и популярности, но больше нагрузка. Фильтры и исключения применяются до окна.'],
            'KSAN_RANKING_CACHE_TTL'=>['ranking_cache_ttl','Обновлять порядок выдачи, секунд',1,3600,'Ограничивает срок кеша готовой выдачи, чтобы учитывать свежую популярность.'],
        ]as $id=>$v)$add($id,'ksan.'.$v[0],'search',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_RANK_VIEWS_WEIGHT','ksan.rank_views_weight','search','Вес просмотров','Добавка к рейтингу через логарифм числа просмотров. Общий бонус популярности ограничен 0,5.','decimal',['min'=>0,'max'=>1]);
        $add('KSAN_RANK_CLICKS_WEIGHT','ksan.rank_clicks_weight','search','Вес переходов','Добавка к рейтингу через логарифм числа переходов; точные фильтры, цена и выбранная сортировка сохраняют приоритет.','decimal',['min'=>0,'max'=>1]);
        $add('KSAN_METRICS_CACHE_TTL','ksan.analytics.cache_ttl','statistics','Кеш просмотров и переходов, секунд','0 — читать без файлового кеша; рекомендуемое начальное значение 60. Счётчики сохраняются в базе точно, отображение может немного отставать.','int',['min'=>0,'max'=>3600]);
        $add('AI_PROVIDER','ksan.ai.provider','ai','Тип подключения','При смене сервиса укажите его адрес, модель и новый ключ. Старый ключ автоматически не переносится.','enum',['choices'=>['venice'=>'Venice','compatible'=>'Совместимый API','local'=>'Локальная модель']]);
        $add('AI_ENDPOINT','ksan.ai.endpoint','ai','Полный адрес API','Полный адрес запроса, включая /chat/completions. AI_BASE_URL в .env преобразуется в этот адрес.','url');
        $add('AI_MODEL','ksan.ai.model','ai','Название модели','Точное название из настроек вашего провайдера.');
        $add('AI_API_KEY','ksan.ai.key','ai','Ключ доступа к ИИ','Пустое поле сохраняет прежний ключ. Для удаления выберите «Очистить». VENICE_API_KEY также может быть источником значения.','secret');
        $add('AI_PROXY','ksan.ai.proxy','ai','Прокси для ИИ','Например socks5h://host:1080. Логин и пароль URL-кодируются. «Очистить» означает прямое подключение.','proxy',['secret'=>true,'empty'=>true]);
        $add('AI_ALLOW_HTTP','ksan.ai.allow_http','ai','Разрешить незашифрованный HTTP','Нужно только для доверенного локального сервера модели. Для внешнего сервиса оставьте выключенным.','bool');
        $add('AI_JSON_MODE','ksan.ai.json_mode','ai','Формат ответа API','Обычно «Автоматически». Менять только при несовместимости провайдера.','enum',['choices'=>['auto'=>'Автоматически','schema'=>'JSON Schema','object'=>'JSON Object']]);
        $add('KSAN_AI_PLANNER_TOKENS','ksan.ai.planner_tokens','ai','Токены плана поиска','По умолчанию 16384. Включает рассуждения и готовый JSON. Это не число строк базы; SQL применяет фильтры отдельно.','int',['min'=>512,'max'=>65536]);
        $add('KSAN_AI_PLANNER_RETRY_TOKENS','ksan.ai.planner_retry_tokens','ai','Бюджет после обрыва плана','По умолчанию 32768. Повтор после finish_reason=length получает увеличенный лимит, но не выше указанного предела модели. Повтор может оплачиваться.','int',['min'=>512,'max'=>131072]);
        $add('KSAN_AI_MODEL_OUTPUT_LIMIT','ksan.ai.model_output_limit','ai','Максимальный вывод выбранной модели','0 — предел провайдера неизвестен; используются ваши бюджеты. Укажите maxCompletionTokens из списка моделей. Ограничивает все служебные JSON-запросы. При смене модели проверьте заново.','int',['min'=>0,'max'=>131072]);
        $add('KSAN_MEDIA_HTTP_CACHE_SECONDS','ksan.media_http_cache_seconds','media','Кеш публичного изображения, секунд','По умолчанию 60; 0 отключает HTTP-кеш. Удаление или отключение может стать видимым с задержкой до этого срока. Приватные изображения админки не кешируются.','int',['min'=>0,'max'=>300]);
        $add('KSAN_AI_WRITER_TOKENS','ksan.ai.writer_tokens','ai','Токены пояснения Вексы','По умолчанию 2200. Видимый текст по-прежнему ограничивается отдельно.','int',['min'=>512,'max'=>16384]);
        $add('KSAN_AI_STRUCTURE_RETRIES','ksan.ai.structured_retries','ai','Повторить неверный или оборванный JSON','0–2 дополнительных попытки в общем временном и платном бюджете. Ошибочный JSON не принимается частично.','int',['min'=>0,'max'=>2]);
        $add('KSAN_AI_DISABLE_THINKING','ksan.ai.disable_thinking','ai','Короткий режим для служебных JSON','Только Venice. Просим отключить рассуждения в поиске; модель может не поддерживать отключение. Личный чат не меняется.','bool');
        $add('KSAN_AI_DIALOGUE','ksan.ai.dialogue','search','Живые уточнения Вексы','Один дополнительный короткий запрос для приветствий и уточнений. Редактором изменённая служебная фраза имеет приоритет. При сбое — локальный текст.','bool');
        $add('AI_TOKEN_FIELD','ksan.ai.token_field','ai','Параметр ограничения ответа','Зависит от совместимости сервиса.','enum',['choices'=>['max_completion_tokens'=>'max_completion_tokens','max_tokens'=>'max_tokens']]);
        foreach(['AI_TIMEOUT'=>['timeout','Один запрос, секунд',5,600],'AI_TOTAL_TIMEOUT'=>['total_timeout','Весь ответ, секунд',10,600],'AI_CONNECT_TIMEOUT'=>['connect_timeout','Соединение, секунд',1,120]] as $id=>$v)
            $add($id,'ksan.ai.'.$v[0],'ai',$v[1],'По истечении времени поиск использует локальный ответ.','int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_PARSER_PROXY','ksan-parser.proxy','parser','Общий прокси сканеров','Используется, когда в карточке маркетплейса не указан свой прокси. Для браузера SOCKS5 без авторизации; DNS через SOCKS5h.','proxy',['secret'=>true,'empty'=>true,'browser'=>true]);
        $add('KSAN_PARSER_ALLOW_DIRECT','ksan-parser.allow_direct','parser','Разрешить работу без прокси','Отключённый прокси не должен незаметно заменяться прямым соединением.','bool');
        $add('KSAN_PARSER_WINDOW_WIDTH','ksan-parser.window_size.0','parser','Ширина рабочей области браузера, px','Виртуальная ширина страницы, не разрешение монитора. По умолчанию 1600 px; диапазон 320–3840. Применится при следующем запуске браузера в headed и headless режимах.','int',['min'=>320,'max'=>3840]);
        $add('KSAN_PARSER_WINDOW_HEIGHT','ksan-parser.window_size.1','parser','Высота рабочей области браузера, px','Виртуальная высота страницы. По умолчанию 950 px; диапазон 240–2160. Размер применяется одинаково в headed и headless режимах; cookies не удаляются.','int',['min'=>240,'max'=>2160]);
        $add('KSAN_PARSER_HEADLESS','ksan-parser.headless','parser','Скрывать окно браузера','Выключено — окно видно. Для фоновых очередей серверу нужен экран либо скрытый режим.','bool');
        $add('KSAN_PARSER_HTML_WITHOUT_IMAGES','ksan-parser.html_without_images','parser','Экономить трафик на обычных страницах','Не загружать картинки в окне обычной страницы. Логотипы независимо скачиваются локально с cookies, Referer и прокси текущего профиля. При CAPTCHA изображения включаются обратно.','bool');
        $ints=[
            'STARTUP_TIMEOUT'=>['startup_timeout','Запуск браузера, секунд',1,120,'Время ожидания запуска ChromeDriver.'],
            'COMMAND_TIMEOUT'=>['command_timeout','Ответ браузера, секунд',1,120,'Ограничение одной команды ChromeDriver после запуска.'],
            'STATE_POLL_MS'=>['state_poll_ms','Проверка страницы, миллисекунд',50,5000,'Интервал проверки смены состояния страницы.'],
            'READ_RETRY_TIMEOUT'=>['read_retry_timeout','Ожидание ответа браузера',1,300,'Повтор только безопасного чтения адреса/DOM. По умолчанию 90 секунд; форма не отправляется повторно.'],
            'BROWSER_RESTARTS'=>['browser_restarts','Перезапусков браузера',1,10,'До 3 на запуск. Тот же аккаунт и профиль; остановка по Ctrl+C и блокировка аккаунта не повторяются.'],
            'RECOVERY_DELAY_MS'=>['recovery_delay_ms','Пауза перед восстановлением, мс',1,30000,'По умолчанию 2000 мс. Задача страницы остаётся закреплена за одним работником.'],
            'CAPTCHA_PADDING'=>['captcha_padding','Поля вокруг CAPTCHA, пикселей',0,30,'По умолчанию 5 CSS px с каждой стороны. Реальный снимок области браузера в памяти, без скачивания IMG и без клика. Если Chrome DevTools недоступен, платный запрос не отправляется.'],
            'CAPTCHA_STABLE_MS'=>['captcha_stable_ms','Стабильная картинка, миллисекунд',100,5000,'После фокуса поля дождаться неизменной картинки; по умолчанию 800.'],
            'LOGO_CONNECT_TIMEOUT'=>['logo_connect_timeout','Соединение для логотипа',1,60,'Секунды на соединение с адресом IMG через тот же прокси, что у браузера.'],
            'LOGO_TIMEOUT'=>['logo_timeout','Полная загрузка логотипа',1,180,'Секунды на скачивание полного файла, включая перенаправления; отрисовка в Chrome не нужна.'],
            'IMAGE_TIMEOUT'=>['image_timeout','Ожидание изображений',1,120,'Сколько секунд ждать картинку CAPTCHA или изображения для визуального сценария.'],
            'CLOUDFLARE_TIMEOUT'=>['cloudflare_timeout','Ожидание Cloudflare после 100%',1,600,'Секунды ожидания самостоятельного завершения проверки. Это не обход Cloudflare.'],
            'PHISHING_CHECKS'=>['phishing_checks','Проверки предупреждения о фишинге',1,10,'Количество только чтений страницы в одной сессии. Кнопка Ignore & Proceed не нажимается. По умолчанию 5.'],
            'PHISHING_POLL_MS'=>['phishing_poll_ms','Интервал проверки фишинг-предупреждения, мс',100,30000,'По умолчанию 3000 мс. После ручного снятия предупреждения сканирование продолжается.'],
            'PAGE_TIMEOUT'=>['page_timeout','Всё восстановление страницы',10,86400,'Общий бюджет в секундах для входа, проверок и возвратов.'],
            'CHALLENGE_TIMEOUT'=>['challenge_timeout','Одна CAPTCHA',10,1500,'Бюджет ожидания формы, API и результата в секундах.'],
            'CHALLENGE_ATTEMPTS'=>['max_challenge_attempts','CAPTCHA на один этап',1,100,'По умолчанию 50 для предварительной проверки и отдельно 50 для формы входа. При переходе между этапами счётчик начинается с 1.'],
            'CHALLENGE_TOTAL_ATTEMPTS'=>['max_challenge_total_attempts','Всего CAPTCHA за запуск',1,1000,'Предохранитель от бесконечных переходов между этапами. По умолчанию 100; при смене этапа и успешном входе не сбрасывается.'],
            'CLICK_TIMEOUT'=>['click_timeout','Ожидание кнопки перед кликом, секунд',1,120,'По умолчанию 20. Дождаться появления, включения и отсутствия перекрывающих блоков. После отправки клика второй раз автоматически не нажимать.'],
            'TARGET_RETURNS'=>['max_target_returns','Возвратов к странице',1,5,'Предел повторных открытий исходного адреса после входа или проверки.'],
            'LOGIN_ATTEMPTS'=>['max_login_attempts','Попыток на один этап входа',1,100,'По умолчанию 50. Новая подтверждённая сессия завершает этап; при следующем истечении сессии счётчик начинается заново. Отказ реквизитов или блокировка останавливают вход.'],
            'BROWSERS'=>['max_browsers_per_marketplace','Потоков на маркетплейс',1,5,'До пяти независимых профилей. Занятый аккаунт пропускается; после отказа сайта замены нет.'],
            'NAVIGATION_TIMEOUT'=>['navigation_timeout','Открытие страницы',1,600,'Максимум секунд на одну обычную навигацию. Для .onion действует отдельный увеличенный лимит.'],
            'TOR_NAVIGATION_TIMEOUT'=>['tor_navigation_timeout','Открытие .onion страницы',30,1800,'Увеличенный page-load timeout только для адресов .onion. Обычные сайты не замедляются. По умолчанию 300 секунд.'],
            'TOR_COMMAND_TIMEOUT'=>['tor_command_timeout','Команда браузера на .onion',10,300,'Время ответа WebDriver при работе с .onion. По умолчанию 90 секунд.'],
            'TOR_READ_RETRY_TIMEOUT'=>['tor_read_retry_timeout','Повтор чтения DOM на .onion',10,300,'Повторяются только безопасные чтения URL/DOM; формы и POST не отправляются повторно. По умолчанию 180 секунд.'],
            'CLOUDFLARE_PROGRESS_TIMEOUT'=>['cloudflare_progress_timeout','Ожидание Verifying 100%',10,120,'Если виден текст Please wait, while we are analyzing your request, ждать видимого Verifying… 100% не более 120 секунд. Автоперезагрузка не выполняется.'],
            'CLOUDFLARE_PROGRESS_POLL_MS'=>['cloudflare_progress_poll_ms','Проверять прогресс Cloudflare, мс',250,5000,'Интервал безопасного чтения видимого текста прогресса. По умолчанию 1000 мс.'],
            'AUTH_TIMEOUT'=>['auth_timeout','Подтверждение входа',1,600,'Секунды ожидания признака успешной авторизации.'],
        ];
        foreach($ints as $id=>$v)$add('KSAN_PARSER_'.$id,'ksan-parser.'.$v[0],'parser',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_RUCAPTCHA_KEY','ksan-captcha.providers.rucaptcha.key','captcha','Ключ RuCaptcha','Не включает платные задачи сам по себе. Сервис выбирается отдельно в карточке маркетплейса.','secret');
        $add('KSAN_RUCAPTCHA_LANGUAGE','ksan-captcha.providers.rucaptcha.language','captcha','Язык сервиса CAPTCHA','Языковой пул исполнителей для распознавания картинок и текста.','enum',['choices'=>['en'=>'English','ru'=>'Русский']]);
        $add('KSAN_CAPTCHA_PROXY','ksan-captcha.proxy','captcha','Прокси сервиса CAPTCHA','Соединение с API распознавания. При наследовании отсутствующей env-переменной использует общий прокси сканеров.','proxy',['secret'=>true,'empty'=>true]);
        $add('KSAN_CAPTCHA_ALLOW_DIRECT','ksan-captcha.allow_direct','captcha','Разрешить API CAPTCHA без прокси','Нужно включить явно, чтобы пустой прокси означал прямое соединение.','bool');
        foreach([
            'CONNECT_TIMEOUT'=>['connect_timeout','Соединение с API, секунд',1,120,'Максимум на установление соединения и работу прокси.'],
            'REQUEST_TIMEOUT'=>['request_timeout','Один HTTP-запрос, секунд',1,180,'Ограничение одного createTask/getTaskResult, не всего решения.'],
            'SOLVE_TIMEOUT'=>['solve_timeout','Всё решение в сервисе, секунд',10,600,'Общий бюджет создания, пауз, сетевых повторов и ожидания ответа.'],
            'CREATE_ATTEMPTS'=>['create_attempts','Попыток создания задачи',1,10,'По умолчанию 3 всего. После сетевого тайм-аута ID может быть потерян: повтор способен создать дополнительную платную задачу. 1 отключает повторы.'],
            'POLL_ATTEMPTS'=>['poll_attempts','Попыток при ошибке опроса',1,10,'По умолчанию 3 подряд для одного taskId. Статус «решается» не является ошибкой и ожидается до общего тайм-аута.'],
            'POLL_INTERVAL'=>['poll_interval','Интервал опроса, секунд',5,30,'RuCaptcha рекомендует ждать 5–10 секунд между запросами статуса.'],
            'RETRY_DELAY_MS'=>['retry_delay_ms','Пауза перед сетевым повтором, миллисекунд',1000,30000,'Для опроса задачи пауза не меньше 5000 миллисекунд.'],
        ]as $id=>$v)$add('KSAN_CAPTCHA_'.$id,'ksan-captcha.'.$v[0],'captcha',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        foreach([
            'TIMEOUT'=>['timeout','Время создания копии, секунд',60,14400,'Одна задача; большой сайт может требовать больше времени.'],
            'UPLOAD_MB'=>['upload_mb','Максимум загружаемого архива, МБ',1,20480,'Дополнительно действуют лимиты PHP и веб-сервера.'],
            'MAX_GB'=>['max_gb','Предел распакованной копии, ГБ',1,500,'Предохраняет от заполнения диска и архивных бомб.'],
        ]as $id=>$v)$add('KSAN_BACKUP_'.$id,'ksan.backup.'.$v[0],'backup',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        foreach(['ENABLED'=>['enabled','Собирать статистику','Считать просмотры карточек и переходы.'],'RESPECT_DNT'=>['respect_dnt','Учитывать запрет отслеживания','Не считать посетителей с сигналом Do Not Track.'],'COUNT_ADMIN'=>['count_admin','Учитывать администратора в публичном поиске','Административные страницы в статистику карточек не входят.']] as $id=>$v)
            $add('KSAN_ANALYTICS_'.$id,'ksan.analytics.'.$v[0],'statistics',$v[1],$v[2],'bool');
        $add('KSAN_SHARED_PUBLIC_CACHE','ksan.shared_public_cache','limits','Общий кеш публичной выдачи','Одинаковые поиски могут использовать общий результат. Личные истории не объединяются.','bool');
        foreach([
            'KSAN_CACHE_TTL'=>['cache_ttl','Хранить поисковый ответ, секунд',0,604800],
            'KSAN_OFFLINE_CACHE_TTL'=>['offline_cache_ttl','Хранить локальный ответ, секунд',0,86400],
            'KSAN_HISTORY_COOKIE_DAYS'=>['history_cookie_days','Срок истории в браузере, дней',1,365],
            'KSAN_REQUESTS_PER_MINUTE'=>['requests_per_minute','Сообщений в минуту',1,600],
            'KSAN_AI_CALLS_PER_USER_DAY'=>['ai_calls_per_user_day','Вызовов ИИ на посетителя в сутки',1,100000],
            'KSAN_AI_CALLS_GLOBAL_DAY'=>['ai_calls_global_day','Вызовов ИИ на проект в сутки',1,1000000],
            'KSAN_CONCURRENT_AI'=>['max_concurrent_ai_searches','Одновременных поисков с ИИ',1,32],
        ] as $id=>$v)$add($id,'ksan.'.$v[0],'limits',$v[1],'Лимит применяется к новым запросам. Лимиты вызовов считаются по обращениям к модели, не по сообщениям.','int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_ADMIN_HTTPS_ONLY','ksan.admin.require_https','admin','Только HTTPS для панели','На рабочем сайте держите включённым. Выключение допустимо для локального тестирования.','bool');
        $add('AI_AUTO_PROBE','ksan.ai.auto_probe','ai','Автоматически проверять восстановление','При открытом поиске пробуем модель после сбоя; планировщик также проверяет сбой раз в минуту. Пробный ответ расходует небольшой бюджет API.','bool');
        foreach([
            'AI_REQUEST_ATTEMPTS'=>['attempts','Попыток одного запроса',1,4,'2 включая первую. Только временные ошибки. При потере ответа повтор может повторно расходовать бюджет API.'],
            'AI_RETRY_DELAY_MS'=>['retry_delay_ms','Пауза перед повтором, мс',0,10000,'Применяется только внутри текущего запроса; общий бюджет ожидания сохраняется.'],
            'AI_RETRY_COOLDOWN'=>['cooldown','Пауза после сетевой ошибки, секунд',1,120,'После паузы следующий поиск снова пробует ИИ. Ошибки ключа и баланса имеют отдельную паузу 300 секунд.'],
            'AI_PROBE_INTERVAL'=>['probe_interval','Интервал пробного подключения, секунд',10,300,'Общий для посетителей. Несколько окон не создают несколько одновременных проб. Планировщик без открытого сайта срабатывает раз в минуту.'],
            'AI_PROBE_TIMEOUT'=>['probe_timeout','Ожидание пробного ответа, секунд',5,120,'Проверка настоящим коротким ответом модели, не только доступностью списка моделей.'],
            'AI_HEALTH_TTL'=>['health_ttl','Актуальность индикатора связи, секунд',30,600,'После этого успешный старый ответ больше не служит доказательством текущей доступности.'],
        ]as $id=>$v)$add($id,'ksan.ai.'.$v[0],'ai',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_ADMIN_AI_MODEL','ksan.admin_ai.model','admin_ai','Модель личного чата','Пусто — та же модель, что у Вексы. Для анализа картинок нужна модель с supportsVision.','text',['empty'=>true]);
        $add('KSAN_ADMIN_AI_IMAGE_MODEL','ksan.admin_ai.image_model','admin_ai','Модель редактирования изображений','Выберите ID из списка inpaint в разделе ИИ. Пусто — редактирование не включено. Текстовая модель здесь не подходит.','text',['empty'=>true]);
        foreach([
            'CONTEXT_MESSAGES'=>['context_messages','Сообщений в контексте',2,60,'Вся история хранится до очистки; в запрос отправляется только последнее окно.'],
            'CONTEXT_CHARS'=>['context_chars','Текстовый контекст, символов',2000,200000,'Ограничение текста перед отправкой; файлы дополнительно ограничены по общему размеру.'],
            'OUTPUT_TOKENS'=>['output_tokens','Максимум токенов ответа',128,16384,'Возможности и цена зависят от выбранной модели.'],
            'UPLOAD_MB'=>['upload_mb','Максимум одного вложения, МБ',1,16,'Не больше трёх файлов и 24 МБ на запрос. Действуют также лимиты PHP и веб-сервера.'],
            'TIMEOUT'=>['timeout','Ожидание личного ИИ, секунд',10,600,'Личный чат и редактирование картинок. Веб-сервер должен позволять такое время ожидания.'],
        ]as $id=>$v)$add('KSAN_ADMIN_AI_'.$id,'ksan.admin_ai.'.$v[0],'admin_ai',$v[1],$v[4],'int',['min'=>$v[2],'max'=>$v[3]]);
        $add('KSAN_SUPPORT_PER_HOUR','ksan.support.per_hour','support','Обращений в час на посетителя','Применяется при окончательной отправке; привязка к посетителю, не к IP.','int',['min'=>1,'max'=>100]);
        $add('KSAN_SUPPORT_PER_DAY','ksan.support.per_day','support','Обращений в сутки на посетителя','Черновики не расходуют лимит готовых обращений.','int',['min'=>1,'max'=>1000]);
        return $out;
    }
    public static function secret(array $f): bool { return $f['type']==='secret'||!empty($f['secret']); }
    public static function validate(string $id,mixed $value): mixed
    {
        $f=self::fields()[$id]??throw new FieldError(['settings'=>'Неизвестный параметр.']);
        $fail=fn()=>throw new FieldError(['settings'=>'Проверьте поле «'.$f['label'].'». '.$f['help']]);
        if(!is_scalar($value)&&$value!==null)$fail();
        $v=trim((string)$value);
        if($f['type']==='json'){
            if(strlen($v)>24000)$fail();
            try{if($id==='KSAN_RATES_ALIASES')\App\Ksan\CurrencyIntent::validateAliases($v);else \App\Ksan\CurrencyIntent::validatePatterns($v);}catch(\Throwable){$fail();}
            return $v;
        }
        if($id==='KSAN_RATES_ANSWER_TEMPLATE')try{return \App\Ksan\CurrencyIntent::validateTemplate($v);}catch(\Throwable){$fail();}
        if($f['type']==='onion'){try{return \App\Ksan\OnionLocation::validate($v);}catch(\Throwable){$fail();}}
        if(strlen($v)>4096||preg_match('/[\x00-\x1f\x7f]/',$v))$fail();
        if($f['type']==='bool'){
            if(!in_array($value,[true,false,0,1,'0','1'],true))$fail();return (bool)$value;
        }
        if($f['type']==='int'){
            if(!preg_match('/^\d{1,9}$/D',$v)||(int)$v<$f['min']||(int)$v>$f['max'])$fail();return (int)$v;
        }
        if($f['type']==='decimal'){if(!is_numeric($v)||(float)$v<$f['min']||(float)$v>$f['max'])$fail();return (float)$v;}
        if($f['type']==='enum'&&!array_key_exists($v,$f['choices']))$fail();
        if($f['type']==='url'){
            if(!\App\Ksan\Urls::http($v)||parse_url($v,PHP_URL_USER)||parse_url($v,PHP_URL_PASS)||parse_url($v,PHP_URL_FRAGMENT)||parse_url($v,PHP_URL_QUERY))$fail();
        }
        if($f['type']==='proxy'&&$v!==''){
            $p=parse_url($v);
            if(!$p||!in_array($p['scheme']??'',['socks5h','socks5','http','https'],true)||empty($p['host'])||empty($p['port'])||$p['port']<1||$p['port']>65535||!empty($p['path'])||isset($p['query'])||isset($p['fragment']))$fail();
            if(!empty($f['browser']))try{\App\Ksan\Parser\Proxy::parse($v,false);}catch(\Throwable){$fail();}
        }
        if($v===''&&!self::secret($f)&&empty($f['empty']))$fail();
        return $v;
    }
}
