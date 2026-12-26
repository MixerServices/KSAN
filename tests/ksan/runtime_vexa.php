<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{State,Text,Urls,Plan,JsonContract,VexaContent,ProjectLinks,L,Catalog,Schema,Search,FileCache,Ai,AiFailure,PromptStore};
$n=0;$fail=[];function ck(bool $ok,string $name):void{global $n,$fail;$n++;if(!$ok){$fail[]=$name;echo "FAIL $name\n";}}
function bad(callable $f,string $reason,string $name):void{try{$f();ck(false,$name);}catch(Throwable $e){ck($e->getMessage()===$reason,$name.' ('.$e->getMessage().')');}}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v24-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
$db=test_db($dir.'/state.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));$state=new State($db);app()->services[State::class]=$state;
$a=$state->newThread('a');$b=$state->newThread('b');
ck($state->pageThread('a',$a['id'])['id']===$a['id'],'valid session reused');
ck($state->pageThread('a',$b['id'])['id']===$a['id'],'foreign requested thread never exposed, own selected');
ck($state->pageThread('a',str_repeat('f',32))['id']===$a['id'],'stale ID repairs to own history');
ck($state->pageThread('a','bad-id')['id']===$a['id'],'malformed session value repaired');
$db->run('DELETE FROM threads WHERE owner=?',['a']);$fresh=$state->pageThread('a',$a['id']);ck($fresh['id']!==$a['id']&&$fresh['owner']==='a','deleted conversation creates valid replacement');
bad(fn()=>$state->thread('a',$b['id']),'THREAD_NOT_FOUND','strict data methods still reject foreign thread');
ck($state->thread('b',$b['id'])['owner']==='b','recovery leaves other owner intact');
$db->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));ck((int)$db->value("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('vexa_texts','vexa_site_settings','project_links','ai_event_details')")===4,'additive migration idempotent');
$tests=[
 ['https://site.example/a','https://site.example/a?utm_source=ksan.ai'],
 ['https://site.example/a?a=1&b=a%2Bb#section','https://site.example/a?a=1&b=a%2Bb&utm_source=ksan.ai#section'],
 ['https://site.example/a?utm_source=old&a=1&UTM_SOURCE=x','https://site.example/a?a=1&utm_source=ksan.ai'],
 ['https://site.example/?%75tm_source=x&x=1&x=2#t','https://site.example/?x=1&x=2&utm_source=ksan.ai#t'],
 ['/?ask=mirrors','/?ask=mirrors&utm_source=ksan.ai'],['/api','/api?utm_source=ksan.ai'],
 ['mailto:a@example.com','mailto:a@example.com'],['tel:+79999999999','tel:+79999999999']];
