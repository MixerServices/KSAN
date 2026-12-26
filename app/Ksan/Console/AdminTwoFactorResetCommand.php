<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\Admin\{Accounts,TwoFactor};
final class AdminTwoFactorResetCommand extends Command
{
    protected $signature='ksan:admin-2fa-reset {login=root : Логин администратора} {--confirm : Подтвердить сброс 2FA и отзыв сеансов}';
    protected $description='Отдельно сбросить 2FA выбранного администратора; только с доступом к серверу';
    public function handle(Accounts $accounts,TwoFactor $mfa): int
    {
        if(!$this->option('confirm')){$this->error('Операция сбросит второй фактор выбранного администратора. Добавьте --confirm только при потере приложения и резервных кодов.');return self::FAILURE;}
        $id=(int)$accounts->db->value('SELECT id FROM admin_users WHERE login=?',[(string)$this->argument('login')]);if(!$id)return self::FAILURE;
        try{$accounts->db->webWrites(false);$mfa->disable($id,true);$accounts->audit($id,'two_factor_cli_reset');$this->info('2FA отключена; административные сеансы отозваны. Пароль не менялся. Сотрудник обязан заново подключить 2FA при входе.');return self::SUCCESS;}
        catch(\Throwable){$this->error('Не удалось отключить 2FA. Проверьте служебную базу и блокировку записи.');return self::FAILURE;}
    }
}
