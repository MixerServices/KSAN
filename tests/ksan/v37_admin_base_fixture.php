<?php
// Изолированная визуальная проверка настоящих шаблонов; это не запуск middleware Laravel.
require __DIR__.'/bootstrap.php';
use App\Ksan\{Demo,Text,PromptStore};
use App\Ksan\Admin\{Registry,Accounts,CatalogEditor};
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-admin-ui-'.bin2hex(random_bytes(4));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));(new Demo($db))->seed();
$state=test_db($dir.'/state.sqlite');$state->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
app()->services[\App\Ksan\LinkAnalytics::class]=new \App\Ksan\LinkAnalytics($state);
app()->services[\App\Ksan\Parser\SyncStore::class]=new \App\Ksan\Parser\SyncStore($db,$dir.'/parser');
$accounts=new Accounts($state);$accounts->initialize();$admin=$state->one('SELECT * FROM admin_users WHERE is_root=1');$admin['must_change_password']=0;
$editor=new CatalogEditor($db,$accounts);$navigation=Registry::forUser($admin);
function e(mixed $s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function asset(string $p):string{return '/'.$p;}
function csrf_token():string{return 'test-only-csrf';}
function session(string $k):mixed{return null;}
function request():object{return new class{function query(string $k,mixed $default=null):mixed{return $GLOBALS['fixtureQuery'][$k]??$default;}};}
function route(string $name,array $p=[]):string{if(!str_starts_with($name,'ksan.admin.')){$base=match($name){'ksan.index'=>'/','ksan.api.docs'=>'/api','ksan.link.views'=>'/search/link-views','ksan.about'=>'/about',default=>'/search/'.match($name){'ksan.project.go'=>'project-go','ksan.ai.status'=>'ai/status','ksan.ai.probe'=>'ai/probe',default=>str_replace('ksan.','',$name)}};if(isset($p['uid'])){$base.='/'.$p['uid'];unset($p['uid']);}return $base.($p?'?'.http_build_query($p):'');}return '/contorlPanel/'.str_replace('ksan.admin.','',$name).($p?'?'.http_build_query($p):'');}
function view(string $n,array $d=[]):object{return new class($n,$d){function __construct(private string $n,private array $d){}function render():string{extract($this->d);ob_start();include dirname(__DIR__,2).'/resources/views/ksan/'.str_replace('.','/',str_replace('ksan::','',$this->n)).'.blade.php';return ob_get_clean();}};}
function renderAdmin(string $n,array $data=[]):string{global $admin,$navigation,$editor;return view('ksan::admin.'.$n,['admin'=>$admin,'navigation'=>$navigation,'editor'=>$editor,...$data])->render();}
$counts=[];foreach(['sellers','seller_cards','platforms','products','product_variants','offers','seller_reviews','product_reviews'] as $t){$spec=Registry::get($t);$counts[]=['table'=>$t,'title'=>$spec['title'],'count'=>$db->value('SELECT COUNT(*) FROM '.$t)];}
$html=['login'=>renderAdmin('login'),'home'=>renderAdmin('home',['counts'=>$counts,'circuits'=>[]]),'records'=>renderAdmin('records',['page'=>$editor->page($admin,'offers'),'table'=>'offers','editor'=>$editor])];
$table='product_variants';$row=$db->one('SELECT * FROM '.$table.' LIMIT 1');$columns=$editor->columns($table);$spec=Registry::get($table);$key=$editor->key($table,$row);$editable=true;
if(getenv('KSAN_TEST_LOCALE'))app()->setLocale(getenv('KSAN_TEST_LOCALE'));
$html['edit']=renderAdmin('edit',compact('row','columns','spec','table','key','editable'));
$row['is_edit_locked']=1;$editable=false;$html['locked']=renderAdmin('edit',compact('row','columns','spec','table','key','editable'));
$html['prompts']=renderAdmin('prompts',['task'=>'writer','content'=>(new PromptStore($state))->get('writer'),'locked'=>false,'etag'=>'test-etag']);
$html['user']=renderAdmin('user-edit',['record'=>null]);$html['users']=renderAdmin('users',['users'=>[$admin]]);
$html['media']=renderAdmin('media',(new \App\Ksan\Admin\MediaLibrary($db,new \App\Ksan\Media($db,$dir.'/media')))->page($admin,[]));
$html['statistics']=renderAdmin('statistics',['rows'=>[['entity_type'=>'product','entity_id'=>1,'unique_views'=>12,'unique_clicks'=>3]],'more'=>false,'page'=>1]);
$ad=$editor->page($admin,'promotion_rules');$html['advertising']=renderAdmin('records',['page'=>$ad,'table'=>'promotion_rules','editor'=>$editor]);

foreach(['platforms','seller_cards','offers','platform_cities','platform_districts','platform_categories','packaging_units']as $t){$html['new-'.$t]=renderAdmin('edit',['row'=>null,'columns'=>$editor->columns($t),'spec'=>Registry::get($t),'table'=>$t,'key'=>null,'editable'=>true]);}
$table='platforms';$row=$db->one('SELECT * FROM platforms LIMIT 1');$html['platform']=renderAdmin('edit',['row'=>$row,'columns'=>$editor->columns($table),'spec'=>Registry::get($table),'table'=>$table,'key'=>$editor->key($table,$row),'editable'=>true]);$html['password']=renderAdmin('password');$html['audit']=renderAdmin('audit',['rows'=>[],'page'=>1]);
// Приватная форма без настоящих секретов; тестируем реальные новые шаблоны.
$parserView=['settings'=>['module'=>'bumerang','enabled'=>1,'proxy'=>'socks5h://127.0.0.1:9050'],
 'defaults'=>\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults(),'modules'=>[''=>'Не выбран','bumerang'=>'Bumerang · Laravel Dusk'],'login'=>['success_selector'=>'#account'],
 'captcha'=>\App\Ksan\Parser\CaptchaBindings::validate(['default'=>'none','states'=>['prechallenge'=>'rucaptcha'],'endpoints'=>['9'=>'rucaptcha','10'=>'none']]),
 'captcha_options'=>['inherit'=>'Наследовать','none'=>'Не использовать сервис','rucaptcha'=>'RuCaptcha · API v2'],
 'collection'=>['login_url'=>'/login','cities_url'=>'/products','categories_url'=>'/products','sellers_url'=>'/stores','products_url'=>'/products'],
 'captcha_endpoints'=>[['id'=>9,'url'=>'https://fixture.example','label'=>'Основной домен','parser_enabled'=>1],['id'=>10,'url'=>'http://fixture.onion','label'=>'Резервный домен','parser_enabled'=>1]],
 'accounts'=>[['id'=>7,'login'=>'fixture-account','enabled'=>1,'authentication'=>'unknown','last_auth_at'=>null]],'etag'=>'fixture-parser-etag'];
$html['parser']=renderAdmin('edit',['row'=>$row,'columns'=>$editor->columns('platforms'),'spec'=>Registry::get('platforms'),'table'=>'platforms','key'=>$editor->key('platforms',$row),'editable'=>true,'parserView'=>$parserView]);
$html['parser-locked']=renderAdmin('edit',['row'=>$row,'columns'=>$editor->columns('platforms'),'spec'=>Registry::get('platforms'),'table'=>'platforms','key'=>$editor->key('platforms',$row),'editable'=>false,'parserView'=>$parserView]);
$html['parser-endpoint']=renderAdmin('edit',['row'=>null,'columns'=>$editor->columns('platform_endpoints'),'spec'=>Registry::get('platform_endpoints'),'table'=>'platform_endpoints','key'=>null,'editable'=>true]);

// Synthetic mirrors and v21 monitor measurements for the real templates.
$domainPlatform=$db->insert('platforms',['code'=>'domain-demo','name'=>'Маркетплейс техники','status'=>'published']);
foreach(['available'=>200,'offline'=>503,'protected'=>403,'unknown'=>null]as $status=>$http){
 $domainId=(new \App\Ksan\Feed($db))->row('platform_endpoints',['platform_id'=>$domainPlatform,'label'=>match($status){'available'=>'Основной домен','offline'=>'Резервное зеркало','protected'=>'Зеркало с защитой',default=>'Новый домен'},'url'=>'https://'.$status.'.example','parser_enabled'=>1,'visibility'=>$status==='protected'?'parser':'public','status'=>'published','show_platform'=>1,'build_seller'=>1,'build_offer'=>1]);
 if($status!=='unknown')$db->insert('platform_endpoint_health',['endpoint_id'=>$domainId,'origin'=>'https://'.$status.'.example','fingerprint'=>str_repeat('a',64),'status'=>$status,'checked_at'=>time()-40,'available_at'=>$status==='available'?time()-40:null,'valid_until'=>time()+800,'retry_after'=>time()+60,'http_code'=>$http,'latency_ms'=>420,'reason'=>match($status){'available'=>'http_ok','offline'=>'server_error',default=>'access_check'}]);
 if($status!=='unknown')$db->run('UPDATE platform_endpoint_health SET proxy_port=9052,probe_attempts=3,check_url=? WHERE endpoint_id=?',['https://'.$status.'.example',$domainId]);
 if($status==='offline')$db->run('UPDATE platform_endpoint_health SET unavailable_since=?,dead_at=?,retry_after=? WHERE endpoint_id=?',[time()-2400,time()-300,time()+1500,$domainId]);
 if($status==='available')$editDomain=$db->one('SELECT * FROM platform_endpoints WHERE id=?',[$domainId]);
}
$html['domains']=renderAdmin('records',['page'=>$editor->page($admin,'platform_endpoints',1,'',['platform_id'=>$domainPlatform]),'filters'=>['platform_id'=>$domainPlatform],'table'=>'platform_endpoints','editor'=>$editor]);
$html['domain-edit']=renderAdmin('edit',['row'=>$editDomain,'columns'=>$editor->columns('platform_endpoints'),'spec'=>Registry::get('platform_endpoints'),'table'=>'platform_endpoints','key'=>$editor->key('platform_endpoints',$editDomain),'editable'=>true]);

$baseSettings=['ksan'=>require $root.'/config/ksan.php','ksan-parser'=>require $root.'/config/ksan-parser.php','ksan-captcha'=>require $root.'/config/ksan-captcha.php'];
$baseSettings['ksan']['ai']['key']='fixture-open-root-key';
$system=new \App\Ksan\Admin\SystemSettings($dir.'/absent-system-settings.enc',new \App\Ksan\Parser\Vault(fn($v)=>$v,fn($v)=>$v,'fixture-only'),$baseSettings);
$html['settings']=renderAdmin('system-settings',['settings'=>$system->snapshot(true),'mfaEnabled'=>true]);
$html['scanners']=renderAdmin('scanners',['scanners'=>[['id'=>$row['id'],'name'=>$row['name'],'enabled'=>1,'accounts'=>5]]]);
$html['mfa-login']=renderAdmin('two-factor-challenge');
$html['security-off']=renderAdmin('security',['enabled'=>false,'setup'=>null,'remaining'=>0,'recovery'=>[]]);
$html['security-setup']=renderAdmin('security',['enabled'=>false,'setup'=>['secret'=>'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'],'remaining'=>0,'recovery'=>[]]);
$html['security-on']=renderAdmin('security',['enabled'=>true,'setup'=>null,'remaining'=>10,'recovery'=>array_fill(0,10,'ABCDE-12345-ABCDE-12345')]);
$html['backups']=renderAdmin('backups',['backups'=>[
 ['id'=>str_repeat('a',32),'status'=>'ready','kind'=>'created','created_at'=>'2026-10-28T18:00:00Z','bytes'=>23456789,'files'=>1234,'uncompressed_bytes'=>99999999,'sha256'=>str_repeat('b',64)],
 ['id'=>str_repeat('c',32),'status'=>'queued','kind'=>'imported','created_at'=>'2026-10-28T18:01:00Z'],
 ['id'=>str_repeat('d',32),'status'=>'failed','kind'=>'created','created_at'=>'2026-10-28T18:02:00Z','error'=>'BACKUP_INTERRUPTED'],
 ],'heartbeat'=>'2026-10-28T18:02:00Z','mfaEnabled'=>true,'uploadMb'=>2048]);

$ticket=['id'=>'abcdef0123456789','category'=>'correction','status'=>'new','created_at'=>time(),'updated_at'=>time(),'version'=>1,'admin_note'=>'',
 'messages_json'=>Text::json(['Ссылка в Telegram у магазина изменилась.','Новая ссылка https://t.me/fixture_store. Старая страница не открывается. <script>alert(1)</script>']),
 'context_json'=>Text::json(['conversation'=>[['user'=>'Магазины с холодильниками','assistant'=>'Нашла подходящие магазины.']],'cards'=>[['name'=>'Техника для дома','platform'=>'Маркетплейс А','ref'=>'seller:1']]]),
 'urls_json'=>Text::json(['https://t.me/fixture_store'])];
$html['support']=renderAdmin('support',['rows'=>[$ticket],'status'=>'all','page'=>1,'more'=>false]);
$html['support-detail']=renderAdmin('support-detail',['ticket'=>$ticket,'links'=>[['table'=>'seller_cards','key'=>'1','name'=>'Техника для дома']]]);
$cfg=$baseSettings['ksan'];$cfg['admin_ai']['image_model']='fixture-edit-model';
$html['ai-chat']=renderAdmin('ai-chat',['cfg'=>$cfg,'models'=>['text'=>[['id'=>'fixture-vision-model','vision'=>true,'multiple_images'=>true,'offline'=>false]],'inpaint'=>[['id'=>'fixture-edit-model']]],'mfaEnabled'=>true,
 'page'=>['before'=>null,'rows'=>[
 ['id'=>1,'role'=>'user','content'=>'Помоги поправить функцию расчёта. Объясни ошибку простыми словами.','created_at'=>time()-20,'files'=>[]],
 ['id'=>2,'role'=>'assistant','content'=>"В расчёте пропущена проверка пустого списка. Вот исправленный вариант:\n\n```python\ndef average(values):\n    return sum(values) / len(values) if values else 0\n```\n<script>window.untrustedRan=true</script>",'created_at'=>time(),'files'=>[['id'=>str_repeat('a',32),'mime'=>'text/plain','name'=>'code-1.py']]],
 ]]]);
// v23: настоящая многостраничная таблица для навигации и снимков интерфейса.
for($i=0;$i<361;$i++)$db->insert('platform_endpoints',['platform_id'=>$domainPlatform,'label'=>'Зеркало тест '.str_pad((string)$i,3,'0',STR_PAD_LEFT),'url'=>'https://pages-'.$i.'.example','visibility'=>'public']);
$GLOBALS['fixtureQuery']=['page'=>6,'q'=>'Зеркало тест','filter'=>['platform_id'=>$domainPlatform]];
$html['paginated-domains']=renderAdmin('records',['page'=>$editor->page($admin,'platform_endpoints',6,'Зеркало тест',['platform_id'=>$domainPlatform]),'table'=>'platform_endpoints','editor'=>$editor]);
$GLOBALS['fixtureQuery']=[];
$admin=['id'=>2,'name'=>'Редактор продавцов','login'=>'seller_editor','is_root'=>0,'blocked'=>0,'must_change_password'=>0,'permissions_json'=>'["sellers.view"]'];$navigation=Registry::forUser($admin);
$readonly=$admin;$readonly['permissions_json']='["support.view"]';$navigation=Registry::forUser($readonly);$admin=$readonly;$html['support-readonly']=renderAdmin('support-detail',['ticket'=>$ticket,'links'=>[]]);
$admin['permissions_json']='["sellers.view"]';$navigation=Registry::forUser($admin);
$html['restricted']=renderAdmin('home',['counts'=>array_slice($counts,0,2),'circuits'=>[]]);
echo Text::json($html);
