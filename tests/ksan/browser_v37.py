"""Production templates/CSS/JS with isolated source SQLite data. No live Laravel requests."""
from pathlib import Path
import os,json,re,shutil,subprocess,base64
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2];out=Path(os.getenv('KSAN_TEST_OUTPUT','/tmp/ksan-v37-browser'));out.mkdir(parents=True,exist_ok=True)
f=json.loads(subprocess.check_output(['php','tests/ksan/v37_ui_fixture.php'],cwd=root));(out/'fixtures.json').write_text(json.dumps(f,ensure_ascii=False));checks=[];errors=[]
def ck(v,n):
 checks.append({'name':n,'passed':bool(v)})
 if not v:print('FAIL',n,flush=True)
def prepare(html):
 html=re.sub(r'<script\b[^>]*src=["\'][^"\']+["\'][^>]*></script>','',html,flags=re.I);html=re.sub(r'<link\b[^>]*rel="stylesheet"[^>]*>','',html,flags=re.I)
 css=['admin.css','theme.css','workspace.css']if 'ksan-admin' in html else ['search.css','theme.css']
 for name in ['vexa-avatar.webp','no-image.svg']:
  mime='image/webp'if name.endswith('webp')else'image/svg+xml';uri='data:'+mime+';base64,'+base64.b64encode((root/'public/ksan'/name).read_bytes()).decode();html=re.sub('/ksan/'+re.escape(name)+r'(?:\?h=[a-f0-9]+)?',lambda _:uri,html)
 return html.replace('</head>','<base href="https://ksan.test/"><style>'+''.join((root/'public/ksan'/n).read_text()for n in css)+'</style></head>')
def routing(route):
 u=route.request.url
 if 'operations.status' in u:route.fulfill(status=200,content_type='application/json',body=json.dumps({'status':'done','result':'Проверка завершена в фоне'}))
 else:route.abort()
with sync_playwright()as p:
 b=p.chromium.launch(executable_path=shutil.which('chromium'),headless=True,args=['--no-sandbox'])
 for width in [320,390,768,1280]:
  page=b.new_page(viewport={'width':width,'height':1040});page.set_default_timeout(5000);page.route('**/*',routing);page.on('pageerror',lambda e:errors.append(str(e)))
  for key,html in f.items():
   page.set_content(prepare(html),wait_until='domcontentloaded')
   if 'ksan-admin' in html:page.add_script_tag(path=str(root/'public/ksan/admin.js'))
   ck(page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'),f'{key}@{width}: no document overflow');ck(page.locator('form form').count()==0,f'{key}@{width}: no nested forms')
   if key=='workspace-map':
    page.locator('[data-map-search]').fill('доставки');ck(page.locator('[data-map-item]:visible').count()==1,f'{width}: data map filters sections');page.locator('[data-map-search]').fill('')
   if key=='workspace-platform':
    ck(page.locator('[name="_parser[collection][delivery_url]"]').input_value()=='/products',f'{width}: delivery URL editable');ck(page.locator('[name="_parser[collection][delivery_select]"]').input_value()=='select[name="type"]',f'{width}: delivery selector editable');ck(page.locator('form [name="action"][value="delivery"]').count()==1,f'{width}: delivery action available')
   if key=='backups':
    ck(page.locator('input[name=archive_password][required]').count()>=2,f'{width}: password mandatory create and import');ck(page.locator('input[name=archive_password_confirmation][required]').count()==1,f'{width}: archive confirmation mandatory');ck('.ksan' in page.locator('body').inner_text(),f'{width}: encrypted format explained')
   if key=='employee-security':ck('Обязательная защита' in page.locator('body').inner_text() or 'обязательна' in page.locator('body').inner_text(),f'{width}: employee MFA explanation')
   if key=='record-inventory_positions':ck(page.locator('[name="note_override"]').count()==1 and page.locator('[name="source_id"]').count()==0,f'{width}: only note override editable for source position')
   if key=='record-parser_sync_tasks':ck(page.locator('[data-record-form]').count()==0,f'{width}: task inspector has no mutation form')
   if key=='paired-search':
    ck(page.locator('.seller-pair').count()==1,f'{width}: paired template once');ck('не подтверждено' in page.locator('.seller-pair').inner_text(),f'{width}: confidence not identity assertion');ck(page.locator('.seller-pair .mini').count()==2,f'{width}: both independent cards retained')
   if key=='workspace-operations'and width==390:
    page.wait_for_timeout(1800);ck(page.locator('[data-operation-status="done"]').count()==2,'background status polling updates completed job');ck(page.locator('[data-operation-status="done"] form').count()==0,'completed task cancel removed')
   if key in ['workspace-home','workspace-platform','record-inventory_positions','workspace-map','paired-search','backups','workspace-operations']and width in [390,1280]:
    page.screenshot(path=str(out/f'{key}-{width}.png'),animations='disabled')
   if key=='workspace-map'and width==1280:
    page.locator('[data-nav-search]').fill('доставки');ck(page.locator('.nav-link:visible').count()==1,'navigation search filters visible links')
  page.close();print('viewport',width,'done',flush=True)
 page=b.new_page();script=subprocess.check_output(['php','-r','require "tests/ksan/bootstrap.php";echo App\\Ksan\\Parser\\Modules\\Bumerang\\Extractors::delivery([]);'],cwd=root,text=True)
 page.set_content('<select name="type" style="display:none"><option value="">Выбрать</option><option value="16"> Доставка партнерами </option><option value="8">Без типа</option><option value="10">Получение на складе</option></select><script>window.clicks=0;document.addEventListener("click",()=>clicks++)</script>')
 result=page.evaluate('()=>{'+script+'}');ck(result=={'ready':True,'rows':[{'external_id':'16','name':'Доставка партнерами'},{'external_id':'8','name':'Без типа'},{'external_id':'10','name':'Получение на складе'}]},'delivery DOM exact IDs/text, hidden select, placeholder ignored');ck(page.evaluate('clicks')==0,'delivery collection does not click provider page');page.evaluate('document.querySelector("select").remove()');ck(page.evaluate('()=>{'+script+'}')=={'ready':False},'missing delivery selector not empty success');page.close();b.close()
ck(not errors,'no uncaught JS exceptions')
report={'suite':'v37 workspace and source delivery UI','checks':len(checks),'failed':sum(not x['passed']for x in checks),'tests':checks,'errors':errors,'templates':len(f),'viewports':[320,390,768,1280],'scope':'actual PHP views, CSS and admin JavaScript, source SQLite fixture, mocked network; not installed Laravel'};(out/'validation.json').write_text(json.dumps(report,ensure_ascii=False,indent=2));print(json.dumps({k:v for k,v in report.items()if k!='tests'},ensure_ascii=False));raise SystemExit(bool(report['failed']))
