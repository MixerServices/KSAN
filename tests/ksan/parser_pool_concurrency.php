<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{AccountPool,Lease,ParserException};
$base=dirname(__DIR__,2); $dir=sys_get_temp_dir().'/ksan-parser-pool-'.bin2hex(random_bytes(6)); mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite'); $db->pdo->exec(file_get_contents($base.'/database/ksan/catalog.sql'));
$p=$db->insert('platforms',['code'=>'pool-test','name'=>'Pool fixture']);
for ($i=0;$i<5;$i++) $db->insert('parser_accounts',['platform_id'=>$p,'login_hash'=>'fixture-'.$i,'login_encrypted'=>'test-only-not-a-secret','password_encrypted'=>'test-only-not-a-secret','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]);
$checks=[]; $workers=[]; $diagnostics=[];
function pc(bool $v,string $name): void { global $checks; $checks[]=['name'=>$name,'passed'=>$v]; }
try {
    for ($i=0;$i<5;$i++) {
        $proc=proc_open([PHP_BINARY,__DIR__.'/parser_pool_worker.php',$dir.'/catalog.sqlite',$dir.'/runtime',(string)$p,$dir.'/ready-'.$i,$dir.'/release'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        fclose($pipes[0]); $workers[]=[$proc,$pipes];
    }
    $end=microtime(true)+8;
    do { clearstatcache(); $ready=glob($dir.'/ready-*'); if (count($ready)===5) break; usleep(20000); } while (microtime(true)<$end);
    pc(count($ready)===5,'five PHP processes allocate concurrently');
    $ids=[]; foreach ($ready as $path) $ids[]=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR)['account_id'];
    pc(count(array_unique($ids))===5,'each process holds a different account profile');
    try { $x=(new AccountPool($db))->acquire(['root'=>$dir.'/runtime','platform_id'=>$p,'max_browsers_per_marketplace'=>5],null); $x['lease']->release(); pc(false,'sixth process cannot reuse occupied account'); }
    catch (ParserException $e) { pc($e->reason==='NO_FREE_ACCOUNTS','sixth process cannot reuse occupied account'); }
} finally {
    file_put_contents($dir.'/release','done');
    foreach ($workers as $i=>[$proc,$pipes]) {
        $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
        $code=proc_close($proc);$diagnostics[]=['worker'=>$i,'exit'=>$code,'stdout'=>$out,'stderr'=>$err];
        pc($code===0 && $err==='' && $out==='','worker '.$i.' released lock cleanly');
    }
}
$x=(new AccountPool($db))->acquire(['root'=>$dir.'/runtime','platform_id'=>$p,'max_browsers_per_marketplace'=>5],null); pc(in_array($x['account_id'],$ids,true),'profiles available again after all workers exit'); $x['lease']->release();
$report=['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'directory'=>$dir,'worker_diagnostics'=>$diagnostics];
file_put_contents($dir.'/report.json',json_encode($report,JSON_PRETTY_PRINT));
echo json_encode($report,JSON_PRETTY_PRINT)."\n"; exit($report['failed']?1:0);
