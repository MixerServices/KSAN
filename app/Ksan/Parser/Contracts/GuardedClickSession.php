<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Checkpoint повторно проверяет страницу до единственного mouse-down, включая ожидание/hover. */
interface GuardedClickSession
{
    public function clickGuarded(string $selector,float $deadline,\Closure $checkpoint): void;
}
