<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';

use App\Ksan\Db;
use App\Ksan\Parser\Proxy;
use App\Ksan\Parser\ProxySettings;

$pdo = method_exists(PDO::class,'connect') ? PDO::connect('sqlite::memory:') : new PDO('sqlite::memory:');
$db = new Db($pdo);
if (PHP_VERSION_ID>=80400 && !($pdo instanceof \Pdo\Sqlite)) throw new RuntimeException('sqlite_driver_class');
if ($db->value("SELECT ksan_fold('TeSt')")!=='test' || (float)$db->value("SELECT ksan_distance(0,0,0,0)")!==0.0 || (int)$db->value('SELECT ksan_web_write()')!==0) throw new RuntimeException('sqlite_functions');
$db->webWrites(true);
if ((int)$db->value('SELECT ksan_web_write()')!==1) throw new RuntimeException('sqlite_write_flag');
$db->run("CREATE TABLE parser_platform_settings(platform_id INTEGER PRIMARY KEY, proxy TEXT NOT NULL DEFAULT '')");
$db->run("INSERT INTO parser_platform_settings(platform_id,proxy) VALUES(1,'socks5h://127.0.0.1:9050')");
ProxySettings::ensure($db);
if ((int)$db->value('SELECT proxy_enabled FROM parser_platform_settings WHERE platform_id=1') !== 1) throw new RuntimeException('legacy_default_not_enabled');
$db->run('UPDATE parser_platform_settings SET proxy_enabled=0 WHERE platform_id=1');
ProxySettings::ensure($db);
if ((int)$db->value('SELECT proxy_enabled FROM parser_platform_settings WHERE platform_id=1') !== 0) throw new RuntimeException('setting_not_preserved');
if (Proxy::parse(null,true)->flags() !== ['--no-proxy-server']) throw new RuntimeException('direct_chrome_flag_missing');
if (Proxy::parse('socks5h://127.0.0.1:9050')->server !== 'socks5://127.0.0.1:9050') throw new RuntimeException('proxy_compatibility_broken');
echo "proxy_settings: PASS\n";
