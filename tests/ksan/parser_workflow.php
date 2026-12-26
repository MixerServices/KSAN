<?php
declare(strict_types=1);
/** php tests/ksan/parser_workflow.php --verbose : изолированная SQLite + fake BrowserSession. */
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text};
use App\Ksan\Parser\{Settings,Vault,AccountStore,AccountPool,Lease,Profiles,Registry,Runner,RunStore,Context,Credentials,ParserException,LoginConfig};
use App\Ksan\Parser\Contracts\{BrowserSession,BrowserDriver,ChallengeHandler};
use App\Ksan\Parser\Modules\Bumerang\Module;
use App\Ksan\Parser\Stages\{PageInspector,PageGate,OriginGuard,PageState};

$base=dirname(__DIR__,2); $dir=sys_get_temp_dir().'/ksan-parser-workflow-'.bin2hex(random_bytes(6)); mkdir($dir,0700,true);
$checks=[]; $verbose=in_array('--verbose',$argv,true); $traces=[];
function check(bool $ok,string $name): void {
    global $checks,$verbose; $checks[]=['name'=>$name,'passed'=>$ok];
    if ($verbose || !$ok) echo ($ok?'PASS ':'FAIL ').$name."\n";
}
function expectError(callable $fn,string $code,string $name): void {
    try { $fn(); check(false,$name); } catch (ParserException $e) { check($e->reason===$code,$name); }
}
$key=random_bytes(32);
$vault=new Vault(function($v) use ($key) { $n=random_bytes(24); return base64_encode($n.sodium_crypto_secretbox($v,$n,$key)); },
    function($v) use ($key) { $x=base64_decode($v,true); return sodium_crypto_secretbox_open(substr($x,24),substr($x,0,24),$key); },$key);
