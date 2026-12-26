"""Private, local test data. Exercise the real CSS and scripts under a self-only CSP."""
import json,shutil,subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2]
pages=json.loads(subprocess.check_output(['php','tests/ksan/admin_redesign_fixture.php'],cwd=root))
errors=[]
with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=shutil.which('chromium'),args=['--no-sandbox'])
    def serve(route):
        name=route.request.url.split('?')[0].split('/')[-1]
        path=root/'public/ksan'/name
        if name in pages:
            route.fulfill(body=pages[name],content_type='text/html',headers={'Content-Security-Policy':"default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'"})
        elif path.is_file() and path.suffix in ['.css','.js','.svg','.webp']:route.fulfill(path=path)
        else:route.abort()
    for width in [320,390,768,1280]:
        p=browser.new_page(viewport={'width':width,'height':900})
        p.set_default_timeout(3500)
        p.route('**/*',serve)
        p.on('pageerror',lambda error:errors.append(str(error)))
        def go(key):p.goto('http://ksan.test/'+key)
        for key in pages:
            go(key)
            assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),(key,width)
            assert not p.locator('form form').count()
        go('overview')
        assert 'pending' in p.locator('.task-links a').first.get_attribute('href')
        p.keyboard.press('/')
        nav=p.locator('[data-nav-search]')
        nav.fill('журнал действий')
        assert p.locator('.nav-link:visible').count()==1
        nav.fill('несуществующийраздел')
        assert p.locator('.nav-link:visible').count()==0
        nav.fill('')
        assert not p.locator('[data-nav-group][open]').count()
        go('restricted')
        assert not p.locator('a[href*="/settings"],a[href*="/backups"],a[href*="/users"]').count()
        go('settings')
        assert p.locator('[data-settings-group]:visible').count()==1
        p.locator('[data-find-setting]').fill('KSAN_ONION_URL')
        field=p.locator('#value-KSAN_ONION_URL')
        assert field.is_visible()
        field.fill('demo')
        p.locator('[data-show-changes]').check()
        assert p.locator('[data-setting]:visible').count()==1
        if p.locator('.setting-picker').is_visible():
            p.locator('.setting-picker').select_option('settings-admin')
        else:
            p.locator('a[href="#settings-admin"]').click()
        assert p.locator('#settings-admin').is_visible()
        assert not field.is_visible()
        assert p.evaluate("new FormData(document.querySelector('[data-system-settings]')).get('settings[KSAN_ONION_URL][value]')")== 'demo'
        p.locator('[data-show-all]').click()
        assert field.is_visible()
        go('login')
        p.locator('.reveal').click()
        assert p.locator('[name=password]').get_attribute('type')=='text'
        go('pending-platforms')
        assert p.locator('[name="filter[status]"]').input_value()=='pending'
        go('search')
        assert p.locator('.hub-links a').count()
        go('platform')
        assert p.locator('.jump a').count()>=3
        p.close()
        print('OK',width,len(pages),flush=True)
    assert not errors,errors
    browser.close()
