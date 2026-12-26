<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Очистить истёкший кеш и старую историю. */
final class MaintainCommand extends Command
{
    protected $signature='ksan:maintain {--clear-cache}';
    protected $description='Очистить истёкший кеш и старую историю';
    public function handle(): int
    {
        try { (new Toolkit($this))->maintain();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
