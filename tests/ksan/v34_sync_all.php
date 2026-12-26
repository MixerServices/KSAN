<?php
declare(strict_types=1);
namespace Illuminate\Contracts\Queue {interface ShouldQueue{}}
namespace Illuminate\Contracts\Bus {interface Dispatcher{public function dispatch($job);}}
namespace Illuminate\Bus {trait Queueable{public ?string $connection=null;public ?string $queue=null;public function onConnection($v):static{$this->connection=$v;return $this;}public function onQueue($v):static{$this->queue=$v;return $this;}}}
namespace Illuminate\Foundation\Bus {trait Dispatchable{}}
namespace Illuminate\Queue {trait SerializesModels{}trait InteractsWithQueue{}}
namespace Illuminate\Console {class Command{const SUCCESS=0;const FAILURE=1;public array $options=[],$lines=[];public function option($n){return $this->options[$n]??null;}public function line($s){$this->lines[]=$s;}public function info($s){$this->line($s);}public function error($s){$this->line($s);}public function warn($s){$this->line($s);}}}
namespace Symfony\Component\Console\Formatter{class OutputFormatter{public static function escape($s){return str_replace('<','\\<',$s);}}}
namespace {
require __DIR__.'/bootstrap.php';
use App\Ksan\{Schema,Text};use App\Ksan\Parser\{Settings,SyncStore,SyncDispatcher};use App\Ksan\Console\Parser\ParserSyncAllCommand;
$checks=[];function ck(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");}
function config($key,$default=null){return ['ksan-parser.queue_connection'=>'ksan_parser','queue.connections.ksan_parser'=>['driver'=>'database','retry_after'=>43200],'ksan-parser.queue'=>'ksan-parser'][$key]??$default;}
$root=dirname(__DIR__,2);$dir=sys_get_temp_dir().'/ksan-v34-all-'.bin2hex(random_bytes(5));mkdir($dir,0700,true);$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents($root.'/database/ksan/catalog.sql'));Schema::upgrade($db);
$ids=[];foreach(['published','pending','hidden','disabled','no_accounts']as $name){
 $p=$db->insert('platforms',['name'=>'<info>'.$name.'</info>','code'=>$name,'status'=>in_array($name,['published','pending','hidden'])?$name:'pending']);$ids[$name]=$p;
 $db->insert('parser_platform_settings',['platform_id'=>$p,'module'=>'bumerang','enabled'=>$name!=='disabled'?1:0,'updated_at'=>date('c')]);
 $db->insert('platform_endpoints',['platform_id'=>$p,'label'=>'scanner','url'=>'https://fixture.example','parser_enabled'=>1,'status'=>'pending','visibility'=>'parser']);
 if($name!=='no_accounts')for($i=0;$i<2;$i++)$db->insert('parser_accounts',['platform_id'=>$p,'login_hash'=>hash('sha256',$p.'-'.$i),'login_encrypted'=>'test','password_encrypted'=>'test','enabled'=>1,'created_at'=>date('c'),'updated_at'=>date('c')]);
}
$cfg=require $root.'/config/ksan-parser.php';$cfg['allow_direct']=true;$cfg['proxy']='';$cfg['root']=$dir.'/profiles';$settings=new Settings($cfg,db:$db);$tasks=new SyncStore($db,$cfg['root']);$dispatcher=new SyncDispatcher($settings,$tasks);
$bus=new class implements \Illuminate\Contracts\Bus\Dispatcher {public array $jobs=[];public function dispatch($j){$this->jobs[]=$j;}};app()->services[\Illuminate\Contracts\Bus\Dispatcher::class]=$bus;
$cmd=new ParserSyncAllCommand;$cmd->options=['mode'=>'full','workers'=>5];ck($cmd->handle($settings,$dispatcher)===1,'partial failure sets nonzero exit while other platforms queued');
ck(count($bus->jobs)===6,'three enabled statuses queued with two actual accounts each');
foreach(['published','pending','hidden']as $s)ck($tasks->latest($ids[$s])['mode']==='full','full campaign created for '.$s);
ck($tasks->latest($ids['disabled'])===null,'explicit disable skipped');ck(str_contains(implode('\n',$cmd->lines),'NO_ACCOUNTS'),'missing account failure explained');
foreach($bus->jobs as $j)ck($j->connection==='ksan_parser'&&$j->queue==='ksan-parser','job uses configured connection and queue');
ck(str_contains(implode('\n',$cmd->lines),'\\<info>'),'terminal markup in names escaped');
$db->run('UPDATE parser_platform_settings SET enabled=0 WHERE platform_id=?',[$ids['no_accounts']]);
$cmd=new ParserSyncAllCommand;$cmd->options=['mode'=>'full','workers'=>5];ck($cmd->handle($settings,$dispatcher)===0&&count($bus->jobs)===6,'repeated command creates no duplicate jobs');
foreach([['mode'=>'typo','workers'=>5],['mode'=>'full','workers'=>0],['mode'=>'full','workers'=>6]]as $opts){$cmd=new ParserSyncAllCommand;$cmd->options=$opts;ck($cmd->handle($settings,$dispatcher)===1&&count($bus->jobs)===6,'invalid options rejected before writes');}
foreach(['published','pending','hidden']as $s)$tasks->cancel($tasks->latest($ids[$s])['id']);
foreach(['accounts','cities','districts','categories','sellers','descriptions']as $mode){$cmd=new ParserSyncAllCommand;$cmd->options=['mode'=>$mode,'workers'=>1];$before=count($bus->jobs);ck($cmd->handle($settings,$dispatcher)===0&&count($bus->jobs)===$before+3,'all-enabled mode '.$mode);foreach(['published','pending','hidden']as $s)$tasks->cancel($tasks->latest($ids[$s])['id']);}
$db->run('UPDATE parser_platform_settings SET enabled=0');$cmd=new ParserSyncAllCommand;$cmd->options=['mode'=>'full','workers'=>5];ck($cmd->handle($settings,$dispatcher)===0&&str_contains(implode('\n',$cmd->lines),'Нет включённых'),'no adapters yields honest empty report');
echo Text::json(['suite'=>'v34_sync_all','checks'=>count($checks),'failed'=>count(array_filter($checks,fn($c)=>!$c['passed'])),'tests'=>$checks,'scope'=>'real command/dispatcher/settings/SQLite; framework Bus double, no live worker'])."\n";exit(count(array_filter($checks,fn($c)=>!$c['passed']))?1:0);
}
