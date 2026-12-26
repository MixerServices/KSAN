<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text,Media,MediaJobs,MediaAttachment};
use App\Ksan\Parser\{Settings,Vault,AccountStore,Profiles,Lease,Registry,Runner,RunStore,MediaSession,ParserException,CollectionWriter};
use App\Ksan\Parser\Contracts\{BrowserSession,BrowserDriver};
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-auth28-'.bin2hex(random_bytes(5));mkdir($dir,0755,true);
$checks=[];function ck28(bool $ok,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $n\n");}
function err28(callable $f,string $code,string $n):void{try{$f();ck28(false,$n);}catch(ParserException $e){ck28($e->reason===$code,$n.' ['.$e->reason.']');}}
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$state=test_db($dir.'/state.sqlite');$state->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$rd=test_db($dir.'/parser.sqlite');RunStore::install($rd,$root.'/database/ksan/parser.sql');$store=new RunStore($rd);
$key=random_bytes(32);$vault=new Vault(function($v)use($key){$n=random_bytes(24);return base64_encode($n.sodium_crypto_secretbox($v,$n,$key));},function($v)use($key){$v=base64_decode($v,true);return sodium_crypto_secretbox_open(substr($v,24),substr($v,0,24),$key);},$key);
$config=require $root.'/config/ksan-parser.php';$config['root']=$dir.'/profiles';$config['auth_timeout']=1;$config['state_poll_ms']=10;$config['terminal_confirm_ms']=10;$config['page_timeout']=5;$config['cloudflare_timeout']=1;
$selectors=['login_selector'=>'#login','password_selector'=>'#password','submit_selector'=>'#submit','success_selector'=>'#account','error_selector'=>'#error','challenge_selector'=>'#challenge','prechallenge_selector'=>'#pre','guest_selector'=>'#guest','blocked_selector'=>'#blocked','deleted_selector'=>'#deleted'];
$p=$db->insert('platforms',['code'=>'auth28','name'=>'Session fixture','status'=>'published']);
$db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'login_json'=>Text::json($selectors),'updated_at'=>gmdate('Y-m-d H:i:s')]);
$endpoint=$db->insert('platform_endpoints',['platform_id'=>$p,'url'=>'https://fixture.example','label'=>'Entry','channel'=>'web','visibility'=>'parser','parser_enabled'=>1,'status'=>'published']);
$db->insert('platform_endpoints',['platform_id'=>$p,'url'=>'https://mirror.example','label'=>'Second mirror','channel'=>'web','visibility'=>'parser','parser_enabled'=>1,'status'=>'published']);
$accounts=new AccountStore($db,$vault);$accounts->upsert($p,['one'=>'secret-one','two'=>'secret-two']);$ids=array_column($db->all('SELECT id FROM parser_accounts ORDER BY id'),'id');$a=(int)$ids[0];$b=(int)$ids[1];
$settings=new Settings($config,null,$vault,$db);$request=['url'=>'https://fixture.example/storage/stores/5/a.png','referer'=>'https://fixture.example/stores?page=2','cookies'=>[['name'=>'sid','value'=>'STALE-SID','domain'=>'fixture.example','path'=>'/']],'user_agent'=>'old-browser','proxy'=>'socks5h://127.0.0.1:9059','allow_direct'=>false];
$payload=['request'=>$request,'identity'=>['platform_id'=>$p,'account_id'=>$a,'credential_version'=>1,'module'=>'bumerang']];$job=['platform_id'=>$p,'account_id'=>$a];
final class MediaBrowser28 implements \App\Ksan\Parser\Contracts\CollectionSession,\App\Ksan\Parser\Contracts\ImageRequestSession,\App\Ksan\Parser\Contracts\PageResourcesSession,\App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession, \App\Ksan\Parser\Contracts\ProtectionSignalsSession
{
    public string $url='https://fixture.example/start'; public array $visible=['#login','#password','#submit'];
    public array $typed=[],$visits=[],$probes=[]; public int $clicks=0,$closes=0,$presentCalls=0,$urlCalls=0; public bool $closed=false,$cross=false;
    public string $method='post'; public ?string $target=null; public ?Closure $onNavigate=null,$onClick=null,$onClose=null;
    
