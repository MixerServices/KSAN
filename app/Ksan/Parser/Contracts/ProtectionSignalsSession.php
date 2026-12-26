<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Только фиксированные булевы признаки защиты, без HTML, токенов и значений полей. */
interface ProtectionSignalsSession
{
    public function protectionSignals(): array;
}
