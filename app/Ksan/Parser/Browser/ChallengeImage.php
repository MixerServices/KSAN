<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
/** Ephemeral image only, never a file or full-page screenshot. */
final class ChallengeImage
{
    public function __construct(#[\SensitiveParameter] private string $bytes,private string $stamp) {}
    public function bytes(): string { return $this->bytes; }
    public function matches(string $stamp): bool { return hash_equals($this->stamp,$stamp); }
    public function __debugInfo(): array { return ['image'=>'[redacted]']; }
    public function __serialize(): array { throw new \App\Ksan\Parser\ParserException('CAPTCHA_SECRET_SERIALIZATION','Изображение CAPTCHA нельзя сериализовать.'); }
}
