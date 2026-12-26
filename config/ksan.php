<?php
// KSAN: настройки поискового модуля. Код площадок берётся из platforms.code, а не из списка в PHP.
$provider=trim((string)env('AI_PROVIDER','venice'))?:'venice';
// Пустая переменная не должна скрывать заполненный совместимый ключ.
$first=static function(...$values): string {foreach($values as $value)if(trim((string)$value)!=='')return trim((string)$value);return '';};

$defaultBase=$provider==='local'?'http://127.0.0.1:8001/v1':($provider==='venice'?'https://api.venice.ai/api/v1':'');
return [
    'currency'=>require __DIR__.'/ksan-currency.php',
    'onion_url'=>env('KSAN_ONION_URL',''),
    'media_http_cache_seconds'=>(int)env('KSAN_MEDIA_HTTP_CACHE_SECONDS',60),
    'media_watermark'=>['enabled'=>(bool)env('KSAN_MEDIA_WATERMARK_ENABLED',true),'text'=>(string)env('KSAN_MEDIA_WATERMARK_TEXT','KSAN.AI')],
    'backup'=>[
        'root'=>storage_path('app/private/ksan/backups'),
        'timeout'=>(int)env('KSAN_BACKUP_TIMEOUT',3600),
        'upload_mb'=>(int)env('KSAN_BACKUP_UPLOAD_MB',2048),
        'max_gb'=>(int)env('KSAN_BACKUP_MAX_GB',50),
    ],
    'support'=>['per_hour'=>(int)env('KSAN_SUPPORT_PER_HOUR',6),'per_day'=>(int)env('KSAN_SUPPORT_PER_DAY',20)],
    'admin_ai'=>[
        'model'=>(string)env('KSAN_ADMIN_AI_MODEL',''),
        'image_model'=>(string)env('KSAN_ADMIN_AI_IMAGE_MODEL',''),
        'context_messages'=>(int)env('KSAN_ADMIN_AI_CONTEXT_MESSAGES',24),
        'context_chars'=>(int)env('KSAN_ADMIN_AI_CONTEXT_CHARS',60000),
        'output_tokens'=>(int)env('KSAN_ADMIN_AI_OUTPUT_TOKENS',4096),
        'upload_mb'=>(int)env('KSAN_ADMIN_AI_UPLOAD_MB',8),
        'timeout'=>(int)env('KSAN_ADMIN_AI_TIMEOUT',180),
    ],
    'page_size'=>(int)env('KSAN_SEARCH_PAGE_SIZE',10),
    'catalog_page_size'=>(int)env('KSAN_CATALOG_PAGE_SIZE',3),
    'seller_preview_size'=>(int)env('KSAN_SELLER_PREVIEW_SIZE',3),
    'suggestion_count'=>(int)env('KSAN_SEARCH_SUGGESTION_COUNT',3),
    'ranking_cache_ttl'=>(int)env('KSAN_RANKING_CACHE_TTL',60),
    'rank_views_weight'=>(float)env('KSAN_RANK_VIEWS_WEIGHT',0.02),
    'rank_clicks_weight'=>(float)env('KSAN_RANK_CLICKS_WEIGHT',0.06),
    // Имена модуля стабильны; версия поставки указывается только в архиве и CHANGELOG.
    'offline'=>((bool)env('OFFLINE',false)||(bool)env('offline',false)||(bool)env('KSAN_OFFLINE',false)),
    'offline_cache_ttl'=>(int)env('KSAN_OFFLINE_CACHE_TTL',180),
    'allow_ai_cache_when_offline'=>(bool)env('KSAN_AI_CACHE_WHEN_OFFLINE',true),
    'history_cookie_days'=>(int)env('KSAN_HISTORY_COOKIE_DAYS',30),
    'history_context_turns'=>4,
    'admin'=>[
        'path'=>trim((string)env('KSAN_ADMIN_PATH','contorlPanel'),'/'),
        'idle_minutes'=>30,
        'require_https'=>(bool)env('KSAN_ADMIN_HTTPS_ONLY',true),
        'login_attempts'=>5,
    ],
    'title'=>env('KSAN_TITLE','Ksan'),
    
    'agent_name'=>'Vexa',
    'media_path'=>(trim((string)env('KSAN_MEDIA_PATH',''))?:storage_path('app/private/ksan/media')),
    'media_max_bytes'=>5242880,
    'analytics'=>[
        'cache_ttl'=>(int)env('KSAN_METRICS_CACHE_TTL',60),
        'enabled'=>(bool)env('KSAN_ANALYTICS_ENABLED',true),
        'respect_dnt'=>(bool)env('KSAN_ANALYTICS_RESPECT_DNT',true),
        // Only public card views/redirects, never the administrative editing screens.
        'count_admin'=>(bool)env('KSAN_ANALYTICS_COUNT_ADMIN',true),
        'cookie_days'=>365,
        'observation_days'=>30,
    ],

    'prefix'=>trim(env('KSAN_PREFIX','search'),'/'),
    // Новые файлы не заменяют каталог предыдущего модуля и основную базу Laravel.
    'database'=>(trim((string)env('KSAN_DATABASE',''))?:storage_path('app/private/ksan/catalog.sqlite')),
    'state_database'=>(trim((string)env('KSAN_STATE_DATABASE',''))?:storage_path('app/private/ksan/state.sqlite')),
    'cache_path'=>storage_path('app/private/ksan/cache'),
    'shared_public_cache'=>(bool)env('KSAN_SHARED_PUBLIC_CACHE',true),
    'cache_ttl'=>(int)env('KSAN_CACHE_TTL',21600),
    'empty_cache_ttl'=>300,
    'cache_wait_seconds'=>8,
    'cache_max_bytes'=>128*1024*1024,
    'requests_per_minute'=>(int)env('KSAN_REQUESTS_PER_MINUTE',60),
    'ai_calls_per_user_day'=>(int)env('KSAN_AI_CALLS_PER_USER_DAY',1000),
    'ai_calls_global_day'=>(int)env('KSAN_AI_CALLS_GLOBAL_DAY',10000),
    'max_concurrent_ai_searches'=>(int)env('KSAN_CONCURRENT_AI',3),
    'candidate_limit'=>(int)env('KSAN_SEARCH_CANDIDATES',500),
    'max_message_chars'=>1200,
    'history_days'=>30,
    'stock_fresh_hours'=>24,
    'link_fresh_hours'=>72,
    'photos_default'=>true,
    // local — совместимый HTTP-сервер локальной модели, не обучение модели внутри Laravel.
    'ai'=>[
        'planner_tokens'=>(int)env('KSAN_AI_PLANNER_TOKENS',16384),
        'planner_retry_tokens'=>(int)env('KSAN_AI_PLANNER_RETRY_TOKENS',32768),
        'model_output_limit'=>(int)env('KSAN_AI_MODEL_OUTPUT_LIMIT',0),
        'writer_tokens'=>(int)env('KSAN_AI_WRITER_TOKENS',2200),
        'structured_retries'=>(int)env('KSAN_AI_STRUCTURE_RETRIES',1),
        'disable_thinking'=>(bool)env('KSAN_AI_DISABLE_THINKING',true),
        'dialogue'=>(bool)env('KSAN_AI_DIALOGUE',true),

        'enabled'=>(bool)env('KSAN_AI_ENABLED',true),
        'provider'=>$provider,
        'key'=>$first(env('AI_API_KEY',''),$provider==='venice'?env('VENICE_API_KEY',''):''),
        'endpoint'=>$first(env('AI_ENDPOINT',''),rtrim($first(env('AI_BASE_URL',''),$defaultBase),'/').'/chat/completions'),
        'model'=>$first(env('AI_MODEL',''),$provider==='venice'?env('VENICE_MODEL','abliteration-abliterated-model-large-v2'):''),
        'proxy'=>env('AI_PROXY',''),
        'allow_http'=>(bool)env('AI_ALLOW_HTTP',false),
        'timeout'=>(int)env('AI_TIMEOUT',240),
        'total_timeout'=>(int)env('AI_TOTAL_TIMEOUT',600),
        'connect_timeout'=>(int)env('AI_CONNECT_TIMEOUT',25),
        'attempts'=>(int)env('AI_REQUEST_ATTEMPTS',2),
        'retry_delay_ms'=>(int)env('AI_RETRY_DELAY_MS',800),
        'cooldown'=>(int)env('AI_RETRY_COOLDOWN',15),
        'auto_probe'=>(bool)env('AI_AUTO_PROBE',true),
        'probe_interval'=>(int)env('AI_PROBE_INTERVAL',15),
        'probe_timeout'=>(int)env('AI_PROBE_TIMEOUT',45),
        'health_ttl'=>(int)env('AI_HEALTH_TTL',120),
        'json_mode'=>env('AI_JSON_MODE','auto'),
        'token_field'=>env('AI_TOKEN_FIELD','max_completion_tokens'),
        'verify'=>(bool)env('KSAN_VERIFY_NARRATIVE',true),
    ],
    // Приоритет — относительный вес среди подходящих записей, НЕ процент гарантированных показов.
    // sponsored=true явно маркирует платное размещение. Рейтинги при этом не меняются.
    'platform_priorities'=>[
        // 'atlas'=>['priority'=>70,'sponsored'=>false],
        // 'spectrum'=>['priority'=>30,'sponsored'=>true],
    ],
    // Индивидуальные запреты/приоритеты находятся в sellers и seller_platform_rules в БАЗЕ.
    // В режиме exclusive допустима лишь одна площадка: обход через глобальные контакты закрыт.
];
