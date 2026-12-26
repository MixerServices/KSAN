<?php
declare(strict_types=1);
namespace App\Ksan;

/** Безопасная ошибка для журнала: не содержит ключ, proxy URL или тело запроса пользователя. */
final class AiFailure extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $httpStatus=0)
    {
        parent::__construct('AI_'.strtoupper($reason));
    }
}
