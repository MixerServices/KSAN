<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
use App\Ksan\Parser\{Context,SyncStore,CollectionWriter,ParserException};
use App\Ksan\Parser\Stages\PageGate;
final class SyncWorker
{
    public function __construct(private PageGate $pages,private SyncStore $tasks,private CollectionWriter $writer,private ?\App\Ksan\MediaJobs $images=null){}
    public function run(Context $ctx,int $run,?string $only=null): array
    {
        $r=$this->tasks->run($run);if(!$r||(int)$r['platform_id']!==(int)$ctx->settings['platform_id'])throw new ParserException('SYNC_CONTEXT','Чужая синхронизация.');
        $end=microtime(true)+(int)($ctx->settings['collection']['run_timeout']??3600);$processed=0;$authenticated=false;
        while(microtime(true)<$end){
            $ctx->checkStop();$r=$this->tasks->run($run);if(!in_array($r['status']??'',['queued','running'],true))break;
            $task=$this->tasks->claim($run,$only);
            if(!$task){if($only!==null||$this->tasks->settle($run))break;$ctx->pause(1000);continue;}
            $heartbeatAt=0.0;
            $pulse=function()use($task,&$heartbeatAt){if(microtime(true)>=$heartbeatAt){$this->tasks->heartbeat($task);$heartbeatAt=microtime(true)+5;}};
            $writer=$this->writer->fenced(fn(\App\Ksan\Db $transactionDb)=>$this->tasks->heartbeat($task,$transactionDb));
            try{
                $pulse();
                $result=$ctx->withHeartbeat($pulse,function()use($task,$ctx,$writer){
                    if(in_array($task['kind'],\App\Ksan\Parser\InventoryStore::KINDS,true))return (new ProductCollector($this->pages,$writer,$this->tasks->inventory()))->run($ctx,$task);
                    return $task['kind']==='descriptions'?(new DescriptionCollector($this->pages,$writer))->run($ctx,$task['target']):(new Collector($this->pages,$writer,$this->images))->run($task['kind'].'.sync',$ctx,$task,$this->tasks);
                });
                if($task['kind']!=='product_commit'&&($result['authentication']??'')!=='authenticated'){$this->tasks->finish($task,'AUTH_UNCONFIRMED');return $result;}
                $this->tasks->complete($task,$result);$processed++;$authenticated=$authenticated||($result['authentication']??'')==='authenticated';
                $ctx->emit('sync_progress',['run_id'=>$run,'task_id'=>$task['id'],'kind'=>$task['kind'],'target'=>$task['target'],'processed'=>$processed,'counts'=>$this->tasks->counts($run)]);
            }catch(\Throwable $e){
                $safe=ParserException::safe($e);$this->tasks->finish($task,$safe->reason);
                $ctx->emit('sync_task_error',['run_id'=>$run,'task_id'=>$task['id'],'kind'=>$task['kind'],'target'=>$task['target'],'reason'=>$safe->reason]);
                if(!str_starts_with($safe->reason,'PRODUCT_')&&!in_array($safe->reason,['DESCRIPTION_SELECTOR','DESCRIPTION_CARD_MISSING','DESCRIPTION_DATA','SALES_INVALID','COLLECTION_EMPTY','COLLECTION_PAGE_REPEAT','COLLECTION_DATA','DISTRICT_SELECTOR','DISTRICT_CITY_MISMATCH','DISTRICT_CITY_MISSING','DISTRICT_DATA','DISTRICT_CONFLICT'],true))throw $e;
            }
            finally{$task['lease']->release();}
            $ctx->pause((int)($ctx->settings['collection']['pause_ms']??500));
        }
        $this->tasks->settle($run);
        return ['stage'=>$authenticated?'authenticated':'opened','authentication'=>$authenticated?'authenticated':'unknown','sync_run'=>$run,'processed'=>$processed];
    }
}
