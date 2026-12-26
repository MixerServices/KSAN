<?php
/** Route registration/handler and source-reference audit; not the Laravel HTTP kernel. */
declare(strict_types=1);
namespace Illuminate\Routing { class Controller {} }
namespace Illuminate\Support\Facades {
 final class Route {
  public static array $routes=[],$context=['prefix'=>'','name'=>'','middleware'=>[]];
  public static function __callStatic($method,$args){$probe=new RouteProbe;if(in_array($method,['get','post','put','patch','delete','options'],true)){$ctx=self::$context;$path='/'.trim($ctx['prefix'].'/'.ltrim((string)$args[0],'/'),'/');$index=count(self::$routes);self::$routes[]=['method'=>strtoupper($method),'path'=>$path,'handler'=>$args[1],'name'=>'','prefix_name'=>$ctx['name'],'middleware'=>$ctx['middleware'],'where'=>[]];$probe->index=$index;return $probe;}return $probe->$method(...$args);}
 }
 final class RouteProbe {
  public ?int $index=null;public array $options=['prefix'=>'','name'=>'','middleware'=>[]];
  public function __call($name,$args){
   if($name==='group'){$old=Route::$context;Route::$context=['prefix'=>trim($old['prefix'].'/'.$this->options['prefix'],'/'),'name'=>$old['name'].$this->options['name'],'middleware'=>array_merge($old['middleware'],$this->options['middleware'])];try{$args[0]();}finally{Route::$context=$old;}return $this;}
   if($this->index!==null){$r=&Route::$routes[$this->index];if($name==='name')$r['name']=$r['prefix_name'].$args[0];elseif($name==='middleware')$r['middleware']=array_merge($r['middleware'],(array)$args[0]);elseif($name==='where')$r['where'][$args[0]]=$args[1];elseif($name==='whereNumber')$r['where'][$args[0]]='[0-9]+';else throw new \RuntimeException('Unexpected route method '.$name);}
   elseif($name==='middleware')$this->options['middleware']=array_merge($this->options['middleware'],(array)$args[0]);elseif(in_array($name,['prefix','name'],true))$this->options[$name].=$args[0];else throw new \RuntimeException('Unexpected group method '.$name);
   return $this;
  }
 }
}
namespace {
require __DIR__.'/bootstrap.php';function config(string $key,mixed $default=null):mixed{return $default;}
$root=dirname(__DIR__,2);require $root.'/routes/ksan.php';require $root.'/routes/ksan-admin.php';$routes=\Illuminate\Support\Facades\Route::$routes;$checks=[];
function cr31(bool $ok,string $name):void{global $checks;$checks[]=['name'=>$name,'passed'=>$ok];if(!$ok)fwrite(STDERR,"FAIL $name\n");}
$names=[];$methods=[];
foreach($routes as $route){$name=$route['name'];cr31($name!==''&&!isset($names[$name]),'unique route '.$name);$names[$name]=$route;$identity=$route['method'].' '.$route['path'];cr31(!isset($methods[$identity]),'unique method/path '.$identity);$methods[$identity]=true;
 $handler=$route['handler'];[$class,$method]=is_array($handler)?$handler:[$handler,'__invoke'];cr31(class_exists($class)&&method_exists($class,$method)&&(new ReflectionMethod($class,$method))->isPublic(),'public handler '.$class.'::'.$method);
 if($route['method']==='POST')cr31(in_array('web',$route['middleware'],true),'state-changing POST in web/CSRF group '.$name);
 if(str_starts_with($name,'ksan.admin.')&&!in_array($name,['ksan.admin.login','ksan.admin.authenticate','ksan.admin.mfa','ksan.admin.mfa.verify'],true))cr31(in_array(App\Ksan\Admin\Access::class,$route['middleware'],true),'protected admin route '.$name);
}
$refs=[];foreach(['app','resources/views']as $tree){$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$tree,FilesystemIterator::SKIP_DOTS));foreach($it as $file){if(!$file->isFile()||$file->getExtension()!=='php')continue;$text=file_get_contents($file->getPathname());preg_match_all('/\broute\(\s*[\'\"](ksan\.[a-z.]+)[\'\"]/', $text,$m);foreach($m[1]as $ref)$refs[$ref]=true;}}
foreach(array_keys($refs)as $ref)cr31(isset($names[$ref]),'referenced named route exists '.$ref);
$failed=count(array_filter($checks,fn($x)=>!$x['passed']));echo json_encode(['checks'=>count($checks),'failed'=>$failed,'registered_routes'=>count($routes),'referenced_names'=>count($refs),'tests'=>$checks,'routes'=>$routes],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";exit($failed?1:0);
}
