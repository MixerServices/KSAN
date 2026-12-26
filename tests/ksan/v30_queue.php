<?php
declare(strict_types=1);
namespace Illuminate\Contracts\Queue {interface ShouldQueue{}}
namespace Illuminate\Contracts\Bus {interface Dispatcher{public function dispatch($job);}}
namespace Illuminate\Bus {trait Queueable{public ?string $connection=null;public ?string $queue=null;public function onConnection($name):static{$this->connection=$name;return $this;}public function onQueue($name):static{$this->queue=$name;return $this;}}}
namespace Illuminate\Foundation\Bus {trait Dispatchable{}}
namespace Illuminate\Queue {trait SerializesModels{}trait InteractsWithQueue{}}
namespace App\Ksan\Parser {
 class Settings {
  public function __construct(private array $s,private \App\Ksan\Db $db){}
  public function platform(string $id):array{return $this->s;}
  public function catalog():\App\Ksan\Db{return $this->db;}
 }
}
namespace {
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{QueuePolicy,SyncDispatcher,SyncStore,Settings,ParserException};
use App\Ksan\Parser\Jobs\RunParserJob;
use App\Ksan\Text;
final class ConfigRepo30 {
 public function __construct(public array $v){}
 public function get(string $key,mixed $default=null):mixed{$v=$this->v;foreach(explode('.',$key)as $part){if(!is_array($v)||!array_key_exists($part,$v))return $default;$v=$v[$part];}return $v;}
 public function set(string $key,mixed $value):void{$v=&$this->v;foreach(explode('.',$key)as $part)$v=&$v[$part];$v=$value;}
}
function config(string $key,mixed $default=null):mixed{return $GLOBALS['repo30']->get($key,$default);}
$checks=[];function q30(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)echo "FAIL $name\n";}
$defaults=require dirname(__DIR__,2).'/config/ksan-parser.php';
$connections=['database'=>['driver'=>'database','connection'=>'original-db','table'=>'jobs','queue'=>'default','retry_after'=>90,'after_commit'=>true], 'redis'=>['driver'=>'redis','connection'=>'queue-redis','queue'=>'default','retry_after'=>180,'block_for'=>5], 'sync'=>['driver'=>'sync']];
foreach(['database','redis','ksan_parser']as $selected){
 $repo30=new ConfigRepo30(['ksan-parser'=>array_replace($defaults,['queue_connection'=>$selected]),'queue'=>['connections'=>$connections]]);QueuePolicy::install($repo30);
 $q=config('queue.connections.'.$selected);q30($q['retry_after']===43200,"$selected: retry_after set on actual selected connection");
 q30(($selected==='redis'?$q['connection']==='queue-redis'&&$q['block_for']===5:$q['table']==='jobs'&&$q['connection']==='original-db'&&$q['after_commit']),"$selected: transport properties preserved");
 $timeout=RunParserJob::timeoutFor($defaults,0,'sellers.sync');q30($timeout>18000&&$timeout<43200-30&&QueuePolicy::assertSafe($selected,$q,$timeout)['valid'],"$selected: reported 12300 failure reproduced and fixed");
 $cached=unserialize(serialize($repo30->v));$repo30=new ConfigRepo30($cached);QueuePolicy::install($repo30);q30(config('queue.connections.'.$selected.'.retry_after')===43200,"$selected: same policy on worker bootstrap from cached configuration");
}
$raised=QueuePolicy::connections($connections,'database',60000);q30($raised['database']['retry_after']===60000&&$raised['redis']===$connections['redis'],'env-bound value applies only to selected connection');
$connections['database']['retry_after']=86400;q30(QueuePolicy::connections($connections,'database')['database']['retry_after']===86400,'larger existing retry_after not lowered');$connections['database']['retry_after']=90;
q30(QueuePolicy::connections($connections,'database',1)['database']['retry_after']===43200,'unsafe low override cannot remove base safety floor');
q30(QueuePolicy::connections($connections,'sync')['sync']===['driver'=>'sync'],'sync not silently turned into another queue driver');
foreach([12300=>false,12301=>true,14400=>true]as $retry=>$ok)q30(QueuePolicy::inspect('database',['driver'=>'database','retry_after'=>$retry],12270)['valid']===$ok,"strict retry boundary $retry");
try{QueuePolicy::assertSafe('custom',['driver'=>'redis','retry_after'=>90],20000);q30(false,'unsafe queue rejected');}catch(ParserException $e){q30($e->reason==='QUEUE_RETRY_AFTER'&&str_contains($e->getMessage(),'custom')&&str_contains($e->getMessage(),'retry_after=90')&&str_contains($e->getMessage(),'20031')&&str_contains($e->getMessage(),'KSAN_PARSER_QUEUE_RETRY_AFTER='),'diagnostic includes connection, actual value and required setting');}
q30(QueuePolicy::inspect('sqs',['driver'=>'sqs'],12270)['external_visibility'],'SQS explicitly identified as external visibility timeout');
$dir=sys_get_temp_dir().'/ksan-v30-queue-'.bin2hex(random_bytes(4));mkdir($dir,0700,true);$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents(dirname(__DIR__,2).'/database/ksan/catalog.sql'));
$platform=$db->insert('platforms',['code'=>'queue-v30','name'=>'Queue test','status'=>'published']);
$db->insert('parser_platform_settings',['platform_id'=>$platform,'module'=>'bumerang','enabled'=>1,'login_json'=>'{}','updated_at'=>date('c')]);
// Full account table constraints are preserved; only the minimal synthetic columns are supplied.
for($i=0;$i<5;$i++)$db->insert('parser_accounts',['platform_id'=>$platform,'login_hash'=>hash('sha256','fixture-'.$i),'login_encrypted'=>'fixture','password_encrypted'=>'fixture','enabled'=>1,'created_at'=>date('c'),'updated_at'=>date('c')]);
$settings=new Settings($defaults+['platform_id'=>$platform],$db);$store=new SyncStore($db,$dir.'/parser');
$repo30=new ConfigRepo30(['ksan-parser'=>$defaults,'queue'=>['connections'=>$connections]]);QueuePolicy::install($repo30);
$bus=new class implements \Illuminate\Contracts\Bus\Dispatcher {public array $jobs=[];public function dispatch($job){$this->jobs[]=$job;return $job;}};
app()->services[\Illuminate\Contracts\Bus\Dispatcher::class]=$bus;
$dispatcher=new SyncDispatcher($settings,$store);$run=$dispatcher->start((string)$platform,'descriptions',5);
q30($run['dispatched']===5&&count($bus->jobs)===5,'same sync dispatch path creates five worker jobs after policy');
q30(count(array_filter($bus->jobs,fn($j)=>$j->connection==='database'&&$j->queue==='ksan-parser'&&$j->timeout===RunParserJob::timeoutFor($defaults,0,'sellers.sync')))===5,'jobs use verified connection, named queue, full v32 recovery timeout');
$again=$dispatcher->start((string)$platform,'descriptions',5);q30($again['id']===$run['id']&&$again['dispatched']===0&&count($bus->jobs)===5,'repeat click does not duplicate jobs');
$store->cancel((int)$run['id']);$repo30->set('queue.connections.database.retry_after',90);$before=(int)$db->value('SELECT COUNT(*) FROM parser_sync_runs');
try{$dispatcher->start((string)$platform,'descriptions',5);q30(false,'unsafe dispatcher blocked');}catch(ParserException $e){q30($e->reason==='QUEUE_RETRY_AFTER'&&(int)$db->value('SELECT COUNT(*) FROM parser_sync_runs')===$before&&count($bus->jobs)===5,'unsafe config blocked before creating run/jobs');}
$provider=file_get_contents(dirname(__DIR__,2).'/app/Providers/KsanServiceProvider.php');q30(strpos($provider,'QueuePolicy::install')<strpos($provider,'public function boot'),'policy installed during provider register, before commands/workers resolve queues');
$failed=count(array_filter($checks,fn($x)=>!$x['passed']));echo Text::json(['checks'=>count($checks),'failed'=>$failed,'tests'=>$checks,'scope'=>'production QueuePolicy/SyncDispatcher/SyncStore with Laravel config/bus/job trait doubles and SQLite bridge; not a live Laravel worker'])."\n";exit($failed?1:0);
}
