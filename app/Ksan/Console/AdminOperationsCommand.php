<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\Admin\Operations;
final class AdminOperationsCommand extends Command
{
    protected $signature='ksan:admin:work {--daemon : Постоянный исполнитель} {--sleep=2 : Пауза без задач, секунды} {--max-jobs=1000 : Перезапуск после этого числа задач}';
    protected $description='Короткие фоновые задачи админки: балансы, курсы, индекс и проверка ИИ';
    public function handle(Operations $queue): int
    {
        $stop=false;if(function_exists('pcntl_async_signals')){pcntl_async_signals(true);pcntl_signal(SIGTERM,function()use(&$stop){$stop=true;});pcntl_signal(SIGINT,function()use(&$stop){$stop=true;});}
        $jobs=0;$max=max(1,min(10000,(int)$this->option('max-jobs')));
        do{
            app(\App\Ksan\Admin\SystemSettings::class)->apply();
            foreach([\App\Ksan\ApiBalances::class,\App\Ksan\ExchangeRates::class,\App\Ksan\Captcha\Manager::class,\App\Ksan\Captcha\Contracts\Transport::class]as $service)app()->forgetInstance($service);
            $row=$queue->work(function(string $type,array $payload): string{
                if($type==='balances'){
                    $rows=app(\App\Ksan\ApiBalances::class)->refresh($payload['provider']??null,!empty($payload['force']));
                    foreach($rows as $row)if(($payload['provider']??null)===null||$row['id']===$payload['provider'])if($row['status']==='error')throw new \RuntimeException('OPERATION_PROVIDER_FAILED');
                    return 'Балансы обновлены. Значения доступны на главной странице.';
                }
                if($type==='models'){
                    $cfg=config('ksan');$text=\App\Ksan\AiGateway::models($cfg['ai'],'text');
                    $inpaint=$cfg['ai']['provider']==='venice'?\App\Ksan\AiGateway::models($cfg['ai'],'inpaint'):[];
                    $key='admin-ai-models:'.\App\Ksan\Text::hash([$cfg['ai']['provider'],$cfg['ai']['endpoint'],$cfg['ai']['key']]);
                    app(\App\Ksan\FileCache::class)->put($key,compact('text','inpaint'),3600);
                    return 'Список моделей обновлён. Выберите модель в настройках системы.';
                }
                [$command,$arguments]=match($type){'rates'=>['ksan:rates:refresh',['--force'=>true]],'index'=>['ksan:refresh',['--all'=>true]],'ai'=>['ksan:ai-check',[]],default=>throw new \RuntimeException('OPERATION_TYPE')};
                $exit=\Illuminate\Support\Facades\Artisan::call($command,$arguments);
                if($exit!==0)throw new \RuntimeException('OPERATION_COMMAND_FAILED');return 'Проверка завершена. Данные обновлены.';
            });
            if($row){$jobs++;$this->line($row['id'].' '.$row['type'].' '.$row['status'].(!empty($row['error'])?' '.$row['error']:''));}
            if(!$this->option('daemon')||$stop||$jobs>=$max)break;
            if(!$row)sleep(max(1,min(30,(int)$this->option('sleep'))));
        }while(true);return self::SUCCESS;
    }
}
