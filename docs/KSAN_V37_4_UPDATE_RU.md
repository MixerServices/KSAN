# Дополнение v37.4.1 к обновлению KSAN v37.4

Патч v37.4.1 не меняет схему базы данных (остаётся schema 14). Он исправляет запуск фоновых Artisan-команд: Scheduler использует тот же PHP CLI профиль, что и менеджер, а задачи пишут отдельные журналы. Admin worker обслуживается одним постоянным Supervisor процессом. Для текущего установочного архива используйте менеджер KSAN Universal 1.5.35 и инструкцию `CONTINUE_RU.md` из комплекта релиза.

---

# KSAN v37.4.0 — обновление с v37.3.2

Дата сборки: 16 декабря 2026. Схема БД остаётся **14**; миграция не требуется.

## Что изменено

1. Сохранены исправления Venice/Guzzle из v37.2: Laravel/Guzzle использует штатный параметр `proxy`, без конфликтующего `CURLOPT_PROXY` в `curl` options.
2. Сохранён диагностический лимит AI health-probe 1024 токена.
3. `PageGate` передаёт объект браузера шестым аргументом в `CloudflareProtectionWait::untilCleared()`. Сигнатура остаётся:
   ```php
   public static function untilCleared(
       \\Closure $warningVisible,
       \\Closure $pause,
       \\Closure $checkpoint,
       int $checks = 5,
       int $intervalMs = 3000,
       ?object $browser = null,
       bool $proceedOnFailure = true
   ): bool
   ```
4. Для `.onion`-адресов Dusk использует отдельные увеличенные бюджеты загрузки страницы и безопасного чтения DOM/URL. Обычные clearnet-страницы используют прежние тайм-ауты.
5. Cloudflare progress interstitial распознаётся по видимому тексту `Please wait, while we are analyzing your request`. Парсер пассивно ожидает `Verifying… 100%` до 120 секунд. Только после появления 100% начинается обычный тайм-аут Cloudflare.
6. Добавлены настройки в `.env` и административные системные настройки.

## Важное ограничение

Если progress-индикатор не достигает 100% за 120 секунд, задание завершается с `CLOUDFLARE_PROGRESS_TIMEOUT`, профиль и cookies сохраняются. **Автоматическая перезагрузка страницы пять раз не выполняется**: многократное обновление Cloudflare challenge может повторно запускать/обходить защитную проверку и приводить к циклу. Для продолжения требуется штатное завершение проверки или ручная проверка оператором. Код не кликает Turnstile и не нажимает `Ignore & Proceed`.

## Новые настройки

```dotenv
KSAN_PARSER_TOR_NAVIGATION_TIMEOUT=300
KSAN_PARSER_TOR_COMMAND_TIMEOUT=90
KSAN_PARSER_TOR_READ_RETRY_TIMEOUT=180
KSAN_PARSER_CLOUDFLARE_TIMEOUT=90
KSAN_PARSER_CLOUDFLARE_PROGRESS_TIMEOUT=120
KSAN_PARSER_CLOUDFLARE_PROGRESS_POLL_MS=1000
```

Эти строки добавляются в существующий `.env`, не заменяя его. Настройки, сохранённые в админке, могут иметь приоритет над `.env`.

В админке:
- Настройки системы → Сканеры страниц → «Открытие .onion страницы».
- «Команда браузера на .onion».
- «Повтор чтения DOM на .onion».
- «Ожидание Verifying 100%».
- «Проверять прогресс Cloudflare».
- «Ожидание Cloudflare после 100%».

## Обновление действующего сервера

1. Сделайте резервную копию проекта и профилей. Не трогайте `.env`, `APP_KEY`, базы, `storage/app/private` и браузерные профили.
2. Дождитесь завершения активных задач парсера.
3. Распакуйте архив `KSAN_v37_4_0_COMPLETE.zip` в корень проекта, например `/var/www/ksan.ai`. Архив содержит пути от корня Laravel.
4. Проверьте PHP и конфигурацию:

```bash
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Parser/Browser/DuskSession.php
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Parser/Browser/ProtectionProbe.php
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Parser/Stages/PageInspector.php
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Parser/Stages/PageGate.php
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Parser/Settings.php
sudo /usr/local/bin/ksan-run php8.3 -l app/Ksan/Admin/SystemSettingsSchema.php
sudo /usr/local/bin/ksan-run php8.3 -l config/ksan-parser.php
```

5. Добавьте новые параметры в `.env` при необходимости. Не дублируйте уже существующие ключи.
6. Пересоберите кеш и перезапустите только процессы KSAN:

```bash
sudo /usr/local/bin/ksan-run php8.3 artisan config:clear
sudo /usr/local/bin/ksan-run php8.3 artisan config:cache
sudo systemctl reload php8.3-fpm
sudo /usr/local/bin/ksan-run php8.3 artisan queue:restart
sudo supervisorctl status
```

`queue:restart` помечает долгоживущие workers на штатное завершение. Убедитесь, что Supervisor снова поднял их. Не выполняйте `supervisorctl restart all` на сервере с другими проектами.

7. Проверьте конфигурацию и очередь:

```bash
sudo /usr/local/bin/ksan-run php8.3 artisan ksan:parser:queue-check 1
sudo /usr/local/bin/ksan-run php8.3 artisan ksan:doctor
sudo /usr/local/bin/ksan-run php8.3 artisan schedule:list
```

Замените `1` на ID площадки. Миграция не требуется.

## Проверки сборки

Локально проверены PHP syntax для всех изменённых файлов, новый тест `tests/ksan/v37_4_tor_progress.php`, `parser_dusk_session.php` (78 checks), `parser_captcha.php` (73 checks), `parser_recovery.php` (18 checks), `v32_recovery.php` (35 checks) и `parser_bumerang.php` (весь набор завершился с кодом 0 при 60-секундном лимите). Реальные `.onion` сайты, Tor circuit, Cloudflare и production Chrome не запускались.
