# KSAN v37 — установка на новый сервер и фоновые синхронизации

Проверено по исходникам этой сборки и официальной документации 30 октября 2026 года. Руководство рассчитано на **чистый VPS с Ubuntu 24.04 LTS amd64, systemd, доступом sudo, одним сервером и локальным диском**. Это выбранная воспроизводимая конфигурация, а не требование купить конкретный хостинг. Для Debian, ARM, контейнеров и серверов с панелью управления пути и пакеты нужно адаптировать.

В архиве находятся исходники KSAN и установщик, **не готовые `vendor`, Laravel и системные пакеты**. `php ksan-install.php` при пустом проекте создаёт Laravel 13, устанавливает Composer-зависимости и регистрирует KSAN. v37 рассчитан на новую базу схемы 14. Существующую базу v36 или старше не подкладывайте: автоматической конвертации нет.

**Это инструкция чистой установки v37. Старый сервер и его копии оставьте отдельно. После установки площадки сканируются заново. Восстановление копии именно v37 описано в разделе 13.**

## 1. Что должно постоянно работать

| Компонент | Назначение | Где исполняется |
|---|---|---|
| Nginx + отдельный PHP-FPM pool | Сайт, админка, ответы Вексы, постановка задач | `www-data` принимает HTTP; PHP исполняется как `ksan` |
| 5 Laravel queue workers | Кнопки проверки аккаунтов и синхронизации | Supervisor, пользователь `ksan` |
| 1 admin worker | Балансы, курсы по кнопке, индексы, проверка ИИ и список моделей | Supervisor, пользователь `ksan` |
| 1 media worker | Асинхронная загрузка изображений с профилем площадки | Supervisor, пользователь `ksan` |
| Laravel Scheduler | Курсы, балансы, ссылки, индексы и обслуживание | cron каждую минуту, пользователь `ksan` |
| Chrome + совместимый ChromeDriver | Сам обход маркетплейсов | Дочерние процессы работников, без окна |

Кнопка в админке **не создаёт процесс ОС**. Она отправляет Laravel-задания в подключение `ksan_parser`, очередь `ksan-parser`. Это разные имена: первое — транспорт/подключение, второе — очередь внутри транспорта. В данной конфигурации транспорт — SQLite через драйвер `database`; Redis не требуется. KSAN создаёт подключение `ksan_parser` из существующего `database`, сохраняя настройки БД, и задаёт безопасный `retry_after`.

Admin worker (`ksan:admin:work`) использует свою очередь в служебной БД и не ждёт многочасовые задания парсера. Резервные копии выполняет отдельная команда `ksan:backups:work`, запускаемая Scheduler каждую минуту.

Media worker использует собственные задания KSAN в служебной БД. Один `queue:work` не заменяет `ksan:media:work`. Scheduler тоже не заменяет этих работников и сам по себе не запускает полный обход всех магазинов каждые десять минут.

Обычный shared hosting без постоянных процессов, Chrome, `proc_open`, cron и доступа к PHP-FPM не соответствует этой схеме. Начальная оценка ресурсов для пяти браузеров — 4 vCPU и 8 ГБ RAM с запасом SSD; это **не измеренный минимум**. Нагрузка зависит от страниц и объёма базы. На небольшом VPS начните с 1–2 работников и следите за памятью. Пять работников здесь — общий пул сервера, а не пять новых процессов на каждую площадку.

## 2. Домены, пути и системные пакеты

Ниже везде замените `ksan.example` на свой реальный домен. A-запись должна указывать на IPv4 VPS. AAAA добавляйте только при действительно работающем IPv6. Откройте TCP 80/443 у провайдера и в локальном firewall. SSH оставьте доступным **на своём фактическом порту**; не включайте незнакомые правила firewall вслепую.

Выбранные пути:

```text
/srv/ksan                         проект; Nginx сюда корнем НЕ направлять
/srv/ksan/public                  единственный document root Nginx
/srv/ksan/database/database.sqlite   основная SQLite Laravel, в том числе jobs
/srv/ksan/storage/app/private/ksan/   каталог, состояние, настройки, профили
/home/ksan                       HOME системного пользователя
/run/php/ksan.sock               сокет выделенного PHP-FPM
```

Команды этого раздела выполняются пользователем с sudo:

```bash
sudo apt update
sudo apt install -y software-properties-common
sudo add-apt-repository -y universe
sudo apt update
sudo apt install -y nginx supervisor cron curl ca-certificates unzip git sqlite3 \
  php8.3-cli php8.3-fpm php8.3-common php8.3-mbstring php8.3-sqlite3 \
  php8.3-curl php8.3-xml php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath \
  fonts-liberation fonts-dejavu-core snapd

php8.3 -v
php8.3 -m
php8.3 -r 'foreach (["pdo_sqlite","mbstring","curl","dom","fileinfo","zip","gd","pcntl","sodium"] as $x) { echo $x, ": ", extension_loaded($x) ? "OK" : "MISSING", PHP_EOL; }'
```

`pcntl` нужен CLI-работникам для обработки сигналов и тайм-аутов; устанавливаемый CLI проверяется командой выше. Нельзя отключать `proc_open`/`proc_close`, а также необходимые функции процессов и сокетов в CLI-конфигурации парсера. PHP-FPM и CLI используют разные `php.ini`; наличие расширения только в FPM недостаточно. Laravel 13 требует PHP не ниже 8.3 [1], пакет PHP 8.3 есть в Ubuntu 24.04 [2].

