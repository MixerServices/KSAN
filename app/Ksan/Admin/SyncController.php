<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
use App\Ksan\Parser\{SyncDispatcher,SyncStore,ParserException};
final class SyncController
{
    public function action(Request $r,int $platform,SyncDispatcher $sync,SyncStore $tasks,Accounts $accounts)
    {
        $actor=$r->attributes->get('ksan_admin');foreach(['platforms.edit','parser.edit']as $permission)Accounts::require($actor,$permission);
        $r->validate(['action'=>'required|in:start,accounts,cities,districts,categories,delivery,sellers,descriptions,products,resume,cancel','workers'=>'nullable|integer|min:1|max:5','store'=>['nullable','regex:/^[0-9]{1,18}$/D']]);
        try{
            $store=$r->filled('store')?(string)$r->input('store'):null;
            if($store!==null){Accounts::require($actor,'sellers.edit');if($r->input('action')!=='products')throw new ParserException('PRODUCT_SCOPE','Магазин задаётся только для обновления товаров.');}
            (new \App\Ksan\State($accounts->db))->charge([['parser-sync:'.$actor['id'],12,60]]);
            if($r->input('action')==='cancel'){$run=$tasks->latest($platform);if($run){$tasks->cancel((int)$run['id']);$accounts->audit((int)$actor['id'],'parser_sync_cancel','platforms',(string)$platform,['run_id'=>$run['id']]);}return back()->with('status','Синхронизация остановлена. Активные работники завершатся на контрольной точке.');}
            $run=$sync->start((string)$platform,in_array($r->input('action'),['accounts','cities','districts','categories','delivery','sellers','descriptions','products'],true)?$r->input('action'):'full',(int)$r->input('workers',5),$r->input('action')==='resume',true,$store);
            $accounts->audit((int)$actor['id'],'parser_sync','platforms',(string)$platform,['run_id'=>$run['id'],'workers'=>$run['dispatched'],'store'=>$store]);
            return back()->with('status','Синхронизация #'.$run['id'].': в очередь поставлено работников '.$run['dispatched'].'. Повторное нажатие не дублирует страницы.');
        }catch(\Throwable $e){$s=ParserException::safe($e);return back()->withErrors(['sync'=>$s->reason.': '.$s->getMessage()]);}
    }
}
