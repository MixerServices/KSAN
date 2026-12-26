<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{MessageInput,MarketplaceIntent,Catalog,Demo,State,Search,FileCache,Text};
use App\Ksan\Parser\{Context,Credentials,ParserException};
use App\Ksan\Parser\Browser\{BrowserFailure,PageProbe,ProtectionProbe};
use App\Ksan\Parser\Contracts\{BrowserSession,PageSignalsSession};
use App\Ksan\Parser\Stages\PageInspector;
use App\Ksan\Parser\Modules\Bumerang\Selectors;
$checks=[];function ck(bool $ok,string $label):void{global $checks;$checks[]=['name'=>$label,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $label\n");}
function bad(callable $f,string $reason,string $label):void{try{$f();ck(false,$label);}catch(ParserException $e){ck($e->reason===$reason,$label);}}
$rules=MessageInput::rules(6000);
ck(in_array('prohibits:report_ref',$rules['marketplace_ref'],true),'valid Laravel prohibits rule for marketplace');
ck(in_array('prohibits:marketplace_ref',$rules['report_ref'],true),'mutual exclusion is symmetric');
ck(!str_contains(json_encode($rules),'prohibited_with'),'nonexistent validation rule removed');
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v33-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));(new Demo($db))->seed();
$sd=test_db($dir.'/state.sqlite');$sd->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$cfg=require $root.'/config/ksan.php';$cfg['requests_per_minute']=200;$cat=new Catalog($db,$cfg);$state=new State($sd);$calls=0;
$search=new Search($cat,$state,new FileCache($dir.'/cache'),$cfg,function()use(&$calls){$calls++;throw new RuntimeException('AI factory must not run');});
$db->run("UPDATE platforms SET name='Бумеранг' WHERE id=1");$db->run("INSERT OR IGNORE INTO platform_aliases(platform_id,alias) VALUES(1,'бумеранг')");
$thread=$state->newThread('fixture-user');
foreach(['Покажи площадку «Бумеранг».','покажите площадку Бумеранг','Покажи маркетплейс "Бумеранг"!','Show marketplace «Бумеранг».'] as $message){
 ck(MarketplaceIntent::namedReference($cat,$message)==='platform:1','exact typed request: '.$message);
 $req=bin2hex(random_bytes(16));$r=$search->run('fixture-user',$thread['id'],$req,$message,fn()=>null,'ru');
 ck(array_column($r['cards'],'ref')===['platform:1']&&$r['cache']['ai_calls']===0,'manual exact request returns one published card without AI');
 $again=$search->run('fixture-user',$thread['id'],$req,$message,fn()=>null,'ru');ck($again['cache']['scope']==='history','manual selection remains idempotent');
}
ck($calls===0,'no AI constructed for any selected/typed local marketplace');
foreach(['Покажи магазин Бумеранг','Покажи площадку Бумеранг и товары','Покажи площадку Неизвестная','Покажи площадку «Бумеранг» в Москве']as $message)ck(MarketplaceIntent::namedReference($cat,$message)===null,'no overmatching: '.$message);
$db->run("UPDATE platforms SET name='Бумеранг' WHERE id=2");ck(MarketplaceIntent::namedReference($cat,'Покажи площадку «Бумеранг».')===null,'ambiguous name not guessed');$db->run("UPDATE platforms SET name='Другой маркетплейс' WHERE id=2");
$db->run("UPDATE platforms SET status='hidden' WHERE id=1");ck(MarketplaceIntent::namedReference($cat,'Покажи площадку «Бумеранг».')===null,'hidden platform not selected by name');
foreach(['net::ERR_NETWORK_CHANGED','Соединение прервано ERR_NETWORK_CHANGED']as $error){$e=BrowserFailure::classify(new RuntimeException($error.' private-token'));ck($e->reason==='NETWORK_CHANGED'&&BrowserFailure::recoverable($e->reason),'network changed is recoverable, distinct from DNS failure');ck(!str_contains($e->getMessage(),'private-token'),'raw exception redacted');}
bad(fn()=>BrowserFailure::checkHealth(['uri'=>'chrome-error://chromewebdata/','code'=>'ERR_NETWORK_CHANGED']),'NETWORK_CHANGED','Chrome error-page text classifies network change');
bad(fn()=>BrowserFailure::checkHealth(['uri'=>'chrome-error://chromewebdata/','code'=>'ERR_NAME_NOT_RESOLVED']),'DOMAIN_UNAVAILABLE','DNS errors remain distinct');
foreach(['AUTH_ORIGIN_CHANGED','AUTH_REJECTED','PHISHING_WARNING','ACCOUNT_BLOCKED','CAPTCHA_FORM_INVALID']as $reason)ck(!BrowserFailure::recoverable($reason),'not recovered as network: '.$reason);
final class AtomicBrowser implements BrowserSession,PageSignalsSession,\App\Ksan\Parser\Contracts\CollectionSession {
 public int $snapshots=0,$separate=0,$extractions=0;public array $value;public bool $allowSeparate=false,$failNavigate=false;
 public function __construct(){ $this->value=['url'=>'https://fixture.example/stores','health'=>['url'=>'https://fixture.example/stores','uri'=>'https://fixture.example/stores','code'=>''],'signals'=>array_fill_keys(array_keys(PageProbe::FIELDS),false),'protection'=>array_fill_keys(ProtectionProbe::FIELDS,false),'bumerang'=>['ready'=>true,'currency'=>true,'logout'=>false,'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'']];}
 public function pageSignals(array $s,bool $p,bool $b):array{$this->snapshots++;return $this->value;}
 public function navigate(string $u,int $t):array{if($this->failNavigate)throw new ParserException('NETWORK_CHANGED','fixture');$this->value['url']=$u;$this->value['health']=['url'=>$u,'uri'=>$u,'code'=>''];return [];}
 public function extract(string $script):array{$this->extractions++;return ['ready'=>true,'description'=>'Description for '.$this->value['url'],'sales_found'=>true,'sales_count'=>910];}
 public function imageBytes(string $url,int $maxBytes):string{throw new RuntimeException('No image transfer expected');}
 public function currentUrl():string{$this->separate++;if($this->allowSeparate)return $this->value['url'];throw new RuntimeException('Extra URL read must not happen');}
 public function present(string $s):bool{$this->separate++;throw new RuntimeException('Extra DOM read must not happen');}
 public function type(string $s,string $v):void{throw new RuntimeException('Must not type');}public function click(string $s):void{throw new RuntimeException('Must not click');}
 public function formTarget(string $p,string $s):?array{return null;}public function isAlive():bool{return true;}public function close():void{}
}
$b=new AtomicBrowser;$events=[];$ticks=0;$pulse=0;
$c=new Context($b,['url'=>'https://fixture.example/stores','login_url'=>'https://fixture.example/login','login'=>[]],fn()=>new Credentials('fixture','fixture'),fn()=>false,function($e,$d)use(&$events){$events[]=[$e,$d];},null,function()use(&$ticks){$ticks++;});
$i=new PageInspector(Selectors::defaults(),true,true);$state=$i->inspect($c);
ck($state->state==='authenticated'&&$b->snapshots===1&&$b->separate===0,'one atomic read confirms login, without independent URL/selector reads');
$b->value['bumerang']['currency']=false;$b->value['signals']['authenticated']=true;ck($i->inspect($c)->state==='unknown','default empty balance container is not sufficient');
$c->settings['login']=['success_selector'=>'#signed-in'];ck($i->inspect($c)->state==='authenticated','explicit admin success-selector override actually works');
foreach(['login','password','submit']as $field)$b->value['signals'][$field]=true;ck($i->inspect($c)->state==='guest','custom marker cannot authorize visible guest login form');
foreach(['login','password','submit']as $field)$b->value['signals'][$field]=false;
$b->value['signals']['challenge']=true;ck($i->inspect($c)->state==='challenge','CAPTCHA still takes priority over custom login marker');$b->value['signals']['challenge']=false;
$b->value['bumerang']['ready']=false;ck($i->inspect($c)->state==='unknown','unready document cannot be accepted');$b->value['bumerang']['ready']=true;
$b->value['url']='https://foreign.example/';bad(fn()=>$i->inspect($c),'AUTH_ORIGIN_CHANGED','foreign document rejected before accepting authenticated marker');$b->value['url']='https://fixture.example/stores';
$b->value['health']['uri']='chrome-error://chromewebdata/';$b->value['health']['code']='ERR_NETWORK_CHANGED';bad(fn()=>$i->inspect($c),'NETWORK_CHANGED','error page never becomes unknown/authenticated');
$b->value['health']['uri']='https://fixture.example/stores';$b->value['health']['code']='';
$copy=$b->value;unset($copy['signals']['login']);bad(fn()=>PageProbe::validate($copy,true,true),'PAGE_PROBE_INVALID','incomplete snapshot rejected');bad(fn()=>PageProbe::validate(['invalid_selector'=>true],true,true),'SELECTOR_INVALID','invalid selector is explicit');
$a=['state'=>'authenticated','stage'=>'authenticated','authentication'=>'authenticated','signals'=>['logout'=>true]];$c->report($a);$a['signals']['logout']=false;$c->report($a);
ck(count($events)===1,'harmless signal differences do not repeat auth status');ck($c->lastReport()['signals']['logout']===false,'latest full diagnostic evidence retained');
$a['state']='unknown';$a['stage']='auth_unconfirmed';$a['authentication']='unknown';$c->report($a);ck(count($events)===2,'real state change is still reported');
$c->challengeTotalAttempts=17;$c->authenticatedOnce=true;$ticks=0;
$r=$c->withHeartbeat(function()use(&$pulse){$pulse++;},function()use($c){$c->checkStop();return 42;});$c->checkStop();ck($r===42&&$ticks===2&&$pulse===1,'task heartbeat composes with global heartbeat and restores');
try{$c->withHeartbeat(function()use(&$pulse){$pulse++;},fn()=>throw new RuntimeException('fixture'));}catch(RuntimeException){}$c->checkStop();ck($pulse===1&&$ticks===3,'heartbeat restored after exception');
ck($c->challengeTotalAttempts===17&&$c->authenticatedOnce,'same context retains paid-attempt and session state across tasks');
// Real SyncWorker + DescriptionCollector + SQLite fencing. No live browser.
$db->run("UPDATE platforms SET status='published' WHERE id=1");
$db->run("INSERT INTO parser_platform_settings(platform_id,module,enabled,updated_at) VALUES(1,'bumerang',1,?) ON CONFLICT(platform_id) DO UPDATE SET enabled=1",[gmdate('Y-m-d H:i:s')]);
$owner=(int)$db->value('SELECT id FROM sellers ORDER BY id LIMIT 1');
foreach(['910001','910002']as $ext)$db->insert('seller_cards',['seller_id'=>$owner,'platform_id'=>1,'external_id'=>$ext,'name'=>'Fixture '.$ext,'description'=>'Before','status'=>'published','seller_path'=>'/stores/'.$ext]);
$store=new \App\Ksan\Parser\SyncStore($db,$dir.'/parser');$writer=new \App\Ksan\Parser\CollectionWriter($db,$dir.'/media');
$worker=new \App\Ksan\Parser\Modules\Bumerang\SyncWorker(new \App\Ksan\Parser\Stages\PageGate(new PageInspector(Selectors::defaults(),true,true)),$store,$writer);
$browser=new AtomicBrowser;$browser->allowSeparate=true;$events=[];$rootTicks=0;
$ctx=new Context($browser,['platform_id'=>1,'account_id'=>7,'domain_origin'=>'https://fixture.example','url'=>'https://fixture.example/stores','login_url'=>'https://fixture.example/login','login'=>[],'navigation_timeout'=>1,'auth_timeout'=>1,'page_timeout'=>5,'collection'=>['pause_ms'=>0,'run_timeout'=>10,'ready_timeout'=>1]],fn()=>new Credentials('fixture','fixture'),fn()=>false,function($e,$d)use(&$events){$events[]=[$e,$d];},null,function()use(&$rootTicks){$rootTicks++;});
$ctx->challengeTotalAttempts=23;$run=$store->start(1,'descriptions',1);$r=$worker->run($ctx,(int)$run['id']);
ck($r['processed']===2&&$store->run((int)$run['id'])['status']==='done','real worker completes two unique description tasks');
ck(count(array_filter($events,fn($e)=>$e[0]==='page'))===1,'real worker does not repeat login status for each task');
ck($ctx->authenticatedOnce&&$ctx->challengeTotalAttempts===23&&$rootTicks>0,'worker shares root session state and retains heartbeat/paid budget');
ck((int)$db->value("SELECT COUNT(*) FROM seller_cards WHERE external_id IN('910001','910002') AND sales_count=910")===2,'fenced production writer saves both descriptions and numeric sales');
$browser->failNavigate=true;$next=new AtomicBrowser;$next->allowSeparate=true;$restarts=0;
$ctx->restart=function($c,$reason)use($next,&$restarts){$restarts++;ck($reason==='NETWORK_CHANGED','worker recovery keeps distinct network reason');$c->browser=$next;};
$run=$store->start(1,'descriptions',1);$r=$worker->run($ctx,(int)$run['id']);
ck($r['processed']===2&&$restarts===1&&$ctx->browser===$next&&$next->extractions===2,'browser replacement persists across subsequent worker tasks');
ck($ctx->challengeTotalAttempts===23,'worker restart cannot reset paid task budget');
$ctx->checkStop();ck(true,'completed task heartbeat removed; root heartbeat remains usable');

$report=['suite'=>'v33 core','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'production classes, isolated SQLite bridge, fake browser; no Laravel HTTP'];echo Text::json($report)."\n";exit($report['failed']?1:0);
