<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
/** Export a bounded session snapshot for an encrypted media job; never write it to logs. */
interface ImageRequestSession
{
    public function imageRequest(string $url): array;
}
