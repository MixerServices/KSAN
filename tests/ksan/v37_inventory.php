<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Db,Text,Catalog,Plan,Indexer};
use App\Ksan\Parser\{SyncStore,InventoryValues,ParserException,CollectionWriter};
$checks=[];function ck36(bool $v,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $name\n");}
function bad36(callable $fn,string $reason):void{try{$fn();ck36(false,'reject '.$reason);}catch(ParserException $e){ck36($e->reason===$reason,'reject '.$reason.' got '.$e->reason);}}
$dir=sys_get_temp_dir().'/ksan-v36-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents(dirname(__DIR__,2).'/database/ksan/catalog.sql'));Schema::upgrade($db);
ck36((int)$db->value('SELECT schema_version FROM meta')===14,'schema14');
$rev=$db->value('SELECT revision FROM meta');Schema::upgrade($db);ck36($db->value('SELECT revision FROM meta')===$rev,'migration idempotent');
$p=$db->insert('platforms',['code'=>'sample','name'=>'Тестовая площадка','status'=>'published']);$db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'updated_at'=>date('c')]);
$s=$db->insert('sellers',['canonical_name'=>'Магазин Арахис','status'=>'published']);$card=$db->insert('seller_cards',['seller_id'=>$s,'platform_id'=>$p,'external_id'=>'376','name'=>'Магазин Арахис','seller_path'=>'/stores/376','status'=>'published']);
$db->insert('platform_categories',['platform_id'=>$p,'external_id'=>'category:2/subcategory:12','external_category_id'=>'2','external_subcategory_id'=>'12','name'=>'Орехи']);
$writer=new CollectionWriter($db,$dir.'/media');$writer->cities($p,[['external_id'=>'507','name'=>'Москва'],['external_id'=>'196','name'=>'Санкт-Петербург']]);$writer->districts($p,'507',[['external_id'=>'12907','name'=>'ст.м. Медведково'],['external_id'=>'8459','name'=>'ст.м. Котельники']]);
$writer->delivery($p,[['external_id'=>'16','name'=>'Доставка партнерами'],['external_id'=>'8','name'=>'Без типа'],['external_id'=>'10','name'=>'Получение на складе']]);
$tasks=new SyncStore($db,$dir.'/parser');
$stock=[['city_name'=>'Москва','district_name'=>'ст.м. Медведково','note'=>'вход со двора','package'=>'2 шт','fulfillment'=>'Доставка партнерами','price'=>'68990 ₽'],['city_name'=>'Москва','district_name'=>'ст.м. Котельники','note'=>'','package'=>'1 уп','fulfillment'=>'Получение на складе','price'=>'129990 ₽']];
function cycle36(SyncStore $tasks,int $p, array $stock,?callable $observer=null,bool $missing=false):int{
 $run=$tasks->start($p,'products',5,'376');$id=(int)$run['id'];$n=0;
 while(($t=$tasks->claim($id))!==null){if(++$n>100)throw new RuntimeException('LOOP');$target=$tasks->inventory()->target($t);
 $data=match($t['kind']){
 'product_store'=>$missing?['ready'=>true,'missing'=>true]:['ready'=>true,'categories'=>[['category_id'=>'2','subcategory_id'=>'12'],['category_id'=>'2','subcategory_id'=>'12']]],
 'product_page'=>['ready'=>true,'rows'=>[['external_id'=>'101020228394','image_path'=>'/storage/products/101020228394/hash.png']],'last_page'=>1],
 'product_detail'=>['ready'=>true,'name'=>'Арахис обжаренный','description'=>"Описание\nhttps://external.example/","cities"=>['507','196'],'images'=>[],'local_images'=>[]],
 'product_stock'=>$target['city']==='507'?['ready'=>true,'rows'=>$stock,'empty'=>!$stock]:['ready'=>true,'rows'=>[],'empty'=>true],
 'product_commit'=>[],default=>throw new RuntimeException($t['kind'])};
 if($observer)$observer($t,$data,'before');$tasks->complete($t,['product_data'=>$data]);if($observer)$observer($t,$data,'after');$t['lease']->release();
 }$tasks->settle($id);ck36($tasks->run($id)['status']==='done','complete store run '.$id);return $id;
}
$r=cycle36($tasks,$p,$stock,function($t,$data,$phase)use($db){if($phase==='before'&&$t['kind']==='product_commit')ck36((int)$db->value('SELECT COUNT(*) FROM offers')===0,'no positions before atomic commit');});
ck36((int)$db->value('SELECT COUNT(*) FROM inventory_pages')===1,'duplicate category links deduplicated');
ck36((int)$db->value('SELECT COUNT(*) FROM platform_products')===1,'source product attached immediately');
ck36((int)$db->value('SELECT COUNT(*) FROM offers')===2,'two positions saved');
ck36($db->all('SELECT price_minor,unit,stock_quantity FROM offers ORDER BY id')===[['price_minor'=>6899000,'unit'=>'шт','stock_quantity'=>null],['price_minor'=>12999000,'unit'=>'уп','stock_quantity'=>null]],'integer minor prices, package units, no invented stock');
ck36($db->value('SELECT offer_path FROM offers WHERE unit=?',['уп'])==='/products/101020228394?city=507&region=8459','district source IDs in URL');
ck36($db->value('SELECT description FROM products')==="Описание\n[внешняя ссылка скрыта]",'external URL hidden');
ck36((int)$db->value('SELECT COUNT(*) FROM platform_packaging_units WHERE platform_id=?',[$p])===2,'source unit dictionary created');
$ids=$db->all('SELECT id,external_id FROM offers ORDER BY id');$changed=$stock;$changed[0]['price']='70 000,50 ₽';
$r2=cycle36($tasks,$p,[$changed[0]],function($t,$data,$phase)use($db){if($phase==='before'&&$t['kind']==='product_commit')ck36((int)$db->value("SELECT COUNT(*) FROM offers WHERE availability='in_stock'")===2,'old snapshot intact while collecting');});
ck36($ids===$db->all('SELECT id,external_id FROM offers ORDER BY id'),'IDs preserved on update and disappearance');
ck36((int)$db->value('SELECT price_minor FROM offers WHERE unit=?',['шт'])===7000050,'price updated exactly');
ck36($db->value('SELECT availability FROM offers WHERE unit=?',['уп'])==='out_of_stock','missing position hidden not deleted');
cycle36($tasks,$p,$stock);ck36((int)$db->value("SELECT COUNT(*) FROM offers WHERE availability='in_stock'")===2,'position reappears under same ID');
ck36((int)$db->value('SELECT COUNT(*) FROM inventory_history')===6,'history includes present and absent positions');
cycle36($tasks,$p,[],missing:true);ck36((int)$db->value("SELECT COUNT(*) FROM offers WHERE availability='out_of_stock'")===2,'verified missing store hides inventory only');ck36($db->value('SELECT status FROM seller_cards')==='published','store link remains published');
cycle36($tasks,$p,$stock);ck36($ids===$db->all('SELECT id,external_id FROM offers ORDER BY id'),'store reappears no duplicate offers');
$cfg=require dirname(__DIR__,2).'/config/ksan.php';$cat=new Catalog($db,$cfg);
(new Indexer($db))->refresh(true);
$base=array_replace(Plan::defaults(),['terms'=>['арахис'],'city'=>'москва']);
$resolved=$cat->resolve($base);$found=$cat->search($resolved);
ck36(count($found['cards'])===2,'source-only geography returns both package positions');
ck36($resolved['city_id']<0&&count($resolved['_inventory_city_ids'])===1,'source geography never overwrites canonical maps');
$district=$cat->search($cat->resolve(array_replace($base,['district'=>'котельники'])));
ck36(count($district['cards'])===1&&$district['cards'][0]['unit']==='уп','district narrowing uses source city and region');
$package=$cat->search($cat->resolve(array_replace($base,['pack_quantity'=>2,'unit'=>'шт'])));
ck36(count($package['cards'])===1&&$package['cards'][0]['price_minor']===6899000,'package size filter before limit');
$note=$cat->search($cat->resolve(array_replace($base,['terms'=>['арахис вход двор']])));
ck36(count($note['cards'])===1&&$note['cards'][0]['inventory']['note']==='вход со двора','location note retrieved and supplied to Vexa');
$dict=$cat->dictionary('арахис в Котельниках 1 уп');[$local,$sure]=\App\Ksan\OfflinePlanner::plan('арахис в Котельниках 1 уп',$dict);
$localResult=$cat->search($cat->resolve($local));
ck36($local['pack_quantity']===1.0&&$local['quantity']===null&&$local['unit']==='уп','local planner distinguishes package from stock');
ck36(count($localResult['cards'])===1&&$localResult['cards'][0]['inventory']['district']==='ст.м. Котельники','inflected district search infers its unique source city');
ck36($cat->seller($s)['inventory_status']==='available','direct seller shows known stock status');
$endpoint=$db->insert('platform_endpoints',['platform_id'=>$p,'label'=>'Зеркало 1','url'=>'https://fixture.example','status'=>'published','visibility'=>'public','availability_status'=>'available','show_platform'=>1,'build_offer'=>1,'build_seller'=>1,'check_enabled'=>0]);
// Domain health may enforce explicit published health; use existing endpoint rules below.
$offer=(int)$db->value("SELECT id FROM offers WHERE unit='уп'");
ck36($cat->redirect('i:'.$offer.':'.$endpoint)==='https://fixture.example/products/101020228394?city=507','city-only redirect has no district filter');
ck36($cat->redirect('o:'.$offer.':'.$endpoint)==='https://fixture.example/products/101020228394?city=507&region=8459','district redirect retains exact region');
ck36(\App\Ksan\LinkAnalytics::owner('i:'.$offer.':'.$endpoint)===['endpoint',$endpoint],'city redirect analytics owner validated');
cycle36($tasks,$p,[]);
ck36((int)$db->value('SELECT COUNT(*) FROM visible_offers')===0,'all unavailable positions disappear at public view boundary');
ck36($cat->search($cat->resolve($base))['cards']===[],'unavailable product search empty');
ck36($cat->seller($s)['inventory_status']==='empty'&&$cat->redirect('s:'.$card.':'.$endpoint)!==null,'empty store remains addressable with clear no-stock state');
ck36($cat->redirect('o:'.$offer.':'.$endpoint)===null&&$cat->redirect('i:'.$offer.':'.$endpoint)===null,'stale product links unavailable after snapshot');
cycle36($tasks,$p,$stock);
foreach(['0,5 кг'=>['quantity'=>'0.5','symbol'=>'кг','weight_grams'=>500.0],'2 ШТ'=>['quantity'=>'2','symbol'=>'шт','weight_grams'=>null],'1 упаковка'=>['quantity'=>'1','symbol'=>'уп','weight_grams'=>null],'0.25 л'=>['quantity'=>'0.25','symbol'=>'л','weight_grams'=>null]]as $text=>$want){$got=InventoryValues::package($text);ck36(array_intersect_key($got,$want)===$want,'parse package '.$text);}
bad36(fn()=>InventoryValues::package('по договоренности'),'PRODUCT_PACKAGE');bad36(fn()=>InventoryValues::price('от 99 ₽'),'PRODUCT_PRICE');bad36(fn()=>InventoryValues::price('99 USD'),'PRODUCT_PRICE');
ck36(InventoryValues::price("129\u{202f}990,99 ₽")['minor']===12999099,'narrow nonbreaking space price');
ck36($db->all('PRAGMA foreign_key_check')===[],'foreign keys clean');
$failed=count(array_filter($checks,fn($c)=>!$c['passed']));echo json_encode(['checks'=>count($checks),'failed'=>$failed,'results'=>$checks,'dir'=>$dir],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
