<?php
declare(strict_types=1);
namespace App\Ksan\Captcha\Contracts;
use App\Ksan\Captcha\Result;
interface Provider
{
    public function configured(): bool;
    public function createTask(#[\SensitiveParameter] array $task,float $timeout=20): int;
    public function getTaskResult(int $taskId,float $timeout=20): Result;
    public function getBalance(): float;
    public function reportCorrect(int $taskId): void;
    public function reportIncorrect(int $taskId): void;
}
