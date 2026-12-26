#!/usr/bin/env bash
# KSAN GitHub distribution. Keep the checkout separate from live data.
set -Eeuo pipefail
umask 077
root="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
if [[ $# != 1 ]]; then echo "Usage: bash install.sh check|install|update" >&2; exit 2; fi
case "$1" in
  check) ;;
  install|update)
    if (( EUID != 0 )); then echo "Запустите sudo bash install.sh $1" >&2; exit 2; fi
    target="$(realpath -m "${KSAN_APP_DIR:-/var/www/ksan.ai}")"
    if [[ "$root/" == "$target/"* || "$target/" == "$root/"* ]]; then
      echo 'Держите копию Git отдельно от установленного приложения.' >&2; exit 2
    fi
    if [[ $1 == update && ( ! -f "$target/artisan" || ! -f "$target/.env" ) ]]; then
      echo "В $target нет установленного KSAN. Обновление отменено." >&2; exit 1
    fi
    if [[ $1 == install && ( -e "$target/.env" || -e "$target/artisan" ) ]]; then
      echo 'Обнаружена существующая установка. Используйте update.' >&2; exit 1
    fi
    ;;
  *) echo "Usage: bash install.sh check|install|update" >&2; exit 2 ;;
esac
for cmd in python3 unzip sha256sum; do
  command -v "$cmd" >/dev/null || { echo "Не найден $cmd" >&2; exit 1; }
done
work="$(mktemp -d /tmp/ksan-github.XXXXXXXX)"
trap 'rm -rf -- "$work"' EXIT
(
  cd "$root"
  sha256sum --quiet -c MANIFEST.sha256
  cp installer/ksan-manager.sh installer/VERSION.txt "$work/"
  bash -n "$work/ksan-manager.sh"
  python3 -I - "$work" <<'PY'
from pathlib import Path
import hashlib, sys, zipfile
out = Path(sys.argv[1])
manager, app = [line.split()[-1] for line in (out/'VERSION.txt').read_text().splitlines()]
script = (out/'ksan-manager.sh').read_text()
for key, value in [('VERSION', manager), ('APP_VERSION', app)]:
    if f'{key}="{value}"' not in script.splitlines():
        sys.exit('Несовпадение версии '+key)
if not Path('README_KSAN.md').read_text().startswith('# KSAN v'+app+' '):
    sys.exit('Несовпадение версии приложения')
def put(z, name, data):
    entry = zipfile.ZipInfo(name)
    entry.external_attr = 0o100644 << 16
    z.writestr(entry, data, compress_type=zipfile.ZIP_DEFLATED)
files = {}
with zipfile.ZipFile(out/'ksan-app.zip','w',zipfile.ZIP_DEFLATED) as z:
    for row in Path('MANIFEST.sha256').read_text().splitlines():
        digest, raw = row.split('  ',1)
        p = Path(raw)
        name = p.as_posix()
        if (p.is_absolute() or '..' in p.parts or name in files or p.is_symlink()
            or p.resolve() != Path.cwd()/p or not p.is_file()
            or any(t in p.parts for t in ('.git','storage','vendor','node_modules'))
            or (p.name.startswith('.env') and p.name!='.env.ksan.example')
            or p.suffix in ('.sqlite','.log','.zip','.pem','.key')):
            sys.exit('Недопустимый путь: '+name)
        source = out/p.name if name in ('installer/ksan-manager.sh','installer/VERSION.txt') else p
        data = source.read_bytes()
        if hashlib.sha256(data).hexdigest()!=digest:
            sys.exit('Изменился файл: '+name)
        if p.parts[0]=='installer' or name in ('install.sh','.gitignore'): continue
        files[name]=digest
        put(z, name, data)
    if not {'ksan-install.php','.env.ksan.example','app/Ksan/Setup/Bootstrap.php','README_KSAN.md'} <= files.keys():
        sys.exit('Неполный комплект исходников')
    put(z, 'MANIFEST.sha256',''.join(f'{v}  ./{k}\n' for k,v in sorted(files.items())))
print(f'KSAN {app} / Manager {manager} / {len(files)} файлов приложения')
PY
  cd "$work"
  unzip -tq ksan-app.zip
  sha256sum ksan-app.zip ksan-manager.sh VERSION.txt > SHA256SUMS.txt
)
if [[ $1 == check ]]; then echo 'KSAN CHECK PASS'; exit 0; fi
bash "$work/ksan-manager.sh" "$1" --bundle "$work"
