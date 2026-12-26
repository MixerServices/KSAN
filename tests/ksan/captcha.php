<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Captcha\{CaptchaException,Manager,RuCaptcha,Tasks,Result};
use App\Ksan\Captcha\Contracts\Transport;
$checks=[];
function ck(bool $v,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];if(!$v||in_array('--verbose',$GLOBALS['argv'],true))fwrite(STDERR,($v?'PASS ':'FAIL ').$name."\n");}
function fail(callable $fn,string $reason,string $name):void{try{$fn();ck(false,$name);}catch(CaptchaException $e){ck($e->reason===$reason,$name.' ('.$e->reason.')');ck(!str_contains($e->getMessage(),'DO-NOT-LOG'),$name.' safe message');}}
final class FakeCaptchaTransport implements Transport {
    public array $calls=[],$responses=[];public ?Closure $action=null;
    public function post(string $url,array $body,float $timeout):array{$this->calls[]=[$url,$body,$timeout];if($this->action)($this->action)($url,$body);$r=array_shift($this->responses);if($r instanceof Throwable)throw $r;if(!is_array($r))throw new RuntimeException('DO-NOT-LOG missing fixture');return $r;}
}
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aH8sAAAAASUVORK5CYII=');
$task=Tasks::image($png,['case'=>true,'numeric'=>1]);
ck($task['type']==='ImageToTextTask'&&base64_decode($task['body'])===$png,'image builder retains only supplied bytes');
ck(Tasks::text('fixture question')===['type'=>'TextCaptchaTask','comment'=>'fixture question'],'text task uses documented comment key, not body');
foreach([['body'=>'secret'],['proxy'=>'secret'],['numeric'=>8],['case'=>'true'],['maxLength'=>1,'minLength'=>2]]as $invalid)fail(fn()=>Tasks::image($png,$invalid),'CAPTCHA_TASK_INVALID','rejects bad image options '.implode(',',array_keys($invalid)));
fail(fn()=>Tasks::image(str_repeat('x',100001)),'CAPTCHA_IMAGE_SIZE','oversized image refused');
fail(fn()=>Tasks::image('not an image'),'CAPTCHA_IMAGE_INVALID','invalid binary refused');
fail(fn()=>Tasks::validate(['type'=>'TurnstileTaskProxyless','websiteURL'=>'https://fixture.example']),'CAPTCHA_TASK_UNSUPPORTED','unimplemented token types not falsely advertised');
fail(fn()=>Tasks::validate(['type'=>'TextCaptchaTask','body'=>'wrong']),'CAPTCHA_TASK_UNSUPPORTED','wrong text spec refused');
fail(fn()=>Tasks::validate($task+['clientKey'=>'DO-NOT-LOG']),'CAPTCHA_TASK_INVALID','cannot override client key through task');
$h=new FakeCaptchaTransport;$api=new RuCaptcha($h,'DO-NOT-LOG-key');
$h->responses=[['errorId'=>0,'taskId'=>74372499131],['errorId'=>0,'status'=>'processing'],['errorId'=>0,'status'=>'ready','solution'=>['text'=>'DO-NOT-LOG-answer'],'cost'=>'0.123'],['errorId'=>0,'balance'=>1.5],['errorId'=>0,'status'=>'success'],['errorId'=>0,'status'=>'success']];
$id=$api->createTask($task);ck($id===74372499131,'64-bit taskId retained');
ck($h->calls[0][0]==='https://api.rucaptcha.com/createTask'&&$h->calls[0][1]['clientKey']==='DO-NOT-LOG-key','fixed endpoint and clientKey');
ck($h->calls[0][1]['languagePool']==='en','documented languagePool default');
ck($api->getTaskResult($id)->status==='processing','processing distinct from ready');
$result=$api->getTaskResult($id);ck($result->text()==='DO-NOT-LOG-answer','solution accessible explicitly');
ck(!str_contains(json_encode($result),'DO-NOT-LOG'),'JSON result contains metadata only');
ob_start();var_dump($api,$result);$debug=ob_get_clean();ck(!str_contains($debug,'DO-NOT-LOG'),'debug hides key and solution');
fail(fn()=>serialize($api),'CAPTCHA_SECRET_SERIALIZATION','API client cannot enter queue payload');
fail(fn()=>serialize($result),'CAPTCHA_SECRET_SERIALIZATION','solution object cannot enter queue payload');
ck($api->getBalance()===1.5,'balance parsed');$api->reportCorrect($id);$api->reportIncorrect($id);
ck(str_ends_with($h->calls[4][0],'/reportCorrect')&&str_ends_with($h->calls[5][0],'/reportIncorrect'),'explicit feedback endpoints');
$empty=new RuCaptcha($h,'');$n=count($h->calls);fail(fn()=>$empty->getBalance(),'CAPTCHA_KEY_MISSING','missing key fails locally');ck(count($h->calls)===$n,'missing key sends no request');
foreach([
 [[], 'CAPTCHA_RESPONSE_INVALID'],[['errorId'=>'0'],'CAPTCHA_RESPONSE_INVALID'],[['errorId'=>0,'taskId'=>'12'],'CAPTCHA_RESPONSE_INVALID'],
 [['errorId'=>0,'taskId'=>0],'CAPTCHA_RESPONSE_INVALID'],[['errorId'=>1,'errorCode'=>'ERROR_ZERO_BALANCE','errorDescription'=>'DO-NOT-LOG body'],'CAPTCHA_ERROR_ZERO_BALANCE'],
 [['errorId'=>1,'errorCode'=>'DO-NOT-LOG malicious','errorDescription'=>'DO-NOT-LOG'],'CAPTCHA_PROVIDER_ERROR'],
 [new RuntimeException('DO-NOT-LOG request'),'CAPTCHA_TRANSPORT_ERROR'],
]as $i=>[$response,$reason]){
 $h->responses=[$response];$n=count($h->calls);fail(fn()=>$api->createTask($task),$reason,'API failure '.$i);ck(count($h->calls)===$n+1,'create is never retried '.$i);
}
$h->responses=[['errorId'=>0,'status'=>'not-ready']];fail(fn()=>$api->getTaskResult(1),'CAPTCHA_RESPONSE_INVALID','unknown result status fails');
$h->responses=[['errorId'=>0,'balance'=>'DO-NOT-LOG']];fail(fn()=>$api->getBalance(),'CAPTCHA_RESPONSE_INVALID','non-numeric balance fails');
$h->responses=[['errorId'=>0,'status'=>'ready','solution'=>['text'=>'0']]];ck($api->getTaskResult(1)->text()==='0','zero is a valid answer');
fail(fn()=>(new Result(1,'ready',['text'=>"bad\n"]))->text(),'CAPTCHA_RESULT_INVALID','multiline/control answer rejected');
// Deterministic fake clock: no network, no real waiting.
$clock=new class {public float $time=1000;};$h=new FakeCaptchaTransport;$api=new RuCaptcha($h,'fixture-key');
$defs=['rucaptcha'=>['label'=>'RuCaptcha'],'second'=>['label'=>'Second fixture']];
$manager=new Manager($defs,fn()=>$api,fn()=>$clock->time,function(int $ms)use($clock){$clock->time+=$ms/1000;});
ck(count($manager->options(true))===4,'registry adds a second provider without view changes');
fail(fn()=>$manager->provider('missing'),'CAPTCHA_PROVIDER_UNKNOWN','unknown provider not substituted');
fail(fn()=>$manager->provider('none'),'CAPTCHA_PROVIDER_INVALID','disabled is not a real provider');
$h->responses=[['errorId'=>0,'taskId'=>12],['errorId'=>0,'status'=>'processing'],['errorId'=>0,'status'=>'ready','solution'=>['text'=>'ok'],'cost'=>'0.001']];
$events=[];$stamps=[];$h->action=function()use($clock,&$stamps){$stamps[]=$clock->time;};
$r=$manager->solve('rucaptcha',Tasks::text('fixture'),120,event:function($e,$d)use(&$events){$events[]=[$e,$d];});
ck($r->text()==='ok'&&count($h->calls)===3,'create once, poll same task until ready');
ck($stamps[1]-$stamps[0]>=4.99&&$stamps[2]-$stamps[1]>=4.99,'poll spacing minimum five seconds');
ck(array_column($events,0)===['captcha_task_created','captcha_task_ready'],'safe lifecycle event names');
ck(!str_contains(json_encode($events),'fixture')&&!str_contains(json_encode($events),'clientKey'),'events omit questions and keys');
$h->calls=[];$h->responses=[['errorId'=>0,'taskId'=>20],['errorId'=>0,'status'=>'processing']];
fail(fn()=>$manager->solve('rucaptcha',Tasks::text('fixture'),6),'CAPTCHA_TIMEOUT','finite whole-task timeout');
ck(count($h->calls)===2,'timeout does not create another paid task');
$h->calls=[];$h->responses=[['errorId'=>0,'status'=>'ready','solution'=>['text'=>'resume']]];
ck($manager->await('rucaptcha',20,6)->text()==='resume'&&count($h->calls)===1,'await resumes task without createTask');
$h->calls=[];try{$manager->solve('rucaptcha',$task,120,static function(){throw new RuntimeException('cancelled');});ck(false,'cancel');}catch(RuntimeException $e){ck($e->getMessage()==='cancelled'&&!$h->calls,'cancel before submit sends no request');}
$h->calls=[];$h->responses=[['errorId'=>0,'taskId'=>21]];$stopAt=$clock->time+1;
try{$manager->solve('rucaptcha',$task,120,function()use($clock,$stopAt){if($clock->time>=$stopAt)throw new RuntimeException('cancelled');});ck(false,'cancel polling');}catch(RuntimeException){ck(count($h->calls)===1,'cancel polling prevents further requests');}
$h->calls=[];$h->responses=[['errorId'=>0,'taskId'=>22],['errorId'=>0,'status'=>'ready','solution'=>['text'=>'late']]];$h->action=function($url)use($clock){if(str_ends_with($url,'getTaskResult'))$clock->time+=10;};
fail(fn()=>$manager->solve('rucaptcha',$task,6),'CAPTCHA_TIMEOUT','late successful response is not accepted');
ck($h->calls[1][2]<=1.01,'HTTP receives remaining deadline, not a fresh full timeout');
$report=['suite'=>'Captcha API core','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'fake transport + fake clock; no network, no paid tasks'];echo json_encode($report,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit($report['failed']?1:0);
