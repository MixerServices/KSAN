<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
/** В приложении используются Laravel Encrypter без сериализации значений и ключ APP_KEY. */
final class Vault
{
    public function __construct(private \Closure $encrypt, private \Closure $decrypt, #[\SensitiveParameter] private string $key) {}
    public static function laravel(\Illuminate\Contracts\Encryption\Encrypter $encrypter): self
    {
        return new self(fn($v)=>$encrypter->encrypt($v,false), fn($v)=>$encrypter->decrypt($v,false), $encrypter->getKey());
    }
    public function encrypt(#[\SensitiveParameter] string $value): string { return ($this->encrypt)($value); }
    public function decrypt(#[\SensitiveParameter] string $value): string
    {
        try { return (string)($this->decrypt)($value); }
        catch(\Throwable) { throw new ParserException('CREDENTIAL_DECRYPT_FAILED','Не удалось расшифровать аккаунт. Восстановите исходный APP_KEY либо замените реквизиты.'); }
    }
    public function fingerprint(#[\SensitiveParameter] string $login): string { return hash_hmac('sha256','ksan-parser-login:'.$login,$this->key); }
    public function __debugInfo(): array { return ['secrets'=>'[redacted]']; }
    public function __serialize(): array { throw new \LogicException('VAULT_NOT_SERIALIZABLE'); }
}
