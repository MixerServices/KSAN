<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
use App\Ksan\Parser\Context;
interface MarketplaceModule
{
    public function name(): string;
    /** Только реально реализованные шаги, не весь план разработки. */
    public function capabilities(): array;
    public function run(string $step, Context $context): array;
}
