<?php
// Независимая проверка ненулевых fallback-параметров .env без Laravel/vendor.
declare(strict_types=1);
$environment=[];$checks=0;$bad=[];
function env(string $key,mixed $default=null):mixed {global $environment;return array_key_exists($key,$environment)?$environment[$key]:$default;}
function storage_path(string $p=''):string{return sys_get_temp_dir().'/ksan-config/'.$p;}
function loadCfg():array{return require dirname(__DIR__,2).'/config/ksan.php';}
function checkCfg(bool $ok,string $name):void{global $checks,$bad;$checks++;if(!$ok)$bad[]=$name;}
$environment=['AI_API_KEY'=>'','VENICE_API_KEY'=>'  sample-secret  ','AI_MODEL'=>'','VENICE_MODEL'=>'sample-model','AI_BASE_URL'=>'','AI_ENDPOINT'=>''];$c=loadCfg();
checkCfg($c['ai']['key']==='sample-secret','blank AI key uses populated VENICE key');
checkCfg($c['ai']['model']==='sample-model','blank AI model uses populated Venice model');
checkCfg($c['ai']['endpoint']==='https://api.venice.ai/api/v1/chat/completions','blank base and endpoint do not produce broken path');
$environment['AI_API_KEY']='primary-key';checkCfg(loadCfg()['ai']['key']==='primary-key','explicit provider key takes priority');
$environment=['AI_PROVIDER'=>'compatible','AI_BASE_URL'=>'https://api.example/v1','VENICE_API_KEY'=>'never-leak','VENICE_MODEL'=>'wrong-provider'];$c=loadCfg();
checkCfg($c['ai']['key']==='','Venice key never leaks to another provider');checkCfg($c['ai']['model']==='','Venice model not inherited by another provider');
$environment=['AI_PROVIDER'=>'local'];checkCfg(loadCfg()['ai']['endpoint']==='http://127.0.0.1:8001/v1/chat/completions','local future provider default');
$environment=[];$c=loadCfg();checkCfg($c['ai']['json_mode']==='auto','schema auto default');checkCfg($c['ai']['connect_timeout']===25&&$c['ai']['timeout']===240&&$c['ai']['total_timeout']===600,'new bounded timeouts');
checkCfg($c['requests_per_minute']===60&&$c['ai_calls_per_user_day']===1000&&$c['ai_calls_global_day']===10000,'increased finite quotas');
$environment=['KSAN_AI_CALLS_PER_USER_DAY'=>10];checkCfg(loadCfg()['ai_calls_per_user_day']===10,'existing env quota preserved');
$environment=['offline'=>true,'OFFLINE'=>false];checkCfg(loadCfg()['offline']===true,'any offline flag still respected');
echo json_encode(['checks'=>$checks,'failed'=>count($bad),'failures'=>$bad],JSON_PRETTY_PRINT)."\n";exit($bad?1:0);
