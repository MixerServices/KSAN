<?php
declare(strict_types=1);
require_once __DIR__.'/Bridge.php';
function resource_path(string $path=''): string{return dirname(__DIR__,2).'/resources'.($path?'/'.$path:'');}
function storage_path(string $path=''): string{return sys_get_temp_dir().'/ksan-test-storage'.($path?'/'.$path:'');}
function env(string $key,mixed $default=null): mixed{return $default;}
spl_autoload_register(function($class){$prefix='App\\Ksan\\';if(str_starts_with($class,$prefix)){require_once dirname(__DIR__,2).'/app/Ksan/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';}});
function test_db(string $path): App\Ksan\Db {
    if(in_array('sqlite',PDO::getAvailableDrivers(),true))return App\Ksan\Db::open($path,false,true);
    return new App\Ksan\Db(new TestPDO($path));
}

final class KsanTestApplication {
    private string $locale='ru'; public array $services=[];
    public function getLocale(): string{return $this->locale;}
    public function setLocale(string $locale): void{$this->locale=$locale;}
}
function app(?string $class=null): mixed {
    static $app; $app??=new KsanTestApplication();
    return $class===null?$app:($app->services[$class]??throw new RuntimeException('TEST_SERVICE_NOT_BOUND:'.$class));
}
