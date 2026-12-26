<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;

/** Первый шаг настройки площадки: навигация без определения состояния и без авторизации. */
final class ParserObserveCommand extends Command
{
    protected $signature='ksan:parser:observe {platform : ID или точный code маркетплейса}
        {--account= : ID аккаунта; по умолчанию случайный свободный}
        {--hold=1800 : Секунды показа окна после навигации; 0 — сразу закрыть}
        {--json : События в формате NDJSON}';
    protected $description='Открыть приватную страницу в видимом Dusk; без входа, CAPTCHA-обработки, анализа DOM и очистки профиля';
    public function handle(): int
    {
        $args=['platform'=>$this->argument('platform'),'step'=>'page.observe','--headed'=>true,'--hold'=>$this->option('hold'),'--trace'=>true];
        if ($this->option('account')!==null) $args['--account']=$this->option('account');
        if ($this->option('json')) $args['--json']=true;
        return $this->call('ksan:parser:run',$args);
    }
}
