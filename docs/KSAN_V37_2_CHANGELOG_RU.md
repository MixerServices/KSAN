# KSAN v37.2 — исправление подключения Venice и проверка установки

## Исправлено

1. `app/Ksan/Ai.php`: удалена передача `CURLOPT_PROXY`/`CURLOPT_NOPROXY` через Guzzle `curl` request option при одновременном использовании Guzzle `proxy`. Прокси передаётся только штатным параметром `proxy`.
2. `app/Ksan/AiGateway.php`: такое же исправление для общего шлюза моделей, балансов и других запросов.
3. `app/Ksan/AiHealth.php`: лимит диагностического текстового ответа увеличен с 64 до 1024 токенов. Это важно для моделей, у которых часть completion tokens уходит на reasoning, даже при запросе отключить thinking.

## Причина

Guzzle выбрасывает `InvalidArgumentException`, когда `CURLOPT_PROXY` передан через опцию `curl`, поскольку прокси уже управляется опцией `proxy`. В `Ai` исключение ошибочно классифицировалось как `network`, поэтому Векса показывала Offline, хотя прямой cURL и SOCKS-подключение к Venice работали.

## Не изменялось

- `.env`, `APP_KEY`, настройки модели и ключи провайдера;
- прокси браузера, CAPTCHA, Tor и диапазоны SOCKS;
- промпты и обычные лимиты генерации Вексы;
- схема базы данных (остаётся схема 14), миграции и каталог;
- настройки очередей и Supervisor.

## Ручная проверка после установки

```bash
sudo /usr/local/bin/ksan-run php8.3 artisan ksan:ai-check --request
sudo /usr/local/bin/ksan-run php8.3 artisan ksan:ai-probe
sudo supervisorctl status ksan-admin
```

Ожидается успешный сетевой тест, `Online` и `ksan-admin RUNNING`.
