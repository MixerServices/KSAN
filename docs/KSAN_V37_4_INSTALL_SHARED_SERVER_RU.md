# KSAN v37.4.0 — пошаговая установка рядом с другими проектами

Цель: Ubuntu 24.04 amd64, существующий Nginx и другие сайты, каталог `/var/www/ksan.ai`, PHP/Artisan/Chrome/работники от `www-data`. Это отдельный vhost и отдельный PHP-FPM pool. Не заменяйте системный PHP и конфигурации других проектов.

> Если сервер управляется ISPmanager/Plesk/Hestia, Apache или Docker, не применяйте конфигурацию Nginx напрямую: сначала определите, кто управляет vhost и PHP-FPM. Для строгой файловой изоляции используйте отдельного системного пользователя/контейнер; общий `www-data` её не обеспечивает.

## 1. Аудит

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

Продолжайте только на Ubuntu 24.04 amd64. Если каталог уже содержит KSAN, не выполняйте чистую установку поверх него.

## 2. Сохранить конфигурации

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

Это копия конфигураций, не backup баз других проектов.

## 3. Проверить PHP 8.3 и расширения

```bash
apt-get update
apt-cache policy php8.3-cli php8.3-fpm
```

Если PHP 8.3 отсутствует, сначала изучите план:

```bash
PKGS=(php8.3-cli php8.3-fpm php8.3-common php8.3-opcache
php8.3-mbstring php8.3-sqlite3 php8.3-curl php8.3-xml
php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath
supervisor cron logrotate curl ca-certificates unzip git sqlite3)

apt-get -s --no-upgrade install "${PKGS[@]}"
```

Если план удаляет/заменяет пакеты других проектов — остановитесь. Если безопасен:

```bash
NEEDRESTART_MODE=l apt-get --no-upgrade install "${PKGS[@]}"
```

Проверка:

```bash
php8.3 -v
php8.3 -r 'foreach (["pdo_sqlite","mbstring","curl","dom","fileinfo","zip","gd","pcntl","sodium","openssl"] as $e) echo "$e: ".(extension_loaded($e)?"OK":"MISSING").PHP_EOL;'
```

Не меняйте глобальную альтернативу `/usr/bin/php`.

## 4. Подготовить пользователя и каталоги

```bash
getent passwd www-data
install -d -o www-data -g www-data -m 0755 /var/www/ksan.ai
install -d -o www-data -g www-data -m 0700 /var/lib/ksan-ai
install -d -o www-data -g www-data -m 0700 /var/lib/ksan-ai/.cache /var/lib/ksan-ai/.config /var/lib/ksan-ai/.composer
install -d -o www-data -g www-data -m 0755 /var/log/ksan-ai
```

Не назначайте `www-data` пароль, shell или sudo. Для Chrome и Supervisor задавайте `HOME=/var/lib/ksan-ai` явно.

## 5. Распаковать исходники и установить Composer-зависимости

Загрузите полный архив `KSAN_v37_4_0_COMPLETE.zip` в `/tmp`:

```bash
unzip -t /tmp/KSAN_v37_4_0_COMPLETE.zip
```

Для новой установки распакуйте в пустой каталог:

```bash
test -z "$(find /var/www/ksan.ai -mindepth 1 -maxdepth 1 -print -quit)" || {
  echo "Каталог не пуст. Не продолжать чистую установку поверх существующих файлов."
  exit 1
}
unzip /tmp/KSAN_v37_4_0_COMPLETE.zip -d /var/www/ksan.ai
chown -R www-data:www-data /var/www/ksan.ai
```

Для Composer используйте официальный установщик с проверкой SHA-384 и отдельный `composer.phar`; не заменяйте общий Composer других проектов. Затем выполните команды установщика KSAN из корня проекта от `www-data` с PHP 8.3. Не создавайте второй Laravel поверх распакованного приложения.

```bash
cd /var/www/ksan.ai
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 ksan-install.php --prepare-only
```

Если установщик этой сборки показывает другой синтаксис в `php ksan-install.php --help`, используйте его вывод. Не продолжайте при ошибке Composer/installer.

## 6. `.env` и APP_KEY

Скопируйте нужные значения из `.env.ksan.example` в новый `.env`. Не дублируйте строки. Для новой установки настройте:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ksan.ai
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
KSAN_ADMIN_PATH=contorlPanel
KSAN_ADMIN_HTTPS_ONLY=true
KSAN_PARSER_QUEUE_CONNECTION=ksan_parser
KSAN_PARSER_QUEUE_RETRY_AFTER=43200

