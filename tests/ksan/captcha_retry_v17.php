<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Captcha\{Manager,RuCaptcha,CaptchaException};
use App\Ksan\Captcha\Contracts\Transport;
$checks=[];
function ck(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $n\n");}
final class RetryTransport implements Transport{
 public array $create=[],$poll=[],$calls=[];public ?Closure $action=null;
 public function post(string $url,array $body,float $timeout):array{$phase=str_ends_with($url,'createTask')?'create':'poll';$this->calls[]=[$phase,$body['taskId']??null,$timeout];if($this->action)($this->action)();$r=array_shift($this->$phase);if($r instanceof Throwable)throw $r;if(!is_array($r))throw new RuntimeException('missing fixture');return $r;}
}
function fixture(array $policy=[]):array{$http=new RetryTransport;$clock=new class{public float $t=1000;public array $events=[];};$provider=new RuCaptcha($http,'test-secret-api');$manager=new Manager(['rucaptcha'=>[]],fn()=>$provider,fn()=>$clock->t,function($ms)use($clock){$clock->t+=$ms/1000;},$policy);return [$http,$clock,$manager];}
function event(object $clock):Closure{return function($n,$d)use($clock){$clock->events[]=[$n,$d];};}
function error():CaptchaException{return new CaptchaException('CAPTCHA_TRANSPORT_ERROR','test timeout');}
$ready=['errorId'=>0,'status'=>'ready','solution'=>['text'=>'1234']];$created=['errorId'=>0,'taskId'=>5476];
$task=['type'=>'ImageToTextTask','body'=>'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aH8sAAAAASUVORK5CYII='];
[$http,$clock,$m]=fixture();$http->create=[error(),error(),$created];$http->poll=[$ready];
$r=$m->solve('rucaptcha',$task,180,null,event($clock));
ck($r->taskId===5476&&array_column($http->calls,0)===['create','create','create','poll'],'three creation attempts by default including first');
$retry=array_values(array_filter($clock->events,fn($e)=>$e[0]==='captcha_api_retry'));
ck(count($retry)===2&&$retry[0][1]['attempt']===2&&$retry[1][1]['attempt']===3,'retry events report exact request counts');
ck($retry[0][1]['duplicate_charge_possible']===true,'lost creation response explicitly warns about possible duplicate charge');
ck($clock->t>=1015&&$clock->t<1016,'creation backoff plus first poll minimum five seconds');
[$http,$clock,$m]=fixture();$http->create=[$created];$http->poll=[error(),error(),$ready];$r=$m->solve('rucaptcha',$task,180,null,event($clock));
ck(array_column($http->calls,0)===['create','poll','poll','poll']&&array_column(array_slice($http->calls,1),1)===[5476,5476,5476],'poll network retries retain same ID and never recreate paid task');
ck(count(array_filter($clock->events,fn($e)=>$e[0]==='captcha_task_created'))===1,'one creation event for known ID');
$retry=array_values(array_filter($clock->events,fn($e)=>$e[0]==='captcha_api_retry'));ck($retry[0][1]['duplicate_charge_possible']===false&&$retry[0][1]['task_id']===5476,'poll retry journal carries nonsecret existing task ID');
[$http,$clock,$m]=fixture();$http->create=[$created];$http->poll=[error(),error(),error(),$ready];
try{$m->solve('rucaptcha',$task,180);ck(false,'poll exhaustion fails');}catch(CaptchaException $e){ck($e->reason==='CAPTCHA_TRANSPORT_ERROR'&&$e->taskId===5476,'poll exhaustion retains ID in exception');}
ck(count($http->calls)===4,'no fourth poll/no replacement task after exhaustion');
[$http,$clock,$m]=fixture();$http->create=[error(),error(),error(),$created];
try{$m->solve('rucaptcha',$task,180);ck(false,'creation exhaustion fails');}catch(CaptchaException $e){ck($e->reason==='CAPTCHA_TRANSPORT_ERROR'&&$e->taskId===null,'unknown task ID not invented after lost create response');}
ck(count($http->calls)===3,'creation attempts capped at three');
foreach(['ERROR_KEY_DOES_NOT_EXIST','ERROR_ZERO_BALANCE','ERROR_CAPTCHA_UNSOLVABLE']as $reason){
 [$http,$clock,$m]=fixture();$http->create=[['errorId'=>1,'errorCode'=>$reason]];
 try{$m->solve('rucaptcha',$task,180);ck(false,'terminal API error');}catch(CaptchaException $e){ck($e->reason==='CAPTCHA_'.$reason&&count($http->calls)===1,'do not retry permanent error '.$reason);}
}
[$http,$clock,$m]=fixture(['create_attempts'=>1,'poll_attempts'=>2]);$http->create=[$created];$http->poll=[error(),$ready];ck($m->solve('rucaptcha',$task,180)->taskId===5476&&count($http->calls)===3,'configured phase limits used');
[$http,$clock,$m]=fixture();$http->poll=[error(),$ready];ck($m->await('rucaptcha',5476,180)->taskId===5476&&array_column($http->calls,0)===['poll','poll'],'await resumes an existing task without create');
[$http,$clock,$m]=fixture();$http->create=[$created];$http->poll=[['errorId'=>0,'status'=>'processing'],['errorId'=>0,'status'=>'processing'],['errorId'=>0,'status'=>'processing'],['errorId'=>0,'status'=>'processing'],$ready];
ck($m->solve('rucaptcha',$task,180)->text()==='1234'&&count($http->calls)===6,'processing is not a network error; continue until solution or total deadline');
[$http,$clock,$m]=fixture();$http->create=[error(),error(),$created];
try{$m->solve('rucaptcha',$task,3);ck(false,'short deadline');}catch(CaptchaException $e){ck($e->reason==='CAPTCHA_TIMEOUT'&&count($http->calls)===1&&$clock->t<=1003.001,'deadline bounds retry backoff');}
[$http,$clock,$m]=fixture();$http->create=[error(),$created];
try{$m->solve('rucaptcha',$task,180,function()use($clock){if($clock->t>=1000.3)throw new RuntimeException('STOP');});ck(false,'stop');}catch(RuntimeException $e){ck($e->getMessage()==='STOP'&&count($http->calls)===1&&$clock->t<1000.5,'stop/heartbeat checked during retry backoff');}
$report=['suite'=>'CAPTCHA retry policy v17','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'real Manager/RuCaptcha with scripted transport/fake clock, no paid API calls'];echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($report['failed']?1:0);
