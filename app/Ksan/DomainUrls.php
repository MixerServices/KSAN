<?php
declare(strict_types=1);
namespace App\Ksan;

/** Домен хранится отдельно от путей; никакие адреса из HTML не расширяют доверенный список. */
final class DomainUrls
{
    public static function origin(string $url): ?string
    {
        if(!Urls::http($url))return null;
        $p=parse_url($url);$scheme=strtolower($p['scheme']);$host=strtolower($p['host']);
        if(strlen($host)>253||isset($p['port'])&&($p['port']<1||$p['port']>65535))return null;
        $port=$p['port']??($scheme==='https'?443:80);
        return $scheme.'://'.$host.(($scheme==='https'&&$port===443)||($scheme==='http'&&$port===80)?'':':'.$port);
    }
    public static function canonicalUrl(string $url): ?string
    {
        $origin=self::origin($url);if($origin===null)return null;$p=parse_url($url);
        return $origin.($p['path']??'').(isset($p['query'])?'?'.$p['query']:'').(isset($p['fragment'])?'#'.$p['fragment']:'');
    }
    public static function domain(string $url): ?string
    {
        $origin=self::origin($url);if($origin===null)return null;$p=parse_url($url);
        return !isset($p['query'])&&!isset($p['fragment'])&&in_array($p['path']??'',['','/'],true)?$origin:null;
    }
    public static function path(string $path): ?string
    {
        return Urls::relative($path)&&!str_contains($path,'#')?$path:null;
    }
    public static function legacyPath(string $url): ?string
    {
        if(self::origin($url)===null)return self::path($url);
        $p=parse_url($url);return self::path(($p['path']??'/').(isset($p['query'])?'?'.$p['query']:''));
    }
    public static function build(string $origin,string $path): ?string
    {
        $base=self::domain($origin);return $base!==null&&self::path($path)!==null?Urls::http($base.$path):null;
    }
    /** Разрешены только относительный редирект или тот же origin. */
    public static function redirect(string $url,string $location): ?string
    {
        $location=trim($location);
        if($location===''||preg_match('/[\x00-\x20\x7f\\\\]/',$location))return null;
        if(str_starts_with($location,'//'))return null;
        $origin=self::origin($url);if($origin===null)return null;
        if(self::origin($location)!==null)return self::origin($location)===$origin?$location:null;
        if(preg_match('/^[a-z][a-z0-9+.-]*:/i',$location))return null;
        if(str_starts_with($location,'?'))$location=(parse_url($url,PHP_URL_PATH)?:'/').$location;
        elseif(!str_starts_with($location,'/'))$location=rtrim(str_replace('\\','/',dirname(parse_url($url,PHP_URL_PATH)?:'/')),'/').'/'.$location;
        return self::build($origin,$location);
    }
}
