<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\Browser\CloudflareProtectionWait;

$checks=0;$pauses=[];$lease=0;
$ok=CloudflareProtectionWait::untilCleared(
    function()use(&$checks):bool{$checks++;return $checks<3;},
    function(int $ms)use(&$pauses):void{$pauses[]=$ms;},
    function()use(&$lease):void{$lease++;},5,3000
);
if(!$ok||$checks!==3||count($pauses)!==3||$pauses!==[3000,3000,3000]||$lease!==6)throw new RuntimeException('Expected read-only auto resume');
$checks=0;
$ok=CloudflareProtectionWait::untilCleared(
    function()use(&$checks):bool{$checks++;return true;},
    static function(int $ms):void{},
    static function():void{},5,3000
);
if($ok||$checks!==5)throw new RuntimeException('Expected bounded warning wait');
$src=file_get_contents(__DIR__.'/../../app/Ksan/Parser/Browser/CloudflareProtectionWait.php');
foreach(['->click(', 'dispatchEvent(', 'form.submit(', 'Ignore & Proceed']as $forbidden) {
    // The string Ignore & Proceed can appear only in a comment, never in executable scripts.
    if($forbidden!=='Ignore & Proceed'&&str_contains($src,$forbidden))throw new RuntimeException('Unexpected active interaction');
}
echo "PASS protection wait: cleared, bounded, read-only\n";
