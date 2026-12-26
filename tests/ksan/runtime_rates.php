<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Db,Schema,RateSnapshot,ExchangeRates,FileCache,CurrencyIntent,Text};
use App\Ksan\Parser\{SyncStore,ParserException,QueuePolicy};
use App\Ksan\Parser\Browser\BrowserFailure;
$checks=[];function check32(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
function raises32(callable $f,string $reason,string $name):void{try{$f();check32(false,$name);}catch(Throwable $e){check32(($e instanceof ParserException?$e->reason:$e->getMessage())===$reason,$name);}}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v32-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
$state=test_db($dir.'/state.sqlite');$state->pdo->exec(file_get_contents($root.'/database/ksan/state.sql'));
$cfg=require $root.'/config/ksan-currency.php';$now=time();$calls=0;$fail=false;
$values=['USD'=>1,'RUB'=>80,'BYN'=>3.2,'EUR'=>.8,'UAH'=>40,'KZT'=>500,'BTC'=>.00001,'USDT'=>1.002];
$fetch=function($url)use(&$calls,&$fail,$values){$calls++;if($fail)throw new RuntimeException('network fixture');return Text::json(['data'=>['currency'=>'USD','rates'=>$values]]);};
$store=new RateSnapshot($state);$rates=new ExchangeRates(new FileCache($dir.'/cli-cache'),$cfg,$fetch,fn()=>$now,$store);
check32($rates->quote('USD','RUB')===null,'no initial rate is fabricated');$s=$rates->refresh(true);
check32($rates->storage()==='state_database'&&$s['groups']['fiat']['rates']['RUB']==80,'refresh writes durable shared state DB');
$webState=test_db($dir.'/state.sqlite');$webRates=new ExchangeRates(new FileCache($dir.'/different-fpm-cache'),$cfg,fn()=>throw new RuntimeException('web must not fetch'),fn()=>$now,new RateSnapshot($webState));
foreach(ExchangeRates::CURRENCIES as $a)foreach(ExchangeRates::CURRENCIES as $b){$q=$webRates->quote($a,$b);$expected=$values[$b]/$values[$a];check32($q!==null&&abs($q['value']-$expected)<max(1e-8,abs($expected)*1e-12),"separate connection reads $a/$b");}
check32($calls===1,'web reads all pairs without network or shared file cache');
$token=$store->lock();check32(is_string($token)&&$token!==''&&(new RateSnapshot($webState))->lock()===null,'DB refresh lease is exclusive across independent connections');
raises32(fn()=>$store->write($s,'obsolete-token'),'RATES_STORAGE_LEASE_LOST','stale writer cannot overwrite rates');$store->unlock('other-token');check32((new RateSnapshot($webState))->lock()===null,'foreign token cannot release lease');$store->unlock($token);
$again=(new RateSnapshot($webState))->lock();check32(is_string($again),'lease released by owning updater');(new RateSnapshot($webState))->unlock($again);
$state->run('UPDATE exchange_rate_snapshots SET lock_owner=?,lock_until=?',['crashed',time()-1]);$again=$store->lock();check32(is_string($again),'crashed updater expires');$store->unlock($again);
$intent=new CurrencyIntent($webRates,$cfg);
foreach(['все курсы валют'=>'RUB','покажи все курсы валют'=>'RUB','курсы валют по отношению к доллару'=>'USD','все курсы валют в евро'=>'EUR','подскажи курсы к рублю'=>'RUB','покажи курсы относительно тенге'=>'KZT']as $phrase=>$to){$r=$intent->resolve($phrase);check32(!empty($r['table'])&&$r['to']===$to,"table phrase: $phrase");if($r){$o=$intent->result($r);check32(count($o['currency_rows'])===7&&!array_filter($o['currency_rows'],fn($x)=>!empty($x['missing'])),'all table rows readable: '.$phrase);}}
foreach(['доллар к рублю'=>['USD','RUB'],'курс евро к рублю'=>['EUR','RUB'],'курс биткойна к рублю'=>['BTC','RUB'],'подскажи курс доллара'=>['USD','RUB'],'100 usd в евро'=>['USD','EUR']]as $phrase=>$pair){$r=$intent->resolve($phrase);check32($r&&$r['from']===$pair[0]&&$r['to']===$pair[1]&&!$r['table'],'pair phrase: '.$phrase);}
$r=$intent->resolve('а в евро',$intent->resolve('все курсы валют'));check32($r['table']&&$r['to']==='EUR','followup changes quote currency without losing table');
check32($intent->resolve('найди магазин Доллар')===null,'currency matching does not hijack shop search');
$fail=true;$rates=new ExchangeRates(new FileCache($dir.'/cli-cache'),$cfg,$fetch,fn()=>$now+700,$store);$rates->refresh(true);$q=$rates->quote('USD','RUB');check32($q&&$q['value']==80&&$q['stale'],'upstream failure retains last rate and marks stale');
$defaults=require $root.'/config/ksan-parser.php';check32($defaults['max_challenge_attempts']===50&&$defaults['max_login_attempts']===50&&$defaults['captcha_padding']===5,'defaults: 50 CAPTCHA/login attempts and 5 px');
check32(\App\Ksan\Admin\SystemSettingsSchema::validate('KSAN_PARSER_CHALLENGE_ATTEMPTS','50')===50,'admin accepts 50 attempts');
foreach(['net::ERR_NAME_NOT_RESOLVED'=>'DOMAIN_UNAVAILABLE','net::ERR_CONNECTION_TIMED_OUT'=>'DOMAIN_UNAVAILABLE','net::ERR_PROXY_CONNECTION_FAILED'=>'PROXY_UNAVAILABLE','invalid session id'=>'BROWSER_CRASHED','tab crashed'=>'BROWSER_CRASHED','disconnected: not connected to DevTools'=>'BROWSER_CRASHED','unknown error'=>'BROWSER_COMMAND']as $message=>$code){$e=BrowserFailure::classify(new RuntimeException($message.' secret-password'));check32($e->reason===$code&&!str_contains($e->getMessage(),'secret-password'),'safe error classification: '.$code);}
raises32(fn()=>BrowserFailure::checkHealth(['uri'=>'chrome-error://chromewebdata/','code'=>'ERR_NAME_NOT_RESOLVED']),'DOMAIN_UNAVAILABLE','Chrome internal error page is not an account rejection');
BrowserFailure::checkHealth(['uri'=>'https://fixture.example/stores','code'=>'']);check32(true,'normal document does not imply failure');
check32(!BrowserFailure::recoverable('AUTH_ORIGIN_CHANGED')&&!BrowserFailure::recoverable('CANCELLED')&&!BrowserFailure::recoverable('AUTH_REJECTED'),'no recovery bypass for origin, stop or refused credentials');
$report=['suite'=>'v37 durable rates and browser failure classification','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'production classes + separate SQLite connections via bridge; API responses injected; no live user server'];echo Text::json($report)."\n";exit($report['failed']?1:0);
