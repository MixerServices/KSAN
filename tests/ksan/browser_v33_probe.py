#!/usr/bin/env python3
"""Actual production single-document JavaScript executed by Chromium. No live marketplace."""
from pathlib import Path
import json,subprocess,argparse
from playwright.sync_api import sync_playwright
root=Path(__file__).resolve().parents[2]
p=argparse.ArgumentParser();p.add_argument('--out',default='/tmp/ksan-v33-probe.json');args=p.parse_args()
php=r'''require 'tests/ksan/bootstrap.php';$s=\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults();$s=array_replace($s,['success_selector'=>'#account','login_selector'=>'#login','password_selector'=>'#password','submit_selector'=>'#submit','challenge_selector'=>'#captcha','prechallenge_selector'=>'#pre','guest_selector'=>'#guest']);echo json_encode(['normal'=>\App\Ksan\Parser\Browser\PageProbe::script($s,true,true,['auth_currency'=>'#currency','auth_logout'=>'#logout']),'invalid'=>\App\Ksan\Parser\Browser\PageProbe::script(array_replace($s,['success_selector'=>'[']),true,true)],JSON_THROW_ON_ERROR);'''
scripts=json.loads(subprocess.check_output(['php','-r',php],cwd=root,text=True));checks=[]
def ck(v,name):
 checks.append({'name':name,'passed':bool(v)})
 if not v:print('FAIL',name)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
 page=browser.new_page();page.route('**/*',lambda r:r.abort())
 page.set_content('<html><body><div id="account">Личный кабинет</div><span id="currency">1 ₿ = 100 ₽</span><a id="logout" href="/logout">Выйти</a></body></html>');page.evaluate('window.clicks=0;document.addEventListener("click",()=>window.clicks++)')
 def probe():return page.evaluate('(function(){'+scripts['normal']+'})()')
 snap=probe();ck(snap['url']=='about:blank' and snap['health']['uri']==snap['url'],'URL and health belong to same current document')
 ck(snap['bumerang']['currency'] and snap['signals']['authenticated'],'visible auth evidence captured together')
 ck(all(type(x)==bool for x in snap['signals'].values()) and len(snap['signals'])==10,'ten exact boolean selectors, no raw DOM returned')
 ck(not any(snap['protection'].values()),'ordinary page not mistaken for protection')
 page.evaluate('Object.defineProperty(document,"readyState",{configurable:true,get:()=>"interactive"})');ck(probe()['bumerang']['ready'],'interactive document is enough, not waiting for every asset')
 page.eval_on_selector('#currency','e=>e.style.display="none"');page.eval_on_selector('#logout','e=>e.style.display="none"');s=probe();ck(not s['bumerang']['currency'] and not s['bumerang']['logout'],'hidden success signs do not authorize')
 page.eval_on_selector('#account','e=>e.style.visibility="hidden"');ck(not probe()['signals']['authenticated'],'visibility hidden ignored')
 page.eval_on_selector('#account','e=>{e.style.visibility="visible";e.style.opacity="0"}');ck(not probe()['signals']['authenticated'],'transparent marker ignored')
 page.eval_on_selector('#account','e=>{e.style.opacity="1";e.parentElement.style.display="none"}');ck(not probe()['signals']['authenticated'],'hidden ancestor ignored');page.eval_on_selector('body','e=>e.style.display="block"')
 page.evaluate('document.body.insertAdjacentHTML("beforeend",`<form><input id="login"><input id="password" type="password"><button id="submit">Войти</button></form>`)');s=probe();ck(all(s['signals'][k] for k in ['login','password','submit']),'visible form collected consistently')
 page.evaluate('document.body.insertAdjacentHTML("beforeend",`<div id="main-frame-error"><div class="error-code">ERR_NETWORK_CHANGED</div></div>`)');ck(probe()['health']['code']=='ERR_NETWORK_CHANGED','Chrome error-code block collected for safe recovery classification')
 ck(page.evaluate('(function(){'+scripts['invalid']+'})()')=={'invalid_selector':True},'invalid CSS reported instead of false unauthenticated')
 ck(page.evaluate('window.clicks')==0,'every atomic probe is read-only without refresh/click')
 browser.close()
report={'checks':len(checks),'failed':sum(not c['passed'] for c in checks),'tests':checks,'scope':'real Chromium + production JS; synthetic DOM; not Dusk HTTP or a live site'}
Path(args.out).parent.mkdir(parents=True,exist_ok=True);Path(args.out).write_text(json.dumps(report,ensure_ascii=False,indent=2));print(json.dumps({k:v for k,v in report.items() if k!='tests'}));raise SystemExit(bool(report['failed']))
