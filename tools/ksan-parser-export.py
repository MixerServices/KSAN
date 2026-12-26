#!/usr/bin/env python3
"""Пакет локальных правок парсера относительно baseline поставки; никаких БД/профилей/.env."""
from __future__ import annotations
import argparse
import hashlib
import json
import os
import sys
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
BASELINE = ROOT / 'resources/ksan/parser-baseline.json'
EXACT = {
    'app/Ksan/Admin/CatalogEditor.php',
    'app/Ksan/Admin/Controller.php',
    'app/Ksan/Admin/DomainController.php',
    'app/Ksan/Admin/Guide.php',
    'app/Ksan/Admin/Hierarchy.php',
    'app/Ksan/Admin/Navigation.php',
    'app/Ksan/Admin/Pagination.php',
    'app/Ksan/Admin/ParserSettings.php',
    'app/Ksan/Admin/RecordPolicy.php',
    'app/Ksan/Admin/Registry.php',
    'app/Ksan/Admin/SyncController.php',
    'app/Ksan/Admin/SystemSettings.php',
    'app/Ksan/Admin/SystemSettingsSchema.php',
    'app/Ksan/Catalog.php',
    'app/Ksan/Console/DomainsCheckCommand.php',
    'app/Ksan/Console/InstallCommand.php',
    'app/Ksan/Console/Toolkit.php',
    'app/Ksan/Console/UpgradeCommand.php',
    'app/Ksan/DeliveryTypes.php',
    'app/Ksan/DomainMigration.php',
    'app/Ksan/DomainUrls.php',
    'app/Ksan/Feed.php',
    'app/Ksan/InventoryGeography.php',
    'app/Ksan/LinkMonitor.php',
    'app/Ksan/MarketplaceDomains.php',
    'app/Ksan/Middleware/RuntimeSettings.php',
    'app/Ksan/Schema.php',
    'app/Providers/KsanServiceProvider.php',
    'config/ksan-captcha.php',
    'config/ksan-parser.php',
    'database/ksan/catalog.sql',
    'database/ksan/parser.sql',
    'database/ksan/state.sql',
    'docs/PARSER.md',
    'public/ksan/admin.css',
    'public/ksan/theme.css',
    'resources/ksan/parser/bumerang-products.js',
    'resources/views/ksan/admin/domain-health.blade.php',
    'resources/views/ksan/admin/edit.blade.php',
    'resources/views/ksan/admin/header.blade.php',
    'resources/views/ksan/admin/nav-items.blade.php',
    'resources/views/ksan/admin/pagination.blade.php',
    'resources/views/ksan/admin/parser-accounts.blade.php',
    'resources/views/ksan/admin/parser-settings.blade.php',
    'resources/views/ksan/admin/product-sync-controls.blade.php',
    'resources/views/ksan/admin/records.blade.php',
    'resources/views/ksan/admin/sync-controls.blade.php',
    'routes/ksan-admin.php',
    'tests/ksan/domain_transport_v20.php',
    'tests/ksan/image_download_v23.php',
    'tests/ksan/link_transport_v21.php',
    'tests/ksan/system_settings.php',
    'tests/ksan/v35_concurrency.php',
    'tests/ksan/v35_workflow.php',
    'tests/ksan/v36_concurrency.php',
    'tests/ksan/v36_fixture.php',
    'tests/ksan/v36_safety.php',
    'tests/ksan/v36_workflow.php',
    'tests/ksan/v37_delivery_workflow.php',
    'tests/ksan/v37_inventory.php',
    'tests/ksan/v37_sources.php',
}

def allowed(name: str) -> bool:
    """Только исходники из явного списка; не runtime, не произвольный файл проекта."""
    p = Path(name)
    if p.is_absolute() or '..' in p.parts or any(part.startswith('.') for part in p.parts):
        return False
    if name in EXACT:
        return True
    if name.startswith(('app/Ksan/Parser/', 'app/Ksan/Console/Parser/', 'app/Ksan/Captcha/', 'app/Ksan/Console/Captcha/', 'app/Ksan/Setup/')):
        return p.suffix in {'.php', '.md'}
    if name.startswith(('tests/ksan/parser', 'tests/ksan/captcha')):
        return p.suffix in {'.php', '.py'} and len(p.parts) == 3
    return False

def source_paths() -> list[str]:
    return sorted(p.relative_to(ROOT).as_posix() for p in ROOT.rglob('*')
                  if p.is_file() and allowed(p.relative_to(ROOT).as_posix()))

def checked_bytes(name: str) -> bytes:
    path = ROOT / name
    if not allowed(name) or any(p.is_symlink() for p in [path, *path.parents] if p != ROOT and ROOT in p.parents):
        raise ValueError(f'Недопустимый путь или symlink: {name}')
    if path.stat().st_size > 2_000_000:
        raise ValueError(f'Слишком большой исходник: {name}')
    return path.read_bytes()

def digest(data: bytes) -> str:
    return hashlib.sha256(data).hexdigest()

def main() -> int:
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--list', action='store_true', help='Показать правки без создания ZIP')
    ap.add_argument('--output', default='ksan-parser-local-changes.zip', help='Новый ZIP; существующий файл не перезаписывается')
    args = ap.parse_args()
    baseline = json.loads(BASELINE.read_text(encoding='utf-8'))
    known = baseline['files']
    if not isinstance(known, dict) or not all(isinstance(v, str) and allowed(k) for k, v in known.items()):
        raise ValueError('Некорректный baseline')
    current = set(source_paths())
    changes, contents = [], {}
    for name in sorted(current | set(known)):
        data = checked_bytes(name) if name in current else None
        sha = digest(data) if data is not None else None
        if sha != known.get(name):
            changes.append({'path': name, 'base_sha256': known.get(name), 'sha256': sha,
                            'action': 'deleted' if data is None else ('modified' if name in known else 'added')})
            if data is not None:
                contents[name] = data
    manifest = {'base_build': baseline['build'], 'changes': changes,
                'notice': 'Только исходники. Проверьте отсутствие вручную вписанных секретов перед передачей.'}
    if args.list or not changes:
        print(json.dumps(manifest, ensure_ascii=False, indent=2))
        return 0
    output = Path(args.output).expanduser().resolve()
    output.parent.mkdir(parents=True, exist_ok=True)
    with output.open('xb') as handle:
        os.chmod(output, 0o600)
        with zipfile.ZipFile(handle, 'w', compression=zipfile.ZIP_DEFLATED) as archive:
            archive.writestr('LOCAL_CHANGES.json', json.dumps(manifest, ensure_ascii=False, indent=2))
            for name, data in contents.items():
                archive.writestr(name, data)
    print(f'Создано: {output}\nПравок: {len(changes)}. Проверьте исходники на вписанные вручную секреты перед отправкой.')
    return 0

if __name__ == '__main__':
    try:
        raise SystemExit(main())
    except (OSError, ValueError, KeyError, TypeError, zipfile.BadZipFile) as exc:
        print(f'Экспорт не выполнен: {exc}', file=sys.stderr)
        raise SystemExit(1)
