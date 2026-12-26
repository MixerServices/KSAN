<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\DomainUrls;

/** Проверка доступности без cookies, паролей и отправки форм. */
final class DomainProbe
{
    /** Диагностика отдельно от маршрута браузера. В прямом режиме второй запрос идёт через первый порт монитора. */
    public function both(string $url,Proxy $proxy,int $connectTimeout,int $timeout,int $first=9050): array
    {
        $result=null;
        $config=['link_proxy_first'=>$first,'link_proxy_last'=>$first,'link_concurrency'=>2,
            'link_connect_timeout'=>$connectTimeout,'link_timeout'=>$timeout];
        (new ConcurrentLinkProbe)->both([$url],$config,static function($key,$row)use(&$result){$result=$row;},null,$proxy);
        return $result;
    }

    public function __invoke(string $url,Proxy $proxy,int $connectTimeout,int $timeout): array
    {
        if(!function_exists('curl_init'))throw new ParserException('DOMAIN_CURL_REQUIRED','Для проверки доменов включите PHP cURL. Проверки не заменяются выдуманным статусом.');
        if(DomainUrls::origin($url)===null)throw new ParserException('DOMAIN_URL_INVALID','Некорректный домен проверки.');
        if($proxy->server===null&&ProbeRoutes::onion($url))throw new ParserException('PROXY_REQUIRED','Для .onion нужен прокси.');
        $started=microtime(true);$deadline=$started+$timeout;$seen=[];
        for($redirect=0;$redirect<=3;$redirect++){
            if(isset($seen[$url]))return self::result(0,'offline','redirect_loop',$started);$seen[$url]=true;
            $remaining=max(1,(int)ceil(($deadline-microtime(true))*1000));
            if(microtime(true)>=$deadline)return self::result(0,'offline','timeout',$started);
            $ch=curl_init($url);$location='';$code=0;$bodyStopped=false;$headerBytes=0;
            $server=$proxy->server===null?'':preg_replace('~^socks5://~','socks5h://',$proxy->server);
            $verify=!ProbeRoutes::unverifiedIp($url);
            curl_setopt_array($ch,[CURLOPT_PROXY=>$server,CURLOPT_NOPROXY=>$server===''?'*':'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT_MS=>min($remaining,$connectTimeout*1000),CURLOPT_TIMEOUT_MS=>$remaining,
                CURLOPT_SSL_VERIFYPEER=>$verify,CURLOPT_SSL_VERIFYHOST=>$verify?2:0,CURLOPT_USERAGENT=>'KSAN-DomainHealth/20',CURLOPT_NOSIGNAL=>true,
                CURLOPT_HTTPHEADER=>['Accept: text/html, */*;q=0.1','Connection: close'],
                CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$location,&$code,&$headerBytes):int{
                    $headerBytes+=strlen($line);if($headerBytes>65536)return 0;
                    if(preg_match('~^HTTP/\S+\s+(\d{3})~i',$line,$m)){$code=(int)$m[1];$location='';}
                    elseif(stripos($line,'Location:')===0)$location=trim(substr($line,9));
                    return strlen($line);
                },
                // Заголовков достаточно. Тело и возможные секретные HTML-страницы не сохраняются.
                CURLOPT_WRITEFUNCTION=>static function($ch,string $body)use(&$bodyStopped):int{$bodyStopped=true;return 0;},
            ]);
            curl_exec($ch);$errno=curl_errno($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);unset($ch);
            if($errno!==0&&!($errno===CURLE_WRITE_ERROR&&$bodyStopped))return self::result($code,'offline',match($errno){CURLE_OPERATION_TIMEDOUT=>'timeout',CURLE_COULDNT_RESOLVE_HOST=>'dns',CURLE_COULDNT_CONNECT=>'connect',(defined('CURLE_PEER_FAILED_VERIFICATION')?CURLE_PEER_FAILED_VERIFICATION:CURLE_SSL_CACERT)=>'tls',default=>'transport'},$started);
            if($code>=300&&$code<400){
                $next=DomainUrls::redirect($url,$location);
                if($next===null)return self::result($code,'offline','foreign_redirect',$started);
                if($redirect===3)return self::result($code,'offline','redirect_limit',$started);
                $url=$next;continue;
            }
            return self::classify($code,$started);
        }
        return self::result(0,'offline','transport',$started);
    }
    public static function classify(int $code,?float $started=null): array
    {
        $started??=microtime(true);
        if($code>=200&&$code<300)return self::result($code,'available','http_ok',$started);
        if(in_array($code,[401,403,429],true))return self::result($code,'protected','access_check',$started);
        return self::result($code,'offline',$code===404?'path_not_found':($code>=500?'server_error':'http_error'),$started);
    }
    private static function result(int $code,string $status,string $reason,float $started): array
    {
        return ['status'=>$status,'http_code'=>$code?:null,'reason'=>$reason,'latency_ms'=>max(0,(int)round((microtime(true)-$started)*1000))];
    }
}
