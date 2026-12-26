<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Загрузить площадки, карточки, предложения и связи. */
final class FeedCommand extends Command
{
    protected $signature='ksan:feed {file : Административный JSONL}';
    protected $description='Загрузить площадки, карточки, предложения и связи';
    public function handle(): int
    {
        try { (new Toolkit($this))->feed();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