$db=test_db($dir.'/catalog.sqlite'); $db->pdo->exec(file_get_contents($base.'/database/ksan/catalog.sql')); Schema::upgrade($db);
$runDb=test_db($dir.'/parser.sqlite'); RunStore::install($runDb,$base.'/database/ksan/parser.sql'); $store=new RunStore($runDb);
$config=require $base.'/config/ksan-parser.php'; $config['root']=$dir.'/runtime';
$config['auth_timeout']=1; $config['challenge_timeout']=1; $config['state_poll_ms']=10; $config['terminal_confirm_ms']=10;
$selectors=['login_selector'=>'#login','password_selector'=>'#password','submit_selector'=>'#submit','success_selector'=>'#account','error_selector'=>'#error','challenge_selector'=>'#challenge','prechallenge_selector'=>'#pre','guest_selector'=>'#guest','blocked_selector'=>'#blocked','deleted_selector'=>'#deleted'];
$accountStore=new AccountStore($db,$vault);
function platformFixture(string $name,int $count=2): array {
    global $db,$selectors,$accountStore;
    $p=$db->insert('platforms',['code'=>strtolower($name),'name'=>$name,'status'=>'published']);
    $db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'login_json'=>Text::json($selectors),'updated_at'=>gmdate('Y-m-d H:i:s')]);
    $db->insert('platform_endpoints',['platform_id'=>$p,'url'=>'https://fixture.example','label'=>'Entry','channel'=>'web','visibility'=>'parser','parser_enabled'=>1,'parser_role'=>'entry','status'=>'published']);
    $db->insert('platform_endpoints',['platform_id'=>$p,'url'=>'https://fixture.example','label'=>'Login','channel'=>'web','visibility'=>'parser','parser_enabled'=>1,'parser_role'=>'login','status'=>'published']);
    for ($i=1;$i<=$count;$i++) $accountStore->upsert($p,['fixture-'.$i=>'fixture-password-'.$i]);
    return [$p,array_map('intval',array_column($db->all('SELECT id FROM parser_accounts WHERE platform_id=? ORDER BY id',[$p]),'id'))];
}
[$p,[$a,$b]]=platformFixture('Pool'); [$other,[$foreign]]=platformFixture('Other',1);
$settings=new Settings($config,null,$vault,$db); $profiles=new Profiles($config['root']); $pool=new AccountPool($db);
$s=$settings->platform((string)$p);
check(!isset($s['account_id']) && !str_contains(Text::json($s),'fixture-password'),'platform settings do not choose or decrypt an account');
check(AccountPool::requested('')===null && AccountPool::requested('random')===null,'empty/random means allocation at execution');
check(AccountPool::requested('00'.$a)===$a,'canonical account IDs');
foreach (['-1','0','alice','1.0','9999999999999999999999999999999'] as $bad) expectError(fn()=>AccountPool::requested($bad),'IDS_REQUIRED','reject account '.$bad);
$first=Lease::profile($config['root'],'platform-'.$p,'account-'.$a);
$selected=$pool->acquire($s,null); check($selected['account_id']===$b,'random skips occupied profile, chooses free account'); $selected['lease']->release();
$fallback=$pool->acquire($s,$a);check($fallback['account_id']===$b&&$fallback['selection']==='fallback','busy preferred account uses another free profile');$fallback['lease']->release();
expectError(fn()=>$pool->acquire($s,$a,true),'PROFILE_BUSY','strict account never changes to another');
$second=Lease::profile($config['root'],'platform-'.$p,'account-'.$b);
expectError(fn()=>$pool->acquire($s,null),'NO_FREE_ACCOUNTS','all occupied returns explicit pool error'); $first->release(); $second->release();
$db->run('UPDATE parser_accounts SET enabled=0 WHERE id=?',[$a]);
$seen=[];
for ($i=0;$i<8;$i++) { $selected=$pool->acquire($s,null); $seen[]=$selected['account_id']; $selected['lease']->release(); }
check(array_unique($seen)===[$b],'disabled and foreign accounts excluded');
$db->run('UPDATE parser_accounts SET enabled=0 WHERE id=?',[$b]); expectError(fn()=>$pool->acquire($s,null),'NO_ENABLED_ACCOUNTS','no enabled accounts is not browser failure');
$db->run('UPDATE parser_accounts SET enabled=1 WHERE platform_id=?',[$p]);
expectError(fn()=>$pool->acquire($s,$foreign),'ACCOUNT_UNAVAILABLE','cannot select another marketplace account');
$path=$profiles->prepare($p,$a,1); symlink('fixture-running-chrome',$path.'/SingletonLock');
$selected=$pool->acquire($s,null); check($selected['account_id']===$b,'random skips external Chrome profile'); $selected['lease']->release(); unlink($path.'/SingletonLock');
$seen=[];
for ($i=0;$i<64;$i++) { $selected=$pool->acquire($s,null); $seen[$selected['account_id']]=true; $selected['lease']->release(); }
check(count($seen)===2,'random sampling uses both enabled profiles (64 independent selections)');
file_put_contents($path.'/keep','fixture cache');
expectError(fn()=>$profiles->prepare($p,$a,2,false),'PROFILE_RESET_REQUIRED','inspection never deletes a stale profile');
check(is_file($path.'/keep'),'stale inspection keeps profile bytes');
check(LoginConfig::effective(['success_selector'=>'#php'],[])['success_selector']==='#php','PHP defaults supported');
check(LoginConfig::effective(['success_selector'=>'#php'],['success_selector'=>'#admin'])['success_selector']==='#admin','admin selector takes precedence');

