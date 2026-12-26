# KSAN v37.4.0 — установка на Ubuntu рядом с другими проектами

Инструкция предназначена для отдельного VPS/VDS с Ubuntu 24.04 amd64, Nginx и systemd. Если сервер использует ISPmanager/Plesk/Hestia, Apache, Docker или несколько PHP-FPM версий с нестандартными пакетами — не применяйте конфиги панели вслепую: сначала проверьте её схему управления сайтами.

## 0. Принцип безопасности

- Не удаляйте существующие сайты, Nginx vhost, cron, Supervisor groups или PHP-FPM pools.
- Не меняйте глобальную альтернативу `/usr/bin/php`.
- Не выполняйте `supervisorctl restart all`.
- Корень web-сайта KSAN — только `/var/www/ksan.ai/public`.
- `.env`, `vendor`, базы, профили Chrome и `storage/app/private` не должны быть доступны через HTTP.
- Для действующего проекта не заменяйте `.env`, APP_KEY, базы или профили.
- Общий пользователь `www-data` не обеспечивает изоляцию файлов между сайтами. Для изоляции используйте отдельного системного пользователя/контейнер, если это допустимо архитектурой.

## 1. Аудит существующего сервера

```bash
sudo -i
cat /etc/os-release
dpkg --print-architecture
php -v
readlink -f /usr/bin/php
nginx -t
nginx -T 2>/dev/null | grep -nE 'server_name|listen'
systemctl --type=service --state=running --no-pager
ss -lntp
free -h
df -h / /var/www
ls -ld /var/www/ksan.ai 2>/dev/null || true
```

Продолжайте только на Ubuntu 24.04 amd64. Если `/var/www/ksan.ai` уже содержит проект, не делайте чистую распаковку поверх него.

## 2. Сохранить конфигурацию сервера

```bash
B="/root/before-ksan-$(date +%Y%m%d-%H%M%S)"
install -d -m 0700 "$B"
cp -a /etc/nginx "$B/"
cp -a /etc/php "$B/"
cp -a /etc/supervisor "$B/"
cp -a /etc/cron.d "$B/"
nginx -T > "$B/nginx-expanded.txt" 2>&1
systemctl --type=service --state=running > "$B/services.txt"
dpkg-query -W > "$B/packages.txt"
```

Эта копия конфигураций не заменяет backup баз данных и файлов других проектов.

## 3. Проверить/установить PHP 8.3, не меняя системный PHP

Проверьте наличие PHP 8.3:

```bash
apt-get update
apt-cache policy php8.3-cli php8.3-fpm
```

Если PHP 8.3 отсутствует, установите только необходимые пакеты после просмотра плана:

```bash
PKGS=(php8.3-cli php8.3-fpm php8.3-common php8.3-opcache
php8.3-mbstring php8.3-sqlite3 php8.3-curl php8.3-xml
php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath
nginx supervisor cron logrotate curl ca-certificates unzip git sqlite3)

apt-get -s --no-upgrade install "${PKGS[@]}"
```

Если план предлагает удаление/замену PHP или пакетов других сайтов, остановитесь. Если план безопасен:

```bash
NEEDRESTART_MODE=l apt-get --no-upgrade install "${PKGS[@]}"
```

Проверка:

```bash
php8.3 -v
php8.3 -r 'foreach (["pdo_sqlite","mbstring","curl","dom","fileinfo","zip","gd","pcntl","sodium","openssl"] as $e) echo "$e: ".(extension_loaded($e)?"OK":"MISSING").PHP_EOL;'
```

Не переключайте `/usr/bin/php`, если другие проекты используют другую версию.

## 4. Пользователь и каталоги

```bash
getent passwd www-data
install -d -o www-data -g www-data -m 0755 /var/www/ksan.ai
install -d -o www-data -g www-data -m 0700 /var/lib/ksan-ai
install -d -o www-data -g www-data -m 0700 /var/lib/ksan-ai/.cache /var/lib/ksan-ai/.config
```

Если используете отдельный systemd/FPM pool, HOME для браузера задайте явно `/var/lib/ksan-ai`. Не меняйте login shell или пароль `www-data`.

## 5. Распаковка и зависимости

Загрузите `KSAN_v37_4_0_COMPLETE.zip` в `/tmp`:

```bash
unzip -t /tmp/KSAN_v37_4_0_COMPLETE.zip
unzip /tmp/KSAN_v37_4_0_COMPLETE.zip -d /var/www/ksan.ai
chown -R www-data:www-data /var/www/ksan.ai
```

Для уже существующего проекта не делайте `chown -R` вслепую: сначала сохраните владельцев `storage`, `.env`, `database` и приватных профилей.

