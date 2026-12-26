<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Только анонимная проверка доступности. Настройки браузера и API здесь не меняются. */
final class ProbeRoutes
{
    public static function onion(string $url): bool
    {
        $host=rtrim(strtolower((string)parse_url($url,PHP_URL_HOST)),'.');
        return $host==='onion'||str_ends_with($host,'.onion');
    }

    public static function unverifiedIp(string $url): bool
    {
        $host=(string)parse_url($url,PHP_URL_HOST);
        if(str_starts_with($host,'[')&&str_ends_with($host,']'))$host=substr($host,1,-1);
        return strtolower((string)parse_url($url,PHP_URL_SCHEME))==='https' && filter_var($host,FILTER_VALIDATE_IP)!==false;
    }

    /** Порядок прихода ответов не влияет на итог. В БД не попадают URL, заголовки или реквизиты. */
    public static function combine(array $routes): array
    {
        $rank=['unknown'=>0,'offline'=>1,'protected'=>2,'available'=>3];
        $best=null;$details=[];$attempts=0;
        foreach(['direct','proxy'] as $name){
            if(!isset($routes[$name]))continue;
            $r=$routes[$name];
            if($best===null||$rank[$r['status']]>$rank[$best['status']])$best=$r;
            $details[$name]=array_intersect_key($r,array_flip(['status','reason','http_code','latency_ms','probe_attempts','proxy_port']));
            $attempts+=$r['probe_attempts']??1;
        }
        if(!$best)throw new ParserException('DOMAIN_PROBE_INVALID','Нет результатов проверки.');
        $best['probe_attempts']=$attempts;
        $best['routes_json']=json_encode($details,JSON_THROW_ON_ERROR);
        return $best;
    }

    public static function labels(array $health): array
    {
        $routes=json_decode((string)($health['routes_json']??'{}'),true);
        $lines=[];
        foreach(['direct'=>'Напрямую','proxy'=>'Через прокси'] as $name=>$title){
            $r=$routes[$name]??null;
            if(!is_array($r))continue;
            $label=match($r['status']??''){
                'available'=>'доступен','protected'=>'нужна проверка доступа',
                'offline'=>'недоступен',default=>'нет подтверждения',
            };
            $detail=match($r['reason']??''){
                'tls'=>'ошибка сертификата','timeout'=>'истекло время ожидания','dns'=>'ошибка DNS',
                'connect'=>'нет соединения','proxy_pool_unavailable'=>'нет связи с прокси',
                'foreign_redirect'=>'переход на другой адрес запрещён','redirect_loop','redirect_limit'=>'ошибка перенаправления',
                default=>'',
            };
            $lines[]=$title.' — '.$label.(!empty($r['http_code'])?' · HTTP '.(int)$r['http_code']:'')
                .($detail!==''?' · '.$detail:'').(!empty($r['proxy_port'])?' · порт '.(int)$r['proxy_port']:'');
        }
        if($lines&&self::unverifiedIp((string)($health['origin']??'')))$lines[]='HTTPS по IP · сертификат не проверялся';
        return $lines;
    }
}
