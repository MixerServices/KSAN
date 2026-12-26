<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
final class Credentials
{
    public function __construct(#[\SensitiveParameter] private string $login, #[\SensitiveParameter] private string $password) {}
    public function login(): string { return $this->login; }
    public function password(): string { return $this->password; }
    public function __debugInfo(): array { return ['credentials'=>'[redacted]']; }
    public function __serialize(): array { throw new \LogicException('CREDENTIALS_NOT_SERIALIZABLE'); }
}
