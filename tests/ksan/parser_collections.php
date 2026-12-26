<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text,Media,Catalog};
use App\Ksan\Parser\{CollectionWriter,CollectionConfig,Context,Credentials,ParserException};
use App\Ksan\Parser\Modules\Bumerang\{Collector,Selectors};
use App\Ksan\Parser\Contracts\{BrowserSession,CollectionSession,ProtectionSignalsSession};
use App\Ksan\Parser\Stages\{PageGate,PageInspector};
use App\Ksan\Parser\Browser\ProtectionProbe;
$checks=0;$failures=[];function check16(bool $value,string $name):void{global $checks,$failures;$checks++;if(!$value){$failures[]=$name;echo "FAIL $name\n";}}
function reject16(callable $f,string $code,string $name):void{try{$f();check16(false,$name);}catch(ParserException $e){check16($e->reason===$code,$name.' '.$e->reason);}}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v16-collections-'.bin2hex(random_bytes(8));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$p=$db->insert('platforms',['code'=>'one','name'=>'Первый','status'=>'published']);$q=$db->insert('platforms',['code'=>'two','name'=>'Второй','status'=>'published']);
$writer=new CollectionWriter($db,$dir.'/media');$cityRows=[['external_id'=>'234','name'=>'Грозный'],['external_id'=>'456','name'=>'Алтын'],['external_id'=>'2242','name'=>'Верия'],['external_id'=>'12345','name'=>'Тюмень']];
$r=$writer->cities($p,$cityRows);check16($r['seen']===4&&$r['changed']===4,'all arbitrary city options inserted');check16($writer->cities($p,$cityRows)['changed']===0,'city rerun idempotent');$writer->cities($q,$cityRows);check16((int)$db->value('SELECT count(*) FROM platform_cities')===8,'external city ID scoped to marketplace');
$db->insert('countries',['code'=>'RU','name'=>'Россия']);$canonical=$db->insert('cities',['name'=>'Тюмень','country_code'=>'RU']);$db->run("UPDATE platform_cities SET city_id=?,confirmed=1 WHERE platform_id=? AND external_id='12345'",[$canonical,$p]);$cityRows[3]['name']='Тюмень новая подпись';$writer->cities($p,$cityRows);$saved=$db->one("SELECT * FROM platform_cities WHERE platform_id=? AND external_id='12345'",[$p]);check16($saved['city_id']===$canonical&&$saved['confirmed']===1,'city operator mapping preserved');
$db->run("UPDATE platform_cities SET is_edit_locked=1 WHERE platform_id=? AND external_id='234'",[$p]);$cityRows[0]['name']='Не менять';check16($writer->cities($p,$cityRows)['locked']===1,'city edit lock respected');
$before=$db->value('SELECT count(*) FROM platform_cities');reject16(fn()=>$writer->cities($p,[['external_id'=>'new','name'=>'Первое'],['external_id'=>'new','name'=>'Второе']]),'CITY_CONFLICT','ambiguous city rolls back page');check16($db->value('SELECT count(*) FROM platform_cities')===$before,'no partial city transaction');
$cats=[['category_id'=>'1','category_name'=>'Бытовая техника','subcategory_id'=>'2','name'=>'Холодильники'],['category_id'=>'8','category_name'=>'Бытовая техника','subcategory_id'=>'5','name'=>'Стиралки'],['category_id'=>'71','category_name'=>'Медицина','subcategory_id'=>'7','name'=>'Первая помощь'],['category_id'=>'13','category_name'=>'Юриспруденция','subcategory_id'=>'154','name'=>'Отчеты']];
$r=$writer->categories($p,$cats);check16($r['changed']===8,'actual category pairs retained even under same title');check16($writer->categories($p,$cats)['changed']===0,'category rerun idempotent');$writer->categories($q,$cats);check16((int)$db->value('SELECT count(*) FROM platform_categories')===16,'category scope per marketplace');
$child=$db->one("SELECT * FROM platform_categories WHERE platform_id=? AND external_category_id='8' AND external_subcategory_id='5'",[$p]);$parent=$db->one('SELECT * FROM platform_categories WHERE id=?',[$child['parent_id']]);check16($parent['external_category_id']==='8'&&$parent['parent_id']===null,'child belongs to its URL parent');
$dup=$cats[0];$dup['category_id']='8';$writer->categories($p,[$dup]);check16((int)$db->value("SELECT count(*) FROM platform_categories WHERE platform_id=? AND external_subcategory_id='2'",[$p])===2,'subcategory IDs may repeat across parents');
$before=$db->value('SELECT count(*) FROM platform_categories');$bad=$cats[0];$bad['category_name']='Другой заголовок';reject16(fn()=>$writer->categories($p,[$cats[0],$bad]),'CATEGORY_CONFLICT','conflicting same category name rejects page');check16($db->value('SELECT count(*) FROM platform_categories')===$before,'category transaction rollback');
$db->run('UPDATE platform_categories SET is_edit_locked=1 WHERE id=?',[$parent['id']]);$changedChild=$cats[1];$changedChild['name']='Не менять дочернюю';$writer->categories($p,[$changedChild]);check16($db->value('SELECT name FROM platform_categories WHERE id=?',[$child['id']])==='Стиралки','locked parent protects descendant import');
$logo=file_get_contents(resource_path('ksan/demo-media/demo-seller-1.png'));$other=file_get_contents(resource_path('ksan/demo-media/demo-seller-2.png'));
$row=['external_id'=>'52','name'=>'жесть | 2017','seller_path'=>'/stores/52'];$r=$writer->seller($p,$row,$logo);check16($r['created']===1,'seller created from external ID');$card=$db->one('SELECT * FROM seller_cards WHERE platform_id=? AND external_id=?',[$p,'52']);check16($card['status']==='pending'&&$card['creation_source']==='system','new card pending and automatic');$seller=$db->one('SELECT * FROM sellers WHERE id=?',[$card['seller_id']]);check16($seller['status']==='pending'&&$seller['creation_source']==='system','new canonical seller pending automatic');check16($card['sales_count']===null,'list does not invent sales');
$photo=$db->one('SELECT * FROM photos WHERE card_id=?',[$card['id']]);check16((new Media($db,$dir.'/media'))->file($photo['photo_uid'])!==null,'logo saved as verified local media');check16($writer->seller($p,$row,$logo)['changed']===0,'unchanged logo not duplicated');
$db->run("UPDATE seller_cards SET status='published',name='Имя оператора',description='Описание',sales_count=211 WHERE id=?",[$card['id']]);$row['name']='Имя с листинга';$r=$writer->seller($p,$row,$other);$again=$db->one('SELECT * FROM seller_cards WHERE id=?',[$card['id']]);check16($r['changed']===1&&$again['name']==='Имя с листинга'&&$again['description']==='Описание'&&$again['status']==='published'&&$again['sales_count']===211,'v34: existing unlocked card refreshes source name and logo; moderation, description and sales unchanged');
check16($db->value('SELECT photo_uid FROM photos WHERE card_id=?',[$card['id']])!==$photo['photo_uid'],'changed logo replaces primary image');
$writer->seller($q,$row,null);$writer->sales($q,'52',99,gmdate('Y-m-d H:i:s'));check16($db->value('SELECT sales_count FROM seller_cards WHERE platform_id=?',[$q])===99&&$db->value('SELECT sales_count FROM seller_cards WHERE platform_id=?',[$p])===211,'sales normalized contract scoped to marketplace');
reject16(fn()=>$writer->sales($q,'52',-1,null),'SALES_INVALID','negative sales rejected');$db->run('UPDATE seller_cards SET is_edit_locked=1 WHERE id=?',[$card['id']]);check16($writer->seller($p,$row,$logo)['locked']===1,'locked card leaves existing logo untouched');
reject16(fn()=>CollectionConfig::validate('bumerang',['cities_url'=>'javascript:alert(1)']),'COLLECTION_URL','v29: unsafe editable path rejected');reject16(fn()=>CollectionConfig::validate('topozon',['cities_url'=>'https://fixture.example/']),'COLLECTION_MODULE','unimplemented module cannot reuse Bumerang');check16(CollectionConfig::validate('',[])===[],'module not selected keeps normal platform form usable');
check16(Collector::pageUrl('https://fixture.example/stores?filter=all&page=9',12)==='https://fixture.example/stores?filter=all&page=12','page builder preserves other filters and replaces page');
final class CollectionBrowser16 implements \App\Ksan\Parser\Contracts\BumerangSignalsSession,BrowserSession,CollectionSession,ProtectionSignalsSession,\App\Ksan\Parser\Contracts\ImageRequestSession {
 public string $url='https://fixture.example/stores';public array $visits=[];public bool $repeat=false;public int $images=0;public bool $authenticated=true,$interruptOnce=false,$interruptAlways=false;
 public function navigate(string $u,int $timeout):array{$this->url=$u;$this->visits[]=$u;$this->authenticated=true;return [];}
 public function bumerangSignals(): array {
        return ['ready'=>true,'currency'=>$this->present(\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults()['success_selector']),'logout'=>false,
            'notice'=>false,'captcha_error'=>false,'message'=>'','notice_id'=>'legacy-test'];
    }
    public function currentUrl():string{return $this->url;}
 public function present(string $s):bool{$d=Selectors::defaults();return $this->authenticated?$s===$d['success_selector']:in_array($s,[$d['login_selector'],$d['password_selector'],$d['submit_selector']],true);}
 public function protectionSignals():array{return array_fill_keys(ProtectionProbe::FIELDS,false);}
 public int $logins=0;public function type(string $s,string $v):void{}public function click(string $s):void{$this->logins++;$this->authenticated=true;$this->url='https://fixture.example/home';}
 public function formTarget(string $p,string $s):?array{return ['method'=>'post','url'=>'https://fixture.example/login'];}public function isAlive():bool{return true;}public function close():void{}
 public function extract(string $js):array{if($this->interruptOnce||$this->interruptAlways){$this->authenticated=false;$this->interruptOnce=false;}parse_str((string)parse_url($this->url,PHP_URL_QUERY),$q);$page=$this->repeat?1:(int)($q['page']??1);return ['ready'=>true,'rows'=>[['external_id'=>(string)(1000+$page),'name'=>'Магазин '.$page,'seller_path'=>'/stores/'.(1000+$page),'logo_url'=>'https://fixture.example/storage/stores/one.png']],'last_page'=>12];}
 public int $requests=0;
 public function imageRequest(string $url):array{$this->requests++;return ['url'=>$url,'referer'=>$this->url,'cookies'=>[],'user_agent'=>'collection-fixture','proxy'=>'socks5h://127.0.0.1:9050','allow_direct'=>false];}
 public function imageBytes(string $url,int $maxBytes):string{$this->images++;return file_get_contents(resource_path('ksan/demo-media/demo-seller-1.png'));}
}
function context16(CollectionBrowser16 $b,int $p,array $extra=[]):Context{return new Context($b,['platform_id'=>$p,'url'=>'https://fixture.example/stores','login_url'=>'https://fixture.example/login','navigation_timeout'=>1,'auth_timeout'=>1,'page_timeout'=>5,'state_poll_ms'=>1,'collection'=>array_replace(['sellers_url'=>'/stores','pause_ms'=>0],$extra)],fn()=>new Credentials('unused','unused'),fn()=>false,fn()=>null);}
$browser=new CollectionBrowser16;$collector=new Collector(new PageGate(new PageInspector(Selectors::defaults(),true)),$writer);$result=$collector->run('sellers.sync',context16($browser,$p));check16($result['collection']['pages']===12&&$result['collection']['created']===12,'collector traverses all twelve pages');check16($browser->images===12,'logo reads use session transport');check16(count($browser->visits)===12&&str_ends_with($browser->visits[11],'page=12'),'last relative page number reached');
$browser=new CollectionBrowser16;$browser->repeat=true;reject16(fn()=>$collector->run('sellers.sync',context16($browser,$p)),'COLLECTION_PAGE_REPEAT','repeated page stops loop');
$browser=new CollectionBrowser16;reject16(fn()=>$collector->run('sellers.sync',context16($browser,$p,['max_pages'=>2])),'COLLECTION_PAGE_LIMIT','page ceiling reports incomplete import instead of success');check16(count($browser->visits)===2,'page ceiling enforced before next navigation');
$browser=new CollectionBrowser16;$browser->interruptOnce=true;$r=$collector->run('sellers.sync',context16($browser,$p));check16($r['collection']['pages']===12&&count($browser->visits)===13&&$browser->logins===1,'changed DOM discarded and original page recovered before import');
$browser=new CollectionBrowser16;$browser->interruptAlways=true;reject16(fn()=>$collector->run('sellers.sync',context16($browser,$p)),'COLLECTION_PAGE_CHANGED','repeated mid-read state change stops on recovery bound');check16(count($browser->visits)===4&&$browser->images===0,'intermediate DOM cannot write logos during repeated state changes');
// v27: the real collector queues all pages without doing image network I/O.
$asyncPlatform=$db->insert('platforms',['code'=>'async','name'=>'Отдельная очередь','status'=>'published']);
$state=test_db($dir.'/image-state.sqlite');$state->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$vault=new \App\Ksan\Parser\Vault(fn($v)=>base64_encode($v),fn($v)=>base64_decode($v,true),'fixture-only-not-production');
$network=0;$jobs=new \App\Ksan\MediaJobs($state,new \App\Ksan\MediaAttachment($db,$writer),$vault,[],function(...$args)use(&$network,$logo){$network++;return $logo;});
$browser=new CollectionBrowser16;$base=context16($browser,$asyncPlatform);
$context=new Context($browser,array_replace($base->settings,['media_async'=>true]),fn()=>new Credentials('unused','unused'),fn()=>false,fn()=>null);
$asyncCollector=new Collector(new PageGate(new PageInspector(Selectors::defaults(),true)),$writer,$jobs);
$queued=$asyncCollector->run('sellers.sync',$context)['collection'];
check16($queued['pages']===12&&$queued['images_queued']===12&&$queued['images_saved']===0,'async collector queues all twelve pages distinctly');
check16($browser->images===0&&$browser->requests===12&&$network===0,'async collector only snapshots sessions, no image downloads');
check16((int)$db->value('SELECT COUNT(*) FROM photos f JOIN seller_cards c ON c.id=f.card_id WHERE c.platform_id=?',[$asyncPlatform])===0,'queued does not falsely mean downloaded');
while($jobs->work($asyncPlatform)){}
check16($network===12&&(int)$db->value('SELECT COUNT(*) FROM photos f JOIN seller_cards c ON c.id=f.card_id WHERE c.platform_id=?',[$asyncPlatform])===12,'independent worker binds twelve downloaded originals');
check16((int)$db->value('SELECT COUNT(*) FROM sellers s JOIN seller_cards c ON c.id=s.photo_card_id WHERE c.platform_id=?',[$asyncPlatform])===12,'worker makes collected logos default profile sources');
check16($db->all('PRAGMA foreign_key_check')===[],'all normalized relationships valid');
echo json_encode(['checks'=>$checks,'failed'=>count($failures),'failures'=>$failures,'scope'=>'SQLite, local images and browser double; no live marketplace','fixture'=>$dir],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($failures?1:0);
