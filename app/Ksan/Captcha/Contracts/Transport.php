<?php
declare(strict_types=1);
namespace App\Ksan\Captcha\Contracts;
interface Transport
{
    /** One HTTP attempt, without automatic retry. */
    public function post(string $url,#[\SensitiveParameter] array $body,float $timeout): array;
}
