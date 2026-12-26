<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\Parser\{AccountPool,Lease,ParserException};
$dir=sys_get_temp_dir().'/ksan-v23-pool-'.bin2hex(random_bytes(6));mkdir($dir,0700,true);$db=test_db($dir.'/catalog.sqlite');$db->pdo->exec(file_get_contents(dirname(__DIR__,2).'/database/ksan/catalog.sql'));
$p=$db->insert('platforms',['code'=>'pool-v23','name'=>'Pool']);$other=$db->insert('platforms',['code'=>'independent','name'=>'Other']);$ids=[];
for($i=0;$i<8;$i++)$ids[]=$db->insert('parser_accounts',['platform_id'=>$p,'login_hash'=>'test-'.$i,'login_encrypted'=>'test','password_encrypted'=>'test','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]);
$db->insert('parser_accounts',['platform_id'=>$other,'login_hash'=>'other','login_encrypted'=>'test','password_encrypted'=>'test','created_at'=>gmdate('Y-m-d H:i:s'),'updated_at'=>gmdate('Y-m-d H:i:s')]);
$checks=[];function pool23(bool $v,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];if(!$v)echo "FAIL $name\n";}
$workers=[];
try{
 for($i=0;$i<5;$i++){$proc=proc_open([PHP_BINARY,__DIR__.'/parser_pool_worker.php',$dir.'/catalog.sqlite',$dir.'/runtime',(string)$p,$dir.'/ready-'.$i,$dir.'/release',(string)$ids[0]],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fclose($pipes[0]);$workers[]=[$proc,$pipes];}
 $end=microtime(true)+8;do{clearstatcache();$ready=glob($dir.'/ready-*');if(count($ready)===5)break;usleep(20000);}while(microtime(true)<$end);
 pool23(count($ready)===5,'five simultaneous commands with same --account can all acquire');$selected=[];foreach($ready as $f)$selected[]=json_decode(file_get_contents($f),true)['account_id'];
 pool23(count(array_unique($selected))===5&&in_array($ids[0],$selected,true),'one preferred + four different free profiles');
 try{$sixth=(new AccountPool($db))->acquire(['root'=>$dir.'/runtime','platform_id'=>$p,'max_browsers_per_marketplace'=>32],null);$sixth['lease']->release();pool23(false,'cap');}catch(ParserException $e){pool23($e->reason==='MARKETPLACE_BUSY','hard cap five even when old config requests 32 and other accounts exist');}
 $x=(new AccountPool($db))->acquire(['root'=>$dir.'/runtime','platform_id'=>$other,'max_browsers_per_marketplace'=>5],null);pool23((bool)$x['account_id'],'other marketplace proceeds while first is full');$x['lease']->release();
}finally{
 file_put_contents($dir.'/release','done');foreach($workers as $i=>[$proc,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);pool23($exit===0&&$out===''&&$err==='','worker '.$i.' closes and releases');}
}
$x=(new AccountPool($db))->acquire(['root'=>$dir.'/runtime','platform_id'=>$p,'max_browsers_per_marketplace'=>5],$ids[0]);pool23($x['account_id']===$ids[0]&&$x['selection']==='explicit','preferred profile reusable after finish');$x['lease']->release();
echo json_encode(['checks'=>count($checks),'failed'=>count(array_filter($checks,fn($x)=>!$x['passed'])),'tests'=>$checks,'scope'=>'real concurrent PHP processes + filesystem leases + SQLite bridge'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit(count(array_filter($checks,fn($x)=>!$x['passed']))?1:0);