```bash
sudo adduser --disabled-password --gecos "KSAN service" ksan
sudo install -d -o ksan -g ksan -m 0755 /srv/ksan
sudo install -d -o ksan -g ksan -m 0700 /home/ksan/backups
```

Если пользователь уже создан, `adduser` не повторяйте. Это отдельный непривилегированный пользователь; запускать браузер и Composer от root не нужно.

## 3. Composer и браузер

### Composer с проверкой установщика

Устанавливаем сам Composer в системный путь. Зависимости приложения далее устанавливает **ksan**, не root. Схема проверки SHA-384 соответствует официальной рекомендации [3].

```bash
(
  set -eu
  work="$(mktemp -d)"
  trap 'rm -rf "$work"' EXIT
  cd "$work"
  curl -fsSL https://getcomposer.org/installer -o composer-setup.php
  expected="$(curl -fsSL https://composer.github.io/installer.sig)"
  actual="$(php8.3 -r 'echo hash_file("sha384", "composer-setup.php");')"
  test -n "$expected" && test "$actual" = "$expected"
  php8.3 composer-setup.php --filename=composer
  sudo install -m 0755 composer /usr/local/bin/composer
)
/usr/local/bin/composer --version
```

При ошибке проверки не запускайте скачанный установщик. Все команды ниже используют PHP 8.3. Если на сервере несколько PHP, проверьте `php -v`: Composer и дочерние Artisan должны получать совместимую версию. В приведённой чистой Ubuntu устанавливается только 8.3.

### Chrome для amd64

Для этой инструкции выбран Google Chrome из официального DEB, без snap-wrapper Chromium. Команды относятся к **amd64/x86_64**, не ARM:

```bash
dpkg --print-architecture
curl -fL https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb \
  -o /tmp/ksan-google-chrome.deb
sudo apt install -y /tmp/ksan-google-chrome.deb
rm /tmp/ksan-google-chrome.deb
sudo -u ksan -H /usr/bin/google-chrome-stable --version
```

ChromeDriver подготавливает установщик KSAN по обнаруженной основной версии браузера. Браузер и драйвер должны быть совместимы [4]. После обновления Chrome проверяйте драйвер; при остановленных сканерах обновление драйвера можно выполнить так:

```bash
cd /srv/ksan
major="$(/usr/bin/google-chrome-stable --version | grep -oE '[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+' | head -n1 | cut -d. -f1)"
test -n "$major" && sudo -u ksan -H php8.3 artisan dusk:chrome-driver "$major"
```

Если `KSAN_PARSER_CHROMEDRIVER` задан явно, обслуживайте именно указанный бинарник: автоматическая загрузка в каталог Dusk его не заменит. Не включайте `KSAN_PARSER_NO_SANDBOX=true` как универсальное «лечение». При ошибках sandbox сначала проверьте пользователя, системные ограничения контейнера/AppArmor и совместимость установки Chrome.

## 4. Подготовить приложение — только для новой пустой установки

Загрузите `ksan_laravel_v37.zip`, например в `/tmp/ksan_laravel_v37.zip`. Проверьте SHA-256 по файлу контрольных сумм из того же релиза. Архив разворачивается непосредственно в корень проекта, без дополнительной папки.

```bash
sudo -u ksan -H unzip /tmp/ksan_laravel_v37.zip -d /srv/ksan
cd /srv/ksan
sudo -u ksan -H php8.3 ksan-install.php --prepare-only
```

Установщик подготовит Laravel, зависимости, провайдер и исходный `.env`. Не создавайте второй Laravel поверх этой папки. Не запускайте `dusk:install`: для парсера KSAN он не нужен. Пакет Dusk используется как зависимость браузерного драйвера, его тестовый service provider автоматически не публикуется в production.

Откройте созданный файл:

```bash
sudo -u ksan nano /srv/ksan/.env
```

