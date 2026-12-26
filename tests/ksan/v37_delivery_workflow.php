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
final class DeliveryBrowser37 implements BrowserSession,CollectionSession,BumerangSignalsSession,ProtectionSignalsSession {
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
  $this->reads[]=$this->url;
  if($this->brokenCity)return ['ready'=>false];
  return ['ready'=>true,'rows'=>[['external_id'=>'16','name'=>'Доставка партнерами'],['external_id'=>'8','name'=>'Без типа'],['external_id'=>'10','name'=>'Получение на складе']]];
 }
}
function context35w(DeliveryBrowser37 $b,int $p,array &$events,?Closure $restart=null):Context{
 return new Context($b,['platform_id'=>$p,'account_id'=>9,'domain_origin'=>'https://fixture.example','url'=>'https://fixture.example/my/account','login_url'=>'https://fixture.example/login','navigation_timeout'=>1,'auth_timeout'=>1,'page_timeout'=>5,'state_poll_ms'=>1,'collection'=>['pause_ms'=>0,'ready_timeout'=>1,'run_timeout'=>15]],fn()=>new Credentials('fixture','fixture'),fn()=>false,function($n,$d)use(&$events){$events[]=[$n,$d];},restart:$restart);
}

$b=new DeliveryBrowser37;$events=[];$ctx=context35w($b,$p,$events);$r=(new Module)->run('delivery.sync',$ctx);$run=$store->latest($p);
ck35w($r['processed']===1&&$run['status']==='done','delivery single shared-queue task completes with real Module/worker/collector');
ck35w($b->visits===['https://fixture.example/products'],'source /products visited once');
ck35w((int)$db->value('SELECT COUNT(*) FROM platform_delivery_types')===3,'three delivery types committed');
ck35w($db->value("SELECT fulfillment FROM platform_delivery_types WHERE external_id='8'")===null,'unknown type remains without family');
$ids=$db->all('SELECT id,external_id FROM platform_delivery_types ORDER BY id');$b=new DeliveryBrowser37;$events=[];(new Module)->run('delivery.sync',context35w($b,$p,$events));
ck35w($ids===$db->all('SELECT id,external_id FROM platform_delivery_types ORDER BY id'),'repeat scan preserves external/local ID mapping');
$b=new DeliveryBrowser37;$b->brokenCity='missing';$events=[];(new Module)->run('delivery.sync',context35w($b,$p,$events));
ck35w($store->latest($p)['status']==='failed'&&(int)$db->value('SELECT COUNT(*) FROM platform_delivery_types')===3,'missing selector fails without deleting known delivery types');
$full=$store->start($p,'full',5);$kinds=array_column($db->all('SELECT kind FROM parser_sync_tasks WHERE run_id=?',[$full['id']]),'kind');
ck35w(in_array('delivery',$kinds,true),'full scan seeds mandatory delivery stage');$store->cancel((int)$full['id']);
ck35w($db->all('PRAGMA foreign_key_check')===[],'FK integrity');
$report=['suite'=>'v37 source delivery full workflow','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'real orchestration and SQLite with browser double; no live source'];echo Text::json($report)."\n";exit($report['failed']?1:0);
