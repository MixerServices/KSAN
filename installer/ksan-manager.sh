#!/usr/bin/env bash
set -Eeuo pipefail
umask 077

# Never allow systemd tools to spawn an interactive pager inside installer pipelines.
export SYSTEMD_PAGER=cat
export SYSTEMD_PAGERSECURE=1
export SYSTEMD_COLORS=0
export PAGER=cat

VERSION="1.5.41"
APP_VERSION="37.4.7"
APP_DIR="${KSAN_APP_DIR:-/var/www/ksan.ai}"
APP_USER="www-data"
APP_GROUP="www-data"
HOME_DIR="/var/lib/ksan-ai"
STATE_DIR="/var/lib/ksan-manager"
ETC_DIR="/etc/ksan-ai"
LOG_DIR="/var/log/ksan-ai"
NGINX_SITE="/etc/nginx/sites-available/ksan-ai.conf"
NGINX_LINK="/etc/nginx/sites-enabled/ksan-ai.conf"
FPM_SERVICE="ksan-ai-php-fpm"
FPM_SOCKET="/run/ksan-ai/php-fpm.sock"
FPM_REUSE_EXISTING=false
PHP_VERSION="${KSAN_PHP_VERSION:-}"
PHP_BIN=""
PHP_FPM_BIN=""
PHP_REAL_BIN=""
PHP_CLI_INI=""
PHP_CLI_SCAN_DIR=""
FPM_CONFIG=""
FPM_INI=""
OS_ID=""
OS_CODENAME=""
BROWSER_HEADLESS="true"
BROWSER_DISPLAY=""
BROWSER_XAUTHORITY=""
BROWSER_WORKER_XAUTHORITY=""
BROWSER_WAYLAND=""
DESKTOP_USER=""
APP_SCHEME="https"
HOST_MODE="public"
SUPERVISOR_FILE="/etc/supervisor/conf.d/ksan-ai.conf"
CRON_FILE="/etc/cron.d/ksan-ai"
TOR_INSTANCE="ksan"
TOR_PORT_FIRST=9050
TOR_PORT_LAST=9060
TOR_DEFAULT_WAS_ACTIVE=false
TOR_MODE="install" # install|reuse
TOR_SKIP_PORT_TESTS=false
KSAN_ONION_DOMAIN=""
KSAN_HS_DIR=""
KSAN_TOR_CONFIG=""
KSAN_TOR_SERVICE=""
KSAN_TOR_USER=""
if [[ -r "$STATE_DIR/install.json" ]] && command -v python3 >/dev/null 2>&1; then
  _state="$(python3 - "$STATE_DIR/install.json" <<'PYJSON' 2>/dev/null || true
import json,sys
try:
 d=json.load(open(sys.argv[1]))
 print("\t".join((str(d.get(k,"")).lower() if k=="fpm_reused" else str(d.get(k,""))) for k in ("app_dir","php_version","fpm_service","fpm_socket","fpm_reused")))
