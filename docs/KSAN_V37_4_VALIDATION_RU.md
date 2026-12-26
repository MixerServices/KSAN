# KSAN v37.4.1 — дополнительные проверки релиза

- PHP syntax: `KsanServiceProvider.php` — без ошибок.
- Все 280 PHP-файлов исходников прошли `php -l`.
- 31 статическая проверка release/deployment контракта пройдена.
- Регрессионные наборы приложения выполняются без vendor/Laravel в тестовом окружении; интеграционный тест, требующий `vendor/autoload.php`, пропускается в исходном архиве и запускается на установленном сервере.
- Живой запуск Chrome и авторизация требуют проверки на целевом desktop-сервере после установки.

---

# KSAN v37.4.0 — отчёт проверок

## Проверено локально

- PHP syntax: все 344 PHP-файла в `app`, `config`, `database`, `routes`, `tests` прошли `php -l`.
- `tests/ksan/v37_4_tor_progress.php`: 13/13.
- `tests/ksan/parser_dusk_session.php`: 78/78.
- `tests/ksan/parser_recovery.php`: 18/18.
- `tests/ksan/parser_captcha.php`: 73/73.
- `tests/ksan/v32_recovery.php`: 35/35.
- `tests/ksan/parser_bumerang.php`: завершён с кодом 0.
- Проверены наличие пяти новых полей в SystemSettingsSchema.
- ZIP тестируется через `unzip -t`; MANIFEST.sha256 содержит хеши всех файлов пакета, кроме самого manifest.

## Изменённые компоненты

- `config/ksan-parser.php`
- `.env.ksan.example`
- `app/Ksan/Parser/Settings.php`
- `app/Ksan/Parser/Browser/DuskSession.php`
- `app/Ksan/Parser/Browser/ProtectionProbe.php`
- `app/Ksan/Parser/Stages/PageInspector.php`
- `app/Ksan/Parser/Stages/PageGate.php`
- `app/Ksan/Admin/SystemSettingsSchema.php`
- `tests/ksan/v37_4_tor_progress.php`
- документация v37.4.

## Ограничения

Реальный `.onion` сайт, production Chrome/ChromeDriver, Cloudflare и аккаунты маркетплейсов в среде сборки не запускались. Проверки используют тестовые браузерные адаптеры и статическую проверку JS-скрипта. После установки проверьте один `.onion` URL и одну страницу с Cloudflare progress на тестовом аккаунте.

Автоматические перезагрузки Cloudflare challenge пять раз не включены. После 120 секунд без `Verifying… 100%` задача завершается с `CLOUDFLARE_PROGRESS_TIMEOUT`, сохраняя профиль и cookies.
