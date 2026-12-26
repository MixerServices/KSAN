<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\LinkMonitor;
use App\Ksan\Parser\ParserException;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

final class DomainController extends Controller
{
    public function __construct(private Accounts $accounts,private CatalogEditor $editor){}
    public function check(Request $request,string $id)
    {
        $actor=$request->attributes->get('ksan_admin');
        if(!$actor||!Accounts::allowed($actor,'parser.edit')||!Accounts::allowed($actor,'platforms.edit'))abort(403);
        $row=$this->editor->db->one('SELECT * FROM platform_endpoints WHERE id=?',[(int)$id]);if(!$row)abort(404);
        if(!empty($row['is_edit_locked']))return back()->withErrors(['admin'=>'Запись заблокирована для веб-изменений.']);
        try{
            (new LinkMonitor($this->editor->db,config('ksan-parser')))->request((int)$id);
            $this->accounts->audit((int)$actor['id'],'domain_check_requested','platform_endpoints',$id);
        }catch(ParserException $e){return back()->withErrors(['admin'=>$e->getMessage()]);}
        return back()->with('status','Проверка поставлена в очередь. Планировщик проверит адрес напрямую и через прокси. Для .onion используется только прокси. Обновите страницу для результата.');
    }
}