except Exception: pass
PYJSON
)"
  IFS=$'\t' read -r _stored_dir _stored_php _stored_fpm _stored_socket _stored_reuse <<< "$_state"
  if [[ "$_stored_dir" == /var/www/* && "$_stored_dir" != *"/../"* && "$_stored_dir" != *"/.." ]]; then APP_DIR="$_stored_dir"; fi
  if [[ -z "$PHP_VERSION" && "$_stored_php" =~ ^8\.[3-9]$ ]]; then PHP_VERSION="$_stored_php"; fi
  if [[ "$_stored_fpm" =~ ^[A-Za-z0-9_.@-]+$ ]]; then FPM_SERVICE="$_stored_fpm"; fi
  if [[ "$_stored_socket" == /run/* ]]; then FPM_SOCKET="$_stored_socket"; fi
  [[ "$_stored_reuse" == true ]] && FPM_REUSE_EXISTING=true
  unset _state _stored_dir _stored_php _stored_fpm _stored_socket _stored_reuse
fi
if [[ -z "$PHP_VERSION" ]] && command -v php >/dev/null 2>&1; then
  _v="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
  [[ "$_v" =~ ^8\.[3-9]$ ]] && PHP_VERSION="$_v"
  unset _v
fi
if [[ -z "$PHP_VERSION" ]]; then
  for _v in 8.6 8.5 8.4 8.3; do
    if [[ -x "/usr/bin/php$_v" ]]; then PHP_VERSION="$_v"; break; fi
  done
fi
if [[ -n "$PHP_VERSION" ]]; then PHP_BIN="/usr/bin/php$PHP_VERSION"; PHP_FPM_BIN="/usr/sbin/php-fpm$PHP_VERSION"; fi
# Reuse KSAN's private CLI profile for later manager commands as well.
if [[ -x "$ETC_DIR/php-cli" ]]; then PHP_BIN="$ETC_DIR/php-cli"; fi
COMPOSER_PHAR="/opt/ksan-manager/composer.phar"
SELF="$(readlink -f "$0")"
CRON_PAUSED=0
RUNTIME_UPDATE_IN_PROGRESS=0
cleanup(){
  local rc=$?
  trap - EXIT
  if (( rc != 0 )) && [[ "$RUNTIME_UPDATE_IN_PROGRESS" == 1 ]]; then
    say "Обновление прервано с кодом $rc. Пытаюсь безопасно восстановить приложение и Cron."
    if [[ -x "$APP_DIR/artisan" && -r "$APP_DIR/vendor/autoload.php" ]] && runuser -u "$APP_USER" -- env HOME="$HOME_DIR" PHPRC="${PHP_CLI_INI:-}" PHP_INI_SCAN_DIR="${PHP_CLI_SCAN_DIR:-}" "$PHP_BIN" "$APP_DIR/artisan" up >/dev/null 2>&1; then
      if [[ ! -f "$CRON_FILE" && -f "$STATE_DIR/cron-paused" ]]; then
        install -o root -g root -m 0644 "$STATE_DIR/cron-paused" "$CRON_FILE"
      elif [[ ! -f "$CRON_FILE" && -n "${PHP_REAL_BIN:-}" && -n "${PHP_CLI_INI:-}" ]]; then
        cat > "$CRON_FILE" <<EOFCRONRECOVER
# KSAN-MANAGER managed file (recovered after interrupted update)
SHELL=/bin/bash
PATH=/usr/local/bin:/usr/bin:/bin
HOME=$HOME_DIR
PHPRC=$PHP_CLI_INI
PHP_INI_SCAN_DIR=$PHP_CLI_SCAN_DIR
KSAN_PHP_CLI_BINARY=$PHP_REAL_BIN
KSAN_PHP_CLI_INI=$PHP_CLI_INI
KSAN_PHP_CLI_SCAN_DIR=$PHP_CLI_SCAN_DIR
* * * * * www-data cd "$APP_DIR" && "$PHP_REAL_BIN" -c "$PHP_CLI_INI" artisan schedule:run >> "$LOG_DIR/scheduler.log" 2>&1
EOFCRONRECOVER
        chown root:root "$CRON_FILE"; chmod 0644 "$CRON_FILE"
      fi
      rm -f "$STATE_DIR/cron-paused"
      systemctl start cron >/dev/null 2>&1 || true
      systemctl start supervisor >/dev/null 2>&1 || true
      supervisorctl reread >/dev/null 2>&1 || true
      supervisorctl update >/dev/null 2>&1 || true
      supervisorctl start 'ksanai:*' >/dev/null 2>&1 || true
      recovery_deadline=$((SECONDS+60))
      recovery_running=0
      while (( SECONDS < recovery_deadline )); do
        recovery_status="$(supervisorctl status 'ksanai:*' 2>&1 || true)"
        recovery_running="$(grep -Ec '^ksanai:.*[[:space:]]+RUNNING([[:space:]]|$)' <<< "$recovery_status" || true)"
        (( recovery_running >= 4 )) && break
        sleep 3
      done
      if (( recovery_running >= 4 )); then
        say "Приложение выведено из maintenance; Cron восстановлен, все $recovery_running процесса Supervisor подтверждены RUNNING."
      else
        say "Приложение выведено из maintenance; Cron восстановлен, но RUNNING только $recovery_running процессов. Требуется диагностика /var/log/supervisor/supervisord.log."
      fi
    else
      say "Автоматическое восстановление не подтверждено. Cron оставлен на паузе, чтобы не запускать повреждённое приложение. Требуется диагностика."
    fi
  fi
  exit "$rc"
}
trap cleanup EXIT

say(){ printf '\n[KSAN] %s\n' "$*"; }
die(){ printf '\n[KSAN ERROR] %s\n' "$*" >&2; exit 1; }
need_root(){ [[ ${EUID:-$(id -u)} -eq 0 ]] || die "Запустите через sudo: sudo ksan-manager $*"; }
confirm(){ local q="$1" a; read -r -p "$q [y/N]: " a; [[ "$a" == y || "$a" == Y || "$a" == yes || "$a" == YES ]]; }
app(){ runuser -u "$APP_USER" -- env HOME="$HOME_DIR" USER="$APP_USER" LOGNAME="$APP_USER" PATH="/usr/local/bin:/usr/bin:/bin" bash -c 'cd "$1" && shift && exec "$@"' _ "$APP_DIR" "$@"; }
php_app(){ [[ -x "$PHP_BIN" ]] || die "PHP CLI $PHP_VERSION не найден"; app "$PHP_BIN" "$@"; }

# Build private CLI/FPM ini scan directories for KSAN. The host PHP configuration
# remains untouched; incompatible optional extensions (notably psr.so) are omitted.
prepare_php_isolation(){
  local base="/etc/php/$PHP_VERSION" cli_dir="$ETC_DIR/php/cli" fpm_dir="$ETC_DIR/php/fpm" real_php="$PHP_BIN" ini
  [[ ! -L "$ETC_DIR" && ! -L "$ETC_DIR/php" && ! -L "$cli_dir" && ! -L "$cli_dir/conf.d" && ! -L "$fpm_dir" && ! -L "$fpm_dir/conf.d" && ! -L "$ETC_DIR/php-cli" ]] || die "Путь конфигурации KSAN содержит символическую ссылку; автоматическое изменение запрещено."
  [[ -f "$base/cli/php.ini" && -f "$base/fpm/php.ini" ]] || die "Не найдены php.ini CLI/FPM для PHP $PHP_VERSION"
  # umask 077 protects newly-created files, but executable/config directories
  # must remain traversable by the unprivileged application account.
  install -d -o root -g root -m 0755 "$ETC_DIR" "$ETC_DIR/php" "$cli_dir" "$cli_dir/conf.d" "$fpm_dir" "$fpm_dir/conf.d"
  chown root:root "$ETC_DIR" "$ETC_DIR/php" "$cli_dir" "$cli_dir/conf.d" "$fpm_dir" "$fpm_dir/conf.d"
  chmod 0755 "$ETC_DIR" "$ETC_DIR/php" "$cli_dir" "$cli_dir/conf.d" "$fpm_dir" "$fpm_dir/conf.d"
  install -o root -g root -m 0644 "$base/cli/php.ini" "$cli_dir/php.ini"
  install -o root -g root -m 0644 "$base/fpm/php.ini" "$fpm_dir/php.ini"
  sed -i -E '/^[[:space:]]*extension[[:space:]]*=[[:space:]]*.*psr([.]so)?([[:space:]]|$)/Id' "$cli_dir/php.ini" "$fpm_dir/php.ini"
  cp -a "$base/cli/conf.d/." "$cli_dir/conf.d/"
  cp -a "$base/fpm/conf.d/." "$fpm_dir/conf.d/"
  # Enable required modules only in KSAN's private scan directories.
  local module
  for module in pdo_sqlite sqlite3 mbstring curl dom fileinfo zip gd pcntl sodium openssl intl bcmath opcache; do
    if [[ -s "$base/mods-available/$module.ini" ]]; then
      if ! grep -RiqE "^[[:space:]]*extension[[:space:]]*=[[:space:]]*.*${module}([.]so)?([[:space:]]|$)" "$cli_dir/conf.d"; then
        install -m 0644 "$base/mods-available/$module.ini" "$cli_dir/conf.d/20-ksan-$module.ini"
      fi
      if ! grep -RiqE "^[[:space:]]*extension[[:space:]]*=[[:space:]]*.*${module}([.]so)?([[:space:]]|$)" "$fpm_dir/conf.d"; then
        install -m 0644 "$base/mods-available/$module.ini" "$fpm_dir/conf.d/20-ksan-$module.ini"
      fi
    fi
  done
  # Remove only KSAN-local scan entries that load the PECL PSR extension.
  for ini in "$cli_dir"/conf.d/*.ini "$fpm_dir"/conf.d/*.ini; do
    [[ -f "$ini" ]] || continue
    if grep -Eiq '^[[:space:]]*extension[[:space:]]*=[[:space:]]*.*psr([.]so)?([[:space:]]|$)' "$ini"; then rm -f "$ini"; fi
  done
  cat > "$ETC_DIR/php-cli" <<EOF
#!/bin/sh
export PHP_INI_SCAN_DIR="$cli_dir/conf.d"
export PHPRC="$cli_dir/php.ini"
exec "$real_php" -c "$cli_dir/php.ini" "\$@"
EOF
  chmod 0755 "$ETC_DIR/php-cli"
  chown root:root "$ETC_DIR/php-cli"
  PHP_BIN="$ETC_DIR/php-cli"
  # Verify the wrapper under the real service account before Laravel bootstrap.
  runuser -u "$APP_USER" -- test -x "$PHP_BIN" || die "$APP_USER не может выполнить $PHP_BIN. Проверьте права каталога $ETC_DIR и wrapper."
  runuser -u "$APP_USER" -- test -r "$cli_dir/php.ini" || die "$APP_USER не может читать $cli_dir/php.ini."
  runuser -u "$APP_USER" -- "$PHP_BIN" -r 'echo "KSAN_PHP_WRAPPER_OK";' >/dev/null || die "Изолированный PHP CLI не запускается от имени $APP_USER. Проверьте права каталогов, php.ini и conf.d."
  local psr
  psr="$(PHP_INI_SCAN_DIR="$cli_dir/conf.d" "$PHP_BIN" -r 'echo extension_loaded("psr")?"loaded":"disabled";' 2>/dev/null || true)"
  [[ "$psr" == disabled ]] || die "Не удалось изолировать расширение psr для CLI KSAN"
  say "Созданы отдельные PHP CLI/FPM профили KSAN; системные конфигурации PHP не изменены, psr.so исключён только для KSAN."
}

find_bundle(){
  local b="${1:-}"
  [[ -n "$b" && -d "$b" ]] || die "Укажите каталог распакованного комплекта через --bundle /tmp/ksan-bundle"
  if [[ -f "$b/ksan-app.zip" ]]; then BUNDLE_ZIP="$b/ksan-app.zip"
  elif [[ -f "$b/KSAN_v37_4_0_COMPLETE.zip" ]]; then BUNDLE_ZIP="$b/KSAN_v37_4_0_COMPLETE.zip"
  else die "В $b не найден ksan-app.zip"; fi
  unzip -t "$BUNDLE_ZIP" >/dev/null || die "Архив приложения повреждён"
  local manifest="$b/SHA256SUMS.txt"
  if [[ -f "$manifest" ]]; then (cd "$b" && sha256sum -c SHA256SUMS.txt); fi
}

check_os(){
  [[ -r /etc/os-release ]] || die "Не удалось определить ОС"
  . /etc/os-release
  OS_ID="${ID:-unknown}"; OS_CODENAME="${VERSION_CODENAME:-}"
  case "$OS_ID" in
    ubuntu)
      [[ "${VERSION_ID:-}" =~ ^(24\.04|26\.04)$ ]] || die "Поддерживаются Ubuntu 24.04/26.04 LTS. Обнаружено: ${PRETTY_NAME:-unknown}"
      ;;
    debian)
      [[ "${VERSION_ID:-}" =~ ^(12|13)(\.|$) ]] || die "Поддерживаются Debian 12/13. Обнаружено: ${PRETTY_NAME:-unknown}"
      ;;
    *) die "Поддерживаются Ubuntu 24.04/26.04 и Debian 12/13. Обнаружено: ${PRETTY_NAME:-unknown}" ;;
  esac
  [[ "$(dpkg --print-architecture)" == amd64 ]] || die "Пока поддерживается только amd64"
  command -v apt-get >/dev/null || die "Не найден apt-get"
  getent passwd www-data >/dev/null || die "Пользователь www-data не найден"
  if command -v nginx >/dev/null; then nginx -t >/dev/null || die "nginx -t завершился ошибкой. Существующие сайты не изменены"; fi
  if ! command -v nginx >/dev/null && systemctl is-active --quiet apache2; then
    die "Обнаружен работающий Apache без Nginx. Автоматически занимать порты 80/443 нельзя; настройте Nginx как reverse proxy или остановите Apache вручную в окно обслуживания."
  fi
}

add_sury_php_repo(){
  [[ "$OS_ID" == debian ]] || return 0
  say "В репозитории Debian нет PHP >= 8.3. Для Debian 12 подключается отдельный репозиторий PHP от DEB.SURY.ORG."
  apt-get -y install ca-certificates curl
  local deb; deb="$(mktemp /tmp/debsury-keyring.XXXXXX.deb)"
  curl -fsSL --retry 3 https://packages.sury.org/debsuryorg-archive-keyring.deb -o "$deb"
  dpkg-deb --info "$deb" >/dev/null || die "Некорректный DEB keyring DEB.SURY.ORG"
  dpkg -i "$deb"
  rm -f "$deb"
  [[ -s /usr/share/keyrings/debsuryorg-archive-keyring.gpg ]] || die "Не установлен keyring DEB.SURY.ORG"
  cat > /etc/apt/sources.list.d/ksan-php-sury.sources <<EOF
Types: deb
URIs: https://packages.sury.org/php/
Suites: $OS_CODENAME
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
  apt-get update
}

php_package_candidate(){
  local package="$1" candidate
  candidate="$(apt-cache policy "$package" 2>/dev/null | awk '/Candidate:/ {print $2; exit}')"
  [[ -n "$candidate" && "$candidate" != "(none)" ]]
}

# Prefer the PHP CLI already installed on the host. Never upgrade or switch
# /usr/bin/php as part of KSAN installation. Only add matching FPM/extensions
# when the exact-version package is available and the component is missing.
PHP_INSTALL_PACKAGES=()
PHP_OPCACHE_PACKAGE=""
php_ext_loaded(){
  local ext="$1"
  "$PHP_BIN" -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$ext" >/dev/null 2>&1
}
select_php_version(){
  local detected="" v candidate fpm ext package module_ini
  PHP_VERSION="${KSAN_PHP_VERSION:-}"

  if [[ -z "$PHP_VERSION" ]] && command -v php >/dev/null 2>&1; then
    detected="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    if [[ "$detected" =~ ^[0-9]+\.[0-9]+$ ]]; then
      if [[ "$detected" =~ ^8\.[3-9]$ ]]; then
        PHP_VERSION="$detected"
        PHP_BIN="$(command -v php)"
        say "Используется текущий системный PHP CLI $PHP_VERSION: $PHP_BIN"
      else
        die "Обнаружен системный PHP $detected. KSAN/Laravel требует PHP 8.3+. Установщик не будет подменять вашу системную версию; обновите PHP отдельно либо задайте KSAN_PHP_VERSION для уже установленной совместимой версии."
      fi
    fi
  fi

  # If there is no generic `php` command, use an already-installed versioned CLI.
  if [[ -z "$PHP_VERSION" ]]; then
    for v in 8.6 8.5 8.4 8.3; do
      if [[ -x "/usr/bin/php$v" ]]; then
        detected="$("/usr/bin/php$v" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
        if [[ "$detected" == "$v" ]]; then PHP_VERSION="$v"; PHP_BIN="/usr/bin/php$v"; break; fi
      fi
    done
  fi
  if [[ -z "$PHP_VERSION" ]] && compgen -G '/usr/bin/php[0-9]*' >/dev/null; then
    die "В системе уже установлен PHP, но нет совместимого CLI 8.3+. Установщик не будет выбирать другую версию автоматически. Проверьте /usr/bin/php* и обновите системный PHP отдельно."
  fi

  if [[ -n "$PHP_VERSION" ]]; then
    [[ "$PHP_VERSION" =~ ^8\.[3-9]$ ]] || die "KSAN требует PHP 8.3+, обнаружено явно заданное PHP $PHP_VERSION"
    if [[ -z "$PHP_BIN" || ! -x "$PHP_BIN" ]]; then
      if [[ -x "/usr/bin/php$PHP_VERSION" ]]; then PHP_BIN="/usr/bin/php$PHP_VERSION"; else PHP_BIN="$(command -v php || true)"; fi
    fi
    [[ -x "$PHP_BIN" ]] || die "Не найден установленный PHP CLI $PHP_VERSION"
    detected="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
    [[ "$detected" == "$PHP_VERSION" ]] || die "PHP CLI $PHP_BIN имеет версию $detected, ожидалась $PHP_VERSION"
  else
    # No usable system PHP: choose only a complete package set from APT.
    for v in 8.6 8.5 8.4 8.3; do
      local ok=1
      for package in cli fpm common mbstring sqlite3 curl xml zip gd intl bcmath; do
        php_package_candidate "php${v}-${package}" || { ok=0; break; }
      done
      if ((ok)); then PHP_VERSION="$v"; break; fi
      say "PHP $v пропущен: полный набор пакетов отсутствует в APT."
    done
    if [[ -z "$PHP_VERSION" && "$OS_ID" == debian ]]; then
      add_sury_php_repo
      for v in 8.6 8.5 8.4 8.3; do
        local ok=1
        for package in cli fpm common mbstring sqlite3 curl xml zip gd intl bcmath; do
          php_package_candidate "php${v}-${package}" || { ok=0; break; }
        done
        if ((ok)); then PHP_VERSION="$v"; break; fi
      done
    fi
    [[ -n "$PHP_VERSION" ]] || die "Не найден установленный PHP 8.3+ и нет полного набора PHP-пакетов в APT. Установите PHP CLI/FPM 8.3+ из доверенного репозитория и повторите запуск."
    PHP_BIN="/usr/bin/php$PHP_VERSION"
    PHP_INSTALL_PACKAGES+=("php${PHP_VERSION}-cli" "php${PHP_VERSION}-common")
  fi

  PHP_FPM_BIN="/usr/sbin/php-fpm$PHP_VERSION"
  if [[ ! -x "$PHP_FPM_BIN" ]]; then
    if php_package_candidate "php${PHP_VERSION}-fpm"; then
      PHP_INSTALL_PACKAGES+=("php${PHP_VERSION}-fpm")
    else
      die "Системный PHP CLI $PHP_VERSION найден, но соответствующий PHP-FPM отсутствует и пакет php${PHP_VERSION}-fpm недоступен. Установите FPM той же версии; другой PHP автоматически выбран не будет."
    fi
  fi

  # Do not run phpenmod globally: modules are enabled in KSAN-private ini profiles.

  # Only install an extension package when the selected CLI does not already load it.
  local -A ext_packages=( [mbstring]=mbstring [pdo_sqlite]=sqlite3 [curl]=curl [dom]=xml [zip]=zip [gd]=gd [intl]=intl [bcmath]=bcmath )
  for ext in mbstring pdo_sqlite curl dom fileinfo zip gd pcntl sodium openssl intl bcmath; do
    module_ini="/etc/php/$PHP_VERSION/mods-available/$ext.ini"
    if ! php_ext_loaded "$ext" && [[ ! -s "$module_ini" ]]; then
      package="${ext_packages[$ext]:-common}"
      if php_package_candidate "php${PHP_VERSION}-${package}"; then
        PHP_INSTALL_PACKAGES+=("php${PHP_VERSION}-${package}")
      else
        die "В установленном PHP $PHP_VERSION отсутствует расширение $ext, а пакет php${PHP_VERSION}-${package} недоступен. Установите это расширение для той же версии PHP."
      fi
    fi
  done

  # OPcache is optional; do not make it a blocker.
  if ! php_ext_loaded opcache && [[ ! -s "/etc/php/$PHP_VERSION/mods-available/opcache.ini" ]] && php_package_candidate "php${PHP_VERSION}-opcache"; then
    PHP_INSTALL_PACKAGES+=("php${PHP_VERSION}-opcache")
  elif ! php_ext_loaded opcache && [[ ! -s "/etc/php/$PHP_VERSION/mods-available/opcache.ini" ]]; then
    say "OPcache отсутствует и не найден в APT; пропускается."
  fi
  PHP_INSTALL_PACKAGES=( $(printf '%s\n' "${PHP_INSTALL_PACKAGES[@]}" | awk 'NF && !seen[$0]++') )
  say "Выбран существующий PHP $PHP_VERSION ($PHP_BIN). Системная альтернатива /usr/bin/php не переключается."
  if ((${#PHP_INSTALL_PACKAGES[@]})); then
    say "Будут добавлены только недостающие пакеты для PHP $PHP_VERSION: ${PHP_INSTALL_PACKAGES[*]}"
  else
    say "Все обязательные компоненты выбранного PHP уже установлены; другая версия PHP не требуется."
  fi
}

detect_existing_ksan_fpm(){
  local unit="php${PHP_VERSION}-fpm-ksan.service" unit_file="/etc/systemd/system/php${PHP_VERSION}-fpm-ksan.service"
  local exec_line fpm_conf pool_dir listen
  FPM_REUSE_EXISTING=false
  if [[ ! -f "$unit_file" ]]; then
    if [[ -f "$ETC_DIR/php-fpm.conf" ]]; then FPM_CONFIG="$ETC_DIR/php-fpm.conf"; FPM_INI="$ETC_DIR/php/fpm/php.ini"; fi
    return 0
  fi
  exec_line="$(grep -E '^[[:space:]]*ExecStart=' "$unit_file" | tail -n1 || true)"
  [[ "$exec_line" == *"php-fpm${PHP_VERSION}"* ]] || die "Найден $unit, но ExecStart не соответствует PHP $PHP_VERSION. Существующий FPM не изменён."
  fpm_conf="$(printf '%s\n' "$exec_line" | sed -nE 's/.*[[:space:]]-y[[:space:]]+([^[:space:]]+).*/\1/p')"
  [[ -n "$fpm_conf" && -f "$fpm_conf" ]] || die "Найден $unit, но его php-fpm.conf не удалось определить."
  FPM_CONFIG="$fpm_conf"
  FPM_INI="$(printf '%s\n' "$exec_line" | sed -nE 's/.*[[:space:]]-c[[:space:]]+([^[:space:]]+).*/\1/p')"
  [[ -n "$FPM_INI" && -f "$FPM_INI" ]] || FPM_INI="$(dirname "$fpm_conf")/php.ini"
  pool_dir="$(dirname "$fpm_conf")/pool.d"
  listen="$(awk -F= '/^[[:space:]]*listen[[:space:]]*=/ {gsub(/[[:space:]]/, "", $2); gsub(/[";]/, "", $2); print $2; exit}' "$pool_dir"/*.conf 2>/dev/null)"
  [[ "$listen" == /run/* ]] || die "В существующем $unit не найден безопасный Unix socket в /run: ${listen:-пусто}"
  FPM_SERVICE="${unit%.service}"
  FPM_SOCKET="$listen"
  FPM_REUSE_EXISTING=true
  say "Обнаружен существующий KSAN PHP-FPM $FPM_SERVICE; повторно использую его конфигурацию и socket $FPM_SOCKET без создания второго FPM."
}

apt_install(){
  say "Обновление индексов APT без обновления установленных пакетов."
  apt-get update
  select_php_version
  local pkgs=(nginx supervisor cron tor torsocks python3 logrotate curl ca-certificates unzip git sqlite3 rsync iproute2 fonts-liberation fonts-dejavu-core)
  [[ "$BROWSER_HEADLESS" == false ]] && pkgs+=(x11-xserver-utils)
  pkgs+=("${PHP_INSTALL_PACKAGES[@]}")
  say "Проверка плана APT. Системный PHP по умолчанию не переключается."
  apt-get -s --no-upgrade install "${pkgs[@]}"
  confirm "Применить показанный план установки пакетов?" || die "Установка пакетов отменена"
  NEEDRESTART_MODE=l apt-get --no-upgrade install -y "${pkgs[@]}"
  # KSAN modules are enabled in private profiles; system PHP configuration is unchanged.
  [[ -x "$PHP_BIN" && -x "$PHP_FPM_BIN" ]] || die "Не установлены PHP CLI/FPM $PHP_VERSION"
  local actual; actual="$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"
  [[ "$actual" == "$PHP_VERSION" ]] || die "PHP CLI версии $actual, ожидалась $PHP_VERSION"
  "$PHP_BIN" -r 'foreach (["pdo_sqlite","mbstring","curl","dom","fileinfo","zip","gd","pcntl","sodium","openssl"] as $e) { if (!extension_loaded($e)) { fwrite(STDERR,"MISSING: $e\n"); exit(1); } }'
}

install_composer(){
  install -d -o root -g root -m 0755 /opt/ksan-manager
  chown root:root /opt/ksan-manager
  chmod 0755 /opt/ksan-manager
  install -d -o "$APP_USER" -g "$APP_GROUP" -m 0700 "$HOME_DIR" "$HOME_DIR/.composer" "$HOME_DIR/.cache" "$HOME_DIR/.cache/composer"
  chown "$APP_USER:$APP_GROUP" "$HOME_DIR" "$HOME_DIR/.composer" "$HOME_DIR/.cache" "$HOME_DIR/.cache/composer"
  chmod 0700 "$HOME_DIR" "$HOME_DIR/.composer" "$HOME_DIR/.cache" "$HOME_DIR/.cache/composer"

  # Composer PHAR checks run as www-data, never as root. This prevents
  # Composer's interactive root confirmation and validates the real runtime permissions.
  local composer_output=""
  if [[ -e "$COMPOSER_PHAR" || -L "$COMPOSER_PHAR" ]]; then
    [[ ! -L "$COMPOSER_PHAR" && -f "$COMPOSER_PHAR" ]] || die "Composer PHAR существует, но не является обычным файлом. Автоматическая замена запрещена."
    chown root:root "$COMPOSER_PHAR"
    chmod 0644 "$COMPOSER_PHAR"
    if composer_output="$(timeout --signal=TERM --kill-after=3 20s runuser -u "$APP_USER" -- env HOME="$HOME_DIR" COMPOSER_HOME="$HOME_DIR/.composer" COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer" "$PHP_BIN" "$COMPOSER_PHAR" --version --no-ansi 2>&1)"; then
      say "Composer PHAR проверен от имени $APP_USER: ${composer_output//$'\n'/; }"
      configure_composer_timeouts
      return 0
    fi
    die "Существующий Composer PHAR не прошёл проверку от имени $APP_USER (тайм-аут/ошибка). Файл сохранён без удаления. Диагностика: ${composer_output:-нет вывода}"
  fi

  local tmp expected actual
  tmp="$(mktemp -d)"; trap 'rm -rf "$tmp"' RETURN
  say "Composer PHAR отсутствует. Начинаю загрузку официального установщика; прогресс будет отображаться ниже."
  say "Этап 1/3: загрузка getcomposer.org/installer (тайм-аут одной попытки 150 секунд, до 3 попыток)."
  timeout 360 env -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy curl --noproxy '*' --fail --location --show-error --progress-bar --retry 2 --retry-all-errors --retry-delay 4 --retry-max-time 330 --connect-timeout 20 --max-time 150 https://getcomposer.org/installer -o "$tmp/installer.php" || die "Не удалось загрузить установщик Composer за отведённое время. Проверьте доступность getcomposer.org напрямую, без прокси."
  say "Этап 2/3: загрузка официальной SHA-384 подписи Composer."
  timeout 180 env -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy curl --noproxy '*' --fail --location --show-error --silent --retry 2 --retry-all-errors --retry-delay 4 --retry-max-time 165 --connect-timeout 20 --max-time 60 https://composer.github.io/installer.sig -o "$tmp/installer.sig" || die "Не удалось получить подпись Composer. Проверьте доступность composer.github.io напрямую, без прокси."
  expected="$(tr -d '[:space:]' < "$tmp/installer.sig")"
  actual="$("$PHP_BIN" -r 'echo hash_file("sha384", $argv[1]);' "$tmp/installer.php")"
  [[ -n "$expected" && "$expected" == "$actual" ]] || die "Проверка SHA-384 установщика Composer не прошла; файл не запускается."
  say "Этап 3/3: проверка подписи пройдена; загрузка Composer PHAR (максимум 180 секунд)."
  (cd "$tmp" && timeout 180 env -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy NO_PROXY="*" no_proxy="*" "$PHP_BIN" -d default_socket_timeout=60 installer.php --filename=composer.phar) || die "Установщик Composer не смог получить PHAR за 180 секунд. Проверьте прямой доступ к getcomposer.org; прокси намеренно отключён."
  install -o root -g root -m 0644 "$tmp/composer.phar" "$COMPOSER_PHAR"
  if ! composer_output="$(timeout --signal=TERM --kill-after=3 20s runuser -u "$APP_USER" -- env HOME="$HOME_DIR" COMPOSER_HOME="$HOME_DIR/.composer" COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer" "$PHP_BIN" "$COMPOSER_PHAR" --version --no-ansi 2>&1)"; then
    die "Новая копия Composer не прошла проверку от имени $APP_USER. PHAR оставлен для диагностики. ${composer_output:-нет вывода}"
  fi
  rm -rf "$tmp"; trap - RETURN
  say "Composer PHAR установлен и проверен от имени $APP_USER: ${composer_output//$'\n'/; }"
  configure_composer_timeouts
}

configure_composer_timeouts(){
  # Composer has no supported "http.timeout" config key. Do not call
  # `composer config http.timeout`: it emits an error on current Composer.
  # Bootstrap.php starts each Composer PHAR with PHP default_socket_timeout=60.
  say "Composer: PHP stream timeout 60 секунд; параллельных HTTP-запросов: 2; сетевые повторы включены."
}

install_chrome(){
  local found="" candidate name
  # PATH lookup includes /usr/local/bin, where desktop installations often keep Chrome.
  for name in google-chrome-stable google-chrome chromium chromium-browser; do
    candidate="$(command -v "$name" 2>/dev/null || true)"
    if [[ -n "$candidate" && -x "$candidate" ]]; then found="$(readlink -f "$candidate")"; break; fi
  done
  if [[ -z "$found" ]]; then
    for candidate in /usr/bin/google-chrome-stable /usr/bin/google-chrome /usr/bin/chromium /usr/bin/chromium-browser /opt/google/chrome/chrome /snap/bin/chromium; do
      if [[ -x "$candidate" ]]; then found="$candidate"; break; fi
    done
  fi
  if [[ -n "$found" ]]; then
    "$found" --version >/dev/null 2>&1 || die "Найденный браузер $found не проходит проверку запуска. Существующий файл не заменён."
    say "Найден установленный браузер: $found; загрузка Chrome пропущена."
  else
    say "Chrome/Chromium не найден. Загружаю официальный Google Chrome stable для amd64."
    local deb="$(mktemp /tmp/ksan-chrome.XXXXXX.deb)"
    curl -fL --retry 5 --retry-all-errors --retry-delay 5 --connect-timeout 30 --max-time 600 \
      https://dl.google.com/linux/direct/google-chrome-stable_current_amd64.deb -o "$deb"
    dpkg-deb --info "$deb" >/dev/null || { rm -f "$deb"; die "Загруженный пакет Chrome повреждён."; }
    apt-get -s --no-upgrade install "$deb"
    confirm "Установить Google Chrome из показанного плана APT?" || { rm -f "$deb"; die "Установка Chrome отменена; повторите с установленным Chrome/Chromium"; }
    NEEDRESTART_MODE=l apt-get --no-upgrade install -y "$deb"
    rm -f "$deb"
    found="$(command -v google-chrome-stable || command -v google-chrome || true)"
  fi
  [[ -n "$found" && -x "$found" ]] || die "Chrome/Chromium не найден после проверки/установки"
  "$found" --version
  CHROME_BINARY="$found"
}

# Validate an already installed driver before the Laravel/Dusk stage can download one.
# Explicit .env paths are honoured and never silently replaced.
detect_chromedriver(){
  local env_file="$APP_DIR/.env" configured="" chrome_version major candidate output driver_major name
  chrome_version="$("$CHROME_BINARY" --version 2>/dev/null || true)"
  [[ "$chrome_version" =~ ([0-9]+)\.([0-9]+)\.([0-9]+)\.([0-9]+) ]] || die "Не удалось определить полную версию Chrome/Chromium: $chrome_version"
  major="${BASH_REMATCH[1]}"
  if [[ -f "$env_file" ]]; then
    configured="$(python3 - "$env_file" <<'PYENVREAD'
import sys
for line in open(sys.argv[1],encoding='utf-8'):
    if line.startswith('KSAN_PARSER_CHROMEDRIVER='):
        v=line.split('=',1)[1].strip()
        if len(v)>=2 and v[0]==v[-1] and v[0] in "\\\"'": v=v[1:-1]
        print(v); break
PYENVREAD
)"
  fi
  local candidates=()
  if [[ -n "$configured" ]]; then
    candidates+=("$configured")
  else
    for name in chromedriver chromium-chromedriver; do
      candidate="$(command -v "$name" 2>/dev/null || true)"
      [[ -z "$candidate" ]] || candidates+=("$(readlink -f "$candidate")")
    done
    candidates+=(/usr/local/bin/chromedriver /usr/bin/chromedriver /usr/bin/chromium-chromedriver /snap/bin/chromedriver)
  fi
  local seen=' '
  for candidate in "${candidates[@]}"; do
    [[ "$candidate" == /* && -f "$candidate" && -x "$candidate" ]] || continue
    [[ "$seen" != *" $candidate "* ]] || continue
    seen+="$candidate "
    output="$(runuser -u "$APP_USER" -- "$candidate" --version 2>/dev/null || true)"
    if [[ "$output" =~ ^ChromeDriver[[:space:]]+([0-9]+)\. ]]; then
      driver_major="${BASH_REMATCH[1]}"
      if [[ "$driver_major" == "$major" ]]; then
        CHROMEDRIVER_BINARY="$candidate"
        say "Найден совместимый ChromeDriver $output; повторная загрузка пропущена: $candidate"
        return 0
      fi
    fi
    if [[ -n "$configured" ]]; then
      die "Явно заданный KSAN_PARSER_CHROMEDRIVER не запускается или несовместим с Chrome $major: $configured. Он не будет автоматически заменён."
    fi
  done
  CHROMEDRIVER_BINARY=""
  say "Совместимый системный ChromeDriver не найден. Laravel Dusk сможет загрузить драйвер нужной версии с повторными попытками."
}


tor_ports_configured_in_env(){
  local env_file="$APP_DIR/.env" key value
  [[ -f "$env_file" ]] || return 1
  for key in AI_PROXY KSAN_PARSER_PROXY KSAN_CAPTCHA_PROXY KSAN_LINK_PROXY_FIRST KSAN_LINK_PROXY_LAST; do
    if env_has "$env_file" "$key"; then
      value="$(env_get "$env_file" "$key")"
      case "$key" in
        *_PROXY)
          [[ "$value" =~ ^socks5h?://(127\.0\.0\.1|localhost):[0-9]{2,5}(/.*)?$ ]] && return 0
          ;;
        KSAN_LINK_PROXY_FIRST|KSAN_LINK_PROXY_LAST)
          [[ "$value" =~ ^[0-9]{2,5}$ ]] && return 0
          ;;
      esac
    fi
  done
  return 1
}

prepare_tor_resume_mode(){
  TOR_SKIP_PORT_TESTS=false
  [[ "${RESUME_INSTALL:-false}" == true ]] || return 0
  tor_ports_configured_in_env || return 0

  TOR_SKIP_PORT_TESTS=true
  if [[ -f "$ETC_DIR/tor-instance.managed" ]]; then
    TOR_MODE=install
    say "Продолжение установки: Tor-порты уже заданы в .env, использую управляемый instance KSAN без тестирования портов."
  elif [[ -f "$ETC_DIR/tor-reused.managed" ]]; then
    TOR_MODE=reuse
    say "Продолжение установки: Tor-порты уже заданы в .env, повторно использую системный Tor без проверки портов и IsTor."
  elif systemctl is-active --quiet tor@default.service 2>/dev/null || systemctl is-active --quiet tor.service 2>/dev/null; then
    TOR_MODE=reuse
    say "Продолжение установки: в .env уже заданы Tor-порты, обнаружена активная системная служба Tor. Повторно использую её без сетевых тестов."
  elif systemctl is-active --quiet "tor@$TOR_INSTANCE.service" 2>/dev/null; then
    TOR_MODE=install
    say "Продолжение установки: в .env уже заданы Tor-порты, обнаружен активный выделенный Tor KSAN. Сетевые тесты портов отключены."
  else
    # Keep the saved port plan. If Tor was not started yet, provision the managed
    # instance but do not scan ports or run IsTor probes during this resume.
    TOR_MODE=install
    say "Продолжение установки: Tor-порты уже заданы в .env. Сканирование портов и IsTor-проверки отключены; будет использована сохранённая конфигурация."
  fi
}

check_tor_ports_free(){
  if [[ "${TOR_SKIP_PORT_TESTS:-false}" == true ]]; then
    say "Проверка свободных Tor-портов пропущена: существующие порты уже сохранены в .env."
    return 0
  fi
  command -v ss >/dev/null 2>&1 || die "Не найдена команда ss (пакет iproute2)"
  local busy=() tor_busy=() port line
  for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
    line="$(ss -H -ltnp 2>/dev/null | awk -v suffix=":${port}" '$4 ~ (suffix "$") {print}')"
    if [[ -n "$line" ]]; then
      busy+=("$port")
      if grep -q 'users:.*("tor"' <<<"$line"; then tor_busy+=("$port"); fi
    fi
  done
  if ((${#busy[@]}==0)); then
    TOR_MODE="install"
  elif ((${#busy[@]}==11 && ${#tor_busy[@]}==11)); then
    TOR_MODE="reuse"
    if systemctl is-active --quiet tor@default.service 2>/dev/null; then TOR_DEFAULT_WAS_ACTIVE=true; fi
    say "Найден работающий Tor со всеми listeners 9050–9060. Будет повторно использован без изменения torrc/systemd."
  else
    die "Диапазон 9050–9060 занят не полностью или не только Tor. Заняты: ${busy[*]}; принадлежат Tor: ${tor_busy[*]}. Ничего не останавливаю и не перенастраиваю."
  fi
  if [[ "$TOR_MODE" == install ]] && { systemctl is-active --quiet "tor@${TOR_INSTANCE}.service" 2>/dev/null || [[ -e "/etc/tor/instances/${TOR_INSTANCE}/torrc" ]]; }; then
    [[ -f "$ETC_DIR/tor-instance.managed" ]] || die "Обнаружен существующий Tor instance '${TOR_INSTANCE}'. Не перезаписываю его."
  fi
}

write_torsocks_profiles(){
  install -d -o root -g root -m 0755 "$ETC_DIR/torsocks"
  local port
  for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
    if [[ "${TOR_SKIP_PORT_TESTS:-false}" == true && -s "$ETC_DIR/torsocks/$port.conf" && -x "/usr/local/bin/ksan-torsocks-$port" ]]; then
      continue
    fi
    cat > "$ETC_DIR/torsocks/$port.conf" <<EOF
TorAddress 127.0.0.1
TorPort $port
OnionAddrRange 127.42.42.0/24
EOF
    chmod 0644 "$ETC_DIR/torsocks/$port.conf"
    cat > "/usr/local/bin/ksan-torsocks-$port" <<EOF
#!/bin/sh
export TORSOCKS_CONF_FILE="$ETC_DIR/torsocks/$port.conf"
exec /usr/bin/torsocks "\$@"
EOF
    chmod 0755 "/usr/local/bin/ksan-torsocks-$port"
    chown root:root "/usr/local/bin/ksan-torsocks-$port"
  done
}

verify_tor_listeners(){
  local port
  for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
    ss -H -ltn 2>/dev/null | awk '{print $4}' | grep -Eq ":${port}$" || die "SOCKS listener 127.0.0.1:$port не доступен"
  done
}

verify_tor_port(){
  local port="$1" attempts="${KSAN_TOR_CHECK_ATTEMPTS:-5}" interval="${KSAN_TOR_CHECK_INTERVAL:-8}"
  local connect_timeout="${KSAN_TOR_CHECK_CONNECT_TIMEOUT:-30}" request_timeout="${KSAN_TOR_CHECK_REQUEST_TIMEOUT:-120}"
  local attempt body
  [[ "$attempts" =~ ^[1-9][0-9]?$ ]] || attempts=5
  [[ "$interval" =~ ^[0-9]{1,2}$ ]] || interval=8
  [[ "$connect_timeout" =~ ^[1-9][0-9]{0,2}$ ]] || connect_timeout=30
  [[ "$request_timeout" =~ ^[1-9][0-9]{0,2}$ ]] || request_timeout=120
  for ((attempt=1; attempt<=attempts; attempt++)); do
    say "Проверка Tor SOCKS $port: попытка $attempt/$attempts; connect=${connect_timeout}s, response=${request_timeout}s."
    body="$(TORSOCKS_CONF_FILE="$ETC_DIR/torsocks/$port.conf" timeout "$((request_timeout+15))" /usr/bin/torsocks /usr/bin/curl -fsS --connect-timeout "$connect_timeout" --max-time "$request_timeout" https://check.torproject.org/api/ip 2>/dev/null || true)"
    if grep -Eq '"IsTor"[[:space:]]*:[[:space:]]*true' <<<"$body"; then
      say "SOCKS $port: IsTor=true (попытка $attempt/$attempts)"
      return 0
    fi
    if ((attempt < attempts)); then
      say "SOCKS $port пока не подтвердил IsTor=true. Повтор через ${interval}s."
      sleep "$interval"
    fi
  done
  return 1
}

verify_tor_exit(){
  local port
  # Verify all 11 listeners locally; test the three routes used by KSAN over the network.
  for port in 9053 9055 9057; do
    verify_tor_port "$port" || die "SOCKS $port не подтвердил IsTor=true после ${KSAN_TOR_CHECK_ATTEMPTS:-5} попыток. Проверьте bootstrap Tor, DNS и выходные соединения."
  done
}

install_tor_stack(){
  command -v tor >/dev/null || die "Пакет tor не установлен"
  command -v torsocks >/dev/null || die "Пакет torsocks не установлен"
  command -v ss >/dev/null || die "Пакет iproute2 не установлен"
  if [[ "${TOR_SKIP_PORT_TESTS:-false}" == true && -f "$ETC_DIR/tor-instance.managed" ]]; then
    systemctl enable --now "tor@$TOR_INSTANCE.service" || die "Не удалось запустить ранее настроенный Tor instance KSAN."
    say "Используется ранее настроенный Tor instance KSAN. torrc, SOCKS-профили и порты не переписывались; проверки портов и IsTor пропущены."
    return 0
  fi
  if [[ "${TOR_SKIP_PORT_TESTS:-false}" == true && -f "$ETC_DIR/tor-reused.managed" ]]; then
    say "Используется ранее подключённый системный Tor. Конфигурация, профили и порты не переписывались; проверки портов и IsTor пропущены."
    return 0
  fi
  if [[ "$TOR_MODE" == reuse && -f "$ETC_DIR/tor-instance.managed" ]]; then
    TOR_MODE="install"
    say "Найден ранее созданный выделенный Tor instance KSAN; сохраняю его как управляемый instance, не переключаю на системный Tor."
  fi
  if [[ "$TOR_MODE" == install && -f "$ETC_DIR/tor-instance.managed" ]]; then
    rm -f "$ETC_DIR/tor-reused.managed"
  fi
  if [[ "$TOR_MODE" == reuse ]]; then
    say "Использую существующий Tor; /etc/tor/torrc и службы Tor не изменяются."
    write_torsocks_profiles
    touch "$ETC_DIR/tor-reused.managed"; chmod 0600 "$ETC_DIR/tor-reused.managed"
    if [[ "${TOR_SKIP_PORT_TESTS:-false}" != true ]]; then
      verify_tor_listeners
      verify_tor_exit
    else
      say "Повторная проверка SOCKS listeners и IsTor пропущена: значения портов уже сохранены в .env."
    fi
    say "Существующий Tor подключён; профили torsocks KSAN готовы."
    return 0
  fi
  say "Создаю отдельный Tor instance KSAN и torsocks на 127.0.0.1:9050–9060"
  command -v tor-instance-create >/dev/null || die "Пакет tor не предоставляет tor-instance-create"
  if [[ "$TOR_DEFAULT_WAS_ACTIVE" == false ]] && systemctl is-active --quiet tor@default.service 2>/dev/null; then
    say "Останавливаю только tor@default, автоматически запущенный установкой пакета и не работавший до установки."
    systemctl disable --now tor@default.service
  fi
  local port
  if [[ "${TOR_SKIP_PORT_TESTS:-false}" != true ]]; then
    for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
      if ss -H -ltn 2>/dev/null | awk '{print $4}' | grep -Eq ":${port}$"; then die "Порт $port неожиданно занят; не останавливаю чужую службу."; fi
    done
  else
    say "Сканирование занятости Tor-портов пропущено по сохранённой конфигурации .env."
  fi
  if [[ ! -f "$ETC_DIR/tor-instance.managed" ]]; then
    [[ ! -e "/etc/tor/instances/$TOR_INSTANCE" ]] || die "Каталог /etc/tor/instances/$TOR_INSTANCE уже существует и не принадлежит KSAN."
    tor-instance-create "$TOR_INSTANCE"
    install -d -o root -g root -m 0755 "$ETC_DIR"
    : > "$ETC_DIR/tor-socksports.conf"
    for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do printf 'SocksPort 127.0.0.1:%s IsolateSOCKSAuth\n' "$port" >> "$ETC_DIR/tor-socksports.conf"; done
    local torrc="/etc/tor/instances/$TOR_INSTANCE/torrc"
    [[ -f "$torrc" ]] || die "tor-instance-create не создал $torrc"
    sed -i '/^[[:space:]]*SocksPort[[:space:]]/d' "$torrc"
    if ! grep -Fq '# KSAN-MANAGER SOCKS PORTS' "$torrc"; then
      { printf '\n# KSAN-MANAGER SOCKS PORTS\n'; for port in $(seq "$TOR_PORT_FIRST" "$TOR_PORT_LAST"); do printf 'SocksPort 127.0.0.1:%s IsolateSOCKSAuth\n' "$port"; done; } >> "$torrc"
    fi
    touch "$ETC_DIR/tor-instance.managed"; chmod 0600 "$ETC_DIR/tor-instance.managed"
  else
    [[ -s "$ETC_DIR/tor-socksports.conf" ]] || die "Не найден управляемый файл портов Tor"
  fi
  local torrc="/etc/tor/instances/$TOR_INSTANCE/torrc"
  if [[ -f /usr/share/tor/tor-service-defaults-torrc-instances ]]; then
    tor --defaults-torrc /usr/share/tor/tor-service-defaults-torrc-instances -f "$torrc" --verify-config >/dev/null || die "Проверка конфигурации Tor завершилась ошибкой"
  else
    tor --verify-config -f "$torrc" >/dev/null || die "Проверка конфигурации Tor завершилась ошибкой"
  fi
  systemctl enable --now "tor@$TOR_INSTANCE.service"
  write_torsocks_profiles
  if [[ "${TOR_SKIP_PORT_TESTS:-false}" != true ]]; then
    local deadline=$((SECONDS+180)) ready=false
    while ((SECONDS<deadline)); do
      ready=true
      for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
        if ! ss -H -ltn 2>/dev/null | awk '{print $4}' | grep -Eq ":${port}$"; then ready=false; break; fi
      done
      [[ "$ready" == true ]] && break
      sleep 2
    done
    [[ "$ready" == true ]] || die "Tor не открыл все порты 9050–9060 за 180 секунд"
    verify_tor_exit
    say "Отдельный Tor KSAN готов: 11 listeners 9050–9060."
  else
    say "Tor instance запущен с сохранёнными портами; ожидание listeners и сетевые IsTor-тесты при продолжении пропущены."
  fi
}


ensure_ksan_hidden_service(){
  command -v tor >/dev/null 2>&1 || die "Tor не установлен; нельзя создать Onion-домен KSAN."
  local service config hsdir tor_user tor_group pid hostname_file
  if [[ -f "$ETC_DIR/tor-instance.managed" ]]; then
    service="tor@$TOR_INSTANCE.service"
    config="/etc/tor/instances/$TOR_INSTANCE/torrc"
    tor_user="_tor-$TOR_INSTANCE"
    hsdir="/var/lib/tor-instances/$TOR_INSTANCE/ksan-hidden-service"
  elif [[ -f "$ETC_DIR/tor-reused.managed" ]]; then
    if systemctl is-active --quiet tor@default.service 2>/dev/null; then
      service="tor@default.service"
    elif systemctl is-active --quiet tor.service 2>/dev/null; then
      service="tor.service"
    else
      die "Найденный ранее Tor не имеет активной службы tor@default.service или tor.service."
    fi
    config="/etc/tor/torrc"
    tor_user="$(systemctl show -p User --value "$service" 2>/dev/null || true)"
    if [[ -z "$tor_user" ]]; then
      pid="$(ss -H -ltnp 2>/dev/null | awk '$4 ~ /:9050$/ {if (match($0,/pid=[0-9]+/)) {print substr($0,RSTART+4,RLENGTH-4); exit}}')"
      [[ "$pid" =~ ^[0-9]+$ ]] || die "Не удалось определить пользователя процесса Tor на SOCKS 9050."
      tor_user="$(ps -o user= -p "$pid" | xargs)"
    fi
    [[ "$tor_user" =~ ^[a-z_][a-z0-9_-]*$ ]] || die "Не удалось безопасно определить системного пользователя Tor."
    hsdir="/var/lib/tor/ksan-hidden-service"
  else
    die "Не определён режим Tor KSAN. Сначала выполните настройку Tor."
  fi
  getent passwd "$tor_user" >/dev/null || die "Системный пользователь Tor $tor_user не найден."
  tor_group="$(id -gn "$tor_user")"
  [[ -f "$config" && ! -L "$config" ]] || die "Tor config $config отсутствует или является символической ссылкой; файл не изменён."

  # Reuse the previously managed directory if it is already recorded in torrc.
  local recorded
  recorded="$(python3 - "$config" <<'PYTORPATH'
import re,sys
text=open(sys.argv[1],encoding="utf-8").read()
m=re.search(r"(?ms)^# BEGIN KSAN MANAGED HIDDEN SERVICE\s*\n(.*?)^# END KSAN MANAGED HIDDEN SERVICE\s*$",text)
if m:
    h=re.search(r"(?m)^\s*HiddenServiceDir\s+(\S+)\s*$",m.group(1))
    if h: print(h.group(1))
PYTORPATH
)"
  if [[ -n "$recorded" ]]; then
    [[ "$recorded" == /var/lib/tor/ksan-hidden-service || "$recorded" == "/var/lib/tor-instances/$TOR_INSTANCE/ksan-hidden-service" ]] || die "Управляемый Tor HiddenServiceDir имеет неожиданный путь; автоматическое изменение запрещено: $recorded"
    hsdir="$recorded"
  fi
  [[ ! -L "$hsdir" ]] || die "Каталог ключей Onion KSAN является символической ссылкой: $hsdir"
  install -d -o "$tor_user" -g "$tor_group" -m 0700 "$hsdir"
  chown "$tor_user:$tor_group" "$hsdir"
  chmod 0700 "$hsdir"

  local secret_key="$hsdir/hs_ed25519_secret_key" public_key="$hsdir/hs_ed25519_public_key"
  local need_reload=false
  for keyfile in "$secret_key" "$public_key"; do
    [[ ! -L "$keyfile" ]] || die "Файл ключа Onion является символической ссылкой: $keyfile"
  done
  if [[ -e "$secret_key" || -e "$public_key" ]]; then
    [[ -e "$secret_key" && -e "$public_key" && -s "$secret_key" && -s "$public_key" ]] || die "Обнаружена неполная или пустая пара ключей Onion KSAN. Ключи не удалены и не заменены; восстановите оба файла из одной корректной пары."
    [[ -f "$secret_key" && -f "$public_key" ]] || die "Ключи Onion KSAN должны быть обычными файлами."
    chown "$tor_user:$tor_group" "$secret_key" "$public_key"
    chmod 0600 "$secret_key" "$public_key"
    local fingerprint stored_fingerprint
    fingerprint="$(sha256sum "$secret_key" "$public_key" | sha256sum | awk '{print $1}')"
    [[ ! -L "$ETC_DIR/tor-hidden-service.fingerprint" ]] || die "Файл fingerprint Onion является символической ссылкой."
    stored_fingerprint="$(cat "$ETC_DIR/tor-hidden-service.fingerprint" 2>/dev/null || true)"
    if [[ -n "$stored_fingerprint" && "$stored_fingerprint" != "$fingerprint" ]]; then
      say "Обнаружена замена пары ключей Onion KSAN. Tor будет перечитан, hostname обновится на новый."
      rm -f -- "$hsdir/hostname"
      need_reload=true
    fi
  else
    need_reload=true
    # hostname is derived public metadata. If both key files were intentionally
    # removed, discard only the stale hostname so Tor publishes the new ID.
    [[ ! -e "$hsdir/hostname" ]] || rm -f -- "$hsdir/hostname"
  fi

  if [[ ! -s "$hsdir/hostname" ]]; then
    need_reload=true
  elif ! grep -Eq '^[a-z2-7]{56}\.onion$' "$hsdir/hostname"; then
    say "Файл hostname Onion повреждён; он будет восстановлен из текущей пары ключей."
    rm -f -- "$hsdir/hostname"
    need_reload=true
  fi

  if [[ -z "$recorded" ]]; then
    local backup
    backup="${config}.ksan-backup-$(date +%Y%m%d%H%M%S)"
    cp -a -- "$config" "$backup"
    {
      printf '\n# BEGIN KSAN MANAGED HIDDEN SERVICE\n'
      printf 'HiddenServiceDir %s\n' "$hsdir"
      printf 'HiddenServiceVersion 3\n'
      printf 'HiddenServicePort 80 127.0.0.1:80\n'
      printf '# END KSAN MANAGED HIDDEN SERVICE\n'
    } >> "$config"
    if [[ "$config" == "/etc/tor/instances/$TOR_INSTANCE/torrc" && -f /usr/share/tor/tor-service-defaults-torrc-instances ]]; then
      tor --defaults-torrc /usr/share/tor/tor-service-defaults-torrc-instances -f "$config" --verify-config >/dev/null || {
        cp -a -- "$backup" "$config"
        die "Tor config validation failed; original config restored from $backup"
      }
    else
      tor --verify-config -f "$config" >/dev/null || {
        cp -a -- "$backup" "$config"
        die "Tor config validation failed; original config restored from $backup"
      }
    fi
    say "Добавлен отдельный управляемый HiddenService KSAN; остальные Onion-службы не изменялись."
    need_reload=true
  else
    # Verify existing managed stanza before relying on its identity.
    if [[ "$config" == "/etc/tor/instances/$TOR_INSTANCE/torrc" && -f /usr/share/tor/tor-service-defaults-torrc-instances ]]; then
      tor --defaults-torrc /usr/share/tor/tor-service-defaults-torrc-instances -f "$config" --verify-config >/dev/null || die "Существующая конфигурация Tor KSAN некорректна."
    else
      tor --verify-config -f "$config" >/dev/null || die "Существующая конфигурация Tor KSAN некорректна."
    fi
  fi

  if [[ "$need_reload" == true ]]; then
    systemctl kill --signal=HUP --kill-whom=main "$service" || die "Не удалось отправить Tor HUP для $service. Конфигурация сохранена; проверьте службу перед повтором."
  fi

  hostname_file="$hsdir/hostname"
  local deadline=$((SECONDS+90))
  while [[ ! -s "$hostname_file" && $SECONDS -lt $deadline ]]; do sleep 2; done
  [[ -s "$hostname_file" ]] || die "Tor не создал $hostname_file за 90 секунд. Проверьте journalctl -u $service."
  KSAN_ONION_DOMAIN="$(tr -d '[:space:]' < "$hostname_file")"
  [[ "$KSAN_ONION_DOMAIN" =~ ^[a-z2-7]{56}\.onion$ ]] || die "Tor создал некорректный hostname для KSAN; ключи не изменены."
  [[ -s "$secret_key" && -s "$public_key" && ! -L "$secret_key" && ! -L "$public_key" ]] || die "Tor не создал полную пару v3 Onion-ключей; проверьте journalctl -u $service."
  chown "$tor_user:$tor_group" "$secret_key" "$public_key" "$hostname_file"
  chmod 0600 "$secret_key" "$public_key"
  chmod 0644 "$hostname_file"
  local final_fingerprint fingerprint_tmp
  final_fingerprint="$(sha256sum "$secret_key" "$public_key" | sha256sum | awk '{print $1}')"
  fingerprint_tmp="$(mktemp "$ETC_DIR/.tor-fingerprint.XXXXXX")"
  printf '%s\n' "$final_fingerprint" > "$fingerprint_tmp"
  chown root:root "$fingerprint_tmp"; chmod 0600 "$fingerprint_tmp"
  mv -f -- "$fingerprint_tmp" "$ETC_DIR/tor-hidden-service.fingerprint"
  KSAN_HS_DIR="$hsdir"
  KSAN_TOR_CONFIG="$config"
  KSAN_TOR_SERVICE="$service"
  KSAN_TOR_USER="$tor_user"
  say "Onion-домен KSAN проверен: $KSAN_ONION_DOMAIN"
}

bind_ksan_onion_to_nginx(){
  local onion="${KSAN_ONION_DOMAIN:-}" site="${NGINX_SITE}" old_onion=""
  [[ "$onion" =~ ^[a-z2-7]{56}\.onion$ ]] || die "Не задан корректный Onion-домен KSAN."
  [[ -f "$site" && ! -L "$site" ]] || die "Nginx vhost KSAN не найден: $site"
  if [[ -f "$STATE_DIR/install.json" ]]; then
    old_onion="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("onion_domain",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
  fi
  python3 - "$site" "$onion" "$APP_DIR" "$LOG_DIR" "$old_onion" <<'PYONION'
import os,re,sys,tempfile
path,onion,app_dir,log_dir,old_onion=sys.argv[1:6]
text=open(path,encoding="utf-8").read()
if old_onion and old_onion!=onion and re.fullmatch(r"[a-z2-7]{56}\.onion",old_onion):
    # Remove only the dedicated KSAN block; preserve administrator vhosts.
    text,n=re.subn(r"(?ms)^# KSAN managed Tor v3 hidden-service endpoint\s*\nserver \{.*?^\}\s*","",text,count=1)
    def drop_old(match):
        names=[x for x in match.group(2).split() if x!=old_onion]
        return match.group(1)+" ".join(names)+match.group(3)
    text=re.sub(r"(?m)^([^#\n]*?\bserver_name\s+)([^;]+)(;)",drop_old,text)
pattern=re.compile(r"(?m)^([^#\n]*?\bserver_name\s+)([^;]+)(;)")
matches=list(pattern.finditer(text))
if not matches:
    raise SystemExit("В vhost KSAN не найдена директива server_name; файл не изменён.")
if any(onion in m.group(2).split() for m in matches):
    raise SystemExit(0)
if len(matches)==1:
    m=matches[0]
    text=text[:m.start(2)]+" ".join(m.group(2).split()+[onion])+text[m.end(2):]
else:
    # SSL mode uses separate HTTP redirect and HTTPS application vhosts.
    # Add a loopback-only HTTP vhost for the Onion service so Tor traffic is
    # never redirected to public HTTPS and never exposes a new public listener.
    block=f"""
# KSAN managed Tor v3 hidden-service endpoint
server {{
    listen 127.0.0.1:80;
    server_name {onion};
    root {app_dir}/public;
    index index.php;
    charset utf-8;
    client_max_body_size 2050m;
    server_tokens off;
    access_log {log_dir}/nginx-onion-access.log;
    error_log {log_dir}/nginx-onion-error.log warn;
    location / {{ try_files $uri $uri/ /index.php?$query_string; }}
    location = /search/message {{
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME {app_dir}/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_buffering off;
        fastcgi_read_timeout 720s;
        fastcgi_send_timeout 720s;
        gzip off;
    }}
    location = /index.php {{
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME {app_dir}/public/index.php;
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_read_timeout 720s;
    }}
    location ~ \\.php(?:/|$) {{ return 404; }}
    location ~ /\\.(?!well-known(?:/|$)) {{ deny all; }}
}}
"""
    text=text.rstrip()+"\n"+block
st=os.stat(path,follow_symlinks=False)
fd,tmp=tempfile.mkstemp(prefix=".ksan-vhost-",dir=os.path.dirname(path))
try:
    with os.fdopen(fd,"w",encoding="utf-8") as f: f.write(text); f.flush(); os.fsync(f.fileno())
    os.chmod(tmp,st.st_mode&0o777); os.chown(tmp,st.st_uid,st.st_gid); os.replace(tmp,path)
finally:
    if os.path.exists(tmp): os.unlink(tmp)
PYONION
  nginx -t || die "Nginx отклонил привязку Onion-домена; проверьте $site."
  systemctl reload nginx
}

persist_onion_domain(){
  local onion="${KSAN_ONION_DOMAIN:-}" old_onion="" current_url=""
  [[ "$onion" =~ ^[a-z2-7]{56}\.onion$ ]] || die "Невозможно сохранить некорректный Onion-домен."
  if [[ -f "$STATE_DIR/install.json" ]]; then
    old_onion="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("onion_domain",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
  fi
  if [[ -f "$APP_DIR/.env" ]]; then
    current_url="$(sed -n 's/^KSAN_ONION_URL=//p' "$APP_DIR/.env" | head -n1 | sed -E 's/^["'"'"']//; s/["'"'"']$//')"
    set_env "$APP_DIR/.env" KSAN_ONION_DOMAIN "$onion"
    if [[ -z "$current_url" || "$current_url" == "http://$old_onion" || "$current_url" == "https://$old_onion" ]]; then
      set_env "$APP_DIR/.env" KSAN_ONION_URL "http://$onion"
    fi
    php_app artisan config:clear >/dev/null
    php_app artisan config:cache >/dev/null
  fi
  if [[ -f "$STATE_DIR/install.json" ]]; then
    python3 - "$STATE_DIR/install.json" "$onion" <<'PYONSTATE'
import json,os,sys,tempfile
path,onion=sys.argv[1:3]
with open(path,encoding="utf-8") as f: data=json.load(f)
data["onion_domain"]=onion
fd,tmp=tempfile.mkstemp(prefix=".install-state-",dir=os.path.dirname(path))
try:
    with os.fdopen(fd,"w",encoding="utf-8") as f: json.dump(data,f,ensure_ascii=False); f.write("\n"); f.flush(); os.fsync(f.fileno())
    os.chmod(tmp,0o600); os.chown(tmp,0,0); os.replace(tmp,path)
finally:
    if os.path.exists(tmp): os.unlink(tmp)
PYONSTATE
  fi
}


remove_tor_stack(){
  # Reused host Tor is never stopped. Remove only the KSAN-marked hidden-service
  # stanza and its dedicated key directory, preserving every other Tor service.
  if [[ -f "$ETC_DIR/tor-reused.managed" ]]; then
    local reused_service reused_user reused_dir reused_backup remove_hs_safe=false
    if systemctl is-active --quiet tor@default.service 2>/dev/null; then reused_service="tor@default.service"
    elif systemctl is-active --quiet tor.service 2>/dev/null; then reused_service="tor.service"
    else reused_service=""; fi
    reused_user="$(systemctl show -p User --value "$reused_service" 2>/dev/null || true)"
    if [[ -z "$reused_user" && -n "$reused_service" ]]; then
      local reused_pid
      reused_pid="$(ss -H -ltnp 2>/dev/null | awk '$4 ~ /:9050$/ {if (match($0,/pid=[0-9]+/)) {print substr($0,RSTART+4,RLENGTH-4); exit}}')"
      [[ "$reused_pid" =~ ^[0-9]+$ ]] && reused_user="$(ps -o user= -p "$reused_pid" | xargs)"
    fi
    reused_dir="/var/lib/tor/ksan-hidden-service"
    if [[ -f /etc/tor/torrc && ! -L /etc/tor/torrc ]]; then
      remove_hs_safe=true
      if grep -q '^# BEGIN KSAN MANAGED HIDDEN SERVICE$' /etc/tor/torrc; then
        reused_backup="/etc/tor/torrc.ksan-remove-backup-$(date +%Y%m%d%H%M%S)"
        cp -a /etc/tor/torrc "$reused_backup"
        python3 - /etc/tor/torrc <<'PYTORREMOVE'
import pathlib,re,sys
p=pathlib.Path(sys.argv[1]); s=p.read_text(encoding="utf-8")
s2,n=re.subn(r"(?ms)^# BEGIN KSAN MANAGED HIDDEN SERVICE\s*\n.*?^# END KSAN MANAGED HIDDEN SERVICE\s*\n?","",s)
if n!=1: raise SystemExit("Expected exactly one KSAN Tor stanza; torrc unchanged.")
p.write_text(s2,encoding="utf-8")
PYTORREMOVE
        if tor --verify-config -f /etc/tor/torrc >/dev/null; then
          if [[ -n "$reused_service" ]] && systemctl kill --signal=HUP --kill-whom=main "$reused_service"; then
            remove_hs_safe=true
          else
            remove_hs_safe=false
            say "Tor stanza удалён из файла, но HUP не подтверждён; каталог ключей оставлен для безопасности."
          fi
        else
          cp -a "$reused_backup" /etc/tor/torrc
          remove_hs_safe=false
          say "Не удалось удалить Tor stanza KSAN: исходный torrc восстановлен из $reused_backup."
        fi
      elif grep -Fq "HiddenServiceDir $reused_dir" /etc/tor/torrc; then
        remove_hs_safe=false
        say "Каталог $reused_dir используется немаркированной конфигурацией Tor; не удаляю его автоматически."
      fi
    fi
    if [[ "$remove_hs_safe" == true && "$reused_dir" == /var/lib/tor/ksan-hidden-service && -d "$reused_dir" && ! -L "$reused_dir" ]]; then
      if [[ -n "$reused_user" && "$(stat -c '%U' "$reused_dir")" == "$reused_user" ]]; then
        rm -rf -- "$reused_dir"
      else
        say "Каталог ключей $reused_dir не удалён: владелец не совпадает с пользователем Tor; проверьте вручную."
      fi
    fi
  fi
  if [[ -f "$ETC_DIR/tor-instance.managed" ]]; then
    systemctl disable --now "tor@$TOR_INSTANCE.service" 2>/dev/null || true
    rm -f "/etc/tor/instances/$TOR_INSTANCE/torrc"
    rmdir "/etc/tor/instances/$TOR_INSTANCE" 2>/dev/null || true
    rm -rf "/var/lib/tor-instances/$TOR_INSTANCE"
    local entry home user
    entry="$(getent passwd "_tor-$TOR_INSTANCE" || true)"
    if [[ -n "$entry" ]]; then
      home="$(printf '%s' "$entry" | cut -d: -f6)"; user="$(printf '%s' "$entry" | cut -d: -f1)"
      if [[ "$home" == "/var/lib/tor-instances/$TOR_INSTANCE" && "$user" == "_tor-$TOR_INSTANCE" ]]; then userdel "$user" 2>/dev/null || true; groupdel "$user" 2>/dev/null || true; fi
    fi
  fi
  rm -f "$ETC_DIR/tor-socksports.conf" "$ETC_DIR/tor-instance.managed" "$ETC_DIR/tor-reused.managed" "$ETC_DIR/tor-hidden-service.fingerprint"
  rm -rf "$ETC_DIR/torsocks"
  for port in $(seq "$TOR_PORT_FIRST" "$TOR_PORT_LAST"); do rm -f "/usr/local/bin/ksan-torsocks-$port"; done
  systemctl daemon-reload
}

tor_nginx_domain_conflict_check(){
  local domain="$1" dump_file
  command -v nginx >/dev/null 2>&1 || return 0
  dump_file="$(mktemp /tmp/ksan-nginx-dump.XXXXXX)"
  if ! nginx -T >"$dump_file" 2>/dev/null; then
    rm -f "$dump_file"
    die "Не удалось прочитать активную конфигурацию Nginx для проверки домена."
  fi
  if ! python3 - "$domain" "$NGINX_SITE" "$dump_file" <<'PYNGINXDOMAIN'
import os,re,shlex,sys
domain,target,dump=sys.argv[1:4]
target=os.path.realpath(target)
try:
    own_managed=os.path.isfile(target) and '# KSAN-MANAGER managed file' in open(target,encoding='utf-8',errors='replace').read(4096)
except OSError:
    own_managed=False
source=''
pending=''
conflicts=[]
with open(dump,encoding='utf-8',errors='replace') as stream:
    for raw in stream:
        header=re.match(r'^# configuration file (.+):\s*$',raw.rstrip('\r\n'))
        if header:
            source=os.path.realpath(header.group(1))
            pending=''
            continue
        line=re.sub(r'\s+#.*$','',raw).strip()
        if not line:
            continue
        if pending:
            pending+=' '+line
        elif re.search(r'(^|\s)server_name\s+',line):
            pending=line
        if pending and ';' in pending:
            match=re.search(r'(?:^|\s)server_name\s+([^;]+);',pending)
            if match:
                try:
                    names=[x.strip('"\'') for x in shlex.split(match.group(1))]
                except ValueError:
                    names=match.group(1).split()
                if domain in names:
                    if source==target and own_managed:
                        pass
                    else:
                        conflicts.append(source or '<unknown>')
            pending=''
if conflicts:
    print('CONFLICT: '+domain+' уже объявлен в стороннем Nginx vhost: '+', '.join(sorted(set(conflicts))),file=sys.stderr)
    raise SystemExit(1)
print('OK: '+domain+' не занят сторонним vhost; собственный KSAN vhost разрешён.')
PYNGINXDOMAIN
  then
    rm -f "$dump_file"
    die "Домен занят сторонним Nginx vhost. Существующий сайт не изменён."
  fi
  rm -f "$dump_file"
}

install_cmd(){
  need_root
  [[ -f "$APP_DIR/.env" && -f "$APP_DIR/artisan" ]] || die "KSAN не установлен"
  check_os
  check_tor_ports_free
  apt-get update
  apt-get -s --no-upgrade install tor torsocks
  if [[ "$TOR_MODE" == reuse ]]; then
    confirm "Использовать существующий Tor и создать только torsocks-профили KSAN? Tor config/service останутся без изменений." || die "Настройка Tor отменена"
  else
    confirm "Установить Tor/torsocks и создать отдельный instance KSAN на 9050–9060?" || die "Установка Tor отменена"
  fi
  NEEDRESTART_MODE=l apt-get --no-upgrade install -y tor torsocks
  install_tor_stack
  ensure_ksan_hidden_service
  bind_ksan_onion_to_nginx
  persist_onion_domain
  set_env_missing "$APP_DIR/.env" AI_PROXY "socks5h://127.0.0.1:9057"
  set_env_missing "$APP_DIR/.env" KSAN_PARSER_PROXY "socks5h://127.0.0.1:9055"
  set_env_missing "$APP_DIR/.env" KSAN_PARSER_ALLOW_DIRECT false
  set_env_missing "$APP_DIR/.env" KSAN_CAPTCHA_PROXY "socks5h://127.0.0.1:9053"
  set_env_missing "$APP_DIR/.env" KSAN_CAPTCHA_ALLOW_DIRECT false
  set_env_missing "$APP_DIR/.env" KSAN_LINK_PROXY_FIRST 9050
  set_env_missing "$APP_DIR/.env" KSAN_LINK_PROXY_LAST 9060
  php_app artisan config:clear
  php_app artisan config:cache
  say "Tor/torsocks готовы. Прокси KSAN назначены: AI=9057, parser=9055, CAPTCHA=9053, link-check=9050–9060."
}

tor_status_cmd(){
  need_root
  if [[ -f "$ETC_DIR/tor-reused.managed" ]]; then
    echo "Tor mode: reused existing instance (KSAN will not stop it)"
    systemctl status tor@default.service --no-pager || true
    pgrep -a -x tor || true
  else
    echo "Tor mode: dedicated KSAN instance"
    systemctl status "tor@$TOR_INSTANCE.service" --no-pager || true
  fi
  echo "SOCKS listeners (expected 9050–9060):"
  ss -lntp | awk 'NR==1 || /:905[0-9]([[:space:]]|$)|:9060([[:space:]]|$)/'
  if [[ -f "$STATE_DIR/install.json" ]]; then
    local onion_status
    onion_status="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("onion_domain",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
    [[ -z "$onion_status" ]] || echo "KSAN Onion: http://$onion_status"
  fi
  command -v torsocks || true
}

tor_onion_cmd(){
  need_root
  [[ -f "$APP_DIR/.env" && -f "$APP_DIR/artisan" ]] || die "KSAN не установлен"
  ensure_ksan_hidden_service
  bind_ksan_onion_to_nginx
  persist_onion_domain
  say "Onion-домен KSAN активен: $KSAN_ONION_DOMAIN"
}

tor_test_cmd(){
  need_root
  command -v torsocks >/dev/null || die "torsocks не установлен"
  [[ -d "$ETC_DIR/torsocks" ]] || die "Профили torsocks KSAN не созданы. Выполните ksan-manager tor-install."
  local port
  for ((port=TOR_PORT_FIRST; port<=TOR_PORT_LAST; port++)); do
    verify_tor_port "$port" || die "Порт $port не подтвердил IsTor=true после ${KSAN_TOR_CHECK_ATTEMPTS:-5} попыток"
  done
}

# Read secrets without echo and keep them out of argv/process listings.
read_secret(){
  local prompt="$1" value confirm_value
  while true; do
    read -r -s -p "$prompt: " value; printf '\n'
    if [[ -z "$value" ]]; then REPLY=""; return 0; fi
    read -r -s -p "Повторите значение: " confirm_value; printf '\n'
    if [[ "$value" == "$confirm_value" ]]; then REPLY="$value"; unset confirm_value; return 0; fi
    unset value confirm_value
    say "Значения не совпадают. Повторите ввод."
  done
}
ask_default(){
  local prompt="$1" default="$2" value
  read -r -p "$prompt [$default]: " value
  REPLY="${value:-$default}"
}
setup_credentials_wizard(){
  local env_file="$APP_DIR/.env" provider endpoint model_default key captcha_key answer base
  [[ "$KSAN_ENV_CACHE_FILE" == "$env_file" ]] || load_env_cache "$env_file"
  say "Проверка настроек Вексы и CAPTCHA в .env"
  if [[ -f "$env_file" ]] && env_has "$env_file" AI_PROVIDER; then
    AI_PROVIDER_VALUE="$(env_get "$env_file" AI_PROVIDER)"
    [[ -n "$AI_PROVIDER_VALUE" ]] || AI_PROVIDER_VALUE=venice
    say "Провайдер Вексы взят из .env; повторный запрос пропущен."
  elif [[ -f "$env_file" ]] && { env_has "$env_file" AI_API_KEY || env_has "$env_file" AI_MODEL || env_has "$env_file" AI_ENDPOINT || env_has "$env_file" AI_BASE_URL || env_has "$env_file" VENICE_API_KEY || env_has "$env_file" VENICE_MODEL; }; then
    local saved_endpoint
    saved_endpoint="$(env_get "$env_file" AI_ENDPOINT)"
    [[ -n "$saved_endpoint" ]] || saved_endpoint="$(env_get "$env_file" AI_BASE_URL)"
    if [[ "$saved_endpoint" == *venice.ai* ]] || env_has "$env_file" VENICE_API_KEY || env_has "$env_file" VENICE_MODEL; then
      AI_PROVIDER_VALUE=venice
    elif [[ -z "$saved_endpoint" ]]; then
      AI_PROVIDER_VALUE=venice
    elif [[ "$saved_endpoint" == *127.0.0.1* || "$saved_endpoint" == *localhost* ]]; then
      AI_PROVIDER_VALUE=local
    else
      AI_PROVIDER_VALUE=compatible
    fi
    say "Провайдер определён по сохранённым AI-настройкам .env; повторный вопрос пропущен: $AI_PROVIDER_VALUE."
  else
    echo "Выберите провайдера: 1) Venice  2) OpenAI-compatible  3) Local OpenAI-compatible"
    ask_default "Провайдер (1/2/3)" "1"
    case "$REPLY" in 1) AI_PROVIDER_VALUE=venice;; 2) AI_PROVIDER_VALUE=compatible;; 3) AI_PROVIDER_VALUE=local;; *) die "Выберите 1, 2 или 3.";; esac
  fi

  case "$AI_PROVIDER_VALUE" in
    venice) model_default="abliteration-abliterated-model-large-v2"; base="https://api.venice.ai/api/v1";;
    compatible) model_default="gpt-4o-mini"; base="https://api.openai.com/v1";;
    local) model_default="local-model"; base="http://127.0.0.1:8001/v1";;
    *) die "В .env указан неизвестный AI_PROVIDER=$AI_PROVIDER_VALUE. Допустимо venice, compatible или local.";;
  esac

  if [[ -f "$env_file" ]] && env_has "$env_file" AI_ENDPOINT && [[ -n "$(env_get "$env_file" AI_ENDPOINT)" ]]; then
    AI_ENDPOINT_VALUE="$(env_get "$env_file" AI_ENDPOINT)"
  elif [[ -f "$env_file" ]] && env_has "$env_file" AI_BASE_URL && [[ -n "$(env_get "$env_file" AI_BASE_URL)" ]]; then
    base="$(env_get "$env_file" AI_BASE_URL)"
    if [[ "$base" == */chat/completions ]]; then AI_ENDPOINT_VALUE="$base"; else AI_ENDPOINT_VALUE="${base%/}/chat/completions"; fi
  elif [[ "$AI_PROVIDER_VALUE" == compatible || "$AI_PROVIDER_VALUE" == local ]]; then
    ask_default "Полный API endpoint" "$base/chat/completions"
    AI_ENDPOINT_VALUE="$REPLY"
  else
    AI_ENDPOINT_VALUE="$base/chat/completions"
  fi
  [[ "$AI_ENDPOINT_VALUE" =~ ^https?://[^[:space:]]+/chat/completions/?$ ]] || die "AI_ENDPOINT в .env должен быть полным URL /chat/completions."
  if [[ "$AI_PROVIDER_VALUE" != local && "$AI_ENDPOINT_VALUE" != https://* ]]; then die "Для внешнего AI-провайдера требуется HTTPS endpoint."; fi

  if [[ -f "$env_file" ]] && env_has "$env_file" AI_MODEL; then
    AI_MODEL_VALUE="$(env_get "$env_file" AI_MODEL)"
    [[ -n "$AI_MODEL_VALUE" ]] || AI_MODEL_VALUE="$(env_get "$env_file" VENICE_MODEL)"
    [[ -n "$AI_MODEL_VALUE" ]] || AI_MODEL_VALUE="$model_default"
    say "Модель Вексы взята из .env; повторный запрос пропущен."
  elif [[ -f "$env_file" ]] && env_has "$env_file" VENICE_MODEL; then
    AI_MODEL_VALUE="$(env_get "$env_file" VENICE_MODEL)"
    [[ -n "$AI_MODEL_VALUE" ]] || AI_MODEL_VALUE="$model_default"
    say "Используется сохранённый совместимый VENICE_MODEL; повторный запрос пропущен."
  else
    ask_default "Название модели Вексы" "$model_default"
    AI_MODEL_VALUE="$REPLY"
  fi
  [[ -n "$AI_MODEL_VALUE" && "$AI_MODEL_VALUE" != *$'\n'* ]] || die "Название модели не может быть пустым."

  if [[ -f "$env_file" ]] && env_has "$env_file" AI_API_KEY; then
    AI_API_KEY_VALUE="$(env_get "$env_file" AI_API_KEY)"
    say "AI_API_KEY найден в .env; повторный запрос ключа пропущен."
  elif [[ -f "$env_file" ]] && env_has "$env_file" VENICE_API_KEY && [[ "$AI_PROVIDER_VALUE" == venice ]]; then
    AI_API_KEY_VALUE="$(env_get "$env_file" VENICE_API_KEY)"
    say "Используется сохранённый совместимый VENICE_API_KEY; повторный запрос пропущен."
  else
    read_secret "API key провайдера"; AI_API_KEY_VALUE="$REPLY"
  fi
  if [[ -f "$env_file" ]] && env_has "$env_file" AI_PROXY; then
    AI_PROXY_VALUE="$(env_get "$env_file" AI_PROXY)"
    say "AI_PROXY взят из .env; повторный запрос прокси пропущен."
  elif [[ "$AI_PROVIDER_VALUE" == local ]]; then
    AI_PROXY_VALUE=""
  else
    AI_PROXY_VALUE="socks5h://127.0.0.1:9057"
  fi

  if [[ -f "$env_file" ]] && env_has "$env_file" KSAN_RUCAPTCHA_KEY; then
    RUCAPTCHA_KEY_VALUE="$(env_get "$env_file" KSAN_RUCAPTCHA_KEY)"
    say "KSAN_RUCAPTCHA_KEY найден в .env; повторный запрос пропущен."
  else
    say "RuCaptcha можно подключить сейчас или позднее в административной панели."
    read -r -p "Настроить RuCaptcha сейчас? [y/N]: " answer
    if [[ "$answer" =~ ^([yY]|yes|YES)$ ]]; then
      read_secret "RuCaptcha API key"; RUCAPTCHA_KEY_VALUE="$REPLY"
    else
      RUCAPTCHA_KEY_VALUE=""
    fi
  fi

  local key default
  for spec in "AI_CONNECT_TIMEOUT:25" "AI_TIMEOUT:240" "KSAN_CAPTCHA_SOLVE_TIMEOUT:180" "KSAN_CAPTCHA_CREATE_ATTEMPTS:3" "KSAN_CAPTCHA_POLL_ATTEMPTS:3" "KSAN_CAPTCHA_POLL_INTERVAL:5"; do
    key="${spec%%:*}"; default="${spec#*:}"
    if [[ -f "$env_file" ]] && env_has "$env_file" "$key"; then
      REPLY="$(env_get "$env_file" "$key")"
      [[ -n "$REPLY" ]] || REPLY="$default"
    else
      case "$key" in
        AI_CONNECT_TIMEOUT) ask_default "AI connect timeout, секунд" "$default";;
        AI_TIMEOUT) ask_default "AI request timeout, секунд" "$default";;
        KSAN_CAPTCHA_SOLVE_TIMEOUT) ask_default "Время решения CAPTCHA, секунд" "$default";;
        KSAN_CAPTCHA_CREATE_ATTEMPTS) ask_default "Попыток создания CAPTCHA" "$default";;
        KSAN_CAPTCHA_POLL_ATTEMPTS) ask_default "Попыток опроса CAPTCHA" "$default";;
        KSAN_CAPTCHA_POLL_INTERVAL) ask_default "Интервал опроса CAPTCHA, секунд" "$default";;
      esac
    fi
    case "$key" in
      AI_CONNECT_TIMEOUT) AI_CONNECT_TIMEOUT_VALUE="$REPLY"; [[ "$REPLY" =~ ^[1-9][0-9]{0,2}$ ]] && ((REPLY<=120)) || die "AI connect timeout должен быть 1–120 секунд.";;
      AI_TIMEOUT) AI_TIMEOUT_VALUE="$REPLY"; [[ "$REPLY" =~ ^[1-9][0-9]{0,2}$ ]] && ((REPLY<=600)) || die "AI timeout должен быть 1–600 секунд.";;
      KSAN_CAPTCHA_SOLVE_TIMEOUT) CAPTCHA_SOLVE_TIMEOUT_VALUE="$REPLY"; [[ "$REPLY" =~ ^[1-9][0-9]{0,3}$ ]] && ((REPLY<=900)) || die "CAPTCHA timeout должен быть 1–900 секунд.";;
      KSAN_CAPTCHA_CREATE_ATTEMPTS) CAPTCHA_CREATE_ATTEMPTS_VALUE="$REPLY"; [[ "$REPLY" =~ ^[1-5]$ ]] || die "Допустимо 1–5 попыток.";;
      KSAN_CAPTCHA_POLL_ATTEMPTS) CAPTCHA_POLL_ATTEMPTS_VALUE="$REPLY"; [[ "$REPLY" =~ ^(10|[1-9])$ ]] || die "Допустимо 1–10 попыток.";;
      KSAN_CAPTCHA_POLL_INTERVAL) CAPTCHA_POLL_INTERVAL_VALUE="$REPLY"; [[ "$REPLY" =~ ^[1-9][0-9]?$ ]] && ((REPLY<=30)) || die "Интервал должен быть 1–30 секунд.";;
    esac
  done
  say "Настройки .env прочитаны. Уже заданные ключи и прокси повторно не запрашивались."
}

