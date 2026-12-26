<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\{Urls,DomainUrls};
use App\Ksan\Parser\Stages\OriginGuard;

/** Файл из IMG карточки: тот же прокси, отдельный запрос, без включения картинок в окне Chrome. */
final class ImageDownload
{
    public static function url(string $url,string $referer): string
    {
        if(!Urls::http($url)||!Urls::http($referer))throw new ParserException('IMAGE_URL','Недопустимый адрес логотипа.');
        $p=parse_url($url);$host=strtolower(rtrim($p['host'],'.'));
        if(isset($p['fragment']))$url=explode('#',$url,2)[0];
        // Текущий origin уже явно выбран оператором. Внешняя IMG не открывает локальные службы.
        if(!OriginGuard::same($url,$referer)){
            $ip=trim($host,'[]');
            if($host==='localhost'||!str_contains($host,'.')||preg_match('/\.(?:localhost|local|internal|lan|home|test)$/iD',$host)
                ||(filter_var($ip,FILTER_VALIDATE_IP)&&!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE))
                ||preg_match('/^(?:0x[0-9a-f]+|[0-9.]+)$/iD',$host))
                throw new ParserException('IMAGE_HOST','Внешний логотип указывает на локальный или служебный адрес.');
            if(isset($p['port'])&&!in_array((int)$p['port'],[80,443],true))throw new ParserException('IMAGE_HOST','Внешний логотип использует нестандартный порт.');
        }
        return $url;
    }
    /** Cookies передаются только домену и пути, которым принадлежат, никогда соседнему зеркалу. */
    public static function cookieHeader(#[\SensitiveParameter] array $cookies,string $url,?int $now=null): string
    {
        $p=parse_url($url);$host=strtolower((string)($p['host']??''));$path=$p['path']??'/';$now??=time();$out=[];
        foreach($cookies as $c){
            if(!is_array($c))continue;$name=(string)($c['name']??'');$value=(string)($c['value']??'');
            $domain=strtolower((string)($c['domain']??''));$cookiePath=(string)($c['path']??'/');
            if($domain===''||$name===''||preg_match('/[^!#$%&\'*+.^_`|~0-9a-z-]/i',$name)||preg_match('/[\x00-\x20\x7f;,]/',$value))continue;
            $tail=ltrim($domain,'.');$match=$host===$tail||(str_starts_with($domain,'.')&&str_ends_with($host,'.'.$tail));
            if(!$match||(!empty($c['secure'])&&($p['scheme']??'')!=='https')||((int)($c['expiry']??0)>0&&(int)$c['expiry']<=$now))continue;
            if($path!==$cookiePath&&!(str_starts_with($path,$cookiePath)&&(str_ends_with($cookiePath,'/')||substr($path,strlen($cookiePath),1)==='/')))continue;
            $out[]=$name.'='.$value;
        }
        return implode('; ',$out);
    }
    public function fetch(string $url,string $referer,#[\SensitiveParameter] array $cookies,string $userAgent,Proxy $proxy,int $maxBytes,int $connectTimeout=10,int $timeout=45,?\Closure $stop=null): string
    {
        if(!function_exists('curl_init'))throw new ParserException('IMAGE_CURL_REQUIRED','Для сохранения логотипов включите PHP cURL.');
        $url=self::url($url,$referer);$referer=explode('#',$referer,2)[0];$maxBytes=max(1,min(5242880,$maxBytes));
        $end=microtime(true)+max(1,min(180,$timeout));$visited=[];$stop??=static fn()=>false;
        $userAgent=preg_match('/[\x00-\x1f\x7f]/',$userAgent)?'KSAN-Parser':substr($userAgent,0,512);
        for($redirect=0;$redirect<=3;$redirect++){
            if($stop())throw new ParserException('CANCELLED','Загрузка логотипа остановлена.');
            if(isset($visited[$url]))throw new ParserException('IMAGE_REDIRECT','Циклическое перенаправление логотипа.');$visited[$url]=true;
            $url=self::url($url,$referer);$left=(int)ceil(($end-microtime(true))*1000);if($left<=0)throw new ParserException('IMAGE_TIMEOUT','Истёк тайм-аут скачивания логотипа.');
            $body='';$location='';$mime='';$code=0;$oversize=false;$headers=0;$ch=curl_init($url);if($ch===false)throw new ParserException('IMAGE_TRANSPORT','Не удалось создать запрос логотипа.');
            $server=$proxy->server===null?'':preg_replace('~^socks5://~','socks5h://',$proxy->server);
            $opts=[CURLOPT_PROXY=>$server,CURLOPT_NOPROXY=>$server===''?'*':'',CURLOPT_FOLLOWLOCATION=>false,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT_MS=>min($left,max(1,$connectTimeout)*1000),CURLOPT_TIMEOUT_MS=>$left,
                CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_NOSIGNAL=>true,CURLOPT_USERAGENT=>$userAgent,CURLOPT_REFERER=>$referer,
                CURLOPT_HTTPHEADER=>['Accept: image/png,image/jpeg,image/webp,*/*;q=0.1'],CURLOPT_COOKIE=>self::cookieHeader($cookies,$url),
                CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$location,&$mime,&$code,&$headers,&$oversize,$maxBytes):int{
                    $headers+=strlen($line);if($headers>65536)return 0;
                    if(preg_match('~^HTTP/\S+\s+(\d{3})~i',$line,$m)){$code=(int)$m[1];$location='';$mime='';}
                    elseif(stripos($line,'Location:')===0)$location=trim(substr($line,9));
                    elseif(stripos($line,'Content-Type:')===0)$mime=strtolower(trim(explode(';',substr($line,13),2)[0]));
                    elseif(stripos($line,'Content-Length:')===0&&(int)trim(substr($line,15))>$maxBytes){$oversize=true;return 0;}
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function($ch,string $part)use(&$body,&$oversize,$maxBytes,&$code,$stop):int{
                    if($stop())return 0;if($code>=300&&$code<400)return strlen($part);
                    if(strlen($body)+strlen($part)>$maxBytes){$oversize=true;return 0;}$body.=$part;return strlen($part);
                },
                CURLOPT_NOPROGRESS=>false,CURLOPT_XFERINFOFUNCTION=>static fn()=> $stop()?1:0,
            ];
            try{if(!curl_setopt_array($ch,$opts))throw new \RuntimeException;curl_exec($ch);$errno=curl_errno($ch);$code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);}
            catch(\Throwable){throw new ParserException('IMAGE_TRANSPORT','Не удалось выполнить запрос логотипа через прокси браузера.');}
            finally{unset($ch);}
            if($stop())throw new ParserException('CANCELLED','Загрузка логотипа остановлена.');
            if($oversize)throw new ParserException('IMAGE_SIZE','Логотип больше 5 МБ или установленного предела.');
            if($errno)throw new ParserException($errno===CURLE_OPERATION_TIMEDOUT?'IMAGE_TIMEOUT':'IMAGE_TRANSPORT','Не удалось скачать логотип (код транспорта '.$errno.'). Прежнее фото сохранено.');
            if($code>=300&&$code<400){
                if($redirect===3)throw new ParserException('IMAGE_REDIRECT','Слишком много перенаправлений логотипа.');
                // Не позволяем переадресации незаметно увести запрос с cookies на чужой сервер.
                $next=DomainUrls::redirect($url,$location);if($next===null)throw new ParserException('IMAGE_REDIRECT','Логотип перенаправляет на другой origin; нужен прямой адрес картинки в карточке.');
                $url=$next;continue;
            }
            if($code<200||$code>=300)throw new ParserException('IMAGE_HTTP_'.$code,'Сервер логотипа вернул HTTP '.$code.'. Прежнее фото сохранено.');
            $info=@getimagesizefromstring($body);$actual=(new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
            if(!$info||!isset(\App\Ksan\Media::MIME[$actual])||($info['mime']??'')!==$actual)
                throw new ParserException('IMAGE_CONTENT','Вместо логотипа получены не PNG/JPEG/WebP (возможно, страница входа или CAPTCHA).');
            if($info[0]>12000||$info[1]>12000||$info[0]*$info[1]>24000000)throw new ParserException('IMAGE_DIMENSIONS','Слишком большие размеры логотипа.');
            return $body;
        }
        throw new ParserException('IMAGE_DOWNLOAD','Логотип не загружен.');
    }
}