Внесите значения из `deploy/ksan/production/env.example`, заменив домен и проверив пути. **Не копируйте этот пример поверх `.env` целиком.** Не дублируйте ключи: редактируйте существующую строку. Обязательная основа:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://ksan.example
APP_LOCALE=ru
SESSION_DRIVER=file
SESSION_SECURE_COOKIE=true
CACHE_STORE=file
DB_CONNECTION=sqlite
DB_DATABASE=/srv/ksan/database/database.sqlite
QUEUE_CONNECTION=database
KSAN_DATABASE=/srv/ksan/storage/app/private/ksan/catalog.sqlite
KSAN_STATE_DATABASE=/srv/ksan/storage/app/private/ksan/state.sqlite
KSAN_PARSER_ROOT=/srv/ksan/storage/app/private/ksan/parser
KSAN_PARSER_DATABASE=/srv/ksan/storage/app/private/ksan/parser/parser.sqlite
KSAN_PARSER_QUEUE_CONNECTION=ksan_parser
KSAN_PARSER_QUEUE_RETRY_AFTER=43200
KSAN_PARSER_HEADLESS=true
KSAN_MEDIA_HEADLESS=true
KSAN_PARSER_MEDIA_ASYNC=true
KSAN_PARSER_BROWSERS=5
KSAN_PARSER_CHROME=/usr/bin/google-chrome-stable
KSAN_PARSER_NO_SANDBOX=false
KSAN_ADMIN_HTTPS_ONLY=true
KSAN_CATALOG_PAGE_SIZE=3
```

Начальный пароль root генерируется установщиком и показывается только в терминале. Переменная `KSAN_ADMIN_INITIAL_PASSWORD` больше не используется. Для своего пароля после установки выполните `php8.3 artisan ksan:admin-password`: скрытый ввод дважды, 6–24 символа. Не публикуйте `.env` и вывод установки. Пароль архива — отдельный, 12–128 символов.

CAPTCHA и ожидания:

```dotenv
KSAN_PARSER_CHALLENGE_ATTEMPTS=50
KSAN_PARSER_LOGIN_ATTEMPTS=50
KSAN_PARSER_CHALLENGE_TOTAL_ATTEMPTS=500
KSAN_PARSER_CAPTCHA_PADDING=5
KSAN_PARSER_PAGE_TIMEOUT=18000
KSAN_PARSER_READ_RETRY_TIMEOUT=90
KSAN_PARSER_BROWSER_RESTARTS=3
KSAN_PARSER_RECOVERY_DELAY_MS=2000
```

Новая APP_KEY создаётся установщиком единожды. При восстановлении копии v37 оставьте ключ из этой копии. Нельзя отключать тайм-ауты или защиту повторной обработки ради запуска очереди.

### Сеть: явно выбрать прямое соединение либо прокси

Дефолт проекта — SOCKS5 на `127.0.0.1:9050`. Если такой службы нет, оставленный дефолт приведёт к сетевым ошибкам. Для доступных обычных доменов с **осознанно выбранным прямым Интернетом**:

```dotenv
KSAN_PARSER_PROXY=
KSAN_PARSER_ALLOW_DIRECT=true
KSAN_CAPTCHA_PROXY=
KSAN_CAPTCHA_ALLOW_DIRECT=true
```

Для обязательного прокси укажите действующий адрес и оставьте `ALLOW_DIRECT=false`. Пример схемы: `socks5h://127.0.0.1:9050`. Пустое значение прокси и разрешение прямого соединения должны согласовываться. Доступ к onion требует работающего Tor/SOCKS; в этом руководстве Tor автоматически не устанавливается. Порт прокси не открывайте всему Интернету. Установка Composer/ChromeDriver и работа парсера имеют отдельные настройки прокси.

В существующей админке системные настройки и настройки площадки могут переопределять `.env`. После переноса проверяйте не только файл, но и сохранённые значения, особенно пути, тайм-ауты, ключи и прокси.

### Завершить установку

```bash
cd /srv/ksan
sudo -u ksan -H php8.3 ksan-install.php
sudo -u ksan -H php8.3 artisan ksan:doctor
sudo -u ksan -H php8.3 artisan ksan:parser:queue-check
sudo -u ksan -H php8.3 artisan schedule:list
sudo -u ksan -H php8.3 artisan route:list --path=search
```

Установка создаёт базы, выполняет миграции Laravel, создаёт root и показывает случайный начальный пароль. Сохраните его в менеджере паролей. **Поля и кода активации нет.** `ksan:doctor` проверяет локальные файлы и связи, но не доказывает успешный вход на маркетплейс или доступность API.

Если этап установки упал, исправьте конкретную причину и повторите ту же команду. Если база v37 уже успела появиться, повторный установщик потребует пароль для зашифрованной резервной копии перед изменениями: запускайте его интерактивно. Файл старой схемы отклоняется до изменений. При утрате показанного начального пароля используйте `ksan:admin-password`. Установщик намеренно может оставить maintenance до успешного завершения. Не удаляйте базы для обхода ошибки.

Проверьте таблицу Laravel-очереди:

```bash
sudo -u ksan sqlite3 /srv/ksan/database/database.sqlite '.tables'
```

В стандартном Laravel scaffold миграция jobs уже есть. Если в нестандартном проекте её нет, сначала проверьте `database/migrations`: создавайте `php artisan make:queue-table` **только при отсутствии соответствующей миграции**, затем `php artisan migrate --force` от пользователя ksan. Дублировать миграцию на чистой стандартной установке не нужно.

## 5. Права — один пользователь для данных KSAN

PHP-FPM, CLI, cron, parser worker и media worker должны работать как `ksan`. Приватные базы, профили, cookies и ключи создаются с закрытыми правами. Запуск `artisan` от root создаёт файлы, которые затем может не читать веб-процесс.

Для новой установки:

```bash
sudo chown -R ksan:ksan /srv/ksan
sudo chmod 0755 /srv/ksan
sudo find /srv/ksan/public -type d -exec chmod 0755 {} +
sudo find /srv/ksan/public -type f -exec chmod 0644 {} +
sudo chmod 0600 /srv/ksan/.env
sudo install -d -o ksan -g ksan -m 0700 /srv/ksan/storage/app/private
sudo -u ksan mkdir -p /srv/ksan/storage/logs /srv/ksan/bootstrap/cache
```

Не делайте `chmod -R 777`, не назначайте рекурсивно 0644 всему проекту: ChromeDriver потеряет исполняемый бит. Не переносите приватные изображения, профили или SQLite в `public`. Публичные миниатюры отдаёт контроллер; `storage:link` для приватной папки KSAN не нужен.

