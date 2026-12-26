<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Ручное объединение карточек с сохранением аудита. */
final class MergeCommand extends Command
{
    protected $signature='ksan:merge {--cards=} {--seller=}';
    protected $description='Ручное объединение карточек с сохранением аудита';
    public function handle(): int
    {
        try { (new Toolkit($this))->merge();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
