<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\Text;
use Illuminate\Http\Request;
final class DataController
{
    public function index(Request $r,CatalogEditor $editor,Accounts $accounts)
    {
        $admin=$r->attributes->get('ksan_admin');if(!$admin)abort(403);$navigation=Registry::forUser($admin);$groups=[];
        $legacy=['countries','cities','city_aliases','districts','district_aliases','categories','product_categories','offer_categories','seller_card_categories','merge_audit','merge_suggestions'];
        foreach($navigation as $table=>$spec){if(in_array($table,$legacy,true))continue;$spec['count']=(int)$editor->db->value('SELECT COUNT(*) FROM '.$table);$groups[$spec['group']][]=$spec;}
        $q=$r->query('find','');
        if(!is_string($q))abort(422);
        $q=Text::cut(trim($q),80);
        $matches=self::search($admin,$editor,$accounts,$q);
        return response()->view('ksan::admin.data',compact('admin','navigation','groups','q','matches'));
    }

    /** Explicit searches only. Return titles and local links, never setting values. */
    public static function search(array $actor,CatalogEditor $editor,Accounts $accounts,string $query): array
    {
        $query=Text::key($query);
        if($query===''||!empty($actor['blocked']))return [];
        $visible=Registry::forUser($actor);
        $matches=[];
        foreach(['platforms'=>'name','sellers'=>'canonical_name','seller_cards'=>'name','products'=>'name','offers'=>'title','platform_cities'=>'name','platform_districts'=>'name'] as $table=>$field){
            if(!isset($visible[$table]))continue;
            $rows=$editor->db->all("SELECT id,$field AS title FROM $table WHERE instr(ksan_fold($field),?)>0 ORDER BY id LIMIT 8",[$query]);
            foreach($rows as $row){
                $matches[$visible[$table]['title']][]=[
                    'label'=>$row['title'].' · №'.$row['id'],
                    'url'=>route('ksan.admin.edit',['table'=>$table,'key'=>$editor->key($table,$row)])
                ];
            }
        }
        if(!empty($actor['is_root'])){
            foreach($accounts->db->all("SELECT id,name,login FROM admin_users WHERE instr(ksan_fold(name||' '||login),?)>0 ORDER BY id LIMIT 8",[$query]) as $user)
                $matches['Сотрудники'][]=['label'=>$user['name'].' · '.$user['login'],'url'=>route('ksan.admin.user.edit',['id'=>$user['id']])];
            foreach(SystemSettingsSchema::fields() as $id=>$field){
                if(!str_contains(Text::key($field['label'].' '.$id),$query))continue;
                $matches['Настройки'][]=['label'=>$field['label'],'url'=>route('ksan.admin.settings').'#value-'.$id];
                if(count($matches['Настройки'])===8)break;
            }
        }
        return $matches;
    }
}
