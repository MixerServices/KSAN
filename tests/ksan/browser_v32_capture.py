#!/usr/bin/env python3
"""Real Chromium/CDP capture against production bounds/probe JS; synthetic page, no solver calls."""
from pathlib import Path
import argparse, base64, io, json, subprocess
from PIL import Image, ImageDraw
from playwright.sync_api import sync_playwright

root=Path(__file__).resolve().parents[2]
parser=argparse.ArgumentParser();parser.add_argument('--out',default='/tmp/ksan-v32-capture.json');args=parser.parse_args()
php=r'''require 'tests/ksan/bootstrap.php'; echo json_encode(['clip'=>\App\Ksan\Parser\Browser\CaptchaClip::script('#captcha',5),'probe'=>\App\Ksan\Parser\Browser\BumerangProbe::script(['auth_currency'=>'#currency','auth_logout'=>'#logout'])],JSON_THROW_ON_ERROR);'''
scripts=json.loads(subprocess.check_output(['php','-r',php],cwd=root,text=True))
im=Image.new('RGB',(100,40),(255,255,255));d=ImageDraw.Draw(im);d.rectangle((10,10,85,25),fill=(0,0,0));buf=io.BytesIO();im.save(buf,format='PNG');data=base64.b64encode(buf.getvalue()).decode()
checks=[]
def check(value,name):
 checks.append({'name':name,'passed':bool(value)})
 if not value:raise AssertionError(name)
with sync_playwright() as p:
 browser=p.chromium.launch(executable_path='/usr/bin/chromium',headless=True,args=['--no-sandbox'])
 page=browser.new_page(viewport={'width':800,'height':600},device_scale_factor=1)
 html='''<html><head><style>body{margin:0;background:rgb(17,34,51);min-height:1200px}#captcha{position:absolute;left:40px;top:60px;width:100px;height:40px}</style></head><body><img id="captcha" src="data:image/png;base64,'''+data+'''" onclick="window.imageClicks++"><span id="currency">1 ₿ = 100 ₽</span><a id="logout" href="/logout">Выйти</a><script>window.imageClicks=0</script></body></html>'''
 page.route('**/*',lambda route:route.abort())
 page.set_content(html);page.wait_for_function('document.querySelector("#captcha").complete')
 cdp=page.context.new_cdp_session(page)
 def capture():
  rect=page.evaluate('(function(){'+scripts['clip']+'})()')
  raw=cdp.send('Page.captureScreenshot',{'format':'png','clip':rect,'captureBeyondViewport':True})
  image=Image.open(io.BytesIO(base64.b64decode(raw['data']))).convert('RGB')
  return rect,image
 rect,image=capture();check(rect=={'x':35,'y':55,'width':110,'height':50,'scale':1},'production bounds extend exactly five CSS pixels on each side')
 check(image.size==(110,50),'actual CDP PNG is 110 by 50 pixels for 100 by 40 image')
 for label,point in [('left',(0,25)),('right',(109,25)),('top',(55,0)),('bottom',(55,49))]:check(image.getpixel(point)==(17,34,51),'real page background included at '+label)
 check(image.getpixel((5,5))==(255,255,255),'image begins at five-pixel inset')
 check(page.evaluate('window.imageClicks')==0,'capture never clicked or refreshed CAPTCHA')
 check(len(base64.b64decode(cdp.send('Page.captureScreenshot',{'format':'png','clip':rect})['data']))<100000,'captured fixture meets solver byte budget')
 page.eval_on_selector('#captcha','e=>{e.style.left="1px";e.style.top="2px";}');rect,image=capture()
 check(rect['x']==0 and rect['y']==0 and image.size==(106,47),'document boundary clips only unavailable outer pixels')
 page.eval_on_selector('#captcha','e=>{e.style.left="40px";e.style.top="760px";}');page.evaluate('scrollTo(0,500)');rect,image=capture()
 check(rect['y']==755 and image.size==(110,50),'scrolled page keeps absolute document clip correct')
 check(page.evaluate('window.imageClicks')==0,'all captures preserve unclicked image')
 page.evaluate('scrollTo(0,0);Object.defineProperty(document,"readyState",{configurable:true,get:()=>"interactive"})')
 result=page.evaluate('(function(){'+scripts['probe']+'})()')
 check(result['ready'] and result['currency'],'production authentication probe accepts strong visible signals at interactive state')
 page.eval_on_selector('#currency','e=>e.style.display="none"');page.eval_on_selector('#logout','e=>e.style.display="none"')
 result=page.evaluate('(function(){'+scripts['probe']+'})()');check(not result['currency'] and not result['logout'],'hidden authentication markers do not prove session')
 check(page.evaluate('window.imageClicks')==0,'authentication probe is read-only')
 browser.close()
result={'checks':len(checks),'passed':len(checks),'failed':0,'tests':checks,'scope':'real Chromium/CDP, synthetic image and page, no external API or marketplace'}
Path(args.out).parent.mkdir(parents=True,exist_ok=True);Path(args.out).write_text(json.dumps(result,ensure_ascii=False,indent=2));print(json.dumps({k:v for k,v in result.items() if k!='tests'},ensure_ascii=False))
