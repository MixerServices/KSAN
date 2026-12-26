<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{ExchangeRates,FileCache,Text,CurrencyIntent,BalanceDisplay};
$checks=[];function c30(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)echo "FAIL $name\n";}
function reject30(callable $fn,string $name):void{try{$fn();c30(false,$name);}catch(Throwable){c30(true,$name);}}
$dir=sys_get_temp_dir().'/ksan-v30-rates-'.bin2hex(random_bytes(4));$cache=new FileCache($dir);$cfg=require dirname(__DIR__,2).'/config/ksan-currency.php';
$now=strtotime('2026-10-29 16:00:00 UTC');$values=['USD'=>1,'RUB'=>80,'BYN'=>3.2,'EUR'=>0.8,'UAH'=>40,'KZT'=>500,'BTC'=>0.00001,'USDT'=>1.002];
$coinbase=Text::json(['data'=>['currency'=>'USD','rates'=>$values]]);
$fiat=Text::json(['result'=>'success','base_code'=>'USD','rates'=>$values,'time_last_update_unix'=>$now-3600,'time_next_update_unix'=>$now+82800]);
$kraken=Text::json(['error'=>[],'result'=>['XXBTZUSD'=>['c'=>['100000','0.1']],'USDTZUSD'=>['c'=>['1.001','100']]]]);
$mode='ok';$calls=[];$fetch=function($url)use(&$calls,&$mode,$coinbase,$fiat,$kraken){$calls[]=$url;if($mode==='fail'||($mode!=='ok'&&str_contains($url,'coinbase')))throw new RuntimeException('fixture-network-failure');return match($url){ExchangeRates::URLS['coinbase']=>$coinbase,ExchangeRates::URLS['fiat_fallback']=>$fiat,ExchangeRates::URLS['crypto_fallback']=>$kraken,default=>throw new RuntimeException('unexpected source')};};
$clock=function()use(&$now){return $now;};$rates=new ExchangeRates($cache,$cfg,$fetch,$clock);
$cache->put('exchange-rates-v29',['groups'=>['fiat'=>['rates'=>$values,'source'=>'ЦБ РФ','received_at'=>$now,'as_of'=>'2026-10-29']]],86400);
c30($rates->quote('USD','RUB')===null&&count($calls)===0,'legacy CBR cache is not used or fetched');
$s=$rates->refresh();c30(count($calls)===1&&$calls[0]===ExchangeRates::URLS['coinbase'],'one Coinbase HTTP request updates both groups');
c30($s['groups']['fiat']['source']==='Coinbase'&&$s['groups']['crypto']['source']==='Coinbase','primary source is not a central bank');
foreach(ExchangeRates::CURRENCIES as $from)foreach(ExchangeRates::CURRENCIES as $to){$expected=12.5*$values[$to]/$values[$from];$q=$rates->quote($from,$to,12.5);c30($q!==null&&abs($q['value']-$expected)<=max(1e-9,abs($expected)*1e-12),"cross $from → $to");}
c30(count($calls)===1,'all cross-rates read cache only');$rates->refresh();c30(count($calls)===1,'scheduler refresh throttled under ten minutes');
c30(ExchangeRates::format(12345.678,'RUB')==='12 345,68'&&ExchangeRates::format(.000012345,'BTC')==='0,00001235','precision and grouping');
foreach([['USD','RUB',-1],['USD','RUB',INF],['BAD','RUB',1],['USD','RUB',1e13]]as $args)c30($rates->quote(...$args)===null,'invalid conversion rejected');
$mode='fallback';$now+=600;$s=$rates->refresh();c30(count($calls)===4,'primary failure triggers one request per fallback');
c30($s['groups']['fiat']['source']==='ExchangeRate-API'&&$s['groups']['crypto']['source']==='Kraken','independent provider fallback sources');
$q=$rates->quote('BTC','RUB');c30(abs($q['value']-8000000)<.001&&!$q['stale']&&str_contains($q['updated'],'Дневная котировка'),'mixed-source conversion and true daily date');
c30(abs($rates->quote('USDT','USD')['value']-1.001)<1e-12,'Kraken USD prices inverted into base USD units');
c30($q['attributions']===[['label'=>'Rates By Exchange Rate API','url'=>'https://www.exchangerate-api.com']],'required provider attribution uses fixed trusted URL');
$rates->refresh(true);c30(count(array_filter($calls,fn($u)=>$u===ExchangeRates::URLS['fiat_fallback']))===1,'force does not hammer daily fallback');
$intent=new CurrencyIntent($rates,$cfg);$result=$intent->result($intent->resolve('курсы валют'));c30(count($result['currency_rows'])===7&&count($result['paragraphs'])===7&&$result['currency_layout'],'structured table retains text for history/API');
c30(count($result['rate_attributions'])===1,'currency table deduplicates attribution');
$custom=$cfg;$custom['answer_template']='Котировка: {value} {to}';$result=(new CurrencyIntent($rates,$custom))->result(['from'=>'USD','to'=>'RUB','amount'=>1]);c30(!$result['currency_layout']&&str_contains($result['paragraphs'][0]['text'],'ExchangeRate-API')&&str_contains($result['paragraphs'][0]['text'],'UTC'),'custom template kept with mandatory source/time');
$rows=BalanceDisplay::rows(['id'=>'ai','values'=>[['unit'=>'USD','amount'=>-12.345],['unit'=>'DIEM','amount'=>7.678]]],$rates);c30($rows[1]['amount']==='-987,60'&&$rows[1]['unit']==='₽'&&count($rows[1]['attributions'])===1,'negative Venice RUB and attribution');
c30($rows[0]['unit']==='USDT'&&$rows[2]['amount']==='7,68'&&$rows[2]['unit']==='DIEM','USDT two decimals; DIEM remains separate');
$mode='fail';$now+=601;$rates->refresh();c30($rates->quote('BTC','RUB')['stale'],'crypto failure retains last result, marked stale');
// Fiat daily fallback remains legitimately valid until its own next publication.
c30(!$rates->quote('USD','RUB')['stale'],'valid daily fallback not mislabeled as a failed ten-minute quote');
$now+=2*86400;$rates->refresh();c30($rates->quote('USD','RUB')['stale'],'expired daily fallback is stale after failed retrieval');
$before=count($calls);$rates->refresh(true);c30(count($calls)===$before+2,'failed daily fallback attempts limited to one per hour');
$now+=8*86400;c30($rates->quote('USD','RUB')===null&&$rates->quote('BTC','USD')===null,'aged data is unavailable, never zero');
foreach([null,0,-1,'NaN','1e999',true,[],1e16]as $bad){$v=$values;$v['RUB']=$bad;reject30(fn()=>ExchangeRates::parseCoinbase(Text::json(['data'=>['currency'=>'USD','rates'=>$v]]),'fiat'),'invalid numeric data rejected');}
reject30(fn()=>ExchangeRates::parseCoinbase('{'), 'malformed JSON rejected');
reject30(fn()=>ExchangeRates::parseCoinbase('{"data":{"currency":"EUR","rates":{}}}'),'wrong base rejected');
reject30(fn()=>ExchangeRates::parseKraken('{"error":["EGeneral:failure"],"result":{}}'),'Kraken payload error rejected');
$bad=json_decode($fiat,true);$bad['time_next_update_unix']=$bad['time_last_update_unix'];reject30(fn()=>ExchangeRates::parseExchangeRateApi(Text::json($bad)),'nonincreasing provider time rejected');
$future=$now+86400;$futureBody=Text::json(['result'=>'success','base_code'=>'USD','rates'=>$values,'time_last_update_unix'=>$future,'time_next_update_unix'=>$future+86400]);
$futureRates=new ExchangeRates(new FileCache($dir.'/future'),$cfg,fn($url)=>$url===ExchangeRates::URLS['fiat_fallback']?$futureBody:throw new RuntimeException('offline'),$clock);$futureRates->refresh();c30($futureRates->quote('USD','RUB')===null,'future-dated provider snapshot rejected');
$before=count($calls);$off=new ExchangeRates($cache,['enabled'=>false],$fetch,$clock);c30(!empty($off->refresh(true)['disabled'])&&count($calls)===$before,'disabled service makes no HTTP');
c30(!str_contains(implode(' ',ExchangeRates::URLS),'cbr'),'no CBR endpoint remains');
$failed=count(array_filter($checks,fn($x)=>!$x['passed']));echo Text::json(['checks'=>count($checks),'failed'=>$failed,'tests'=>$checks,'scope'=>'production rate parsers, quotes, fixtures, cache; injected HTTP not live network'])."\n";exit($failed?1:0);
