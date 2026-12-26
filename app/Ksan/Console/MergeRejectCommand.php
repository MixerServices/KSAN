<?php
declare(strict_types=1);
namespace App\Ksan\Console;
use Illuminate\Console\Command;
/** Отклонить предложение и не предлагать эту пару повторно. */
final class MergeRejectCommand extends Command
{
    protected $signature='ksan:reject-match {id}';
    protected $description='Отклонить предложение и не предлагать эту пару повторно';
    public function handle(): int
    {
        try { (new Toolkit($this))->mergeReject();return self::SUCCESS; }
        catch(\Throwable $e) { $this->error($e->getMessage());return self::FAILURE; }
    }
}
