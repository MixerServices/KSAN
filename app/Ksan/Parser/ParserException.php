<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Сообщение безопасно для CLI/очереди: никаких ответов сайта и секретных параметров. */
final class ParserException extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $message)
    {
        parent::__construct($message);
    }
    public static function safe(\Throwable $e): self
    {
        if($e instanceof \App\Ksan\Captcha\CaptchaException)return new self($e->reason,$e->getMessage());
        return $e instanceof self ? $e : new self('INTERNAL_ERROR',
            'Внутренняя ошибка парсера. Проверьте права, схему parser.sqlite и документацию PARSER.md.');
    }
}
