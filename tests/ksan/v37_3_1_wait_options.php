<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\Browser\CloudflareProtectionWait;
use App\Ksan\Parser\ParserException;
$checks = 0;
$result = CloudflareProtectionWait::untilCleared(
    static function () use (&$checks): bool { $checks++; return true; },
    static function (int $interval): void {},
    static function (): void {},
    3, 100, new stdClass(), true
);
if ($result !== false || $checks !== 3) throw new RuntimeException('Persistent warning must return false even when proceedOnFailure=true');
try {
    CloudflareProtectionWait::untilCleared(static fn() => true, static fn(int $ms) => null,
        static fn() => null, 1, 100, null, false);
    throw new RuntimeException('Expected exception for proceedOnFailure=false');
} catch (ParserException $e) {
    if ($e->reason !== 'PHISHING_WARNING_PERSISTED') throw $e;
}
$checks=0;
$result=CloudflareProtectionWait::untilCleared(static function () use (&$checks):bool { $checks++; return $checks < 2; },
    static fn(int $ms)=>null, static fn()=>null, 3, 100, new stdClass(), true);
if ($result !== true || $checks !== 2) throw new RuntimeException('Cleared state should return true');
echo "PASS wait options safe semantics\n";