# Пример отдельного Tor SOCKS listener, только если он настроен:
AI_PROXY=socks5h://127.0.0.1:19050
KSAN_PARSER_PROXY=socks5h://127.0.0.1:19050
KSAN_CAPTCHA_PROXY=socks5h://127.0.0.1:19050
KSAN_LINK_PROXY_FIRST=19050
KSAN_LINK_PROXY_LAST=19050

KSAN_PARSER_TOR_NAVIGATION_TIMEOUT=300
KSAN_PARSER_TOR_COMMAND_TIMEOUT=90
KSAN_PARSER_TOR_READ_RETRY_TIMEOUT=180
KSAN_PARSER_CLOUDFLARE_PROGRESS_TIMEOUT=120
KSAN_PARSER_CLOUDFLARE_PROGRESS_POLL_MS=1000
```

Не задавайте Tor-порт, пока он не слушает локально. Для существующей установки сохраняйте прежние значения прокси, APP_KEY и баз.

Установите права:

```bash
chown www-data:www-data /var/www/ksan.ai/.env
chmod 0600 /var/www/ksan.ai/.env
```

APP_KEY генерируйте только при первой установке и пустом ключе. Не заменяйте существующий ключ.

## 7. Отдельный PHP-FPM pool и Nginx vhost

Создайте отдельный pool KSAN с `user=www-data`, `group=www-data` и отдельным Unix socket, например `/run/php/ksan-ai.sock`. Не добавляйте настройки в pool других сайтов. PHP-FPM имеет отдельные конфигурационные файлы и сокеты; проверьте конкретную версию:

```bash
php-fpm8.3 --test
systemctl status php8.3-fpm --no-pager
```

Создайте отдельный Nginx server block только для `ksan.ai`. Его `root` строго:

```nginx
root /var/www/ksan.ai/public;
```

PHP передавайте в выделенный сокет KSAN. Не меняйте общий `nginx.conf`, не удаляйте чужие `sites-enabled` и не открывайте `/var/www/ksan.ai` как web root.

```bash
nginx -t && systemctl reload nginx
```

## 8. Chrome и Tor

Если Chrome уже установлен и используется другими проектами, не обновляйте его без проверки ChromeDriver. ChromeDriver должен соответствовать версии Chrome.

Для Tor выделите отдельный локальный SOCKS-порт, например `127.0.0.1:19050`, если он свободен. Не меняйте существующие Tor listeners:

```bash
ss -lntp | grep -E '9050|9053|9055|9057|19050'
```

Проверьте выбранный порт:

```bash
curl --socks5-hostname 127.0.0.1:19050 --connect-timeout 30 --max-time 90 https://check.torproject.org/api/ip
```

Порт должен слушать только loopback. Не открывайте SOCKS наружу.

## 9. Supervisor и cron только для KSAN

Добавьте отдельные program names/группу для KSAN. В каждом процессе явно задайте:

```ini
user=www-data
directory=/var/www/ksan.ai
environment=HOME="/var/lib/ksan-ai",USER="www-data",LOGNAME="www-data"
```

Перед загрузкой конфигурации проверьте пути и командные флаги, доступные в `php artisan help`. Затем:

```bash
supervisorctl reread
supervisorctl update ksanai
supervisorctl status
```

Не используйте `supervisorctl restart all`.

Добавьте один `/etc/cron.d/ksan-ai` с полем пользователя `www-data`. Проверьте отсутствие дублирующего Scheduler:

```bash
grep -RniE 'ksan|schedule:run|schedule:work' /etc/cron.d /etc/crontab 2>/dev/null
systemctl enable --now cron
```

## 10. Установка схемы и проверка

```bash
cd /var/www/ksan.ai
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan config:clear
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan ksan:install
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan config:cache
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan ksan:doctor
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan schedule:list
sudo -u www-data env HOME=/var/lib/ksan-ai php8.3 artisan ksan:parser:queue-check 1
```

Используйте фактическую команду установки, показанную `ksan-install.php --help`, если в вашей сборке она отличается. Сначала проверьте админку и одну тестовую площадку, затем включайте остальные workers.

## 11. Новые тайм-ауты v37.4

Для `.onion` хостов Dusk использует отдельные параметры:
- page load: 300 секунд;
- WebDriver command: 90 секунд;
- безопасное повторное чтение DOM/URL: до 180 секунд.

Обычные HTTPS-сайты не получают эти увеличенные лимиты.

Для Cloudflare progress страницы сканер ждёт `Please wait, while we are analyzing your request`, затем — видимый `Verifying… 100%` не более 120 секунд. После появления 100% начинается стандартное ожидание Cloudflare (90 секунд по умолчанию). Если прогресс не завершился, задача останавливается с `CLOUDFLARE_PROGRESS_TIMEOUT`; профиль сохраняется. Автоматические пять перезагрузок challenge не выполняются.
