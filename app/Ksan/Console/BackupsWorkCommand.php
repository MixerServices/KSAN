<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\Backup\Manager;
use Illuminate\Console\Command;
final class BackupsWorkCommand extends Command
{
    protected $signature='ksan:backups:work';
    protected $description='Выполнить одно ожидающее задание создания/проверки полного бекапа';
    public function handle(Manager $backups): int
    {
        try{$job=$backups->work();if(!$job){$this->info('Ожидающих заданий нет.');return self::SUCCESS;}$this->line($job['id'].' · '.$job['status'].(!empty($job['error'])?' · '.$job['error']:''));return $job['status']==='ready'?self::SUCCESS:self::FAILURE;}
        catch(\Throwable $e){$this->error(preg_match('/^BACKUP_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'BACKUP_FAILED');return self::FAILURE;}
    }
}
