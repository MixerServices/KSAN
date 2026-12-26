<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\{MediaJobs,Text};
use App\Ksan\Setup\{OperationLock,Deployment};
use Illuminate\Console\Command;
final class MediaWorkCommand extends Command
{
    protected $signature='ksan:media:work {--once : Обработать не более одного задания} {--daemon : Ожидать новые задания} {--sleep=3 : Пауза пустой очереди в секундах} {--max-jobs=100 : Завершиться после N заданий, 0 без лимита} {--platform= : Только один маркетплейс}';
    protected $description='Отдельный работник: подтвердить вход в профиле маркетплейса, скачать изображения с живыми cookies/Referer/proxy и связывать локальные файлы с карточками';
    public function handle(MediaJobs $jobs): int
    {
        $stop=false;$done=0;$failed=0;$sleep=(string)$this->option('sleep');$max=(string)$this->option('max-jobs');$platform=(string)$this->option('platform');
        if(!ctype_digit($sleep)||(int)$sleep<1||(int)$sleep>60||!ctype_digit($max)||($platform!==''&&(!ctype_digit($platform)||(int)$platform<1))){$this->error('Проверьте --sleep (1–60), --max-jobs (0 или больше) и --platform.');return self::FAILURE;}
        if(function_exists('pcntl_async_signals')){pcntl_async_signals(true);pcntl_signal(SIGTERM,function()use(&$stop){$stop=true;});pcntl_signal(SIGINT,function()use(&$stop){$stop=true;});}
        do{
            $lock=null;
            try{
                $lock=OperationLock::acquire(Deployment::lockPath(),false,0);
                app(\App\Ksan\Admin\SystemSettings::class)->apply();
                $jobs->configure(config('ksan-parser'));
                $result=$jobs->work($platform!==''?(int)$platform:null,function()use(&$stop){return $stop;});
            }catch(\Throwable $e){$this->error('Работник не запущен: '.$e->getMessage());return self::FAILURE;}
            finally{if($lock)$lock->release();}
            if($result){$done++;$failed+=(int)($result['status']==='failed');$this->line(Text::json($result));}
            if($this->option('once')||((int)$max>0&&$done>=(int)$max))break;
            if(!$result){if(!$this->option('daemon'))break;sleep((int)$sleep);}
        }while(!$stop);
        $this->line('Обработано: '.$done.'; ошибок: '.$failed.'.');return $failed?self::FAILURE:self::SUCCESS;
    }
}
