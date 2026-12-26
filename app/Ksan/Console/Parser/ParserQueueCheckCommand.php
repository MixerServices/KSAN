<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Settings,QueuePolicy,ParserException};
use App\Ksan\Parser\Jobs\RunParserJob;
final class ParserQueueCheckCommand extends Command
{
    protected $signature='ksan:parser:queue-check {platform? : ID/code для проверки тайм-аутов площадки} {--json}';
    protected $description='Показать реальное подключение и retry_after парсера; не запускает браузер';
    public function handle(Settings $settings): int
    {
        try{
            $platform=$this->argument('platform');
            $s=$platform!==null?$settings->platform((string)$platform):(array)config('ksan-parser');
            $timeout=RunParserJob::timeoutFor($s,0,'sellers.sync');
            $name=(string)config('ksan-parser.queue_connection');
            $v=QueuePolicy::inspect($name,config('queue.connections.'.$name),$timeout);
            $v['queue']=(string)config('ksan-parser.queue');
            $v['configured_retry_after']=(int)config('ksan-parser.queue_retry_after',43200);
            $v['config_cached']=app()->configurationIsCached();
            $v['scope']=$platform!==null?'marketplace':'defaults; pass platform ID to include marketplace overrides';
            if($this->option('json'))$this->line(json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            else{
                $this->table(['Параметр','Значение'],array_map(static fn($k,$x)=>[$k,is_bool($x)?($x?'yes':'no'):($x??'AWS visibility timeout')],array_keys($v),array_values($v)));
                if($v['valid'])$this->info('Конфигурация очереди пригодна для отправки заданий. Это не проверка работающих процессов.');
                else $this->error('Очередь не готова. Рекомендуемый KSAN_PARSER_QUEUE_RETRY_AFTER='.$v['suggested_retry_after']);
                if($v['external_visibility'])$this->warn('SQS: отдельно проверьте Visibility Timeout в AWS; локальная проверка его не читает.');
                $this->comment('После обновления файлов перезапустите все старые queue workers.');
            }
            return $v['valid']?self::SUCCESS:self::FAILURE;
        }catch(\Throwable $e){$safe=ParserException::safe($e);$this->error($safe->reason.': '.$safe->getMessage());return self::FAILURE;}
    }
}
