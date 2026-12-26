<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\Browser\ChromeBinary;
use App\Ksan\Parser\ParserException;
$dir=sys_get_temp_dir().'/ksan-browser-locator-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);
$checks=[];
function ck(bool $ok,string $name): void { global $checks; $checks[]=['name'=>$name,'passed'=>$ok]; }
function missing(callable $fn,string $name): void { try { $fn(); ck(false,$name); } catch(ParserException $e) { ck($e->reason==='CHROME_MISSING',$name); } }
function exe(string $p):void { file_put_contents($p,"#!/bin/sh\nexit 0\n");chmod($p,0700); }
missing(fn()=>ChromeBinary::resolve('', '', []),'absent browser is explicit, not downloaded');
missing(fn()=>ChromeBinary::resolve('/no/such/chromium', $dir, []),'invalid explicit path fails');
missing(fn()=>ChromeBinary::resolve('chromium', $dir, []),'relative explicit path rejected');
missing(fn()=>ChromeBinary::resolve("/tmp/bad\0file", '', []),'NUL rejected without filesystem call');
exe($dir.'/google-chrome');
ck(ChromeBinary::resolve('',$dir,[])===$dir.'/google-chrome','Chrome found from PATH');
exe($dir.'/chromium');
ck(ChromeBinary::resolve($dir.'/chromium',$dir,[])===$dir.'/chromium','explicit browser takes precedence');
missing(fn()=>ChromeBinary::resolve('/no/such/chromium',$dir,[]),'invalid explicit browser is not silently replaced');
ck(ChromeBinary::resolve('','',[$dir.'/chromium'])===$dir.'/chromium','known fallback path supported');
mkdir($dir.'/relative');exe($dir.'/relative/google-chrome');$cwd=getcwd();chdir($dir);
missing(fn()=>ChromeBinary::resolve('','relative:.',[]),'relative PATH entries ignored');chdir($cwd);
unlink($dir.'/google-chrome');chmod($dir.'/chromium',0600);clearstatcache();
missing(fn()=>ChromeBinary::resolve('',$dir,[]),'nonexecutable browser rejected');
chmod($dir.'/chromium',0700);symlink($dir.'/chromium',$dir.'/chromium-browser');
ck(ChromeBinary::resolve($dir.'/chromium-browser','',[])===$dir.'/chromium-browser','launcher symlink preserved');
$r=['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'browser'=>'not executed: executable discovery tests only'];
echo json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($r['failed']?1:0);
