<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{AccountPool,Lease,ParserException};
if ($argc!==6&&$argc!==7) { fwrite(STDERR,"Internal worker for parser_pool_concurrency.php\n"); exit(2); }
[$script,$dbPath,$root,$platform,$ready,$release]=$argv;
$settings=['root'=>$root,'platform_id'=>(int)$platform,'max_browsers_per_marketplace'=>5];
$configLock=null; $allocation=null;
try {
    $db=test_db($dbPath); $db->value('SELECT 1'); // Прогреть тестовый IPC до блокировки конфигурации.
    $configLock=Lease::configuration($root,(int)$platform,5000);
    $allocation=(new AccountPool($db))->acquire($settings,isset($argv[6])?(int)$argv[6]:null);
    $configLock->release(); $configLock=null;
    file_put_contents($ready,json_encode(['account_id'=>$allocation['account_id']]));
    $end=microtime(true)+12;
    while (!is_file($release) && microtime(true)<$end) { clearstatcache(); usleep(20000); }
    if (!is_file($release)) throw new ParserException('TEST_TIMEOUT','No release signal from test parent.');
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR,($e instanceof ParserException?$e->reason:get_class($e))."\n"); exit(1);
} finally { $configLock?->release(); ($allocation['lease']??null)?->release(); }
