<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,LinkMonitor,MarketplaceDomains,Catalog,Text};
use App\Ksan\Parser\{ParserException,ConcurrentLinkProbe};
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-links21-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$checks=[];function l21(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");}
$p=$db->insert('platforms',['code'=>'link21','name'=>'Links','status'=>'published']);
$p2=$db->insert('platforms',['code'=>'link22','name'=>'Other','status'=>'published']);
function endpoint21(string $url,array $extra=[]):int{global $db,$p;return $db->insert('platform_endpoints',$extra+['platform_id'=>$p,'label'=>$url,'url'=>$url,'status'=>'published']);}
$id=endpoint21('https://market.test/path');$dup=endpoint21('https://market.test/path');$manual=endpoint21('https://manual.test',['check_enabled'=>0]);
$other=endpoint21('https://other.test',['platform_id'=>$p2]);$hidden=endpoint21('https://hidden.test',['status'=>'hidden','availability_status'=>'offline']);
$now=time();$config=['root'=>$dir.'/runtime','link_interval'=>600,'link_dead_interval'=>1800,'link_dead_after'=>1200,'link_ttl'=>900];
$response=['status'=>'offline','reason'=>'server_error','http_code'=>522,'latency_ms'=>110,'proxy_port'=>9060,'probe_attempts'=>11];$calls=0;$sent=[];
$transport=function($urls,$c,$done,$stop)use(&$response,&$calls,&$sent){$calls++;$sent=$urls;foreach($urls as $key=>$url)$done($key,$response);};
$clock=function()use(&$now){return $now;};$service=new LinkMonitor($db,$config,$transport,$clock);$catalog=new Catalog($db,require $root.'/config/ksan.php');
l21(count($service->due())===4,'all marketplaces including public-only and manually disabled/hidden links checked when flag enabled');
l21(count($service->due($p))===3,'optional marketplace filter');
l21($catalog->redirect('m:'.$id)===null&&$catalog->redirect('m:'.$manual)==='https://manual.test','unchecked monitored public link hidden; explicit opt-out retains manual regime');
$stats=$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));
l21($stats['links']===4&&$stats['requests']===3&&count($sent)===3,'duplicate full URLs share one probe, every record updated');
l21($h['status']==='offline'&&(int)$h['unavailable_since']===$now&&$h['dead_at']===null,'first failure starts outage, not immediate death');
l21((int)$h['retry_after']===$now+600&&(int)$h['proxy_port']===9060&&(int)$h['probe_attempts']===11,'regular retry ten minutes plus port diagnostics');
l21($service->due()===[],'fresh offline result not rechecked every scheduler tick');
$first=$now;$now+=599;l21($service->due()===[],'not due one second before interval');$now++;l21(count($service->due())===4,'due at ten-minute deadline');
$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));
l21((int)$h['unavailable_since']===$first&&$h['dead_at']===null,'second failure keeps continuous outage start');
$now+=600;$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));$death=$now;
l21((int)$h['dead_at']===$death&&(int)$h['retry_after']===$death+1800,'crossing configured outage duration marks dead; first retry thirty minutes from death');
l21(str_contains(MarketplaceDomains::statusText($h),'Мёртвая'),'human-readable dead status');
$now+=1799;l21($service->due()===[],'dead link not checked before thirty minutes');$now++;l21(count($service->due())===4,'dead link due thirty minutes from death');
$response=['status'=>'available','reason'=>'http_ok','http_code'=>200,'latency_ms'=>10,'proxy_port'=>9051,'probe_attempts'=>2];$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));
l21($h['status']==='available'&&$h['dead_at']===null&&$h['unavailable_since']===null&&(int)$h['failures']===0,'successful check resurrects and clears outage counters');
l21((int)$h['retry_after']===$now+600,'resurrected link back on ten-minute interval');
l21($catalog->redirect('m:'.$id)==='https://market.test/path','fresh available monitored URL public');
l21($db->value('SELECT availability_status FROM platform_endpoints WHERE id=?',[$hidden])==='offline'&&$catalog->redirect('m:'.$hidden)===null,'monitor never reenables manually disabled or hidden records');
$service->request($id);l21(count($service->due())===1,'manual button bypasses regular deadline');
// New request while an older probe runs must not be lost.
$raceTransport=function($urls,$c,$done,$stop)use($service,$id,$response,&$now){$now++;$service->request($id);foreach($urls as $key=>$url)$done($key,$response);};
(new LinkMonitor($db,$config,$raceTransport,$clock))->run($service->due());l21(count($service->due())===1,'manual request made during a probe remains queued');
$service->run($service->due());l21($service->due()===[],'requested probe clears exactly its own request');
// Local SOCKS pool outage is unknown, not a proven remote outage.
$now+=600;$response=['status'=>'unknown','reason'=>'proxy_pool_unavailable','http_code'=>null,'latency_ms'=>50,'proxy_port'=>9060,'probe_attempts'=>11];$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));
l21($h['status']==='unknown'&&$h['dead_at']===null&&$h['unavailable_since']===null,'refused local pool does not mark every site dead');
l21($catalog->redirect('m:'.$id)===null,'unknown availability is not published as success');
// Terminal HTTP codes vs accessible access checks.
$now+=600;$response=['status'=>'protected','reason'=>'access_check','http_code'=>403];$service->run($service->due());$h=$service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]));
l21($h['status']==='protected'&&$h['dead_at']===null&&$h['unavailable_since']===null,'Cloudflare/auth response not a dead domain');
l21($catalog->redirect('m:'.$id)===null,'protected response stays hidden from public links');
$db->run('UPDATE platform_endpoints SET check_enabled=0 WHERE id=?',[$id]);l21($service->health($db->one('SELECT * FROM platform_endpoints WHERE id=?',[$id]))===null,'flag change invalidates old operational result');
try{$service->request($id);l21(false,'manual check disabled flag');}catch(ParserException $e){l21($e->reason==='LINK_CHECK_DISABLED','manual button explains disabled flag');}
// Never commit result to a changed URL.
$race=function($urls,$c,$done,$stop)use($db,$dup){$db->run('UPDATE platform_endpoints SET url=? WHERE id=?',['https://changed.test',$dup]);foreach($urls as $k=>$url)$done($k,['status'=>'available','reason'=>'http_ok','http_code'=>200]);};
$stats=(new LinkMonitor($db,$config,$race,$clock))->run([$db->one('SELECT * FROM platform_endpoints WHERE id=?',[$dup])]);
l21($stats['unknown']===1&&!$db->value('SELECT 1 FROM platform_endpoint_health WHERE endpoint_id=?',[$dup]),'stale response discarded when URL changed during probe');
// No old 20/200 endpoint ceiling; no parser settings required.
for($i=0;$i<205;$i++)endpoint21('https://many'.$i.'.test');l21(count($service->due(null,true))===208,'force includes all enabled links beyond former batch caps');
l21(count($service->due(null,true,7))===7,'explicit CLI limit remains optional');
$rev=$db->value('SELECT revision FROM meta');Schema::upgrade($db);l21($db->value('SELECT revision FROM meta')===$rev&&(int)$db->value('SELECT schema_version FROM meta')===\App\Ksan\Schema::CURRENT,'current schema upgrade idempotent');
l21($db->all('PRAGMA foreign_key_check')===[],'foreign keys preserved');
try{ConcurrentLinkProbe::options(['link_proxy_first'=>9060,'link_proxy_last'=>9050]);l21(false,'bad port range');}catch(ParserException $e){l21($e->reason==='LINK_PROXY_PORTS','descending proxy range rejected');}
try{ConcurrentLinkProbe::options(['link_proxy_first'=>9050,'link_proxy_last'=>9100]);l21(false,'overlarge range');}catch(ParserException $e){l21($e->reason==='LINK_PROXY_PORTS','bounded proxy range');}
$report=['suite'=>'Link monitoring v21','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($v)=>!$v['passed'])),'tests'=>$checks,'scope'=>'Production SQL/policy; injected batch transport/clock; no native network'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
