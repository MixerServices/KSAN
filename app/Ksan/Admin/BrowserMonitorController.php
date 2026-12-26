<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

use App\Ksan\Db;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

/** Read-only browser/session monitor. It never controls Chrome or exposes page contents/credentials. */
final class BrowserMonitorController extends BaseController
{
    public function index(Request $request)
    {
        $admin=$request->attributes->get('ksan_admin');
        if(!is_array($admin)||!Accounts::allowed($admin,'parser.view')||!Accounts::allowed($admin,'platforms.view'))abort(403);
        $path=(string)config('ksan-parser.database');
        if($path===''||!is_file($path)){
            $runs=[];$error='База парсера ещё не создана. Сначала установите модуль парсера.';
        }else{
            try{
                $db=Db::open($path,true);
                $runs=$db->all("SELECT id,marketplace,profile,module,step,status,target_origin,headless,pid,started_at,heartbeat_at,finished_at,stage,authentication,error_code FROM parser_runs ORDER BY started_at DESC LIMIT 100");
                $error=null;
                foreach($runs as &$run){
                    $pid=(int)($run['pid']??0);
                    $run['process_alive']=$pid>1&&function_exists('posix_kill')?@posix_kill($pid,0):null;
                    $run['stale']=in_array($run['status'],['starting','watching'],true)&&((int)($run['heartbeat_at']??0)<time()-45);
                    $run['id_short']=substr((string)$run['id'],0,12);
                    $run['target_origin']=\App\Ksan\DomainUrls::domain((string)($run['target_origin']??''))??'—';
                }
                unset($run);
            }catch(\Throwable){$runs=[];$error='Не удалось прочитать базу состояния парсера. Проверьте ksan:doctor и права www-data.';}
        }
        $events=[];
        $eventPath=storage_path('logs/browser-events.log');
        if(is_file($eventPath)&&is_readable($eventPath)){
            try{
                $size=(int)filesize($eventPath);$handle=fopen($eventPath,'rb');
                if($handle!==false){
                    if($size>65536)fseek($handle,-65536,SEEK_END);
                    $lines=[];
                    while(($line=fgets($handle))!==false)$lines[]=$line;
                    fclose($handle);
                    foreach(array_slice($lines,-50) as $line){
                        $item=json_decode($line,true);
                        if(is_array($item)&&isset($item['time'],$item['event']))$events[]=$item;
                    }
                }
            }catch(\Throwable){$events=[];}
        }
        return response()->view('ksan::admin.browser-monitor',[
            'admin'=>$admin,'navigation'=>Registry::forUser($admin),'runs'=>$runs,'events'=>$events,'error'=>$error,
        ]);
    }
}