final class WorkflowBrowser implements \App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession, \App\Ksan\Parser\Contracts\ProtectionSignalsSession
{
    public string $url='https://fixture.example/start'; public array $visible=['#login','#password','#submit'];
    public array $typed=[],$visits=[],$probes=[]; public int $clicks=0,$closes=0,$presentCalls=0,$urlCalls=0; public bool $closed=false,$cross=false;
    public string $method='post'; public ?string $target=null; public ?Closure $onNavigate=null,$onClick=null,$onClose=null;
    public function protectionSignals(): array { return array_fill_keys(\App\Ksan\Parser\Browser\ProtectionProbe::FIELDS,false); }
 public function navigate(string $url,int $timeout): array {
        $this->visits[]=$url; $this->url=$this->cross?'https://wrong.example/':$url;
        if ($this->onNavigate) ($this->onNavigate)($url,$this); return ['http_status'=>null];
    }
    public function bumerangSignals(): array {
        return ['ready'=>true,'currency'=>($this->present('#account')||$this->present(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults()['success_selector'])),'logout'=>false,
            'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'legacy-test'];
    }
    public function currentUrl(): string { $this->urlCalls++; return $this->url; }
    public function present(string $selector): bool {
        $this->presentCalls++;
        if (isset($this->probes[$selector]) && $this->probes[$selector]) return (bool)array_shift($this->probes[$selector]);
        return $selector!=='' && in_array($selector,$this->visible,true);
    }
    public function type(string $selector,string $value): void { $this->typed[$selector]=$value; }
    public function click(string $selector): void {
        $this->clicks++; if ($this->onClick) ($this->onClick)($this); else $this->visible=['#account'];
    }
    public function formTarget(string $passwordSelector,string $submitSelector): ?array { return ['url'=>$this->target??$this->url,'method'=>$this->method]; }
    public function isAlive(): bool { return !$this->closed; }
    public function close(): void { $this->closed=true; $this->closes++; if ($this->onClose) ($this->onClose)(); }
}
final class WorkflowDriver implements BrowserDriver
{
    public int $launches=0; public array $profilePaths=[];
    public function __construct(public WorkflowBrowser $browser) {}
    public function launch(array $settings,string $profilePath,string $runPath): BrowserSession { $this->launches++; $this->profilePaths[]=$profilePath; return $this->browser; }
}
$resolved=$settings->resolve((string)$p,(string)$a); $decrypts=0; $events=[];
$context=function(WorkflowBrowser $browser,?Closure $control=null,?array $override=null,?Closure $stop=null) use ($resolved,&$decrypts,&$events): Context {
    return new Context($browser,$override??$resolved,function() use (&$decrypts) { $decrypts++; return new Credentials('test-user','test-secret'); },$stop??static fn()=>false,
        function($name,$data) use (&$events) { $events[]=['event'=>$name,'data'=>$data]; },$control);
};
$inspector=new PageInspector; $module=new Module;
foreach (['prechallenge'=>['#pre','#account'],'challenge'=>['#challenge','#account'],'blocked'=>['#blocked','#account'],'deleted'=>['#deleted','#blocked'],'rejected'=>['#error'],'authenticated'=>['#account'],'guest'=>['#guest'],'unknown'=>[]] as $expected=>$elements) {
    $browser=new WorkflowBrowser; $browser->visible=$elements;
    $state=$inspector->inspect($context($browser)); check($state->state===$expected,'state priority '.$expected);
    check(count(array_filter($state->signals,'is_bool'))===count($state->signals) && count($state->signals)>=10,'only boolean DOM signals '.$expected);
}
$browser=new WorkflowBrowser; $browser->visible=['#account','#guest']; check($inspector->inspect($context($browser))->state==='unknown','contradictory guest/account markers are not success');
$browser=new WorkflowBrowser; $browser->visible=['#account']; $before=$decrypts;
$result=$module->run('open',$context($browser)); check($result['authentication']==='authenticated' && $decrypts===$before && $browser->clicks===0,'persistent authenticated session avoids credentials and form submit');
// Автоматический контракт проверяется только синтетическим обработчиком, не реальной CAPTCHA.
final class FixtureChallenge implements ChallengeHandler
{
    public int $calls=0;
    public function __construct(private Closure $action) {}
    public function handle(Context $c,PageState $state,float $deadline): void
    { $c->checkStop(); $this->calls++; ($this->action)($c,$state); }
}
foreach ([false,true] as $hidden) {
    $browser=new WorkflowBrowser; $browser->visible=['#pre']; $calls=0; $before=$decrypts;
    $cfg=$resolved; $cfg['headless']=$hidden;
    expectError(fn()=>$module->run('open',$context($browser,function() use (&$calls) { $calls++; return 'check'; },$cfg)),
        'CHALLENGE_NOT_CONFIGURED','unimplemented challenge fails identically headed/headless '.(int)$hidden);
    check($calls===0 && $decrypts===$before && $browser->clicks===0,'no STDIN wait or credentials for challenge '.(int)$hidden);
}
$browser=new WorkflowBrowser; $browser->visible=['#pre']; $events=[];
$handler=new FixtureChallenge(static function($c) { $c->browser->visible=['#login','#password','#submit']; });
$gate=new PageGate($inspector,$handler); $ctx=$context($browser);
$result=$gate->visit($ctx,$ctx->settings['url']);
check($result['authentication']==='authenticated' && $browser->clicks===1 && $handler->calls===1,'automatic fixture challenge continues to one login in same context');
check(in_array('challenge_cleared',array_column($events,'event'),true),'automatic completion has explicit event');
$traces['pre_challenge_login']=$events;
$browser=new WorkflowBrowser; $browser->visible=['#pre']; $before=$decrypts;
$handler=new FixtureChallenge(static function($c) { $c->browser->visible=[]; });
$result=(new PageGate($inspector,$handler))->visit($context($browser),$resolved['url']);
check($result['authentication']==='unknown' && $browser->clicks===0 && $decrypts===$before,'disappearing challenge alone is neither auth nor guest');
$browser=new WorkflowBrowser; $browser->visible=['#pre'];
expectError(fn()=>$module->run('open',$context($browser,null,null,static fn()=>true)),'CANCELLED','stop signal interrupts automation without STDIN');
$handler=new FixtureChallenge(static function($c) {});
expectError(fn()=>(new PageGate($inspector,$handler))->visit($context($browser),$resolved['url']),'CHALLENGE_TIMEOUT','unchanged challenge is bounded, not infinite wait');
$handler=new FixtureChallenge(static function($c,$state) { $c->browser->visible=[$state->state==='prechallenge'?'#challenge':'#pre']; });
$cycleConfig=$resolved;$cycleConfig['max_challenge_total_attempts']=6;
expectError(fn()=>(new PageGate($inspector,$handler))->visit($context($browser,null,$cycleConfig),$resolved['url']),'CHALLENGE_TOTAL_LIMIT','oscillating phases cannot bypass overall run safeguard');
check($handler->calls===6,'separate overall safeguard caps oscillating phases without sharing their local limit');
$browser=new WorkflowBrowser; $browser->onClick=static function($b) { $b->visible=['#challenge']; };
$handler=new FixtureChallenge(static function($c) { $c->browser->visible=['#account']; });
$result=(new PageGate($inspector,$handler))->visit($context($browser),$resolved['login_url']);
check($result['authentication']==='authenticated' && $browser->clicks===1,'post-login synthetic challenge continues without a second login');
$browser=new WorkflowBrowser; $browser->onClick=static function($b) { $b->visible=['#error']; }; $ctx=$context($browser);
$result=$module->run('login',$ctx); $module->resume($ctx);
check($result['authentication']==='rejected' && $browser->clicks===1,'wrong password is not retried on resume');
$browser=new WorkflowBrowser; $browser->onClick=static function($b) { $b->visible=['#login','#password','#submit']; }; $ctx=$context($browser);
$module->run('login',$ctx); $module->resume($ctx); check($browser->clicks===1,'unchanged login form cannot cause second submit');
$browser=new WorkflowBrowser; $browser->cross=true; $before=$decrypts;
expectError(fn()=>$module->run('open',$context($browser)),'AUTH_ORIGIN_CHANGED','foreign redirect is not a login target'); check($before===$decrypts && !$browser->typed,'foreign origin never decrypts credentials');
$browser=new WorkflowBrowser; $browser->visible=['#blocked']; $browser->probes['#blocked']=[true,false];
$result=$module->check($context($browser)); check(!$result['terminal_confirmed'],'single transient blocked marker is insufficient for deletion');
$browser=new WorkflowBrowser; $browser->visible=['#blocked'];
$result=$module->check($context($browser)); check($result['terminal_confirmed'] && $result['state']==='blocked','persistent account block requires two matching observations');
// A private entry page may show a guest marker without embedding the actual login form.
$browser=new WorkflowBrowser; $logged=false;
$browser->onNavigate=static function($url,$b) use (&$logged) { $b->visible=$logged?['#account']:(str_ends_with($url,'/login')?['#login','#password','#submit']:['#guest']); };
$browser->onClick=static function($b) use (&$logged) { $logged=true; $b->visible=['#account']; $b->url='https://fixture.example/home'; };
$cfg=$resolved;$cfg['url']='https://fixture.example/start';
$result=$module->run('open',$context($browser,null,$cfg));
check($result['authentication']==='authenticated' && $browser->visits===['https://fixture.example/start','https://fixture.example/login','https://fixture.example/start'],'guard returns to requested page after login without changing account');

// Runner -> AccountStore -> filesystem lifecycle. Real SQLite, no live browser.
function runFixture(WorkflowBrowser $browser,int $platform,string $account='',string $step='open',?Closure $control=null): array {
    global $settings,$config,$store,$events;
    $events=[]; $driver=new WorkflowDriver($browser);
    $r=(new Runner($settings,new Registry($config['modules']),$driver,$store,fn()=>['status'=>'available','reason'=>'http_ok','http_code'=>200]))->run((string)$platform,$account,$step,0,[],
        function($name,$data) use (&$events) { $events[]=['event'=>$name,'data'=>$data]; },$control,null,true);
    return [$r,$driver];
}
[$tp,[$ta,$tb]]=platformFixture('Retirement'); $path=$profiles->prepare($tp,$ta,1); file_put_contents($path.'/fixture-cache','x');
$browser=new WorkflowBrowser; $browser->visible=['#blocked']; $closeOrder=false;
$browser->onClose=function() use ($db,$ta,$path,&$closeOrder) { $closeOrder=(int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$ta])===0 && is_dir($path); };
[$result,$driver]=runFixture($browser,$tp,(string)$ta);
check($result['error_code']==='ACCOUNT_BLOCKED' && $result['status']==='failed','confirmed block is failed run, not success');
check($closeOrder && $browser->closed && !is_dir($path),'disable account -> close Chrome -> delete profile ordering');
check($result['profile_cleanup']==='cleared' && $driver->launches===1,'blocked run neither rotates accounts nor relaunches Chrome');
$row=$db->one('SELECT * FROM parser_accounts WHERE id=?',[$ta]);
check((int)$row['enabled']===0 && $row['last_error_code']==='ACCOUNT_BLOCKED' && (int)$row['credential_version']===2,'blocked account stays in database disabled with invalidated profile version');
check($vault->decrypt($row['password_encrypted'])==='fixture-password-1','retirement preserves encrypted credentials for administrator');
$traces['blocked_account']=$events;
$browser=new WorkflowBrowser; $browser->visible=['#account']; [$result,$driver]=runFixture($browser,$tp);
check($result['account_id']===$tb,'next independent run excludes disabled account');
[$dp,[$da]]=platformFixture('Deleted',1); $browser=new WorkflowBrowser; $browser->visible=['#deleted'];
[$result,$driver]=runFixture($browser,$dp,(string)$da); check($result['error_code']==='ACCOUNT_DELETED' && !is_dir($profiles->path($dp,$da)),'deleted account marker retires and clears profile');
[$ip,[$ia]]=platformFixture('Inspect',1); $path=$profiles->prepare($ip,$ia,1); file_put_contents($path.'/keep','x');
$browser=new WorkflowBrowser; $browser->visible=['#blocked']; [$result,$driver]=runFixture($browser,$ip,(string)$ia,'page.inspect');
check($result['status']==='succeeded' && $result['stage']['state']==='blocked' && !$result['stage']['terminal_confirmed'],'inspection reports blocked signal but does not activate destructive handling');
check((int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$ia])===1 && is_file($path.'/keep') && !$browser->typed,'inspection preserves account/profile and never types credentials');
$db->run('UPDATE parser_accounts SET credential_version=2 WHERE id=?',[$ia]);
$browser=new WorkflowBrowser; [$result,$driver]=runFixture($browser,$ip,(string)$ia,'page.inspect');
check($result['error_code']==='PROFILE_RESET_REQUIRED' && $driver->launches===0 && is_file($path.'/keep'),'inspection reports version mismatch rather than silently resetting profile');
[$fp,[$fa]]=platformFixture('Deferred',1); $path=$profiles->prepare($fp,$fa,1);
$browser=new WorkflowBrowser; $browser->visible=['#blocked']; $browser->onClose=static function() use ($path) { symlink('unconfirmed-chrome',$path.'/SingletonLock'); };
[$result,$driver]=runFixture($browser,$fp,(string)$fa);
check($result['profile_cleanup']==='deferred' && $result['cleanup_error_code']==='EXTERNAL_PROFILE_LOCK' && is_dir($path),'live/external Chrome lock prevents automatic deletion');
check((int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$fa])===0 && $db->value('SELECT last_error_code FROM parser_accounts WHERE id=?',[$fa])==='ACCOUNT_BLOCKED','cleanup failure still excludes blocked account');
check($runDb->value('SELECT error_code FROM parser_runs WHERE id=?',[$result['id']])==='PROFILE_CLEAR_DEFERRED','deferred cleanup is persisted in run journal'); unlink($path.'/SingletonLock');
[$up,[$ua]]=platformFixture('Unknown',1); $browser=new WorkflowBrowser; $browser->visible=[]; [$result,$driver]=runFixture($browser,$up,(string)$ua);
check($result['error_code']==='AUTH_UNCONFIRMED' && (int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$ua])===1 && is_dir($profiles->path($up,$ua)),'unknown/error page never retires account or deletes profile');
$browser=new WorkflowBrowser; $browser->visible=['#pre']; $controls=0;
[$result,$driver]=runFixture($browser,$up,(string)$ua,'open',function() use (&$controls) { $controls++; return 'check'; });
check($result['error_code']==='CHALLENGE_NOT_CONFIGURED' && $browser->closed && $controls===0,'runner exits unsupported challenge without asking an operator');
$lock=Lease::profile($config['root'],'platform-'.$up,'account-'.$ua); $lock->release(); check(true,'profile lease released after unsupported challenge');
check($db->value('SELECT authentication FROM parser_accounts WHERE id=?',[$ua])==='unknown','unsupported automatic stage is unknown, not manual_required');