set_env(){
  local file="$1" key="$2" value="$3"
  [[ "$key" =~ ^[A-Z_][A-Z0-9_]*$ ]] || die "Недопустимый ключ ENV"
  [[ "$value" != *$'\n'* && "$value" != *$'\r'* ]] || die "Перенос строки в ENV запрещён"
  # Python reads the value from stdin, not argv, so API secrets do not appear in ps output.
  printf '%s' "$value" | python3 -c '
import os,sys,tempfile
path,key=sys.argv[1:3]; value=sys.stdin.read()
if "\n" in value or "\r" in value: raise SystemExit("newline in env value")
try:
    with open(path,"r",encoding="utf-8") as f: lines=f.read().splitlines()
except FileNotFoundError: lines=[]
simple=bool(value) and all(c.isalnum() or c in "._/:@+-" for c in value)
encoded=value if simple else chr(34)+value.replace(chr(92),chr(92)*2).replace(chr(34),chr(92)+chr(34))+chr(34)
new=[]; done=False
for line in lines:
    if line.startswith(key+"="):
        if not done: new.append(key+"="+encoded); done=True
    else: new.append(line)
if not done: new.append(key+"="+encoded)
mode=0o600
try: mode=os.stat(path,follow_symlinks=False).st_mode & 0o777
except FileNotFoundError: pass
fd,tmp=tempfile.mkstemp(prefix=".env-ksan-",dir=os.path.dirname(path) or ".")
try:
    with os.fdopen(fd,"w",encoding="utf-8") as f: f.write("\n".join(new)+"\n"); f.flush(); os.fsync(f.fileno())
    os.chmod(tmp,mode)
    os.chown(tmp,os.getuid(),os.getgid())
    os.replace(tmp,path)
finally:
    if os.path.exists(tmp): os.unlink(tmp)
' "$file" "$key"
  chown "$APP_USER:$APP_GROUP" "$file"; chmod 0600 "$file"
}


