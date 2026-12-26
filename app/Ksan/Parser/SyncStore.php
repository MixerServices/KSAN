<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Db;

/** Общая очередь страниц. SQLite claim + fencing-token + flock на весь срок задания. */
final class SyncStore
{
    private \Closure $clock;
    public function __construct(private Db $db,private string $root,?\Closure $clock=null){$this->clock=$clock??static fn():int=>time();}
    public function run(int $id): ?array{return $this->db->one('SELECT * FROM parser_sync_runs WHERE id=?',[$id]);}
    public function latest(int $platform): ?array{return $this->db->one('SELECT * FROM parser_sync_runs WHERE platform_id=? ORDER BY id DESC LIMIT 1',[$platform]);}
    public function inventory(): InventoryStore{return new InventoryStore($this->db);}
    public function productScope(int $run): ?string{$v=$this->db->value('SELECT store_external_id FROM inventory_sync_scope WHERE run_id=?',[$run]);return is_string($v)?$v:null;}
    public function start(int $platform,string $mode='full',int $workers=5,?string $store=null): array
    {
        if(!in_array($mode,['full','cities','districts','categories','delivery','sellers','descriptions','accounts','products'],true)||$workers<1||$workers>5)throw new ParserException('SYNC_ARGUMENTS','Проверьте режим и число потоков 1–5.');
        if($store!==null){InventoryValues::id($store);if($mode!=='products')throw new ParserException('PRODUCT_SCOPE','--store доступен только для --products.');}
        $configuration=Lease::configuration($this->root,$platform,2000);$legacy=[];
        try{foreach(['cities-sync','districts-sync','categories-sync','sellers-sync']as $step)$legacy[]=Lease::profile($this->root,'legacy-collection-'.$platform,$step);}
        catch(ParserException $e){throw new ParserException('SYNC_LEGACY_BUSY','Сначала остановите отдельный сборщик старой версии (cities.sync/categories.sync/sellers.sync).');}
        return $this->db->transaction(function()use($platform,$mode,$workers,$store){
            $p=$this->db->one('SELECT p.status,p.is_edit_locked,s.enabled,s.module FROM platforms p JOIN parser_platform_settings s ON s.platform_id=p.id WHERE p.id=?',[$platform]);
            if(!$p||!$p['enabled']||$p['is_edit_locked']||$p['module']!=='bumerang')throw new ParserException('SYNC_DISABLED','Нужен включённый адаптер Bumerang и незаблокированная площадка.');
            if($store!==null&&!$this->db->value('SELECT 1 FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.platform_id=? AND c.external_id=? AND c.is_edit_locked=0 AND s.is_edit_locked=0',[$platform,$store]))throw new ParserException('PRODUCT_STORE_MISSING','Магазин не найден либо защищён от изменений.');
            if($old=$this->db->one("SELECT * FROM parser_sync_runs WHERE platform_id=? AND status IN('queued','running')",[$platform])){
                if($old['mode']==='full'&&$mode==='products')return $old+['created'=>false];
                if($old['mode']==='products'&&$mode==='products'&&$this->productScope((int)$old['id'])!==null&&$this->productScope((int)$old['id'])!==$store)throw new ParserException('SYNC_ACTIVE_SCOPE','Уже выполняется другой магазин. Завершите текущий запуск либо продолжите его через --resume.');
                if($old['mode']!==$mode)throw new ParserException('SYNC_ACTIVE_MODE','Уже выполняется другой режим. Завершите/остановите его либо продолжите текущий запуск.');
                return $old+['created'=>false];
            }
            $now=($this->clock)();$id=$this->db->insert('parser_sync_runs',['platform_id'=>$platform,'mode'=>$mode,'status'=>'queued','created_at'=>$now,'updated_at'=>$now,'requested_workers'=>$workers]);
            if($mode==='full')foreach(['cities','categories','delivery','sellers']as $kind)$this->enqueue($id,$kind,'1');
            elseif(in_array($mode,['cities','categories','delivery','sellers'],true))$this->enqueue($id,$mode,'1');
            if($mode==='districts')$this->enqueueDistricts($id,$platform);
            if($mode==='accounts')foreach($this->db->all('SELECT id FROM parser_accounts WHERE platform_id=? AND enabled=1 ORDER BY id',[$platform])as $a)$this->enqueue($id,'accounts',(string)$a['id']);
            if(in_array($mode,['full','descriptions'],true))$this->db->run("INSERT OR IGNORE INTO parser_sync_tasks(run_id,kind,target,updated_at) SELECT ?,'descriptions',c.external_id,? FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.platform_id=? AND c.is_edit_locked=0 AND s.is_edit_locked=0 AND c.external_id<>'' AND c.external_id NOT GLOB '*[^0-9]*' AND length(c.external_id)<=18",[$id,$now,$platform]);
            if($mode==='products')$this->db->insert('inventory_sync_scope',['run_id'=>$id,'store_external_id'=>$store]);
            if(in_array($mode,['full','products'],true))$this->inventory()->seed($this,$id,$platform,$store);
            return $this->run($id)+['created'=>true];
        });
    }
    public function enqueue(int $run,string $kind,string $target): void
    {
        if(!in_array($kind,['cities','districts','categories','delivery','sellers','descriptions','accounts',...InventoryStore::KINDS],true)||!preg_match('/^[0-9]{1,18}$/D',$target))throw new ParserException('SYNC_TARGET','Недопустимое задание.');
        $this->db->run("INSERT OR IGNORE INTO parser_sync_tasks(run_id,kind,target,updated_at) SELECT ?,?,?,? WHERE EXISTS(SELECT 1 FROM parser_sync_runs WHERE id=? AND status IN('queued','running'))",[$run,$kind,$target,($this->clock)(),$run]);
    }
    /** Возвращённый lease держать до commit результата; после SIGKILL ОС отпустит flock. */
    public function claim(int $run,?string $only=null,array $exclude=[]): ?array
    {
        return $this->db->transaction(function()use($run,$only,$exclude){
            $r=$this->run($run);if(!$r||!in_array($r['status'],['queued','running'],true))return null;
            $now=($this->clock)();$params=[$run,$now];$filter='';if($only!==null){$filter=' AND kind=?';$params[]=$only;}
            $exclude=array_values(array_unique(array_filter(array_map('intval',$exclude),fn($id)=>$id>0)));
            if($exclude){$filter.=' AND id NOT IN('.implode(',',array_fill(0,count($exclude),'?')).')';array_push($params,...$exclude);}
            if($r['mode']==='full')$filter.=" AND (kind NOT LIKE 'product_%' OR NOT EXISTS(SELECT 1 FROM parser_sync_tasks pre WHERE pre.run_id=parser_sync_tasks.run_id AND pre.kind IN('cities','districts','categories','delivery','sellers') AND pre.status IN('pending','running')))";
            $filter.=" AND (kind<>'product_detail' OR NOT EXISTS(SELECT 1 FROM inventory_scan_tasks self JOIN inventory_scan_tasks child ON child.scan_id=self.scan_id JOIN parser_sync_tasks page ON page.id=child.task_id WHERE self.task_id=parser_sync_tasks.id AND page.kind='product_page' AND page.status IN('pending','running')))";
            $rows=$this->db->all("SELECT * FROM parser_sync_tasks WHERE run_id=? AND (status='pending' OR (status='running' AND lease_until<?))".$filter." ORDER BY CASE kind WHEN 'product_commit' THEN 0 WHEN 'cities' THEN 1 WHEN 'districts' THEN 2 WHEN 'categories' THEN 3 WHEN 'delivery' THEN 3 WHEN 'sellers' THEN 4 WHEN 'descriptions' THEN 5 WHEN 'product_store' THEN 6 WHEN 'product_page' THEN 7 WHEN 'product_detail' THEN 8 WHEN 'product_stock' THEN 9 ELSE 10 END,id LIMIT 100",$params);
            foreach($rows as $task){
                try{$lease=Lease::profile($this->root,'sync-'.$r['platform_id'],in_array($task['kind'],InventoryStore::KINDS,true)?$this->inventory()->lockKey($task):$task['kind'].'-'.$task['target']);}catch(ParserException $e){if($e->reason==='PROFILE_BUSY')continue;throw $e;}
                if((int)$task['attempts']>=3){
                    $this->db->run("UPDATE parser_sync_tasks SET status='failed',owner=NULL,lease_until=NULL,error_code='SYNC_RETRY_LIMIT',updated_at=? WHERE id=?",[$now,$task['id']]);$lease->release();continue;
                }
                $token=bin2hex(random_bytes(16));$this->db->run("UPDATE parser_sync_tasks SET status='running',owner=?,lease_until=?,attempts=attempts+1,updated_at=? WHERE id=?",[$token,$now+180,$now,$task['id']]);
                $this->db->run("UPDATE parser_sync_runs SET status='running',updated_at=? WHERE id=?",[$now,$run]);
                return array_replace($task,['owner'=>$token,'lease'=>$lease,'platform_id'=>(int)$r['platform_id'],'status'=>'running']);
            }return null;
        });
    }
    public function heartbeat(array $task,?Db $transactionDb=null): void
    {
        $n=($transactionDb??$this->db)->run("UPDATE parser_sync_tasks SET lease_until=?,updated_at=? WHERE id=? AND owner=? AND status='running' AND EXISTS(SELECT 1 FROM parser_sync_runs WHERE id=? AND status IN('queued','running'))",[($this->clock)()+180,($this->clock)(),$task['id'],$task['owner'],$task['run_id']]);
        if($n!==1)throw new ParserException('CANCELLED','Синхронизация остановлена или задание передано другому работнику.');
    }
    public function fingerprint(array $task,string $signature): void
    {
        $this->db->transaction(function()use($task,$signature){
            $this->heartbeat($task);
            $other=$this->db->value('SELECT id FROM parser_sync_tasks WHERE run_id=? AND kind=? AND fingerprint=? AND id<>?',[$task['run_id'],$task['kind'],$signature,$task['id']]);
            if($other)throw new ParserException('COLLECTION_PAGE_REPEAT','Другая страница вернула тот же набор магазинов. Проверьте пагинацию.');
            $this->db->run("UPDATE parser_sync_tasks SET fingerprint=? WHERE id=? AND owner=? AND status='running'",[$signature,$task['id'],$task['owner']]);
        });
    }
    /** Enqueue newly discovered pages once, then atomically acknowledge the current task. */
    public function complete(array $task,array $result): void
    {
        $this->db->transaction(function()use($task,$result){
            $this->heartbeat($task);$run=(int)$task['run_id'];
            if(in_array($task['kind'],InventoryStore::KINDS,true))$this->inventory()->record($task,$result,$this);
            // City import has committed. Fan-out + acknowledgement share one transaction:
            // workers cannot see the parent done without its unique child tasks.
            if($task['kind']==='cities')$this->enqueueDistricts($run,(int)$this->run($run)['platform_id']);
            if($task['kind']==='sellers'){
                $last=(int)($result['last_page']??1);if($last<1||$last>10000)throw new ParserException('COLLECTION_PAGE_LIMIT','Недопустимое число страниц.');
                $known=(int)$this->db->value("SELECT COALESCE(MAX(CAST(target AS INTEGER)),1) FROM parser_sync_tasks WHERE run_id=? AND kind='sellers'",[$run]);
                for($page=$known+1;$page<=$last;$page++)$this->enqueue($run,'sellers',(string)$page);
                if(($this->run($run)['mode']??'')==='full')foreach($result['discovered_ids']??[]as $id){$this->enqueue($run,'descriptions',(string)$id);$this->inventory()->seed($this,$run,(int)$this->run($run)['platform_id'],(string)$id,false);}
            }
            $this->finish($task);
        });
    }
    private function enqueueDistricts(int $run,int $platform): void
    {
        $this->db->run("INSERT OR IGNORE INTO parser_sync_tasks(run_id,kind,target,updated_at)
            SELECT ?,'districts',c.external_id,? FROM platform_cities c
            WHERE c.platform_id=? AND c.is_edit_locked=0 AND c.external_id<>''
              AND c.external_id NOT GLOB '*[^0-9]*' AND length(c.external_id)<=18
              AND EXISTS(SELECT 1 FROM parser_sync_runs WHERE id=? AND status IN('queued','running')) ORDER BY c.id",
            [$run,($this->clock)(),$platform,$run]);
    }
    public function finish(array $task,?string $error=null): void
    {
        if($error!==null&&!preg_match('/^[A-Z0-9_]{1,80}$/D',$error))$error='SYNC_FAILED';
        $this->db->transaction(function()use($task,$error){
            $this->db->run("UPDATE parser_sync_tasks SET status=?,owner=NULL,lease_until=NULL,error_code=?,updated_at=? WHERE id=? AND owner=? AND status='running'",[$error?'failed':'done',$error,($this->clock)(),$task['id'],$task['owner']]);
            $this->settle((int)$task['run_id']);
        });
    }
    /** Busy profile is not an authentication failure and must not consume a task attempt. */
    public function defer(array $task): void
    {
        $this->db->run("UPDATE parser_sync_tasks SET status='pending',owner=NULL,lease_until=NULL,attempts=MAX(0,attempts-1),updated_at=? WHERE id=? AND owner=? AND status='running'",[($this->clock)(),$task['id'],$task['owner']]);
    }
    public function counts(int $run): array{return array_column($this->db->all('SELECT status,COUNT(*) AS total FROM parser_sync_tasks WHERE run_id=? GROUP BY status',[$run]),'total','status');}
    public function settle(int $run): bool
    {
        return $this->db->transaction(function()use($run){$r=$this->run($run);if($r&&in_array($r['status'],['queued','running'],true)&&in_array($r['mode'],['full','products'],true))$this->inventory()->advance($this,$run);$c=$this->counts($run);if(($c['pending']??0)+($c['running']??0)>0)return false;
            $this->db->run("UPDATE parser_sync_runs SET status=?,updated_at=? WHERE id=? AND status IN('queued','running')",[($c['failed']??0)>0?'failed':'done',($this->clock)(),$run]);return true;});
    }
    public function cancel(int $run): void
    {
        $this->db->transaction(function()use($run){$this->db->run("UPDATE parser_sync_runs SET status='cancelled',updated_at=? WHERE id=? AND status IN('queued','running')",[($this->clock)(),$run]);
            $this->db->run("UPDATE inventory_scans SET status='cancelled',completed_at=? WHERE run_id=? AND status='staging'",[gmdate('Y-m-d H:i:s'),$run]);
            $this->db->run("UPDATE parser_sync_tasks SET status='cancelled',owner=NULL,lease_until=NULL WHERE run_id=? AND status IN('pending','running')",[$run]);});
    }
}
