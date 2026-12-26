<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text,Db,MediaJobs,MediaAttachment};
use App\Ksan\Parser\{CollectionWriter,SyncStore,Context,Credentials,ParserException,Vault};
use App\Ksan\Parser\Modules\Bumerang\{Module,Collector,SyncWorker,Selectors};
use App\Ksan\Parser\Contracts\{BrowserSession,CollectionSession,BumerangSignalsSession,ProtectionSignalsSession};
use App\Ksan\Parser\Browser\ProtectionProbe;
use App\Ksan\Parser\Stages\{PageGate,PageInspector};
$checks=[];function ck35w(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v35-flow-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$p=$db->insert('platforms',['code'=>'flow','name'=>'Fixture','status'=>'pending']);$db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'updated_at'=>date('c')]);
$writer=new CollectionWriter($db,$dir.'/media');$store=new SyncStore($db,$dir.'/parser');
$state=test_db($dir.'/state.sqlite');$state->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));$vault=new Vault(fn($s)=>base64_encode($s),fn($s)=>base64_decode($s,true),'fixture-only');
app()->services[SyncStore::class]=$store;app()->services[CollectionWriter::class]=$writer;app()->services[MediaJobs::class]=new MediaJobs($state,new MediaAttachment($db,$writer),$vault,[],fn()=>throw new RuntimeException('No image network allowed'));
final class DistrictBrowser35 implements BrowserSession,CollectionSession,BumerangSignalsSession,ProtectionSignalsSession {
 public string $url='https://fixture.example/my/account';public array $visits=[],$reads=[];public ?string $brokenCity=null;public bool $crashOnce=false,$empty=false;public int $clicks=0;
 public function navigate(string $url,int $timeout):array{$this->url=$url;$this->visits[]=$url;return [];}
 public function currentUrl():string{return $this->url;}
 public function bumerangSignals():array{return ['ready'=>true,'currency'=>true,'logout'=>false,'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'fixture'];}
 public function protectionSignals():array{return array_fill_keys(ProtectionProbe::FIELDS,false);}
 public function present(string $selector):bool{return $selector===Selectors::defaults()['success_selector'];}
 public function type(string $selector,string $value):void{throw new RuntimeException('No typing expected');}
 public function click(string $selector):void{$this->clicks++;throw new RuntimeException('Must not click selectors');}
 public function formTarget(string $password,string $submit):?array{return null;}
 public function isAlive():bool{return true;}public function close():void{}
 public function imageBytes(string $url,int $maxBytes):string{throw new RuntimeException('No images expected');}
 public function extract(string $js):array{
  $this->reads[]=$this->url;parse_str((string)parse_url($this->url,PHP_URL_QUERY),$q);
  if(isset($q['city'])){
   if($this->crashOnce){$this->crashOnce=false;throw new ParserException('NETWORK_CHANGED','fixture network interruption');}
   if($q['city']===$this->brokenCity)return ['ready'=>false,'context_ok'=>true];
   return ['ready'=>true,'context_ok'=>true,'rows'=>$this->empty?[]:[['external_id'=>'21983','name'=>'Город '.$q['city']],['external_id'=>'21985','name'=>'За городом '.$q['city']]]];
  }
  return ['ready'=>true,'rows'=>[['external_id'=>'123','name'=>'Первый'],['external_id'=>'456','name'=>'Второй'],['external_id'=>'789','name'=>'Третий']]];
 }
}
function context35w(DistrictBrowser35 $b,int $p,array &$events,?Closure $restart=null):Context{
 return new Context($b,['platform_id'=>$p,'account_id'=>9,'domain_origin'=>'https://fixture.example','url'=>'https://fixture.example/my/account','login_url'=>'https://fixture.example/login','navigation_timeout'=>1,'auth_timeout'=>1,'page_timeout'=>5,'state_poll_ms'=>1,'collection'=>['pause_ms'=>0,'ready_timeout'=>1,'run_timeout'=>15]],fn()=>new Credentials('fixture','fixture'),fn()=>false,function($n,$d)use(&$events){$events[]=[$n,$d];},restart:$restart);
}
// Public legacy command now executes exactly the same campaign/task model as queued buttons.
$b=new DistrictBrowser35;$events=[];$ctx=context35w($b,$p,$events);$ctx->challengeTotalAttempts=19;
$r=(new Module)->run('cities.sync',$ctx);$run=$store->latest($p);$id=(int)$run['id'];
ck35w($r['processed']===4&&$store->counts($id)===['done'=>4]&&$run['status']==='done','direct cities.sync processes city list + all per-city district jobs');
ck35w($b->visits===['https://fixture.example/my/account','https://fixture.example/products?city=123','https://fixture.example/products?city=456','https://fixture.example/products?city=789'],'one city-list visit, then exact per-city target URLs');
ck35w((int)$db->value('SELECT COUNT(*) FROM platform_districts')===6,'district rows saved by real worker/collector/writer');
ck35w($b->clicks===0&&$ctx->challengeTotalAttempts===19,'read-only scan keeps CAPTCHA budget and never clicks select');
$progress=array_values(array_filter($events,fn($e)=>$e[0]==='sync_progress'));
ck35w(array_column(array_column($progress,'1'),'target')===['1','123','456','789'],'progress includes target city IDs');
$done=$db->all('SELECT kind,target,attempts,status FROM parser_sync_tasks WHERE run_id=? ORDER BY id',[$id]);ck35w(!array_filter($done,fn($t)=>$t['attempts']!==1||$t['status']!=='done'),'each district task attempted once in normal scan');
// A queued run and direct command of same mode share tasks, not duplicate loops.
$queued=$store->start($p,'cities',5);$b=new DistrictBrowser35;$events=[];$r=(new Module)->run('cities.sync',context35w($b,$p,$events));
ck35w($store->latest($p)['id']===$queued['id']&&$r['processed']===4,'direct command joins already queued same-mode campaign');
ck35w((int)$db->value('SELECT COUNT(*) FROM platform_districts')===6,'repeated sync does not duplicate imported districts');
// One bad district selector is isolated; other cities still finish and campaign is explicitly failed.
$run=$store->start($p,'districts',5);$b=new DistrictBrowser35;$b->brokenCity='456';$events=[];
$r=(new Module)->run('districts.sync',context35w($b,$p,$events));$counts=$store->counts((int)$run['id']);
ck35w($counts===['done'=>2,'failed'=>1]&&$store->run((int)$run['id'])['status']==='failed','missing selector fails only its city, not unrelated tasks');
ck35w($db->value("SELECT error_code FROM parser_sync_tasks WHERE run_id=? AND target='456'",[$run['id']])==='DISTRICT_SELECTOR','missing selector has a specific actionable error');
ck35w((int)$db->value("SELECT COUNT(*) FROM platform_districts d JOIN platform_cities c ON c.id=d.platform_city_id WHERE c.platform_id=? AND c.external_id='456'",[$p])===2,'selector failure preserves saved district rows');
// Network replacement discards old browser and retains task ownership and city URL.
$run=$store->start($p,'districts',5);$old=new DistrictBrowser35;$old->crashOnce=true;$new=new DistrictBrowser35;$restarted=0;$events=[];
$ctx=context35w($old,$p,$events,function(Context $ctx,string $reason)use($new,&$restarted){ck35w($reason==='NETWORK_CHANGED','network failure classified before recovery');$restarted++;$ctx->browser=$new;});
$r=(new Module)->run('districts.sync',$ctx);
ck35w($restarted===1&&$ctx->browser===$new&&$r['processed']===3,'replacement browser shared by remaining district tasks');
ck35w($new->visits===['https://fixture.example/products?city=123','https://fixture.example/products?city=456','https://fixture.example/products?city=789'],'network recovery preserves per-city target and then advances');
ck35w((int)$db->value('SELECT MAX(attempts) FROM parser_sync_tasks WHERE run_id=?',[$run['id']])===1,'in-task browser recovery does not create duplicate task attempts');
// Valid placeholder-only select waits ready_timeout, then succeeds without deleting prior data.
$run=$store->start($p,'districts');$task=$store->claim((int)$run['id']);$b=new DistrictBrowser35;$b->empty=true;$events=[];$ctx=context35w($b,$p,$events);
$before=(int)$db->value('SELECT COUNT(*) FROM platform_districts');$start=microtime(true);
$collector=new Collector(new PageGate(new PageInspector(Selectors::defaults(),true,true)),$writer->fenced(fn(Db $d)=>$store->heartbeat($task,$d)));
$r=$collector->run('districts.sync',$ctx,$task,$store);
ck35w(microtime(true)-$start>=.95&&$r['collection']['seen']===0,'empty but valid select waits for possible delayed options');
ck35w((int)$db->value('SELECT COUNT(*) FROM platform_districts')===$before,'empty scan preserves district history');$store->complete($task,$r);$task['lease']->release();$store->cancel((int)$run['id']);
// A different active mode blocks direct entry before any collection navigation.
$run=$store->start($p,'cities');$b=new DistrictBrowser35;$events=[];
try{(new Module)->run('sellers.sync',context35w($b,$p,$events));ck35w(false,'conflicting direct mode rejected');}catch(ParserException $e){ck35w($e->reason==='SYNC_ACTIVE_MODE'&&$b->visits===[],'conflicting direct mode rejected before navigation');}$store->cancel((int)$run['id']);
ck35w($db->all('PRAGMA foreign_key_check')===[],'workflow foreign-key integrity');
$report=['suite'=>'v35 real orchestration with browser double','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'actual Module/SyncWorker/Collector/PageGate/CollectionWriter with synthetic BrowserSession; no live marketplace'];echo Text::json($report)."\n";exit($report['failed']?1:0);