Установите зависимости по инструкции установщика из проекта. Все Artisan/Composer команды запускайте PHP 8.3 от `www-data`, из корня проекта. Не создавайте второй Laravel поверх KSAN.

## 6. APP_KEY и .env

Создайте/отредактируйте `.env` из `.env.ksan.example`. Для существующего проекта сохраняйте текущие APP_KEY и БД. Новый APP_KEY генерируйте только при первой установке и пустом ключе.

Основные параметры:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ksan.ai
KSAN_ADMIN_PATH=contorlPanel
KSAN_ADMIN_HTTPS_ONLY=true
SESSION_SECURE_COOKIE=true
KSAN_PARSER_QUEUE_CONNECTION=ksan_parser
KSAN_PARSER_QUEUE_RETRY_AFTER=43200
KSAN_PARSER_TOR_NAVIGATION_TIMEOUT=300
KSAN_PARSER_TOR_COMMAND_TIMEOUT=90
KSAN_PARSER_TOR_READ_RETRY_TIMEOUT=180
KSAN_PARSER_CLOUDFLARE_PROGRESS_TIMEOUT=120
KSAN_PARSER_CLOUDFLARE_PROGRESS_POLL_MS=1000
```

Не копируйте весь пример поверх текущего `.env`; не дублируйте переменные.

## 7. Nginx и PHP-FPM

Добавьте отдельный vhost для `ksan.ai`, не удаляя конфиги других доменов. `root` должен быть `/var/www/ksan.ai/public`, PHP передавайте в выделенный сокет/pool KSAN. Используйте конфигурацию Nginx из `deploy/ksan/production/nginx.conf` как шаблон, адаптируя сокет и пути под фактическую версию PHP.

Проверьте:

```bash
nginx -t
systemctl reload nginx
```

Reload Nginx выполняется только после успешного теста. Не перезапускайте общий Nginx без необходимости.

Для отдельного FPM pool скопируйте шаблон `deploy/ksan/production/php-fpm.conf`, адаптируйте `listen`, `user`, `group`, `php_admin_value[open_basedir]` и HOME. Проверьте конфигурацию конкретной версии PHP-FPM и перезагрузите только соответствующий сервис/pool.

## 8. Chrome и Tor

Если Chrome уже используется другими проектами, не обновляйте его без проверки ChromeDriver. Убедитесь, что версия ChromeDriver совместима с Chrome.

Для Tor используйте отдельную службу и отдельный локальный SOCKS-порт, например `127.0.0.1:19050`, если такой порт свободен. Не меняйте существующие `9050`, `9053`, `9055`, `9057`. Проверьте:

```bash
ss -lntp | grep 19050
curl --socks5-hostname 127.0.0.1:19050 --connect-timeout 30 --max-time 90 https://check.torproject.org/api/ip
```

В `.env`/админке задайте согласованный SOCKS5h URL. Порты SOCKS не открывайте наружу.

## 9. Supervisor и cron

Добавляйте отдельный Supervisor program group `ksanai`/`ksan-*`, не перезаписывая общие конфиги. Для запуска от `www-data` задайте `directory`, `user`, `environment=HOME="/var/lib/ksan-ai"` и явный путь PHP.

```bash
supervisorctl reread
supervisorctl update ksanai
supervisorctl status
```

Не используйте `restart all`.

Добавьте один файл `/etc/cron.d/ksan-ai` с полем пользователя `www-data`. Проверьте, что нет второго расписания KSAN:

```bash
grep -RniE 'ksan|schedule:run|schedule:work' /etc/cron.d /etc/crontab 2>/dev/null
systemctl enable --now cron
```

## 10. Финальная проверка

Запускайте команды через существующую команду-обёртку проекта или `sudo -u www-data` с корректным HOME и рабочим каталогом:

```bash
cd /var/www/ksan.ai
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan config:clear
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan config:cache
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan ksan:doctor
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan schedule:list
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan ksan:parser:queue-check 1
```

`1` замените на ID маркетплейса. Проверьте вход, один небольшой сбор, фоновые задачи и backup/restore. Перед запуском полного сканирования убедитесь, что профиль аккаунта не занят другим worker.

## 11. Проверка `.onion` и Cloudflare progress

Для `.onion` адресов используются отдельные лимиты:
- page load: 300 секунд;
- WebDriver command: 90 секунд;
- безопасное чтение DOM/URL: до 180 секунд.

Для страницы с `Please wait, while we are analyzing your request` сканер пассивно ждёт видимый `Verifying… 100%` до 120 секунд. После 100% начинается обычный `cloudflare_timeout` (по умолчанию 90 секунд).

Если 100% не появляется, задача останавливается с `CLOUDFLARE_PROGRESS_TIMEOUT`, профиль сохраняется. Автоматические пять reload-попыток не выполняются: не перезапускаем challenge циклически и не пытаемся обходить защиту.
