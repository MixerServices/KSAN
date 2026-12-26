<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Contracts;
interface BrowserHealthSession { public function checkPageHealth(): void; }
