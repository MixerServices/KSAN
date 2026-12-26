<?php
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Db};use App\Ksan\Parser\{SyncStore,CollectionWriter};
function fixture36(string $label='extra',int $stores=1):array{
 $root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v36-'.$label.'-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
 $db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
 $p=$db->insert('platforms',['code'=>'fixture','name'=>'Площадка','status'=>'published']);$db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'updated_at'=>date('c')]);$cards=[];
 for($i=0;$i<$stores;$i++){$seller=$db->insert('sellers',['canonical_name'=>'Арахис '.$i,'status'=>'published']);$cards[]=$db->insert('seller_cards',['seller_id'=>$seller,'platform_id'=>$p,'external_id'=>(string)(376+$i),'name'=>'Арахис '.$i,'seller_path'=>'/stores/'.(376+$i),'status'=>'published']);}
 foreach(['12','13']as $sub)$db->insert('platform_categories',['platform_id'=>$p,'external_id'=>'category:2/subcategory:'.$sub,'external_category_id'=>'2','external_subcategory_id'=>$sub,'name'=>'Категория '.$sub]);
 $writer=new CollectionWriter($db,$dir.'/media');$writer->cities($p,[['external_id'=>'507','name'=>'Москва'],['external_id'=>'196','name'=>'Санкт-Петербург']]);$writer->districts($p,'507',[['external_id'=>'12907','name'=>'ст.м. Медведково'],['external_id'=>'8459','name'=>'ст.м. Котельники']]);$writer->districts($p,'196',[['external_id'=>'8459','name'=>'Приморский']]);
 $writer->delivery($p,[['external_id'=>'16','name'=>'Доставка партнерами'],['external_id'=>'8','name'=>'Без типа'],['external_id'=>'10','name'=>'Получение на складе']]);
 return compact('root','dir','db','p','cards','writer')+['tasks'=>new SyncStore($db,$dir.'/parser')];
}
function data36(array $task,array $target,?array $stock=null):array{
 $stock??=[['city_name'=>'Москва','district_name'=>'ст.м. Медведково','note'=>'вход со двора','package'=>'2 шт','fulfillment'=>'Доставка партнерами','price'=>'68990 ₽']];
 $product=(string)(100000+(int)$target['store']);
 return match($task['kind']){
 'product_store'=>['ready'=>true,'categories'=>[['category_id'=>'2','subcategory_id'=>'12']]],
 'product_page'=>['ready'=>true,'rows'=>[['external_id'=>$product,'image_path'=>'']],'last_page'=>1],
 'product_detail'=>['ready'=>true,'name'=>'Арахис обжаренный','description'=>'Описание','cities'=>['507','196'],'images'=>[],'local_images'=>[]],
 'product_stock'=>['ready'=>true,'rows'=>$target['city']==='507'?$stock:[],'empty'=>$target['city']!=='507'||!$stock],
 'product_commit'=>[], default=>throw new RuntimeException($task['kind'])};
}
function drain36(SyncStore $tasks,int $run,?callable $change=null):void{
 $n=0;while($t=$tasks->claim($run)){
  if(++$n>10000)throw new RuntimeException('TEST_LOOP');
  try{$target=$tasks->inventory()->target($t);$data=data36($t,$target);if($change)$data=$change($t,$data,$target);$tasks->complete($t,['product_data'=>$data]);}
  finally{$t['lease']->release();}
 }$tasks->settle($run);
}
