<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\Db;
use App\Ksan\Admin\Accounts;
use Illuminate\Console\Command;
/** Новый пароль вводится скрыто, не через аргумент командной строки. */
final class AdminRecoverCommand extends Command
{
    protected $signature='ksan:admin-password';
    protected $aliases=['ksan:admin-recover'];
    protected $description='Восстановить root и отозвать административные сеансы';
    public function handle(): int
    {
        if(!$this->input->isInteractive()){$this->error('Восстановление требует интерактивного терминала.');return self::FAILURE;}
        try {
            $db=Db::open(config('ksan.state_database'));
            if(!$db->value('SELECT 1 FROM admin_users WHERE is_root=1'))throw new \RuntimeException('Сначала выполните ksan:admin-init.');
            $password=$this->secret('Новый пароль root: 6–24 символа');
            if(!is_string($password)||$password!==$this->secret('Повторите пароль'))throw new \RuntimeException('Пароли не совпадают.');
            (new Accounts($db))->recoverRoot($password);
            $this->info('Пароль root изменён, сеансы отозваны. Код активации не нужен. Настройка 2FA не менялась.');return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
