<?php
/** v14 regression: actual PHP controllers, templates and SQLite; lightweight HTTP doubles, not Laravel. */
declare(strict_types=1);
namespace Illuminate\Routing { class Controller {} }
namespace Illuminate\Support\Facades { class Cookie { public static array $queued=[]; public static function queue(mixed $cookie): void {self::$queued[]=$cookie;} } }
namespace Symfony\Component\HttpKernel\Exception { interface HttpExceptionInterface { public function getStatusCode(): int; } }
namespace Illuminate\Validation { class ValidationException extends \RuntimeException {} }
namespace Illuminate\Session { class TokenMismatchException extends \RuntimeException {} }
namespace Illuminate\Http {
    class Request {
        public function __construct(private \SearchTestSession $session,private array $headers=[],private string $method='GET',private array $query=[]) {}
        public function session(): \SearchTestSession {return $this->session;}
        public function cookie(string $key): mixed {return null;}
        public function header(string $key,mixed $default=null): mixed {foreach($this->headers as $name=>$value)if(strcasecmp($key,$name)===0)return $value;return $default;}
        public function userAgent(): string {return $this->header('User-Agent','Mozilla/5.0 KsanTest');}
        public function isMethod(string $method): bool {return $this->method===$method;}
        public function isSecure(): bool {return true;}
        public function ip(): string {return '192.0.2.1';}
        public function query(string $key,mixed $default=null): mixed {return $this->query[$key]??$default;}
        public function filled(string $key): bool {return isset($this->query[$key])&&$this->query[$key]!=='';}
        public function expectsJson(): bool {return str_contains($this->header('Accept',''),'application/json');}
    }
}
namespace {
require __DIR__.'/bootstrap.php';
use App\Ksan\{Analytics,Answer,Catalog,Controller,Demo,FileCache,Media,MediaController,Outbound,Plan,PromptStore,PublicText,Search,State,Text};
use Illuminate\Http\Request;
final class SearchTestSession {
    public function __construct(public array $data=[]){}
    public function get(string $key): mixed {return $this->data[$key]??null;}
    public function put(string $key,mixed $value): void {$this->data[$key]=$value;}
    public function has(string $key): bool {return isset($this->data[$key]);}
    public function getId(): string {return 'test-session';}
}
final class SearchTestHeaders extends ArrayObject {
    private array $cookies=[];
    public function getCookies(): array {return $this->cookies;}
    public function setCookie(mixed $cookie): void {$this->cookies[]=$cookie;}
    public function get(string $key): ?string {return $this[$key]??null;}
    public function set(string $key,string $value): void {$this[$key]=$value;}
}
final class SearchTestResponse {
    public SearchTestHeaders $headers;
    public ?Throwable $exception=null;
    public function __construct(public mixed $body,public int $status=200){$this->headers=new SearchTestHeaders;}
    public function getStatusCode(): int {return $this->status;}
    public function header(string $key,string $value): self {$this->headers[$key]=$value;return $this;}
}
class SearchTestHttpError extends RuntimeException implements \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface {
    public function __construct(private int $status){parent::__construct('private SQL exception');}
    public function getStatusCode(): int {return $this->status;}
}
function config(string $key,mixed $default=null): mixed {global $cfg;if($key==='app.key')return 'test-only-key';$value=$cfg;foreach(array_slice(explode('.',$key),1)as $part){if(!is_array($value)||!array_key_exists($part,$value))return $default;$value=$value[$part];}return $value;}
function report(Throwable $error): void {$GLOBALS['reported'][]=get_class($error);}
function cookie(mixed ...$args): array {return $args;}
function e(mixed $value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function route(string $name,array $parameters=[]): string {
    $route=['ksan.index'=>'/search','ksan.detail'=>'/search/item','ksan.activity'=>'/search/activity','ksan.reviews'=>'/search/reviews','ksan.links'=>'/search/links','ksan.go'=>'/search/go'][$name]??'/search';
    foreach(['ref','uid']as $key)if(isset($parameters[$key])){$route.='/'.$parameters[$key];unset($parameters[$key]);}
    return $route.($parameters?'?'.http_build_query($parameters):'');
}
function view(string $name,array $data=[]): object {return new class($name,$data){public function __construct(private string $name,private array $data){}public function render(): string {extract($this->data);ob_start();include dirname(__DIR__,2).'/resources/views/ksan/'.str_replace('ksan::','',$this->name).'.blade.php';return ob_get_clean();}};}
function response(): object {return new class {
    public function view(string $name,array $data=[],int $status=200): SearchTestResponse {return new SearchTestResponse(view($name,$data)->render(),$status);}
    public function json(array $data,int $status=200): SearchTestResponse {return new SearchTestResponse($data,$status);}
    public function file(string $path,array $headers=[]): SearchTestResponse {$out=new SearchTestResponse($path);$out->headers=new SearchTestHeaders($headers);return $out;}
};}
function redirect(): object {return new class {public function away(string $url,int $status,array $headers): SearchTestResponse {$out=new SearchTestResponse($url,$status);$out->headers=new SearchTestHeaders($headers);return $out;}};}
function abort(int $code): never {throw new SearchTestHttpError($code);}
function public_path(string $path): string {return dirname(__DIR__,2).'/public/'.$path;}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-public-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$cfg=require $root.'/config/ksan.php';$cfg['offline']=true;$cfg['ai']['enabled']=false;
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));(new Demo($db))->seed();
$sd=test_db($dir.'/state.sqlite');$sd->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$cat=new Catalog($db,$cfg);$state=new State($sd);$cache=new FileCache($dir.'/cache');$search=new Search($cat,$state,$cache,$cfg);
$analytics=new Analytics($sd,$cfg['analytics']);$outbound=new Outbound($sd,$cat);$controller=new Controller($cat,$state,$search,$analytics,$outbound);
app()->services[Analytics::class]=$analytics;
app()->services[\App\Ksan\LinkAnalytics::class]=new \App\Ksan\LinkAnalytics($sd);app()->services[Outbound::class]=$outbound;
$tests=[];
function check(bool $result,string $name): void {$GLOBALS['tests'][]=['name'=>$name,'passed'=>$result];}
function failWith(callable $callback,string $reason,string $name): void {try{$callback();check(false,$name);}catch(Throwable $error){check(str_contains($error->getMessage(),$reason),$name);}}
$session=new SearchTestSession(['ksan_visitor'=>str_repeat('a',32)]);$request=new Request($session,['X-Ksan-Fragment'=>'1']);
$revision=$cat->revision();
foreach(['offer:1','seller:1','platform:1']as $ref){
    $response=$controller->detail($request,$ref);
    check($response->status===200,'detail available '.$ref);
    if(in_array($ref,['seller:1','platform:1'],true)){
        check(!str_contains($response->body,'class="entity-picture"'),'v31: expanded seller/platform does not duplicate primary image '.$ref);
        if($ref==='seller:1')check(str_contains($response->body,'Информация о товарах недоступна.'),'v29: no arbitrary products without product query');
        check(str_contains($response->body,'data-views="1"'),'v31: fresh activity snapshot without duplicate logo '.$ref);
    }else{
        check(str_contains($response->body,'class="entity-picture"'),'primary picture in expanded '.$ref);
        check(str_contains($response->body,'/image?size=320'),'primary image uses application route '.$ref);
        check(str_contains($response->body,'data-views="1"'),'fresh view in fragment '.$ref);
    }
    check($response->headers['Cache-Control']==='private, no-store','fragment not shared cached '.$ref);
    $controller->detail($request,$ref);
    $count=$controller->activity($request,$ref);
    check($count->body===['views'=>1,'clicks'=>0],'unique counter on repeat '.$ref);
    for($i=0;$i<3;$i++)$controller->activity($request,$ref);
    check($controller->activity($request,$ref)->body===['views'=>1,'clicks'=>0],'reading activity never writes '.$ref);
}
foreach(['offer:1'=>'o:1:1','seller:1'=>'s:1:1','platform:1'=>'m:1']as $ref=>$target){
    $uid=$outbound->uid($target);$redirect=$controller->go($request,$uid);
    check($redirect->status===302&&str_starts_with($redirect->body,'https://atlas.example'),'actual redirect '.$ref);
    check($controller->activity($request,$ref)->body===['views'=>1,'clicks'=>1],'click total after redirect '.$ref);
    $controller->go($request,$uid);
    check($controller->activity($request,$ref)->body['clicks']===1,'duplicate redirect not double-counted '.$ref);
}
$adminRequest=new Request(new SearchTestSession(['ksan_visitor'=>str_repeat('b',32),'ksan_admin'=>['id'=>1]]));
check($analytics->observe($adminRequest,['seller',1],'view'),'public admin visit counted by default');
$optout=new Analytics($sd,array_replace($cfg['analytics'],['count_admin'=>false]));
check(!$optout->observe(new Request(new SearchTestSession(['ksan_admin'=>1])),['seller',2],'view'),'admin opt-out respected');
check((int)$analytics->summary($cat->seller(1))['unique_views']===2,'admin contributes one unique browser');
foreach([
    'DNT'=>['DNT'=>'1'],'GPC'=>['Sec-GPC'=>'1'],'prefetch'=>['Purpose'=>'prefetch'],
    'prerender'=>['Sec-Purpose'=>'prefetch;prerender'],'crawler'=>['User-Agent'=>'TestCrawler'],
    'headless'=>['User-Agent'=>'HeadlessChrome'],
]as $name=>$headers)check(!$analytics->observe(new Request(new SearchTestSession(),$headers),['seller',1],'view'),'excluded '.$name);
check(!$analytics->observe(new Request(new SearchTestSession(),[],'HEAD'),['seller',1],'view'),'HEAD not counted');
check(!(new Analytics($sd,['enabled'=>false]))->observe($request,['seller',1],'view'),'analytics disabled respected');
check(Analytics::key($cat->offer(1))===Analytics::key($cat->offer(2)),'same model shares UI counter key');
check($cat->revision()===$revision,'views and clicks do not change catalog revision');
$before=(int)$analytics->summary($cat->offer(1))['unique_clicks'];
$db->run("UPDATE platform_endpoints SET availability_status='offline' WHERE id=1");
try{$controller->go($request,$outbound->uid('o:1:1'));check(false,'unavailable link blocked');}catch(SearchTestHttpError $e){check($e->getStatusCode()===404,'unavailable link blocked');}
check((int)$analytics->summary($cat->offer(1))['unique_clicks']===$before,'unavailable redirect not counted');
$db->run("UPDATE platform_endpoints SET availability_status='available' WHERE id=1");
$db->run("UPDATE platforms SET status='hidden' WHERE id=3");
try{$controller->activity($request,'platform:3');check(false,'private card activity unavailable');}catch(SearchTestHttpError $e){check($e->getStatusCode()===404,'private card activity unavailable');}
// A stored logo alone must render; marketplace gallery can be empty.
check($cat->platform(1)['photos']===[],'fixture has no platform gallery');
$platform=view('ksan::detail',['card'=>$cat->platform(1)])->render();
check(str_contains($platform,'demo-atlas.png/image?size=320'),'marketplace logo renders without gallery');
$db->run('DELETE FROM photos WHERE offer_id=1');
check($cat->offer(1)['photo_source']==='model'&&str_contains($cat->offer(1)['photo']['url'],'demo-product-0'),'offer uses model image only when own image absent');
// Actual media file resolution, no public symlink or network image download required.
$media=new Media($db,$dir.'/media');$asset=$media->import(resource_path('ksan/demo-media/demo-seller-1.png'));
$file=$media->file($asset['uid']);check($file!==null&&is_readable($file['path']),'registered media file readable');
check(str_contains(Media::url($asset['uid'],320),'/image?size=320'),'media URL cannot match a terminal .png static rule');
$mediaController=new MediaController($media);$image=$mediaController($request,$asset['uid']);
check($image->headers['Content-Type']==='image/png','media response actual raster mime');
unlink($file['path']);$missing=$mediaController($request,$asset['uid']);
check($missing->headers['Content-Type']==='image/svg+xml','missing actual file returns placeholder');
// AI guard and history boundary.
$bad=[
    'Цена берётся из price_minor, остаток из stock_quantity.',
    'SELECT * FROM offers WHERE id = 1', 'Данные из catalog.sqlite',
    'Карточка seller:1 и поле checked_at.', 'Путь storage/app/private/ksan/catalog.sqlite',
    'SQLSTATE[HY000] missing table', 'Используется visible_cards и media_assets.',
    'Сейчас работаю без генерации ИИ.', 'Ответ из кеша; API calls: 0',
    '{"name":"demo","id":1}', 'Название таблицы: offers',
];
$facts=[['ref'=>'offer:1','name'=>'Test product']];
foreach($bad as $text){
    check(PublicText::technical($text),'technical phrase detected '.substr($text,0,70));
    failWith(fn()=>Answer::validate(['selected'=>['offer:1'],'paragraphs'=>[['text'=>$text,'sources'=>['offer:1']]]],$facts),'AI_INTERNAL_TEXT','AI text rejected '.substr($text,0,35));
    $legacy=['revision'=>$cat->revision(),'cards'=>[$cat->offer(1,true)],'paragraphs'=>[['text'=>$text,'sources'=>['offer:1']]],'notices'=>[$text]];
    $clean=$cat->sanitize($legacy);
    check(!PublicText::technical($clean['paragraphs'][0]['text'])&&count($clean['cards'])===1&&$clean['notices']===[],'history cleaned without dropping result');
}
foreach(['Нашла два варианта с доставкой.','Онлайн-курс по SQL','Книга по работе с API','Цена и наличие требуют уточнения.','Memory card 64 GB','Sellers with delivery','A new product from the marketplace']as $text)check(!PublicText::technical($text),'ordinary product wording allowed '.$text);
$attrs=PublicText::attributes(['color'=>'Красный','memory_gb'=>64,'checked_at'=>'2026-10-28','custom_machine_field'=>'x','size'=>['S','M'],'raw'=>['internal'=>1],'Материал'=>'Хлопок']);
check($attrs===['Цвет'=>'Красный','Память, ГБ'=>'64','Размер'=>'S, M','Материал'=>'Хлопок'],'attributes are readable, no raw keys/JSON');
$offline=Answer::offline([$cat->offer(1,true)],Plan::defaults());check(!PublicText::technical(implode(' ',array_column($offline['paragraphs'],'text'))),'offline answer conversational');
$legacy=$offline+['cards'=>[$cat->offer(1,true)],'mode'=>'offline','cache'=>['hit'=>true]];
$html=view('ksan::turn',['turn'=>['id'=>1,'message'=>'Найди холодильник','result'=>$legacy]])->render();
check(!str_contains($html,'response-mode')&&!str_contains($html,'cache-tag'),'no technical mode or cache badge in conversation');
$prompt=new PromptStore($sd);$sd->insert('admin_prompts',['task'=>'writer','content'=>'Custom instruction','updated_at'=>gmdate('c'),'created_at'=>gmdate('c')]);
check(str_starts_with($prompt->get('writer'),'Custom instruction')&&str_contains($prompt->get('writer'),PublicText::RULES),'admin prompt retained with mandatory public rules');
// Public failure boundary also suppresses accidental framework/SQL details on direct navigation.
$errors=new \App\Ksan\Middleware\PublicErrors();
foreach([new RuntimeException('SQLSTATE storage/app/private/catalog.sqlite'),new SearchTestHttpError(404),new \Illuminate\Validation\ValidationException('thread regex error')]as $error){
    $response=$errors->handle($request,fn()=>throw $error);
    check(!str_contains($response->body,$error->getMessage())&&!PublicText::technical(strip_tags($response->body)),'safe HTML error '.get_class($error));
    $response=$errors->handle(new Request(new SearchTestSession(),['Accept'=>'application/json']),fn()=>throw $error);
    check(array_keys($response->body)===['message']&&!PublicText::technical($response->body['message']),'safe JSON error '.get_class($error));
}
$token=$errors->handle($request,fn()=>throw new \Illuminate\Session\TokenMismatchException('secret session'));
check($token->status===419&&!str_contains($token->body,'secret session'),'safe expired session page');
// Laravel may already have rendered the exception below this middleware.
foreach([400,403,404,419,422,429,500,503]as $status){
    $rendered=new SearchTestResponse('SQLSTATE stack trace storage/app/private/catalog.sqlite',$status);
    $rendered->headers->setCookie('session-cookie');
    $rendered->header('Retry-After','20')->header('Content-Language','ru')->header('X-Debug-Exception','secret');
    $countBefore=count($GLOBALS['reported']??[]);
    $safe=$errors->handle($request,fn()=>$rendered);
    check($safe->status===$status&&!str_contains($safe->body,'SQLSTATE'),'already rendered error sanitised '.$status);
    check($safe->headers->getCookies()===['session-cookie']&&$safe->headers->get('Retry-After')==='20'&&$safe->headers->get('Content-Language')==='ru','cookies and retry metadata retained '.$status);
    check($safe->headers->get('X-Debug-Exception')===null&&$safe->headers->get('Cache-Control')==='private, no-store','debug response headers discarded '.$status);
    check(count($GLOBALS['reported']??[])===$countBefore,'rendered exception not double reported '.$status);
}
$rendered=new SearchTestResponse('SQLSTATE diagnostic json',500);
$safe=$errors->handle(new Request(new SearchTestSession(),['Accept'=>'text/event-stream']),fn()=>$rendered);
check($safe->status===500&&array_keys($safe->body)===['message']&&!PublicText::technical($safe->body['message']),'rendered stream error safe JSON');
$validationRedirect=new SearchTestResponse('redirect with technical validation errors',302);
$validationRedirect->exception=new \Illuminate\Validation\ValidationException('thread missing');
check($errors->handle($request,fn()=>$validationRedirect)->status===422,'rendered validation redirect becomes safe error');
$success=new SearchTestResponse('valid page',200);$redirected=new SearchTestResponse('external page',302);
check($errors->handle($request,fn()=>$success)===$success,'success response untouched');
check($errors->handle($request,fn()=>$redirected)===$redirected,'normal outgoing redirect untouched');
// Failed statistics reads are not fabricated as zeroes.
$empty=test_db($dir.'/empty.sqlite');$broken=new Analytics($empty,['enabled'=>true]);
check($broken->display($cat->seller(1))===['unique_views'=>null,'unique_clicks'=>null],'unavailable stats shown as unknown');
$failed=array_values(array_filter($tests,fn($t)=>!$t['passed']));
$report=['checks'=>count($tests),'failed'=>count($failed),'failures'=>$failed,'tests'=>$tests,'sqlite'=>in_array('sqlite',PDO::getAvailableDrivers(),true)?'native PDO':'Python SQLite bridge','http'=>'test doubles, real controllers/templates','directory'=>$dir];
echo Text::json($report)."\n";exit($failed?1:0);
}
