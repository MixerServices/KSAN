<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Settings,Profiles,Lease,ParserException};
final class ParserProfileClearCommand extends Command
{
    protected $signature='ksan:parser:profile-clear {platform} {--account=} {--force : Без интерактивного подтверждения}';
    protected $description='Удалить cookies/кэш одного свободного аккаунта, сохранив реквизиты';
    public function handle(Settings $settings,Profiles $profiles): int
    {
        $leases=[];
        try{
            $p=(string)$this->argument('platform');$a=(string)$this->option('account');
            if(!ctype_digit($p)||!ctype_digit($a)||(int)$p<1||(int)$a<1)throw new ParserException('IDS_REQUIRED','Укажите положительные ID площадки и аккаунта.');
            $p=(string)(int)$p;$a=(string)(int)$a;
            $db=$settings->catalog();
            $leases[]=Lease::configuration($settings->config['root'],(int)$p);
            $leases[]=Lease::profile($settings->config['root'],'platform-'.$p,'account-'.$a);
            if(!$db->value('SELECT 1 FROM parser_accounts WHERE id=? AND platform_id=?',[(int)$a,(int)$p]))throw new ParserException('ACCOUNT_UNAVAILABLE','Аккаунт этой площадки не найден.');
            if(!$this->option('force')&&!$this->confirm('Удалить профиль аккаунта #'.$a.'? Потребуется повторный вход.',false))return self::SUCCESS;
            $profiles->clear((int)$p,(int)$a);
            $db->run("UPDATE parser_accounts SET credential_version=credential_version+1,authentication='unknown',last_auth_at=NULL,last_error_code=NULL WHERE id=? AND platform_id=?",[(int)$a,(int)$p]);
            $this->info('Профиль очищен. Логин и зашифрованный пароль сохранены.');return self::SUCCESS;
        }catch(\Throwable $e){$safe=ParserException::safe($e);$this->error($safe->reason.': '.$safe->getMessage());return self::FAILURE;}
        finally{foreach(array_reverse($leases)as $l)$l->release();}
    }
}
