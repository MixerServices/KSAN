<?php
declare(strict_types=1);
/** Offline lifecycle tests. Browser double + real SQLite (PDO or Python bridge). */
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text};
use App\Ksan\Parser\{Context,Credentials,ParserException,Settings,Registry,Vault,AccountStore,Profiles,Runner,RunStore,LoginConfig};
use App\Ksan\Parser\Contracts\{BrowserSession,BrowserDriver,ProtectionSignalsSession};
use App\Ksan\Parser\Modules\Bumerang\{Module,Selectors};
use App\Ksan\Parser\Browser\ProtectionProbe;
use App\Ksan\Parser\Stages\PageInspector;

final class BumerangTestBrowser implements \App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession,ProtectionSignalsSession
{
    public array $visible=[],$evidence=[],$sequence=[],$typed=[],$visits=[];
    public int $clicks=0,$reads=0,$closed=0; public string $url='https://fixture.example/login';
    public ?Closure $onClose=null,$onType=null; public ?string $redirect=null,$formAction=null;
    public function navigate(string $url,int $timeout): array {$this->visits[]=$url;$this->url=$this->redirect??$url;return ['http_status'=>null];}
    public function bumerangSignals(): array {
        return ['ready'=>true,'currency'=>$this->present(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults()['success_selector']),'logout'=>false,
            'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'legacy-test'];
    }
    public function currentUrl(): string {return $this->url;}
    public function present(string $selector): bool {return in_array($selector,$this->visible,true);}
    public function protectionSignals(): array {$this->reads++;return $this->sequence?array_shift($this->sequence):$this->evidence;}
    public function type(string $selector,string $value): void {$this->typed[$selector]=$value;if($this->onType)($this->onType)($this);}
    public function click(string $selector): void {$this->clicks++;}
    public function formTarget(string $passwordSelector,string $submitSelector): ?array {return ['url'=>$this->formAction??$this->url,'method'=>'post'];}
    public function isAlive(): bool {return $this->closed===0;}
    public function close(): void {$this->closed++;if($this->onClose)($this->onClose)();}
}
final class BumerangTestDriver implements BrowserDriver
{
    public int $launches=0;
    public function __construct(public BumerangTestBrowser $browser) {}
    public function launch(array $s,string $p,string $r): BrowserSession {$this->launches++;return $this->browser;}
}
function emptyEvidence(): array {return array_fill_keys(ProtectionProbe::FIELDS,false);}
function cfEvidence(): array {return array_replace(emptyEvidence(),['cf_options'=>true,'cf_interstitial_title'=>true,'cf_wrapper'=>true]);}
function phishEvidence(): array {return array_replace(emptyEvidence(),['cf_phishing_title'=>true,'cf_phishing_form'=>true]);}
function browserWith(array $evidence=[],array $visible=[]): BumerangTestBrowser {$b=new BumerangTestBrowser;$b->evidence=$evidence?:emptyEvidence();$b->visible=$visible;return $b;}
function contextFor(BumerangTestBrowser $b,array $overrides=[]): Context {
    return new Context($b,array_replace(['url'=>'https://fixture.example/login','login_url'=>'https://fixture.example/login','login'=>[],
        'auth_timeout'=>1,'navigation_timeout'=>1,'terminal_confirm_ms'=>1,'state_poll_ms'=>10],$overrides),
        static fn()=>new Credentials('fixture-user','fixture-secret'),static fn()=>false);
}
foreach ($argv as $arg) if(str_starts_with($arg,'--dom-signals=')) {
    $rows=json_decode(file_get_contents(substr($arg,14)),true,32,JSON_THROW_ON_ERROR);$results=[];
    $inspector=new PageInspector(Selectors::defaults(),true);
    foreach($rows as $row) {
        $state=$inspector->inspect(contextFor(browserWith($row['protection'],$row['visible'])));
        $results[]=['name'=>$row['name'],'expected'=>$row['expected'],'state'=>$state->state,'report'=>$state->report()];
    }
    $failed=count(array_filter($results,fn($r)=>$r['expected']!==$r['state']));
    echo json_encode(['results'=>$results,'failed'=>$failed],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);exit($failed?1:0);
}
$checks=[];$verbose=in_array('--verbose',$argv,true);
function ck(bool $pass,string $name): void {global $checks,$verbose;$checks[]=['name'=>$name,'passed'=>$pass];if($verbose||!$pass)fwrite(STDERR,($pass?'PASS ':'FAIL ').$name."\n");}
function errorIs(callable $fn,string $reason,string $name): void {try{$fn();ck(false,$name);}catch(ParserException $e){ck($e->reason===$reason,$name);}}
$base=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-bumerang-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$config=require $base.'/config/ksan-parser.php';$config['root']=$dir.'/runtime';$config['auth_timeout']=1;$config['cloudflare_timeout']=1;$config['terminal_confirm_ms']=1;$config['state_poll_ms']=10;
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($base.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$runDb=test_db($dir.'/parser.sqlite');RunStore::install($runDb,$base.'/database/ksan/parser.sql');$store=new RunStore($runDb);
$key=random_bytes(32);$vault=new Vault(function($value)use($key){$n=random_bytes(24);return base64_encode($n.sodium_crypto_secretbox($value,$n,$key));},
    function($value)use($key){$v=base64_decode($value,true);return sodium_crypto_secretbox_open(substr($v,24),substr($v,0,24),$key);},$key);
$accounts=new AccountStore($db,$vault);$settings=new Settings($config,null,$vault,$db);$profiles=new Profiles($config['root']);
function fixture(): array {
    global $db,$accounts;
    $p=$db->insert('platforms',['code'=>'fixture-'.bin2hex(random_bytes(3)),'name'=>'Fixture','status'=>'published']);
    $db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'login_json'=>'{}','updated_at'=>gmdate('Y-m-d H:i:s')]);
    foreach(['entry','login']as $role)$db->insert('platform_endpoints',['platform_id'=>$p,'url'=>'https://fixture.example','label'=>'Fixture','channel'=>'web','visibility'=>'parser','parser_enabled'=>1,'parser_role'=>$role,'status'=>'published']);
    $accounts->upsert($p,['fixture-user'=>'fixture-secret']);return [$p,(int)$db->value('SELECT id FROM parser_accounts WHERE platform_id=?',[$p])];
}
function runCase(BumerangTestBrowser $b,int $p,int $a,string $step='open',int $hold=0): array {
    global $settings,$config,$store,$events;
    $events=[];$driver=new BumerangTestDriver($b);
    $result=(new Runner($settings,new Registry($config['modules']),$driver,$store,fn()=>['status'=>'available','reason'=>'http_ok','http_code'=>200]))->run((string)$p,(string)$a,$step,$hold,[],
        function($event,$data)use(&$events){$events[]=['event'=>$event,'data'=>$data];});
    return [$result,$driver];
}
$d=Selectors::defaults();$inspector=new PageInspector($d,true);$module=new Module;
ck(LoginConfig::ready($d),'default login selectors are complete without admin values');
ck($d['error_selector']===''&&$d['blocked_selector']===''&&$d['deleted_selector']==='','unsupported error/blocked/deleted selectors stay empty');
ck(LoginConfig::effective($d,['success_selector'=>'#custom'])['success_selector']==='#custom','admin still overrides PHP defaults');
ck((new Registry($config['modules']))->defaults('bumerang')==LoginConfig::validate($d),'registry exposes actual default selectors');
foreach(['token'=>'bad','cf_options'=>'secret']as $key=>$value)errorIs(fn()=>ProtectionProbe::validate(array_replace(emptyEvidence(),[$key=>$value])),'PAGE_PROBE_INVALID','probe rejects unexpected/nonboolean '.$key);
$login=[$d['login_selector'],$d['password_selector'],$d['submit_selector'],$d['guest_selector']];
foreach([
    ['additional',emptyEvidence(),[$d['prechallenge_selector']],'prechallenge'],
    ['login captcha',emptyEvidence(),[...$login,$d['challenge_selector']],'login_challenge'],
    ['login',emptyEvidence(),$login,'guest'],
    ['authenticated',emptyEvidence(),[$d['success_selector']],'authenticated'],
    ['mixed form/account',emptyEvidence(),[...$login,$d['success_selector']],'unknown'],
    ['cloudflare',cfEvidence(),[],'cloudflare'],
    ['phishing',phishEvidence(),[],'phishing'],
    ['phishing first',array_replace(cfEvidence(),['cf_phishing_title'=>true,'cf_phishing_form'=>true]),[],'phishing'],
    ['cf mixed with login',cfEvidence(),$login,'unknown'],
    ['cf mixed with authenticated',cfEvidence(),[$d['success_selector']],'unknown'],
]as [$name,$evidence,$visible,$expected]) {
    $b=browserWith($evidence,$visible);$state=$inspector->inspect(contextFor($b));
    ck($state->state===$expected,'state '.$name.' => '.$expected);
    ck(!$b->typed && !$b->clicks,'inspection '.$name.' never enters credentials/clicks');
}
// Diagnostic mode never performs requested working-mode cleanup.
[$p,$a]=fixture();$path=$profiles->prepare($p,$a,1);file_put_contents($path.'/cache-fixture','keep');
$db->run("UPDATE parser_accounts SET authentication='authenticated',last_auth_at=1 WHERE id=?",[$a]);$before=$db->one('SELECT * FROM parser_accounts WHERE id=?',[$a]);
[$r,$driver]=runCase(browserWith(cfEvidence()),$p,$a,'page.inspect');
ck($r['status']==='succeeded' && $r['stage']['state']==='cloudflare' && !$r['stage']['protection_confirmed'],'inspect reports Cloudflare without confirmation/action');
ck($before===$db->one('SELECT * FROM parser_accounts WHERE id=?',[$a]) && is_file($path.'/cache-fixture'),'inspect preserves all account fields and profile bytes');
$b=browserWith(cfEvidence());$started=microtime(true);$closedBeforeDelete=false;
$b->onClose=function()use($db,$a,$path,&$closedBeforeDelete){$row=$db->one('SELECT * FROM parser_accounts WHERE id=?',[$a]);$closedBeforeDelete=is_dir($path)&&(int)$row['enabled']===1&&(int)$row['credential_version']===1;};
[$r,$driver]=runCase($b,$p,$a,'open',2);
ck($r['error_code']==='CLOUDFLARE_TIMEOUT' && $r['stage']['state']==='cloudflare','working CF waits within budget and reports timeout');
ck($closedBeforeDelete && $b->closed===1 && is_file($path.'/cache-fixture') && $r['profile_cleanup']===null,'CF closes browser but keeps account version and profile bytes');
ck(microtime(true)-$started<2.5,'CF stop does not wait full observation hold');
$row=$db->one('SELECT * FROM parser_accounts WHERE id=?',[$a]);
ck((int)$row['enabled']===1 && $row['authentication']==='unknown' && $row['last_error_code']==='CLOUDFLARE_TIMEOUT','CF is not account retirement');
ck($row['password_encrypted']===$before['password_encrypted']&&$row['login_encrypted']===$before['login_encrypted'],'Cloudflare timeout never modifies encrypted credentials');
ck($driver->launches===1 && count($b->visits)===1 && !$b->typed && !$b->clicks,'CF neither retries navigation nor rotates account nor types/clicks');
// Check single transient detection; no deletion on later unknown state.
[$p,$a]=fixture();$b=browserWith();$b->sequence=[cfEvidence(),emptyEvidence()];
[$r]=runCase($b,$p,$a,'auth.check');
ck($r['profile_cleanup']===null && is_dir($profiles->path($p,$a)),'transient CF marker does not remove profile');
ck((int)$db->value('SELECT credential_version FROM parser_accounts WHERE id=?',[$a])===1,'transient CF does not invalidate session');
// Defer cleanup for non-confirmed shutdown or filesystem locks.
foreach(['lock','close-error']as $mode){
    [$p,$a]=fixture();$path=$profiles->prepare($p,$a,1);$b=browserWith(cfEvidence());
    $b->onClose=static function()use($mode,$path){if($mode==='lock')symlink('fixture-still-running',$path.'/SingletonLock');else throw new RuntimeException('fixture-private-close-error');};
    [$r]=runCase($b,$p,$a);
    ck($r['profile_cleanup']===null && is_dir($path),'CF '.$mode.' does not request destructive deletion');
    ck((int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$a])===1 && (int)$db->value('SELECT credential_version FROM parser_accounts WHERE id=?',[$a])===1,'CF '.$mode.' keeps account and credential version');
    ck($runDb->value('SELECT error_code FROM parser_runs WHERE id=?',[$r['id']])===($mode==='close-error'?'BROWSER_CLOSE_FAILED':'CLOUDFLARE_TIMEOUT'),'CF timeout or close failure is journaled without cleanup');
    if($mode==='lock')unlink($path.'/SingletonLock');
}
[$p,$a]=fixture();$path=$profiles->prepare($p,$a,1);file_put_contents($path.'/cache-fixture','keep');$b=browserWith(phishEvidence());
[$r,$driver]=runCase($b,$p,$a,'login',2);
ck($r['error_code']==='PHISHING_WARNING' && $r['stage']['state']==='phishing','phishing warning is a distinct stop');
ck(is_file($path.'/cache-fixture') && $r['profile_cleanup']===null && !$b->clicks && !$b->typed,'phishing preserves profile and does not proceed/enter credentials');
foreach(['prechallenge'=>[$d['prechallenge_selector']],'login_challenge'=>[...$login,$d['challenge_selector']]]as $expected=>$visible){
    [$p,$a]=fixture();$b=browserWith([], $visible);[$r]=runCase($b,$p,$a);
    ck($r['error_code']==='CHALLENGE_NOT_CONFIGURED' && $r['stage']['state']===$expected,'unsupported '.$expected.' preserves state in final result');
    ck($runDb->value('SELECT stage FROM parser_runs WHERE id=?',[$r['id']])==='challenge_required','challenge state persisted in DB');
    ck(!$b->typed&&!$b->clicks&&$r['profile_cleanup']===null,'unsupported '.$expected.' does not submit/solve/delete');
}
[$p,$a]=fixture();$b=browserWith(cfEvidence());$b->redirect='https://untrusted.example/';[$r]=runCase($b,$p,$a);
ck($r['error_code']==='AUTH_ORIGIN_CHANGED'&&$r['profile_cleanup']===null,'foreign origin cannot trigger account/profile changes');
$b=browserWith(emptyEvidence(),$login);$b->formAction='https://untrusted.example/login';
errorIs(fn()=>$module->run('login',contextFor($b)),'AUTH_UNSAFE_FORM','default matching form still needs same-origin action');
ck(!$b->typed&&!$b->clicks,'foreign POST form never receives credentials');
$b=browserWith(emptyEvidence(),$login);$b->onType=static function($b){$b->evidence=phishEvidence();$b->visible=[];};
ck($module->run('login',contextFor($b))['state']==='phishing','page changed during input stops at explicit phishing state');
ck($b->clicks===0&&count($b->typed)===1,'phishing race cannot cause password input or submit');
[$p,$a]=fixture();$b=browserWith(cfEvidence());[$r]=runCase($b,$p,$a,'page.observe');
ck($r['status']==='succeeded'&&$b->reads===0&&$r['profile_cleanup']===null,'observe remains DOM-free and non-destructive');
ck(!str_contains(Text::json($store->recent(100)),'fixture-secret'),'run table never contains password');
ck(!$db->all('PRAGMA foreign_key_check')&&!$runDb->all('PRAGMA foreign_key_check'),'foreign key integrity');
$files=[];foreach(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($config['root'],FilesystemIterator::SKIP_DOTS))as $f)if($f->isFile())$files[]=$f->getFilename();
ck(!array_filter($files,fn($n)=>preg_match('/\\.(html|png|log)$/',$n)),'no raw HTML/screenshot/log artifacts');
$report=['suite'=>'Bumerang defaults/lifecycle v15','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,
    'scope'=>'BrowserSession double + SQLite bridge when native PDO SQLite absent; sodium encryption test double; no live Laravel/Dusk/site','directory'=>$dir];
file_put_contents($dir.'/report.json',Text::json($report));echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";exit($report['failed']?1:0);
