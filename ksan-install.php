<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__.'/app/Ksan/Setup/Environment.php';
require_once __DIR__.'/app/Ksan/Setup/Bootstrap.php';
try {exit(\App\Ksan\Setup\Bootstrap::run(__DIR__,$argv));}
catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}
