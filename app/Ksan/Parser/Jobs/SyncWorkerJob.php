<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Jobs;
use App\Ksan\Parser\{Runner,Settings,SyncStore,ParserException};
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Bus\Queueable;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\{InteractsWithQueue,SerializesModels};
final class SyncWorkerJob implements ShouldQueue
{
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public int $tries=0;public int $maxExceptions=1;public bool $failOnTimeout=true;public int $waitUntil;
    public function __construct(public int $runId,public int $platform,public int $timeout){$this->waitUntil=time()+1800;}
    public function retryUntil(): \DateTimeImmutable {return (new \DateTimeImmutable())->setTimestamp($this->waitUntil+$this->timeout);}
    public function handle(Runner $runner,Settings $settings,SyncStore $tasks): void
    {
        $run=$tasks->run($this->runId);if(!$run||!in_array($run['status'],['queued','running'],true))return;
        $s=$settings->platform((string)$this->platform);
        if($this->timeout<RunParserJob::timeoutFor($s,0,'sellers.sync'))throw new ParserException('QUEUE_TIMEOUT_CHANGED','Изменились тайм-ауты; создайте новых работников кнопкой «Продолжить».');
        $headless=(bool)config('ksan-parser.headless',true);
        $runId=$this->runId;$platformId=$this->platform;
        $event=static fn(string $name,array $data)=>\App\Ksan\Parser\BrowserEventLogger::write($name,$data+['run_id'=>$runId,'platform_id'=>$platformId,'headless'=>$headless]);
        if($run['mode']==='accounts'){
            $out=(new \App\Ksan\Parser\AccountCheckWorker($runner,$tasks))->run($this->runId,['headless'=>$headless],$event,stop:static fn():bool=>app()->bound('queue.worker')&&app('queue.worker')->shouldQuit,budget:(int)($s['collection']['run_timeout']??3600));
            if($out['busy']&&time()<$this->waitUntil){$this->release(15);return;}
            if($out['busy'])throw new ParserException('ACCOUNT_WAIT_TIMEOUT','Аккаунт занят более 30 минут. Освободите профиль и продолжите проверку.');
            if(!$out['done']&&$out['status']!=='cancelled'){
                $next=new self($this->runId,$this->platform,$this->timeout);$next->onConnection($this->connection)->onQueue($this->queue);
                app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($next);
            }
            return;
        }
        $result=$runner->run((string)$this->platform,'','sync.work',0,['headless'=>$headless],event:$event,stop:static fn():bool=>app()->bound('queue.worker')&&app('queue.worker')->shouldQuit,syncRun:$this->runId);
        if(in_array($result['error_code']??'',['NO_FREE_ACCOUNTS','MARKETPLACE_BUSY','SETTINGS_BUSY','PROFILE_BUSY','EXTERNAL_PROFILE_LOCK'],true)&&empty($result['account_id'])&&time()<$this->waitUntil){$this->release(15);return;}
        if(!in_array($result['status'],['succeeded','closed'],true))throw new ParserException($result['error_code']??'SYNC_FAILED','Работник остановлен. Проверьте отчёт запуска.');
        if(!$tasks->settle($this->runId)){
            $next=new self($this->runId,$this->platform,$this->timeout);$next->onConnection($this->connection)->onQueue($this->queue);
            app(\Illuminate\Contracts\Bus\Dispatcher::class)->dispatch($next);
        }
    }
}
