<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Admin\{SystemSettings,SystemSettingsSchema,FieldError};
use App\Ksan\Parser\Vault;
function config(mixed $arg=null): mixed {
    global $configuration;
    if(is_array($arg)){foreach($arg as $key=>$value){$ref=&$configuration;foreach(explode('.',$key) as $part){$ref=&$ref[$part];}$ref=$value;unset($ref);}return null;}
    $value=$configuration;foreach(explode('.',(string)$arg)as $part)$value=$value[$part]??null;return $value;
}
$checks=[];
function ck(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
function bad(callable $f,string $name,?string $code=null):void{try{$f();ck(false,$name);}catch(Throwable $e){ck($code===null?$e instanceof FieldError:$e->getMessage()===$code,$name);}}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-system-settings-'.bin2hex(random_bytes(5));mkdir($dir,0700);
$base=['ksan'=>require $root.'/config/ksan.php','ksan-parser'=>require $root.'/config/ksan-parser.php','ksan-captcha'=>require $root.'/config/ksan-captcha.php'];
$base['ksan']['ai']['key']='BASE-SECRET-DO-NOT-PRINT';$base['ksan-captcha']['proxy_inherit']=true;
$base['ksan-parser']['proxy']='socks5h://127.0.0.1:9050';$configuration=$base;
$key=random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
$vault=new Vault(function($v)use($key){$n=random_bytes(24);return base64_encode($n.sodium_crypto_secretbox($v,$n,$key));},function($v)use($key){$b=base64_decode($v,true);if($b===false||strlen($b)<40)throw new RuntimeException; $plain=sodium_crypto_secretbox_open(substr($b,24),substr($b,0,24),$key);if($plain===false)throw new RuntimeException;return $plain;},$key);
$file=$dir.'/private/settings.enc';$service=new SystemSettings($file,$vault,$base);$actor=['id'=>1,'is_root'=>1,'blocked'=>0];
$s=$service->snapshot();ck($s['revision']===0&&!is_file($file),'initial read does not create or modify settings');
ck($s['fields']['AI_API_KEY']['configured']&&$s['fields']['AI_API_KEY']['value']===''&&!str_contains(json_encode($s),'BASE-SECRET'),'snapshot never reveals inherited API key');
$change=['AI_API_KEY'=>['action'=>'set','value'=>'NEW-SECRET-DO-NOT-PRINT'],'KSAN_PARSER_PROXY'=>['action'=>'set','value'=>'socks5h://127.0.0.1:1080'],'KSAN_PARSER_IMAGE_TIMEOUT'=>['action'=>'set','value'=>'17']];
$fields=$service->save($actor,$change,0);ck(count($fields)===3,'explicit fields saved');
$raw=file_get_contents($file);ck(str_contains($raw,'NEW-SECRET')&&str_contains($raw,'socks5h')&&str_contains($raw,'IMAGE_TIMEOUT'),'root-requested API/proxy overrides stored plaintext in private JSON');
ck($service->snapshot(true)['fields']['AI_API_KEY']['value']==='NEW-SECRET-DO-NOT-PRINT','explicit root snapshot reveals configured key');
ck((fileperms($file)&0777)===0600&&(fileperms(dirname($file))&0777)===0700,'private file and directory permissions');
$service->apply();ck(config('ksan.ai.key')==='NEW-SECRET-DO-NOT-PRINT'&&config('ksan-parser.image_timeout')===17,'runtime configuration receives typed override');
ck(config('ksan-captcha.proxy')==='socks5h://127.0.0.1:1080','CAPTCHA inherits updated parser proxy when no explicit env or override');
$s=$service->snapshot();ck($s['revision']===1&&$s['fields']['KSAN_PARSER_PROXY']['value']===''&&!str_contains(json_encode($s),'NEW-SECRET'),'revision changes and proxy secret masked');
ck($service->save($actor,['AI_API_KEY'=>['action'=>'set','value'=>'']],1)===[]&&file_get_contents($file)===$raw,'blank key does not overwrite or bump revision');
bad(fn()=>$service->save($actor,['OFFLINE'=>['action'=>'set','value'=>'1']],0),'stale form cannot overwrite newer settings','ADMIN_RECORD_CHANGED');
bad(fn()=>$service->save(['is_root'=>0],$change,1),'non-root cannot save','ADMIN_FORBIDDEN');
bad(fn()=>$service->save(['is_root'=>1,'blocked'=>1],$change,1),'blocked root cannot save','ADMIN_FORBIDDEN');
foreach([
 ['APP_KEY'=>['action'=>'set','value'=>'bad']],
 ['AI_API_KEY'=>['action'=>'set','value'=>['invalid']]],
 ['KSAN_PARSER_IMAGE_TIMEOUT'=>['action'=>'set','value'=>'0']],
 ['OFFLINE'=>['action'=>'set','value'=>'maybe']],
 ['AI_ENDPOINT'=>['action'=>'set','value'=>'https://user:password@model.example/v1/chat/completions']],
 ['AI_API_KEY'=>['action'=>'set','value'=>"secret\nlog"]],
 ['KSAN_PARSER_PROXY'=>['action'=>'set','value'=>'socks5h://user:pass@127.0.0.1:1080']],
 ['AI_PROVIDER'=>['action'=>'set','value'=>'compatible']],
 ['AI_ENDPOINT'=>['action'=>'set','value'=>'https://different.example/v1/chat/completions']],
 ['OFFLINE'=>['action'=>'execute','value'=>'1']],
]as $i=>$values){bad(fn()=>$service->save($actor,$values,1),'unsafe or unsupported edit '.$i);ck(file_get_contents($file)===$raw,'invalid edit leaves file unchanged '.$i);}
$service->save($actor,['AI_ENDPOINT'=>['action'=>'set','value'=>'https://different.example/v1/chat/completions'],'AI_API_KEY'=>['action'=>'clear']],1);
$service->apply();ck(config('ksan.ai.key')===''&&str_contains(config('ksan.ai.endpoint'),'different.example'),'new destination requires explicit key clearing or replacement');
$service->save($actor,['AI_ENDPOINT'=>['action'=>'reset'],'AI_API_KEY'=>['action'=>'set','value'=>'BASE-SECRET-DO-NOT-PRINT']],2);
$service->save($actor,['AI_API_KEY'=>['action'=>'reset'],'KSAN_PARSER_IMAGE_TIMEOUT'=>['action'=>'reset']],3);$service->apply();
ck(config('ksan.ai.key')==='BASE-SECRET-DO-NOT-PRINT'&&config('ksan-parser.image_timeout')===$base['ksan-parser']['image_timeout'],'reset restores original config baseline');
$service->save($actor,['KSAN_CAPTCHA_PROXY'=>['action'=>'clear']],4);$service->apply();ck(config('ksan-captcha.proxy')==='','explicit empty CAPTCHA proxy is not silently inherited');
ob_start();var_dump($service);$debug=ob_get_clean();ck(!str_contains($debug,'SECRET')&&!str_contains($debug,'socks5h'),'debug output hides secrets');
bad(fn()=>serialize($service),'settings service cannot be serialized','SETTINGS_NOT_SERIALIZABLE');
ck(SystemSettingsSchema::validate('KSAN_RANK_VIEWS_WEIGHT','0.03')===0.03,'decimal ranking weight remains fractional');
ck(SystemSettingsSchema::validate('KSAN_SEARCH_PAGE_SIZE','10')===10,'page size stored as integer');
ck(SystemSettingsSchema::validate('KSAN_METRICS_CACHE_TTL','0')===0,'zero disables persistent metric cache');
foreach([['KSAN_SEARCH_PAGE_SIZE','0'],['KSAN_SEARCH_PAGE_SIZE','51'],['KSAN_RANK_CLICKS_WEIGHT','1.1'],['KSAN_RANK_CLICKS_WEIGHT','NaN'],['KSAN_SEARCH_CANDIDATES','2001']]as [$field,$value])bad(fn()=>SystemSettingsSchema::validate($field,$value),'new search setting range '.$field.' '.$value);
$window=new SystemSettings($dir.'/window.json',$vault,$base);
$window->save($actor,['KSAN_PARSER_WINDOW_WIDTH'=>['action'=>'set','value'=>'1366'],'KSAN_PARSER_WINDOW_HEIGHT'=>['action'=>'set','value'=>'768']],0);$window->apply();
ck(config('ksan-parser.window_size')===[1366,768],'admin viewport dimensions update numeric config array');
$window->save($actor,['KSAN_PARSER_WINDOW_WIDTH'=>['action'=>'reset'],'KSAN_PARSER_WINDOW_HEIGHT'=>['action'=>'reset']],1);$window->apply();
ck(config('ksan-parser.window_size')===$base['ksan-parser']['window_size'],'viewport reset restores environment baseline');
$oldPool=$dir.'/old-pool.json';file_put_contents($oldPool,json_encode(['revision'=>3,'values'=>['KSAN_PARSER_BROWSERS'=>12]]));
$poolSettings=new SystemSettings($oldPool,$vault,$base);$poolSettings->apply();
ck($poolSettings->snapshot()['fields']['KSAN_PARSER_BROWSERS']['value']===5&&config('ksan-parser.max_browsers_per_marketplace')===5,'v23 accepts old 6–32 pool values without breaking bootstrap, clamps to five');
bad(fn()=>SystemSettingsSchema::validate('KSAN_PARSER_BROWSERS','6'),'admin cannot request sixth profile');
ck(SystemSettingsSchema::validate('KSAN_PARSER_LOGO_TIMEOUT','45')===45&&SystemSettingsSchema::validate('KSAN_PARSER_LOGO_CONNECT_TIMEOUT','10')===10,'independent logo transfer timeouts configurable');
$legacy=$dir.'/legacy.enc';file_put_contents($legacy,$vault->encrypt(json_encode(['revision'=>9,'values'=>['KSAN_RUCAPTCHA_KEY'=>'LEGACY-KEY']])));chmod($legacy,0600);
$migrated=new SystemSettings($dir.'/migrated.json',$vault,$base,$legacy);
ck($migrated->migrateLegacy()&&$migrated->snapshot(true)['revision']===9&&$migrated->snapshot(true)['fields']['KSAN_RUCAPTCHA_KEY']['value']==='LEGACY-KEY','legacy encrypted settings migrate without losing revision/key');
ck(!$migrated->migrateLegacy()&&is_file($legacy),'migration idempotent and retains original encrypted backup');
file_put_contents($file,'tampered');bad(fn()=>$service->snapshot(),'tampered encryption fails closed','SETTINGS_DECRYPT_FAILED');
unlink($file);symlink($dir.'/another',$file);bad(fn()=>$service->snapshot(),'symlink settings file rejected','SETTINGS_UNSAFE_PATH');
$provider=file_get_contents($root.'/app/Providers/KsanServiceProvider.php');ck(str_contains($provider,'CommandStarting::class')&&str_contains($provider,'RuntimeSettings::class')&&str_contains($provider,'JobProcessing::class'),'runtime hooks separate console config build and next job (source assertion, not Laravel integration)');
$controller=file_get_contents($root.'/app/Ksan/Admin/Controller.php');$start=strpos($controller,'public function saveSystemSettings');$section=substr($controller,$start,strpos($controller,'public function scanners',$start)-$start);
ck(str_contains($section,'RootAction::class')&&str_contains(file_get_contents($root.'/app/Ksan/Admin/RootAction.php'),'password_verify')&&!str_contains($section,'withInput(')&&str_contains($section,"['fields'=>\$fields]"),'settings controller confirms password and does not flash submitted secrets');
$report=['suite'=>'System settings v17','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'real sodium-backed Vault, private filesystem and config double; Laravel HTTP/Encrypter integration not run'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
