<?php
declare(strict_types=1);
require __DIR__.'/v36_fixture.php';
use App\Ksan\{Text,Db};use App\Ksan\Parser\{Context,Credentials,ParserException,SyncStore,CollectionWriter,CollectionConfig};use App\Ksan\Parser\Contracts\{BrowserSession,CollectionSession,BumerangSignalsSession,ProtectionSignalsSession};use App\Ksan\Parser\Browser\ProtectionProbe;use App\Ksan\Parser\Modules\Bumerang\{SyncWorker,Selectors};use App\Ksan\Parser\Stages\{PageGate,PageInspector};
$checks=[];function ck36w(bool $v,string $s):void{global $checks;$checks[]=['name'=>$s,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $s\n");}
final class ProductBrowser36 implements BrowserSession,CollectionSession,BumerangSignalsSession,ProtectionSignalsSession{
 public string $url='https://fixture.example/';public array $visits=[],$images=[];public bool $crashOnce=false,$brokenStock=false;public int $clicks=0;
 public function navigate(string $url,int $timeout):array{$this->url=$url;$this->visits[]=$url;return [];}
 public function currentUrl():string{return $this->url;}public function bumerangSignals():array{return ['ready'=>true,'currency'=>true,'logout'=>false,'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'fixture'];}
 public function protectionSignals():array{return array_fill_keys(ProtectionProbe::FIELDS,false);}public function present(string $s):bool{return $s===Selectors::defaults()['success_selector'];}public function type(string $s,string $v):void{throw new RuntimeException('Unexpected typing');}public function click(string $s):void{$this->clicks++;throw new RuntimeException('No clicking');}public function formTarget(string $a,string $b):?array{return null;}public function isAlive():bool{return true;}public function close():void{}
 public function imageBytes(string $url,int $maxBytes):string{$this->images[]=$url;return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ9sAAAAASUVORK5CYII=');}
 public function extract(string $js):array{
  if(!preg_match('/const cfg=(.*),target=(.*),kind=("[^"]+");const text=/s',$js,$m))throw new RuntimeException('SCRIPT_CONTRACT');$target=json_decode($m[2],true,512,JSON_THROW_ON_ERROR);$kind=json_decode($m[3],true,512,JSON_THROW_ON_ERROR);
  if($kind==='product_stock'&&$this->crashOnce){$this->crashOnce=false;throw new ParserException('NETWORK_CHANGED','fixture network change');}
  if($kind==='product_stock'&&$this->brokenStock)return ['ready'=>false,'error'=>'PRODUCT_STOCK_STRUCTURE'];
  $d=data36(['kind'=>$kind],$target);
  if($kind==='product_page'){$d['rows'][0]['image_path']='/storage/products/100376/thumbnail.png';$d['last_page']=2;if($target['page']!==1)$d['rows']=[['external_id'=>'100377','image_path'=>'']];$d['empty']=false;}
  if($kind==='product_detail'&&$target['product']==='100377')return ['ready'=>true,'missing'=>true];
  if($kind==='product_detail'){$d['images']=['/storage/products/100376/thumbnail.png','/storage/products/100376/photo2.png','/storage/products/100376/photo2.png'];unset($d['local_images']);}
  return $d;
 }
}
function context36w(ProductBrowser36 $b,int $p,array &$events,?Closure $restart=null):Context{return new Context($b,['platform_id'=>$p,'account_id'=>9,'domain_origin'=>'https://fixture.example','url'=>'https://fixture.example/','login_url'=>'https://fixture.example/login','navigation_timeout'=>1,'auth_timeout'=>1,'page_timeout'=>5,'state_poll_ms'=>1,'collection'=>['pause_ms'=>0,'ready_timeout'=>1,'run_timeout'=>30]],fn()=>new Credentials('fixture','fixture'),fn()=>false,function($n,$d)use(&$events){$events[]=[$n,$d];},restart:$restart);}
extract(fixture36('flow'));$run=(int)$tasks->start($p,'products',5,'376')['id'];$b=new ProductBrowser36;$events=[];$ctx=context36w($b,$p,$events);$ctx->challengeTotalAttempts=17;$pages=new PageGate(new PageInspector(Selectors::defaults(),true,true));$worker=new SyncWorker($pages,$tasks,$writer);$r=$worker->run($ctx,$run);
ck36w($tasks->run($run)['status']==='done'&&$r['processed']===8,'actual collector worker completes store, two category pages, two details, two cities, commit');
ck36w($b->visits===['https://fixture.example/stores/376','https://fixture.example/stores/376?category=2&subcategory=12&page=1','https://fixture.example/stores/376?category=2&subcategory=12&page=2','https://fixture.example/products/100376','https://fixture.example/products/100377','https://fixture.example/products/100376?city=507','https://fixture.example/products/100376?city=196'],'actual navigation preserves category/subcategory on every listing page');
ck36w(count($b->images)===2&&count(array_unique($b->images))===2,'thumbnail plus gallery deduplicated before downloads');
ck36w((int)$db->value('SELECT COUNT(*) FROM photos')===1&&(int)$db->value('SELECT COUNT(*) FROM inventory_image_sources')===2,'identical photo bytes stored once, both source names linked');
$uid=(string)$db->value('SELECT photo_uid FROM photos');ck36w($writer->imageExists($uid),'photo is an actual local media file');ck36w($ctx->challengeTotalAttempts===17&&$b->clicks===0,'collector never clicks controls and preserves CAPTCHA budget');
$run=(int)$tasks->start($p,'products',5,'376')['id'];$old=new ProductBrowser36;$old->crashOnce=true;$new=new ProductBrowser36;$events=[];$restarts=0;$ctx=context36w($old,$p,$events,function(Context $c,string $reason)use($new,&$restarts){ck36w($reason==='NETWORK_CHANGED','city read network failure classified correctly');$restarts++;$c->browser=$new;});$r=$worker->run($ctx,$run);
ck36w($restarts===1&&$ctx->browser===$new&&$tasks->run($run)['status']==='done','network restart continues current city and remaining stages using replacement browser');
ck36w($old->images===[]&&$new->images===[],'repeat scan reuses existing local photos without downloading them');
ck36w($new->visits===['https://fixture.example/products/100376?city=507','https://fixture.example/products/100376?city=196'],'recovery navigates original city URL, then advances');
ck36w((int)$db->value('SELECT MAX(attempts) FROM parser_sync_tasks WHERE run_id=?',[$run])===1,'in-task recovery does not duplicate tasks or increment claim attempts');
$before=$db->all('SELECT * FROM offers');$run=(int)$tasks->start($p,'products',5,'376')['id'];$bad=new ProductBrowser36;$bad->brokenStock=true;$events=[];$worker->run(context36w($bad,$p,$events),$run);
ck36w($tasks->run($run)['status']==='failed'&&$db->value('SELECT status FROM inventory_scans WHERE run_id=?',[$run])==='failed','unrecognized stock page fails full shop snapshot');ck36w($db->all('SELECT * FROM offers')===$before,'selector failure leaves previously committed offers bit-for-bit unchanged');
ck36w($db->all('PRAGMA foreign_key_check')===[],'full collector workflow has clean foreign keys');
$report=['suite'=>'v36 actual collector orchestration with BrowserSession double','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'fixture'=>$dir,'scope'=>'production SyncWorker/ProductCollector/PageGate/CollectionWriter, real local PNG import; fake browser/network, no live site'];echo Text::json($report)."\n";exit($report['failed']?1:0);
