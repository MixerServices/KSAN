<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{SyncDispatcher,SyncStore,Runner,AccountCheckWorker,ParserException};
final class ParserSyncCommand extends Command
{
    protected $signature='ksan:parser:sync {platform : ID или code}
        {--mode= : full, accounts, cities, districts, categories, delivery, sellers, descriptions, products}
        {--accounts : Проверить вход всех включённых аккаунтов}
        {--cities : Города и районы каждого города} {--districts : Районы уже сохранённых городов} {--categories : Только наименования/категории} {--delivery : Типы получения и доставки}
        {--sellers : Только список магазинов} {--descriptions : Только описания и продажи}
        {--products : Товары и наличие всех известных магазинов} {--store= : Внешний ID одного магазина, только с --products}
        {--workers=5 : От 1 до 5 работников очереди} {--resume : Продолжить активный запуск}
        {--inline : Обработать в текущем CLI-процессе, без очереди}
        {--headed : Показать браузер, только с --inline} {--headless : Скрыть браузер}
        {--log : Подробный безопасный журнал, только с --inline} {--json : NDJSON событий, только с --inline}';
    protected $description='Отдельные синхронизации и проверка аккаунтов; уникальные задачи, CLI или очередь';
    public function handle(SyncDispatcher $sync,SyncStore $tasks,Runner $runner): int
    {
        try{
            $w=filter_var($this->option('workers'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>5]]);if($w===false)throw new ParserException('SYNC_WORKERS','Укажите 1–5 работников.');
            $modes=[];if($this->option('mode')!==null)$modes[]=(string)$this->option('mode');
            foreach(['accounts','cities','districts','categories','delivery','sellers','descriptions','products']as $m)if($this->option($m))$modes[]=$m;
            if(count($modes)>1||array_diff($modes,['full','accounts','cities','districts','categories','delivery','sellers','descriptions','products']))throw new ParserException('SYNC_MODE','Выберите один режим синхронизации.');
            if($this->option('headed')&&$this->option('headless'))throw new ParserException('MODE_CONFLICT','Выберите --headed или --headless.');
            $inline=(bool)$this->option('inline');
            if(!$inline&&($this->option('headed')||$this->option('log')||$this->option('json')))throw new ParserException('SYNC_INLINE_REQUIRED','Окно и потоковый журнал доступны с --inline; очередь работает в других процессах.');
            $store=$this->option('store');if($store!==null&&(($modes[0]??'full')!=='products'||!preg_match('/^[0-9]{1,18}$/D',(string)$store)))throw new ParserException('PRODUCT_SCOPE','--store требует --products и числовой внешний ID магазина.');
            $r=$sync->start((string)$this->argument('platform'),$modes[0]??'full',$inline?1:$w,(bool)$this->option('resume'),!$inline,$store===null?null:(string)$store);
            if(!$inline){$this->info('Синхронизация #'.$r['id'].' · '.$r['mode'].'; новых работников: '.$r['dispatched'].'. Требуются запущенные queue:work.');return 0;}
            $stop=false;if(function_exists('pcntl_signal'))$this->trap([SIGINT,SIGTERM],function()use(&$stop){$stop=true;});
            $event=function($name,$data){ \App\Ksan\Parser\BrowserEventLogger::write($name,$data); ConsoleEvents::output($this,$name,$data,(bool)$this->option('log'),(bool)$this->option('json')); };
            $overrides=['headless'=>!$this->option('headed')];$stopping=static function()use(&$stop):bool{return $stop;};
            if(!$this->option('json'))$this->info('Синхронизация #'.$r['id'].' · '.$r['mode'].' · один CLI-процесс. Параллельные процессы: ksan:parser:work '.$r['id']);
            $out=$r['mode']==='accounts'?(new AccountCheckWorker($runner,$tasks))->run((int)$r['id'],$overrides,$event,$stopping):$runner->run((string)$r['platform_id'],'','sync.work',0,$overrides,event:$event,stop:$stopping,syncRun:(int)$r['id']);
            $tasks->settle((int)$r['id']);$state=$tasks->run((int)$r['id']);
            if(!$this->option('json'))$this->line('Синхронизация #'.$r['id'].': '.$state['status'].' · '.json_encode($tasks->counts((int)$r['id']),JSON_UNESCAPED_UNICODE));
            if($stop)return 130;
            return $state['status']==='done'?0:1;
        }catch(\Throwable $e){$s=ParserException::safe($e);$this->error($s->reason.': '.$s->getMessage());return 1;}finally{$this->untrap();}
    }
}
