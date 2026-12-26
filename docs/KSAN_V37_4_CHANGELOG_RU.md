# KSAN v37.4.1 — исправления Scheduler и runtime PHP

- Все расписанные Artisan-команды запускаются через фактический PHP CLI KSAN с явным `-c`, `PHPRC` и `PHP_INI_SCAN_DIR`.
- Добавлены отдельные журналы stdout/stderr плановых задач `storage/logs/schedule-*.log`.
- Убран дублирующий запуск `ksan:admin:work` из Scheduler: административная очередь обслуживается постоянным Supervisor worker.
- Миграций БД нет; схема остаётся 14.

---

# KSAN v37.4.0 — изменения

- Сохранён фикс Guzzle/SOCKS5 для Venice и health-probe 1024 токена.
- `.onion`: увеличены page-load timeout, WebDriver command timeout и безопасный DOM/URL read retry. Настройки отдельные, не влияют на clearnet.
- Cloudflare progress page распознаётся по `Please wait, while we are analyzing your request`.
- Пассивное ожидание видимого `Verifying… 100%` ограничено 120 секундами; стандартный Cloudflare timeout отсчитывается после 100%.
- Добавлены параметры в `config/ksan-parser.php`, `.env.ksan.example`, Settings validation и SystemSettingsSchema.
- Никаких автоматических кликов Turnstile/Ignore & Proceed и циклических перезагрузок challenge.
- Схема БД остаётся 14.
