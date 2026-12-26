<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
interface BrowserDriver
{
    public function launch(array $settings, string $profilePath, string $runPath): BrowserSession;
}
