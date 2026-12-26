<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;

/** Дополнительные возможности; неподдерживаемая экономия трафика не ломает навигацию. */
interface PageResourcesSession
{
    public function challengePresent(string $selector): bool;
    public function setImageLoading(bool $enabled): bool;
    public function waitForChallenge(string $image,string $input,string $button,float $deadline,\Closure $checkpoint): void;
    public function waitForImages(float $deadline,\Closure $checkpoint): void;
}
