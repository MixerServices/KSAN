<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Создать 10 продавцов и по 10 товаров без изменения рабочей базы. */
final class DemoCommand extends Command
{
    protected $signature='ksan:demo {--path= : Новый файл учебного каталога}';
    protected $description='Создать 10 продавцов и по 10 товаров без изменения рабочей базы';
    public function handle(): int
    {
        try { (new Toolkit($this))->demo();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