## 6. PHP-FPM и Nginx

Готовые файлы находятся в `deploy/ksan/production/`. Это конфигурации для **нового отдельного сервера**, а не фрагменты для слепого подключения поверх панели хостинга.

```bash
sudo install -o root -g root -m 0644 /srv/ksan/deploy/ksan/production/php-fpm.conf \
  /etc/php/8.3/fpm/pool.d/ksan.conf
sudo php-fpm8.3 -t
sudo systemctl enable --now php8.3-fpm
sudo systemctl reload php8.3-fpm
```

В pool заданы `user=ksan`, `group=ksan`, сокет `/run/php/ksan.sock`, доступный Nginx через `www-data`. Стандартный pool `[www]` может оставаться, но Nginx KSAN должен использовать именно `ksan.sock`. Конкурентность `pm.max_children=8` — начальная настройка, не результат нагрузочного теста. Каждый долгий ответ ИИ занимает PHP-FPM-процесс; учитывайте RAM при увеличении числа процессов.

```bash
sudo install -o root -g root -m 0644 /srv/ksan/deploy/ksan/production/nginx.conf \
  /etc/nginx/sites-available/ksan
sudo nano /etc/nginx/sites-available/ksan
```

Замените `server_name ksan.example;` на свой домен. После проверки:

```bash
sudo ln -s /etc/nginx/sites-available/ksan /etc/nginx/sites-enabled/ksan
sudo nginx -t
sudo systemctl enable --now nginx
sudo systemctl reload nginx
```

Если ссылка уже существует, не создавайте её повторно. На чистом сервере можно убрать только ссылку дефолтного сайта `/etc/nginx/sites-enabled/default`; чужие vhost не трогайте.

Ключевые свойства файла: root только `/srv/ksan/public`; выполняется только `index.php`; прочие PHP-адреса и dotfiles закрыты; SSE `/search/message` без буферизации и FastCGI-кеша; ожидание 720 секунд. PHP-FPM имеет согласованные 690/720 секунд. Это время HTTP-ответа Вексы, **не** длительность браузерной синхронизации. Последняя выполняется вне веб-запроса. Правильный document root следует документации Laravel [1], значение FastCGI-настроек — документации Nginx [5].

Если `KSAN_PREFIX` изменён с `search`, обновите специальный location `/search/message` соответственно. Общий `index.php` в примере также отключает буферизацию, но точный маршрут должен соответствовать проекту. При CDN не кешируйте диалог, админку и персональные ответы; тайм-ауты CDN могут быть меньше тайм-аутов Nginx.

## 7. HTTPS и первый вход

До HTTPS не вводите административные пароли. `SESSION_SECURE_COOKIE=true` и `KSAN_ADMIN_HTTPS_ONLY=true` оставьте включёнными.

По инструкции Certbot [6] для чистой установки:

```bash
sudo snap install --classic certbot
sudo ln -s /snap/bin/certbot /usr/local/bin/certbot
sudo certbot --nginx -d ВАШ_ДОМЕН --redirect
sudo nginx -t
sudo certbot renew --dry-run
```

Здесь `ВАШ_ДОМЕН` — обязательная замена, например тот же домен из `server_name`. Если уже стоит Certbot из apt или symlink существует, не смешивайте установки: выберите один поддерживаемый способ. Certbot предложит email и условия; укажите действующий email. Автоматическое продление выполняет установленный timer/cron Certbot. Не ставьте второй дублирующий cron.

После сертификата проверьте `APP_URL=https://...` и выполните от ksan `php8.3 artisan config:clear`, затем `php8.3 artisan config:cache`. Перезагрузите PHP-FPM.

Админка по умолчанию: `https://ВАШ_ДОМЕН/contorlPanel/login` — написание **contorlPanel** в проекте именно такое. Войдите как `root` с паролем установки. Кода активации нет. Рекомендуется включить 2FA root, но это необязательно. Каждый сотрудник после первого входа обязан сменить начальный пароль и завершить настройку TOTP с сохранением резервных кодов; до этого рабочие разделы закрыты.

```bash
# Новый пароль root, 6–24 символа; ввод скрыт и не попадает в историю shell
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:admin-password
# Отдельно сбросить 2FA root, только при необходимости
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:admin-2fa-reset root --confirm
# Сброс сотрудника: при следующем входе он обязан настроить 2FA заново
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:admin-2fa-reset operator --confirm
```

Смена пароля не выключает 2FA, а сброс 2FA не меняет пароль. Доступ к CLI равнозначен административному доступу к серверу: защищайте SSH и не запускайте эти команды по чужой инструкции.

Проверка отсутствия утечек:

```bash
curl -I https://ВАШ_ДОМЕН/
curl -I https://ВАШ_ДОМЕН/.env
curl -I https://ВАШ_ДОМЕН/database/database.sqlite
curl -I https://ВАШ_ДОМЕН/storage/app/private/ksan/state.sqlite
```

Первый адрес должен открыть сайт. Остальные не должны выдавать содержимое файла: допустимы 403/404. Любая выдача файла — причина немедленно закрыть сайт и исправить root/locations. Не выводите содержание секретов в терминал через curl.

## 8. Настроить маркетплейс до запуска фоновой очереди

