<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Support,Text};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class SupportController extends Controller
{
    public function __construct(private Accounts $accounts,private CatalogEditor $editor) {}
    private function actor(Request $r,string $right='support.view'): array
    {
        $u=$r->attributes->get('ksan_admin');if(!$u||!Accounts::allowed($u,$right))abort(403);return $u;
    }
    private function page(Request $r,string $view,array $data)
    {
        $admin=$this->actor($r);return response()->view('ksan::admin.'.$view,['admin'=>$admin,'navigation'=>Registry::forUser($admin),...$data]);
    }
    public function index(Request $r)
    {
        $this->actor($r);$status=(string)$r->query('status','new');if(!isset(Support::STATUSES[$status])&&!in_array($status,['all','open'],true))abort(422);
        $page=max(1,min(100000,(int)$r->query('page',1)));$sql=$status==='all'?'':' WHERE status=?';
        $params=$status==='all'?[]:[$status];
        if($status==='open'){$sql=' WHERE status IN (?,?)';$params=['new','in_progress'];}
        $pagination=Pagination::make((int)$this->accounts->db->value('SELECT COUNT(*) FROM support_tickets'.$sql,$params),$page,30);
        $rows=$this->accounts->db->all('SELECT * FROM support_tickets'.$sql.' ORDER BY created_at DESC,id DESC LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset'],$params);
        return $this->page($r,'support',compact('rows','pagination','status'));
    }
    public function show(Request $r,string $id)
    {
        $this->actor($r);$ticket=$this->accounts->db->one('SELECT * FROM support_tickets WHERE id=?',[$id]);if(!$ticket)abort(404);
        $links=[];foreach(json_decode($ticket['targets_json'],true)as $target){
            [$kind,$key]=explode(':',$target['ref'],2);$table=['seller'=>'sellers','offer'=>'offers','platform'=>'platforms'][$kind]??null;
            if(!$table||!Accounts::allowed($r->attributes->get('ksan_admin'),Registry::get($table)['group'].'.view'))continue;
            $row=$this->editor->db->one('SELECT * FROM '.$table.' WHERE id=?',[(int)$key]);if($row)$links[]=['name'=>$target['name'],'table'=>$table,'key'=>$this->editor->key($table,$row)];
        }
        return $this->page($r,'support-detail',compact('ticket','links'));
    }
    public function save(Request $r,string $id)
    {
        $u=$this->actor($r,'support.edit');$v=$r->validate(['status'=>'required|in:new,in_progress,resolved,rejected','version'=>'required|integer|min:1','admin_note'=>'nullable|string|max:10000']);
        $ok=$this->accounts->db->transaction(function()use($id,$v,$u){
            $n=$this->accounts->db->run('UPDATE support_tickets SET status=?,admin_note=?,assigned_to=?,version=version+1,updated_at=? WHERE id=? AND version=?',[$v['status'],$v['admin_note']??'',(int)$u['id'],time(),$id,(int)$v['version']]);
            if($n)$this->accounts->audit((int)$u['id'],'support_updated','support_tickets',$id,['status'=>$v['status']]);return $n;
        });
        if(!$ok)return back()->withErrors(['support'=>'Обращение уже изменилось. Обновите страницу перед сохранением.']);
        return redirect()->route('ksan.admin.support.show',['id'=>$id])->with('status','Обращение сохранено. Каталог не менялся; заметка видна только администрации.');
    }
}
