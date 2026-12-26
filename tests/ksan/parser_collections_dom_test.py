"""Run production Bumerang extraction JavaScript against offline synthetic DOM in Chromium."""
import json, pathlib, subprocess, shutil
from playwright.sync_api import sync_playwright
ROOT=pathlib.Path(__file__).resolve().parents[2]
code="require 'tests/ksan/bootstrap.php'; $c=App\\Ksan\\Parser\\CollectionConfig::defaults('bumerang'); echo json_encode(array_map(fn($kind)=>App\\Ksan\\Parser\\Modules\\Bumerang\\Extractors::$kind($c),['cities','categories','sellers']));"
scripts=json.loads(subprocess.check_output(['php','-r',code],cwd=ROOT))
checks=[]
def ck(ok,name):checks.append({'name':name,'passed':bool(ok)})
with sync_playwright() as p:
    exe=shutil.which('chromium') or shutil.which('chromium-browser') or shutil.which('google-chrome')
    browser=p.chromium.launch(headless=True,executable_path=exe,args=['--no-sandbox']) if exe else p.chromium.launch(headless=True,args=['--no-sandbox'])
    page=browser.new_page();page.route('**/*',lambda route:route.abort())
    def extract(html,script,url='https://fixture.example/stores?page=1'):
        page.set_content(html)
        return page.evaluate('(location)=>{'+script+'}',{'href':url,'origin':'https://fixture.example'})
    options='<option value="">Ваш город</option>'+''.join(f'<option value="{234+i}">\n Город {i} \n</option>' for i in range(123))
    r=extract('<select name="city">'+options+'</select>',scripts[0]);ck(r['ready'] and len(r['rows'])==123,'unknown option count, placeholder excluded');ck(r['rows'][0]=={'external_id':'234','name':'Город 0'},'city value and whitespace preserved correctly')
    r=extract('<select name="city">'+options+'</select><select name="city">'+options+'</select>',scripts[0]);ck(not r['ready'],'ambiguous select not guessed')
    r=extract('<select name="city"><option value="">Ваш город</option></select>',scripts[0]);ck(not r['ready'],'placeholder only is not success')
    html='''<details><summary> Бытовая\n техника </summary><div><a href="/products?category=1&amp;subcategory=2&amp;page=1">Холодильники</a><a href="/products?category=8&amp;subcategory=5&amp;page=1">Стиралки</a><a href="https://foreign.example/products?category=99&amp;subcategory=99">Foreign</a><a href="?category=1&amp;category=2&amp;subcategory=3">ambiguous</a></div></details><details><summary>Медицина</summary><a href="/products?category=71&amp;subcategory=7">Первая помощь</a></details><details><summary>Юриспруденция</summary><a href="/products?category=13&amp;subcategory=154">Отчеты</a></details>'''
    r=extract(html,scripts[1]);ck(r['ready'] and len(r['rows'])==4,'all details scanned, invalid links excluded');ck(r['conflicts']==1,'mixed parent IDs under one title reported');ck([(x['category_id'],x['subcategory_id']) for x in r['rows']]==[('1','2'),('8','5'),('71','7'),('13','154')],'URL IDs rather than guessed summary ID');ck(r['rows'][0]['category_name']=='Бытовая техника','category whitespace normalized')
    html='''<div><a href="/stores/52"><header><svg style="--rating:4.9"></svg>4.9</header><img class="store-image" src="/storage/stores/8650/logo.jpg" loading="lazy"><h3><svg></svg> жесть | 2017 </h3><button title="211 продаж">2 продажи</button></a></div><a href="https://foreign.example/stores/55"><h3>Foreign</h3><img class="store-image" src="/storage/stores/bad.jpg"></a><a href="/stores/53"><h3>Second</h3><img class="store-image" src="https://foreign.example/logo.jpg"></a><a href="/stores/52"><h3>Duplicate</h3><img class="store-image" src="/storage/stores/other.jpg"></a><div class="pages"><a aria-current="page" href="">1</a><a href="/stores?page=2">2</a><a class="page--last" href="?page=12">12</a><a href="https://foreign.example/stores?page=90">90</a><a href="/else?page=99">99</a></div>'''
    r=extract(html,scripts[2]);ck(r['ready'] and len(r['rows'])==2,'same-origin seller identity and duplicate handling');ck(r['last_page']==12,'relative last page parsed, foreign/path links ignored');ck(r['rows'][0]['external_id']=='52' and r['rows'][0]['name']=='жесть | 2017','seller ID and h3 title');ck(r['rows'][0]['logo_url']=='https://fixture.example/storage/stores/8650/logo.jpg','logo resolved on same origin');ck(r['rows'][1]['logo_url']=='https://foreign.example/logo.jpg','actual cross-origin IMG preserved for scoped transfer');ck(all('sales_count' not in x and 'rating' not in x for x in r['rows']),'no list rating or sales captured');ck(set(r['rows'][0])=={'external_id','name','seller_path','logo_url'},'only normalized public catalog fields leave DOM')
    r=extract('<form><input name="password"></form>',scripts[2]);ck(not r['ready'],'login page cannot be imported as empty seller list')
    browser.close()
report={'suite':'Bumerang collection DOM','checks':len(checks),'failed':sum(not x['passed'] for x in checks),'tests':checks,'scope':'real local Chromium and production JS; external requests aborted'}
print(json.dumps(report,ensure_ascii=False,indent=2));raise SystemExit(bool(report['failed']))
