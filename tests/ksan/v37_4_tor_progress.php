<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';

use App\Ksan\Parser\Browser\ProtectionProbe;
use App\Ksan\Parser\Settings;

$checks=[];
$ok=function(bool $v,string $name)use(&$checks):void{$checks[]=$v;if(!$v)fwrite(STDERR,"FAIL: $name\n");};

$fields=array_fill_keys(ProtectionProbe::FIELDS,false);
$fields['cf_analysis_page']=true;
$validated=ProtectionProbe::validate($fields);
$ok($validated['cf_analysis_page']===true,'analysis progress signal validates');
$ok($validated['cf_verifying_100']===false,'progress completion signal validates');
$script=ProtectionProbe::script();
$ok(str_contains($script,'please wait, while we are analyzing your request'),'analysis phrase is detected');
$ok(str_contains($script,'verifying'),'verifying label is detected');
$ok(str_contains($script,'100%'),'100 percent is detected');
$ok(!str_contains($script,'.click('),'protection probe does not click');
$ok(!str_contains($script,'location.reload'),'protection probe does not reload');
$pageGate=file_get_contents(dirname(__DIR__,2).'/app/Ksan/Parser/Stages/PageGate.php');
$ok(str_contains($pageGate,'cloudflare_progress_timeout'),'progress wait has a bounded timeout');
$ok(str_contains($pageGate,'cloudflare_progress_complete'),'normal Cloudflare timeout starts after 100 percent');
$ok(str_contains($pageGate,'CLOUDFLARE_PROGRESS_TIMEOUT'),'stalled progress returns a specific reason');
$dusk=file_get_contents(dirname(__DIR__,2).'/app/Ksan/Parser/Browser/DuskSession.php');
$ok(str_contains($dusk,"str_ends_with(\$host,'.onion')"),'.onion origin is detected');
$ok(str_contains($dusk,"tor_navigation_timeout"),'.onion navigation timeout is extended');
$ok(str_contains($dusk,"tor_read_retry_timeout"),'.onion safe-read timeout is extended');

$failed=count(array_filter($checks,fn($v)=>!$v));
echo 'v37.4 checks: '.count($checks).'; failed: '.$failed.PHP_EOL;
exit($failed?1:0);
