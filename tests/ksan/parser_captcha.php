<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Captcha\{Manager,RuCaptcha,Tasks,CaptchaException};
use App\Ksan\Captcha\Contracts\Transport;
use App\Ksan\Parser\{CaptchaBindings,Context,Credentials,ParserException,Settings,Vault,Profiles,Registry};
use App\Ksan\Parser\Contracts\{BrowserSession,ProtectionSignalsSession,ImageChallengeSession};
use App\Ksan\Parser\Browser\{ChallengeImage,ProtectionProbe};
use App\Ksan\Parser\Stages\{PageInspector,PageGate};
use App\Ksan\Parser\Modules\Bumerang\{Selectors,Challenge,Module};
use App\Ksan\Admin\{FieldError,Accounts,CatalogEditor,Forms,ParserSettings};
use App\Ksan\{Schema,Text,Catalog};
$checks=[];$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aH8sAAAAASUVORK5CYII=');
function ck(bool $v,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];if(!$v||in_array('--verbose',$GLOBALS['argv'],true))fwrite(STDERR,($v?'PASS ':'FAIL ').$name."\n");}
function fail(callable $f,string $code,string $name):void{try{$f();ck(false,$name);}catch(Throwable $e){$got=$e instanceof ParserException||$e instanceof CaptchaException?$e->reason:$e->getMessage();ck($got===$code,$name.' ('.$got.')');}}
$cfg=CaptchaBindings::validate([]);ck($cfg['default']==='none'&&$cfg['states']['prechallenge']==='inherit','legacy marketplace defaults to no paid requests');
$cfg=CaptchaBindings::validate(['default'=>'rucaptcha','states'=>['prechallenge'=>'none','login_challenge'=>'other'],'endpoints'=>['7'=>'other','8'=>'none']]);
$ep=[['id'=>7,'url'=>'https://fixture.example/login?private=1'],['id'=>8,'url'=>'https://fixture.example/seller']];
ck(CaptchaBindings::resolve($cfg,'https://fixture.example/other','challenge',$ep)===['provider'=>'rucaptcha','source'=>'marketplace'],'marketplace default fallback');
ck(CaptchaBindings::resolve($cfg,'https://fixture.example/other','prechallenge',$ep)['provider']==='none','explicit none is not inheritance');
ck(CaptchaBindings::resolve($cfg,'https://fixture.example/login?private=2#x','prechallenge',$ep)===['provider'=>'other','source'=>'page'],'page binding overrides state; query tokens ignored');
ck(CaptchaBindings::resolve($cfg,'https://fixture.example/seller','login_challenge',$ep)['provider']==='none','page can explicitly disable provider');
ck(CaptchaBindings::resolve($cfg,'https://foreign.example/login','challenge',$ep)['source']==='marketplace','foreign origin does not match page binding');
foreach(['phishing','cloudflare','blocked','deleted']as $state)ck(CaptchaBindings::resolve($cfg,$ep[0]['url'],$state,$ep)===['provider'=>'none','source'=>'security_stop'],'security stop cannot be overridden '.$state);
fail(fn()=>CaptchaBindings::resolve($cfg,'https://fixture.example/login','challenge',[...$ep,['id'=>8,'url'=>'https://fixture.example/login']]),'CAPTCHA_BINDING_AMBIGUOUS','conflicting same-path bindings fail before HTTP');
foreach([['visibility'=>'public'],['status'=>'hidden'],['availability_status'=>'unavailable']]as $bad)ck(CaptchaBindings::resolve($cfg,$ep[0]['url'],'challenge',[array_replace($ep[0],$bad)])['source']==='marketplace','inactive/public endpoint ignored '.key($bad));
foreach([['default'=>'inherit'],['default'=>['rucaptcha']],['states'=>['cloudflare'=>'rucaptcha']],['endpoints'=>['../file'=>'rucaptcha']],['key'=>'secret']]as $bad)fail(fn()=>CaptchaBindings::validate($bad),'ADMIN_FIELDS_INVALID','invalid config '.key($bad));
final class ImageFixtureBrowser implements \App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession,ProtectionSignalsSession,ImageChallengeSession {
    public array $visible=[],$typed=[],$clicks=[];public array $evidence=[];public string $url='https://fixture.example/login';public bool $changed=false,$unloaded=false,$acceptNewCapture=false;public int $captures=0,$checks=0;public ?Closure $onClick=null;public ?string $action=null;
    public function navigate(string $url,int $timeout):array{$this->url=$url;return ['http_status'=>null];}
    public function bumerangSignals(): array {
        return ['ready'=>true,'currency'=>$this->present(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults()['success_selector']),'logout'=>false,
            'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'legacy-test'];
    }
    public function currentUrl():string{return $this->url;}
    public function present(string $s):bool{return in_array($s,$this->visible,true);}
    public function protectionSignals():array{return $this->evidence+array_fill_keys(ProtectionProbe::FIELDS,false);}
    public function type(string $s,string $value):void{$this->typed[$s]=$value;}
    public function click(string $s):void{$this->clicks[]=$s;if($this->onClick)($this->onClick)($this,$s);}
    public function formTarget(string $p,string $s):?array{return ['url'=>$this->action??$this->url,'method'=>'post'];}
    public function captureChallenge(string $i,string $n,string $b):ChallengeImage{global $png;$this->captures++;if($this->acceptNewCapture)$this->changed=false;if($this->unloaded)throw new ParserException('CAPTCHA_IMAGE_UNAVAILABLE','fixture');return new ChallengeImage($png,'fixture');}
    public function assertChallenge(ChallengeImage $c,string $i,string $n,string $b):void{$this->checks++;if($this->changed)throw new ParserException('CAPTCHA_PAGE_CHANGED','fixture');}
    public function isAlive():bool{return true;}public function close():void{}
}
final class ImageFixtureTransport implements Transport {
    public array $calls=[];public ?Closure $onResult=null;
    public function post(string $url,array $body,float $timeout):array{$this->calls[]=[$url,$body];if(str_ends_with($url,'createTask'))return ['errorId'=>0,'taskId'=>101];if($this->onResult)($this->onResult)();return ['errorId'=>0,'status'=>'ready','solution'=>['text'=>'0'],'cost'=>'0.001'];}
}
function fixture(string $state,array $overrides=[]):array{
    $b=new ImageFixtureBrowser;$s=Selectors::defaults();$login=[$s['login_selector'],$s['password_selector'],$s['submit_selector'],$s['guest_selector']];
    $b->visible=match($state){'prechallenge'=>[$s['prechallenge_selector']],'login_challenge'=>[...$login,$s['challenge_selector']],'challenge'=>[$s['challenge_selector']],default=>[]};
    if($state==='phishing')$b->evidence=['cf_phishing_form'=>true,'cf_phishing_title'=>true];
    if($state==='cloudflare')$b->evidence=['cf_options'=>true,'cf_wrapper'=>true,'cf_interstitial_title'=>true];
    $http=new ImageFixtureTransport;$clock=new class {public float $t=1000;};$api=new RuCaptcha($http,'fixture-API-KEY');
    $manager=new Manager(['rucaptcha'=>['label'=>'RuCaptcha']],fn()=>$api,fn()=>$clock->t,function($ms)use($clock){$clock->t+=$ms/1000;});
    $info=new class {public int $decrypts=0;public array $events=[];};
    $c=new Context($b,array_replace(['url'=>'https://fixture.example/login','login_url'=>'https://fixture.example/login','login'=>[],'captcha'=>['default'=>'rucaptcha'],'captcha_endpoints'=>[],
        'auth_timeout'=>1,'cloudflare_timeout'=>1,'navigation_timeout'=>1,'state_poll_ms'=>10,'terminal_confirm_ms'=>1,'challenge_timeout'=>150,'max_challenge_attempts'=>3,'account_id'=>7],$overrides),
        function()use($info){$info->decrypts++;return new Credentials('DO-NOT-LOG-login','DO-NOT-LOG-password');},static fn()=>false,function($e,$d)use($info){$info->events[]=[$e,$d];});
    $i=new PageInspector($s,true);$handler=new Challenge($i,$manager);$gate=new PageGate($i,$handler);return [$b,$http,$c,$info,$handler,$gate,$manager];
}
$s=Selectors::defaults();
[$b,$http,$c,$info,$handler,$gate]=fixture('prechallenge');
$b->onClick=function($b,$button)use($s){if($button===$s['prechallenge_submit_selector'])$b->visible=[$s['login_selector'],$s['password_selector'],$s['submit_selector']];else $b->visible=[$s['success_selector']];};
$result=$gate->visit($c,$c->settings['url']);ck($result['authentication']==='authenticated'&&count($b->clicks)===2,'pre-CAPTCHA followed by one ordinary login in same profile');
ck(count($http->calls)===2&&$b->typed[$s['prechallenge_input_selector']]==='0','one paid task, zero answer retained');
ck(!str_contains(json_encode($http->calls),'DO-NOT-LOG'),'solver never receives account credentials');
ck(!str_contains(json_encode($info->events),'DO-NOT-LOG')&&!str_contains(json_encode($info->events),base64_encode($png)),'events contain no credentials or image');
ck($info->decrypts===1&&$b->checks>=2,'credentials accessed once, form image rechecked');
// v17: real image replacement retries; form change alone is covered by Dusk/DOM tests.
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge',['max_challenge_attempts'=>10,'max_login_attempts'=>10]);
$b->acceptNewCapture=true;$replaced=false;
$http->onResult=function()use($b,&$replaced){if(!$replaced){$b->changed=true;$replaced=true;}};
$b->onClick=fn($b)=>$b->visible=[$s['success_selector']];
$result=$gate->visit($c,$c->settings['url']);
ck($result['authentication']==='authenticated'&&$b->captures===2&&count($b->clicks)===1,'replaced image after solve recaptured; stale answer never submitted');
ck(count(array_filter($http->calls,fn($r)=>str_ends_with($r[0],'createTask')))===2,'replacement creates exactly one new paid task within limit');
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge',['max_challenge_attempts'=>10,'max_login_attempts'=>10]);
$b->acceptNewCapture=true;$attempts=0;
$b->onClick=function($b)use($s,&$attempts){$attempts++;if($attempts===10)$b->visible=[$s['success_selector']];else $b->changed=true;};
$result=$gate->visit($c,$c->settings['url']);
ck($result['authentication']==='authenticated'&&$attempts===10&&$c->loginAttempts===0&&$c->challengeAttempts===0&&$c->challengeTotalAttempts===10,'ten attempts reach success then local counters reset, lifetime total retained');
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge',['max_challenge_attempts'=>10,'max_login_attempts'=>10]);
$b->acceptNewCapture=true;$b->onClick=fn($b)=>$b->changed=true;
fail(fn()=>$gate->visit($c,$c->settings['url']),'CHALLENGE_LIMIT','eleventh CAPTCHA solve refused');
ck(count($b->clicks)===10&&count(array_filter($http->calls,fn($r)=>str_ends_with($r[0],'createTask')))===10,'paid tasks and login submits do not exceed ten');

foreach([false,true]as $headless){
 [$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge',['headless'=>$headless]);$b->onClick=fn($b)=>$b->visible=[$s['success_selector']];
 $result=$gate->visit($c,$c->settings['url']);ck($result['authentication']==='authenticated'&&count($b->clicks)===1,'login with image answer '.($headless?'headless':'headed'));
 ck($b->typed[$s['captcha_input_selector']]==='0'&&$info->decrypts===1,'zero answer does not suppress credential submission');
 $b->visible=[$s['login_selector'],$s['password_selector'],$s['submit_selector'],$s['challenge_selector']];$n=count($http->calls);
 $r=$gate->recover($c,$c->settings['url']);ck($r['authentication']==='authenticated'&&count($b->clicks)===2,'new expired session in same run can reauthenticate after prior success');ck(count($http->calls)===$n+2,'new session performs one new paid task, not duplicate submit');
}
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge');
$handler->handle($c,(new PageInspector($s,true))->inspect($c),microtime(true)+150);$n=count($http->calls);
fail(fn()=>$handler->handle($c,(new PageInspector($s,true))->inspect($c),microtime(true)+150),'AUTH_ALREADY_ATTEMPTED','pending unchanged login cannot submit twice');ck(count($http->calls)===$n&&count($b->clicks)===1,'pending login cannot create a duplicate paid task');
[$b,$http,$c,$info,$handler,$gate]=fixture('phishing');$result=$gate->visit($c,$c->settings['url']);ck($result['state']==='phishing'&&!$http->calls&&!$b->clicks&&!$info->decrypts,'phishing blocks all solver/credential actions');
[$b,$http,$c,$info,$handler,$gate]=fixture('cloudflare');fail(fn()=>$gate->visit($c,$c->settings['url']),'CLOUDFLARE_TIMEOUT','persistent Cloudflare times out without solver');ck(!$http->calls&&!$b->clicks&&!$info->decrypts,'Cloudflare never sent to image solver');
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge',['captcha'=>[]]);fail(fn()=>$gate->visit($c,$c->settings['url']),'CHALLENGE_NOT_CONFIGURED','default disabled behavior retained');ck(!$http->calls&&!$b->captures,'disabled binding does not even capture image');
[$b,$http,$c,$info,$handler,$gate]=fixture('challenge');fail(fn()=>$gate->visit($c,$c->settings['url']),'CHALLENGE_NOT_CONFIGURED','generic unknown CAPTCHA/2FA not sent as an image');ck(!$http->calls,'unknown handler sends no HTTP');
foreach(['changed','redirect','phishing']as $mode){
 [$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge');$http->onResult=function()use($b,$mode){if($mode==='changed')$b->changed=true;elseif($mode==='redirect')$b->url='https://foreign.example/login';else $b->evidence=['cf_phishing_form'=>true,'cf_phishing_title'=>true];};
 if($mode==='phishing')ck($gate->visit($c,$c->settings['url'])['state']==='phishing','changed page stops at phishing warning');
 else fail(fn()=>$gate->visit($c,$c->settings['url']),$mode==='redirect'?'AUTH_ORIGIN_CHANGED':'CHALLENGE_LIMIT','reject changed page after answer '.$mode);
 ck(!$b->typed&&!$b->clicks&&!$info->decrypts,'no credentials after page change '.$mode);
}
[$b,$http,$c,$info,$handler,$gate]=fixture('login_challenge');$b->action='https://foreign.example/login';fail(fn()=>$gate->visit($c,$c->settings['url']),'AUTH_UNSAFE_FORM','foreign form fails before paid request');ck(!$http->calls,'unsafe form does not cost a task');
[$b,$http,$c,$info,$handler,$gate]=fixture('prechallenge');$b->unloaded=true;fail(fn()=>$gate->visit($c,$c->settings['url']),'CAPTCHA_IMAGE_UNAVAILABLE','missing or unloaded image fails');ck(!$http->calls,'unavailable image not sent');
// Production diagnostic module does not resolve Manager from app or send network calls.
[$b,$http,$c,$info]=fixture('login_challenge');$module=new Module;$module->run('page.inspect',$c);$module->run('page.observe',$c);ck(!$b->typed&&!$b->captures&&!$http->calls,'inspect and observe remain passive with enabled provider');
ck(in_array('captcha_binding',array_column($info->events,0),true),'inspect outputs provider binding metadata');
// Admin + private settings, real SQLite through existing bridge.
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-captcha-admin-'.bin2hex(random_bytes(4));mkdir($dir,0700);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$sd=test_db($dir.'/state.sqlite');$sd->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$accounts=new Accounts($sd);$accounts->initialize();$actor=$sd->one('SELECT * FROM admin_users WHERE is_root=1');$editor=new CatalogEditor($db,$accounts);
$key=random_bytes(32);$vault=new Vault(fn($v)=>base64_encode($v),fn($v)=>base64_decode($v,true),$key); // storage-only double, not production crypto
$config=require $root.'/config/ksan-parser.php';$config['root']=$dir.'/runtime';$panel=new ParserSettings($editor,$vault,new Registry($config['modules']),new Profiles($config['root']),$config['root'],$config);
$forms=new Forms($editor,$panel);$record=$forms->save($actor,'platforms',null,['name'=>'Fixture','status'=>'published','_parser'=>['module'=>'bumerang','enabled'=>1],'_parser_etag'=>$panel->etag(0)]);$pid=(int)$editor->row('platforms',$record)['id'];
$private=$db->insert('platform_endpoints',['platform_id'=>$pid,'url'=>'https://fixture.example','parser_enabled'=>1,'label'=>'Private','channel'=>'web','visibility'=>'parser','parser_role'=>'login','status'=>'published']);
$public=$db->insert('platform_endpoints',['platform_id'=>$pid,'url'=>'https://public.example/','label'=>'Public','channel'=>'web','visibility'=>'public','status'=>'published']);
$binding=['default'=>'none','states'=>['prechallenge'=>'rucaptcha'],'endpoints'=>[(string)$private=>'rucaptcha']];
$save=function(array $binding)use($forms,$actor,$record,$editor,$panel,$pid){return $forms->save($actor,'platforms',$record,['_parser'=>['module'=>'bumerang','enabled'=>1,'captcha'=>$binding],'_parser_etag'=>$panel->etag($pid)],Text::hash($editor->row('platforms',$record)));};
$save($binding);$view=$panel->view($actor,$pid);ck($view['captcha']['states']['prechallenge']==='rucaptcha'&&count($view['captcha_endpoints'])===1,'admin saves state binding and lists only private pages');
$settings=(new Settings($config,null,$vault,$db))->platform((string)$pid);ck($settings['captcha']['endpoints'][$private]==='rucaptcha','runtime reads persisted exact-page choice');
ck(!str_contains(Text::json($view),'clientKey')&&!str_contains(Text::json($view),'fixture-API-KEY'),'view does not expose provider secrets');
$before=$db->value('SELECT login_json FROM parser_platform_settings WHERE platform_id=?',[$pid]);
fail(fn()=>$save(['default'=>'missing']),'ADMIN_FIELDS_INVALID','unregistered service rejected');
fail(fn()=>$save(['endpoints'=>[$public=>'rucaptcha']]),'ADMIN_FIELDS_INVALID','public endpoint binding rejected');
fail(fn()=>$save(['endpoints'=>[9999=>'rucaptcha']]),'ADMIN_FIELDS_INVALID','foreign/missing endpoint binding rejected');
ck($before===$db->value('SELECT login_json FROM parser_platform_settings WHERE platform_id=?',[$pid]),'invalid edits roll back bindings');
$forms->save($actor,'platforms',$record,['_parser'=>['module'=>'bumerang','enabled'=>1],'_parser_etag'=>$panel->etag($pid)],Text::hash($editor->row('platforms',$record)));
ck($panel->view($actor,$pid)['captcha']['endpoints'][$private]==='rucaptcha','older form omitting captcha preserves binding');
$etag=$panel->etag($pid);$db->run('UPDATE platform_endpoints SET label=? WHERE id=?',['Changed',$private]);ck($etag!==$panel->etag($pid),'endpoint edit changes private settings etag');
$viewer=['id'=>2,'is_root'=>0,'permissions_json'=>'["platforms.view","platforms.edit"]'];fail(fn()=>$panel->view($viewer,$pid),'ADMIN_FORBIDDEN','private captcha data needs parser.view');
$catalog=new Catalog($db,require $root.'/config/ksan.php');$pub=json_encode($catalog->platform($pid));ck(!str_contains($pub,'rucaptcha')&&!str_contains($pub,'fixture.example'),'bindings and private pages excluded from public marketplace');
// v20: путь входа общий для разрешённых зеркал, приватность не означает parser_enabled автоматически.
$db->insert('platform_endpoints',['platform_id'=>$pid,'url'=>'https://second.example','parser_enabled'=>1,'label'=>'Second mirror','channel'=>'web','visibility'=>'parser','parser_role'=>'login','status'=>'published']);
$forms->save($actor,'platforms',$record,['_parser'=>['module'=>'bumerang','enabled'=>1,'collection'=>['login_url'=>'/auth/sign-in']],'_parser_etag'=>$panel->etag($pid)],Text::hash($editor->row('platforms',$record)));
$direct=(new Settings($config,null,$vault,$db))->platform((string)$pid);
ck($direct['login_url']==='https://fixture.example/auth/sign-in'&&$direct['url']===$direct['login_url'],'auth path composed with a flagged domain despite multiple mirrors');
ck($panel->view($actor,$pid)['collection']['login_url']==='/auth/sign-in','auth path stays relative in admin');
$db->run('DELETE FROM platform_endpoints WHERE platform_id=?',[$pid]);
// Explicit endpoint CAPTCHA binding must be removed as its source no longer exists.
$db->run('UPDATE parser_platform_settings SET login_json=? WHERE platform_id=?',[Text::json(['_captcha'=>['default'=>'rucaptcha']]),$pid]);
fail(fn()=>(new Settings($config,null,$vault,$db))->platform((string)$pid),'PARSER_DOMAIN_REQUIRED','auth cannot pick an unapproved domain when links are deleted');
ck(!str_contains(json_encode($catalog->platform($pid)),'auth/sign-in'),'direct auth URL never exposed publicly');
$report=['suite'=>'Parser CAPTCHA workflow and admin bindings','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'fake browser/HTTP/clock; SQLite through PDO or Python bridge; no real site'];echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit($report['failed']?1:0);
