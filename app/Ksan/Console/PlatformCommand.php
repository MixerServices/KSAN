<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Настроить площадку конкретного продавца. */
final class PlatformCommand extends Command
{
    protected $signature='ksan:platform {seller} {code} {--disable} {--enable} {--prefer} {--exclusive} {--clear-exclusive}';
    protected $description='Настроить площадку конкретного продавца';
    public function handle(): int
    {
        try { (new Toolkit($this))->platform();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
