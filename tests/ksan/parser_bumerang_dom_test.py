"""Offline Chromium DOM tests of PHP-produced selectors/probe; NOT a Dusk session.
All networking and page JavaScript are blocked. No CAPTCHA is solved or submitted.
"""
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
from playwright.sync_api import sync_playwright

root = Path(__file__).resolve().parents[2]
definition = json.loads(subprocess.check_output(['php', str(root/'tests/ksan/parser_bumerang_fixtures.php')], text=True))
checks, snapshots = [], []
def check(ok, name):
    checks.append({'name': name, 'passed': bool(ok)})
    if not ok:
        print('FAIL', name, file=sys.stderr)

with sync_playwright() as p:
    browser = p.chromium.launch(headless=True, executable_path=os.environ.get('CHROMIUM_PATH') or shutil.which('chromium'), args=['--no-sandbox'])
    context = browser.new_context(service_workers='block')
    context.route('**/*', lambda route: route.abort())
    page = context.new_page()
    for name, case in definition['cases'].items():
        # A fresh document keeps per-page globals separate. CSP blocks uploaded/sample JS.
        page.goto('about:blank')
        html = ('<!doctype html><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'">'
                '<base href="https://fixture.example/">'+case['html'])
        page.set_content(html, wait_until='domcontentloaded')
        # The production probe is unchanged, except injected location for this about:blank fixture.
        # Use a local wrapper binding location, not page globals or network requests.
        script = definition['protection_script']
        evidence = page.evaluate('(location) => { '+script+' }', {'href':'https://fixture.example/login', 'origin':'https://fixture.example'})
        visible = {selector: any(el.is_visible() for el in page.locator(selector).all())
                   for selector in set(definition['selectors'].values()) if selector}
        check(all(type(value) is bool for value in evidence.values()), name+': probe returns booleans only')
        check(page.evaluate('typeof window._cf_chl_opt === "undefined"'), name+': inline sample JavaScript was not executed')
        snapshots.append({'name':name, 'expected':case['state'], 'visible':[s for s,v in visible.items() if v], 'protection':evidence})
    browser.close()
# Classify the real DOM signals with the production PHP inspector, not a Python reimplementation.
with tempfile.TemporaryDirectory(prefix='ksan-bumerang-dom-') as folder:
    source = Path(folder)/'signals.json'
    source.write_text(json.dumps(snapshots))
    result = subprocess.run(['php', str(root/'tests/ksan/parser_bumerang.php'), '--dom-signals='+str(source)], text=True, capture_output=True)
    try:
        classifications = json.loads(result.stdout)
    except ValueError:
        raise RuntimeError(result.stdout+result.stderr)
    for item in classifications['results']:
        check(item['state']==item['expected'], item['name']+': PHP state '+item['state'])
    check(result.returncode==0, 'production PHP classifier accepts all supplied DOM fixtures')
report = {'suite':'Bumerang DOM defaults v12.2', 'checks':len(checks), 'failed':sum(not x['passed'] for x in checks),
          'tests':checks, 'states':classifications['results'], 'scope':'Real Chromium via Playwright; offline synthetic HTML; JS blocked; production PHP probe and classification. Not Dusk/network.'}
print(json.dumps(report, ensure_ascii=False, indent=2))
sys.exit(bool(report['failed']))
