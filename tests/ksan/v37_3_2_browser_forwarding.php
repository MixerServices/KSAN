<?php
declare(strict_types=1);
$root = dirname(__DIR__, 2);
$pageGate = file_get_contents($root.'/app/Ksan/Parser/Stages/PageGate.php');
$wait = file_get_contents($root.'/app/Ksan/Parser/Browser/CloudflareProtectionWait.php');
if (!is_string($pageGate) || !preg_match('/CloudflareProtectionWait::untilCleared\([\s\S]*?\},\$checks,\$interval,\$c->browser\s*\);/', $pageGate)) {
    fwrite(STDERR, "FAIL: PageGate does not forward browser handle.\n"); exit(1);
}
if (!is_string($wait) || !str_contains($wait, '?object $browser = null')) {
    fwrite(STDERR, "FAIL: wait method does not accept browser handle.\n"); exit(1);
}
echo "PASS: PageGate forwards browser as sixth argument.\n";