В админке добавьте площадку, её разрешённые адреса и модуль `bumerang`. Включите «Использовать для парсера» у соответствующего домена. Домен указывается без пути, а `/login`, `/stores/{id}` и остальные пути — в настройках адаптера. Добавьте аккаунты, включите необходимые; проверьте прокси и CSS-селекторы.

Для CAPTCHA задайте секрет RuCaptcha в системных настройках либо `KSAN_RUCAPTCHA_KEY` и привязки CAPTCHA в настройках площадки. Проверки могут создавать платные задачи. Лимит 50 — верхняя граница попыток, не команда обязательно потратить 50 решений.

Публикация не нужна: **pending и hidden площадки/магазины синхронизируются в v37**, но не становятся автоматически публичными. Явно отключённый парсер, выключенный аккаунт, скрытый/отключённый адрес и ручная блокировка редактирования остаются ограничениями. Нельзя путать скрытую площадку с адресом, который оператор запретил использовать.

До включения Supervisor проверьте одну площадку последовательно:

```bash
cd /srv/ksan
sudo -u ksan -H php8.3 artisan ksan:parser:queue-check 1
sudo -u ksan -H php8.3 artisan ksan:parser:sync 1 --accounts --inline --headless --log
sudo -u ksan -H php8.3 artisan ksan:parser:sync 1 --cities --inline --headless --log
```

`1` заменяется реальным ID. `--inline` выполняет один процесс в терминале и не требует Laravel worker. Не используйте тот же профиль одновременно в ручном Chrome или другом процессе. Если после прерванного inline остался активный запуск, используйте «Продолжить»/`--resume` либо штатно остановите его в карточке; не запускайте иной режим поверх него.

На VPS без графического сеанса выбирайте `--headless`. Для `--headed` нужны реально настроенные DISPLAY/VNC/X11 и права того же пользователя; окно само по SSH не появится. Базовая фоновая конфигурация графического стола не требует.

## 9. Supervisor: парсеры, изображения и короткие операции

Проверьте в `.env` **оба** значения:

```dotenv
KSAN_PARSER_QUEUE_CONNECTION=ksan_parser
KSAN_PARSER_QUEUE_RETRY_AFTER=43200
```

Именно `ksan_parser` указан в готовом Supervisor-файле. Если сохраняете собственное подключение `database`, замените имя и в команде worker. Одного изменения `.env` без перезапуска долгоживущих работников недостаточно [7].

```bash
sudo install -o root -g root -m 0644 /srv/ksan/deploy/ksan/production/supervisor.conf \
  /etc/supervisor/conf.d/ksan.conf
sudo systemctl enable --now supervisor
sudo supervisorctl reread
sudo supervisorctl update
sudo supervisorctl status
```

Ожидается пять `ksan-parser_00`…`ksan-parser_04`, один `ksan-media` и один `ksan-admin` в состоянии `RUNNING`. `autostart=true` и `autorestart=true` включены. `RUNNING` подтверждает жизнь PHP-процесса, **не** вход на маркетплейс. Один процесс при пустой очереди почти ничего не делает; браузер создаётся под задачу.

Особенности готового файла:

```text
queue:work ksan_parser --queue=ksan-parser --sleep=1 --tries=1 --timeout=41400
numprocs=5
stopwaitsecs=43800
user=ksan
HOME=/home/ksan
```

`retry_after=43200` должен быть больше времени выполнения job и worker timeout. Стандартный расчёт v37 даёт job timeout 39120 секунд; `queue-check 1` показывает **фактический** расчёт с переопределениями площадки. Если он больше — согласованно увеличьте параметры. Значение `--tries=1` не отменяет внутреннюю политику job и ограничения CAPTCHA/восстановлений. Нулевой tries на job допускает ожидание свободного профиля в установленном кодом окне; не означает бесконечный платный retry CAPTCHA.

Пять профилей требуют пяти свободных включённых аккаунтов данной площадки. При двух аккаунтах будут работать не более двух параллельных браузеров площадки. Media worker тоже использует доступные профили и может ждать их освобождения. Не заводите одинаковый профиль под разными процессами и не снимайте файловые блокировки вручную.

Журналы:

```bash
sudo tail -f /srv/ksan/storage/logs/parser-00.log
sudo tail -f /srv/ksan/storage/logs/media-worker.log
sudo tail -f /srv/ksan/storage/logs/admin-worker.log
sudo supervisorctl tail ksan-parser:ksan-parser_00
```

В нашем файле stderr перенаправлен в stdout. Полный подробный журнал парсера хранится также в его запусках, а не обязательно в консольном выводе `queue:work`.

Всем worker назначены отдельные log-файлы с ротацией: несколько процессов не вращают один и тот же файл. `stopasgroup=false` даёт PHP обработать SIGTERM и закрыть свой Chrome; `killasgroup=true` применяется при принудительном завершении после `stopwaitsecs`. Значение `user` в Supervisor само по себе не меняет HOME, поэтому он указан явно [8].

## 10. Scheduler, курсы и обслуживание

