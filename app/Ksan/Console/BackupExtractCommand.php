<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\Backup\{Manager,Archive};
use Illuminate\Console\Command;
final class BackupExtractCommand extends Command
{
    protected $signature='ksan:backups:extract {id : ID копии или абсолютный путь к файлу .ksan} {directory : Новый абсолютный приватный каталог}';
    protected $description='Проверить и извлечь копию в НОВУЮ папку, не заменяя работающий сайт';
    public function handle(Manager $backups): int
    {
        try{
            $destination=(string)$this->argument('directory');if($destination===''||$destination[0]!=='/'||str_contains($destination,'..')||str_contains($destination,'\\'))throw new \RuntimeException('BACKUP_DESTINATION');
            $password=(string)$this->secret('Пароль архива');$source=(string)$this->argument('id');if(str_starts_with($source,'/'))$backups->extractFile($source,$destination,$password);else $backups->extract($source,$destination,$password);sodium_memzero($password);
            $this->info('Проверенная копия извлечена. Работающий сайт не изменён. Перед переносом остановите воркеры и восстановите базы по manifest.');return self::SUCCESS;
        }catch(\Throwable $e){$this->error(preg_match('/^BACKUP_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'BACKUP_EXTRACT_FAILED');return self::FAILURE;}
    }
}
