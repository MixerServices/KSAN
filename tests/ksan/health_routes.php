<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{LinkMonitor,MarketplaceDomains,Schema};
use App\Ksan\Admin\{Accounts,CatalogEditor,FieldError,ParserSettings};
use App\Ksan\Parser\{DomainProbe,Profiles,Proxy,ProbeRoutes,Registry,Settings,Vault};
use App\Ksan\Parser\Browser\DuskDriver;

$checks=0;
function verifyRoute(bool $ok,string $label): void
{
    global $checks;
    if(!$ok)throw new RuntimeException($label);
    $checks++;
}
foreach(['https://192.168.0.10:8088/login','https://[::1]:8443','HTTPS://[2001:db8::1]/'] as $url)
    verifyRoute(ProbeRoutes::unverifiedIp($url),'ip '.$url);
foreach(['https://192.168.0.10.test','https://example.test/127.0.0.1','http://127.0.0.1','https://999.1.1.1','https://localhost'] as $url)
    verifyRoute(!ProbeRoutes::unverifiedIp($url),'strict TLS '.$url);
verifyRoute(ProbeRoutes::onion('http://Example.ONION.:8080')&&!ProbeRoutes::onion('https://onion.example.test'),'onion boundary');
foreach([['available','offline','available'],['offline','available','available'],['protected','available','available'],
    ['protected','offline','protected'],['unknown','unknown','unknown'],['offline','offline','offline']] as [$a,$b,$expected]){
    $routes=['direct'=>['status'=>$a],'proxy'=>['status'=>$b]];
    foreach([$routes,array_reverse($routes)] as $pair)verifyRoute(ProbeRoutes::combine($pair)['status']===$expected,'route precedence');
}
$root=dirname(__DIR__,2);
$dir=sys_get_temp_dir().'/ksan-health-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');
$sql=file_get_contents($root.'/database/ksan/catalog.sql');
$db->pdo->exec($sql);
// Каталог 14 до переключателя, с уже существующими строками.
$db->pdo->exec('DROP TRIGGER endpoint_health_proxy_mode; ALTER TABLE parser_platform_settings DROP COLUMN proxy_enabled; ALTER TABLE platform_endpoint_health DROP COLUMN routes_json;');
foreach(['first','second']as $code){
    $id=$db->insert('platforms',['name'=>$code,'code'=>$code]);
    $db->insert('parser_platform_settings',['platform_id'=>$id,'enabled'=>1,'module'=>'bumerang','proxy'=>'socks5h://127.0.0.1:9100','updated_at'=>gmdate('c')]);
    $db->insert('platform_endpoints',['platform_id'=>$id,'status'=>'pending','parser_enabled'=>1,'visibility'=>'parser','url'=>'https://127.0.0.1:8443','label'=>$code]);
}
$rev=$db->value('SELECT revision FROM meta');
Schema::upgrade($db);
verifyRoute($db->value('SELECT revision FROM meta')===$rev,'migration keeps catalog revision');
verifyRoute((int)$db->value('SELECT SUM(proxy_enabled) FROM parser_platform_settings')===2,'legacy rows');
$conf=require $root.'/config/ksan-parser.php';$conf['root']=$dir.'/runtime';$conf['allow_direct']=false;
$actor=['is_root'=>1];
$editor=new CatalogEditor($db,new Accounts($db));
$form=new ParserSettings($editor,new Vault(fn($v)=>$v,fn($v)=>$v,'local'),new Registry($conf['modules']),new Profiles($conf['root']),$conf['root'],$conf);
$data=['module'=>'bumerang','enabled'=>'1'];
$etag=$form->etag(1);
try{$form->save($actor,1,$data+['proxy_enabled'=>['0']],'',$etag);throw new RuntimeException('unexpected flag');}
catch(FieldError){verifyRoute($form->etag(1)===$etag,'reject non-scalar input');}
$form->save($actor,1,$data+['proxy_enabled'=>'0'],'',$etag);
try{$form->save($actor,1,$data+['proxy_enabled'=>'1'],'',$etag);throw new RuntimeException('stale input');}
catch(RuntimeException $e){verifyRoute($e->getMessage()==='ADMIN_RECORD_CHANGED','etag');}
$form->save($actor,1,$data,'',$form->etag(1));
Schema::upgrade($db);
$row=$form->view($actor,1)['settings'];
verifyRoute((int)$row['proxy_enabled']===0&&$row['proxy']==='socks5h://127.0.0.1:9100','legacy form and re-upgrade keep settings');
$settings=new Settings($conf,null,null,$db);
verifyRoute(in_array('--no-proxy-server',DuskDriver::arguments($settings->platform('first'),$dir),true),'direct browser');
verifyRoute(in_array('--proxy-server=socks5://127.0.0.1:9100',DuskDriver::arguments($settings->platform('second'),$dir),true),'second platform unchanged');
$ok=ProbeRoutes::combine(['direct'=>DomainProbe::classify(200),'proxy'=>DomainProbe::classify(503)]);
$calls=0;
$domains=new MarketplaceDomains($db,$conf,function($url,Proxy $proxy)use(&$calls,$ok){
    verifyRoute($proxy->server===null,'browser route respected in preflight');
    $calls++;return $ok;
});
$domains->select(1);$domains->select(1);
verifyRoute($calls===1,'one fresh result');
$domains->browserUnavailable(1);
$health=$domains->health(1);
verifyRoute($health['status']==='available'&&$health['routes_json']===$ok['routes_json'],'browser result preserves both routes');
verifyRoute(count(ProbeRoutes::labels($health))===3,'admin shows both routes and IP notice');
$monitor=new LinkMonitor($db,$conf,function($urls,$config,$done)use($ok){
    foreach($urls as $key=>$url)$done($key,$ok);
});
$counts=$monitor->run($monitor->due(null,true));
verifyRoute($counts['requests']===1&&$counts['available']===2,'monitor deduplicates URL across platforms');
verifyRoute($monitor->due()===[],'monitor TTL');
$domains->select(1);verifyRoute($calls===1,'fresh monitor result reused');
$db->run("UPDATE platform_endpoint_health SET status='offline',reason='path_not_found' WHERE endpoint_id=1");
$domains->select(1);verifyRoute($calls===2,'negative root check does not suppress working login path');
$form->save($actor,1,$data+['proxy_enabled'=>'1'],'',$form->etag(1));
verifyRoute($domains->health(1)===null&&$domains->health(2)!==null,'mode switch invalidates only this platform');
verifyRoute($settings->platform('1')['proxy_object']->server==='socks5://127.0.0.1:9100','restored proxy');
verifyRoute($db->all('PRAGMA foreign_key_check')===[]&&$db->value('PRAGMA integrity_check')==='ok','SQLite integrity');
echo "health_routes: PASS ($checks)\n";
