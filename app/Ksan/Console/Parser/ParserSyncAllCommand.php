<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use App\Ksan\Parser\{Settings,SyncDispatcher,ParserException};

/** Queue every explicitly enabled adapter; publication is deliberately not a filter. */
final class ParserSyncAllCommand extends Command
{
    protected $signature='ksan:parser:sync-all
        {--mode=full : full, accounts, cities, districts, categories, delivery, sellers, descriptions, products}
        {--workers=5 : От 1 до 5 работников на площадку}';
    protected $description='Поставить синхронизацию всех включённых площадок в очередь, независимо от публикации';
    public function handle(Settings $settings,SyncDispatcher $dispatcher): int
    {
        $mode=(string)$this->option('mode');
        $workers=filter_var($this->option('workers'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>5]]);
        if($workers===false||!in_array($mode,['full','accounts','cities','districts','categories','delivery','sellers','descriptions','products'],true)){
            $this->error('Укажите режим full/accounts/cities/districts/categories/delivery/sellers/descriptions/products и --workers=1..5.');return self::FAILURE;
        }
        $failed=0;$sent=0;$active=0;
        try{$platforms=$settings->catalog()->all("SELECT p.id,p.name FROM platforms p JOIN parser_platform_settings s ON s.platform_id=p.id WHERE s.enabled=1 AND s.module<>'' ORDER BY p.id");}
        catch(\Throwable $e){$safe=ParserException::safe($e);$this->error($safe->reason.': '.$safe->getMessage());return self::FAILURE;}
        foreach($platforms as $p){
            try{
                $run=$dispatcher->start((string)$p['id'],$mode,(int)$workers);
                $sent+=(int)$run['dispatched'];$active+=!$run['created']?1:0;
                $this->line(OutputFormatter::escape('#'.$p['id'].' '.$p['name'].' → запуск #'.$run['id'].'; новых работников: '.$run['dispatched']));
            }catch(\Throwable $e){$failed++;$safe=ParserException::safe($e);$this->error('#'.$p['id'].' '.$safe->reason.': '.$safe->getMessage());}
        }
        if(!$platforms){$this->warn('Нет включённых и настроенных парсеров площадок.');return self::SUCCESS;}
        $this->info('Площадок: '.count($platforms).'; отправлено работников: '.$sent.'; уже активны: '.$active.'; ошибок: '.$failed.'. Обработчики queue:work должны быть запущены.');
        return $failed?self::FAILURE:self::SUCCESS;
    }
}
