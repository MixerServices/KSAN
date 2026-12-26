<?php
declare(strict_types=1);
/** Adapter unit tests with framework/Dusk/Process doubles, not a live browser. */
namespace Symfony\Component\Process {
    class Process {
        public bool $running=true,$failStop=false; public int $stops=0;
        public function stop(int $timeout): void {$this->stops++;if($this->failStop)throw new \RuntimeException('fixture-secret-stop');$this->running=false;}
        public function isRunning(): bool {return $this->running;}
    }
}
namespace Facebook\WebDriver\Chrome {
    class ChromeDevToolsDriver {
        public static bool $supported=false;
        public static array $calls=[];
        public static ?string $screenshot=null;
        public function __construct(object $driver) {}
        public function execute(string $command,array $arguments): mixed {
            if(!self::$supported)throw new \RuntimeException('fixture-secret-cdp');
            self::$calls[]=[$command,$arguments];
            return $command==='Page.captureScreenshot'?['data'=>base64_encode(self::$screenshot??'')]:null;
        }
    }
}
namespace Laravel\Dusk {
    class CaptchaElement {
        public string $bytes='fixture-png';public bool $visible=true;public array $paths=[];
        public string $selector='';public function isEnabled():bool{return true;}
        public function isDisplayed():bool{return $this->visible;}
        public function getID():string{return 'fixture-image-id';}
        public function takeElementScreenshot($save_as=null):string{$this->paths[]=$save_as;return $this->bytes;}
    }
    class Browser {
        public ?\Closure $scriptHandler=null; public array $clicks=[];
        public mixed $payload=[];public bool $failScript=false,$failQuit=false;public int $quits=0;public array $scripts=[];public object $driver;public ?CaptchaElement $image=null;
        public function __construct(){$this->driver=new class($this) {
            public function __construct(private Browser $browser){}
            public function executeScript(string $script,array $args):mixed{return str_contains($script,'return {x,y')?['x'=>10,'y'=>10,'w'=>30,'h'=>20,'ready'=>true]:true;}
            public function action():object{return new class($this->browser){private ?CaptchaElement $click=null;public function __construct(private Browser $browser){}public function moveToElement($e):self{return $this;}public function click($e):self{$this->click=$e;return $this;}public function perform():void{if($this->click)$this->browser->clicks[]=$this->click->selector;}};}
            public array $asyncResult=['data'=>'bG9nby1ieXRlcw=='];public int $asyncCalls=0;
            public function getCommandExecutor(): object {return new class {public function setRequestTimeout(int $time): void {}};}
            public int $urlFailures=0;public string $urlError='timeout reading URL';public function getCurrentURL():string{if($this->urlFailures-->0)throw new \RuntimeException($this->urlError);return 'https://fixture.example/stores';}
            public function manage():object{return new class {public function getCookies():array{return [['name'=>'session','value'=>'fixture','domain'=>'fixture.example','path'=>'/']];}public function timeouts():object{return new class {public function setScriptTimeout(int $n):void{}};}};}
            public function executeAsyncScript(string $script,array $args):array {
                $this->asyncCalls++;
                $last=\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls;
                if($last&&end($last)[1]['urls']!==[])throw new \RuntimeException('fixture-secret-blocked');
                return $this->asyncResult;
            }
        };}
        public function element(string $selector):CaptchaElement{$e=$this->image??=new CaptchaElement;$e->selector=$selector;return $e;}
        public function elements(string $selector):array{return [$this->element($selector)];}
        public function script(string $js): array {$this->scripts[]=$js;if($this->failScript)throw new \RuntimeException('fixture-secret-dom');return [$this->scriptHandler?($this->scriptHandler)($js):$this->payload];}
        public function click(string $selector):void{$this->clicks[]=$selector;}
        public string $quitError='fixture-secret-quit';public function quit(): void {$this->quits++;if($this->failQuit)throw new \RuntimeException($this->quitError);}
    }
}
namespace {
    require __DIR__.'/bootstrap.php';
    use App\Ksan\Parser\Browser\{DuskSession,ProtectionProbe};
    use App\Ksan\Parser\ParserException;
    use Laravel\Dusk\Browser;
    use Symfony\Component\Process\Process;
    $checks=[];
    function ck(bool $pass,string $name): void {global $checks;$checks[]=['name'=>$name,'passed'=>$pass];if(!$pass)fwrite(STDERR,"FAIL $name\n");}
    function setupSession(): array {$b=new Browser;$b->payload=array_fill_keys(ProtectionProbe::FIELDS,false);$p=new Process;$restore=new class {public int $calls=0;};return [new DuskSession($b,$p,function()use($restore){$restore->calls++;},5,['captcha_padding'=>0]),$b,$p,$restore];}
    function raises(callable $fn,string $reason,string $name): void {try{$fn();ck(false,$name);}catch(ParserException $e){ck($e->reason===$reason,$name);ck(!str_contains($e->getMessage(),'fixture-secret'),$name.' redacts vendor data');}}
    [$s,$b,$p,$restore]=setupSession();
    ck($s->protectionSignals()===$b->payload,'production DuskSession unwraps validated boolean result');
    ck($b->scripts===[ProtectionProbe::script()],'production adapter executes exactly the fixed read-only probe');
    $b->payload['raw_html']='fixture-secret';raises(fn()=>$s->protectionSignals(),'PAGE_PROBE_INVALID','additional payload fields rejected');
    $b->payload=null;raises(fn()=>$s->protectionSignals(),'PAGE_PROBE_INVALID','missing script return rejected');
    $b->failScript=true;raises(fn()=>$s->protectionSignals(),'BROWSER_COMMAND','script transport failure is explicit');
    $s->close();$s->close();ck($b->quits===1&&$p->stops===1&&$restore->calls===1,'successful close and restore are idempotent');
    foreach(['quit','stop']as $mode){
        [$s,$b,$p,$restore]=setupSession();if($mode==='quit')$b->failQuit=true;else $p->failStop=true;
        raises(fn()=>$s->close(),'BROWSER_CLOSE_FAILED',$mode.' failure propagates to profile cleanup guard');
        ck($restore->calls===1&&$p->stops===1,$mode.' failure still restores environment and attempts process stop');
        $s->close();unset($s);ck($restore->calls===1,$mode.' destructor cannot mask earlier failure or re-delete profile');
    }
    [$s,$b,$p,$restore]=setupSession();
    $b->payload=['url'=>'https://fixture.example/check','action'=>'https://fixture.example/check','method'=>'post','src'=>'https://fixture.example/captcha','token'=>'fixture-secret-token','name'=>'captcha'];
    $capture=$s->captureChallenge('#image','#answer','#submit');
    ck($capture->bytes()==='fixture-png','element screenshot bytes available only explicitly');
    ck($b->image->paths===[null],'element screenshot has no output file path');
    ob_start();var_dump($capture);$debug=ob_get_clean();ck(!str_contains($debug,'fixture-png')&&!str_contains($debug,'token'),'capture debug hides bytes and fingerprint metadata');
    $s->assertChallenge($capture,'#image','#answer','#submit');ck(count($b->image->paths)===2,'image rechecked without disk output');
    $b->image->bytes='changed-png';raises(fn()=>$s->assertChallenge($capture,'#image','#answer','#submit'),'CAPTCHA_PAGE_CHANGED','same src but changed pixels rejected');
    $b->image->bytes='fixture-png';$b->payload['token']='new-token';$s->assertChallenge($capture,'#image','#answer','#submit');ck(true,'changed CSRF token does not invalidate unchanged CAPTCHA');
    $b->payload['action']='https://foreign.example/post';raises(fn()=>$s->captureChallenge('#image','#answer','#submit'),'CAPTCHA_FORM_INVALID','foreign form never captured');
    $b->payload=null;raises(fn()=>$s->captureChallenge('#image','#answer','#submit'),'CAPTCHA_FORM_INVALID','unready/ambiguous image probe rejected');
    $s->close();
    [$s,$b,$p,$restore]=setupSession();$calls=0;$checkpoint=function()use(&$calls){$calls++;};
    $b->payload='ready';$s->waitForChallenge('#i','#n','#b',microtime(true)+1,$checkpoint);ck($calls===1,'ready CAPTCHA returns after checkpoint');
    foreach(['loading'=>'CAPTCHA_IMAGE_TIMEOUT','missing'=>'CAPTCHA_ELEMENTS_TIMEOUT','unsafe'=>'CAPTCHA_FORM_INVALID','ambiguous'=>'CAPTCHA_FORM_INVALID','invalid'=>'CAPTCHA_FORM_INVALID']as $payload=>$code){$b->payload=$payload;raises(fn()=>$s->waitForChallenge('#i','#n','#b',microtime(true)-1,$checkpoint),$code,'readiness '.$payload.' is distinct');}
    $b->payload=true;$s->waitForImages(microtime(true)+1,$checkpoint);ck(true,'visual readiness accepts all-loaded boolean');
    $b->payload=false;raises(fn()=>$s->waitForImages(microtime(true)-1,$checkpoint),'IMAGES_TIMEOUT','visual readiness cannot accept broken image');
    ck($s->setImageLoading(false)===false,'unsupported DevTools returns best-effort fallback');$s->close();
    \Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$supported=true;
    $b=new Browser;$p=new Process;$imageCalls=[];$imageFail=false;
    $b->scriptHandler=static fn($script)=>str_contains($script,'navigator.userAgent')?'FixtureBrowser/1':true;
    $s=new DuskSession($b,$p,static function(){},5,['proxy'=>'socks5h://127.0.0.1:9052'],
        function(...$args)use(&$imageCalls,&$imageFail):string{$imageCalls[]=$args;if($imageFail)throw new ParserException('IMAGE_TRANSPORT','Fixture error');return 'logo-bytes';});
    \Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls=[];
    ck($s->setImageLoading(false),'CDP image block enabled');$scripts=count($b->scripts);
    ck($s->imageBytes('https://fixture.example/storage/stores/logo.png',100)==='logo-bytes','file transfer independent from displayed IMG');
    $calls=\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls;
    ck(count($calls)===1&&count($calls[0][1]['urls'])===16,'logo download never unblocks Chrome image requests');
    ck(count($b->scripts)===$scripts+1&&str_contains(end($b->scripts),'navigator.userAgent'),'only user agent read, no IMG reload or POST');
    ck($imageCalls[0][1]==='https://fixture.example/stores'&&$imageCalls[0][2][0]['name']==='session'&&$imageCalls[0][4]->server==='socks5://127.0.0.1:9052','same page referer, browser cookies and selected proxy supplied');
    $imageFail=true;raises(fn()=>$s->imageBytes('https://fixture.example/logo.png',100),'IMAGE_TRANSPORT','failed transfer remains explicit');
    ck(count(\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls)===1,'failure does not change image policy');$imageFail=false;
    ck($s->imageBytes('https://foreign.example/logo.png',100)==='logo-bytes','different public image domain supported');
    raises(fn()=>$s->imageBytes('http://127.0.0.1/logo.png',100),'IMAGE_HOST','foreign loopback forbidden');
    ck(count($imageCalls)===3,'unsafe host never reaches transport');
    $s->setImageLoading(true);ck(str_contains(end($b->scripts),'for(const i of document.images)'),'CAPTCHA still restores unloaded IMG');$s->close();
    // v17: проверяем настоящий код prepare/capture через минимальные драйверные doubles.
    $b=new Browser;$p=new Process;$s=new DuskSession($b,$p,static function(){},5,['captcha_padding'=>5,'captcha_stable_ms'=>100]);
    $meta=['url'=>'https://fixture.example/check','document_id'=>'doc-1','pixels'=>'pixels-1','action'=>'https://fixture.example/check','method'=>'post','name'=>'captcha'];
    $rect=['x'=>20,'y'=>30,'width'=>320,'height'=>120,'scale'=>1];
    $b->scriptHandler=function(string $js)use(&$meta,$rect){
        if($js===\App\Ksan\Parser\Browser\ChallengeProbe::readinessScript('#image','#answer','#submit'))return 'ready';
        if(str_contains($js,'getBoundingClientRect(),p=5,'))return $rect;
        return $meta;
    };
    \Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls=[];
    \Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$screenshot=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aH8sAAAAASUVORK5CYII=');
    $ticks=0;$s->prepareChallenge('#image','#answer','#submit',microtime(true)+2,function()use(&$ticks){$ticks++;});
    ck($b->clicks===[],'prepare never clicks image, answer, submit or refresh');
    ck($ticks>=4,'prepare checkpoints while waiting for stable pixels without focus');
    ck(\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls===[],'preparation never sends screenshot to CDP/API');
    $capture=$s->captureChallenge('#image','#answer','#submit');$cdp=\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$calls;
    ck(count($cdp)===1&&$cdp[0][0]==='Page.captureScreenshot'&&$cdp[0][1]['clip']===$rect,'capture uses only expanded clip, never whole page');
    ck(count(array_filter($b->scripts,fn($js)=>str_contains($js,'getBoundingClientRect(),p=5,')&&str_contains($js,'r.right+scrollX+p')&&str_contains($js,'r.bottom+scrollY+p')))===1,'production rectangle adds five pixels on each side clipped to document');
    ck($capture->bytes()===\Facebook\WebDriver\Chrome\ChromeDevToolsDriver::$screenshot,'only cropped CDP PNG becomes image task');
    $meta['name']='new-answer-name';$meta['action']='https://fixture.example/new-post';$b->image->bytes='different-render-same-natural-pixels';
    $s->assertChallenge($capture,'#image','#answer','#submit');ck(true,'harmless form/action and rendering changes do not invalidate natural pixels');
    $meta['document_id']='doc-2';raises(fn()=>$s->assertChallenge($capture,'#image','#answer','#submit'),'CAPTCHA_PAGE_CHANGED','actual document navigation invalidates old response');
    $meta['document_id']='doc-1';$meta['pixels']='pixels-2';raises(fn()=>$s->assertChallenge($capture,'#image','#answer','#submit'),'CAPTCHA_PAGE_CHANGED','actual natural image change invalidates old response');
    $s->close();
    [$s,$b,$p,$restore]=setupSession();$b->driver->urlFailures=1;
    ck($s->currentUrl()==='https://fixture.example/stores','transient current-URL error retries read, without navigation/click');
    $b->driver->urlFailures=1;$b->driver->urlError='invalid session id';raises(fn()=>$s->currentUrl(),'BROWSER_CRASHED','lost session is classified immediately');
    $b->failQuit=true;$b->quitError='invalid session id';$s->close();ck($p->stops===1&&$restore->calls===1,'already crashed browser can close after driver process termination');
    [$s,$b,$p,$restore]=setupSession();$b->failQuit=true;$b->quitError='invalid session id';$p->failStop=true;
    raises(fn()=>$s->close(),'BROWSER_CLOSE_FAILED','crash does not bypass unconfirmed process termination');
    // v33: the production adapter submits all authorization probes in one read.
    [$s,$b,$p,$restore]=setupSession();
    $b->payload=['url'=>'https://fixture.example/stores','health'=>['uri'=>'https://fixture.example/stores','code'=>''],'signals'=>array_fill_keys(array_keys(\App\Ksan\Parser\Browser\PageProbe::FIELDS),false),'protection'=>array_fill_keys(ProtectionProbe::FIELDS,false),'bumerang'=>['ready'=>true,'currency'=>true,'logout'=>false,'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'']];
    $snapshot=$s->pageSignals(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults(),true,true);
    ck(count($b->scripts)===1&&$snapshot['bumerang']['currency'],'v33: atomic adapter uses one script, no independent current-URL calls');
    $b->payload['health']=['uri'=>'chrome-error://chromewebdata/','code'=>'ERR_NETWORK_CHANGED'];
    raises(fn()=>$s->pageSignals([],true,true),'NETWORK_CHANGED','v33: atomic adapter reports Chrome network-change page');
    $b->driver->urlFailures=1;$b->driver->urlError='net::ERR_NETWORK_CHANGED';
    raises(fn()=>$s->currentUrl(),'NETWORK_CHANGED','v33: URL transport network-change is not swallowed by fallback');
    $s->close();
    $report=['suite'=>'Dusk session adapter v33' ,'checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'PHP doubles; NOT real Laravel Dusk/ChromeDriver'];
    echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
