<?php
/** Optional genuine Illuminate validator test. No framework doubles; exits 77 when absent. */
declare(strict_types=1);
$root=dirname(__DIR__,2);$laravel=getenv('KSAN_LARAVEL_ROOT')?:$root;
if(!is_file($laravel.'/vendor/autoload.php')){echo "SKIP: real Laravel vendor/autoload.php is unavailable. Run this test in the installed application.\n";exit(77);}
require $laravel.'/vendor/autoload.php';require_once $root.'/app/Ksan/MessageInput.php';
if(!class_exists(\Illuminate\Validation\Factory::class)||!class_exists(\Illuminate\Translation\ArrayLoader::class)){echo "SKIP: Illuminate Validation/Translation not installed.\n";exit(77);}
$translator=new \Illuminate\Translation\Translator(new \Illuminate\Translation\ArrayLoader,'en');$factory=new \Illuminate\Validation\Factory($translator);
$base=['thread'=>str_repeat('a',32),'request_id'=>str_repeat('b',32),'message'=>'Покажи площадку «Бумеранг».'];$cases=[
 ['click',$base+['marketplace_ref'=>'platform:1'],true],['manual',$base,true],['blank optional refs',$base+['marketplace_ref'=>'','report_ref'=>''],true],
 ['null optional refs',$base+['marketplace_ref'=>null,'report_ref'=>null],true],['report only',$base+['report_ref'=>'seller:1'],true],
 ['both targets',$base+['marketplace_ref'=>'platform:1','report_ref'=>'seller:1'],false],['wrong kind',$base+['marketplace_ref'=>'seller:1'],false],['zero ID',$base+['marketplace_ref'=>'platform:0'],false],
 ['array target',$base+['marketplace_ref'=>['platform:1']],false],['newline target',$base+['marketplace_ref'=>"platform:1\n"],false],['missing message',array_diff_key($base,['message'=>1]),false]
];$results=[];
foreach($cases as[$name,$data,$expected]){try{$pass=$factory->make($data,\App\Ksan\MessageInput::rules(6000))->passes();$results[]=['name'=>$name,'passed'=>$pass===$expected];}catch(Throwable $e){$results[]=['name'=>$name,'passed'=>false,'error'=>get_class($e).': '.$e->getMessage()];}}
$failed=count(array_filter($results,fn($r)=>!$r['passed']));echo json_encode(['checks'=>count($results),'failed'=>$failed,'tests'=>$results,'scope'=>'real Illuminate validator, not full HTTP kernel'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n";exit($failed?1:0);