declare -gA KSAN_ENV_CACHE=()
KSAN_ENV_CACHE_FILE=""

load_env_cache(){
  local file="$1" key encoded
  KSAN_ENV_CACHE=()
  KSAN_ENV_CACHE_FILE="$file"
  [[ -f "$file" && ! -L "$file" ]] || return 0
  while IFS=$'\t' read -r key encoded; do
    [[ "$key" =~ ^[A-Z_][A-Z0-9_]*$ ]] || continue
    KSAN_ENV_CACHE["$key"]="$(printf '%s' "$encoded" | base64 -d 2>/dev/null || true)"
  done < <(python3 - "$file" <<'PYENVCACHE'
import ast,base64,re,sys
path=sys.argv[1]; values={}
for line in open(path,encoding="utf-8"):
    m=re.match(r"^\s*(?:export\s+)?([A-Z_][A-Z0-9_]*)\s*=(.*)$",line.rstrip("\r\n"))
    if not m: continue
    key,raw=m.group(1),m.group(2).strip()
    if raw.startswith(("'",'"')):
        q=raw[0]; escaped=False; end=None
        for i,ch in enumerate(raw[1:],1):
            if ch==q and not escaped: end=i; break
            if ch=="\\" and not escaped: escaped=True
            else: escaped=False
        token=raw[:end+1] if end is not None else raw
        try: value=ast.literal_eval(token)
        except Exception: value=token[1:-1] if len(token)>=2 else ""
    else: value=re.split(r"\s+#",raw,maxsplit=1)[0].strip()
    values[key]=str(value)
for key,value in values.items():
    print(key+"\t"+base64.b64encode(value.encode()).decode())
PYENVCACHE
)
}

env_has(){
  local file="$1" key="$2"
  [[ "$file" == "$KSAN_ENV_CACHE_FILE" ]] || load_env_cache "$file"
  [[ ${KSAN_ENV_CACHE[$key]+present} ]]
}

env_get(){
  local file="$1" key="$2"
  [[ "$file" == "$KSAN_ENV_CACHE_FILE" ]] || load_env_cache "$file"
  [[ ${KSAN_ENV_CACHE[$key]+present} ]] || return 0
  printf '%s' "${KSAN_ENV_CACHE[$key]}"
}

set_env_missing(){
  local file="$1" key="$2" value="$3"
  if env_has "$file" "$key"; then
    return 0
  fi
  set_env "$file" "$key" "$value"
}

# ZIP без записей каталогов и umask 077 оставляют tests доступным только root.
ksan_test_access(){
  local base="$1" dir
  for dir in "$base/tests" "$base/tests/ksan"; do
    [[ ! -L "$dir" ]] || die "Недопустимая ссылка: $dir"
    [[ -d "$dir" ]] || return 0
    chgrp "$APP_GROUP" "$dir"
    chmod g+rx "$dir"
  done
}

normalize_vendor_permissions(){
  local vendor="$APP_DIR/vendor"
  # rsync -a can copy mktemp's 0700 mode onto the application root.
  chown "$APP_USER:$APP_GROUP" "$APP_DIR"
  chmod 0750 "$APP_DIR"
  [[ -d "$vendor" && ! -L "$vendor" ]] || die "Не найден обычный каталог Composer vendor: $vendor. Обновление остановлено до maintenance."
  # Composer and Laravel Dotenv are executed as www-data. Existing vendor trees
  # may have been created by root or another account; repair ownership before
  # taking the application offline, without following symlinks.
  chown -hR "$APP_USER:$APP_GROUP" "$vendor"
  find "$vendor" -xdev -type d -exec chmod u+rwx {} +
  find "$vendor" -xdev -type f -exec chmod u+rw {} +
  [[ -x "$APP_DIR" && -x "$vendor" && -r "$vendor/autoload.php" && -w "$vendor" ]] || die "Composer vendor недоступен для $APP_USER после нормализации прав: $vendor"
  runuser -u "$APP_USER" -- test -x "$APP_DIR" || die "Пользователь $APP_USER не может пройти в корень приложения $APP_DIR. Обновление остановлено до maintenance."
  runuser -u "$APP_USER" -- test -x "$vendor" || die "Пользователь $APP_USER не может пройти в vendor. Обновление остановлено до maintenance."
  runuser -u "$APP_USER" -- test -r "$vendor/autoload.php" || die "Пользователь $APP_USER не может прочитать vendor/autoload.php. Обновление остановлено до maintenance."
  runuser -u "$APP_USER" -- test -w "$vendor" || die "Пользователь $APP_USER не может записывать в vendor. Обновление остановлено до maintenance."
  say "Composer vendor проверен: владелец $APP_USER, чтение/запись подтверждены."
}

migrate_browser_window_defaults(){
  local env_file="$APP_DIR/.env"
  [[ -f "$env_file" ]] || return 0
  python3 - "$env_file" <<'PYWINDOW'
from pathlib import Path
import re,sys
p=Path(sys.argv[1]); text=p.read_text(encoding='utf-8')
def value(key):
 m=re.search(rf'(?m)^{key}=(.*)$',text)
 return m.group(1).strip() if m else None
# Migrate only the exact old installer defaults; customized values are untouched.
if value('KSAN_PARSER_WINDOW_WIDTH')=='800' and value('KSAN_PARSER_WINDOW_HEIGHT')=='600':
 text=re.sub(r'(?m)^KSAN_PARSER_WINDOW_WIDTH=.*$', 'KSAN_PARSER_WINDOW_WIDTH=1600', text)
 text=re.sub(r'(?m)^KSAN_PARSER_WINDOW_HEIGHT=.*$', 'KSAN_PARSER_WINDOW_HEIGHT=950', text)
 p.write_text(text,encoding='utf-8')
 print('Стандартный размер Chrome обновлён с 800x600 до 1600x950; пользовательские размеры не затронуты.')
else:
 print('Пользовательские размеры Chrome сохранены.')
PYWINDOW
}

migrate_domain_timeout_defaults(){
  local env_file="$APP_DIR/.env"
  [[ -f "$env_file" ]] || return 0
  python3 - "$env_file" <<'PYDOMAIN'
from pathlib import Path
import re,sys
p=Path(sys.argv[1]); text=p.read_text(encoding='utf-8')
def value(key):
 m=re.search(rf'(?m)^{key}=(.*)$',text)
 return m.group(1).strip() if m else None
# Migrate only the exact old stock pair; any custom value is preserved.
if value('KSAN_PARSER_DOMAIN_CONNECT_TIMEOUT')=='15' and value('KSAN_PARSER_DOMAIN_TIMEOUT')=='30':
 text=re.sub(r'(?m)^KSAN_PARSER_DOMAIN_CONNECT_TIMEOUT=.*$', 'KSAN_PARSER_DOMAIN_CONNECT_TIMEOUT=25', text)
 text=re.sub(r'(?m)^KSAN_PARSER_DOMAIN_TIMEOUT=.*$', 'KSAN_PARSER_DOMAIN_TIMEOUT=60', text)
 p.write_text(text,encoding='utf-8')
 print('Стандартные тайм-ауты домена обновлены с 15/30 до 25/60 секунд; пользовательские значения не затронуты.')
else:
 print('Пользовательские тайм-ауты домена сохранены.')
PYDOMAIN
}

validate_env_before_composer(){
  local env_file="$APP_DIR/.env" example_file="$APP_DIR/.env.ksan.example" output=""
  [[ -f "$env_file" && ! -L "$env_file" ]] || die "Перед Composer отсутствует обычный .env."
  python3 - "$env_file" "$example_file" <<'PYDOTENV' || die "Проверка dotenv завершилась ошибкой. Исправьте указанные строки до запуска Composer."
import pathlib,re,sys
def check(path):
    p=pathlib.Path(path)
    if not p.is_file(): return
    for number,line in enumerate(p.read_text(encoding="utf-8").splitlines(),1):
        s=line.strip()
        if not s or s.startswith("#"): continue
        if s.startswith("export "): s=s[7:].lstrip()
        m=re.match(r"^([A-Za-z_][A-Za-z0-9_]*)\s*=(.*)$",s)
        if not m:
            raise SystemExit(f"{p.name}:{number}: некорректное присваивание ENV.")
        key,value=m.group(1),m.group(2).strip()
        if not value: continue
        if value[0] in ("'",'"'):
            quote=value[0]; escaped=False; closing=None
            for i,ch in enumerate(value[1:],1):
                if quote=='"' and ch=="\\" and not escaped:
                    escaped=True; continue
                if ch==quote and not escaped:
                    closing=i; break
                escaped=False
            if closing is None:
                raise SystemExit(f"{p.name}:{number}: незакрытая кавычка в {key}.")
            tail=value[closing+1:].strip()
            if tail and not tail.startswith("#"):
                raise SystemExit(f"{p.name}:{number}: лишние символы после значения {key}.")
        else:
            unquoted=re.split(r"\s+#",value,maxsplit=1)[0].rstrip()
            if re.search(r"\s",unquoted):
                raise SystemExit(f"{p.name}:{number}: значение {key} содержит пробелы без кавычек.")
check(sys.argv[1])
check(sys.argv[2])
PYDOTENV
  if [[ -f "$APP_DIR/vendor/autoload.php" ]]; then
    output="$(runuser -u "$APP_USER" -- env KSAN_APP_DIR="$APP_DIR" "$PHP_BIN" -r '
      $root=getenv("KSAN_APP_DIR");
      require $root."/vendor/autoload.php";
      if (!class_exists("Dotenv\\Dotenv")) { echo "DOTENV_CLASS_UNAVAILABLE"; exit(0); }
      try { \Dotenv\Dotenv::parse(file_get_contents($root."/.env")); echo "DOTENV_OK"; }
      catch (Throwable $e) { fwrite(STDERR,"DOTENV_REJECTED ".get_class($e)); exit(2); }
    ' 2>&1)" || die "Laravel Dotenv отклонил .env ($output). Composer не запускается."
    [[ "$output" == *DOTENV_OK* || "$output" == *DOTENV_CLASS_UNAVAILABLE* ]] || die "Не удалось подтвердить корректность Laravel Dotenv."
  fi
  say "Проверка .env завершена до Composer; значения секретов не выводились."
}

set_env_install(){
  local file="$1" key="$2" value="$3"
  if [[ "${RESUME_INSTALL:-false}" == true ]]; then
    set_env_missing "$file" "$key" "$value"
  else
    set_env "$file" "$key" "$value"
  fi
}