// v33: confirmation is visible during the run, not just on its final return.
[$lp,[$la]]=platformFixture('LiveAuth',1);$db->run("UPDATE parser_accounts SET last_error_code='AUTH_UNCONFIRMED' WHERE id=?",[$la]);
$browser=new WorkflowBrowser;$browser->visible=['#account'];$observedLive=false;
$driver=new WorkflowDriver($browser);
$result=(new Runner($settings,new Registry($config['modules']),$driver,$store,fn()=>['status'=>'available','reason'=>'http_ok','http_code'=>200]))->run((string)$lp,(string)$la,'open',0,[],function($name,$data)use($db,$la,&$observedLive){if($name==='page'&&($data['authentication']??'')==='authenticated')$observedLive=$db->value('SELECT authentication FROM parser_accounts WHERE id=?',[$la])==='authenticated'&&$db->value('SELECT last_error_code FROM parser_accounts WHERE id=?',[$la])===null;});
check($observedLive&&$result['status']==='succeeded','v33: confirmed auth clears stale error before the completion event');
$db->run("UPDATE parser_accounts SET authentication='unknown',last_auth_at=42,last_error_code='AUTH_UNCONFIRMED' WHERE id=?",[$la]);$priorAuth=$db->one('SELECT authentication,last_auth_at,last_error_code FROM parser_accounts WHERE id=?',[$la]);
$browser=new WorkflowBrowser;$browser->visible=['#account'];[$result,$driver]=runFixture($browser,$lp,(string)$la,'page.inspect');
check($result['stage']['authentication']==='authenticated'&&$priorAuth===$db->one('SELECT authentication,last_auth_at,last_error_code FROM parser_accounts WHERE id=?',[$la]),'v33: passive diagnostic success never mutates account state');

