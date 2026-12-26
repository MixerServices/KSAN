<?php
declare(strict_types=1);
namespace App\Ksan\Parser;

/** Each enabled account is a unique claimed task. No fallback to a different account. */
final class AccountCheckWorker
{
    public function __construct(private Runner $runner,private SyncStore $tasks){}
    public function run(int $run,array $overrides=[],?callable $event=null,?callable $stop=null,int $budget=3600): array
    {
        $r=$this->tasks->run($run);if(!$r||$r['mode']!=='accounts')throw new ParserException('SYNC_CONTEXT','Нужен запуск проверки аккаунтов.');
        $event??=static function(string $e,array $d):void{};$stop??=static fn():bool=>false;$busy=false;$deferred=[];$end=microtime(true)+max(1,$budget);
        while(!$stop()&&microtime(true)<$end){
            $task=$this->tasks->claim($run,'accounts',$deferred);if(!$task)break;
            $pulseAt=0.;$shouldStop=function()use($stop,$task,&$pulseAt):bool{
                if($stop())return true;
                if(microtime(true)>=$pulseAt){$this->tasks->heartbeat($task);$pulseAt=microtime(true)+5;}
                return false;
            };
            try{
                $event('account_check_started',['account_id'=>(int)$task['target'],'run_id'=>$run]);
                $out=$this->runner->run((string)$r['platform_id'],(string)$task['target'],'auth.verify',0,$overrides,event:$event,stop:$shouldStop,strictAccount:true);
                $code=$out['error_code']??null;
                if(in_array($code,['NO_FREE_ACCOUNTS','MARKETPLACE_BUSY','SETTINGS_BUSY','PROFILE_BUSY','EXTERNAL_PROFILE_LOCK'],true)&&empty($out['account_id'])){
                    $this->tasks->defer($task);$deferred[]=(int)$task['id'];$busy=true;$event('account_check_busy',['account_id'=>(int)$task['target']]);continue;
                }
                $ok=in_array($out['status'],['succeeded','closed'],true)&&($out['stage']['authentication']??'')==='authenticated';
                $this->tasks->finish($task,$ok?null:($code??'AUTH_UNCONFIRMED'));
                $event('account_check_finished',['account_id'=>(int)$task['target'],'ok'=>$ok,'reason'=>$ok?null:($code??'AUTH_UNCONFIRMED')]);
            }catch(\Throwable $e){$safe=ParserException::safe($e);$this->tasks->finish($task,$safe->reason);if($safe->reason==='CANCELLED')break;$event('account_check_finished',['account_id'=>(int)$task['target'],'ok'=>false,'reason'=>$safe->reason]);}
            finally{$task['lease']->release();}
        }
        $done=$this->tasks->settle($run);$counts=$this->tasks->counts($run);
        return ['status'=>$stop()?'cancelled':(($counts['failed']??0)>0?'failed':'succeeded'),'busy'=>$busy,'done'=>$done,'counts'=>$counts];
    }
}
