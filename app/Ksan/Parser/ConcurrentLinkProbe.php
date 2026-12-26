<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\DomainUrls;

/** curl_multi: не более N соединений одновременно, повторы портов занимают тот же слот. */
final class ConcurrentLinkProbe
{
    /** Одна итоговая запись на URL, даже когда второй ответ пришёл позже. */
    public function both(array $urls,array $config,callable $complete,?callable $stop=null,?Proxy $fixed=null): void
    {
        $this->run($urls,$config,$complete,$stop,true,$fixed);
    }

    /** Проверка только пула, без прямых подключений. */
    public function __invoke(array $urls,array $config,callable $complete,?callable $stop=null): void
    {
        $this->run($urls,$config,$complete,$stop,false,null);
    }

    private function run(array $urls,array $config,callable $complete,?callable $stop,bool $both,?Proxy $fixed): void
    {
        if(!function_exists('curl_multi_init'))throw new ParserException('LINK_CURL_REQUIRED','Проверка ссылок требует расширение PHP cURL.');
        [$first,$last,$concurrency,$connect,$timeout]=self::options($config);
        $pending=[];$cursor=0;$active=[];$results=[];$expected=[];
        foreach($urls as $key=>$url){
            if(DomainUrls::origin($url)===null){
                $complete($key,['status'=>'unknown','reason'=>'invalid_url','http_code'=>null,'latency_ms'=>0,'proxy_port'=>null,'probe_attempts'=>0]);
                continue;
            }
            $direct=$both&&!ProbeRoutes::onion($url);
            $expected[$key]=$direct?2:1;
            if($direct)$pending[]=[$key,'direct'];
            $pending[]=[$key,'proxy'];
        }
        $fixedServer=$fixed?->server;
        if($fixedServer!==null){
            $fixedServer=preg_replace('~^socks5://~','socks5h://',$fixedServer);
            $first=$last=(int)parse_url($fixedServer,PHP_URL_PORT);
        }
        $mh=curl_multi_init();
        $add=function(array $s)use($mh,&$active,$connect,$timeout,$fixedServer,$fixed){
            $s['url']??=$s['initial'];$s['started']??=microtime(true);$s['port_started']??=microtime(true);
            $s['redirects']??=0;$s['seen']??=[];$s['attempts']??=1;$s['failures']??=[];
            $s['seen'][$s['url']]=true;$state=(object)['location'=>'','body_stopped'=>false,'header_bytes'=>0];
            $ch=curl_init($s['url']);if($ch===false)throw new ParserException('LINK_CURL_INIT','Не удалось подготовить проверку ссылки.');
            $remaining=max(1,(int)ceil(($s['port_started']+$timeout-microtime(true))*1000));
            $verify=!ProbeRoutes::unverifiedIp($s['url']);
            $direct=$s['route']==='direct';
            $server=$direct?'':($fixedServer??'socks5h://127.0.0.1:'.$s['port']);
            if(!curl_setopt_array($ch,[CURLOPT_PROXY=>$server,CURLOPT_NOPROXY=>$direct?'*':'',
                CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTP|CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT_MS=>min($remaining,$connect*1000),CURLOPT_TIMEOUT_MS=>$remaining,
                CURLOPT_SSL_VERIFYPEER=>$verify,CURLOPT_SSL_VERIFYHOST=>$verify?2:0,CURLOPT_NOSIGNAL=>true,
                CURLOPT_USERAGENT=>$fixed?'KSAN-DomainHealth/20':'KSAN-LinkHealth/21',CURLOPT_HTTPHEADER=>['Accept: text/html, */*;q=0.1','Connection: close'],
                CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use($state):int {
                    $state->header_bytes+=strlen($line);if($state->header_bytes>65536)return 0;
                    if(preg_match('~^HTTP/\S+\s+\d{3}~i',$line))$state->location='';
                    elseif(stripos($line,'Location:')===0)$state->location=trim(substr($line,9));
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION=>static function($ch,string $body)use($state):int{$state->body_stopped=true;return 0;},
            ])){unset($ch);throw new ParserException('LINK_CURL_OPTIONS','Не удалось применить безопасные параметры соединения.');}
            $s['handle']=$ch;$s['response']=$state;
            if(curl_multi_add_handle($mh,$ch)!==CURLM_OK){unset($ch);throw new ParserException('LINK_CURL_MULTI','Не удалось запустить проверку ссылки.');}
            $active[spl_object_id($ch)]=$s;
        };
        try{
            while($cursor<count($pending)||$active){
                if($stop&&$stop())throw new ParserException('CANCELLED','Проверка ссылок остановлена; завершённые результаты сохранены.');
                while(count($active)<$concurrency&&$cursor<count($pending)){
                    [$key,$route]=$pending[$cursor++];
                    $add(['key'=>$key,'route'=>$route,'initial'=>$urls[$key],'port'=>$route==='proxy'?$first:null]);
                }
                do{$rc=curl_multi_exec($mh,$running);}while($rc===CURLM_CALL_MULTI_PERFORM);
                if($rc!==CURLM_OK)throw new ParserException('LINK_CURL_MULTI','Ошибка параллельного транспорта; недоказанные сбои не делают ссылки мёртвыми.');
                while($info=curl_multi_info_read($mh)){
                    $ch=$info['handle'];$id=spl_object_id($ch);$s=$active[$id];unset($active[$id]);
                    $code=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$errno=(int)$info['result'];
                    $proxyError=defined('CURLINFO_PROXY_ERROR')?(int)curl_getinfo($ch,CURLINFO_PROXY_ERROR):null;
                    curl_multi_remove_handle($mh,$ch);unset($ch);unset($s['handle']);
                    $r=self::classify($code,$errno,$s['response']->body_stopped,$proxyError);
                    if($s['route']==='direct'&&$r['reason']==='proxy_connect'){
                        $r['status']='offline';$r['reason']='connect';
                    }
                    if($r['reason']==='redirect'){
                        $next=DomainUrls::redirect($s['url'],$s['response']->location);
                        $reason=$next===null?'foreign_redirect':(isset($s['seen'][$next])?'redirect_loop':($s['redirects']>=3?'redirect_limit':null));
                        if($reason===null&&microtime(true)<$s['port_started']+$timeout){$s['url']=$next;$s['redirects']++;$add($s);continue;}
                        $r=['status'=>'offline','reason'=>$reason??'timeout','http_code'=>$code?:null];
                    }
                    if($s['route']==='proxy'&&!in_array($r['status'],['available','protected'],true)){
                        $s['failures'][]=$r;
                        if($s['port']<$last&&($results[$s['key']]['direct']['status']??null)!=='available'){
                            $s['port']++;$s['attempts']++;$s['url']=$s['initial'];$s['port_started']=microtime(true);$s['redirects']=0;$s['seen']=[];
                            $add($s);continue;
                        }
                        // Недоступность самого локального пула не доказывает смерть каждого сайта.
                        $definite=array_values(array_filter($s['failures'],fn($f)=>$f['status']==='offline'));
                        $r=$definite?end($definite):['status'=>'unknown','reason'=>'proxy_pool_unavailable','http_code'=>null];
                    }
                    $key=$s['key'];
                    $results[$key][$s['route']]=$r+['latency_ms'=>max(0,(int)round((microtime(true)-$s['started'])*1000)),
                        'proxy_port'=>$s['port'],'probe_attempts'=>$s['attempts']];
                    if(count($results[$key])===$expected[$key]){
                        $complete($key,$both?ProbeRoutes::combine($results[$key]):$results[$key]['proxy']);
                        unset($results[$key]);
                    }
                }
                if($active&&curl_multi_select($mh,0.2)===-1)usleep(10000);
            }
        }finally{
            foreach($active as $s){curl_multi_remove_handle($mh,$s['handle']);unset($s['handle']);}
            curl_multi_close($mh);
        }
    }
    public static function options(array $c): array
    {
        $first=(int)($c['link_proxy_first']??9050);$last=(int)($c['link_proxy_last']??9060);
        if($first<1||$last>65535||$last<$first||$last-$first>31)throw new ParserException('LINK_PROXY_PORTS','Укажите возрастающий диапазон не более 32 SOCKS5h-портов.');
        return [$first,$last,max(1,min(20,(int)($c['link_concurrency']??5))),max(1,min(120,(int)($c['link_connect_timeout']??10))),max(1,min(180,(int)($c['link_timeout']??30)))];
    }
    public static function classify(int $code,int $errno,bool $bodyStopped=false,?int $proxyError=null): array
    {
        if(defined('CURLE_PROXY')&&$errno===CURLE_PROXY){
            // SOCKS сообщил о недоступности цели — не то же самое, что порт с чужим протоколом.
            $remote=[];
            foreach(['CURLPX_REPLY_GENERAL_SERVER_FAILURE','CURLPX_REPLY_CONNECTION_REFUSED','CURLPX_REPLY_HOST_UNREACHABLE','CURLPX_REPLY_NETWORK_UNREACHABLE','CURLPX_REPLY_TTL_EXPIRED','CURLPX_RESOLVE_HOST'] as $name)
                if(defined($name))$remote[]=constant($name);
            return in_array($proxyError,$remote,true)
                ?['status'=>'offline','reason'=>'proxy_target','http_code'=>$code?:null]
                :['status'=>'unknown','reason'=>'proxy_protocol','http_code'=>$code?:null];
        }
        // Первая порция тела намеренно обрывается после получения настоящего HTTP-кода.
        if($errno!==0&&!($errno===CURLE_WRITE_ERROR&&$bodyStopped)){
            $proxy=in_array($errno,[CURLE_COULDNT_CONNECT,CURLE_COULDNT_RESOLVE_PROXY],true);
            return ['status'=>$proxy?'unknown':'offline','reason'=>match($errno){
                CURLE_COULDNT_CONNECT,CURLE_COULDNT_RESOLVE_PROXY=>'proxy_connect',CURLE_OPERATION_TIMEDOUT=>'timeout',
                CURLE_COULDNT_RESOLVE_HOST=>'dns',(defined('CURLE_PEER_FAILED_VERIFICATION')?CURLE_PEER_FAILED_VERIFICATION:CURLE_SSL_CACERT)=>'tls',default=>'transport'},'http_code'=>$code?:null];
        }
        if($code>=300&&$code<400)return ['status'=>'offline','reason'=>'redirect','http_code'=>$code];
        return array_intersect_key(DomainProbe::classify($code),array_flip(['status','reason','http_code']));
    }
}