// Наблюдение полностью отделено от состояния сайта, в том числе во время hold.
[$op,[$oa]]=platformFixture('Observe',1);
$db->run("UPDATE parser_accounts SET authentication='authenticated',last_auth_at=12345 WHERE id=?",[$oa]);
$prior=$db->one('SELECT * FROM parser_accounts WHERE id=?',[$oa]);
$path=$profiles->prepare($op,$oa,1); file_put_contents($path.'/keep','observer cache');
$browser=new WorkflowBrowser; $browser->visible=['#blocked','#deleted','#pre']; $events=[];
$driver=new WorkflowDriver($browser);
$result=(new Runner($settings,new Registry($config['modules']),$driver,$store,fn()=>['status'=>'available','reason'=>'http_ok','http_code'=>200]))->run('observe','','page.observe',1,[],
    function($name,$data) use (&$events) { $events[]=['event'=>$name,'data'=>$data]; });
check($result['status']==='succeeded' && $result['account_id']===$oa,'observe resolves exact code and chooses random enabled account without STDIN');
check($browser->presentCalls===0 && $browser->urlCalls===0,'observe and hold never read DOM or classify redirected/current page');
check(!$browser->typed && $browser->clicks===0 && count($browser->visits)===1,'observe only navigates once, without form fields or clicks');
check($prior===$db->one('SELECT * FROM parser_accounts WHERE id=?',[$oa]) && is_file($path.'/keep'),'observe leaves all account fields and cached profile intact');
check($browser->closed && $result['stage']['authentication']==='unknown','observer finishes and closes browser without claiming logged in');
$traces['observe']=$events;
$db->run("UPDATE parser_platform_settings SET login_json='{}' WHERE platform_id=?",[$op]);
$browser=new WorkflowBrowser; $driver=new WorkflowDriver($browser);
$started=microtime(true);
$result=(new Runner($settings,new Registry($config['modules']),$driver,$store,fn()=>['status'=>'available','reason'=>'http_ok','http_code'=>200]))->run((string)$op,'','page.observe');
check($result['status']==='succeeded' && $browser->presentCalls===0 && microtime(true)-$started<2,'zero hold defaults to finite run and needs no selectors');
check($settings->platform('pool')['platform_id']===$p,'exact platform code resolves to canonical ID');
expectError(fn()=>$settings->platform('bumerang'),'PLATFORM_NOT_FOUND','module name does not silently select an unrelated marketplace');
$encoded=Text::json($events); check(!str_contains($encoded,'test-secret') && !str_contains($encoded,'fixture-password') && !str_contains($encoded,'password_encrypted'),'event stream contains no credential values or ciphertext');
check(!str_contains(Text::json($store->recent(100)),'fixture-password'),'run table contains no credentials');
check(!$db->all('PRAGMA foreign_key_check') && !$runDb->all('PRAGMA foreign_key_check'),'foreign keys remain valid');
$files=[]; foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($config['root'],FilesystemIterator::SKIP_DOTS)) as $f) if ($f->isFile()) $files[]=$f->getFilename();
check(!array_filter($files,fn($name)=>preg_match('/\.(html|png|log)$/',$name)),'runtime creates no HTML, screenshots or driver logs');
$report=['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,
    'database'=>in_array('sqlite',PDO::getAvailableDrivers(),true)?'native PDO SQLite':'Python SQLite bridge',
    'browser'=>'fake BrowserSession; not a real Dusk run','directory'=>$dir];
file_put_contents($dir.'/report.json',Text::json($report)); file_put_contents($dir.'/traces.json',Text::json($traces));
if ($verbose) echo "\nExample PHP event stream (fixture only):\n".json_encode($traces['pre_challenge_login'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";
echo json_encode(array_diff_key($report,['tests'=>1]),JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n"; exit($report['failed']?1:0);
