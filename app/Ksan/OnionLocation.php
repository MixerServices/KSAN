<?php
declare(strict_types=1);
namespace App\Ksan;
final class OnionLocation
{
    public static function validate(string $url): string
    {
        $url=trim($url);if($url==='')return '';
        if(!preg_match('~^https?://[a-z2-7]{56}\.onion/?$~D',$url))throw new \RuntimeException('ONION_URL');
        return rtrim($url,'/');
    }
    public static function target(string $base,bool $secure,string $host,string $path): ?string
    {
        try{$base=self::validate($base);}catch(\Throwable){return null;}
        if($base===''||!$secure||str_ends_with(strtolower($host),'.onion')||!str_starts_with($path,'/')||preg_match('/[\x00-\x20\x7f?#]/',$path))return null;
        return $base.$path;
    }
}
