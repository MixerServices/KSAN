<?php
/** API secrets are server-side only. Register additional providers here, never from HTML. */
return [
    'proxy_inherit'=>env('KSAN_CAPTCHA_PROXY',null)===null,
    'proxy'=>env('KSAN_CAPTCHA_PROXY',env('KSAN_PARSER_PROXY','socks5h://127.0.0.1:9050')),
    'allow_direct'=>(bool)env('KSAN_CAPTCHA_ALLOW_DIRECT',false),
    'connect_timeout'=>(int)env('KSAN_CAPTCHA_CONNECT_TIMEOUT',10),
    'request_timeout'=>(int)env('KSAN_CAPTCHA_REQUEST_TIMEOUT',30),
    'solve_timeout'=>(int)env('KSAN_CAPTCHA_SOLVE_TIMEOUT',180),
    'create_attempts'=>(int)env('KSAN_CAPTCHA_CREATE_ATTEMPTS',3),
    'poll_attempts'=>(int)env('KSAN_CAPTCHA_POLL_ATTEMPTS',3),
    'poll_interval'=>(int)env('KSAN_CAPTCHA_POLL_INTERVAL',5),
    'retry_delay_ms'=>(int)env('KSAN_CAPTCHA_RETRY_DELAY_MS',5000),
    'providers'=>[
        'rucaptcha'=>[
            'class'=>\App\Ksan\Captcha\RuCaptcha::class,
            'label'=>'RuCaptcha · API v2',
            'key'=>env('KSAN_RUCAPTCHA_KEY',''),
            'language'=>env('KSAN_RUCAPTCHA_LANGUAGE','en'),
        ],
    ],
];