merge_env_missing(){
  local env_file="$1" example_file="$2"
  [[ -f "$env_file" && -f "$example_file" ]] || die "Нужны существующие .env и .env.ksan.example для merge"
  [[ ! -L "$env_file" && ! -L "$example_file" ]] || die "ENV-файл не должен быть символической ссылкой."
  python3 - "$env_file" "$example_file" <<'PYENV'
import os,re,sys,tempfile
path,example=sys.argv[1:3]
with open(path,encoding='utf-8') as f: original=f.read().splitlines()
with open(example,encoding='utf-8') as f: template=f.read().splitlines()
key_re=re.compile(r'^\s*(?:export\s+)?([A-Z_][A-Z0-9_]*)\s*=')
# Repair only the exact invalid default shipped by the previous KSAN bundle.
# Never rewrite a customized value.
rates_default='{amount} {from} ≈ {value} {to}. {source}. {updated}{stale}'
repaired=0
for i,line in enumerate(original):
    if line.startswith('KSAN_RATES_ANSWER_TEMPLATE='):
        value=line.split('=',1)[1]
        if value==rates_default:
            original[i]='KSAN_RATES_ANSWER_TEMPLATE="'+value+'"'
            repaired+=1
# Collect the Russian description attached to each key in the canonical template.
descriptions={}
for i,line in enumerate(template):
    km=key_re.match(line)
    if km and i>0 and template[i-1].startswith('# '):
        descriptions[km.group(1)]=template[i-1]
# Ensure old .env keys also receive a short Russian description, without changing their values.
current=[]; annotated=0
for line in original:
    km=key_re.match(line)
    if km and km.group(1) in descriptions:
        comment=descriptions[km.group(1)]
        if not current or current[-1] != comment:
            current.append(comment); annotated+=1
    current.append(line)
present={m.group(1) for line in current if (m:=key_re.match(line))}
blocks=[]; i=0
while i<len(template):
    m=re.match(r'^# >>> KSAN BLOCK: ([a-z0-9-]+) >>>$',template[i])
    if not m: i+=1; continue
    slug=m.group(1); j=i+1
    while j<len(template) and template[j] != f'# <<< KSAN BLOCK: {slug} <<<': j+=1
    body=template[i+1:j]
    missing=[]; pending=[]
    for line in body:
        km=key_re.match(line)
        if km:
            key=km.group(1)
            if key not in present:
                missing.extend(pending); missing.append(line); present.add(key)
            pending=[]
        elif line.startswith('#') or not line.strip():
            pending.append(line)
    if missing: blocks.append((slug,missing))
    i=j+1
out=list(current)
for slug,body in blocks:
    begin=f'# >>> KSAN BLOCK: {slug} >>>'
    finish=f'# <<< KSAN BLOCK: {slug} <<<'
    try:
        bi=out.index(begin); ei=out.index(finish,bi+1)
        out[ei:ei]=body
    except ValueError:
        if out and out[-1].strip(): out.append('')
        out.append(begin); out.extend(body); out.append(finish); out.append('')
changed=out!=original or repaired>0
if changed:
    st=os.stat(path,follow_symlinks=False)
    fd,tmp=tempfile.mkstemp(prefix='.env-merge-',dir=os.path.dirname(path) or '.')
    try:
        with os.fdopen(fd,'w',encoding='utf-8',newline='\n') as f:
            f.write('\n'.join(out).rstrip()+'\n'); f.flush(); os.fsync(f.fileno())
        os.chmod(tmp,st.st_mode&0o777); os.chown(tmp,st.st_uid,st.st_gid); os.replace(tmp,path)
    finally:
        if os.path.exists(tmp): os.unlink(tmp)
added=sum(sum(1 for line in body if key_re.match(line)) for _,body in blocks)
print(f"Добавлено новых параметров KSAN: {added}; добавлено русских описаний: {annotated}; исправлено известных некорректных dotenv-значений: {repaired}; тематических блоков: {len(blocks)}. Пользовательские значения не изменены.")

PYENV
  chown "$APP_USER:$APP_GROUP" "$env_file"; chmod 0600 "$env_file"
}

