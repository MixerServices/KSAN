<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Проверить схему, чтение и кеш без обращения к Venice. */
final class DoctorCommand extends Command
{
    protected $signature='ksan:doctor';
    protected $description='Проверить схему, чтение и кеш без обращения к Venice';
    public function handle(): int
    {
        try { (new Toolkit($this))->doctor();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
