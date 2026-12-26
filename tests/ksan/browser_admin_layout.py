"""Questions, layout and form integrity. Uses the same isolated PHP views as the admin tests."""
from pathlib import Path
import json,shutil,subprocess
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2]
pages=json.loads(subprocess.check_output(['php','tests/ksan/admin_redesign_fixture.php'],cwd=root))
errors=[]
def serve(route):
    name=route.request.url.split('?')[0].split('/')[-1]
    path=root/'public/ksan'/name
    if name in pages:
        route.fulfill(body=pages[name],content_type='text/html',headers={'Content-Security-Policy':"default-src 'self'; style-src 'self'; script-src 'self'; base-uri 'self'; form-action 'self'"})
    elif path.is_file() and path.suffix in ('.js','.css','.svg'):route.fulfill(path=path)
    else:route.abort()

with sync_playwright() as pw:
    browser=pw.chromium.launch(executable_path=shutil.which('chromium'),args=['--no-sandbox'])
    for width in [320,390,768,820,1024,1280,1440]:
        mobile=width<=390
        p=browser.new_page(viewport={'width':width,'height':844},has_touch=mobile,is_mobile=mobile)
        p.route('**/*',serve)
        p.on('pageerror',lambda error:errors.append(str(error)))
        p.set_default_timeout(4000)
        def go(key):
            p.goto('http://ksan.test/'+key)
            assert p.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),(key,width)
        def question(btn,mode):
            btn.scroll_into_view_if_needed()
            btn.focus()
            if mode=='touch':btn.tap()
            elif mode=='keyboard':btn.press('Enter')
            else:btn.click()
            dialog=p.locator('dialog[open]')
            assert dialog.is_visible() and dialog.locator('p').inner_text().strip()
            assert dialog.evaluate('(d)=>{let r=d.getBoundingClientRect();return r.left>=0&&r.top>=0&&r.right<=innerWidth+1&&r.bottom<=innerHeight+1}')
            if mode=='touch':dialog.locator('button').tap()
            elif mode=='keyboard':p.keyboard.press('Escape')
            else:p.mouse.click(2,2)
            p.locator('.help-trigger[aria-expanded=true]').wait_for(state='detached')
            assert btn.evaluate('b=>document.activeElement===b')
        go('overview')
        question(p.locator('.metric-label button').first,'touch' if mobile else 'mouse')
        go('settings')
        assert p.locator('[data-setting]').count()==p.locator('.setting-caption button.help-trigger').count()
        form=p.locator('form[data-system-settings]')
        before=form.evaluate('f=>Array.from(new FormData(f))')
        question(p.locator('.setting-caption button').nth(1),'keyboard')
        assert before==form.evaluate('f=>Array.from(new FormData(f))')
        p.locator('[data-find-setting]').fill('последний успешный курс')
        assert p.locator('#value-KSAN_RATES_TIMEOUT').is_visible()
        go('platform')
        question(p.locator('.guided-field .help-trigger').first,'touch' if mobile else 'keyboard')
        go('scanners')
        assert p.locator('.sync-actions button').count()>0
        assert p.evaluate('''() => [...document.querySelectorAll('.sync-actions button')].every(b=>b.scrollWidth<=b.clientWidth+1 && b.getBoundingClientRect().right<=innerWidth)''')
        go('pending-platforms')
        assert p.locator('.tool-search input').evaluate('el=>parseFloat(getComputedStyle(el).paddingLeft)>=36')
        if not mobile and width>=1280:
            boxes=p.locator('.record-filter input#q,.record-filter select,.record-filter button').evaluate_all('els=>els.map(e=>e.getBoundingClientRect().bottom)')
            assert max(boxes)-min(boxes)<=1,(width,boxes)
        go('media')
        bulk=p.locator('[data-bulk-form]')
        if bulk.count() and bulk.locator('option[value=delete]').count():
            assert not bulk.locator('.bulk-confirm').is_visible()
            bulk.locator('select[name=action]').select_option('delete')
            assert bulk.locator('.bulk-confirm').is_visible()
        print('OK',width,'help, focus, values, controls',flush=True)
        p.close()
    assert not errors,errors
    browser.close()
