<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
use App\Ksan\Parser\Context;
interface SessionModule extends MarketplaceModule
{
    public function inspect(Context $context): array;
    public function check(Context $context): array;
    public function resume(Context $context): array;
}
