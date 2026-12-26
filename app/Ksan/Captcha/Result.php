<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
/** Solutions stay private: JSON/var_dump of this object expose only metadata. */
final class Result implements \JsonSerializable
{
    public function __construct(public readonly int $taskId,public readonly string $status,
        #[\SensitiveParameter] private array $solution=[],public readonly ?string $cost=null) {}
    public function solution(): array { return $this->solution; }
    public function text(): string
    {
        $text=$this->solution['text']??null;
        if ($this->status!=='ready'||!is_string($text)||$text===''||strlen($text)>4096||preg_match('/[\x00-\x1f\x7f]/',$text))
            throw new CaptchaException('CAPTCHA_RESULT_INVALID','Ответ сервиса не содержит допустимого текста.',$this->taskId);
        return $text;
    }
    public function jsonSerialize(): array { return ['task_id'=>$this->taskId,'status'=>$this->status,'cost'=>$this->cost]; }
    public function __debugInfo(): array { return $this->jsonSerialize(); }
    public function __serialize(): array { throw new CaptchaException('CAPTCHA_SECRET_SERIALIZATION','Не сериализуйте результат CAPTCHA; храните только ID задачи.'); }
}
