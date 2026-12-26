<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
final class OperationsController
{
    private function actor(Request $r): array {$actor=$r->attributes->get('ksan_admin');if(empty($actor['is_root']))abort(403);return $actor;}
    public function index(Request $r,Operations $operations)
    {$admin=$this->actor($r);return response()->view('ksan::admin.operations',['admin'=>$admin,'navigation'=>Registry::forUser($admin),'jobs'=>$operations->all()]);}
    public function create(Request $r,Operations $operations)
    {
        $actor=$this->actor($r);$type=$r->input('type');if(!is_string($type)||!isset(Operations::TYPES[$type]))abort(422);
        try{$job=$operations->enqueue($type,$r->only(['provider','force']),$actor);}catch(\RuntimeException $e){return back()->withErrors(['operation'=>'Не удалось поставить задачу. Проверьте очередь и повторите.']);}
        return redirect()->route('ksan.admin.operations')->with('status','Задание добавлено. Можно продолжать работу: результат останется здесь.');
    }
    public function status(Request $r,string $id,Operations $operations,\App\Ksan\ApiBalances $balances)
    {
        $this->actor($r);try{$job=$operations->get($id);}catch(\RuntimeException){abort(404);}
        $data=array_intersect_key($job,array_flip(['id','type','status','result','error','created_at','started_at','finished_at']));
        if($job['type']==='balances'&&in_array($job['status'],['done','failed'],true))$data['html']=view('ksan::admin.balance-cards',['balances'=>$balances->snapshot()])->render();
        return response()->json($data)->header('Cache-Control','private, no-store');
    }
    public function cancel(Request $r,string $id,Operations $operations)
    {try{$operations->cancel($id,$this->actor($r));}catch(\RuntimeException){return back()->withErrors(['operation'=>'Отменить можно только ожидающее задание.']);}return back()->with('status','Ожидающее задание отменено.');}
}
