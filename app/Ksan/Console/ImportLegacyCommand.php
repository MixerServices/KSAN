<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Импортировать исходные cards_list/category/cards_comments. */
final class ImportLegacyCommand extends Command
{
    protected $signature='ksan:import-legacy {file} {--dry-run}';
    protected $description='Импортировать исходные cards_list/category/cards_comments';
    public function handle(): int
    {
        try { (new Toolkit($this))->importLegacy();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
