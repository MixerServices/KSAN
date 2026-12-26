<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Parser\Jobs\{SyncWorkerJob,RunParserJob};
final class SyncDispatcher
{
    public function __construct(private Settings $settings,private SyncStore $tasks){}
    public function start(string $platform,string $mode='full',int $workers=5,bool $resume=false,bool $dispatch=true,?string $store=null): array
    {
        $s=$this->settings->platform($platform);$workers=max(1,min(5,$workers,(int)$s['max_browsers_per_marketplace']));
        $enabled=(int)$this->settings->catalog()->value('SELECT COUNT(*) FROM parser_accounts WHERE platform_id=? AND enabled=1',[$s['platform_id']]);
        if(!$enabled)throw new ParserException('NO_ACCOUNTS','Добавьте и включите аккаунты сканера.');$workers=min($workers,$enabled);
        $connection=(string)config('ksan-parser.queue_connection');$q=config('queue.connections.'.$connection);
        $timeout=RunParserJob::timeoutFor($s,0,'sellers.sync');
        if($dispatch)QueuePolicy::assertSafe($connection,$q,$timeout);
        if($resume){$current=$this->tasks->latest((int)$s['platform_id']);if(!$current||!in_array($current['status'],['queued','running'],true))throw new ParserException('SYNC_NOT_ACTIVE','Нет незавершённого запуска. Выберите режим без --resume.');$mode=$current['mode'];$store=$this->tasks->productScope((int)$current['id']);}
        $run=$this->tasks->start((int)$s['platform_id'],$mode,$workers,$store);
        if(!$dispatch||(!$run['created']&&!$resume))return $run+['dispatched'=>0];
        $sent=0;
        try{for($i=0;$i<$workers;$i++){
            $job=(new SyncWorkerJob((int)$run['id'],(int)$s['platform_id'],$timeout))->onConnection($connection)->onQueue((string)config('ksan-parser.queue'));
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($job);$sent++;
        }}catch(\Throwable){throw new ParserException('SYNC_DISPATCH','Очередь не приняла всех работников. Задания сохранены; нажмите «Продолжить» после восстановления очереди.');}
        return $run+['dispatched'=>$sent];
    }
}
