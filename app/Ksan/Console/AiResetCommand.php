<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use App\Ksan\Db;
use Illuminate\Console\Command;
/** Снимает паузу после исправления API-ключа или пополнения баланса; никаких сетевых вызовов. */
final class AiResetCommand extends Command
{
    protected $signature='ksan:ai-reset';
    protected $description='Снять паузу повторных попыток API, не обнуляя квоты';
    public function handle(): int
    {
        try{$n=Db::open(config('ksan.state_database'))->run('DELETE FROM ai_circuits');$this->info('Удалено записей паузы: '.$n.'. Квоты и история сохранены.');return self::SUCCESS;}
        catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
