<?php
declare(strict_types=1);
namespace Illuminate\Contracts\Queue {interface ShouldQueue{}}
namespace Illuminate\Bus {trait Queueable{}}
namespace Illuminate\Foundation\Bus {trait Dispatchable{}}
namespace Illuminate\Queue {trait SerializesModels{}trait InteractsWithQueue {public array $released=[];public function release(int $delay):void{$this->released[]=$delay;}}}
namespace App\Ksan\Admin {final class SystemSettings {public function refresh():void{}}}
namespace App\Ksan\Parser {
 class Settings {public function platform(string $id,array $over=[]):array{return ['module'=>'bumerang','startup_timeout'=>30,'navigation_timeout'=>90,'auth_timeout'=>60,'command_timeout'=>30];}public function resolve(string $id,string $account,array $over=[]):array{return ['module'=>'bumerang','startup_timeout'=>30,'navigation_timeout'=>90,'auth_timeout'=>60,'command_timeout'=>30];}}
 class Runner {public array $args=[];public array $result=[];public function run(...$args):array{$this->args=$args;return $this->result;}}
}
namespace {
 require __DIR__.'/bootstrap.php';
 use App\Ksan\Parser\{Settings,Runner,ParserException};use App\Ksan\Parser\Jobs\RunParserJob;
 app()->services[\App\Ksan\Admin\SystemSettings::class]=new \App\Ksan\Admin\SystemSettings;
 $checks=[];function q23(bool $v,string $n):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)echo "FAIL $n\n";}
 foreach(['NO_FREE_ACCOUNTS','MARKETPLACE_BUSY','PROFILE_BUSY','EXTERNAL_PROFILE_LOCK','SETTINGS_BUSY']as $code){$runner=new Runner;$runner->result=['status'=>'failed','error_code'=>$code,'account_id'=>null];$job=new RunParserJob(1,1,'sellers.sync',0,true,RunParserJob::timeoutFor((new Settings)->platform('1'),0,'sellers.sync'));$job->handle($runner,new Settings);q23($job->released===[15],'busy queue released without another browser/captcha '.$code);}
 $runner=new Runner;$runner->result=['status'=>'succeeded','account_id'=>2];$job=new RunParserJob(1,1,'sellers.sync',0,true,RunParserJob::timeoutFor((new Settings)->platform('1'),0,'sellers.sync'),true);$job->handle($runner,new Settings);q23(!$job->released&&$runner->args['strictAccount']===true,'strict preference forwarded and success not released');
 foreach(['AUTH_REVIEW_REQUIRED','ACCOUNT_BLOCKED','CAPTCHA_TRANSPORT_ERROR','NAVIGATION_FAILED']as $code){$runner->result=['status'=>'failed','error_code'=>$code,'account_id'=>1];$job=new RunParserJob(1,1,'login',0,true,RunParserJob::timeoutFor((new Settings)->platform('1'),0,'sellers.sync'));try{$job->handle($runner,new Settings);q23(false,'actual error throws');}catch(ParserException $e){q23($e->reason===$code&&!$job->released,'real scenario error never retried/rotated '.$code);}}
 $runner->result=['status'=>'failed','error_code'=>'NO_FREE_ACCOUNTS','account_id'=>null];$job=new RunParserJob(1,0,'sellers.sync',0,true,RunParserJob::timeoutFor((new Settings)->platform('1'),0,'sellers.sync'));$job->waitUntil=time()-1;try{$job->handle($runner,new Settings);q23(false,'bounded wait');}catch(ParserException $e){q23($e->reason==='ACCOUNT_WAIT_TIMEOUT'&&!$job->released,'queue waiting stops at its deadline');}
 $legacy=new RunParserJob(1,0,'sellers.sync',0,true,RunParserJob::timeoutFor((new Settings)->platform('1'),0,'sellers.sync'));unset($legacy->waitUntil);try{$legacy->handle($runner,new Settings);q23(false,'old payload wait');}catch(ParserException $e){q23($e->reason==='QUEUE_REDISPATCH_REQUIRED','old serialized jobs cannot loop with a fresh deadline on every release');}
 q23($job->tries===0&&$job->maxExceptions===1,'release retries allowed but first real exception is final');q23($job->retryUntil()->getTimestamp()===$job->waitUntil+$job->timeout,'retry deadline allows actual run budget after waiting');
 echo json_encode(['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'Production job with framework/Runner doubles; no real Laravel worker'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit(count(array_filter($checks,fn($c)=>!$c['passed']))?1:0);
}