```bash
sudo install -o root -g root -m 0644 /srv/ksan/deploy/ksan/production/cron /etc/cron.d/ksan
sudo install -o root -g root -m 0644 /srv/ksan/deploy/ksan/production/logrotate /etc/logrotate.d/ksan
sudo systemctl enable --now cron
cd /srv/ksan
sudo -u ksan -H php8.3 artisan schedule:list
sudo -u ksan -H php8.3 artisan schedule:run
sudo -u ksan -H php8.3 artisan ksan:rates:refresh --force
sudo -u ksan -H php8.3 artisan ksan:rates:status
```

В `/etc/cron.d/ksan` есть поле пользователя `ksan`. **Не вставляйте этот файл без изменений в `crontab -e` пользователя:** там поля пользователя нет. Не запускайте параллельно второй `schedule:work` или ещё один cron с той же задачей. Laravel рекомендует вызов `schedule:run` каждую минуту [9].

KSAN уже регистрирует курсы раз в 10 минут, балансы раз в 30 минут, проверки ссылок и очереди резервных копий, инкрементальный индекс и ежедневное обслуживание. Расписание смотрите в `schedule:list`. Успешный запуск Scheduler ещё не означает, что внешний API или прокси ответил успешно — проверяйте результат конкретной команды.

Курсы должны читаться из `state_database`. CLI и веб обязаны использовать одинаковую `KSAN_STATE_DATABASE`, APP_KEY и системные настройки. Если обновление есть в терминале, но Векса не видит курс, сравните пользователя, путь, config cache и права, а не запускайте платные ИИ-запросы для курса.

Полный обход магазинов **не включён автоматически по времени**, чтобы установка не начинала непредвиденные платные CAPTCHA-задачи. Кнопки работают в фоне после раздела 9. Команда разового массового запуска:

```bash
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:parser:sync-all --mode=full --workers=5
```

Она ставит все **включённые и настроенные** площадки независимо от публикации. Повторный запуск с тем же активным режимом не создаёт дубликат; другой активный режим не прерывается автоматически. Ошибки отдельных площадок перечисляются, остальные продолжают постановку; ненулевой exit code сообщает о частичном неуспехе. При необходимости расписание именно этой команды добавляется оператором отдельно после успешного пробного обхода и оценки расходов.

## 11. Команды для работы

Все Artisan-команды выполняйте из `/srv/ksan` от `ksan`. Для удобства откройте оболочку `sudo -u ksan -H bash`, затем `cd /srv/ksan`.

```bash
# Всё: справочники, доставка, магазины, описания, товары и наличие
php8.3 artisan ksan:parser:sync 1 --workers=5

# Отдельные этапы в фоне
php8.3 artisan ksan:parser:sync 1 --accounts --workers=5
php8.3 artisan ksan:parser:sync 1 --cities --workers=5
php8.3 artisan ksan:parser:sync 1 --categories --workers=5
php8.3 artisan ksan:parser:sync 1 --districts --workers=5
php8.3 artisan ksan:parser:sync 1 --delivery --workers=5
php8.3 artisan ksan:parser:sync 1 --sellers --workers=5
php8.3 artisan ksan:parser:sync 1 --descriptions --workers=5
php8.3 artisan ksan:parser:sync 1 --products --workers=5
# Один магазин: 376 — внешний ID магазина, не ID профиля продавца KSAN
php8.3 artisan ksan:parser:sync 1 --products --store=376 --workers=5

# Продолжить текущую незавершённую синхронизацию
php8.3 artisan ksan:parser:sync 1 --resume --workers=5

# Все настроенные площадки, включая «на проверке»
php8.3 artisan ksan:parser:sync-all --mode=full --workers=5
php8.3 artisan ksan:parser:sync-all --mode=descriptions --workers=5

# Диагностика непосредственно в терминале
php8.3 artisan ksan:parser:sync 1 --accounts --inline --headless --log
php8.3 artisan ksan:parser:sync 1 --descriptions --inline --headless --json
# Только при наличии графического сеанса того же пользователя
php8.3 artisan ksan:parser:sync 1 --cities --inline --headed --log

# Состояние приложения
php8.3 artisan ksan:parser:queue-check 1
php8.3 artisan queue:failed
php8.3 artisan ksan:doctor
php8.3 artisan ksan:rates:status
```

Разные этапы для одной площадки не запускаются одновременно независимыми активными синхронизациями. Выполняйте последовательно или используйте полный режим. `--categories` собирает категории/подкатегории; товары и цены обрабатывает `--products`. Перед первым товарным обходом должны быть актуальны категории, города, районы и типы доставки. Полный режим соблюдает зависимости, поэтому для нового маркетплейса начинайте с него. География берётся из справочников самого источника, без объединения городов KSAN. Полный режим не добавляет ещё не реализованные поля источника. Недоступная страница не превращается в команду удалить прежние данные.

`queue:retry all` не используйте вслепую: сначала устраните причину, проверьте активный запуск и используйте «Продолжить», чтобы не получить конкурирующие старые задания. Успешная команда постановки не доказывает, что все страницы уже отсканированы.

## 12. Проверка после установки

Откройте главную, отправьте «Покажи каталог». При наличии более трёх доступных записей должен быть следующий блок по «Показать ещё», без повторов. При полном исчерпании кнопка исчезает. На пустом/неопубликованном каталоге нельзя ожидать публичных карточек.

Выполните один запрос курса, проверьте источник и время. Отправьте два сообщения: подписи под именем Вексы различаются, статус остаётся только в шапке; после обновления страницы подписи старых ответов остаются прежними.

