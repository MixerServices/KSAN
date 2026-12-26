<?php
declare(strict_types=1);
// Real adapter with an HTTP-client double; no provider/network claims.
namespace Illuminate\Support\Facades {
final class Http {
    public static array $calls=[];public static mixed $next=null;
    public static function withOptions(array $options): object {return new class($options){
        private array $cfg;public function __construct(array $options){$this->cfg=['options'=>$options];}
        public function connectTimeout(int $n):self{$this->cfg['connect']=$n;return $this;}public function timeout(int $n):self{$this->cfg['timeout']=$n;return $this;}
        public function withToken(string $s):self{$this->cfg['token']=$s;return $this;}public function acceptJson():self{$this->cfg['accept']='json';return $this;}
        public function post(string $url,array $payload):object{return $this->run('POST',$url,$payload);}public function get(string $url,array $payload):object{return $this->run('GET',$url,$payload);}
        private function run(string $method,string $url,array $payload):object{Http::$calls[]=$this->cfg+compact('method','url','payload');if(Http::$next instanceof \Throwable)throw Http::$next;return Http::$next;}
    };}
}
}
namespace {
require __DIR__.'/bootstrap.php';
use App\Ksan\{AiGateway,AiFailure};use Illuminate\Support\Facades\Http;
final class GatewayResponse {public function __construct(private int $code,private mixed $j=[],private string $bytes=''){} public function successful():bool{return $this->code>=200&&$this->code<300;}public function status():int{return $this->code;}public function json(?string $key=null):mixed{return $key?($this->j[$key]??null):$this->j;}public function body():string{return $this->bytes;}public function header(string $k):?string{return null;}}
$n=0;$fail=[];function gc(bool $b,string $s):void{global $n,$fail;$n++;if(!$b){$fail[]=$s;echo "FAIL $s\n";}}
function ge(callable $f,string $reason,string $s):void{try{$f();gc(false,$s);}catch(AiFailure $e){gc($e->reason===$reason,$s.' ['.$e->reason.']');}}
$a=['provider'=>'venice','endpoint'=>'https://fixture.invalid/api/v1/chat/completions','key'=>'fixture-secret','model'=>'fixture-model','proxy'=>'','timeout'=>90,'connect_timeout'=>25];
Http::$next=new GatewayResponse(200,['data'=>[['id'=>'vision-test','model_spec'=>['maxCompletionTokens'=>8192,'capabilities'=>['supportsVision'=>true,'supportsMultipleImages'=>true],'offline'=>false]],['id'=>'offline-test','model_spec'=>['offline'=>true]]]]);
$m=AiGateway::models($a);gc(count($m)===2&&$m[0]['vision']&&$m[0]['multiple_images']&&$m[1]['offline'],'provider capabilities parsed');gc($m[0]['max_completion_tokens']===8192&&$m[1]['max_completion_tokens']===null,'model output cap shown when provided, unknown stays null');$c=end(Http::$calls);gc($c['url']==='https://fixture.invalid/api/v1/models'&&$c['payload']===['type'=>'text'],'models same configured origin and API prefix');gc($c['connect']===25&&$c['timeout']===60,'model lookup bounded connect/total timeout');gc($c['options']['verify']===true&&$c['options']['allow_redirects']===false,'TLS verified and redirect rejected');gc($c['token']==='fixture-secret'&&$c['options']['proxy']==='','explicit credential and no environmental proxy bypass');
AiGateway::models($a,'inpaint');gc(end(Http::$calls)['payload']===['type'=>'inpaint'],'edit model catalog uses inpaint type');
Http::$next=new GatewayResponse(200,'not an object');ge(fn()=>AiGateway::models($a),'invalid_response','malformed model response safe');Http::$next=new GatewayResponse(401,'not an object');ge(fn()=>AiGateway::models($a),'authentication','non-JSON auth failure classified');
ge(fn()=>AiGateway::models($a,'arbitrary'),'invalid_request','unsupported model kind refused');ge(fn()=>AiGateway::models(array_replace($a,['endpoint'=>'https://fixture.invalid/other'])),'provider_configuration','invalid chat endpoint refused');ge(fn()=>AiGateway::models(array_replace($a,['endpoint'=>'http://fixture.invalid/api/v1/chat/completions'])),'provider_configuration','remote cleartext endpoint refused by default');
$count=count(Http::$calls);ge(fn()=>AiGateway::models(array_replace($a,['proxy'=>'ftp://secret@proxy.invalid'])),'proxy_configuration','invalid proxy fails closed');gc(count(Http::$calls)===$count,'invalid proxy never falls back to direct request');
if(!function_exists('curl_init')){ge(fn()=>AiGateway::models(array_replace($a,['proxy'=>'socks5h://127.0.0.1:9050'])),'proxy_configuration','SOCKS without curl fails closed');}
Http::$next=new GatewayResponse(200,['choices'=>[['message'=>['content'=>'OK']]]]);$r=AiGateway::chat($a,['model'=>'fixture-model','messages'=>[['role'=>'user','content'=>'OK']]],45);gc($r['status']===200&&end(Http::$calls)['timeout']===45,'health chat uses same configured endpoint with probe timeout');
// PNG fixture from this repository, not a real user upload.
function chunk18(string $type,string $data):string{return pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));}
$png="\x89PNG\r\n\x1a\n".chunk18('IHDR',pack('NNCCCCC',256,256,8,2,0,0,0)).chunk18('IDAT',gzcompress(str_repeat("\0".str_repeat("\x80\x80\x80",256),256))).chunk18('IEND','');$size=getimagesizefromstring($png);gc($size[0]*$size[1]>=65536,'image fixture meets provider minimum area');
Http::$next=new GatewayResponse(200,[],$png);$result=AiGateway::editImage($a,'fixture-edit','Убрать лишнюю тень',$png,180);$c=end(Http::$calls);gc($result['bytes']===$png&&$result['mime']==='image/png','binary image response accepted and preserved');gc($c['url']==='https://fixture.invalid/api/v1/image/edit'&&$c['payload']['image']===base64_encode($png)&&$c['payload']['model']==='fixture-edit','image JSON contains raw base64 and chosen model');gc($c['timeout']===180&&$c['connect']===25,'image timeout configurable');
$count=count(Http::$calls);Http::$next=new \RuntimeException('timeout with secret');ge(fn()=>AiGateway::editImage($a,'fixture-edit','edit',$png,180),'network','image transport exception sanitized');gc(count(Http::$calls)===$count+1,'paid image request is never automatically resubmitted');
Http::$next=new GatewayResponse(200,[],'<html>not image</html>');ge(fn()=>AiGateway::editImage($a,'fixture-edit','edit',$png,180),'invalid_response','HTML error never saved as generated image');ge(fn()=>AiGateway::editImage($a,'fixture-edit','edit','fake',180),'image_dimensions','invalid image rejected before request');ge(fn()=>AiGateway::editImage(array_replace($a,['provider'=>'openai-compatible']),'fixture-edit','edit',$png,180),'image_not_configured','image adapter not claimed for other providers');
echo json_encode(['checks'=>$n,'failed'=>count($fail),'failures'=>$fail,'scope'=>'real AiGateway with controlled Illuminate HTTP double; no live provider or proxy'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($fail?1:0);
}
