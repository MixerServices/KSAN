<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
use App\Ksan\Setup\Deployment;
final class InstallCommand extends Command
{
    protected $signature='ksan:install {--proxy= : Прокси только для установки/обновления; альтернативно KSAN_INSTALL_PROXY} {--wait=120 : Ожидать завершения активных парсеров, секунд} {--skip-browser : Установить поиск без подготовки ChromeDriver} {--prepared : Зависимости подготовлены bootstrap-скриптом} {--apply : Внутренний этап; не запускать отдельно}';
    protected $aliases=['ksan:inslaa'];
    protected $description='Установить KSAN одной командой: базы, root, парсер, кеши и проверка';
    public function handle(): int
    {
        try{return (new Deployment($this))->run('install');}
        catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
