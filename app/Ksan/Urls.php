<?php
declare(strict_types=1);
namespace App\Ksan;

/** Сборка ссылок не делает сетевых запросов и не является проверкой работоспособности адреса. */
final class Urls
{
    public static function http(string $url): ?string
    {
        if (strlen($url)>4096 || preg_match('/[\x00-\x20\x7f\\\\]/',$url)) return null;
        $p=parse_url($url);
        if(!$p || !in_array(strtolower($p['scheme']??''),['http','https'],true) || empty($p['host']) || isset($p['user']) || isset($p['pass']))return null;
        if(!preg_match('/^(?:[a-z0-9.-]+|\[[a-f0-9:]+\])$/iD',$p['host']))return null;
        return $url;
    }
    /** Only HTTP(S) URLs or local paths; preserves other raw query values and fragments. */
    public static function tracked(string $url): string
    {
        if(!self::http($url)&&!self::relative($url))return $url;
        [$base,$fragment]=array_pad(explode('#',$url,2),2,null);
        [$path,$query]=array_pad(explode('?',$base,2),2,'');
        $parts=[];foreach(explode('&',$query)as $part){
            if($part==='')continue;
            $key=urldecode(explode('=',$part,2)[0]);
            if(strtolower($key)!=='utm_source')$parts[]=$part;
        }
        $parts[]='utm_source=ksan.ai';
        return $path.'?'.implode('&',$parts).($fragment!==null?'#'.$fragment:'');
    }
    public static function contact(string $value,string $kind): ?string
    {
        $value=trim($value);
        if(preg_match('/[\r\n\x00]/',$value))return null;
        if($kind==='email'){
            $email=preg_replace('/^mailto:/i','',$value);
            return filter_var($email,FILTER_VALIDATE_EMAIL)?'mailto:'.$email:null;
        }
        if($kind==='phone'){
            $phone=preg_replace('/^tel:/i','',$value);
            return preg_match('/^\+?[0-9() .-]{3,30}$/D',$phone)?'tel:'.preg_replace('/[^+0-9]/','',$phone):null;
        }
        // Произвольные javascript:, data: и нестандартные схемы никогда не становятся href.
        return self::http($value);
    }
    public static function relative(string $path): ?string
    {
        if(preg_match('/%25/i',$path))return null;
        if($path==='' || strlen($path)>2048 || $path[0]!=='/' || str_starts_with($path,'//'))return null;
        $check=$path;
        // Не разрешаем обход базы через двойное кодирование слеша, обратного слеша или '..'.
        for($i=0;$i<3;$i++){
            if(preg_match('/[\x00-\x20\x7f\\\\]/',$check)||str_starts_with($check,'//'))return null;
            $part=explode('?',explode('#',$check,2)[0],2)[0];
            if(preg_match('~(?:^|/)\.{1,2}(?:/|$)~',$part))return null;
            $next=rawurldecode($check);if($next===$check)break;$check=$next;
        }
        $p=parse_url($path);
        if(!$p || isset($p['host']) || isset($p['scheme']))return null;
        return $path;
    }
    public static function build(string $base,string $path): ?string
    {
        if(!self::http($base)||!self::relative($path))return null;
        $parts=parse_url($base);if(isset($parts['query'])||isset($parts['fragment']))return null;
        return self::http(rtrim($base,'/').$path);
    }
    /** Обратная совместимость внутреннего помощника: принимается только UID, не внешний URL. */
    public static function image(?string $value): ?string
    {
        return Media::validUid($value)?Media::url($value):null;
    }
}
