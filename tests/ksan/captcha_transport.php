<?php
declare(strict_types=1);
/** Unit-test the production Laravel HTTP adapter with a facade double, no network. */
namespace Illuminate\Support\Facades {
    final class Http {
        public static array $options=[],$calls=[];public static float $timeout=0,$connect=0;public static mixed $reply=null;public static bool $fail=false;
        public static function asJson():object{return new class {
            public function acceptJson():self{return $this;}
            public function withOptions(array $options):self{Http::$options=$options;return $this;}
            public function connectTimeout(float $t):self{Http::$connect=$t;return $this;}
            public function timeout(float $t):self{Http::$timeout=$t;return $this;}
            public function post(string $url,array $body):object {Http::$calls[]=[$url,$body];if(Http::$fail)throw new \RuntimeException('SECRET request URL/key');return Http::$reply;}
        };}
    }
}
namespace {
    require __DIR__.'/bootstrap.php';
    use App\Ksan\Captcha\{LaravelTransport,CaptchaException};use Illuminate\Support\Facades\Http;
    $checks=[];
    function ck(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
    function fail(callable $f,string $code,string $n):void{try{$f();ck(false,$n);}catch(CaptchaException $e){ck($e->reason===$code,$n);ck(!str_contains($e->getMessage(),'SECRET'),'safe '.$n);}}
    function reply(string $body,int $code=200):object{return new class($body,$code){public function __construct(private string $text,private int $code){}public function status():int{return $this->code;}public function successful():bool{return $this->code>=200&&$this->code<300;}public function body():string{return $this->text;}};}
    Http::$reply=reply('{"errorId":0,"balance":1}');$url='https://api.rucaptcha.com/getBalance';
    $t=new LaravelTransport('socks5h://127.0.0.1:9050');$r=$t->post($url,['clientKey'=>'SECRET-key'],3.5);
    ck($r['balance']===1,'valid JSON object returned');ck(Http::$timeout===3.5&&Http::$connect===3.5,'deadline caps both total and connect timeout');
    ck(Http::$options['verify']===true&&!Http::$options['allow_redirects'],'TLS verification enabled and redirects disabled');
    ck(Http::$options['cookies']===false&&Http::$options['debug']===false,'cookie jar and HTTP debug explicitly disabled');
    ck(Http::$options['proxy']==='socks5h://127.0.0.1:9050','SOCKS5h API proxy retained');
    foreach(['https://foreign.example/getBalance','http://api.rucaptcha.com/getBalance','https://api.rucaptcha.com.evil/getBalance','https://api.rucaptcha.com/createTask?clientKey=SECRET']as $u)fail(fn()=>$t->post($u,[],1),'CAPTCHA_ENDPOINT_INVALID','deny redirected/untrusted endpoint');
    fail(fn()=>(new LaravelTransport(''))->post($url,[],1),'CAPTCHA_PROXY_REQUIRED','empty proxy does not silently allow direct access');
    (new LaravelTransport('',true))->post($url,[],1);ck(Http::$options['proxy']==='','explicit direct mode suppresses inherited shell proxies');
    fail(fn()=>(new LaravelTransport('socks://127.0.0.1:9050'))->post($url,[],1),'CAPTCHA_PROXY_INVALID','ambiguous socks scheme rejected early');
    foreach([[302,'CAPTCHA_HTTP_ERROR'],[429,'CAPTCHA_HTTP_RETRYABLE'],[500,'CAPTCHA_HTTP_RETRYABLE']]as [$status,$code]){Http::$reply=reply('SECRET upstream',$status);$n=count(Http::$calls);fail(fn()=>$t->post($url,[],1),$code,'HTTP '.$status);ck(count(Http::$calls)===$n+1,'no retry HTTP '.$status);}
    foreach(['<html>SECRET</html>','[]','null',str_repeat('x',65537)]as $bad){Http::$reply=reply($bad);fail(fn()=>$t->post($url,[],1),'CAPTCHA_RESPONSE_INVALID','bad/large response');}
    Http::$fail=true;$n=count(Http::$calls);fail(fn()=>$t->post($url,['clientKey'=>'SECRET'],1),'CAPTCHA_TRANSPORT_ERROR','transport error does not expose request');ck(count(Http::$calls)===$n+1,'network error not retried');
    $report=['suite'=>'Laravel HTTP transport adapter','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'facade double; NOT real Laravel HTTP network'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
}
