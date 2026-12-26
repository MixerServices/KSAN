<?php
declare(strict_types=1);
namespace App\Ksan\Captcha;
/** Never attach a vendor exception, request body, image, key or raw response. */
final class CaptchaException extends \RuntimeException
{
    public function __construct(public readonly string $reason,string $message,public readonly ?int $taskId=null)
    { parent::__construct($message); }
}
