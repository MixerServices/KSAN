<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
use App\Ksan\Parser\Context;
use App\Ksan\Parser\Stages\PageState;

/** Подмодуль конкретной площадки. Никакого STDIN, нового аккаунта или второго браузера. */
interface ChallengeHandler
{
    /**
     * Выполняет один ограниченный автоматический этап в существующем Context.
     * Обязан соблюдать $deadline (microtime(true)) и вызывать $context->checkStop().
     * Возвращение из метода НЕ означает успешную проверку: PageGate перечитает DOM.
     * Не возвращать HTML, реквизиты, cookies или произвольный текст страницы.
     */
    public function handle(Context $context,PageState $state,float $deadline): void;
}
