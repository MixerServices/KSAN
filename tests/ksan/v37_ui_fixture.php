<?php
declare(strict_types=1);
ob_start();require __DIR__.'/v37_admin_base_fixture.php';ob_end_clean();
require __DIR__.'/v36_fixture.php';
use App\Ksan\{Catalog,Outbound,Text,Plan,Answer};use App\Ksan\Admin\{Registry,CatalogEditor,RecordPolicy,Accounts};use App\Ksan\Parser\SyncStore;
$out=$html;$admin=$state->one('SELECT * FROM admin_users WHERE is_root=1');$navigation=Registry::forUser($admin);
$f=fixture36('workspace-ui');$db=$f['db'];$tasks=$f['tasks'];$platform=$f['p'];$editor=new CatalogEditor($db,$accounts);app()->services[SyncStore::class]=$tasks;
$db->run('UPDATE platforms SET name=? WHERE id=?',['Бумеранг',$platform]);$db->run('UPDATE sellers SET canonical_name=?',['Ореховая лавка']);$db->run('UPDATE seller_cards SET name=?,description=?',['Ореховая лавка','Орехи, сухофрукты и подарочные наборы.']);
$db->insert('platform_endpoints',['platform_id'=>$platform,'label'=>'Зеркало 1','url'=>'https://fixture.example','status'=>'published','visibility'=>'public','availability_status'=>'available','check_enabled'=>0,'build_offer'=>1,'build_seller'=>1,'show_platform'=>1]);
$run=(int)$tasks->start($platform,'products',5,'376')['id'];drain36($tasks,$run);
$groups=[];$counts=[];
foreach(Registry::tables()as $table=>$spec){
 $spec['count']=(int)$db->value('SELECT COUNT(*) FROM '.$table);$groups[$spec['group']][]=$spec;$counts[]=['table'=>$table,'title'=>$spec['title'],'count'=>$spec['count']];
 $out['list-'.$table]=renderAdmin('records',['page'=>$editor->page($admin,$table),'table'=>$table,'editor'=>$editor]);
 if($record=$db->one('SELECT * FROM '.$table.' LIMIT 1'))$out['record-'.$table]=renderAdmin('edit',['row'=>$record,'columns'=>$editor->columns($table),'spec'=>$spec,'table'=>$table,'key'=>$editor->key($table,$record),'editable'=>!$spec['readonly']]);
 if(RecordPolicy::create($table))$out['create-'.$table]=renderAdmin('edit',['row'=>null,'columns'=>$editor->columns($table),'spec'=>$spec,'table'=>$table,'key'=>null,'editable'=>true]);
}
$out['workspace-map']=renderAdmin('data',compact('groups'));$out['workspace-home']=renderAdmin('home',['counts'=>$counts,'circuits'=>[]]);
$table='platforms';$record=$db->one('SELECT * FROM platforms LIMIT 1');$parserView['collection']=App\Ksan\Parser\CollectionConfig::defaults('bumerang');$parserView['accounts'][0]['id']=1;$out['workspace-platform']=renderAdmin('edit',['row'=>$record,'columns'=>$editor->columns($table),'spec'=>Registry::get($table),'table'=>$table,'key'=>$editor->key($table,$record),'editable'=>true,'parserView'=>$parserView]);
$out['workspace-operations']=renderAdmin('operations',['jobs'=>[
 ['id'=>str_repeat('a',32),'type'=>'rates','status'=>'done','created_at'=>time()-100,'started_at'=>time()-99,'finished_at'=>time()-90,'result'=>'Курсы обновлены. Источник и время доступны в Вексе.','error'=>null],
 ['id'=>str_repeat('b',32),'type'=>'models','status'=>'queued','created_at'=>time(),'started_at'=>null,'finished_at'=>null,'result'=>null,'error'=>null],
 ['id'=>str_repeat('c',32),'type'=>'balances','status'=>'failed','created_at'=>time()-90,'started_at'=>time()-88,'finished_at'=>time()-80,'result'=>null,'error'=>'OPERATION_PROVIDER_FAILED']]]);
$rootAdmin=$admin;$admin['is_root']=0;$admin['permissions_json']='["inventory.view","sellers.view"]';$navigation=Registry::forUser($admin);$out['employee-security']=renderAdmin('security',['enabled'=>false,'setup'=>null,'remaining'=>0,'recovery'=>[]]);$admin=$rootAdmin;$navigation=Registry::forUser($admin);
$cat=new Catalog($db,$cfg);app()->services[App\Ksan\Analytics::class]=new App\Ksan\Analytics($state);app()->services[Outbound::class]=new Outbound($state,$cat);
$p2=$db->insert('platforms',['code'=>'other','name'=>'Спектр','status'=>'published']);$sid=$db->insert('sellers',['canonical_name'=>'Ореховая лавка','status'=>'published']);$db->insert('seller_cards',['seller_id'=>$sid,'platform_id'=>$p2,'external_id'=>'831','name'=>'Ореховая лавка','status'=>'published','seller_path'=>'/stores/831']);$db->insert('platform_endpoints',['platform_id'=>$p2,'label'=>'Зеркало 1','url'=>'https://fixture2.example','status'=>'published','visibility'=>'public','availability_status'=>'available','check_enabled'=>0,'build_seller'=>1,'show_platform'=>1]);
$s1=(int)$db->value('SELECT id FROM sellers ORDER BY id LIMIT 1');foreach([$s1,$sid]as $owner)$db->insert('seller_contacts',['seller_id'=>$owner,'kind'=>'telegram','label'=>'Контакт','value'=>'https://t.me/fixture_store','status'=>'published']);
$cards=[$cat->seller($s1),$cat->seller($sid)];$paired=array_merge(Answer::fallback($cards,Plan::defaults()),['paragraphs'=>[['text'=>'Нашла магазины с одинаковым публичным контактом на двух площадках. Возможно, это один продавец; принадлежность не подтверждена.','refs'=>array_column($cards,'ref')]],'cards'=>$cards,'shop_pairs'=>[['left'=>$cards[0]['ref'],'right'=>$cards[1]['ref'],'confidence'=>0.995]],'notices'=>[]]);
$thread=['id'=>str_repeat('a',32)];$page=['turns'=>[['id'=>37,'message'=>'Покажи Ореховую лавку на разных площадках','result'=>$paired]],'before'=>null];$out['paired-search']=view('ksan::search',compact('thread','page'))->render();
$page=['turns'=>[],'before'=>null];$out['unchanged-home']=view('ksan::search',compact('thread','page'))->render();
echo Text::json($out);
