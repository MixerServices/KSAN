<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Обновить поисковые документы и агрегаты. */
final class RefreshCommand extends Command
{
    protected $signature='ksan:refresh {--all} {--limit=1000}';
    protected $description='Обновить поисковые документы и агрегаты';
    public function handle(): int
    {
        try { (new Toolkit($this))->refresh();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
