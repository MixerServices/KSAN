<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\Setup\Deployment;
final class UpgradeCommand extends Command
{
    protected $signature='ksan:upgrade {--proxy= : Прокси только для установки/обновления; альтернативно KSAN_INSTALL_PROXY} {--wait=120 : Ожидать завершения активных парсеров, секунд} {--apply : Внутренний этап; не запускать отдельно}';
    protected $description='Обновить KSAN одной командой: maintenance, снимки баз, схема, кеши и перезапуск очередей';
    public function handle(): int
    {
        try{return (new Deployment($this))->run('upgrade');}
        catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
