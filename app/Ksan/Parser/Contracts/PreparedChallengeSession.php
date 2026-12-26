<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
interface PreparedChallengeSession
{
    /** Фокус только поля ответа, затем ожидание завершения загрузки и устойчивой картинки. */
    public function prepareChallenge(string $image,string $input,string $button,float $deadline,\Closure $checkpoint): void;
}