foreach($tests as [$url,$expected]){ck(Urls::tracked($url)===$expected,'tracking '.$url);ck(Urls::tracked(Urls::tracked($url))===$expected,'tracking idempotent '.$url);}
$content=new VexaContent($db);$defs=VexaContent::definitions();ck(count($defs)>=680,'public text registry includes old and new wording');
foreach(['Уточните товар, продавца, площадку или условия. Например: «Нужен холодильник в Евпатории».','Сведения обновились. Повторите запрос — я посмотрю актуальные варианты.','ВАШ ПОМОЩНИК В КАТАЛОГЕ','Найдём то, что вам нужно.','Векса может ошибаться','Площадки и ссылки']as $source)ck(in_array($source,array_column($defs,'source'),true),'requested phrase editable '.$source);
foreach($defs as $d){ck(VexaContent::placeholders($d['source'])===VexaContent::placeholders($d['en']),'English template placeholders '.$d['source']);}
$entry=$content->entries('В опубликованном каталоге: площадки — :platforms')[0];$id=$entry['id'];$tag=$entry['etag'];
$content->save([$id=>['etag'=>$tag,'ru'=>'Площадки: :platforms, магазины: :sellers, товары: :offers.','en'=>'Markets: :platforms; stores: :sellers; offers: :offers.']],1);
L::useOverrides($content->overrides());ck(L::t($entry['source'],['platforms'=>1,'sellers'=>2,'offers'=>3])==='Площадки: 1, магазины: 2, товары: 3.','real substitutions retained');
app()->setLocale('en');ck(L::t($entry['source'],['platforms'=>4,'sellers'=>0,'offers'=>2])==='Markets: 4; stores: 0; offers: 2.','independent EN wording');app()->setLocale('ru');
bad(fn()=>$content->save([$id=>['etag'=>$tag,'ru'=>'stale']],1),'ADMIN_RECORD_CHANGED','concurrent root change not overwritten');
$entry=$content->entries('В опубликованном каталоге: площадки — :platforms')[0];bad(fn()=>$content->save([$id=>['etag'=>$entry['etag'],'ru'=>'No counts','en'=>'']],1),'TEXT_PLACEHOLDERS','missing placeholders rejected transactionally');
$before=$content->fingerprint();$content->save([$id=>['etag'=>$entry['etag'],'ru'=>'','en'=>'']],1);ck($before!==$content->fingerprint(),'text change invalidates response policy');L::useOverrides($content->overrides());ck(L::t($entry['source'],['platforms'=>1,'sellers'=>0,'offers'=>0])==='В опубликованном каталоге: площадки — 1, магазины — 0, предложения товаров — 0.','blank resets defaults');
$fragments=$content->entries();$fragment=null;foreach($fragments as $row)if($row['source']===' на '){$fragment=$row;break;}
ck($fragment!==null,'sentence fragment registered');$content->save([$fragment['id']=>['etag'=>$fragment['etag'],'ru'=>'через','en'=>'via']],1);L::useOverrides($content->overrides());ck(L::t(' на ')===' через ','middleware-trimmed phrase spacing restored');
$settings=$content->settings();bad(fn()=>$content->saveSettings([...$settings,'extra_url'=>'javascript:alert(1)'],1,Text::hash($settings)),'PROJECT_URL','footer refuses executable URL');
$content->saveSettings([...$settings,'extra_url'=>'https://help.example/?a=1#read','mirror_triggers'=>"my special mirror question\nадреса ксана"],1,Text::hash($settings));ck($content->settings()['extra_url']==='https://help.example/?a=1#read','configurable extra link persists');
$links=new ProjectLinks($db);ck($links->available()===[],'no invented mirror addresses');
foreach(['Покажи зеркала KSAN.AI','KSAN telegram','адреса ксана','where do you live?','my special mirror question','Векса, покажи твои зеркала']as $q)ck($links->detects($q),'mirror intent '.$q);
foreach(['Векса покажи ссылки на магазин Сфера','зеркала площадки Бумеранг','какие холодильники у магазина Векса','show marketplace links']as $q)ck(!$links->detects($q),'not project mirrors '.$q);
$lid=$links->save(['label_ru'=>'Телеграм проекта','label_en'=>'Project Telegram','url'=>'https://t.me/ksan_test?x=1#post','kind'=>'telegram','enabled'=>1,'available'=>1,'ttl_hours'=>1],1);$row=$db->one('SELECT * FROM project_links WHERE id=?',[$lid]);
$links->save(['label_ru'=>'Не опубликована','url'=>'https://hidden.example','kind'=>'web','enabled'=>0,'available'=>1],1);
$links->save(['label_ru'=>'Не проверена','url'=>'https://unknown.example','kind'=>'web','enabled'=>1,'available'=>0],1);
ck(count($links->available())===1,'only enabled and manually confirmed addresses');ck($links->redirect($row['uid'])==='https://t.me/ksan_test?x=1&utm_source=ksan.ai#post','tracked final project redirect');
ck($links->result('',0)['paragraphs']!==$links->result('',1)['paragraphs'],'three server-side variants');
$db->run('UPDATE project_links SET valid_until=? WHERE id=?',[time()-1,$lid]);ck($links->available()===[]&&$links->redirect($row['uid'])===null,'expiry filters both response and old redirect');
bad(fn()=>$links->save([...$row,'etag'=>Text::hash($row),'ttl_hours'=>0],1),'ADMIN_RECORD_CHANGED','link optimistic locking');
$db->run('UPDATE project_links SET valid_until=NULL WHERE id=?',[$lid]);$before=$links->result('',2);
$cd=test_db($dir.'/catalog.sqlite');$cd->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($cd);$cfg=require $root.'/config/ksan.php';$cfg['offline']=true;$cfg['cache_ttl']=0;$cfg['requests_per_minute']=1000;$cat=new Catalog($cd,$cfg);$search=new Search($cat,$state,new FileCache($dir.'/cache'),$cfg);
$t=$state->newThread('mirrors');$res=$search->run('mirrors',$t['id'],bin2hex(random_bytes(16)),'Покажи зеркала KSAN.AI',fn()=>null,'ru');ck($res['response_source']==='project_links'&&count($res['project_links'])===1&&$res['cache']['ai_calls']===0,'mirrors saved as deterministic chat answer without API');
$db->run('UPDATE project_links SET available=0 WHERE id=?',[$lid]);$clean=$cat->sanitize($res);ck(($clean['project_links']??[])===[],'old mirror history revalidates available links');
$service=['response_source'=>'service','revision'=>'old','paragraphs'=>[['text'=>'Привет!','sources'=>[]]],'cards'=>[['ref'=>'offer:1']]];$clean=$cat->sanitize($service);ck($clean['paragraphs'][0]['text']==='Привет!'&&$clean['cards']===[],'noncatalogue greeting not erased by parser revision');
$greeting=null;foreach($content->entries()as $row)if($row['source']==='Я Векса, поисковая помощница KSAN.AI. Напишите, что ищем: товар, продавца или ссылки на площадку.'){$greeting=$row;break;}
$content->save([$greeting['id']=>['etag'=>$greeting['etag'],'ru'=>'Привет! Какой товар подбираем?','en'=>'Hello! Which product are you looking for?']],1);L::useOverrides($content->overrides());
class V24DialogueAi extends Ai {public static array $tasks=[];public function __construct(){}public function enabled():bool{return true;}public function reason():?string{return null;}public function complete(string $task,array $data,array $schema):array{self::$tasks[]=$task;$this->calls++;if($task==='dialogue')return ['text'=>'Давайте разберёмся вместе. Какой товар нужен?'];return array_replace(Plan::defaults(),['intent'=>'clarify']);}}
$cfg['offline']=false;$online=new Search($cat,$state,new FileCache($dir.'/online-cache'),$cfg,fn()=>new V24DialogueAi());$t=$state->newThread('chat');$res=$online->run('chat',$t['id'],bin2hex(random_bytes(16)),'Привет',fn()=>null,'ru');ck($res['paragraphs'][0]['text']==='Привет! Какой товар подбираем?'&&V24DialogueAi::$tasks===[],'custom service template takes precedence over AI');
$res=$online->run('chat',$t['id'],bin2hex(random_bytes(16)),'непонятные нестандартные пожелания',fn()=>null,'ru');ck(V24DialogueAi::$tasks===['planner','dialogue']&&$res['mode']==='online','ambiguous follow-up receives contextual dialogue call');
$prompt=new PromptStore($db);ck(str_contains($prompt->get('planner'),'Protocol v24'),'schema contract supplements old prompt');
$db->insert('admin_prompts',['task'=>'planner','content'=>'Old custom prompt','created_at'=>date('c'),'updated_at'=>time(),'updated_by'=>1]);ck(str_contains($prompt->get('planner'),'Old custom prompt')&&str_contains($prompt->get('planner'),'Protocol v24'),'saved prompt preserved plus current contract');
ck((new PromptStore($db))->get('dialogue')!=='','dedicated dialogue prompt exists');
L::useOverrides([]);echo json_encode(['checks'=>$n,'failed'=>count($fail),'failures'=>$fail],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($fail?1:0);
