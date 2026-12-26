<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Ai,Catalog,Demo,FileCache,Indexer,Plan,QueryPlanner,Schema,Search,State,Text};
$checks=0;$failures=[];function v22(bool $ok,string $name):void{global $checks,$failures;$checks++;if(!$ok){$failures[]=$name;echo "FAIL $name\n";}}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v22-search-'.bin2hex(random_bytes(8));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$sd=test_db($dir.'/state.sqlite');$sd->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));$cache=new FileCache($dir.'/cache');$state=new State($sd,$cache);
$cfg=require $root.'/config/ksan.php';$cfg['offline']=true;$cfg['cache_ttl']=0;$cfg['requests_per_minute']=1000;$cfg['cache_wait_seconds']=0;
$db->insert('platforms',['code'=>'mandarin','name'=>'Мандарины РФ','description'=>'Учебная площадка без товаров','status'=>'published']);
$db->insert('platforms',['code'=>'private','name'=>'Скрытая площадка','status'=>'hidden']);
(new Indexer($db))->refresh(true);$cat=new Catalog($db,$cfg,null,$cache);$search=new Search($cat,$state,$cache,$cfg);$thread=$state->newThread('alice');
$queries=['Покажи площадки каталога','еще чтото есть вкаталоге?','покажи все что есть','еще чтото есть вкаталоге?','фывфывфы ывафывфы фывфывыв','покажи весь товар','покажи что нибудь','еще варианты?'];
$expected=[1,0,1,0,0,0,1,0];$trace=[];
foreach($queries as $i=>$q){$r=$search->run('alice',$thread['id'],bin2hex(random_bytes(16)),$q,fn()=>null,'ru');$text=implode(' ',array_column($r['paragraphs'],'text'));$trace[]=[$q,count($r['cards']),$text];v22(count($r['cards'])===$expected[$i],'sequence card count '.$i);v22(!str_contains($text,'Подходящих вариантов пока нет. Уточните'),'no blanket empty-result message '.$i);if($i===4)v22(str_contains($text,'Не поняла'),'gibberish asks for clarification');if($i===5)v22(str_contains($text,'Опубликованных предложений товаров пока нет'),'products not invented for marketplace-only catalogue');}
v22($cat->overview()===['platforms'=>1,'sellers'=>0,'offers'=>0],'overview counts only visible entries');
foreach(['покажи все холодильники из Тамбова','все товары LG','покажи все до 5000','магазины с холодильниками']as $q){[$p]=QueryPlanner::plan($q,$cat,[],$cfg);v22($p['intent']!=='browse','broad classifier does not drop filter '.$q);}
// Unknown natural language always reaches the planner when API is enabled, including a later turn.
class V22Ai extends Ai {public static array $tasks=[];public function enabled():bool{return true;}public function reason():?string{return null;}public function complete(string $task,array $data,array $schema):array{self::$tasks[]=$task;$this->calls++;if($task==='planner'){return array_replace(Plan::defaults(),['intent'=>'clarify']);}if($task==='dialogue')return ['text'=>'Уточним запрос: какой товар нужен?'];throw new RuntimeException('Unexpected '.$task);}}
$cfg['offline']=false;$cfg['ai']['key']='test-key';$cfg['ai']['model']='fixture';$thread2=$state->newThread('bob');$online=new Search($cat,$state,$cache,$cfg,fn($owner)=>new V22Ai($cfg,$state,$owner));
foreach(['необычная фраза о каталоге','фывфывфы ывафывфы фывфывыв']as $q)$online->run('bob',$thread2['id'],bin2hex(random_bytes(16)),$q,fn()=>null,'ru');
v22(V22Ai::$tasks===['planner','dialogue','planner','dialogue'],'two consecutive unknown requests invoke planner and contextual dialogue');
// History erasure is owner-scoped, transactional, includes earlier threads/drafts, not other visitors.
$other=$state->newThread('charlie');$older=$state->newThread('alice');
$sd->insert('support_drafts',['owner'=>'alice','thread_id'=>$thread['id'],'payload_json'=>'{}','updated_at'=>time()]);
$replacement=$state->resetHistory('alice');
v22((int)$sd->value('SELECT COUNT(*) FROM threads WHERE owner=?',['alice'])===1,'new conversation removes all own previous public threads');
v22((int)$sd->value('SELECT COUNT(*) FROM turns WHERE owner=?',['alice'])===0,'old turns cascade deleted');
v22((int)$sd->value('SELECT COUNT(*) FROM support_drafts WHERE owner=?',['alice'])===0,'unfinished support draft cleared');
v22($state->thread('charlie',$other['id'])['id']===$other['id'],'other visitor untouched');
v22($state->thread('bob',$thread2['id'])['id']===$thread2['id'],'other API conversation untouched');
v22($state->context('alice',$replacement['id'])===[],'new conversation has no previous search context');
v22($state->savedResult('alice',1)===null,'old turn cannot be fetched after deletion');
// Broad browse continues across all three types, not just offers, in configured pages.
$demo=test_db($dir.'/demo.sqlite');$demo->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));(new Demo($demo))->seed();Schema::upgrade($demo);
$cfg['offline']=true;$cfg['page_size']=10;$cfg['catalog_page_size']=10;$cfg['candidate_limit']=200;$catalog=new Catalog($demo,$cfg);$broad=new Search($catalog,$state,$cache,$cfg);$t=$state->newThread('diana');$seen=[];
for($i=0;$i<4;$i++){$r=$broad->run('diana',$t['id'],bin2hex(random_bytes(16)),$i?'покажи ещё':'покажи все что есть',fn()=>null,'ru');$refs=array_column($r['cards'],'ref');v22(count($refs)===10,'broad page size '.$i);v22(!array_intersect($seen,$refs),'broad no repeated cards '.$i);$seen=array_merge($seen,$refs);if(!$i)v22(count(array_unique(array_column($r['cards'],'kind')))===3,'overview includes marketplace seller and product cards');}
echo json_encode(['checks'=>$checks,'failures'=>$failures,'trace'=>$trace],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit($failures?1:0);
