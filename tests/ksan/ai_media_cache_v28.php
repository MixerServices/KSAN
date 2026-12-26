<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
use App\Ksan\{Ai,AiBudget,AiFailure,AiDiagnostics,State,Plan,MediaCache,Text};
$n=0;$bad=[];function c28(bool $ok,string $name):void{global $n,$bad;$n++;if(!$ok){$bad[]=$name;fwrite(STDERR,"FAIL $name\n");}}
$r=dirname(__DIR__,2);$d=sys_get_temp_dir().'/ksan-ai28-'.bin2hex(random_bytes(5));mkdir($d,0755,true);$db=test_db($d.'/state.sqlite');$db->pdo->exec(file_get_contents($r.'/database/ksan/state.sql'));$state=new State($db);$cfg=require $r.'/config/ksan.php';
c28($cfg['ai']['planner_tokens']===16384&&$cfg['ai']['planner_retry_tokens']===32768,'larger initial and truncated retry defaults');
c28($cfg['ai']['timeout']===240&&$cfg['ai']['total_timeout']===600,'HTTP 240s and total 600s remain bounded');
c28($cfg['candidate_limit']===500,'ranking candidate window 500, separate from token budget');
c28(AiBudget::initial('planner',['model_output_limit'=>8192])===8192&&AiBudget::truncated('planner',8192,['model_output_limit'=>8192])===8192,'known model limit bounds both attempts');
c28(AiBudget::initial('planner',['planner_tokens'=>6000])===6000&&AiBudget::truncated('planner',6000,[])===32768,'old saved 6000 preserved but retry has separate budget');
c28(AiBudget::truncated('planner',65536,[])===65536,'retry never reduces existing higher initial budget');
c28(AiBudget::initial('writer',[])===2200&&AiBudget::truncated('writer',2200,[])===2200,'writer length not inflated with planning budget');
c28(AiBudget::initial('planner',['planner_tokens'=>999999])===65536&&AiBudget::truncated('planner',16384,['planner_retry_tokens'=>999999])===131072,'absolute hard caps remain finite');
$cfg['offline']=false;$cfg['ai']['enabled']=true;$cfg['ai']['key']='test-secret';$cfg['ai']['model']='reasoning-fixture';$cfg['ai']['attempts']=1;$cfg['ai']['proxy']='';$cfg['ai_calls_per_user_day']=10000;$cfg['ai']['planner_tokens']=6000;
$payloads=[];$ai=new Ai($cfg,$state,'owner',function($config,$payload)use(&$payloads){$payloads[]=$payload;$first=count($payloads)===1;return ['status'=>200,'json'=>['choices'=>[['finish_reason'=>$first?'length':'stop','message'=>['content'=>$first?'':Text::json(Plan::defaults())]]],'usage'=>['completion_tokens'=>$first?6000:8200,'completion_tokens_details'=>['reasoning_tokens'=>$first?6000:7600]]]];});
$p=$ai->complete('planner',['message'=>'private request'],Plan::schema());c28($p===Plan::validate(Plan::defaults()),'full validated plan after all-reasoning first response');c28(array_column($payloads,'max_completion_tokens')===[6000,32768],'reported 6000/6000 case retries with 32768');
$events=$db->all('SELECT * FROM ai_events ORDER BY id');c28(array_column($events,'reason')===['retry_truncated','success'],'one classified failure and one actual success');
$meta=json_decode($db->value('SELECT details_json FROM ai_event_details WHERE event_id=?',[$events[0]['id']]),true);c28($meta['next_output_limit']===32768&&$meta['visible_tokens']===0&&$meta['reasoning_tokens']===6000,'diagnostics expose zero visible tokens and next output budget');c28(!str_contains(Text::json($db->all('SELECT * FROM ai_event_details')),'private request'),'diagnostics retain no private prompt');
c28(!empty($payloads[0]['venice_parameters']['disable_thinking'])&&$payloads[0]['reasoning']['enabled']===false,'ask to disable optional reasoning, not assume mandatory model obeys');
$calls=0;$limited=$cfg;$limited['ai']['model_output_limit']=8192;$ai=new Ai($limited,$state,'owner2',function($a,$payload)use(&$calls){$calls++;c28($payload['max_completion_tokens']<=8192,'every outgoing request honors known provider cap');return ['status'=>200,'json'=>['choices'=>[['finish_reason'=>'length','message'=>['content'=>'{"intent":']]]]];});
try{$ai->complete('planner',[],Plan::schema());c28(false,'incomplete result must never pass');}catch(AiFailure $e){c28($e->reason==='response_truncated','still truncated at cap yields explicit failure');}
c28($calls===2,'no unbounded paid reasoning loop');
$diag=AiDiagnostics::snapshot($cfg,$state);c28(str_contains(Text::json($diag),'следующий лимит 32768')&&str_contains(Text::json($diag),'без рассуждений 0'),'human diagnostics describe actual output allocation');
// PHP response cache headers, before nginx integration test.
$f=['path'=>$d.'/logo.png','uid'=>'testlogo.png','mime'=>'image/png','sha256'=>hash('sha256','content')];file_put_contents($f['path'],'content');
$h=MediaCache::headers($f,true,60);c28($h['Cache-Control']==='public, max-age=60, s-maxage=60, must-revalidate'&&$h['X-Accel-Expires']==='60','public TTL respected by browser and nginx');c28($h['X-Ksan-Media-Cacheable']==='1'&&isset($h['ETag'],$h['Last-Modified']),'public header and validators');
foreach([[false,60],[true,0],[false,300]] as [$public,$ttl]){$x=MediaCache::headers($f,$public,$ttl);c28($x['Cache-Control']==='private, no-store'&&$x['X-Accel-Expires']==='0'&&$x['X-Ksan-Media-Cacheable']==='0','private/disabled HTTP cache cannot leak to shared cache');}
c28(MediaCache::headers($f,true,9999)['X-Accel-Expires']==='300','HTTP TTL hard upper bound five minutes');
$f2=$f;$f2['path']=$d.'/another-watermark.png';file_put_contents($f2['path'],'content');touch($f2['path'],filemtime($f['path']));c28(MediaCache::headers($f2,true,60)['ETag']!==$h['ETag'],'same-sized same-second derivative gets independent ETag');
$f3=$f;$f3['sha256']=hash('sha256','newcontent');c28(MediaCache::headers($f3,true,60)['ETag']!==$h['ETag'],'changed original invalidates validator');
echo Text::json(['checks'=>$n,'failed'=>count($bad),'failures'=>$bad,'scope'=>'production budget/JSON validation/response headers with controlled API, not live provider']);exit($bad?1:0);
