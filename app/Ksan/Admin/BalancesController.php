<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use Illuminate\Http\Request;
final class BalancesController
{
    public function refresh(Request $r,Operations $operations)
    {
        $actor=$r->attributes->get('ksan_admin');if(empty($actor['is_root']))abort(403);
        $r->validate(['provider'=>['nullable','string','regex:/^(ai|captcha-[a-z0-9_-]{1,48})$/D']]);
        $job=$operations->enqueue('balances',['provider'=>$r->input('provider'),'force'=>!$r->boolean('automatic')],$actor);
        if(!$r->expectsJson())return redirect()->route('ksan.admin.operations')->with('status','Обновление баланса поставлено в очередь.');
        return response()->json(['id'=>$job['id'],'status'=>$job['status'],'status_url'=>route('ksan.admin.operations.status',['id'=>$job['id']])],202)->header('Cache-Control','private, no-store');
    }
}
