<?php
declare(strict_types=1);
require __DIR__.'/v36_fixture.php';
use App\Ksan\{Schema,Catalog,Plan,Answer,Text};use App\Ksan\Parser\{SyncStore,ParserException,InventoryValues};
$checks=[];function ck36s(bool $v,string $s):void{global $checks;$checks[]=['name'=>$s,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $s\n");}
function raises36s(callable $fn,string $reason):void{try{$fn();ck36s(false,'reject '.$reason);}catch(Throwable $e){ck36s($e instanceof ParserException?$e->reason===$reason:str_contains($e->getMessage(),$reason),'reject '.$reason);}}
extract(fixture36('safety'));
$run=(int)$tasks->start($p,'products',5,'376')['id'];drain36($tasks,$run);$before=$db->all('SELECT * FROM offers');$history=$db->all('SELECT * FROM inventory_history');
// Failure halfway through publish rolls back all source, price, coverage, index and history changes.
$run=(int)$tasks->start($p,'products',5,'376')['id'];$held=null;
while($t=$tasks->claim($run)){if($t['kind']==='product_commit'){$held=$t;break;}$data=data36($t,$tasks->inventory()->target($t));if($t['kind']==='product_stock'&&$data['rows'])$data['rows'][0]['price']='10,01 ₽';$tasks->complete($t,['product_data'=>$data]);$t['lease']->release();}
ck36s($held!==null,'commit appears only after store tasks done');
$db->pdo->exec("CREATE TRIGGER fixture_publish_failure BEFORE INSERT ON inventory_history BEGIN SELECT RAISE(ABORT,'TEST_PUBLISH_FAILURE'); END;");
raises36s(fn()=>$tasks->complete($held,['product_data'=>[]]),'TEST_PUBLISH_FAILURE');
ck36s($db->all('SELECT * FROM offers')===$before&&$db->all('SELECT * FROM inventory_history')===$history,'failed publish rolls back current offers and historical snapshots');
ck36s($db->value('SELECT status FROM parser_sync_tasks WHERE id=?',[$held['id']])==='running'&&$db->value('SELECT status FROM inventory_scans WHERE run_id=?',[$run])==='staging','failed commit is not acknowledged or falsely published');
$db->pdo->exec('DROP TRIGGER fixture_publish_failure');$tasks->complete($held,['product_data'=>[]]);$held['lease']->release();
ck36s((int)$db->value('SELECT price_minor FROM offers')===1001,'same fenced task can complete after transaction rollback');
// Wrong source geography is never guessed, even if the district external ID exists in another city.
$run=(int)$tasks->start($p,'products',5,'376')['id'];$held=null;
while($t=$tasks->claim($run)){$target=$tasks->inventory()->target($t);if($t['kind']==='product_stock'&&$target['city']==='507'){$held=$t;break;}$tasks->complete($t,['product_data'=>data36($t,$target)]);$t['lease']->release();}
$data=data36($held,$tasks->inventory()->target($held));$data['rows'][0]['district_name']='Приморский';raises36s(fn()=>$tasks->complete($held,['product_data'=>$data]),'PRODUCT_DISTRICT_UNKNOWN');
ck36s((int)$db->value('SELECT price_minor FROM offers')===1001,'unknown district cannot replace last known price/stock');
$data['rows'][0]['district_name']='ст.м. Медведково';$data['rows'][0]['city_name']='Санкт-Петербург';raises36s(fn()=>$tasks->complete($held,['product_data'=>$data]),'PRODUCT_CITY_MISMATCH');
raises36s(fn()=>$tasks->complete($held,['product_data'=>['ready'=>true,'rows'=>[],'empty'=>false]]),'PRODUCT_STOCK_STRUCTURE');
$tasks->cancel($run);raises36s(fn()=>$tasks->complete($held,['product_data'=>data36($held,$tasks->inventory()->target($held))]),'CANCELLED');$held['lease']->release();
ck36s((int)$db->value('SELECT COUNT(*) FROM offers')===1&&$db->value('SELECT availability FROM offers')==='in_stock','cancel leaves previous complete snapshot untouched');
// Parent/card/product locks reject promotion, rather than publishing a partially updated shop.
$run=(int)$tasks->start($p,'products',5,'376')['id'];$held=null;
while($t=$tasks->claim($run)){if($t['kind']==='product_commit'){$held=$t;break;}$tasks->complete($t,['product_data'=>data36($t,$tasks->inventory()->target($t))]);$t['lease']->release();}
$db->run('UPDATE products SET is_edit_locked=1');raises36s(fn()=>$tasks->complete($held,['product_data'=>[]]),'PRODUCT_LOCKED');ck36s((int)$db->value('SELECT price_minor FROM offers')===1001,'manual product lock leaves old snapshot');$db->run('UPDATE products SET is_edit_locked=0');$tasks->complete($held,['product_data'=>[]]);$held['lease']->release();
// Existing manual products are never included in the collector's out-of-stock replacement set.
$product=(int)$db->value('SELECT id FROM products');$manual=$db->insert('offers',['card_id'=>$cards[0],'product_id'=>$product,'external_id'=>'manual','title'=>'Ручная позиция','availability'=>'in_stock','status'=>'published']);
$run=(int)$tasks->start($p,'products',5,'376')['id'];drain36($tasks,$run,fn($t,$d)=>$t['kind']==='product_store'?['ready'=>true,'empty'=>true,'categories'=>[]]:$d);
ck36s($db->value('SELECT availability FROM offers WHERE id=?',[$manual])==='in_stock','unseen manual offer remains untouched');
$cat=new Catalog($db,require $root.'/config/ksan.php');ck36s($cat->seller((int)$db->value('SELECT seller_id FROM seller_cards'))['inventory_status']==='available','manual stock prevents false empty-store label');$db->run('DELETE FROM offers WHERE id=?',[$manual]);
$seller=$cat->seller((int)$db->value('SELECT seller_id FROM seller_cards'));ck36s($seller['inventory_status']==='empty','verified full empty store is reported as empty');
ck36s(str_contains(Answer::offline([$seller],Plan::defaults())['paragraphs'][0]['text'],'в наличии нет'),'offline Vexa explicitly says verified empty shop has no stock');
$run=(int)$tasks->start($p,'products',5,'376')['id'];drain36($tasks,$run);$db->run("UPDATE products SET status='pending'");
ck36s($cat->seller((int)$db->value('SELECT seller_id FROM seller_cards'))['inventory_status']==='unknown','pending but stocked product never means empty shop');$db->run("UPDATE products SET status='published'");
// Same product across categories/pages yields one detail, one stock task per city.
$run=(int)$tasks->start($p,'products',5,'376')['id'];
drain36($tasks,$run,function($t,$d,$target){if($t['kind']==='product_store')$d['categories'][]=['category_id'=>'2','subcategory_id'=>'13'];return $d;});
ck36s((int)$db->value("SELECT COUNT(*) FROM parser_sync_tasks WHERE run_id=? AND kind='product_detail'",[$run])===1,'cross-category duplicate product has a single details task');
ck36s((int)$db->value("SELECT COUNT(*) FROM parser_sync_tasks WHERE run_id=? AND kind='product_stock'",[$run])===2,'one stock task per distinct product/city');
ck36s((int)$db->value('SELECT COUNT(*) FROM platform_product_categories')===2,'both source category relationships retained');
// Gallery can exceed five; repeated filenames and repeated media are not duplicated.
$imgs=[];for($i=0;$i<7;$i++){$uid='fixture36-'.$i.'.png';$db->insert('media_assets',['uid'=>$uid,'mime'=>'image/png','bytes'=>1,'width'=>1,'height'=>1,'sha256'=>hash('sha256',$uid),'created_at'=>date('c'),'group_name'=>'products']);$imgs[]=['path'=>'/storage/products/100376/image'.$i.'.png','uid'=>$uid];}$imgs[]=$imgs[0];$imgs[]=['path'=>'/storage/products/100376/alternate.png','uid'=>$imgs[0]['uid']];
$run=(int)$tasks->start($p,'products',5,'376')['id'];drain36($tasks,$run,function($t,$d)use($imgs){if($t['kind']==='product_detail')$d['local_images']=$imgs;return $d;});
ck36s((int)$db->value('SELECT COUNT(*) FROM photos')===7&&count($cat->photos('product',$product))===7,'all seven distinct gallery images retained and rendered');
ck36s((int)$db->value('SELECT COUNT(*) FROM inventory_image_sources')===8,'filenames deduplicated; two keys can map to same local photo');
$db->run('UPDATE photos SET enabled=0 WHERE position=0');$run=(int)$tasks->start($p,'products',5,'376')['id'];drain36($tasks,$run,function($t,$d)use($imgs){if($t['kind']==='product_detail')$d['local_images']=$imgs;return $d;});
ck36s((int)$db->value('SELECT enabled FROM photos WHERE position=0')===0,'rescan does not re-enable manually disabled photo');
$cached=$tasks->inventory()->cachedImage((int)$db->value('SELECT id FROM platform_products'),'/storage/products/100376/image0.png','100376');ck36s(!empty($cached['skip']),'disabled media is not downloaded again to bypass moderation');
// Two shops in one campaign: an invalid one does not prevent committing the good one.
$f=fixture36('isolation',2);$run=(int)$f['tasks']->start($f['p'],'products',5)['id'];$failed=false;
while($t=$f['tasks']->claim($run)){$target=$f['tasks']->inventory()->target($t);try{if($target['store']==='377'&&$t['kind']==='product_store'){$f['tasks']->finish($t,'PRODUCT_SELECTOR');$failed=true;}else $f['tasks']->complete($t,['product_data'=>data36($t,$target)]);}finally{$t['lease']->release();}}
$f['tasks']->settle($run);ck36s($failed&&$f['tasks']->run($run)['status']==='failed','campaign reports partial failure honestly');ck36s($f['db']->value("SELECT status FROM inventory_scans WHERE store_external_id='376'")==='committed'&&$f['db']->value("SELECT status FROM inventory_scans WHERE store_external_id='377'")==='failed','good store commits independently of bad store');
// Stable resource lock survives cancellation/replacement; stale writer is fenced out.
$f=fixture36('cancel');$run=(int)$f['tasks']->start($f['p'],'products',5,'376')['id'];$old=$f['tasks']->claim($run);$f['tasks']->cancel($run);$new=(int)$f['tasks']->start($f['p'],'products',5,'376')['id'];ck36s($f['tasks']->claim($new)===null,'same store cannot be claimed while cancelled old worker still holds OS lock');$old['lease']->release();$newTask=$f['tasks']->claim($new);ck36s($newTask!==null,'new scan starts only after old resource lock released');raises36s(fn()=>$f['tasks']->complete($old,['product_data'=>['ready'=>true,'empty'=>true,'categories'=>[]]]),'CANCELLED');$newTask['lease']->release();$f['tasks']->cancel($new);
ck36s($db->all('PRAGMA foreign_key_check')===[],'safety fixtures retain all FK relationships');
$report=['suite'=>'v36 atomic promotion, moderation, failures, gallery and ownership','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'fixture'=>$dir];echo Text::json($report)."\n";exit($report['failed']?1:0);
