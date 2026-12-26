<?php
declare(strict_types=1);
namespace App\Ksan\Console\Parser;
use Illuminate\Console\Command;
final class ParserInspectCommand extends Command
{
    protected $signature='ksan:parser:inspect {platform} {--account=} {--headless} {--headed} {--json}';
    protected $description='Одна проверка HTML-признаков без ввода пароля, отключения аккаунта и удаления профиля';
    public function handle(): int
    {
        $args=['platform'=>$this->argument('platform'),'step'=>'page.inspect','--once'=>true,'--trace'=>true];
        foreach (['account','headless','headed','json'] as $name) {
            $value=$this->option($name);
            if ($value!==null && $value!==false) $args['--'.$name]=$value;
        }
        return $this->call('ksan:parser:run',$args);
    }
}
