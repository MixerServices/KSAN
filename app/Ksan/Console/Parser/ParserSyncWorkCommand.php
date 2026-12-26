<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Runner,SyncStore,AccountCheckWorker,ParserException};
final class ParserSyncWorkCommand extends Command
{
    protected $signature='ksan:parser:work {run : ID синхронизации} {--headed : Показать браузер} {--headless : Скрыть браузер (по умолчанию)} {--log : Подробные безопасные события} {--json : NDJSON событий}';
    protected $description='Один CLI-процесс разбирает уникальные задания; можно запустить до пяти процессов';
    public function handle(Runner $runner,SyncStore $tasks): int
    {
        try{
            if($this->option('headed')&&$this->option('headless'))throw new ParserException('MODE_CONFLICT','Выберите один режим браузера.');
            $id=filter_var($this->argument('run'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$r=$id?$tasks->run($id):null;if(!$r)throw new ParserException('SYNC_MISSING','Синхронизация не найдена.');
            $stop=false;if(function_exists('pcntl_signal'))$this->trap([SIGINT,SIGTERM],function()use(&$stop){$stop=true;});
            $event=function($name,$data){ \App\Ksan\Parser\BrowserEventLogger::write($name,$data); ConsoleEvents::output($this,$name,$data,(bool)$this->option('log'),(bool)$this->option('json')); };
            $stopping=static function()use(&$stop):bool{return $stop;};$overrides=['headless'=>!$this->option('headed')];
            $out=$r['mode']==='accounts'?(new AccountCheckWorker($runner,$tasks))->run($id,$overrides,$event,$stopping):$runner->run((string)$r['platform_id'],'','sync.work',0,$overrides,event:$event,stop:$stopping,syncRun:$id);
            return $stop?130:(in_array($out['status'],['succeeded','closed'],true)&&empty($out['busy'])?0:1);
        }catch(\Throwable $e){$s=ParserException::safe($e);$this->error($s->reason.': '.$s->getMessage());return 1;}finally{$this->untrap();}
    }
}
