<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Изменить публичную доступность карточки. */
final class VisibilityCommand extends Command
{
    protected $signature='ksan:visibility {type} {id} {status}';
    protected $description='Изменить публичную доступность карточки';
    public function handle(): int
    {
        try { (new Toolkit($this))->visibility();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
