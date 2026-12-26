<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Выделить исходную карточку в отдельного продавца. */
final class SeparateCommand extends Command
{
    protected $signature='ksan:separate {card} {name}';
    protected $description='Выделить исходную карточку в отдельного продавца';
    public function handle(): int
    {
        try { (new Toolkit($this))->separate();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
