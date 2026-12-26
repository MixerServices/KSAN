<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{Context,Credentials,ParserException};
use App\Ksan\Parser\Contracts\{BrowserSession,ProtectionSignalsSession,PageResourcesSession,ChallengeHandler};
use App\Ksan\Parser\Stages\{PageInspector,PageGate,PageState};
use App\Ksan\Parser\Modules\Bumerang\Selectors;
use App\Ksan\Parser\Browser\ProtectionProbe;
final class RecoveryBrowser implements \App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession,ProtectionSignalsSession,PageResourcesSession {
 public array $visits=[],$typed=[],$images=[];public string $url='https://fixture.example/items',$state='authenticated';public int $clicks=0,$reads=0,$visualWaits=0;public ?Closure $onNavigate=null,$onRead=null,$onClick=null,$onVisual=null;
 public function navigate(string $u,int $timeout):array{$this->url=$u;$this->visits[]=$u;if($this->onNavigate)($this->onNavigate)($this);return ['http_status'=>null];}
 public function bumerangSignals(): array {
        return ['ready'=>true,'currency'=>$this->present(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults()['success_selector']),'logout'=>false,
            'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'legacy-test'];
    }
    public function currentUrl():string{return $this->url;}
 public function present(string $s):bool{$d=Selectors::defaults();$keys=match($this->state){'authenticated'=>['success_selector'],'guest'=>['login_selector','password_selector','submit_selector'],'prechallenge'=>['prechallenge_selector'],'rejected'=>[],default=>[]};return in_array($s,array_map(fn($k)=>$d[$k],$keys),true)||($this->state==='rejected'&&$s==='#error');}
 public function challengePresent(string $s):bool{return $this->present($s);}
 public function protectionSignals():array{$this->reads++;if($this->onRead)($this->onRead)($this);$e=array_fill_keys(ProtectionProbe::FIELDS,false);if($this->state==='cloudflare')foreach(['cf_options','cf_wrapper','cf_interstitial_title']as $k)$e[$k]=true;return $e;}
 public function type(string $s,string $v):void{$this->typed[]=$s;}
 public function click(string $s):void{$this->clicks++;if($this->onClick)($this->onClick)($this);else {$this->state='authenticated';$this->url='https://fixture.example/home';}}
 public function formTarget(string $p,string $s):?array{return ['url'=>'https://fixture.example/login','method'=>'post'];}
 public function isAlive():bool{return true;}public function close():void{}
 public function setImageLoading(bool $enabled):bool{$this->images[]=$enabled;return true;}
 public function waitForChallenge(string $i,string $n,string $b,float $deadline,Closure $c):void{$c();}
 public function waitForImages(float $deadline,Closure $c):void{$this->visualWaits++;if($this->onVisual)($this->onVisual)($this);$c();}
}
final class RecoveryHandler implements ChallengeHandler{public int $calls=0;public ?Closure $onSolve=null;public function handle(Context $c,PageState $s,float $deadline):void{$this->calls++;if($this->onSolve)($this->onSolve)($c->browser);else{$c->browser->state='authenticated';$c->browser->url='https://fixture.example/home';}}}
$checks=[];function ck(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
function bad(callable $f,string $code,string $n):void{try{$f();ck(false,$n);}catch(ParserException $e){ck($e->reason===$code,$n.' '.$e->reason);}}
function fixture(array $settings=[]):array{$b=new RecoveryBrowser;$h=new RecoveryHandler;$events=new class{public array $rows=[];};$c=new Context($b,array_replace(['url'=>'https://fixture.example/items','login_url'=>'https://fixture.example/login','login'=>['error_selector'=>'#error'],'auth_timeout'=>1,'navigation_timeout'=>1,'cloudflare_timeout'=>1,'page_timeout'=>5,'image_timeout'=>1,'state_poll_ms'=>1,'max_challenge_attempts'=>3,'max_login_attempts'=>2,'max_target_returns'=>2,'html_without_images'=>true],$settings),fn()=>new Credentials('fixture-login','fixture-password'),fn()=>false,function($e,$d)use($events){$events->rows[]=$e;});return [$b,$h,$c,new PageGate(new PageInspector(Selectors::defaults(),true),$h),$events];}
[$b,$h,$c,$g,$events]=fixture();$b->onNavigate=function($b){if(count($b->visits)===1){$b->state='prechallenge';$b->url='https://fixture.example/check';}else $b->state='authenticated';};$r=$g->visit($c,$c->settings['url']);
ck($r['authentication']==='authenticated'&&$b->visits===array_fill(0,2,$c->settings['url']),'CAPTCHA redirect restores originally requested URL without login');ck($h->calls===1&&$b->clicks===0&&in_array('return_to_target',$events->rows,true),'one CAPTCHA, no unnecessary credential submission');ck($b->images[0]===false,'HTML-only navigation requests image suppression');
[$b,$h,$c,$g,$events]=fixture();$b->onNavigate=function($b){if(count($b->visits)===1){$b->state='prechallenge';$b->url='https://fixture.example/check';}else $b->state='authenticated';};$h->onSolve=function($b){$b->state='cloudflare';$b->url='https://fixture.example/login';$b->reads=0;};$b->onRead=function($b){if($b->state==='cloudflare'&&$b->reads>=3)$b->state='guest';};$r=$g->visit($c,$c->settings['url']);
ck($r['authentication']==='authenticated'&&$h->calls===1&&$b->clicks===1&&count($b->visits)===2,'additional CAPTCHA -> Cloudflare clears -> login -> original URL');ck(in_array('protection_waiting',$events->rows,true)&&in_array('protection_cleared',$events->rows,true),'Cloudflare wait and completion observable without clicking it');
[$b,$h,$c,$g]=fixture();$g->visit($c,$c->settings['url']);$b->onNavigate=function($b){$b->state=count($b->visits)===2?'guest':'authenticated';};$r=$g->visit($c,'https://fixture.example/next');ck($r['authentication']==='authenticated'&&$b->clicks===1&&end($b->visits)==='https://fixture.example/next','expired session on later page may authenticate and return');
$b->onNavigate=fn($b)=>$b->state='guest';$b->onClick=fn($b)=>$b->state='rejected';$r=$g->visit($c,'https://fixture.example/failed');ck($r['state']==='rejected'&&$b->clicks===2,'rejected login not blindly retried');$g->visit($c,'https://fixture.example/failed-again');ck($b->clicks===2,'old success cannot authorize another login after failure');
[$b,$h,$c,$g]=fixture(['max_target_returns'=>1]);$b->onNavigate=function($b){$b->state='prechallenge';$b->url='https://fixture.example/check';};bad(fn()=>$g->visit($c,$c->settings['url']),'TARGET_RETURN_LIMIT','persistent redirect has bounded return attempts');ck(count($b->visits)===2&&$h->calls===2,'redirect loop stops without further paid-task opportunity');
[$b,$h,$c,$g]=fixture(['max_challenge_attempts'=>1]);$b->state='prechallenge';$h->onSolve=function($b){$b->state='prechallenge';$b->url='https://fixture.example/check-two';};bad(fn()=>$g->visit($c,$c->settings['url']),'CHALLENGE_LIMIT','same-type challenge on new URL uses global attempt limit');
[$b,$h,$c,$g]=fixture();$b->onVisual=function($b){if($b->visualWaits===1){$b->state='prechallenge';$b->url='https://fixture.example/check';}};$r=$g->visit($c,$c->settings['url'],true,true);ck($r['authentication']==='authenticated'&&$h->calls===1&&count($b->visits)===2&&$b->visualWaits>=2,'challenge appearing during visual readiness is recovered and target restored');ck(!in_array(false,$b->images,true),'visual navigation does not suppress images');
[$b,$h,$c,$g]=fixture();$b->onNavigate=function($b){$b->url='https://foreign.example/';};bad(fn()=>$g->visit($c,$c->settings['url']),'AUTH_ORIGIN_CHANGED','foreign redirect stops before any credentials or solver');ck(!$b->typed&&!$h->calls,'foreign page receives no secrets');
[$b,$h,$c,$g]=fixture();$b->state='cloudflare';$start=microtime(true);bad(fn()=>$g->visit($c,$c->settings['url']),'CLOUDFLARE_TIMEOUT','persistent Cloudflare stops on budget');ck(microtime(true)-$start<2&&$h->calls===0&&$b->clicks===0,'Cloudflare timeout no solving or click retry');
[$b,$h,$c,$g]=fixture();$b->state='prechallenge';$r=$g->visit($c,$c->settings['url'],false);ck($r['state']==='prechallenge'&&$h->calls===0&&$b->images===[],'diagnostic visit remains passive');

// v33: a network-change error retries the same target/profile without switching origin.
[$b,$h,$c,$g]=fixture(['domain_origin'=>'https://fixture.example','account_id'=>7]);$replacement=new RecoveryBrowser;$restarts=0;
$b->onNavigate=fn()=>throw \App\Ksan\Parser\Browser\BrowserFailure::classify(new RuntimeException('net::ERR_NETWORK_CHANGED secret'));
$c->challengeTotalAttempts=19;$c->restart=function($ctx,$reason)use($replacement,&$restarts){$restarts++;ck($reason==='NETWORK_CHANGED'&&$ctx->settings['domain_origin']==='https://fixture.example'&&$ctx->settings['account_id']===7,'v33: network change preserves account and trusted origin');$ctx->browser=$replacement;};
$r=$g->visit($c,'https://fixture.example/stores/910');ck($restarts===1&&$r['authentication']==='authenticated'&&$replacement->url==='https://fixture.example/stores/910','v33: network change restores original target');
ck($h->calls===0&&$replacement->clicks===0&&$c->challengeTotalAttempts===19,'v33: network change does not replay paid CAPTCHA or credential POST');

// v32: read failure restarts the same context and returns to the original target.
[$b,$h,$c,$g]=fixture(['domain_origin'=>'https://fixture.example','account_id'=>7]);$restarts=0;$replacement=new RecoveryBrowser;
$b->onNavigate=fn()=>throw new ParserException('BROWSER_CRASHED','fixture');
$c->challengeTotalAttempts=12;$c->restart=function($ctx,$reason)use(&$restarts,$replacement){$restarts++;ck($reason==='BROWSER_CRASHED'&&$ctx->settings['account_id']===7,'recovery retains selected account');$ctx->browser=$replacement;};
$r=$g->visit($c,'https://fixture.example/stores/19');ck($restarts===1&&$r['authentication']==='authenticated'&&$replacement->url==='https://fixture.example/stores/19','crash reopens original target');ck($c->challengeTotalAttempts===12,'restart preserves total paid-attempt counter');
[$b,$h,$c,$g]=fixture(['domain_origin'=>'https://fixture.example','account_id'=>7]);$new=new RecoveryBrowser;$n=0;
$c->restart=function($ctx,$reason)use($new,&$n){$n++;$ctx->settings['domain_origin']='https://mirror.example';$ctx->settings['url']='https://mirror.example/items';$ctx->settings['login_url']='https://mirror.example/login';$ctx->browser=$new;};
$url='https://fixture.example/stores/910?view=description';$r=$g->afterReadFailure($c,$url,new ParserException('DOMAIN_UNAVAILABLE','fixture'));
ck($n===1&&$r['authentication']==='authenticated'&&$url==='https://mirror.example/stores/910?view=description'&&$new->url===$url,'domain recovery rebases only target path onto selected origin');
[$b,$h,$c,$g]=fixture();$restarts=0;$c->restart=function()use(&$restarts){$restarts++;};$b->onNavigate=function($b){$b->url='https://foreign.example';};bad(fn()=>$g->visit($c,$c->settings['url']),'AUTH_ORIGIN_CHANGED','foreign origin is never authorized by restart');ck($restarts===0&&$h->calls===0,'foreign origin triggers no paid CAPTCHA or restart');
[$b,$h,$c,$g]=fixture();$c->restart=function(){throw new ParserException('BROWSER_RECOVERY_LIMIT','fixture');};$b->onNavigate=fn()=>throw new ParserException('BROWSER_CRASHED','fixture');bad(fn()=>$g->visit($c,$c->settings['url']),'BROWSER_RECOVERY_LIMIT','restart exhaustion is explicit');
[$b,$h,$c,$g]=fixture(['max_challenge_attempts'=>50,'max_challenge_total_attempts'=>100,'page_timeout'=>10]);$b->state='prechallenge';$h->onSolve=function($b){$b->state='prechallenge';};
// Return a fresh challenge each time without clicking. Fifty calls are allowed; the fifty-first is refused.
$h->onSolve=function($b)use($c){$b->state='prechallenge';$b->url='https://fixture.example/check';$c->challengeChanged=static fn()=>true;};
$automatic=new \App\Ksan\Parser\Stages\AutomaticChallenge(new PageInspector(Selectors::defaults(),true),$h);$state=(new PageInspector(Selectors::defaults(),true))->inspect($c);
for($i=0;$i<50;$i++)$state=$automatic->resolve($c,$state);
ck($h->calls===50&&$c->challengeTotalAttempts===50,'fifty actual handler attempts are accepted');bad(fn()=>$automatic->resolve($c,$state),'CHALLENGE_LIMIT','fifty-first same-phase attempt blocked');
[$b,$h,$c,$g]=fixture(['max_challenge_attempts'=>50]);$b->state='prechallenge';$h->onSolve=fn()=>throw new \App\Ksan\Captcha\CaptchaException('CAPTCHA_TIMEOUT','fixture',123);$automatic=new \App\Ksan\Parser\Stages\AutomaticChallenge(new PageInspector(Selectors::defaults(),true),$h);$state=(new PageInspector(Selectors::defaults(),true))->inspect($c);$next=$automatic->resolve($c,$state);ck($next->requiresChallenge()&&$h->calls===1&&$b->clicks===0,'provider timeout returns to bounded solve loop without replaying a submit');
$h->onSolve=fn()=>throw new \App\Ksan\Captcha\CaptchaException('CAPTCHA_ERROR_ZERO_BALANCE','fixture');try{$automatic->resolve($c,$state);ck(false,'zero balance is terminal');}catch(\App\Ksan\Captcha\CaptchaException $e){ck($e->reason==='CAPTCHA_ERROR_ZERO_BALANCE','zero balance is terminal');}
$path=sys_get_temp_dir().'/ksan-profilelock-'.bin2hex(random_bytes(5));mkdir($path,0700);
if(function_exists('posix_kill')&&PHP_OS_FAMILY==='Linux'){
 symlink(gethostname().'-'.getmypid(),$path.'/SingletonLock');ck(!\App\Ksan\Parser\Browser\ProfileLock::removeStale($path)&&is_link($path.'/SingletonLock'),'live process lock never removed');unlink($path.'/SingletonLock');
 symlink('different-host-99999999',$path.'/SingletonLock');ck(!\App\Ksan\Parser\Browser\ProfileLock::removeStale($path),'foreign-host lock never removed');unlink($path.'/SingletonLock');
 symlink(gethostname().'-99999999',$path.'/SingletonLock');file_put_contents($path.'/Cookies','unchanged');symlink('/tmp/nonexistent-socket',$path.'/SingletonSocket');
 ck(\App\Ksan\Parser\Browser\ProfileLock::removeStale($path)&&!is_link($path.'/SingletonLock')&&file_get_contents($path.'/Cookies')==='unchanged','provably dead local PID releases singleton links only; cookies retained');
}
$report=['suite'=>'v32 browser recovery and CAPTCHA budgets','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'production state machine with browser/provider doubles; local Linux process checks; no live marketplace'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