В админке нажмите «Проверить авторизацию», дождитесь результата по всем включённым аккаунтам. Затем выполните один небольшой этап. Проверьте состояние запуска и изменившиеся данные, а не только сообщение об отправке в очередь. Для pending площадки записи должны обновиться в админке, **не открыться посетителям автоматически**. Проверьте media worker и наличие локальных изображений.

После перезагрузки VPS повторите `systemctl status nginx php8.3-fpm supervisor cron`, `supervisorctl status`, `queue-check`, `schedule:list`. Сделайте пробное восстановление резервной копии на изолированной установке. Только после этих действий можно считать развёртывание подтверждённым на вашем сервере.

## 13. Зашифрованные резервные копии и восстановление v37

### Создание в фоне

В админке: «Сбор и обслуживание → Резервные копии». Задайте пароль архива **12–128 символов**, повторите его и подтвердите чувствительное действие своим паролем/2FA. HTTP-запрос только ставит работу в очередь; можно уйти со страницы. Статусы: ожидание, создание, готово или ошибка. В терминале:

```bash
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:backup
```

Пароль вводится скрыто, не аргументом shell и не в `.env`. Scheduler запускает `ksan:backups:work` каждую минуту. Для разового ручного исполнения очереди:

```bash
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:backups:work
```

`ksan:backup --wait` — явное исключение: создание в текущем терминале. Кнопка админки так не работает. Сохраняйте пароль отдельно от архива. Восстановить потерянный пароль нельзя.

Файл имеет расширение **`.ksan`**, не ZIP. Это потоковый шифрованный контейнер: Argon2id для ключа, XChaCha20-Poly1305 secretstream для содержимого [10]. Обычный архиватор его не откроет. Без шифрования копия не публикуется; финальная проверка отвергает неправильный пароль, подмену, обрыв и добавленные байты.

В очереди пароль кратковременно хранится зашифрованным ключом приложения в приватном файле `.secret`, удаляемом после выполнения или ошибки. На стадии сборки создаются **временные незашифрованные файлы** с правами 0600/0700 внутри приватного каталога; после завершения они удаляются. Шифрование финального архива не защищает от root-доступа к работающему серверу или чтения его памяти. Для защиты временных данных используйте шифрование диска и защищённый системный доступ.

Копия содержит файлы проекта, `.env`, согласованные SQLite-снимки и зарегистрированные внешние каталоги. Сессии, кеши, сами бекапы, служебные browser-lock/cache и VCS не архивируются. Внешние сервисы, конфигурация `/etc/nginx`, Supervisor, сертификаты и весь VPS целиком не входят: храните их отдельно. Для настроенного MySQL/PostgreSQL нужен соответствующий доступный dump-клиент; рекомендуемая здесь SQLite не требует его.

Каждая SQLite копируется штатным снимком, но **весь проект и несколько баз не являются одной общей атомарной транзакцией**. Для аварийной копии перед переносом остановите писателей и браузеры, отключите только KSAN cron, включите maintenance; затем `ksan:backup --wait`. `artisan down` сам по себе не останавливает работников. Не копируйте работающий профиль Chrome и не удаляйте WAL вручную.

### Проверочное извлечение без перезаписи сайта

```bash
# Выполняется в подготовленной установке v37 с Composer-зависимостями
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:backups:extract \
  /home/ksan/backups/project.ksan /home/ksan/restore-check
```

Целевой каталог должен быть **новым, абсолютным и приватным**. Команда запросит пароль. Исходный APP_KEY не нужен для расшифровки самого контейнера. Однако для работы восстановленных секретов приложения, паролей парсеров и настроек нужен **APP_KEY из архивного `.env`**.

Изучите манифест и `project/`, `external/` внутри извлечённого каталога. Извлечение не запускает файлы архива и не подменяет текущую установку. Восстановление выполняйте только из доверенной копии: PHP-код внутри чужого бекапа после ручного запуска — исполняемый код.

Для реального восстановления остановите службы сайта, сохраните текущую копию, верните `project/` в корень проекта, а внешние ресурсы — по манифесту. Проверьте пути `.env`, владельца `ksan`, исполняемый бит ChromeDriver, доступность локальных изображений и соответствие схемы 14. Удалите только перенесённый сгенерированный `bootstrap/cache/config.php`, выполните `config:clear`, `ksan:doctor`, `ksan:parser:queue-check`, затем восстановите конфигурацию служб и запустите их. Не выполняйте `key:generate` поверх восстановленного `.env`.

**Базы и архивы v36 и старше не конвертируются этой сборкой.** Для перехода на v37 используйте новую установку и повторное сканирование, как предусмотрено вашим планом.

## 14. Эксплуатация и следующие изменения

Не накладывайте непроверенную будущую версию автоматически. Сначала изучите её требования к схеме. Для обслуживания именно v37 служит `ksan:upgrade`; если данные уже есть, он требует интерактивный пароль полного зашифрованного бекапа перед изменениями. Все писатели должны быть штатно остановлены. Старую схему эта команда не преобразует.

`queue:restart` — сигнал завершить текущее задание и выйти, а не синхронная гарантия остановки [7]. Supervisor запускает новые процессы. Изменение кода требует перезапуска parser/media/admin workers; изменение `.env` — очистки/пересборки config cache и нового запуска этих процессов. После изменения Supervisor используйте `reread`, `update`, `status`. PHP-FPM перезагрузите для обновления opcache.

