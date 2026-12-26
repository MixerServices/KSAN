<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text,Db};use App\Ksan\Parser\{SyncStore,CollectionWriter,ParserException};
if(in_array($argv[1]??'',['--worker','--held-worker'],true)){
 [$file,$mode,$dir,$run,$worker]=$argv;$db=test_db($dir.'/catalog.sqlite');$store=new SyncStore($db,$dir.'/parser');$writer=new CollectionWriter($db,$dir.'/media');
 if($mode==='--held-worker'){
  $task=$store->claim((int)$run);if(!$task)exit(5);
  file_put_contents($dir.'/held.json',json_encode(array_intersect_key($task,array_flip(['id','run_id','owner','target','kind','platform_id']))));
  sleep(45);$task['lease']->release();exit(6);
 }
 $log=static function(string $event,array $task)use($dir,$worker):void{file_put_contents($dir.'/events.jsonl',json_encode(['event'=>$event,'task'=>(int)$task['id'],'kind'=>$task['kind'],'target'=>$task['target'],'worker'=>(int)$worker,'time'=>microtime(true)])."\n",FILE_APPEND|LOCK_EX);};
 file_put_contents($dir.'/ready-'.$worker,'1');$deadline=microtime(true)+30;
 while(!is_file($dir.'/go')){if(microtime(true)>$deadline)exit(2);usleep(10000);}
 while(microtime(true)<$deadline){
  $task=$store->claim((int)$run);if(!$task){if($store->settle((int)$run))exit(0);usleep(10000);continue;}
  try{
   $log('start',$task);$fenced=$writer->fenced(fn(Db $d)=>$store->heartbeat($task,$d));
   if($task['kind']==='cities'){
    usleep(200000);$rows=[];for($i=1;$i<=80;$i++)$rows[]=['external_id'=>(string)(1000+$i),'name'=>'Город '.$i];$fenced->cities((int)$task['platform_id'],$rows);
   }else{
    usleep(50000);$fenced->districts((int)$task['platform_id'],$task['target'],[['external_id'=>'21983','name'=>'Город'],['external_id'=>'21985','name'=>'За городом']]);
   }
   $store->complete($task,[]);$log('end',$task);
  }finally{$task['lease']->release();}
 }
 exit(3);
}
$checks=[];function ck35c(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v35-concurrency-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);
$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$p=$db->insert('platforms',['code'=>'concurrency','name'=>'Fixture','status'=>'pending']);$db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>1,'updated_at'=>date('c')]);
$store=new SyncStore($db,$dir.'/parser');$run=(int)$store->start($p,'cities',5)['id'];$workers=[];
for($i=0;$i<5;$i++){
 $process=proc_open([PHP_BINARY,__FILE__,'--worker',$dir,(string)$run,(string)$i],[0=>['pipe','r'],1=>['file',$dir.'/worker-'.$i.'.out','w'],2=>['file',$dir.'/worker-'.$i.'.err','w']],$pipes);
 if(!is_resource($process))throw new RuntimeException('Worker failed to start');fclose($pipes[0]);$workers[]=$process;
}
$deadline=microtime(true)+10;while(count(glob($dir.'/ready-*'))<5&&microtime(true)<$deadline)usleep(10000);file_put_contents($dir.'/go','1');
$codes=array_map('proc_close',$workers);$events=array_map(fn($s)=>json_decode($s,true,512,JSON_THROW_ON_ERROR),file($dir.'/events.jsonl',FILE_IGNORE_NEW_LINES));
$starts=array_values(array_filter($events,fn($e)=>$e['event']==='start'));$districts=array_values(array_filter($starts,fn($e)=>$e['kind']==='districts'));
$active=[];$overlap=false;$peak=0;
foreach($events as $e){$key=$e['kind'].':'.$e['target'];if($e['event']==='start'){if(isset($active[$key]))$overlap=true;$active[$key]=true;$peak=max($peak,count($active));}else unset($active[$key]);}
ck35c(count($codes)===5&&max($codes)===0&&min($codes)===0,'all five independent PHP workers finish successfully');
ck35c(count($starts)===81&&count(array_filter($starts,fn($e)=>$e['kind']==='cities'))===1,'city list collected once then 80 district jobs');
ck35c(count($districts)===80&&count(array_unique(array_column($districts,'target')))===80,'each city claimed exactly once in this successful run');
ck35c(count(array_unique(array_column($districts,'worker')))===5&&$peak>=2,'all five workers participate with actual overlap');
ck35c(!$overlap&&$active===[],'no city or other task is simultaneously active twice');
ck35c((int)$db->value('SELECT COUNT(*) FROM platform_districts')===160,'all 160 districts saved with correct city scope');
ck35c((int)$db->value("SELECT COUNT(*) FROM parser_sync_tasks WHERE run_id=? AND status='done' AND attempts=1",[$run])===81,'all tasks acknowledged with exactly one attempt');
ck35c($store->run($run)['status']==='done'&&$store->counts($run)===['done'=>81],'waiting workers see atomic fan-out and final settlement');
// A real killed process releases flock; until then an expired lease cannot be stolen.
$solo=$db->insert('platforms',['code'=>'crash','name'=>'Crash fixture','status'=>'pending']);$db->insert('parser_platform_settings',['platform_id'=>$solo,'module'=>'bumerang','enabled'=>1,'updated_at'=>date('c')]);
$writer=new CollectionWriter($db,$dir.'/media');$writer->cities($solo,[['external_id'=>'888','name'=>'Город восстановления']]);$run2=(int)$store->start($solo,'districts',1)['id'];
$process=proc_open([PHP_BINARY,__FILE__,'--held-worker',$dir,(string)$run2,'kill'],[0=>['pipe','r'],1=>['file',$dir.'/kill.out','w'],2=>['file',$dir.'/kill.err','w']],$pipes);fclose($pipes[0]);
$deadline=microtime(true)+5;while(!is_file($dir.'/held.json')&&microtime(true)<$deadline)usleep(10000);
if(!is_file($dir.'/held.json')){proc_terminate($process,9);proc_close($process);throw new RuntimeException('held worker did not claim');}
$held=json_decode(file_get_contents($dir.'/held.json'),true,512,JSON_THROW_ON_ERROR);$db->run('UPDATE parser_sync_tasks SET lease_until=0 WHERE id=?',[$held['id']]);
ck35c($store->claim($run2)===null,'expired heartbeat cannot steal task from still-live separate process');
proc_terminate($process,9);proc_close($process);$next=$store->claim($run2);
ck35c($next!==null&&$next['id']===$held['id']&&$next['owner']!==$held['owner'],'SIGKILL releases OS lock; abandoned task reclaims with new owner');
try{$writer->fenced(fn(Db $d)=>$store->heartbeat($held,$d))->districts($solo,'888',[['external_id'=>'1','name'=>'Stale']]);ck35c(false,'old owner rejected after crash');}catch(ParserException $e){ck35c($e->reason==='CANCELLED','old owner rejected after crash');}
$writer->fenced(fn(Db $d)=>$store->heartbeat($next,$d))->districts($solo,'888',[['external_id'=>'1','name'=>'Recovered']]);$store->complete($next,[]);$next['lease']->release();
ck35c((int)$db->value('SELECT attempts FROM parser_sync_tasks WHERE id=?',[$next['id']])===2&&$store->run($run2)['status']==='done','crashed job finishes with bounded second attempt, not lost');
ck35c($db->all('PRAGMA foreign_key_check')===[],'multiprocess and crash recovery leave valid foreign keys');
$report=['suite'=>'v35 real process concurrency and SIGKILL','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'peak_workers'=>$peak,'worker_exit_codes'=>$codes,'fixture'=>$dir,'scope'=>'independent PHP processes + shared SQLite (bridge when PDO missing) + real flock; no browser or live site'];echo Text::json($report)."\n";exit($report['failed']?1:0);
