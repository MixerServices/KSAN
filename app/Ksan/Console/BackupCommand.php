<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\Backup\Manager;
final class BackupCommand extends Command
{
    protected $signature='ksan:backup {--wait : Создать архив в текущем процессе вместо фоновой очереди}';
    protected $description='Полная зашифрованная резервная копия проекта; пароль вводится скрыто';
    public function handle(Manager $manager): int
    {
        try{
            $password=(string)$this->secret('Пароль архива (12–128 символов)');$confirm=(string)$this->secret('Повторите пароль');
            if(!hash_equals($password,$confirm))throw new \RuntimeException('BACKUP_PASSWORD_CONFIRM');
            $job=$manager->queue(0,$password);sodium_memzero($password);sodium_memzero($confirm);
            $this->info('Задание: '.$job['id']);
            if($this->option('wait')){$job=$manager->run($job['id']);if($job['status']!=='ready')throw new \RuntimeException($job['error']??'BACKUP_FAILED');$this->info('Архив готов: '.$manager->download($job['id']));}
            else $this->line('Задачу выполнит ksan:backups:work. Пароль сохраните отдельно.');
            return self::SUCCESS;
        }catch(\Throwable $e){$this->error(preg_match('/^BACKUP_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'BACKUP_FAILED');return self::FAILURE;}
    }
}