    public int $downloads=0;public array $imageUrls=[],$imagePolicies=[];public string $cookieValue='LIVE-SID';public ?Closure $onImage=null;public bool $cookiesEmpty=false,$cloudflare=false;
    public function extract(string $script):array{return [];}
    public function imageRequest(string $url):array{return ['url'=>$url,'referer'=>$this->url,'cookies'=>$this->cookiesEmpty?[]:[['name'=>'sid','value'=>$this->cookieValue,'domain'=>'fixture.example','path'=>'/','secure'=>true]],'user_agent'=>'live-browser','proxy'=>'socks5h://127.0.0.1:9050','allow_direct'=>false];}
    public function imageBytes(string $url,int $maxBytes):string{$this->downloads++;$this->imageUrls[]=$url;if($this->onImage)return ($this->onImage)($this,$url);return file_get_contents(dirname(__DIR__,2).'/resources/ksan/demo-media/demo-seller-1.png');}
    public function challengePresent(string $selector):bool{return $this->present($selector);}
    public function setImageLoading(bool $enabled):bool{$this->imagePolicies[]=$enabled;return true;}
    public function waitForChallenge(string $image,string $input,string $button,float $deadline,Closure $checkpoint):void{$checkpoint();}
    public function waitForImages(float $deadline,Closure $checkpoint):void{$checkpoint();}

