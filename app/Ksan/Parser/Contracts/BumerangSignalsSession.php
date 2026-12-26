<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Только признаки Bumerang и текст уведомления; не HTML и не значения полей. */
interface BumerangSignalsSession
{
    public function bumerangSignals(): array;
}
