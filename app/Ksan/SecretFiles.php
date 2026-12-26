<?php
declare(strict_types=1);
namespace App\Ksan;
/** Secret storage stays restrictive. Existing shared parent permissions are never narrowed. */
final class SecretFiles
{
 public static function directory(string $path):string{return \App\Ksan\Parser\PrivateFiles::directory($path,false);}
 public static function write(string $path,string $bytes):void{\App\Ksan\Parser\PrivateFiles::write($path,$bytes,false);}
}