    public function protectionSignals(): array { $v=array_fill_keys(\App\Ksan\Parser\Browser\ProtectionProbe::FIELDS,false);if($this->cloudflare)$v['cf_options']=$v['cf_orchestrate']=true;return $v; }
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
final class MediaDriver28 implements BrowserDriver
{
    public int $launches=0; public array $profilePaths=[],$settings=[];
    public function __construct(public MediaBrowser28 $browser) {}
    public function launch(array $settings,string $profilePath,string $runPath): BrowserSession { $this->launches++; $this->profilePaths[]=$profilePath;$this->settings[]=$settings; return $this->browser; }
}

function session28(MediaBrowser28 $b):array{global $settings,$config,$store;$d=new MediaDriver28($b);$events=[];$s=new MediaSession(new Runner($settings,new Registry($config['modules']),$d,$store),$settings,function($name,$data)use(&$events){$events[]=['name'=>$name,'data'=>$data];});return [$s,$d];}
$png=file_get_contents($root.'/resources/ksan/demo-media/demo-seller-1.png');
// A real Runner, locks, AccountStore, PageInspector/PageGate; only browser transport is controlled.
$browser=new MediaBrowser28;$browser->visible=['#account'];[$session,$driver]=session28($browser);
$bytes=$session($job,$payload);ck28($bytes===$png,'complete original bytes returned after confirmed login');
ck28($browser->downloads===1&&$browser->clicks===0&&$browser->closes===1,'persistent session needs no login submit and closes once');
ck28($browser->visits===[$request['referer']],'authorization checked on exact referer, not random mirror');
ck28($driver->settings[0]['headless']===true,'worker defaults to hidden Chrome without DISPLAY');
ck28($driver->settings[0]['account_id']===$a&&str_contains($driver->profilePaths[0],'/platform-'.$p.'/account-'.$a),'original marketplace/account profile acquired');
ck28($browser->imageRequest($request['url'])['cookies'][0]['value']==='LIVE-SID','fresh live browser cookies, not encrypted stale snapshot');
ck28(!in_array(true,$browser->imagePolicies,true),'ordinary background file fetch does not enable visual images');
ck28($db->value('SELECT authentication FROM parser_accounts WHERE id=?',[$a])==='authenticated','confirmed session persisted in account state');
// Expired/guest session must log in in that profile before downloading.
$browser=new MediaBrowser28;[$session,$driver]=session28($browser);$bytes=$session($job,$payload);
ck28($browser->clicks===1&&$browser->downloads===1&&$browser->typed['#login']==='one','expired session logs in using same account before image');
ck28(end($browser->visits)===$request['referer'],'returns from login to original card page');
// HTTP authentication rejection or an HTML interstitial: one page recovery, not anonymous retry.
$browser=new MediaBrowser28;$browser->visible=['#account'];$browser->onImage=function($b)use($png){if($b->downloads===1){$b->visible=['#login','#password','#submit'];throw new ParserException('IMAGE_HTTP_401','expired');}return $png;};[$session]=session28($browser);$session($job,$payload);
ck28($browser->downloads===2&&$browser->clicks===1,'HTTP401 restores page/login once then retries with new session');
$browser=new MediaBrowser28;$browser->visible=['#account'];$browser->onImage=fn()=>throw new ParserException('IMAGE_CONTENT','HTML');[$session]=session28($browser);err28(fn()=>$session($job,$payload),'IMAGE_CONTENT','repeated HTML interstitial fails bounded');ck28($browser->downloads===2&&$browser->closes===1,'only one recovery for repeated invalid response');

$browser=new MediaBrowser28;$browser->visible=[];[$session]=session28($browser);err28(fn()=>$session($job,$payload),'AUTH_UNCONFIRMED','unrecognized page is not authentication');ck28($browser->downloads===0,'unknown page never proceeds to image request');
$browser=new MediaBrowser28;$browser->visible=['#account'];$browser->cloudflare=true;[$session]=session28($browser);err28(fn()=>$session($job,$payload),'CLOUDFLARE_TIMEOUT','Cloudflare has priority over stale signed-in markup');ck28($browser->downloads===0&&(int)$db->value('SELECT enabled FROM parser_accounts WHERE id=?',[$a])===1,'protection timeout does not download or disable account');
$browser=new MediaBrowser28;$browser->visible=['#account'];$browser->onImage=function()use($db,$a,$png){$db->run('UPDATE parser_accounts SET enabled=0 WHERE id=?',[$a]);return $png;};[$session]=session28($browser);err28(fn()=>$session($job,$payload),'ACCOUNT_CHANGED','account disabled during download prevents returning bytes for attachment');$db->run('UPDATE parser_accounts SET enabled=1 WHERE id=?',[$a]);
$browser=new MediaBrowser28;$browser->visible=['#account'];[$session]=session28($browser);err28(fn()=>$session($job,$payload,fn()=>true),'CANCELLED','stop signal interrupts before network');ck28($browser->downloads===0,'cancelled work performs no image fetch');
// No implicit anonymous public-CDN requests or cross-origin cookie leakage.
$browser=new MediaBrowser28;$browser->visible=['#account'];$browser->cookiesEmpty=true;[$session]=session28($browser);err28(fn()=>$session($job,$payload),'IMAGE_AUTH_COOKIES_REQUIRED','empty cookies cannot downgrade to anonymous fetch');ck28($browser->downloads===0,'empty-cookie image is not requested');
$browser=new MediaBrowser28;$browser->visible=['#account'];[$session]=session28($browser);$foreign=$payload;$foreign['request']['url']='https://cdn.other.example/logo.png';err28(fn()=>$session($job,$foreign),'IMAGE_AUTH_COOKIES_REQUIRED','unscoped foreign CDN not given marketplace cookies');ck28($browser->downloads===0,'foreign CDN receives no request');
$browser=new MediaBrowser28;$browser->visible=['#account'];[$session]=session28($browser);$mirror=$payload;$mirror['request']['url']='https://mirror.example/storage/stores/5/a.png?rev=3';$session($job,$mirror);ck28($browser->imageUrls===['https://fixture.example/storage/stores/5/a.png?rev=3'],'known alternative mirror image rebased to authenticated origin preserving path/query');
// Profile occupancy: must wait, not take account two.
$browser=new MediaBrowser28;$browser->visible=['#account'];[$session,$driver]=session28($browser);$lock=Lease::profile($config['root'],'platform-'.$p,'account-'.$a);err28(fn()=>$session($job,$payload),'PROFILE_BUSY','busy original profile never switches to account two');ck28($driver->launches===0,'no browser opened while own profile busy');$lock->release();
$bad=$payload;$bad['identity']['credential_version']=2;err28(fn()=>$session($job,$bad),'IMAGE_ACCOUNT_CHANGED','changed credential version rejected before browser');ck28($driver->launches===0,'stale credentials do not open profile');
$bad=$payload;$bad['identity']['account_id']=$b;err28(fn()=>$session($job,$bad),'IMAGE_ACCOUNT_CHANGED','payload account mismatch rejected');
$bad=$payload;$bad['request']['referer']='https://unknown.example/stores';err28(fn()=>$session($job,$bad),'IMAGE_ORIGIN_DISABLED','unregistered referer cannot be visited');
$db->run('UPDATE platform_endpoints SET parser_enabled=0 WHERE id=?',[$endpoint]);err28(fn()=>$session($job,$payload),'IMAGE_ORIGIN_DISABLED','manually disabled mirror not silently substituted');$db->run('UPDATE platform_endpoints SET parser_enabled=1 WHERE id=?',[$endpoint]);
$db->run('UPDATE parser_accounts SET enabled=0 WHERE id=?',[$a]);err28(fn()=>$session($job,$payload),'ACCOUNT_UNAVAILABLE','disabled account rejected without fallback');$db->run('UPDATE parser_accounts SET enabled=1 WHERE id=?',[$a]);
err28(fn()=>$session(['platform_id'=>$p,'account_id'=>null],$payload),'IMAGE_ACCOUNT_REQUIRED','legacy job without account requires rescan, no anonymous transport');
// The actual durable queue uses this authentication adapter, then attaches full bytes.
$writer=new CollectionWriter($db,$dir.'/media');$attach=new MediaAttachment($db,$writer);$now=time();$clock=function()use(&$now){return $now;};$browser=new MediaBrowser28;$browser->visible=['#account'];[$session]=session28($browser);
$jobs=new MediaJobs($state,$attach,$vault,[],clock:$clock,authenticatedFetch:Closure::fromCallable($session));
$owner=$writer->seller($p,['external_id'=>'queued','name'=>'Queued storefront','seller_path'=>'/stores/queued'],null);
$id=$jobs->enqueue('card',$owner['card_id'],$p,$request,$a,$payload['identity']);$lock=Lease::profile($config['root'],'platform-'.$p,'account-'.$a);$res=$jobs->work();$lock->release();
ck28($res['status']==='waiting_profile'&&(int)$state->value('SELECT attempts FROM media_download_jobs WHERE id=?',[$id])===0,'busy profile defers job without consuming attempt');ck28($jobs->work()===null,'profile retry is delayed rather than tight loop');$now+=16;$res=$jobs->work();
ck28($res['status']==='done'&&$res['account_id']===$a&&$res['platform_id']===$p,'durable worker reports confirmed owning account/platform');
$uid=$res['uid']??'';$m=new Media($db,$dir.'/media');ck28($m->file($uid)!==null&&hash_file('sha256',$m->file($uid)['path'])===hash('sha256',$png),'authenticated worker stores exact original file');
ck28($db->value('SELECT photo_uid FROM photos WHERE card_id=?',[$owner['card_id']])===$uid&&(int)$db->value('SELECT photo_card_id FROM sellers WHERE id=?',[$owner['seller_id']])===$owner['card_id'],'authenticated logo immediately binds storefront and parent profile');
ck28($state->value('SELECT payload FROM media_download_jobs WHERE id=?',[$id])===null,'encrypted snapshot erased on success');
$owner2=$writer->seller($p,['external_id'=>'anonymous','name'=>'No adapter','seller_path'=>'/stores/anonymous'],null);$noAdapter=new MediaJobs($state,$attach,$vault);$noAdapter->enqueue('card',$owner2['card_id'],$p,$request,$a);$res=$noAdapter->work();ck28($res['status']==='failed'&&$res['reason']==='IMAGE_AUTH_REQUIRED','missing production adapter never invokes raw ImageDownload');
// Existing publication boundaries / HTTP cache decisions must not mistake pending cards for public ones.
ck28(!$m->publiclyReferenced($uid),'pending storefront logo excluded from shared cache');$db->run("UPDATE sellers SET status='published' WHERE id=?",[$owner['seller_id']]);$db->run("UPDATE seller_cards SET status='published' WHERE id=?",[$owner['card_id']]);ck28($m->publiclyReferenced($uid),'published storefront logo eligible for bounded public cache');
$db->run('UPDATE photos SET enabled=0 WHERE card_id=?',[$owner['card_id']]);ck28(!$m->publiclyReferenced($uid),'disabled image attachment excluded from shared cache');$db->run('UPDATE photos SET enabled=1 WHERE card_id=?',[$owner['card_id']]);$db->run('UPDATE media_assets SET enabled=0 WHERE uid=?',[$uid]);ck28(!$m->publiclyReferenced($uid),'globally disabled original excluded from cache');
ck28($db->all('PRAGMA foreign_key_check')===[]&&$state->all('PRAGMA foreign_key_check')===[],'catalog and job foreign keys intact');
$failed=count(array_filter($checks,fn($c)=>!$c['passed']));echo Text::json(['checks'=>count($checks),'failed'=>$failed,'tests'=>$checks,'scope'=>'production Runner/PageGate/AccountStore/queue; SQLite bridge and controlled browser transport; no live marketplace']);exit($failed?1:0);
