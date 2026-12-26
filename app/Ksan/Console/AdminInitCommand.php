<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\Db;
use App\Ksan\Admin\Accounts;
use Illuminate\Console\Command;
final class AdminInitCommand extends Command
{
    protected $signature='ksan:admin-init';
    protected $description='Создать root со случайным паролем, если аккаунта ещё нет';
    public function handle(): int
    {
        try{
            $password=(new Accounts(Db::open(config('ksan.state_database'))))->initialize();
            if($password===null){$this->info('root уже существует. Пароль не изменён. Смена: ksan:admin-password.');return 0;}
            $this->warn('root / '.$password);
            $this->line('Вход: /'.config('ksan.admin.path').'/login. Код активации не нужен.');
            $this->warn('Сохраните пароль в менеджере паролей. Не публикуйте вывод команды.');return 0;
        }catch(\Throwable $e){$this->error($e->getMessage());return 1;}
    }
}