Храните копии вне веб-каталога, переносите их на другой носитель и регулярно проверяйте извлечение. Следите за свободным местом: временная сборка и шифрованный результат могут существовать одновременно. Логи Supervisor и Scheduler ротируются конфигурациями из архива; история снимков наличия остаётся в базе намеренно для будущей статистики. Не обещается автоматическая очистка всей исторической статистики.

## 15. Частые проблемы

| Симптом | Что проверять |
|---|---|
| Баланс/проверка ИИ стоит в ожидании | `ksan-admin` в Supervisor или ежеминутный Scheduler; раздел «Фоновые проверки». |
| Бекап не готов | Scheduler, `ksan:backups:work`, свободное место, Sodium, сообщение задачи. |
| Кнопка пишет «отправлено», ничего не происходит | Все 5 процессов `RUNNING`; совпадают `ksan_parser` и `ksan-parser`; есть таблица jobs; worker читает тот же проект/.env. |
| `QUEUE_RETRY_AFTER` | `queue-check ID`, сохранённые тайм-ауты админки, реальное подключение, config cache, перезапуск старых workers. Не удалять защиту. |
| `NO_ACCOUNTS`, `PROFILE_BUSY` | Включённые аккаунты нужной площадки; занятые профили; нет ручного браузера и старого сервера с этими аккаунтами. |
| `NO_AVAILABLE_DOMAIN`, ошибка прокси | Разрешённый parser-домен, его здоровье, реальный proxy service; не оставлен ли несуществующий 9050. |
| `AUTH_UNCONFIRMED` | Текущий DOM, признаки авторизованной страницы, пути/селекторы; сетевой сбой и неизвестная страница не равны успешному входу. |
| Нет картинок после сканирования | Отдельный media worker, свободный профиль, права локальных файлов и GD; `queue:work` сам изображения не обслуживает. |
| FPM 502 | `/run/php/ksan.sock`, pool `[ksan]`, права сокета `www-data`, `php-fpm8.3 -t`, error log Nginx. |
| 419 / разлогинивание | HTTPS, APP_URL, сохранённая APP_KEY, file sessions и права; не используйте HTTP с secure cookie. |
| CLI видит курсы, веб — нет | Одинаковые state database, пользователь/права, новый config cache и сохранённые admin overrides. |
| «На проверке» не видна в поиске | Это нормально: синхронизация не публикует. Публикация остаётся отдельным действием. |
| Chrome падает | RAM/OOM (`journalctl -k`), совместимость драйвера, sandbox, права профиля, ограничения хостинга. Не увеличивать число процессов вслепую. |
| Векса отдаёт ответ целиком с большой задержкой | SSE без FastCGI/CDN buffering; лимиты reverse proxy; наличие свободных PHP-FPM children. |
| `database is locked` | Все процессы на одном локальном диске, нет NFS, долгих ручных транзакций и дублирующих работников; изучить журнал, а не удалять WAL. |

Полезная диагностика (секреты перед передачей замаскировать):

```bash
sudo supervisorctl status
sudo systemctl status nginx php8.3-fpm supervisor cron --no-pager
sudo journalctl -u php8.3-fpm -u nginx -n 80 --no-pager
sudo tail -n 100 /var/log/nginx/ksan-error.log
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:parser:queue-check 1 --json
sudo -u ksan -H php8.3 /srv/ksan/artisan queue:failed
sudo -u ksan -H php8.3 /srv/ksan/artisan ksan:rates:status
```

## 16. Границы проверки и первичные источники

Конфигурации разработаны для указанной односерверной схемы. В среде подготовки архива проверен синтаксис Nginx и локальные тесты кода; чистая установка Ubuntu, systemd, PHP-FPM, Composer с сетью, реальные очереди Laravel, сертификат и вход на живую площадку здесь не выполнялись. Поэтому системные `-t`, локальные диагностические команды и пробная синхронизация на новом сервере обязательны.

[1] Laravel 13: deployment, PHP >=8.3, public root, права, кеш и долгоживущие процессы: https://laravel.com/framework/docs/13.x/deployment

[2] Ubuntu 24.04 / PHP 8.3 FPM: https://packages.ubuntu.com/noble/any/php8.3-fpm

[3] Composer: проверяемая установка: https://getcomposer.org/doc/faqs/how-to-install-composer-programmatically.md

[4] ChromeDriver: подбор совместимой версии: https://developer.chrome.com/docs/chromedriver/downloads/version-selection

[5] Nginx FastCGI: https://nginx.org/en/docs/http/ngx_http_fastcgi_module.html

[6] Certbot Nginx / snap: https://certbot.eff.org/instructions?os=snap&ws=nginx

[7] Laravel queues: https://laravel.com/framework/docs/13.x/queues

[8] Supervisor, `user`, HOME, numprocs, сигналы и логирование: https://supervisord.org/configuration.html

[9] Laravel Scheduler: https://laravel.com/framework/docs/13.x/scheduling

[10] PHP Sodium / secretstream и Argon2id: https://www.php.net/manual/en/ref.sodium.php ; https://www.php.net/manual/en/function.sodium-crypto-pwhash.php
