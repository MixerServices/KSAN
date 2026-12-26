<?php
declare(strict_types=1);
require __DIR__.'/v36_fixture.php';
use App\Ksan\{Text,Db};use App\Ksan\Parser\{SyncStore,ParserException};
if(in_array($argv[1]??'',['--worker','--hold'],true)){
 [$file,$mode,$dir,$run,$worker]=$argv;$db=test_db($dir.'/catalog.sqlite');$tasks=new SyncStore($db,$dir.'/parser');
 if($mode==='--hold'){$t=$tasks->claim((int)$run);if(!$t)exit(8);file_put_contents($dir.'/held.json',Text::json(array_intersect_key($t,array_flip(['id','run_id','owner','target','kind','platform_id']))));sleep(45);exit(9);}
 $log=static function(string $event,array $t)use($dir,$worker){file_put_contents($dir.'/events.jsonl',Text::json(['event'=>$event,'task'=>(int)$t['id'],'kind'=>$t['kind'],'target'=>$t['target'],'worker'=>(int)$worker,'time'=>microtime(true)])."\n",FILE_APPEND|LOCK_EX);};
 file_put_contents($dir.'/ready-'.$worker,'1');$deadline=microtime(true)+35;while(!is_file($dir.'/go')){if(microtime(true)>$deadline)exit(2);usleep(10000);}
 while(microtime(true)<$deadline){$t=$tasks->claim((int)$run);if(!$t){if($tasks->settle((int)$run))exit(0);usleep(10000);continue;}
  try{$log('start',$t);usleep(30000);$target=$tasks->inventory()->target($t);$d=data36($t,$target);
   if($t['kind']==='product_page'){$d['last_page']=12;$d['rows']=[];for($j=0;$j<5;$j++)$d['rows'][]=['external_id'=>(string)(10000+($target['page']-1)*5+$j),'image_path'=>''];}
   if($t['kind']==='product_detail')$d['name']='Товар '.$target['product'];
   if($t['kind']==='product_stock'&&$target['city']==='196')$d=['ready'=>true,'rows'=>[['city_name'=>'Санкт-Петербург','district_name'=>'Приморский','note'=>'Тестовая точка','package'=>'0,5 кг','fulfillment'=>'Получение на складе','price'=>'199,90 ₽']],'empty'=>false];
   $tasks->complete($t,['product_data'=>$d]);$log('end',$t);
  }finally{$t['lease']->release();}
 }exit(3);
}
$checks=[];function ck36c(bool $v,string $s):void{global $checks;$checks[]=['name'=>$s,'passed'=>$v];if(!$v)fwrite(STDERR,"FAIL $s\n");}
extract(fixture36('concurrency'));$run=(int)$tasks->start($p,'products',5,'376')['id'];$workers=[];
for($i=0;$i<5;$i++){$proc=proc_open([PHP_BINARY,__FILE__,'--worker',$dir,(string)$run,(string)$i],[0=>['pipe','r'],1=>['file',$dir.'/worker-'.$i.'.out','w'],2=>['file',$dir.'/worker-'.$i.'.err','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('PROC');fclose($pipes[0]);$workers[]=$proc;}
$end=microtime(true)+10;while(count(glob($dir.'/ready-*'))<5&&microtime(true)<$end)usleep(10000);file_put_contents($dir.'/go','1');$codes=array_map('proc_close',$workers);
$events=array_map(fn($line)=>json_decode($line,true,512,JSON_THROW_ON_ERROR),file($dir.'/events.jsonl',FILE_IGNORE_NEW_LINES));$starts=array_values(array_filter($events,fn($e)=>$e['event']==='start'));
$active=[];$overlap=false;$peak=0;foreach($events as $e){$key=$e['kind'].':'.$e['target'];if($e['event']==='start'){if(isset($active[$key]))$overlap=true;$active[$key]=true;$peak=max($peak,count($active));}else unset($active[$key]);}
ck36c(count($codes)===5&&max($codes)===0&&min($codes)===0,'all five independent workers complete');
ck36c(count($starts)===194&&count(array_unique(array_column($starts,'task')))===194,'194 stages executed once: store, 12 lists, 60 details, 120 cities, commit');
ck36c(!$overlap&&!$active&&$peak>=2,'no same task active concurrently; actual parallel work observed');
ck36c(count(array_unique(array_column($starts,'worker')))===5,'all five workers participate in shared product queue');
ck36c($tasks->run($run)['status']==='done'&&$db->value('SELECT status FROM inventory_scans WHERE run_id=?',[$run])==='committed','campaign and atomic store snapshot complete');
ck36c((int)$db->value('SELECT COUNT(*) FROM platform_products')===60&&(int)$db->value('SELECT COUNT(*) FROM offers')===120,'60 distinct source products and 120 locality offers persisted');
ck36c((int)$db->value('SELECT COUNT(*) FROM inventory_history')===120,'single coherent history snapshot contains every position');
ck36c((int)$db->value("SELECT COUNT(*) FROM parser_sync_tasks WHERE run_id=? AND attempts<>1",[$run])===0,'no duplicate claims or hidden retries on successful fixture');
$lastListing=max(array_column(array_filter($events,fn($e)=>$e['kind']==='product_page'&&$e['event']==='end'),'time'));$firstDetail=min(array_column(array_filter($events,fn($e)=>$e['kind']==='product_detail'&&$e['event']==='start'),'time'));
ck36c($lastListing<=$firstDetail,'detail fanout waits for every category page, so thumbnails/categories are complete');
// Running browser lifetime resource lock wins over expired database lease, including across campaigns.
$oldRun=(int)$tasks->start($p,'products',5,'376')['id'];$proc=proc_open([PHP_BINARY,__FILE__,'--hold',$dir,(string)$oldRun,'hold'],[0=>['pipe','r'],1=>['file',$dir.'/held.out','w'],2=>['file',$dir.'/held.err','w']],$pipes);fclose($pipes[0]);$end=microtime(true)+5;while(!is_file($dir.'/held.json')&&microtime(true)<$end)usleep(10000);
if(!is_file($dir.'/held.json')){proc_terminate($proc,9);proc_close($proc);throw new RuntimeException('HOLD_START');}$held=json_decode(file_get_contents($dir.'/held.json'),true);$db->run('UPDATE parser_sync_tasks SET lease_until=0 WHERE id=?',[$held['id']]);ck36c($tasks->claim($oldRun)===null,'expired lease never steals a live product/store task');
$tasks->cancel($oldRun);$newRun=(int)$tasks->start($p,'products',5,'376')['id'];ck36c($tasks->claim($newRun)===null,'cancel and new campaign cannot overlap same live store resource');
proc_terminate($proc,9);proc_close($proc);$t=$tasks->claim($newRun);ck36c($t!==null,'SIGKILL releases lifetime lock; new campaign can recover');
try{$tasks->complete($held,['product_data'=>['ready'=>true,'categories'=>[],'empty'=>true]]);ck36c(false,'stale writer fenced out');}catch(ParserException $e){ck36c($e->reason==='CANCELLED','stale writer fenced out');}
ck36c((int)$db->value("SELECT COUNT(*) FROM visible_offers WHERE availability='in_stock'")===120,'killed/cancelled partial scan does not hide any old stock');$t['lease']->release();$tasks->cancel($newRun);
ck36c($db->all('PRAGMA foreign_key_check')===[],'real multiprocess run and crash have clean foreign keys');
$report=['suite'=>'v36 independent-process inventory fanout and crash recovery','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'peak_workers'=>$peak,'worker_exit_codes'=>$codes,'fixture'=>$dir,'scope'=>'five real PHP processes, shared SQLite, real flock and SIGKILL; no browser/site requests'];echo Text::json($report)."\n";exit($report['failed']?1:0);
