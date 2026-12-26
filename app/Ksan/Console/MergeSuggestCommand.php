<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Найти кандидатов объединения и при необходимости вызвать ИИ. */
final class MergeSuggestCommand extends Command
{
    protected $signature='ksan:match-sellers {--ai} {--limit=100} {--apply-verified} {--apply-similar}';
    protected $description='Найти кандидатов объединения и при необходимости вызвать ИИ';
    public function handle(): int
    {
        try { (new Toolkit($this))->mergeSuggest();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
