<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
use App\Ksan\Parser\{Registry,ParserException};
final class ParserModulesCommand extends Command
{
    protected $signature='ksan:parser:modules';
    protected $description='Зарегистрированные PHP-модули Laravel Dusk и реализованные шаги';
    public function handle(Registry $registry): int
    {
        try {
            $rows=[];
            foreach($registry->options()as $key=>$name)if($key!==''){
                $module=$registry->get($key);$rows[]=[$key,$name,implode(', ',$module->capabilities())];
            }
            $this->table(['Ключ','Модуль','Шаги'],$rows);
            $this->line('Маркетплейс и аккаунты выбираются по ID из админки. open не подтверждает вход; login требует настроенных селекторов.');
            return self::SUCCESS;
        }catch(\Throwable $e){$this->error(ParserException::safe($e)->getMessage());return self::FAILURE;}
    }
}