optimize_sqlite_databases(){
  local f result
  while IFS= read -r -d '' f; do
    say "Проверка целостности SQLite: $f"
    result="$(sqlite3 "$f" 'PRAGMA integrity_check;' 2>&1)" || die "SQLite integrity_check завершился ошибкой: $f: $result"
    [[ "$result" == "ok" ]] || die "SQLite повреждена: $f: $result. VACUUM отменён; восстановите backup."
    sqlite3 "$f" 'PRAGMA busy_timeout=30000; VACUUM; PRAGMA optimize;' || die "Не удалось оптимизировать SQLite: $f"
  done < <(find "$APP_DIR/database" "$APP_DIR/storage/app/private/ksan" -type f \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.db' \) -print0 2>/dev/null)
}

install_source(){
  local zip="$1" dest="$2" staging
  staging="$(mktemp -d /tmp/ksan-source.XXXXXX)"
  unzip -q "$zip" -d "$staging"
  [[ -f "$staging/ksan-install.php" && -d "$staging/app/Ksan" ]] || { rm -rf "$staging"; die "Архив не похож на полный пакет исходников KSAN"; }
  rsync -a --exclude='.env' --exclude='vendor/' --exclude='storage/' --exclude='bootstrap/cache/' "$staging/" "$dest/"
  chown "$APP_USER:$APP_GROUP" "$dest"
  chmod 0750 "$dest"
  rm -rf "$staging"
  chown -R "$APP_USER:$APP_GROUP" "$dest/app" "$dest/bootstrap" "$dest/config" "$dest/routes" "$dest/resources" "$dest/public" "$dest/database" "$dest/docs" 2>/dev/null || true
  ksan_test_access "$dest"
  chown "$APP_USER:$APP_GROUP" "$dest/ksan-install.php"
}

prepare_headed_display_access(){
  local display="$1" xauthority="$2" desktop_user="$3" home autostart xhost_output=""
  [[ "$display" =~ ^:[0-9]+(\\.[0-9]+)?$ ]] || die "Для headed не задан корректный DISPLAY."
  [[ "$xauthority" == /* && -r "$xauthority" ]] || die "Оригинальный XAUTHORITY графической сессии недоступен: $xauthority"
  command -v xhost >/dev/null 2>&1 || die "Для headed требуется xhost (пакет x11-xserver-utils)."
  command -v xset >/dev/null 2>&1 || die "Для проверки X11 требуется xset (пакет x11-xserver-utils)."
  # Grant access from the desktop user's live session using its ORIGINAL cookie.
  # Keep BROWSER_XAUTHORITY unchanged; the worker gets a separate private copy.
  if ! xhost_output="$(runuser -u "$desktop_user" -- env DISPLAY="$display" XAUTHORITY="$xauthority" xhost +SI:localuser:www-data 2>&1)"; then
    die "Не удалось разрешить локальному www-data доступ к X11 ($display) от имени $desktop_user: ${xhost_output:-нет ответа xhost}. Проверьте активную графическую сессию и её XAUTHORITY."
  fi
  home="$(getent passwd "$desktop_user" | cut -d: -f6)"
  [[ -n "$home" && -d "$home" ]] || die "Не найден HOME графического пользователя $desktop_user."
  # Copy the session cookie into www-data's private HOME. Never feed this
  # www-data-owned copy back to xhost as the desktop user.
  install -d -o www-data -g www-data -m 0700 "$HOME_DIR"
  install -o www-data -g www-data -m 0600 "$xauthority" "$HOME_DIR/.Xauthority"
  BROWSER_WORKER_XAUTHORITY="$HOME_DIR/.Xauthority"
  runuser -u www-data -- test -r "$BROWSER_WORKER_XAUTHORITY" || die "www-data не может прочитать выделенную копию XAUTHORITY."
  if ! runuser -u www-data -- env DISPLAY="$display" XAUTHORITY="$BROWSER_WORKER_XAUTHORITY" xset q >/dev/null 2>&1; then
    die "X11-доступ для www-data выдан, но подключение к дисплею не прошло проверку. DISPLAY=$display; проверьте Xwayland/XAUTHORITY."
  fi
  autostart="$home/.config/autostart"
  install -d -o "$desktop_user" -g "$(id -gn "$desktop_user")" -m 0755 "$autostart"
  cat > "$autostart/ksan-browser-xhost.desktop" <<'EOF'
[Desktop Entry]
Type=Application
Name=KSAN browser display access
Comment=Разрешить браузерным агентам KSAN подключаться к локальному X11
Exec=/usr/bin/xhost +SI:localuser:www-data
X-GNOME-Autostart-enabled=true
NoDisplay=true
EOF
  chown "$desktop_user:$(id -gn "$desktop_user")" "$autostart/ksan-browser-xhost.desktop"
  chmod 0644 "$autostart/ksan-browser-xhost.desktop"
}

install_browser_control(){
  local desktop_user="${DESKTOP_USER:-${SUDO_USER:-}}" helper_tmp sudoers_tmp
  [[ "$BROWSER_HEADLESS" == false ]] || { say "Browser Control пропущен: серверный/headless режим не требует графических компонентов."; return 0; }
  [[ -n "$desktop_user" && "$desktop_user" != root ]] || { say "ksan-browser CLI пропущен: не определён desktop-пользователь."; return 0; }
  [[ "$desktop_user" =~ ^[a-z_][a-z0-9_-]*[$]?$ ]] || die "Недопустимое имя desktop-пользователя для ksan-browser."
  id "$desktop_user" >/dev/null 2>&1 || die "Desktop-пользователь $desktop_user не существует."
  command -v visudo >/dev/null 2>&1 || die "Для безопасной регистрации ksan-browser требуется visudo."
  helper_tmp="$(mktemp)"
  sudoers_tmp="$(mktemp)"
  python3 - "$helper_tmp" "$APP_DIR" "$PHP_BIN" "$desktop_user" <<'PYBROWSER'
import json,sys
out,app_dir,php_bin,desktop_user=sys.argv[1:5]
template=r'''#!/usr/bin/env python3
import os,sys,re,pwd,glob,subprocess,shutil
APP_DIR=__APP_DIR__
PHP_BIN=__PHP_BIN__
DESKTOP_USER=__DESKTOP_USER__
HOME_DIR="/var/lib/ksan-ai"
WORKER_AUTH=HOME_DIR+"/.Xauthority"
LOG_DIR=APP_DIR+"/storage/logs"
SYSTEM_LOG_DIR="/var/log/ksan-ai"
VALID_MODES={"full","accounts","cities","districts","categories","delivery","sellers","descriptions","products"}
VALID_STEPS={"open","login","auth.check","auth.verify","cities.sync","districts.sync","categories.sync","sellers.sync","descriptions.sync","page.inspect","page.observe"}
def fail(message,code=2):
    print("[KSAN BROWSER] ERROR: "+message,file=sys.stderr);raise SystemExit(code)
def call(args,**kw):
    return subprocess.run(args,check=False,**kw)
def browser_wait(cmd, **options):
    # KSAN 37.4.7 Ctrl+C: isolate the driver, deliver cancellation to Artisan only.
    import signal
    pending = []
    def cancel(sig, frame):
        if not pending:
            pending.append(sig)
    old = {s:signal.signal(s,cancel) for s in (signal.SIGINT,signal.SIGTERM,signal.SIGHUP)}
    try:
        if pending:
            return subprocess.CompletedProcess(cmd,128+pending[0])
        with subprocess.Popen(cmd,start_new_session=True,stdin=subprocess.DEVNULL,**options) as child:
            sent=False
            while True:
                if pending and not sent:
                    child.send_signal(signal.SIGINT if pending[0]==signal.SIGINT else signal.SIGTERM)
                    sent=True
                try:
                    code=child.wait(timeout=0.15)
                    return subprocess.CompletedProcess(cmd,128-code if code<0 else code)
                except subprocess.TimeoutExpired:
                    continue
    finally:
        for sig,handler in old.items():
            signal.signal(sig,handler)
def app(args,headed=False):
    env=["env","HOME="+HOME_DIR,"USER=www-data","LOGNAME=www-data","PATH=/usr/local/bin:/usr/bin:/bin","PHPRC=/etc/ksan-ai/php/cli/php.ini","PHP_INI_SCAN_DIR=/etc/ksan-ai/php/cli/conf.d"]
    if headed:
        display,auth=prepare_x11()
        env += ["DISPLAY="+display,"XAUTHORITY="+auth]
    if headed and args[0] in ("ksan:parser:run","ksan:parser:inspect","ksan:parser:observe"):
        worker=pwd.getpwnam("www-data")
        groups=os.getgrouplist(worker.pw_name,worker.pw_gid)
        child_env=dict(item.split("=",1) for item in env[1:])
        child_env.update({"LANG":"C.UTF-8","SHELL":worker.pw_shell})
        return browser_wait([PHP_BIN,APP_DIR+"/artisan",*args],cwd=APP_DIR,
                            user=worker.pw_uid,group=worker.pw_gid,extra_groups=groups,env=child_env)
    cmd=["runuser","-u","www-data","--",*env,PHP_BIN,APP_DIR+"/artisan",*args]
    return call(cmd,cwd=APP_DIR)
def desktop_session():
    try: uid=pwd.getpwnam(DESKTOP_USER).pw_uid
    except KeyError: fail("Не найден desktop-пользователь "+DESKTOP_USER)
    p=call(["pgrep","-u",str(uid),"-f","gnome-shell|gnome-session-binary|gnome-session"],capture_output=True,text=True)
    for pid in (p.stdout or "").split():
        try:
            raw=open("/proc/"+pid+"/environ","rb").read().split(b"\0")
            values={}
            for item in raw:
                if b"=" in item:
                    k,v=item.split(b"=",1);values[k.decode(errors="ignore")]=v.decode(errors="ignore")
            display=values.get("DISPLAY","")
            auth=values.get("XAUTHORITY","")
            if not auth:
                candidates=glob.glob("/run/user/%d/.mutter-Xwaylandauth.*"%uid)+[os.path.expanduser("~"+DESKTOP_USER+"/.Xauthority")]
                auth=next((x for x in candidates if os.path.isfile(x)), "")
            if re.fullmatch(r":[0-9]+(?:\.[0-9]+)?",display) and auth and os.path.isfile(auth) and os.access(auth,os.R_OK):
                return display,auth
        except (OSError,ValueError): continue
    fail("Не найдена активная графическая сессия "+DESKTOP_USER+". Войдите в Ubuntu Desktop и запустите команду из терминала рабочего стола.")
def prepare_x11():
    display,source_auth=desktop_session()
    if not shutil.which("xhost") or not shutil.which("xset"):
        fail("Не найдены xhost/xset; установите x11-xserver-utils.")
    grant=call(["runuser","-u",DESKTOP_USER,"--","env","DISPLAY="+display,"XAUTHORITY="+source_auth,"xhost","+SI:localuser:www-data"],capture_output=True,text=True)
    if grant.returncode:
        fail("X11 не разрешил www-data: "+(grant.stderr or grant.stdout or "xhost failed").strip())
    try:
        os.makedirs(HOME_DIR,mode=0o700,exist_ok=True)
        www=pwd.getpwnam("www-data")
        os.chown(HOME_DIR,www.pw_uid,www.pw_gid);os.chmod(HOME_DIR,0o700)
        shutil.copyfile(source_auth,WORKER_AUTH)
        os.chown(WORKER_AUTH,www.pw_uid,www.pw_gid);os.chmod(WORKER_AUTH,0o600)
    except OSError as e: fail("Не удалось обновить XAUTHORITY для www-data: "+str(e))
    probe=call(["runuser","-u","www-data","--","env","DISPLAY="+display,"XAUTHORITY="+WORKER_AUTH,"xset","q"],stdout=subprocess.DEVNULL,stderr=subprocess.PIPE,text=True)
    if probe.returncode: fail("www-data не подключился к X11: "+(probe.stderr or "xset failed").strip())
    return display,WORKER_AUTH
def usage():
    print("KSAN Browser Control\\n  ksan-browser status\\n  ksan-browser list\\n  ksan-browser logs [parser|events|media|admin|scheduler|laravel]\\n  ksan-browser watch [parser|events]\\n  ksan-browser observe <platform> [account_id] [hold_seconds]\\n  ksan-browser inspect <platform> [account_id]\\n  ksan-browser sync <platform> [mode]\\n  ksan-browser run <platform> <step> [account_id] [hold_seconds]\\n  ksan-browser stop")
def positive(s,label,maximum=86400):
    if not re.fullmatch(r"[0-9]{1,9}",str(s)): fail("Некорректный "+label)
    n=int(s)
    if n<1 or n>maximum: fail(label+" вне допустимого диапазона")
    return n
def seconds(s,label):
    if not re.fullmatch(r"[0-9]{1,9}",str(s)): fail("Некорректный "+label)
    n=int(s)
    if n<0 or n>86400: fail(label+" должен быть от 0 до 86400")
    return n
def main(argv):
    if not argv or argv[0] in ("help","--help","-h"): usage();return 0
    cmd=argv[0]
    if cmd=="session-init":
        display,auth=prepare_x11()
        print("X11 session ready for www-data: DISPLAY="+display+" XAUTHORITY="+auth)
        return 0
    if cmd=="status":
        call(["supervisorctl","status"])
        p=call(["pgrep","-a","-u","www-data","-f","chrome|chromedriver"],capture_output=True,text=True)
        print("Chrome/ChromeDriver (www-data):\\n"+(p.stdout or "не запущены").strip())
        return 0
    if cmd=="list": return app(["ksan:parser:runs","--limit=50"]).returncode
    if cmd in ("logs","watch"):
        kind=argv[1] if len(argv)>1 else "parser"
        allowed={"parser":["parser-*.log","browser-events.log"],"events":["browser-events.log"],"media":["media-worker.log"],"admin":["admin-worker.log"],"laravel":["laravel.log"]}
        if kind not in allowed and kind!="scheduler": fail("Неизвестный тип журнала.")
        files=[]
        if kind=="scheduler":
            files.append(os.path.join(SYSTEM_LOG_DIR,"scheduler.log"))
            files.extend(glob.glob(os.path.join(LOG_DIR,"schedule-*.log")))
        else:
            for pattern in allowed[kind]: files.extend(glob.glob(os.path.join(LOG_DIR,pattern)))
        files=sorted(set(files))
        if not files: print("Журналы пока не созданы: "+kind);return 0
        args=["tail","-n","40" if cmd=="watch" else "100"]
        if cmd=="watch": args += ["-F"]
        return call(args+files).returncode
    if cmd=="stop": return call(["supervisorctl","stop","ksanai:*"]).returncode
    if cmd=="observe":
        if len(argv)<2 or len(argv)>4: fail("Использование: ksan-browser observe <platform> [account_id] [hold_seconds]")
        platform=argv[1]
        if not re.fullmatch(r"[A-Za-z0-9._-]{1,80}",platform): fail("Некорректный platform.")
        account=positive(argv[2],"account_id",10**9) if len(argv)>2 else None
        hold=seconds(argv[3],"hold_seconds") if len(argv)>3 else 1800
        args=["ksan:parser:observe",platform,"--hold="+str(hold),"--json"]
        if account is not None: args.append("--account="+str(account))
        return app(args,headed=True).returncode
    if cmd=="inspect":
        if len(argv)<2 or len(argv)>3: fail("Использование: ksan-browser inspect <platform> [account_id]")
        platform=argv[1]
        if not re.fullmatch(r"[A-Za-z0-9._-]{1,80}",platform): fail("Некорректный platform.")
        args=["ksan:parser:inspect",platform,"--headed","--json"]
        if len(argv)>2: args.append("--account="+str(positive(argv[2],"account_id",10**9)))
        return app(args,headed=True).returncode
    if cmd=="sync":
        if len(argv)<2 or len(argv)>3: fail("Использование: ksan-browser sync <platform> [mode]")
        platform=argv[1];mode=argv[2] if len(argv)>2 else "full"
        if not re.fullmatch(r"[A-Za-z0-9._-]{1,80}",platform) or mode not in VALID_MODES: fail("Некорректная площадка или режим.")
        return app(["ksan:parser:sync",platform,"--mode="+mode,"--workers=1","--inline","--headed","--log"],headed=True).returncode
    if cmd=="run":
        if len(argv)<3 or len(argv)>5: fail("Использование: ksan-browser run <platform> <step> [account_id] [hold_seconds]")
        platform,step=argv[1],argv[2]
        if not re.fullmatch(r"[A-Za-z0-9._-]{1,80}",platform) or step not in VALID_STEPS: fail("Некорректная площадка или шаг.")
        args=["ksan:parser:run",platform,step,"--headed","--log","--trace"]
        if len(argv)>3: args.append("--account="+str(positive(argv[3],"account_id",10**9)))
        if len(argv)>4: args.append("--hold="+str(seconds(argv[4],"hold_seconds")))
        return app(args,headed=True).returncode
    fail("Неизвестная команда. Используйте ksan-browser help.")
if __name__=="__main__":
    if os.geteuid()!=0: fail("Внутренний helper должен запускаться только через ограниченное sudo-правило.")
    if os.environ.get("SUDO_USER")!=DESKTOP_USER: fail("Вызов разрешён только desktop-пользователю "+DESKTOP_USER)
    raise SystemExit(main(sys.argv[1:]))
'''
for key,val in [('__APP_DIR__',app_dir),('__PHP_BIN__',php_bin),('__DESKTOP_USER__',desktop_user)]:
    template=template.replace(key,json.dumps(val))
with open(out,'w',encoding='utf-8') as f: f.write(template)
PYBROWSER
  install -o root -g root -m 0755 "$helper_tmp" /usr/local/sbin/ksan-browser-control
  rm -f "$helper_tmp"
  cat > /usr/local/bin/ksan-browser <<'EOF'
#!/bin/sh
exec /usr/bin/sudo -n /usr/local/sbin/ksan-browser-control "$@"
EOF
  chown root:root /usr/local/bin/ksan-browser
  chmod 0755 /usr/local/bin/ksan-browser
  printf '%s ALL=(root) NOPASSWD: /usr/local/sbin/ksan-browser-control\n' "$desktop_user" > "$sudoers_tmp"
  visudo -cf "$sudoers_tmp" >/dev/null || { rm -f "$sudoers_tmp"; die "Некорректное sudoers-правило ksan-browser."; }
  install -o root -g root -m 0440 "$sudoers_tmp" /etc/sudoers.d/ksan-browser
  rm -f "$sudoers_tmp"
  visudo -cf /etc/sudoers.d/ksan-browser >/dev/null || die "Не прошла проверка установленного sudoers-правила ksan-browser."
  local desktop_home autostart_dir
  desktop_home="$(getent passwd "$desktop_user" | cut -d: -f6)"
  autostart_dir="$desktop_home/.config/autostart"
  install -d -o "$desktop_user" -g "$(id -gn "$desktop_user")" -m 0755 "$autostart_dir"
  cat > "$autostart_dir/ksan-browser-xhost.desktop" <<'EOF'
[Desktop Entry]
Type=Application
Name=KSAN browser display access
Comment=Обновить X11 cookie для браузерных агентов KSAN
Exec=/usr/local/bin/ksan-browser session-init
X-GNOME-Autostart-enabled=true
NoDisplay=true
EOF
  chown "$desktop_user:$(id -gn "$desktop_user")" "$autostart_dir/ksan-browser-xhost.desktop"
  chmod 0644 "$autostart_dir/ksan-browser-xhost.desktop"
  say "KSAN Browser Control установлен для $desktop_user: status|session-init|list|logs|watch|observe|inspect|sync|run|stop."
}

resolve_php_cli_runtime(){
  local info
  [[ -x "$PHP_BIN" ]] || die "PHP CLI wrapper не исполняется: $PHP_BIN"
  info="$(runuser -u "$APP_USER" -- env HOME="$HOME_DIR" "$PHP_BIN" -r 'echo PHP_BINARY,"\n",(php_ini_loaded_file()?:""),"\n",(getenv("PHP_INI_SCAN_DIR")?:"");' 2>/dev/null)" || die "Не удалось определить фактическую конфигурацию PHP CLI KSAN."
  mapfile -t _php_info <<< "$info"
  PHP_REAL_BIN="${_php_info[0]:-}"
  PHP_CLI_INI="${_php_info[1]:-}"
  PHP_CLI_SCAN_DIR="${_php_info[2]:-}"
  unset _php_info
  [[ "$PHP_REAL_BIN" == /* && -x "$PHP_REAL_BIN" ]] || die "PHP_BINARY из KSAN CLI не является исполняемым абсолютным путём: $PHP_REAL_BIN"
  [[ "$PHP_CLI_INI" == /* && -r "$PHP_CLI_INI" ]] || die "Не удалось определить читаемый php.ini KSAN: $PHP_CLI_INI"
  if [[ -z "$PHP_CLI_SCAN_DIR" ]]; then
    local scanned
    scanned="$(runuser -u "$APP_USER" -- env HOME="$HOME_DIR" "$PHP_BIN" -r 'echo php_ini_scanned_files()?:"";' 2>/dev/null || true)"
    if [[ -n "$scanned" ]]; then PHP_CLI_SCAN_DIR="$(dirname "$(printf '%s' "$scanned" | cut -d, -f1 | xargs)")"; fi
  fi
  [[ "$PHP_CLI_SCAN_DIR" == /* && -d "$PHP_CLI_SCAN_DIR" ]] || die "Не удалось определить каталог PHP conf.d KSAN: $PHP_CLI_SCAN_DIR"
  runuser -u "$APP_USER" -- env HOME="$HOME_DIR" KSAN_APP_DIR="$APP_DIR" PHPRC="$PHP_CLI_INI" PHP_INI_SCAN_DIR="$PHP_CLI_SCAN_DIR" "$PHP_REAL_BIN" -c "$PHP_CLI_INI" -r '
    if (extension_loaded("psr") || interface_exists("PsrExt\\Log\\LoggerInterface")) { fwrite(STDERR,"KSAN_PSR_CONFLICT\n"); exit(2); }
    require getenv("KSAN_APP_DIR")."/vendor/autoload.php";
    if (!class_exists("Monolog\\Logger")) { fwrite(STDERR,"KSAN_MONOLOG_MISSING\n"); exit(3); }
    $logger = new Monolog\Logger("ksan-runtime-check");
    echo "KSAN_PHP_RUNTIME_OK\n";
  ' >/dev/null || die "Проверка изолированного PHP/Monolog завершилась ошибкой. Проверьте PHP CLI профиль KSAN и vendor; системные расширения не изменялись."
  say "PHP Launcher проверен: $PHP_REAL_BIN; ini=$PHP_CLI_INI; conf.d=$PHP_CLI_SCAN_DIR; Monolog OK; psr.so отключён."
}

write_worker_runtime_config(){
  local workers="$1" headless="${2:-true}" display="${3:-}" xauthority="${4:-}" wayland="${5:-}"
  [[ "$workers" =~ ^[1-8]$ ]] || die "Число parser workers должно быть от 1 до 8."
  [[ "$headless" == true || "$headless" == false ]] || die "Некорректный режим KSAN_PARSER_HEADLESS: $headless"
  resolve_php_cli_runtime
  install -d -o www-data -g www-data -m 0750 "$LOG_DIR" "$APP_DIR/storage/logs"
  local base_env="HOME=\"$HOME_DIR\",USER=\"www-data\",LOGNAME=\"www-data\",PATH=\"/usr/local/bin:/usr/bin:/bin\",PHPRC=\"$PHP_CLI_INI\",PHP_INI_SCAN_DIR=\"$PHP_CLI_SCAN_DIR\",KSAN_PHP_CLI_BINARY=\"$PHP_REAL_BIN\",KSAN_PHP_CLI_INI=\"$PHP_CLI_INI\",KSAN_PHP_CLI_SCAN_DIR=\"$PHP_CLI_SCAN_DIR\""
  local browser_env="$base_env"
  if [[ "$headless" == false ]]; then
    [[ -n "$DESKTOP_USER" ]] || DESKTOP_USER="${SUDO_USER:-}"
    [[ -n "$DESKTOP_USER" && "$DESKTOP_USER" != root ]] || die "Для headed нужен активный графический пользователь."
    prepare_headed_display_access "$display" "$xauthority" "$DESKTOP_USER"
    [[ -n "$BROWSER_WORKER_XAUTHORITY" && -r "$BROWSER_WORKER_XAUTHORITY" ]] || die "Не подготовлен XAUTHORITY для www-data."
    browser_env+=",DISPLAY=\"$display\",XAUTHORITY=\"$BROWSER_WORKER_XAUTHORITY\""
  fi
  cat > "$SUPERVISOR_FILE" <<EOF
# KSAN-MANAGER managed file
[group:ksanai]
programs=ksanai-parser,ksanai-media,ksanai-admin
priority=999

[program:ksanai-parser]
process_name=%(program_name)s_%(process_num)02d
directory=$APP_DIR
command=$PHP_REAL_BIN -c $PHP_CLI_INI -d memory_limit=512M artisan queue:work ksan_parser --queue=ksan-parser --sleep=1 --tries=1 --timeout=41400
numprocs=$workers
user=www-data
environment=$browser_env
numprocs_start=0
umask=0077
autostart=true
autorestart=true
startsecs=5
startretries=10
stopsignal=TERM
stopasgroup=false
killasgroup=true
stopwaitsecs=43800
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/parser-%(process_num)02d.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=5

[program:ksanai-media]
directory=$APP_DIR
command=$PHP_REAL_BIN -c $PHP_CLI_INI -d memory_limit=512M artisan ksan:media:work --daemon --max-jobs=0 --sleep=3
numprocs=1
user=www-data
environment=$base_env
numprocs_start=0
umask=0077
autostart=true
autorestart=true
startsecs=5
startretries=10
stopsignal=TERM
stopasgroup=false
killasgroup=true
stopwaitsecs=43800
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/media-worker.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=5

[program:ksanai-admin]
directory=$APP_DIR
command=$PHP_REAL_BIN -c $PHP_CLI_INI -d memory_limit=512M artisan ksan:admin:work --daemon --sleep=2 --max-jobs=200
numprocs=1
user=www-data
environment=$base_env
numprocs_start=0
umask=0077
autostart=true
autorestart=true
startsecs=5
startretries=10
stopsignal=TERM
stopasgroup=false
killasgroup=true
stopwaitsecs=3700
redirect_stderr=true
stdout_logfile=$APP_DIR/storage/logs/admin-worker.log
stdout_logfile_maxbytes=20MB
stdout_logfile_backups=5
EOF
  cat > "$CRON_FILE" <<EOF
# KSAN-MANAGER managed file
SHELL=/bin/bash
PATH=/usr/local/bin:/usr/bin:/bin
HOME=$HOME_DIR
PHPRC=$PHP_CLI_INI
PHP_INI_SCAN_DIR=$PHP_CLI_SCAN_DIR
KSAN_PHP_CLI_BINARY=$PHP_REAL_BIN
KSAN_PHP_CLI_INI=$PHP_CLI_INI
KSAN_PHP_CLI_SCAN_DIR=$PHP_CLI_SCAN_DIR
* * * * * www-data cd "$APP_DIR" && "$PHP_REAL_BIN" -c "$PHP_CLI_INI" artisan schedule:run >> "$LOG_DIR/scheduler.log" 2>&1
EOF
  chmod 0644 "$SUPERVISOR_FILE" "$CRON_FILE"
  cat > /etc/logrotate.d/ksan-ai <<EOF
$LOG_DIR/*.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    create 0640 www-data www-data
    su root root
}
EOF
  chmod 0644 /etc/logrotate.d/ksan-ai
  cat >> /etc/logrotate.d/ksan-ai <<EOF
$APP_DIR/storage/logs/browser-events.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    create 0600 www-data www-data
    su www-data www-data
}
$APP_DIR/storage/logs/parser-*.log $APP_DIR/storage/logs/media-worker.log $APP_DIR/storage/logs/admin-worker.log $APP_DIR/storage/logs/schedule-*.log {
    daily
    rotate 14
    compress
    missingok
    notifempty
    create 0640 www-data www-data
    su www-data www-data
}
EOF
  BROWSER_HEADLESS="$headless"
  if [[ "$headless" == false ]]; then
    DESKTOP_USER="${DESKTOP_USER:-${SUDO_USER:-}}"
  fi
  install_browser_control
}

start_and_verify_supervisor(){
  local workers="$1" expected=$((workers+2)) running=0 registered=0 status="" deadline=$((SECONDS+90))
  supervisorctl reread
  supervisorctl update
  # A loaded program may legitimately be STOPPED after the updater stopped it.
  # Start the managed group explicitly, then verify registration and runtime separately.
  supervisorctl start 'ksanai:*' >/dev/null 2>&1 || true
  while (( SECONDS < deadline )); do
    status="$(supervisorctl status 'ksanai:*' 2>&1 || true)"
    registered="$(grep -Ec '^ksanai:.*[[:space:]]+(RUNNING|STARTING|STOPPED|BACKOFF|FATAL|EXITED|UNKNOWN)([[:space:]]|$)' <<< "$status" || true)"
    running="$(grep -Ec '^ksanai:.*[[:space:]]+RUNNING([[:space:]]|$)' <<< "$status" || true)"
    (( running >= expected )) && break
    if grep -Eq '^ksanai:.*[[:space:]]+(STOPPED|EXITED)([[:space:]]|$)' <<< "$status"; then
      supervisorctl start 'ksanai:*' >/dev/null 2>&1 || true
    fi
    sleep 3
  done
  printf '%s\\n' "$status"
  (( registered >= expected )) || die "Supervisor зарегистрировал $registered из $expected процессов KSAN; ошибка регистрации конфигурации. См. /var/log/supervisor/."
  (( running >= expected )) || die "Supervisor зарегистрировал $registered из $expected процессов, но RUNNING только $running. Ошибка запуска; проверьте worker-логи и /var/log/supervisor/supervisord.log."
}

find_active_desktop_session(){
  local uid pid candidate envdata
  DESKTOP_USER="${SUDO_USER:-}"
  if [[ -z "$DESKTOP_USER" || "$DESKTOP_USER" == root ]] || ! id "$DESKTOP_USER" >/dev/null 2>&1; then
    DESKTOP_USER=""
    while read -r candidate; do
      [[ -n "$candidate" && "$candidate" != root && "$candidate" != gdm-greeter ]] || continue
      if id "$candidate" >/dev/null 2>&1; then DESKTOP_USER="$candidate"; break; fi
    done < <(SYSTEMD_PAGER=cat PAGER=cat SYSTEMD_COLORS=0 timeout 5s loginctl --no-pager list-sessions --no-legend 2>/dev/null | awk '$3!="gdm-greeter" {print $3}')
  fi
  [[ -n "$DESKTOP_USER" && "$DESKTOP_USER" != root ]] || return 1
  uid="$(id -u "$DESKTOP_USER")"
  for pid in $(pgrep -u "$uid" -f 'gnome-shell|gnome-session-binary|gnome-session' 2>/dev/null | head -10); do
    [[ -r "/proc/$pid/environ" ]] || continue
    envdata="$(tr '\0' '\n' < "/proc/$pid/environ" 2>/dev/null || true)"
    BROWSER_DISPLAY="$(sed -n 's/^DISPLAY=//p' <<< "$envdata" | head -n1)"
    BROWSER_XAUTHORITY="$(sed -n 's/^XAUTHORITY=//p' <<< "$envdata" | head -n1)"
    BROWSER_WAYLAND="$(sed -n 's/^WAYLAND_DISPLAY=//p' <<< "$envdata" | head -n1)"
    if [[ -z "$BROWSER_XAUTHORITY" ]]; then BROWSER_XAUTHORITY="$(find "/run/user/$uid" -maxdepth 1 -type f \( -name '.mutter-Xwaylandauth.*' -o -name '.Xauthority' \) -print -quit 2>/dev/null || true)"; fi
    if [[ "$BROWSER_DISPLAY" =~ ^:[0-9]+(\.[0-9]+)?$ && "$BROWSER_XAUTHORITY" == /* && -r "$BROWSER_XAUTHORITY" ]]; then return 0; fi
  done
  return 1
}

discover_desktop_session(){
  find_active_desktop_session || die "Не удалось определить активную графическую сессию. Для headed нужен Ubuntu Desktop с запущенным GNOME/XWayland и доступным XAUTHORITY."
  say "Графическая сессия обнаружена: user=$DESKTOP_USER DISPLAY=$BROWSER_DISPLAY WAYLAND=${BROWSER_WAYLAND:-нет}."
}
write_runtime_config(){
  local domain="$1" workers="$2" headless="${3:-true}" display="${4:-}" xauthority="${5:-}" wayland="${6:-}"
  install -d -o root -g root -m 0755 "$ETC_DIR"
  install -d -o root -g root -m 0700 "$STATE_DIR"
  install -d -o "$APP_USER" -g "$APP_GROUP" -m 0755 "$LOG_DIR"
  install -d -o root -g root -m 0755 /run/ksan-ai
  if [[ "$FPM_REUSE_EXISTING" == true ]]; then
    [[ -f "/etc/systemd/system/$FPM_SERVICE.service" ]] || die "Исходный PHP-FPM unit $FPM_SERVICE исчез."
    say "Существующий PHP-FPM не изменяется: $FPM_SERVICE ($FPM_SOCKET)."
  else
    FPM_SOCKET="/run/ksan-ai/php-fpm.sock"
    FPM_CONFIG="$ETC_DIR/php-fpm.conf"
    FPM_INI="$ETC_DIR/php/fpm/php.ini"
    cat > "$ETC_DIR/php-fpm.conf" <<EOF
[global]
daemonize = no
pid = /run/ksan-ai/php-fpm.pid
error_log = $LOG_DIR/php-fpm-error.log
include = $ETC_DIR/pool.conf
EOF
    cat > "$ETC_DIR/pool.conf" <<EOF
[ksan_ai]
user = www-data
group = www-data
listen = $FPM_SOCKET
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = 8
pm.start_servers = 2
pm.min_spare_servers = 1
pm.max_spare_servers = 4
pm.max_requests = 500
clear_env = yes
env[HOME] = $HOME_DIR
env[USER] = www-data
env[PATH] = /usr/local/bin:/usr/bin:/bin
catch_workers_output = yes
request_terminate_timeout = 720s
php_admin_value[max_execution_time] = 690
php_admin_value[memory_limit] = 256M
php_admin_value[upload_max_filesize] = 2048M
php_admin_value[post_max_size] = 2050M
php_admin_flag[display_errors] = off
php_admin_flag[log_errors] = on
php_admin_value[error_log] = $LOG_DIR/php-error.log
EOF
    cat > "/etc/systemd/system/$FPM_SERVICE.service" <<EOF
# KSAN-MANAGER managed file
[Unit]
Description=KSAN dedicated PHP $PHP_VERSION FPM
After=network.target
[Service]
Type=simple
RuntimeDirectory=ksan-ai
RuntimeDirectoryMode=0755
Environment=PHP_INI_SCAN_DIR=$ETC_DIR/php/fpm/conf.d
ExecStart=$PHP_FPM_BIN --nodaemonize --fpm-config $ETC_DIR/php-fpm.conf -c $ETC_DIR/php/fpm/php.ini
ExecReload=/bin/kill -USR2 \$MAINPID
Restart=on-failure
RestartSec=3
[Install]
WantedBy=multi-user.target
EOF
    PHP_INI_SCAN_DIR="$ETC_DIR/php/fpm/conf.d" "$PHP_FPM_BIN" --test --fpm-config "$ETC_DIR/php-fpm.conf" -c "$ETC_DIR/php/fpm/php.ini"
  fi

  local nginx_listen nginx_server_names="$domain"
  if [[ -n "${KSAN_ONION_DOMAIN:-}" && "$KSAN_ONION_DOMAIN" != "$domain" ]]; then nginx_server_names+=" $KSAN_ONION_DOMAIN"; fi
  if [[ "$HOST_MODE" == local ]]; then
    # Bind local-only names to loopback. This avoids wildcard-listener precedence
    # over existing sites that explicitly listen on 127.0.0.1:80.
    nginx_listen='    listen 127.0.0.1:80;'
  else
    nginx_listen=$'    listen 80;\n    listen [::]:80;'
  fi
  cat > "$NGINX_SITE" <<EOF
# KSAN-MANAGER managed file
server {
$nginx_listen
    server_name $nginx_server_names;
    root $APP_DIR/public;
    index index.php;
    charset utf-8;
    client_max_body_size 2050m;
    server_tokens off;
    access_log $LOG_DIR/nginx-access.log;
    error_log $LOG_DIR/nginx-error.log warn;
    add_header X-Content-Type-Options nosniff always;
    add_header X-Frame-Options SAMEORIGIN always;
    location / { try_files \$uri \$uri/ /index.php?\$query_string; }
    location = /search/message {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php;
        fastcgi_param SCRIPT_NAME /index.php;
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_buffering off;
        fastcgi_cache off;
        fastcgi_read_timeout 720s;
        fastcgi_send_timeout 720s;
        fastcgi_next_upstream off;
        gzip off;
    }
    location = /index.php {
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php;
        fastcgi_pass unix:$FPM_SOCKET;
        fastcgi_buffering off;
        fastcgi_cache off;
        fastcgi_read_timeout 720s;
        fastcgi_send_timeout 720s;
        fastcgi_next_upstream off;
    }
    location ~ \.php(?:/|\$) { return 404; }
    location ~ /\.(?!well-known(?:/|\$)) { deny all; }
}
EOF
  ln -sfn "$NGINX_SITE" "$NGINX_LINK"

  write_worker_runtime_config "$workers" "$headless" "$display" "$xauthority" "$wayland"
  cat > "$STATE_DIR/install.json" <<EOF
{"app_dir":"$APP_DIR","domain":"$domain","workers":$workers,"php_version":"$PHP_VERSION","os_id":"$OS_ID","os_version":"${VERSION_ID:-}","app_version":"$APP_VERSION","manager_version":"$VERSION"}
EOF
  chmod 0600 "$STATE_DIR/install.json"
}

install_cmd(){
  need_root
  local bundle="" domain workers target INSTALL_PROXY RESUME_INSTALL=false AI_PROVIDER_VALUE AI_MODEL_VALUE AI_ENDPOINT_VALUE AI_API_KEY_VALUE AI_PROXY_VALUE RUCAPTCHA_KEY_VALUE AI_CONNECT_TIMEOUT_VALUE AI_TIMEOUT_VALUE CAPTCHA_SOLVE_TIMEOUT_VALUE CAPTCHA_CREATE_ATTEMPTS_VALUE CAPTCHA_POLL_ATTEMPTS_VALUE CAPTCHA_POLL_INTERVAL_VALUE
  while (($#)); do case "$1" in --bundle) bundle="${2:-}"; shift 2;; --dir) APP_DIR="${2:-}"; shift 2;; *) die "Неизвестный параметр install: $1";; esac; done
  find_bundle "$bundle"
  check_os
  detect_existing_ksan_fpm
  install -o root -g root -m 0755 "$SELF" /usr/local/sbin/ksan-manager
  target="$APP_DIR"
  if [[ -f "$target/artisan" && -f "$target/.env" && -f "$target/vendor/autoload.php" && -f "$target/app/Ksan/Console/Toolkit.php" ]]; then
    say "Обнаружена существующая установка KSAN (install.json не обязателен). Перехожу в режим обновления: домен, API-ключи, прокси, Tor-порты и существующий .env повторно не запрашиваются и не перезаписываются."
    update_cmd --bundle "$bundle"
    return 0
  fi
  if [[ -e "$target" ]] && [[ -n "$(find "$target" -mindepth 1 -maxdepth 1 -print -quit 2>/dev/null)" ]]; then
    if [[ -f "$target/ksan-install.php" && -f "$target/app/Ksan/Setup/Bootstrap.php" ]]; then
      say "Обнаружена незавершённая установка KSAN. Исходники и .env будут сохранены; повторно выполнится подготовка Laravel/Composer."
      confirm "Продолжить незавершённую установку в $target без удаления данных?" || die "Продолжение отменено. Каталог не изменён."
      RESUME_INSTALL=true
    else
      die "$target не пуст и не распознан как незавершённая установка KSAN. Ничего не удалено. Проверьте каталог вручную."
    fi
  fi
  # Read the current .env once. Existing values (including empty secrets/proxies) are authoritative.
  load_env_cache "$target/.env"
  prepare_tor_resume_mode
  if [[ -f "$target/.env" ]] && env_has "$target/.env" APP_URL; then
    local saved_url
    saved_url="$(env_get "$target/.env" APP_URL)"
    read -r domain APP_SCHEME < <(python3 - "$saved_url" <<'PYDOMAIN'
import sys,urllib.parse
u=urllib.parse.urlparse(sys.argv[1])
print((u.hostname or '').lower(), (u.scheme or 'http').lower())
PYDOMAIN
)
    if [[ "$domain" == localhost || "$domain" == 127.0.0.1 ]]; then domain=""; fi
    if [[ -n "$domain" ]]; then say "Домен взят из существующего .env (APP_URL); повторный запрос пропущен."; fi
  fi
  if [[ -z "$domain" && -f "$STATE_DIR/install.json" ]]; then
    domain="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("domain",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
    [[ -z "$domain" ]] || say "Домен восстановлен из состояния незавершённой установки."
  fi
  if [[ -z "$domain" ]]; then read -r -p "Домен KSAN (публичный, ksan.loc или v3 onion): " domain; fi
  domain="$(printf '%s' "$domain" | tr '[:upper:]' '[:lower:]')"
  if [[ "$domain" =~ ^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.(loc|test|localhost|local)$ ]]; then
    HOST_MODE="local"; APP_SCHEME="http"
  elif [[ "$domain" =~ ^[a-z2-7]{56}\.onion$ ]]; then
    HOST_MODE="onion"; APP_SCHEME="http"
  elif [[ "$domain" =~ ^([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$ ]]; then
    HOST_MODE="public"; APP_SCHEME="http"
  else
    die "Некорректное имя. Поддерживаются публичный DNS, ksan.loc/ksan.test/ksan.local и v3 onion (56 символов base32 + .onion)."
  fi
  tor_nginx_domain_conflict_check "$domain"
  if [[ "$HOST_MODE" == "local" ]]; then
    [[ "$domain" != *.local ]] || say "Внимание: .local зарезервирован для mDNS и может конфликтовать с Avahi. Для локальной установки предпочтительнее .test или .loc."
    python3 - "$domain" <<'PYHOSTS'
import os
import pathlib
import sys
import tempfile

host = sys.argv[1]
hosts = pathlib.Path("/etc/hosts")
original = hosts.read_text(encoding="utf-8")
lines = original.splitlines()
result = []
found_loopback = False
conflicts = []

for line in lines:
    fields = line.split("#", 1)[0].split()
    managed = "# KSAN-MANAGER" in line
    if fields and host in fields[1:]:
        if managed:
            # Replace only KSAN-managed entries; retain all administrator entries.
            continue
        if fields[0] in ("127.0.0.1", "::1"):
            found_loopback = True
        else:
            conflicts.append(fields[0])
    result.append(line)

if conflicts:
    raise SystemExit(
        f"В /etc/hosts уже есть {host} с адресом {conflicts[0]}; файл не изменён."
    )

if not found_loopback:
    result.append(f"127.0.0.1 {host} # KSAN-MANAGER")

# Atomic replacement while preserving owner, group, and permission bits.
fd, temporary = tempfile.mkstemp(prefix=".hosts-ksan-", dir=str(hosts.parent))
try:
    with os.fdopen(fd, "w", encoding="utf-8", newline="\n") as stream:
        stream.write("\n".join(result) + "\n")
        stream.flush()
        os.fsync(stream.fileno())
    metadata = hosts.stat()
    os.chmod(temporary, metadata.st_mode & 0o777)
    os.chown(temporary, metadata.st_uid, metadata.st_gid)
    os.replace(temporary, hosts)
finally:
    if os.path.exists(temporary):
        os.unlink(temporary)
PYHOSTS
  fi
  if [[ "$HOST_MODE" == "onion" ]]; then
    local hash_conf=/etc/nginx/conf.d/ksan-server-names-hash.conf
    if ! nginx -T 2>/dev/null | grep -q 'server_names_hash_bucket_size'; then
      [[ ! -e "$hash_conf" ]] || die "$hash_conf уже существует; проверьте его вручную."
      if nginx -T 2>/dev/null | grep -q 'include /etc/nginx/conf.d/\*.conf'; then
        printf '# KSAN-MANAGER generated for v3 onion server_name\nserver_names_hash_bucket_size 128;\nserver_names_hash_max_size 4096;\n' > "$hash_conf"; chmod 0644 "$hash_conf"
      else die "Добавьте server_names_hash_bucket_size 128; в блок http файла nginx.conf и повторите."; fi
    fi
  fi
  if [[ -f "$target/.env" ]] && env_has "$target/.env" KSAN_PARSER_HEADLESS; then
    browser_mode="$(env_get "$target/.env" KSAN_PARSER_HEADLESS)"
    [[ -n "$browser_mode" ]] || browser_mode=headless
    case "$browser_mode" in true|1|yes) browser_mode=headless;; false|0|no) browser_mode=headed;; esac
    say "Режим браузера взят из .env; повторный запрос пропущен: $browser_mode."
  else
    browser_mode=headless
    if [[ "$OS_ID" == ubuntu ]] && find_active_desktop_session; then
      browser_mode=headed
      say "Обнаружен Ubuntu Desktop: headed Chrome выбран по умолчанию."
    else
      say "Графический Ubuntu Desktop не обнаружен: выбран headless без установки графических пакетов."
    fi
    read -r -p "Режим браузера: headless или headed [$browser_mode]: " selected_browser_mode
    browser_mode="${selected_browser_mode:-$browser_mode}"
  fi
  case "$browser_mode" in
    headless) BROWSER_HEADLESS=true ;;
    headed)
      BROWSER_HEADLESS=false
      discover_desktop_session
      runuser -u "$DESKTOP_USER" -- test -r "$BROWSER_XAUTHORITY" || die "Пользователь $DESKTOP_USER не может читать XAUTHORITY: $BROWSER_XAUTHORITY"
      ;;
    *) die "Режим браузера должен быть headless или headed" ;;
  esac
  for reserved in "$NGINX_SITE" "$NGINX_LINK" "$SUPERVISOR_FILE" "$CRON_FILE"; do
    if [[ "$reserved" == "$NGINX_LINK" && -e "$reserved" && ! -L "$reserved" ]]; then
      die "Nginx enabled path $reserved существует, но не является ожидаемой ссылкой на KSAN vhost."
    fi
    if [[ "$reserved" == "$NGINX_LINK" && -L "$reserved" ]]; then
      [[ "$(readlink -f "$reserved" 2>/dev/null || true)" == "$NGINX_SITE" ]] || die "Nginx link $reserved указывает не на KSAN vhost."
      continue
    fi
    if [[ -e "$reserved" || -L "$reserved" ]]; then
      [[ ! -L "$reserved" ]] || die "Конфигурационный путь $reserved является символической ссылкой; автоматическая перезапись запрещена."
      grep -q '^# KSAN-MANAGER managed file$' "$reserved" 2>/dev/null || die "Конфигурационный путь уже занят: $reserved. Существующий файл не будет перезаписан."
    fi
  done
  if [[ "$FPM_REUSE_EXISTING" != true && -e "/etc/systemd/system/$FPM_SERVICE.service" ]]; then
    [[ ! -L "/etc/systemd/system/$FPM_SERVICE.service" ]] || die "PHP-FPM unit является символической ссылкой; автоматическая перезапись запрещена."
    grep -q '^# KSAN-MANAGER managed file$' "/etc/systemd/system/$FPM_SERVICE.service" 2>/dev/null || die "Конфигурационный путь PHP-FPM уже занят: /etc/systemd/system/$FPM_SERVICE.service."
  fi
  if [[ -f "$target/.env" ]] && env_has "$target/.env" KSAN_PARSER_BROWSERS; then
    workers="$(env_get "$target/.env" KSAN_PARSER_BROWSERS)"
    [[ -n "$workers" ]] || workers=2
    say "Количество парсеров взято из .env; повторный запрос пропущен: $workers."
  else
    read -r -p "Количество парсеров [2]: " workers; workers="${workers:-2}"
  fi
  [[ "$workers" =~ ^[1-8]$ ]] || die "Количество парсеров должно быть 1–8"
  setup_credentials_wizard
  check_os
  check_tor_ports_free
  apt_install
  prepare_php_isolation
  install_tor_stack
  if [[ "$HOST_MODE" == onion ]]; then
    KSAN_ONION_DOMAIN="$domain"
    say "Используется введённый Onion-домен; второй адрес не генерируется."
  else
    ensure_ksan_hidden_service
  fi
  # The selected install proxy is stored in .env for runtime components only.
  # Composer/Laravel dependency setup below deliberately bypasses all proxies.
  if [[ -f "$APP_DIR/.env" ]] && env_has "$APP_DIR/.env" KSAN_INSTALL_PROXY && [[ -n "$(env_get "$APP_DIR/.env" KSAN_INSTALL_PROXY)" ]]; then
    INSTALL_PROXY="$(env_get "$APP_DIR/.env" KSAN_INSTALL_PROXY)"
  elif [[ -f "$APP_DIR/.env" ]] && env_has "$APP_DIR/.env" AI_PROXY && [[ -n "$(env_get "$APP_DIR/.env" AI_PROXY)" ]]; then
    INSTALL_PROXY="$(env_get "$APP_DIR/.env" AI_PROXY)"
  elif [[ -f "$APP_DIR/.env" ]] && env_has "$APP_DIR/.env" KSAN_PARSER_PROXY && [[ -n "$(env_get "$APP_DIR/.env" KSAN_PARSER_PROXY)" ]]; then
    INSTALL_PROXY="$(env_get "$APP_DIR/.env" KSAN_PARSER_PROXY)"
  else
    INSTALL_PROXY="${KSAN_INSTALL_PROXY:-${ALL_PROXY:-${HTTPS_PROXY:-${https_proxy:-socks5h://127.0.0.1:9057}}}}"
  fi
  if [[ -n "$INSTALL_PROXY" ]]; then
    [[ "$INSTALL_PROXY" =~ ^(socks5h?|https?)://[^[:space:]]+$ ]] || die "Некорректный прокси установки Composer."
  fi
  export COMPOSER_HOME="$HOME_DIR/.composer"
  export COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer"
  export COMPOSER_PROCESS_TIMEOUT=1800
  export COMPOSER_MAX_PARALLEL_HTTP=2
  say "Composer и подготовка Laravel используют прямое соединение без прокси. Сохранённые прокси .env остаются для runtime-компонентов KSAN."
  command -v nginx >/dev/null || die "Nginx не установился"
  command -v supervisorctl >/dev/null || die "Supervisor не установился"
  # Increase Nginx's http-level variables hash limits without replacing the
  # administrator's configuration or adding duplicate directives.
  local nginx_conf="/etc/nginx/nginx.conf"
  if [[ -f "$nginx_conf" ]]; then
    python3 - "$nginx_conf" <<'PYNGINX'
import pathlib
import re
import sys

path = pathlib.Path(sys.argv[1])
text = path.read_text(encoding="utf-8")
changed = False
targets = {
    "variables_hash_max_size": "4096",
    "variables_hash_bucket_size": "128",
}
for directive, value in targets.items():
    pattern = re.compile(r"(?m)^(\s*)" + re.escape(directive) + r"\s+\d+\s*;")
    match = pattern.search(text)
    if match:
        old = int(re.search(r"\d+", match.group(0)).group())
        if old < int(value):
            text = pattern.sub(lambda m: m.group(1) + directive + " " + value + ";", text, count=1)
            changed = True
        continue

    # If another included Nginx file defines this directive, do not create a
    # duplicate. The administrator retains control of that file.
    defined_elsewhere = False
    for candidate in path.parent.rglob("*.conf"):
        if candidate == path or not candidate.is_file():
            continue
        try:
            if re.search(r"(?m)^\s*" + re.escape(directive) + r"\s+\d+\s*;",
                         candidate.read_text(encoding="utf-8")):
                defined_elsewhere = True
                break
        except (OSError, UnicodeError):
            continue
    if defined_elsewhere:
        continue

    http_match = re.search(r"(?m)^\s*http\s*\{", text)
    if not http_match:
        raise SystemExit("В nginx.conf не найден блок http {}; конфигурация не изменена.")
    insertion = http_match.end()
    text = text[:insertion] + "\n    " + directive + " " + value + ";" + text[insertion:]
    changed = True
if changed:
    backup = path.with_name(path.name + ".ksan-backup")
    if not backup.exists():
        backup.write_text(path.read_text(encoding="utf-8"), encoding="utf-8")
        backup.chmod(path.stat().st_mode & 0o777)
    path.write_text(text, encoding="utf-8")
PYNGINX
  fi
  nginx -t || die "nginx -t завершился ошибкой после установки пакетов"
  say "Этап: проверка и подготовка Composer."
  install_composer
  say "Этап: проверка установленного Chrome/Chromium и ChromeDriver."
  install_chrome
  install -d -o www-data -g www-data -m 0755 "$APP_DIR"
  install -d -o www-data -g www-data -m 0700 "$HOME_DIR" "$HOME_DIR/.cache" "$HOME_DIR/.config" "$HOME_DIR/.composer"
  install -d -o www-data -g www-data -m 0755 "$LOG_DIR" "$APP_DIR/storage/logs" "$APP_DIR/bootstrap/cache" "$APP_DIR/database"
  if [[ "$RESUME_INSTALL" == true ]]; then
    say "Продолжение незавершённой установки: обновляю исходники из текущего комплекта KSAN, сохраняя .env, vendor, storage и bootstrap/cache."
  else
    say "Распаковка исходников KSAN."
  fi
  # Always synchronize source from this bundle. This prevents old Deployment.php
  # from remaining active on resume. install_source excludes live state and .env.
  install_source "$BUNDLE_ZIP" "$APP_DIR"
  chown -R www-data:www-data "$APP_DIR"
  # Migrate/validate .env BEFORE Composer runs artisan package:discover.
  # This repairs the legacy unquoted currency template that otherwise makes
  # Laravel's Dotenv parser fail inside Composer's post-autoload scripts.
  if [[ -d "$APP_DIR/vendor" ]]; then normalize_vendor_permissions; fi
  [[ -f "$APP_DIR/.env" ]] || die "Перед Composer отсутствует $APP_DIR/.env"
  merge_env_missing "$APP_DIR/.env" "$APP_DIR/.env.ksan.example"
  load_env_cache "$APP_DIR/.env"
  validate_env_before_composer
  say "Проверка и миграция .env завершена до запуска Composer."
  say "Подготовка Laravel 13 и Composer-зависимостей (прямое соединение, без прокси)"
  runuser -u www-data -- env -u KSAN_INSTALL_PROXY -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy HOME="$HOME_DIR" COMPOSER_HOME="$HOME_DIR/.composer" COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer" COMPOSER_PROCESS_TIMEOUT=1800 COMPOSER_MAX_PARALLEL_HTTP=2 NO_PROXY="*" no_proxy="*" KSAN_COMPOSER_RETRIES=5 KSAN_COMPOSER_RETRY_DELAY=5 KSAN_COMPOSER_BINARY="$COMPOSER_PHAR" PATH="/usr/bin:/bin" "$PHP_BIN" "$APP_DIR/ksan-install.php" --prepare-only
  validate_env_before_composer
  [[ -f "$APP_DIR/.env" ]] || die "Laravel installer не создал .env"
  detect_chromedriver
  set_env_install "$APP_DIR/.env" APP_ENV production
  set_env_install "$APP_DIR/.env" APP_DEBUG false
  set_env_install "$APP_DIR/.env" APP_NAME KSAN.AI
  set_env_install "$APP_DIR/.env" APP_URL "$APP_SCHEME://$domain"
  set_env_install "$APP_DIR/.env" DB_CONNECTION sqlite
  set_env_install "$APP_DIR/.env" DB_DATABASE "$APP_DIR/database/database.sqlite"
  set_env_install "$APP_DIR/.env" KSAN_DATABASE "$APP_DIR/storage/app/private/ksan/catalog.sqlite"
  set_env_install "$APP_DIR/.env" KSAN_STATE_DATABASE "$APP_DIR/storage/app/private/ksan/state.sqlite"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_DATABASE "$APP_DIR/storage/app/private/ksan/parser/parser.sqlite"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_ROOT "$APP_DIR/storage/app/private/ksan/parser"
  set_env_install "$APP_DIR/.env" KSAN_ADMIN_PATH contorlPanel
  set_env_install "$APP_DIR/.env" KSAN_ADMIN_HTTPS_ONLY false
  set_env_install "$APP_DIR/.env" SESSION_DRIVER file
  set_env_install "$APP_DIR/.env" SESSION_SECURE_COOKIE false
  set_env_install "$APP_DIR/.env" CACHE_STORE file
  set_env_install "$APP_DIR/.env" KSAN_PARSER_QUEUE_CONNECTION ksan_parser
  set_env_install "$APP_DIR/.env" KSAN_PARSER_QUEUE_RETRY_AFTER 43200
  set_env_install "$APP_DIR/.env" KSAN_PARSER_BROWSERS "$workers"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_HEADLESS "$BROWSER_HEADLESS"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_WINDOW_WIDTH 1600
  set_env_install "$APP_DIR/.env" KSAN_PARSER_WINDOW_HEIGHT 950
  set_env_install "$APP_DIR/.env" KSAN_PARSER_DOMAIN_CONNECT_TIMEOUT 25
  set_env_install "$APP_DIR/.env" KSAN_PARSER_DOMAIN_TIMEOUT 60
  set_env_install "$APP_DIR/.env" KSAN_PARSER_USER_AGENT 'Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0'
  set_env_install "$APP_DIR/.env" KSAN_PARSER_ALLOW_HTTP_ONION true
  migrate_browser_window_defaults
  set_env_install "$APP_DIR/.env" KSAN_PARSER_CHROME "$CHROME_BINARY"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_CHROMEDRIVER "$CHROMEDRIVER_BINARY"
  set_env_install "$APP_DIR/.env" KSAN_MEDIA_HEADLESS true
  set_env_install "$APP_DIR/.env" KSAN_PARSER_PROXY "socks5h://127.0.0.1:9055"
  set_env_install "$APP_DIR/.env" KSAN_PARSER_ALLOW_DIRECT false
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_PROXY "socks5h://127.0.0.1:9053"
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_ALLOW_DIRECT false
  # Векса включена по умолчанию. Явное OFFLINE=true в существующем .env сохраняется.
  set_env_install "$APP_DIR/.env" OFFLINE false
  set_env_install "$APP_DIR/.env" KSAN_OFFLINE false
  set_env_install "$APP_DIR/.env" KSAN_AI_ENABLED true
  set_env_install "$APP_DIR/.env" AI_AUTO_PROBE true
  set_env_install "$APP_DIR/.env" AI_PROBE_INTERVAL 15
  set_env_install "$APP_DIR/.env" AI_PROBE_TIMEOUT 45
  set_env_install "$APP_DIR/.env" AI_HEALTH_TTL 120
  set_env_install "$APP_DIR/.env" KSAN_INSTALL_PROXY "$INSTALL_PROXY"
  set_env_install "$APP_DIR/.env" AI_PROVIDER "$AI_PROVIDER_VALUE"
  set_env_install "$APP_DIR/.env" AI_ENDPOINT "$AI_ENDPOINT_VALUE"
  set_env_install "$APP_DIR/.env" AI_MODEL "$AI_MODEL_VALUE"
  set_env_install "$APP_DIR/.env" AI_API_KEY "$AI_API_KEY_VALUE"
  set_env_install "$APP_DIR/.env" AI_TIMEOUT "$AI_TIMEOUT_VALUE"
  set_env_install "$APP_DIR/.env" AI_CONNECT_TIMEOUT "$AI_CONNECT_TIMEOUT_VALUE"
  set_env_install "$APP_DIR/.env" AI_REQUEST_ATTEMPTS 2
  set_env_install "$APP_DIR/.env" AI_JSON_MODE auto
  set_env_install "$APP_DIR/.env" AI_TOKEN_FIELD max_completion_tokens
  set_env_install "$APP_DIR/.env" KSAN_AI_DISABLE_THINKING true
  set_env_install "$APP_DIR/.env" KSAN_AI_DIALOGUE true
  set_env_install "$APP_DIR/.env" KSAN_AI_STRUCTURE_RETRIES 1
  set_env_install "$APP_DIR/.env" AI_PROXY "$AI_PROXY_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_RUCAPTCHA_KEY "$RUCAPTCHA_KEY_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_RUCAPTCHA_LANGUAGE en
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_CONNECT_TIMEOUT 10
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_REQUEST_TIMEOUT 30
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_SOLVE_TIMEOUT "$CAPTCHA_SOLVE_TIMEOUT_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_CREATE_ATTEMPTS "$CAPTCHA_CREATE_ATTEMPTS_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_POLL_ATTEMPTS "$CAPTCHA_POLL_ATTEMPTS_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_CAPTCHA_POLL_INTERVAL "$CAPTCHA_POLL_INTERVAL_VALUE"
  set_env_install "$APP_DIR/.env" KSAN_LINK_PROXY_FIRST 9050
  set_env_install "$APP_DIR/.env" KSAN_LINK_PROXY_LAST 9060
  if [[ "$HOST_MODE" == onion ]]; then KSAN_ONION_DOMAIN="$domain"; fi
  set_env_install "$APP_DIR/.env" KSAN_ONION_DOMAIN "$KSAN_ONION_DOMAIN"
  set_env_install "$APP_DIR/.env" KSAN_ONION_URL "http://$KSAN_ONION_DOMAIN"
  # Add every KSAN setting with Russian comments; existing values are never replaced.
  merge_env_missing "$APP_DIR/.env" "$APP_DIR/.env.ksan.example"
  chmod 0600 "$APP_DIR/.env"; chown www-data:www-data "$APP_DIR/.env"
  local key
  key="$(grep -m1 '^APP_KEY=' "$APP_DIR/.env" | cut -d= -f2- || true)"
  if [[ -z "$key" ]]; then runuser -u www-data -- env HOME="$HOME_DIR" "$PHP_BIN" "$APP_DIR/artisan" key:generate --force; fi
  say "Регистрация KSAN и инициализация схемы приложения"
  runuser -u www-data -- env -u KSAN_INSTALL_PROXY -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy HOME="$HOME_DIR" COMPOSER_HOME="$HOME_DIR/.composer" COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer" COMPOSER_PROCESS_TIMEOUT=1800 COMPOSER_MAX_PARALLEL_HTTP=2 NO_PROXY="*" no_proxy="*" KSAN_COMPOSER_RETRIES=5 KSAN_COMPOSER_RETRY_DELAY=5 KSAN_COMPOSER_BINARY="$COMPOSER_PHAR" "$PHP_BIN" "$APP_DIR/ksan-install.php" --no-interaction
  write_runtime_config "$domain" "$workers" "$BROWSER_HEADLESS" "$BROWSER_DISPLAY" "$BROWSER_XAUTHORITY" "$BROWSER_WAYLAND"
  systemctl daemon-reload
  systemctl enable --now "$FPM_SERVICE"
  nginx -t
  nginx -T 2>/dev/null | grep -Fq "server_name $domain" || die "Nginx не загрузил vhost KSAN. Проверьте include sites-enabled и настройку панели."
  systemctl reload nginx
  systemctl enable --now cron supervisor
  start_and_verify_supervisor "$workers"
  if [[ -n "$AI_API_KEY_VALUE" ]]; then
    if confirm "Проверить реальную генерацию AI сейчас? Запрос расходует API-бюджет"; then
      php_app artisan config:clear
      php_app artisan config:cache
      php_app artisan ksan:ai-check --request || say "Проверка AI не прошла. Настройки сохранены; проверьте ksan:ai-check."
      php_app artisan ksan:ai-probe || true
    fi
  fi
  if [[ -n "$RUCAPTCHA_KEY_VALUE" ]]; then
    if confirm "Проверить RuCaptcha balance API? Сервис не будет решать CAPTCHA"; then
      php_app artisan ksan:captcha:check rucaptcha --balance || say "Проверка RuCaptcha не прошла. Проверьте ключ и прокси в админке."
    fi
  fi
  unset AI_API_KEY_VALUE RUCAPTCHA_KEY_VALUE AI_PROXY_VALUE
  install -o root -g root -m 0755 "$SELF" /usr/local/sbin/ksan-manager
  install -d -o root -g root -m 0700 "$STATE_DIR"
  printf '{"app_dir":"%s","domain":"%s","workers":%s,"php_version":"%s","fpm_service":"%s","fpm_socket":"%s","fpm_reused":%s,"os_id":"%s","os_version":"%s","app_version":"%s","manager_version":"%s","host_mode":"%s","browser_headless":"%s","browser_display":"%s","desktop_user":"%s","onion_domain":"%s","tor_instance":"ksan","tor_mode":"%s","tor_ports":"9050-9060"}\n' "$APP_DIR" "$domain" "$workers" "$PHP_VERSION" "$FPM_SERVICE" "$FPM_SOCKET" "$([[ "$FPM_REUSE_EXISTING" == true ]] && echo true || echo false)" "$OS_ID" "${VERSION_ID:-}" "$APP_VERSION" "$VERSION" "$HOST_MODE" "$BROWSER_HEADLESS" "$BROWSER_DISPLAY" "$DESKTOP_USER" "$KSAN_ONION_DOMAIN" "$TOR_MODE" > "$STATE_DIR/install.json"
  chmod 0600 "$STATE_DIR/install.json"
  say "Установка завершена. HTTPS ещё не выпущен. После DNS выполните: ksan-manager ssl"
  if [[ -n "$KSAN_ONION_DOMAIN" && "$KSAN_ONION_DOMAIN" != "$domain" ]]; then say "Tor Onion-адрес проекта: http://$KSAN_ONION_DOMAIN"; fi
  if [[ "$HOST_MODE" == public ]]; then say "Панель: http://$domain/contorlPanel/login. После DNS выполните ksan-manager ssl; до HTTPS не вводите пароль по публичному HTTP."; elif [[ "$HOST_MODE" == local ]]; then say "Локальная панель: http://$domain/contorlPanel/login"; else say "Onion vhost: http://$domain/contorlPanel/login. Certbot для .onion не применяется."; fi
}

stop_ksan(){
  # Support both legacy standalone program names (ksanai-parser_00,
  # ksanai-media) and the managed [group:ksanai] layout.
  local program
  while IFS= read -r program; do
    [[ "$program" =~ ^ksanai[-:] ]] || continue
    supervisorctl stop "$program" >/dev/null 2>&1 || true
  done < <(supervisorctl status 2>/dev/null | awk '$1 ~ /^ksanai[-:]/ {print $1}')
}


reinstall_cmd(){
  need_root
  local bundle="" zip staging db_mode env_mode optimize="no" old_domain="" old_workers="2" old_headless="true" oldv newv
  while (($#)); do case "$1" in --bundle) bundle="${2:-}"; shift 2;; *) die "Неизвестный параметр reinstall: $1";; esac; done
  [[ -f "$STATE_DIR/install.json" && -f "$APP_DIR/artisan" && -f "$APP_DIR/.env" ]] || die "Не найдена зарегистрированная установка KSAN для переустановки"
  find_bundle "$bundle"; zip="$BUNDLE_ZIP"
  [[ -f "$bundle/ksan-manager.sh" ]] && install -o root -g root -m 0755 "$bundle/ksan-manager.sh" /usr/local/sbin/ksan-manager
  detect_existing_ksan_fpm
  oldv="$(grep -oE 'v[0-9]+\.[0-9]+\.[0-9]+' "$APP_DIR/README_KSAN.md" | head -1 | tr -d v || true)"
  newv="$(unzip -p "$zip" README_KSAN.md | grep -oE 'v[0-9]+\.[0-9]+\.[0-9]+' | head -1 | tr -d v || true)"
  [[ -n "$newv" ]] || die "Не удалось определить версию исходников в архиве"
  if [[ -n "$oldv" ]] && [[ "$(printf '%s\n%s\n' "$oldv" "$newv" | sort -V | head -1)" != "$oldv" ]]; then die "Пакет $newv старее установленной $oldv; downgrade запрещён"; fi
  old_domain="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("domain",""))' "$STATE_DIR/install.json")"
  old_workers="$(env_get "$APP_DIR/.env" KSAN_PARSER_BROWSERS)"
  [[ "$old_workers" =~ ^[1-8]$ ]] || old_workers="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("workers",2))' "$STATE_DIR/install.json" 2>/dev/null || echo 2)"
  [[ "$old_workers" =~ ^[1-8]$ ]] || old_workers=2
  old_headless="$(env_get "$APP_DIR/.env" KSAN_PARSER_HEADLESS)"
  case "${old_headless,,}" in false|0|no) old_headless=false;; true|1|yes|"") old_headless=true;; *) die "Некорректный KSAN_PARSER_HEADLESS=$old_headless";; esac
  echo "Переустановка KSAN $oldv → $newv в $APP_DIR"
  echo "Nginx/PHP/Supervisor/Cron других проектов и системный Tor не удаляются."
  echo "1) Сохранить базы и профили; обновить код; добавить только отсутствующие ключи .env (рекомендуется)."
  echo "2) Сохранить базы и профили; обновить код; заменить .env из текущего шаблона (секреты/APP_KEY будут потеряны — запрещено при сохранении БД)."
  echo "3) Сбросить данные KSAN: удалить SQLite-базы, профили и изображения; текущий .env и APP_KEY сохраняются."
  read -r -p "Выберите режим [1/2/3]: " db_mode
  case "$db_mode" in 1) env_mode=merge;; 2) die "Режим 2 отключён: замена .env с сохранением баз может сделать данные нечитаемыми. Используйте режим 1 либо полный сброс 3.";; 3) env_mode=fresh;; *) die "Нужно выбрать 1 или 3.";; esac
  if [[ "$db_mode" == 1 ]]; then
    read -r -p "После integrity_check выполнить VACUUM/PRAGMA optimize для всех SQLite? [Y/n]: " optimize_answer
    [[ "$optimize_answer" =~ ^([nN]|no|NO)$ ]] || optimize=yes
  fi
  say "Консольная резервная копия отключена. Если нужна копия, создайте её вручную в административной панели до переустановки."
  if [[ "$db_mode" == 3 ]]; then
    confirm "ПОДТВЕРДИТЕ СБРОС ДАННЫХ: будут удалены SQLite-базы, профили браузера и изображения KSAN. .env, API-ключи и APP_KEY сохраняются. Консольная резервная копия не создаётся. Продолжить?" || die "Сброс отменён"
  fi
  normalize_vendor_permissions
  resolve_php_cli_runtime
  RUNTIME_UPDATE_IN_PROGRESS=1
  if [[ -f "$CRON_FILE" ]]; then mv "$CRON_FILE" "$STATE_DIR/cron-paused"; CRON_PAUSED=1; fi
  php_app artisan down --retry=60 || true
  stop_ksan
  staging="$(mktemp -d /tmp/ksan-reinstall.XXXXXX)"
  unzip -q "$zip" -d "$staging"
  [[ -f "$staging/ksan-install.php" && -d "$staging/app/Ksan" ]] || { rm -rf "$staging"; die "Архив не содержит полный проект KSAN"; }
  # Replace application code while retaining runtime data and Composer vendor.
  rsync -a --delete \
    --exclude='/.env' --exclude='/vendor/' --exclude='/storage/' \
    --exclude='/bootstrap/cache/' --exclude='/database/*.sqlite' \
    --exclude='/database/*.sqlite3' --exclude='/database/*.db' \
    "$staging/" "$APP_DIR/"
  chown "$APP_USER:$APP_GROUP" "$APP_DIR"
  chmod 0750 "$APP_DIR"
  rm -rf "$staging"
  if [[ "$db_mode" == 3 ]]; then
    say "Полный сброс данных KSAN: базы, браузерные профили, локальные изображения и пользовательские данные. .env и APP_KEY сохраняются, чтобы не потерять конфигурацию провайдеров и шифрование до явного повторного ввода."
    find "$APP_DIR/database" "$APP_DIR/storage/app/private/ksan" -type f \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.db' \) -delete 2>/dev/null || true
    find "$APP_DIR/storage/app/private/ksan" -mindepth 1 -maxdepth 1 -type d \( -name parser -o -name media -o -name backups \) -exec rm -rf -- {} + 2>/dev/null || true
  fi
  chown -R www-data:www-data "$APP_DIR/app" "$APP_DIR/bootstrap" "$APP_DIR/config" "$APP_DIR/routes" "$APP_DIR/resources" "$APP_DIR/public" "$APP_DIR/database" "$APP_DIR/docs" 2>/dev/null || true
  ksan_test_access "$APP_DIR"
  # The updater executes the CLI bootstrap as www-data after root extracts the bundle.
  chown www-data:www-data "$APP_DIR/ksan-install.php" "$APP_DIR/ksan-parser-dependencies.php" "$APP_DIR/.env.ksan.example"
  chmod 0640 "$APP_DIR/ksan-install.php" "$APP_DIR/ksan-parser-dependencies.php" "$APP_DIR/.env.ksan.example"
  chown www-data:www-data "$APP_DIR/.env"; chmod 0600 "$APP_DIR/.env"
  merge_env_missing "$APP_DIR/.env" "$APP_DIR/.env.ksan.example"
  migrate_browser_window_defaults
  migrate_domain_timeout_defaults
  validate_env_before_composer
  if [[ -f "$ETC_DIR/tor-instance.managed" || -f "$ETC_DIR/tor-reused.managed" ]]; then
    ensure_ksan_hidden_service
    bind_ksan_onion_to_nginx
    persist_onion_domain
  fi
  say "Повторная установка Composer-зависимостей"
  runuser -u www-data -- env -u KSAN_INSTALL_PROXY -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy HOME="$HOME_DIR" NO_PROXY="*" no_proxy="*" KSAN_COMPOSER_BINARY="$COMPOSER_PHAR" PATH="/usr/bin:/bin" "$PHP_BIN" "$APP_DIR/ksan-install.php" --prepare-only
  validate_env_before_composer
  php_app artisan config:clear
  php_app artisan ksan:upgrade
  if [[ "$optimize" == yes ]]; then optimize_sqlite_databases; fi
  php_app artisan config:cache
  php_app artisan up
  systemctl enable --now "$FPM_SERVICE"
  local reinstall_headless="$old_headless" reinstall_display="" reinstall_xauthority="" reinstall_wayland=""
  if [[ "$reinstall_headless" == false ]]; then
    discover_desktop_session
    reinstall_display="$BROWSER_DISPLAY"; reinstall_xauthority="$BROWSER_XAUTHORITY"; reinstall_wayland="$BROWSER_WAYLAND"
  fi
  write_worker_runtime_config "$old_workers" "$reinstall_headless" "$reinstall_display" "$reinstall_xauthority" "$reinstall_wayland"
  systemctl enable --now cron supervisor
  start_and_verify_supervisor "$old_workers"
  if [[ -f "$STATE_DIR/cron-paused" ]]; then rm -f "$STATE_DIR/cron-paused"; CRON_PAUSED=0; fi
  RUNTIME_UPDATE_IN_PROGRESS=0
  say "Переустановка завершена. Базы и .env сохранены; недостающие переменные добавлены без перезаписи существующих."
}

write_install_state(){
  local app_url domain workers onion host_mode
  install -d -o root -g root -m 0700 "$STATE_DIR"
  app_url="$(env_get "$APP_DIR/.env" APP_URL)"
  domain="$(python3 - "$app_url" <<'PYDOMAINSTATE'
import sys,urllib.parse
u=urllib.parse.urlparse(sys.argv[1])
print((u.hostname or '').lower())
PYDOMAINSTATE
)"
  [[ -n "$domain" ]] || die "Не удалось восстановить домен из APP_URL; install.json не будет создан с догадкой."
  workers="$(env_get "$APP_DIR/.env" KSAN_PARSER_BROWSERS)"
  [[ "$workers" =~ ^[1-8]$ ]] || workers=2
  onion="$(env_get "$APP_DIR/.env" KSAN_ONION_DOMAIN)"
  if [[ "$domain" == *.onion ]]; then host_mode=onion; elif [[ "$domain" =~ \.(loc|test|localhost|local)$ ]]; then host_mode=local; else host_mode=public; fi
  python3 - "$STATE_DIR/install.json" "$APP_DIR" "$domain" "$workers" "$PHP_VERSION" "$FPM_SERVICE" "$FPM_SOCKET" "$FPM_REUSE_EXISTING" "$VERSION" "$APP_VERSION" "$host_mode" "$onion" <<'PYSTATECREATE'
import json,os,sys,tempfile,datetime
path,app,domain,workers,php,service,socket,reused,manager,appver,mode,onion=sys.argv[1:13]
data={}
if os.path.isfile(path):
    try:
        with open(path,encoding='utf-8') as f: data=json.load(f)
    except Exception: data={}
data.update(app_dir=app,domain=domain,workers=int(workers),php_version=php,fpm_service=service,fpm_socket=socket,fpm_reused=reused.lower()=='true',manager_version=manager,app_version=appver,host_mode=mode,updated_at=datetime.datetime.now(datetime.timezone.utc).isoformat())
if onion and len(onion)==62 and onion.endswith('.onion'): data['onion_domain']=onion
data.setdefault('installed_at',data.get('created_at',datetime.datetime.now(datetime.timezone.utc).isoformat()))
fd,tmp=tempfile.mkstemp(prefix='.install-state-',dir=os.path.dirname(path))
try:
    with os.fdopen(fd,'w',encoding='utf-8') as f: json.dump(data,f,ensure_ascii=False,indent=2); f.write('\n'); f.flush(); os.fsync(f.fileno())
    os.chmod(tmp,0o600); os.chown(tmp,0,0); os.replace(tmp,path)
finally:
    if os.path.exists(tmp): os.unlink(tmp)
print('install.json восстановлен из фактической конфигурации KSAN.')
PYSTATECREATE
}

update_cmd(){
  need_root
  [[ -x "$PHP_BIN" ]] || die "Не удалось определить PHP KSAN; проверьте $STATE_DIR/install.json"
  local bundle="" zip staging oldv newv
  while (($#)); do case "$1" in --bundle) bundle="${2:-}"; shift 2;; *) die "Неизвестный параметр update: $1";; esac; done
  [[ -f "$APP_DIR/artisan" && -f "$APP_DIR/.env" ]] || die "KSAN не установлен в $APP_DIR"
  find_bundle "$bundle"; zip="$BUNDLE_ZIP"
  [[ -f "$bundle/ksan-manager.sh" ]] && install -o root -g root -m 0755 "$bundle/ksan-manager.sh" /usr/local/sbin/ksan-manager
  detect_existing_ksan_fpm
  oldv="$(grep -oE 'v[0-9]+\.[0-9]+\.[0-9]+' "$APP_DIR/README_KSAN.md" | head -1 | tr -d v || true)"
  newv="$(unzip -p "$zip" README_KSAN.md | grep -oE 'v[0-9]+\.[0-9]+\.[0-9]+' | head -1 | tr -d v || true)"
  [[ -n "$newv" ]] || die "Не удалось определить версию обновления"
  if [[ -n "$oldv" ]] && [[ "$(printf '%s\n%s\n' "$oldv" "$newv" | sort -V | head -1)" != "$oldv" ]]; then die "Обновление $newv старее установленной $oldv (downgrade запрещён)"; fi
  say "Автоматическая резервная копия при обновлении не создаётся. Резервные копии создаются пользователем вручную из административной панели."
  # Preflight existing vendor permissions BEFORE pausing Cron or entering maintenance.
  normalize_vendor_permissions
  resolve_php_cli_runtime
  RUNTIME_UPDATE_IN_PROGRESS=1
  staging="$(mktemp -d /tmp/ksan-update.XXXXXX)"
  unzip -q "$zip" -d "$staging"
  [[ -f "$staging/ksan-install.php" && -d "$staging/app/Ksan" ]] || { rm -rf "$staging"; die "Архив обновления не содержит исходники KSAN"; }
  if [[ -f "$CRON_FILE" ]]; then mv "$CRON_FILE" "$STATE_DIR/cron-paused"; CRON_PAUSED=1; fi
  php_app artisan down --retry=60 || true
  stop_ksan
  rsync -a --exclude='.env' --exclude='vendor/' --exclude='storage/' --exclude='bootstrap/cache/' "$staging/" "$APP_DIR/"
  chown "$APP_USER:$APP_GROUP" "$APP_DIR"
  chmod 0750 "$APP_DIR"
  if [[ -f "$bundle/ksan-manager.sh" ]]; then install -o root -g root -m 0755 "$bundle/ksan-manager.sh" /usr/local/sbin/ksan-manager; fi
  rm -rf "$staging"
  chown -R www-data:www-data "$APP_DIR/app" "$APP_DIR/bootstrap" "$APP_DIR/config" "$APP_DIR/routes" "$APP_DIR/resources" "$APP_DIR/public" "$APP_DIR/database" "$APP_DIR/docs" 2>/dev/null || true
  ksan_test_access "$APP_DIR"
  # The updater executes the CLI bootstrap as www-data after root extracts the bundle.
  chown www-data:www-data "$APP_DIR/ksan-install.php" "$APP_DIR/ksan-parser-dependencies.php" "$APP_DIR/.env.ksan.example"
  chmod 0640 "$APP_DIR/ksan-install.php" "$APP_DIR/ksan-parser-dependencies.php" "$APP_DIR/.env.ksan.example"
  chown www-data:www-data "$APP_DIR/.env"; chmod 0600 "$APP_DIR/.env"
  merge_env_missing "$APP_DIR/.env" "$APP_DIR/.env.ksan.example"
  migrate_browser_window_defaults
  local current_app_env current_debug
  current_app_env="$(env_get "$APP_DIR/.env" APP_ENV)"
  current_debug="$(env_get "$APP_DIR/.env" APP_DEBUG)"
  if [[ "${current_app_env,,}" == production && "${current_debug,,}" == true ]]; then
    set_env "$APP_DIR/.env" APP_DEBUG false
    say "APP_DEBUG отключён для production; остальные пользовательские параметры .env сохранены."
  fi
  validate_env_before_composer
  # Refresh lock-file dependencies on update with a valid .env and no proxy.
  runuser -u www-data -- env -u KSAN_INSTALL_PROXY -u ALL_PROXY -u all_proxy -u HTTP_PROXY -u HTTPS_PROXY -u http_proxy -u https_proxy -u FTP_PROXY -u ftp_proxy HOME="$HOME_DIR" COMPOSER_HOME="$HOME_DIR/.composer" COMPOSER_CACHE_DIR="$HOME_DIR/.cache/composer" COMPOSER_PROCESS_TIMEOUT=1800 COMPOSER_MAX_PARALLEL_HTTP=2 NO_PROXY="*" no_proxy="*" KSAN_COMPOSER_RETRIES=5 KSAN_COMPOSER_RETRY_DELAY=5 KSAN_COMPOSER_BINARY="$COMPOSER_PHAR" PATH="/usr/bin:/bin" "$PHP_BIN" "$APP_DIR/ksan-install.php" --prepare-only
  validate_env_before_composer
  php_app artisan config:clear
  if [[ -f "$ETC_DIR/tor-instance.managed" || -f "$ETC_DIR/tor-reused.managed" ]]; then
    ensure_ksan_hidden_service
    bind_ksan_onion_to_nginx
    persist_onion_domain
  fi
  php_app artisan ksan:upgrade
  php_app artisan config:cache
  php_app artisan up
  systemctl enable --now "$FPM_SERVICE"
  local workers headless display xauthority wayland
  workers="$(env_get "$APP_DIR/.env" KSAN_PARSER_BROWSERS)"
  [[ "$workers" =~ ^[1-8]$ ]] || workers="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("workers",2))' "$STATE_DIR/install.json" 2>/dev/null || echo 2)"
  headless="$(env_get "$APP_DIR/.env" KSAN_PARSER_HEADLESS)"
  case "${headless,,}" in false|0|no) headless=false;; true|1|yes|"") headless=true;; *) die "Некорректный KSAN_PARSER_HEADLESS=$headless";; esac
  display=""; xauthority=""; wayland=""
  if [[ "$headless" == false ]]; then
    discover_desktop_session
    display="$BROWSER_DISPLAY"; xauthority="$BROWSER_XAUTHORITY"; wayland="$BROWSER_WAYLAND"
  fi
  write_worker_runtime_config "$workers" "$headless" "$display" "$xauthority" "$wayland"
  systemctl enable --now cron supervisor
  start_and_verify_supervisor "$workers"
  if [[ -f "$STATE_DIR/cron-paused" ]]; then rm -f "$STATE_DIR/cron-paused"; CRON_PAUSED=0; fi
  write_install_state
  RUNTIME_UPDATE_IN_PROGRESS=0
  say "Обновление $oldv → $newv завершено. Существующий .env и все его значения сохранены; конфигурации Supervisor/Cron восстановлены и проверены."
}

ssl_cmd(){
  need_root
  [[ -x "$PHP_BIN" ]] || die "Не удалось определить PHP KSAN; проверьте $STATE_DIR/install.json"
  local domain onion
  [[ -f "$STATE_DIR/install.json" ]] || die "Менеджер не обнаружил установленный KSAN"
  domain="$("$PHP_BIN" -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["domain"]??"";' "$STATE_DIR/install.json")"
  onion="$("$PHP_BIN" -r '$j=json_decode(file_get_contents($argv[1]),true); echo $j["onion_domain"]??"";' "$STATE_DIR/install.json")"
  [[ -n "$domain" ]] || die "Неизвестен домен KSAN"
  [[ "$domain" != *.onion && "$domain" != *.loc && "$domain" != *.test && "$domain" != *.localhost && "$domain" != *.local ]] || die "Certbot не выпускает публичные сертификаты для .onion и локальных имён; оставьте HTTP либо настройте свой сертификат."
  if ! command -v certbot >/dev/null; then
    apt-get -s --no-upgrade install certbot
    confirm "Установить Certbot из репозитория текущего дистрибутива?" || die "Certbot не установлен; HTTPS не настроен"
    NEEDRESTART_MODE=l apt-get --no-upgrade install -y certbot
  fi
  certbot certonly --webroot -w "$APP_DIR/public" --cert-name ksan-ai -d "$domain"
  local cert="/etc/letsencrypt/live/ksan-ai/fullchain.pem" key="/etc/letsencrypt/live/ksan-ai/privkey.pem"
  [[ -s "$cert" && -s "$key" ]] || die "Сертификат не найден"
  [[ -z "$onion" || "$onion" =~ ^[a-z2-7]{56}\.onion$ ]] || die "В install.json записан некорректный Onion-домен."
  cat > "$NGINX_SITE" <<EOF
server {
 listen 80; listen [::]:80; server_name $domain;
 location ^~ /.well-known/acme-challenge/ { root $APP_DIR/public; }
 location / { return 301 https://\$host\$request_uri; }
}
EOF
  if [[ -n "$onion" ]]; then
    cat >> "$NGINX_SITE" <<EOF
server {
 listen 127.0.0.1:80;
 server_name $onion;
 root $APP_DIR/public; index index.php; charset utf-8; client_max_body_size 2050m; server_tokens off;
 access_log $LOG_DIR/nginx-onion-access.log; error_log $LOG_DIR/nginx-onion-error.log warn;
 location / { try_files \$uri \$uri/ /index.php?\$query_string; }
 location = /search/message { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php; fastcgi_param SCRIPT_NAME /index.php; fastcgi_pass unix:$FPM_SOCKET; fastcgi_buffering off; fastcgi_read_timeout 720s; fastcgi_send_timeout 720s; gzip off; }
 location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php; fastcgi_pass unix:$FPM_SOCKET; fastcgi_read_timeout 720s; }
 location ~ \\.php(?:/|\$) { return 404; }
 location ~ /\\.(?!well-known(?:/|\$)) { deny all; }
}
EOF
  fi
  cat >> "$NGINX_SITE" <<EOF
server {
 listen 443 ssl http2; listen [::]:443 ssl http2; server_name $domain;
 root $APP_DIR/public; index index.php; charset utf-8; client_max_body_size 2050m; server_tokens off;
 ssl_certificate $cert; ssl_certificate_key $key;
 access_log $LOG_DIR/nginx-access.log; error_log $LOG_DIR/nginx-error.log warn;
 location / { try_files \$uri \$uri/ /index.php?\$query_string; }
 location = /search/message { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php; fastcgi_param SCRIPT_NAME /index.php; fastcgi_pass unix:$FPM_SOCKET; fastcgi_buffering off; fastcgi_read_timeout 720s; fastcgi_send_timeout 720s; gzip off; }
 location = /index.php { include fastcgi_params; fastcgi_param SCRIPT_FILENAME $APP_DIR/public/index.php; fastcgi_pass unix:$FPM_SOCKET; fastcgi_read_timeout 720s; }
 location ~ \\.php(?:/|\$) { return 404; }
 location ~ /\\.(?!well-known(?:/|\$)) { deny all; }
}
EOF
  nginx -t && systemctl reload nginx
  set_env "$APP_DIR/.env" APP_URL "https://$domain"
  set_env "$APP_DIR/.env" KSAN_ADMIN_HTTPS_ONLY true
  set_env "$APP_DIR/.env" SESSION_SECURE_COOKIE true
  php_app artisan config:clear; php_app artisan config:cache
  say "HTTPS включён для $domain; Onion-доступ продолжает работать по HTTP через Tor."
}

status_cmd(){
  echo "KSAN Manager $VERSION; app=$APP_DIR; PHP=${PHP_VERSION:-not-detected}"
  systemctl status "$FPM_SERVICE" --no-pager || true
  supervisorctl status 2>/dev/null | awk '$1 ~ /^ksanai[-:]/ {print}' || true
  if [[ -f "$ETC_DIR/tor-reused.managed" ]]; then
    echo "Tor: reusing existing host instance (not managed by KSAN)"
    systemctl status tor@default.service --no-pager || true
    pgrep -a -x tor || true
  else
    echo "Tor: dedicated KSAN instance"
    systemctl status "tor@$TOR_INSTANCE.service" --no-pager || true
  fi
  ss -lntp | awk 'NR==1 || /:905[0-9]([[:space:]]|$)|:9060([[:space:]]|$)/' || true
  [[ -f "$STATE_DIR/install.json" ]] && cat "$STATE_DIR/install.json" || true
}

doctor_cmd(){
  need_root
  [[ -x "$PHP_BIN" && -x "$PHP_FPM_BIN" ]] || die "Не удалось определить установленную версию PHP KSAN; проверьте $STATE_DIR/install.json"
  [[ -f "$APP_DIR/artisan" ]] || die "Не найден $APP_DIR/artisan"
  detect_existing_ksan_fpm
  resolve_php_cli_runtime
  nginx -t
  if [[ -f "$ETC_DIR/tor-reused.managed" ]]; then pgrep -x tor >/dev/null || die "Существующий процесс Tor не запущен"; else systemctl is-active --quiet "tor@$TOR_INSTANCE.service" || die "Tor instance KSAN не запущен"; fi
  command -v torsocks >/dev/null || die "torsocks не установлен"
  [[ -d "$ETC_DIR/torsocks" ]] || die "Профили torsocks KSAN отсутствуют"
  for p in $(seq 9050 9060); do ss -H -ltn | awk '{print $4}' | grep -Eq ":${p}$" || die "Tor SOCKS listener $p не слушает"; done
  [[ -n "$FPM_CONFIG" && -f "$FPM_CONFIG" && -n "$FPM_INI" && -f "$FPM_INI" ]] || die "Не удалось определить фактические PHP-FPM конфигурацию и php.ini."
  "$PHP_FPM_BIN" --test --fpm-config "$FPM_CONFIG" -c "$FPM_INI"
  runuser -u www-data -- env HOME="$HOME_DIR" PHPRC="$PHP_CLI_INI" PHP_INI_SCAN_DIR="$PHP_CLI_SCAN_DIR" "$PHP_REAL_BIN" -c "$PHP_CLI_INI" "$APP_DIR/artisan" ksan:doctor
  runuser -u www-data -- env HOME="$HOME_DIR" PHPRC="$PHP_CLI_INI" PHP_INI_SCAN_DIR="$PHP_CLI_SCAN_DIR" KSAN_PHP_CLI_BINARY="$PHP_REAL_BIN" KSAN_PHP_CLI_INI="$PHP_CLI_INI" KSAN_PHP_CLI_SCAN_DIR="$PHP_CLI_SCAN_DIR" "$PHP_REAL_BIN" -c "$PHP_CLI_INI" "$APP_DIR/artisan" schedule:list
  supervisorctl status 2>/dev/null | awk '$1 ~ /^ksanai[-:]/ {print}'
}

remove_cmd(){
  need_root
  local purge="false"
  while (($#)); do case "$1" in --purge-data) purge=true; shift;; *) die "Неизвестный параметр remove: $1";; esac; done
  [[ -f "$STATE_DIR/install.json" ]] || die "Нет записи установленного KSAN"
  echo "Будут удалены только службы и конфигурации KSAN. Nginx/PHP/Supervisor/Chrome не удаляются."
  if [[ "$purge" == true ]]; then
    confirm "ВНИМАНИЕ: без консольной резервной копии удалить код, .env, базы, профили и изображения KSAN? Резервные копии создаются только из административной панели. Продолжить?" || die "Отменено"
  else
    confirm "Отключить службы KSAN, сохранив каталог приложения и данные?" || die "Отменено"
  fi
  stop_ksan
  remove_tor_stack
  rm -f "$SUPERVISOR_FILE" "$CRON_FILE" /etc/logrotate.d/ksan-ai "$NGINX_LINK" "$NGINX_SITE"
  systemctl disable "$FPM_SERVICE" 2>/dev/null || true
  rm -f "/etc/systemd/system/$FPM_SERVICE.service"
  systemctl daemon-reload
  supervisorctl reread; supervisorctl update
  nginx -t && systemctl reload nginx
  if [[ "$purge" == true ]]; then rm -rf -- "$APP_DIR" "$HOME_DIR" "$LOG_DIR"; fi
  if [[ -f "$STATE_DIR/install.json" ]]; then
    local saved_mode saved_domain
    saved_mode="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("host_mode",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
    saved_domain="$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1])).get("domain",""))' "$STATE_DIR/install.json" 2>/dev/null || true)"
    if [[ "$saved_mode" == local && "$saved_domain" =~ ^[a-z0-9.-]+$ ]]; then
      escaped_domain="${saved_domain//./\\.}"
      sed -i "/^[[:space:]]*127\.0\.0\.1[[:space:]]\+$escaped_domain[[:space:]]\+# KSAN-MANAGER$/d" /etc/hosts
    fi
  fi
  if [[ -f /etc/nginx/conf.d/ksan-server-names-hash.conf ]] && grep -q '^# KSAN-MANAGER generated for v3 onion server_name$' /etc/nginx/conf.d/ksan-server-names-hash.conf; then
    rm -f /etc/nginx/conf.d/ksan-server-names-hash.conf
    nginx -t && systemctl reload nginx
  fi
  rm -rf -- "$ETC_DIR" "$STATE_DIR"
  rm -f /usr/local/sbin/ksan-manager
  say "Службы KSAN удалены. Общие системные пакеты и другие проекты сохранены."
}

browser_monitor_cmd(){
  need_root
  local follow=false
  [[ "${1:-}" == "--follow" ]] && follow=true
  local db="$APP_DIR/storage/app/private/ksan/parser/parser.sqlite"
  [[ -f "$db" ]] || die "База парсера не найдена: $db"
  while true; do
    [[ "$follow" == false ]] || clear
    echo "KSAN Browser Monitor — $(date -Is)"
    supervisorctl status 'ksanai:ksanai-parser_*' 2>/dev/null || true
    echo
    sqlite3 -header -column "$db" "SELECT substr(id,1,12) AS run,marketplace,profile,step,status,stage,authentication,target_origin,CASE WHEN headless=1 THEN 'headless' ELSE 'headed' END AS mode,pid,datetime(heartbeat_at,'unixepoch','localtime') AS heartbeat FROM parser_runs ORDER BY started_at DESC LIMIT 25;" 2>/dev/null || true
    echo
    ps -eo pid,ppid,stat,etime,args | grep -E '[c]hrome|[C]hromeDriver' | head -n 35 || true
    if [[ "$follow" == true ]]; then sleep 3; else break; fi
  done
}

usage(){ cat <<EOF
KSAN Manager $VERSION (embedded application $APP_VERSION)
Usage:
  ksan-manager install --bundle DIR [--dir PATH]
  ksan-manager update --bundle DIR
  ksan-manager reinstall --bundle DIR
  ksan-manager ssl
  ksan-manager status
  ksan-manager doctor
  ksan-manager browser-monitor [--follow]
  ksan-manager tor-install
  ksan-manager tor-status
  ksan-manager tor-test
  ksan-manager tor-onion
  ksan-manager remove [--purge-data]

Bundle directory must contain ksan-app.zip. All commands require root except help.
EOF
}

cmd="${1:-help}"; shift || true
if [[ "$cmd" != help && "$cmd" != -h && "$cmd" != --help ]]; then
  need_root
  install -d -m 0755 /run/lock
  exec 9>/run/lock/ksan-manager.lock
  flock -n 9 || die "Другой процесс ksan-manager уже выполняется"
fi
case "$cmd" in
 install) install_cmd "$@";;
 update) update_cmd "$@";;
 reinstall) reinstall_cmd "$@";;
 ssl) ssl_cmd "$@";;
 status) status_cmd;;
 doctor) doctor_cmd;;
 browser-monitor) browser_monitor_cmd "$@";;
 tor-install) tor_install_cmd;;
 tor-status) tor_status_cmd;;
 tor-test) tor_test_cmd;;
 tor-onion) tor_onion_cmd;;
 remove) remove_cmd "$@";;
 help|-h|--help) usage;;
 *) usage; die "Неизвестная команда: $cmd";;
esac
