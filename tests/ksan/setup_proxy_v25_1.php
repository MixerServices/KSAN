<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/app/Ksan/Setup/Environment.php';
use App\Ksan\Setup\Environment;

$names=['http_proxy','https_proxy','all_proxy','HTTP_PROXY','HTTPS_PROXY','ALL_PROXY','no_proxy','NO_PROXY','KSAN_PARSER_PROXY','AI_PROXY'];
$original=[];
foreach ($names as $name) $original[$name]=[
    'process'=>getenv($name),
    'env_exists'=>array_key_exists($name,$_ENV),'env'=>$_ENV[$name]??null,
    'server_exists'=>array_key_exists($name,$_SERVER),'server'=>$_SERVER[$name]??null,
];
$checks=[];
function ck(bool $condition,string $label):void {
    global $checks;
    $checks[]=['name'=>$label,'passed'=>$condition];
    if (!$condition) fwrite(STDERR,'FAIL: '.$label."\n");
}
function clearProxies():void {
    global $names;
    foreach ($names as $name) {putenv($name);unset($_ENV[$name],$_SERVER[$name]);}
}
try {
    clearProxies();
    ck(Environment::normalizeSetupProxies()===[],'Absent proxy is left absent (no invented default)');
    ck(getenv('HTTPS_PROXY')===false,'No HTTPS proxy is invented');
    foreach (array_slice($names,0,6) as $index=>$name) {
        $url='socks://user:p%40ss@127.0.0.1:'.(9050+$index);
        putenv($name.'='.$url);$_ENV[$name]=$url;$_SERVER[$name]=$url;
    }
    putenv('NO_PROXY=localhost,127.0.0.1');$_ENV['NO_PROXY']='example.test';
    putenv('KSAN_PARSER_PROXY=socks://127.0.0.1:9060');
    $changed=Environment::normalizeSetupProxies();
    ck($changed===array_slice($names,0,6),'All six upper/lowercase standard proxy names are reported exactly once');
    foreach (array_slice($names,0,6) as $index=>$name) {
        $expected='socks5h://user:p%40ss@127.0.0.1:'.(9050+$index);
        ck(getenv($name)===$expected,$name.': credentials, address and port survive in process environment');
        ck($_ENV[$name]===$expected,$name.': dotenv environment normalized');
        ck($_SERVER[$name]===$expected,$name.': server environment normalized');
    }
    ck(getenv('NO_PROXY')==='localhost,127.0.0.1'&&$_ENV['NO_PROXY']==='example.test','NO_PROXY exclusions and source precedence remain unchanged');
    ck(getenv('KSAN_PARSER_PROXY')==='socks://127.0.0.1:9060','Marketplace/application proxy settings are not rewritten');
    ck(Environment::normalizeSetupProxies()===[],'Normalization is idempotent');
    $notice=Environment::setupProxyNotice($changed);
    ck(!str_contains($notice,'p%40ss')&&!str_contains($notice,'127.0.0.1')&&!str_contains($notice,'user:'),'Notice reveals variable names, never credentials or addresses');
    $pipes=[];
    $process=proc_open([PHP_BINARY,'-r','echo getenv("HTTPS_PROXY");'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start subprocess test');
    fclose($pipes[0]);$stdout=stream_get_contents($pipes[1]);$stderr=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);
    ck($code===0&&$stdout==='socks5h://user:p%40ss@127.0.0.1:9054'&&$stderr==='','Real PHP subprocess inherits corrected HTTPS proxy');
    foreach (['socks5h://127.0.0.1:9050','socks5://127.0.0.1:9050','socks4a://127.0.0.1:9050','socks4://127.0.0.1:9050','https://proxy.example:443','http://proxy.example:8080','','127.0.0.1:8080','unsupported://127.0.0.1:90'] as $value) {
        clearProxies();putenv('HTTPS_PROXY='.$value);$_ENV['HTTPS_PROXY']=$value;$_SERVER['HTTPS_PROXY']=$value;
        ck(Environment::normalizeSetupProxies()===[]&&getenv('HTTPS_PROXY')===$value&&$_ENV['HTTPS_PROXY']===$value&&$_SERVER['HTTPS_PROXY']===$value,'Non-alias remains untouched: '.($value===''?'empty':strtok($value,':')));
    }
    clearProxies();putenv('HTTPS_PROXY=SoCkS://name:p%3Ass@[::1]:9055');
    ck(Environment::normalizeSetupProxies()===['HTTPS_PROXY']&&getenv('HTTPS_PROXY')==='socks5h://name:p%3Ass@[::1]:9055','Case-insensitive alias, encoded password and IPv6 preserved');
    clearProxies();$_ENV['HTTPS_PROXY']='socks://dotenv.example:9057';$_SERVER['HTTPS_PROXY']='socks://server.example:9058';
    ck(Environment::normalizeSetupProxies()===['HTTPS_PROXY'],'Array-only dotenv/server sources are recognized');
    ck(getenv('HTTPS_PROXY')===false&&$_ENV['HTTPS_PROXY']==='socks5h://dotenv.example:9057'&&$_SERVER['HTTPS_PROXY']==='socks5h://server.example:9058','Array-only sources keep independent values and do not invent process exports');
    clearProxies();putenv('HTTPS_PROXY=socks://process.example:9050');$_ENV['HTTPS_PROXY']='https://env.example:443';$_SERVER['HTTPS_PROXY']='socks://server.example:9051';
    Environment::normalizeSetupProxies();
    ck(getenv('HTTPS_PROXY')==='socks5h://process.example:9050'&&$_ENV['HTTPS_PROXY']==='https://env.example:443'&&$_SERVER['HTTPS_PROXY']==='socks5h://server.example:9051','Conflicting sources retain distinct authority and scheme precedence');
    $root=dirname(__DIR__,2);
    $bootstrap=file_get_contents($root.'/app/Ksan/Setup/Bootstrap.php');
    $deployment=file_get_contents($root.'/app/Ksan/Setup/Deployment.php');
    ck(strpos($bootstrap,'normalizeSetupProxies')<strpos($bootstrap,"self::composer(\$root)"),'Standalone installer fixes aliases before Composer starts');
    ck(strpos($deployment,'normalizeSetupProxies')<strpos($deployment,"\$this->command->option('apply')"),'Deployment fixes aliases for both parent orchestration and internal apply');
    ck(str_contains($deployment,'загрузчик использует системные HTTP(S)/ALL_PROXY'),'ChromeDriver stage explains its proxy source');
} finally {
    foreach ($original as $name=>$value) {
        if ($value['process']===false) putenv($name); else putenv($name.'='.$value['process']);
        if ($value['env_exists']) $_ENV[$name]=$value['env']; else unset($_ENV[$name]);
        if ($value['server_exists']) $_SERVER[$name]=$value['server']; else unset($_SERVER[$name]);
    }
}
$failed=count(array_filter($checks,fn($check)=>!$check['passed']));
echo json_encode(['checks'=>count($checks),'failed'=>$failed,'tests'=>$checks,'scope'=>'CLI environment and real PHP child process; no external proxy, native cURL or installed Laravel'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";
exit($failed===0?0:1);
