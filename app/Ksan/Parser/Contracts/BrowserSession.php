<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Узкий API извлекает только нужные признаки. Методов HTML/screenshot здесь намеренно нет. */
interface BrowserSession
{
    public function navigate(string $url,int $timeout): array;
    public function currentUrl(): string;
    public function present(string $selector): bool;
    public function type(string $selector,#[\SensitiveParameter] string $value): void;
    public function click(string $selector): void;
    public function formTarget(string $passwordSelector,string $submitSelector): ?array;
    public function isAlive(): bool;
    public function close(): void;
}
