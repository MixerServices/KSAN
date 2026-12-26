<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{VexaContent,ProjectLinks,Text,Plan,AiDiagnostics,State};
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class VexaContentController extends Controller
{
    public function __construct(private Accounts $accounts) {}
    private function actor(Request $r): array
    {
        $actor=$r->attributes->get('ksan_admin');if(!is_array($actor)||empty($actor['is_root'])||!empty($actor['blocked'])||!empty($actor['must_change_password']))abort(403);return $actor;
    }
    private function page(Request $r,string $view,array $data=[])
    {
        $admin=$this->actor($r);return response()->view('ksan::admin.'.$view,['admin'=>$admin,'navigation'=>Registry::forUser($admin),...$data])->header('Cache-Control','private, no-store');
    }
    private function fail(\Throwable $e)
    {
        $message=match($e->getMessage()){
            'ADMIN_RECORD_CHANGED'=>'Данные уже изменились. Перезагрузите страницу перед сохранением.',
            'TEXT_VALUE'=>'Одна фраза — до 400 символов без управляющих кодов. Проверьте также длину полей футера.',
            'TEXT_PLACEHOLDERS'=>'Сохраните все подстановки вида :count из исходной фразы, не добавляя новые.',
            'PROJECT_URL'=>'Нужен безопасный http:// или https:// адрес. У ссылки футера также допустим путь /about.',
            'PROJECT_LABEL'=>'Введите название длиной до 240 байт.',
            'PROJECT_TTL'=>'Срок доступности: от 0 до 8760 часов; 0 — до ручного отключения.',
            default=>'Не удалось сохранить. Проверьте длину текста, выбранные поля и состояние базы.'};
        return back()->withErrors(['admin'=>$message]);
    }
    public function texts(Request $r)
    {
        $this->actor($r);$q=Text::cut((string)$r->query('q',''),200);$section=(string)$r->query('section','');
        $rows=(new VexaContent($this->accounts->db))->entries($q,$section);$page=Pagination::slice($rows,(int)$r->query('page',1),20);
        return $this->page($r,'vexa-texts',['page'=>$page,'q'=>$q,'section'=>$section]);
    }
    public function saveTexts(Request $r)
    {
        $actor=$this->actor($r);$rows=$r->input('texts');if(!is_array($rows))abort(422);
        try {$count=(new VexaContent($this->accounts->db))->save($rows,(int)$actor['id']);$this->accounts->audit((int)$actor['id'],'vexa_texts_saved','vexa_texts',null,['rows'=>$count]);}
        catch(\Throwable $e){return $this->fail($e);}
        return back()->with('status','Тексты сохранены. Новые ответы и следующий показ страницы используют ваши формулировки.');
    }
    public function links(Request $r)
    {
        $this->actor($r);$settings=(new VexaContent($this->accounts->db))->settings();
        $rows=$this->accounts->db->all('SELECT * FROM project_links ORDER BY position,id');
        return $this->page($r,'project-links',['page'=>Pagination::slice($rows,(int)$r->query('page',1),20),'settings'=>$settings,'etag'=>Text::hash($settings)]);
    }
    public function saveLink(Request $r)
    {
        $actor=$this->actor($r);$r->validate(['id'=>'nullable|integer|min:1','url'=>'required|string|max:4096','label_ru'=>'required|string|max:240','label_en'=>'nullable|string|max:240','kind'=>'required|string','ttl_hours'=>'nullable|integer|min:0|max:8760','position'=>'nullable|integer|min:0|max:10000']);
        try {$id=(new ProjectLinks($this->accounts->db))->save($r->only(['id','etag','url','label_ru','label_en','kind','available','enabled','ttl_hours','position']),(int)$actor['id']);$this->accounts->audit((int)$actor['id'],'project_link_saved','project_links',(string)$id,[]);}
        catch(\Throwable $e){return $this->fail($e);}
        return back()->with('status','Адрес сохранён. Публичная выдача проверяет флаги и срок доступности при каждом переходе.');
    }
    public function deleteLink(Request $r,int $id)
    {
        $actor=$this->actor($r);
        try {$this->accounts->db->transaction(function()use($r,$id,$actor){
            $row=$this->accounts->db->one('SELECT * FROM project_links WHERE id=?',[$id]);
            if(!$row||!hash_equals(Text::hash($row),(string)$r->input('etag')))throw new \RuntimeException('ADMIN_RECORD_CHANGED');
            $this->accounts->db->run('DELETE FROM project_links WHERE id=?',[$id]);$this->accounts->audit((int)$actor['id'],'project_link_deleted','project_links',(string)$id,[]);
        });}catch(\Throwable $e){return $this->fail($e);}
        return back()->with('status','Адрес удалён. Старый переход больше не работает.');
    }
    public function saveFooter(Request $r)
    {
        $actor=$this->actor($r);
        try {(new VexaContent($this->accounts->db))->saveSettings($r->only(['extra_label_ru','extra_label_en','extra_url','mirror_triggers']),(int)$actor['id'],(string)$r->input('etag'));$this->accounts->audit((int)$actor['id'],'vexa_footer_saved','vexa_site_settings',null,[]);}
        catch(\Throwable $e){return $this->fail($e);}
        return back()->with('status','Футер и дополнительные фразы сохранены.');
    }
    public function structure(Request $r)
    {
        $this->actor($r);$example=array_replace(Plan::defaults(),['target'=>'sellers','terms'=>['телевизор lg'],'city'=>'Тамбов','require_product'=>true,'preview_limit'=>5,'local_only'=>true]);
        return $this->page($r,'ai-structure',['schema'=>Plan::schema(),'example'=>$example,'diagnostics'=>AiDiagnostics::snapshot(config('ksan'),new State($this->accounts->db))]);
    }
}
