<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,Feed,Indexer,Merger,Text};
use RuntimeException;

/** CRUD только белого списка с правами раздела, оптимистической версией и запретом locked-записей. */
final class CatalogEditor
{
    public function __construct(public readonly Db $db,private Accounts $accounts) {$this->db->webWrites(true);}
    private array $columnCache=[];
    public function columns(string $table): array {Registry::get($table);return $this->columnCache[$table]??=$this->db->all('PRAGMA table_info('.$table.')');}
    public function key(string $table,array $row): string
    {
        $key=[];foreach($this->columns($table)as $c)if($c['pk'])$key[$c['name']]=$row[$c['name']];
        return rtrim(strtr(base64_encode(Text::json($key)),'+/','-_'),'=');
    }
    private function where(string $table,string $key): array
    {
        if(strlen($key)>1200||!preg_match('/^[a-zA-Z0-9_-]+$/D',$key))throw new RuntimeException('ADMIN_BAD_KEY');
        $raw=base64_decode(strtr($key,'-_','+/'),true);$values=$raw?json_decode($raw,true):null;
        $keys=[];foreach($this->columns($table)as $c)if($c['pk'])$keys[]=$c['name'];
        if(!is_array($values)||array_diff(array_keys($values),$keys)||array_diff($keys,array_keys($values)))throw new RuntimeException('ADMIN_BAD_KEY');
        $params=[];$parts=[];foreach($keys as $name){if(!is_scalar($values[$name]))throw new RuntimeException('ADMIN_BAD_KEY');$parts[]=$name.'=?';$params[]=$values[$name];}
        return [implode(' AND ',$parts),$params];
    }
    public function row(string $table,string $key): ?array {[$where,$params]=$this->where($table,$key);return $this->db->one('SELECT * FROM '.$table.' WHERE '.$where,$params);}
    public static function publicationStates(string $table): array
    {
        return in_array($table,['platforms','sellers','seller_cards','offers'],true)
            ? Registry::options('status',$table) : [];
    }
    public function page(array $user,string $table,int $page=1,string $q='',array $filters=[],int $perPage=30): array
    {
        $spec=Registry::get($table);Accounts::require($user,$spec['group'].'.view');
        $columns=$this->columns($table);$pk=array_values(array_filter($columns,fn($c)=>$c['pk']));$order=$pk?implode(',',array_column($pk,'name')):'rowid';
        if(in_array($table,['platform_endpoints','seller_contacts','offer_links'],true))$order='(sort_position IS NULL),sort_position ASC,priority DESC,id';
        $params=[];$where='';$text=[];
        foreach($columns as $c)if(in_array($c['name'],['name','canonical_name','title','label','alias','code','external_id','status','kind','target_key','error_code','note'],true))$text[]=$c['name'];
        if($q!==''&&$text){$where=' WHERE ('.implode(' OR ',array_map(fn($c)=>$c.' LIKE ?',$text)).')';foreach($text as $_)$params[]='%'.Text::cut($q,100).'%';}
        $allowed=Hierarchy::filterFields($table);
        if(self::publicationStates($table))$allowed[]='status';
        foreach($filters as $field=>$value)if(in_array($field,$allowed,true)&&is_scalar($value)&&$value!=='') {
            $where.=($where?' AND ':' WHERE ').$field.'=?';$params[]=$value;
        }
        if($table==='platform_endpoints'&&!Accounts::allowed($user,'parser.view'))$where.=($where?' AND ':' WHERE ')."visibility='public'";
        if(in_array($table,['categories','platform_categories'],true)&&$q===''&&empty($filters['parent_id']))$where.=($where?' AND ':' WHERE ').'parent_id IS NULL';
        $pagination=Pagination::make((int)$this->db->value('SELECT COUNT(*) FROM '.$table.$where,$params),$page,Pagination::size($perPage));
        $rows=$this->db->all('SELECT * FROM '.$table.$where.' ORDER BY '.$order.' LIMIT '.$pagination['per_page'].' OFFSET '.$pagination['offset'],$params);
        $more=$pagination['current']<$pagination['last'];
        if(in_array($table,['categories','platform_categories'],true)&&$rows){
            $ids=array_column($rows,'id');$counts=$this->db->all('SELECT parent_id,COUNT(*) AS total FROM '.$table.' WHERE parent_id IN('.Db::marks($ids).') GROUP BY parent_id',$ids);
            $counts=array_column($counts,'total','parent_id');foreach($rows as &$row)$row['_child_count']=(int)($counts[$row['id']]??0);unset($row);
        }
        return compact('rows','more','columns','spec','pagination');
    }
    public function save(array $actor,string $table,?string $key,array $input,string $etag='',bool $refresh=true,bool $audit=true): string
    {
        $spec=Registry::get($table);Accounts::require($actor,$spec['group'].'.edit');
        if($spec['readonly'])throw new RuntimeException('ADMIN_READ_ONLY');
        $columns=$this->columns($table);$old=$key?$this->row($table,$key):null;
        if($key&&!$old)throw new RuntimeException('ADMIN_NOT_FOUND');
        RecordPolicy::validate($table,$input,$old!==null);
        if($table==='platform_endpoints'&&(($old['visibility']??'public')==='parser'||($input['visibility']??'public')==='parser'||!empty($old['parser_enabled'])||!empty($input['parser_enabled'])))Accounts::require($actor,'parser.edit');
        if(!empty($old['is_edit_locked']))throw new RuntimeException('RECORD_LOCKED');
        $names=array_column($columns,'name');
        if(array_intersect(array_keys($input),['creation_source','created_by_admin_id']))throw new RuntimeException('PROVENANCE_READ_ONLY');
        if(array_diff(array_keys($input),$names))throw new RuntimeException('ADMIN_UNKNOWN_FIELD');
        $data=[];
        foreach($columns as $c){
            $name=$c['name'];
            if(!array_key_exists($name,$input))continue;
            if($old&&$c['pk'])continue;
            if(!$old&&$name==='id'&&strtoupper($c['type'])==='INTEGER')continue;
            if($name==='is_edit_locked'&&empty($actor['is_root'])){if(!empty($input[$name]))throw new RuntimeException('ADMIN_FORBIDDEN');continue;}
            $v=$input[$name];if(!is_scalar($v)&&$v!==null)throw new RuntimeException('ADMIN_VALUE_FORMAT');
            $v=is_string($v)?trim($v):$v;

            // ConvertEmptyStringsToNull в Laravel не должен ломать DEFAULT '' и '{}'.
            if($v===null||$v==='') {
                if($c['notnull']||$c['pk']) {
                    $default=$c['dflt_value'];
                    if($default!==null)$v=trim((string)$default,"'\"");
                    else throw new FieldError([$name=>'Заполните поле «'.Registry::label($name).'».']);
                } else $v=null;
            }

            if($v!==null){
                if(strtoupper($c['type'])==='INTEGER'){
                    if(!preg_match('/^-?\d+$/D',(string)$v))throw new RuntimeException('ADMIN_INTEGER:'.$name);$v=(int)$v;
                }elseif(strtoupper($c['type'])==='REAL'){
                    $v=str_replace(',','.',(string)$v);if(!is_numeric($v)||!is_finite((float)$v))throw new RuntimeException('ADMIN_NUMBER:'.$name);$v=(float)$v;
                }elseif(strlen((string)$v)>60000)throw new RuntimeException('ADMIN_TEXT_LENGTH');
                if(str_ends_with($name,'_json'))try {json_decode((string)$v,true,64,JSON_THROW_ON_ERROR);}catch(\JsonException){throw new FieldError([$name=>'Некорректный JSON в поле «'.Registry::label($name).'».']);}
            }
            $data[$name]=$v;
        }
        if(!$old)foreach($columns as $c) {
            if(($c['notnull']||$c['pk'])&&$c['dflt_value']===null&&!array_key_exists($c['name'],$data)
                &&!in_array($c['name'],['id','created_at','updated_at'],true))
                throw new FieldError([$c['name']=>'Заполните поле «'.Registry::label($c['name']).'».']);
        }
        // A manually chosen photo must survive a later parser run. Operators may re-enable auto updates separately.
        if($table==='photos'&&(!$old||(isset($data['photo_uid'])&&$data['photo_uid']!==$old['photo_uid'])||(array_key_exists('thumb_uid',$data)&&$data['thumb_uid']!==$old['thumb_uid'])))$data['parser_managed']=0;
        if(in_array('updated_at',$names,true))$data['updated_at']=gmdate('Y-m-d H:i:s');
        if(!$old&&in_array('created_at',$names,true)&&!array_key_exists('created_at',$data))$data['created_at']=gmdate('Y-m-d H:i:s');
        if(!$old&&in_array('created_by_admin_id',$names,true))$data['created_by_admin_id']=(int)$actor['id'];
        if(!$old&&in_array('creation_source',$names,true)){$data['creation_source']='admin';$data['created_by_admin_id']=(int)$actor['id'];}
        // Свободная перестановка владельца карточки обошла бы проверку объединений.
        if($old&&$table==='seller_cards'&&isset($data['seller_id'])&&(int)$old['seller_id']!==(int)$data['seller_id'])throw new RuntimeException('USE_MERGE_MODULE');
        $newKey=$this->db->transaction(function()use($actor,$table,$key,$old,$data,$etag){
            if($key){
                $latest=$this->row($table,$key);
                if(!$latest||!hash_equals(Text::hash($latest),$etag))throw new RuntimeException('ADMIN_RECORD_CHANGED');
                if(!empty($latest['is_edit_locked']))throw new RuntimeException('RECORD_LOCKED');
                [$where,$params]=$this->where($table,$key);
                if(isset($latest['id']))(new Feed($this->db))->row($table,['id'=>$latest['id']]+$data);
                elseif($data)$this->db->run('UPDATE '.$table.' SET '.implode(',',array_map(fn($c)=>$c.'=?',array_keys($data))).' WHERE '.$where,[...array_values($data),...$params]);
                if($table==='inventory_positions'){$this->db->run("INSERT OR IGNORE INTO dirty(kind,entity_id) VALUES('offer',?)",[$latest['offer_id']]);$this->db->run('UPDATE meta SET revision=revision+1 WHERE id=1');}
                return $key;
            }
            $id=(new Feed($this->db))->row($table,$data);
            $row=$data;if($id&&in_array('id',array_column($this->columns($table),'name'),true))$row['id']=$id;
            return $this->key($table,$row);
        });
        if($audit)$this->auditSaved($actor,$table,$newKey,$old!==null,array_keys($data));
        // Малый инкрементальный пакет, а не переиндексация всего каталога в HTTP.
        if($refresh)(new Indexer($this->db))->refresh(false,200);
        return $newKey;
    }
    /** Итоговое событие после коммита составной формы; откат не создаёт ложного успеха. */
    public function auditSaved(array $actor,string $table,string $key,bool $updated,array $fields): void
    {
        $this->accounts->audit((int)$actor['id'],$updated?'record_updated':'record_created',$table,$key,['fields'=>$fields]);
    }
    public function delete(array $actor,string $table,string $key,string $etag,bool $refresh=true): void
    {
        $spec=Registry::get($table);Accounts::require($actor,$spec['group'].'.edit');
        if(!RecordPolicy::delete($table))throw new RuntimeException('ADMIN_READ_ONLY');
        $this->db->transaction(function()use($actor,$table,$key,$etag){
            $old=$this->row($table,$key);if(!$old)throw new RuntimeException('ADMIN_NOT_FOUND');
            if($table==='platform_endpoints'&&(($old['visibility']??'public')==='parser'||!empty($old['parser_enabled'])))Accounts::require($actor,'parser.edit');
            if(!empty($old['is_edit_locked']))throw new RuntimeException('RECORD_LOCKED');
            if(!hash_equals(Text::hash($old),$etag))throw new RuntimeException('ADMIN_RECORD_CHANGED');
            if($table==='platforms'&&$this->db->value('SELECT 1 FROM parser_accounts WHERE platform_id=? LIMIT 1',[$old['id']]))
                throw new FieldError(['admin'=>'Сначала удалите аккаунты парсера в карточке площадки: это безопасно очистит их профили.']);
            [$where,$params]=$this->where($table,$key);$this->db->run('DELETE FROM '.$table.' WHERE '.$where,$params);
        });
        $this->accounts->audit((int)$actor['id'],'record_deleted',$table,$key);
        if($refresh)(new Indexer($this->db))->refresh(false,200);
    }
    public function merge(array $actor,array $cards,int $target): int
    {
        Accounts::require($actor,'sellers.edit');
        $cards=array_values(array_unique(array_filter(array_map('intval',$cards),fn($id)=>$id>0)));
        if(!$cards||count($cards)>50)throw new RuntimeException('MERGE_ARGUMENTS');
        $locked=$this->db->value('SELECT 1 FROM sellers WHERE is_edit_locked=1 AND (id=? OR id IN(SELECT seller_id FROM seller_cards WHERE id IN('.Db::marks($cards).'))) LIMIT 1',[$target,...$cards]);
        if($locked)throw new RuntimeException('RECORD_LOCKED');
        $id=(new Merger($this->db))->merge($cards,$target,'web-admin:'.$actor['id']);
        $this->accounts->audit((int)$actor['id'],'seller_merged','sellers',(string)$target,['cards'=>$cards,'audit_id'=>$id]);
        (new Indexer($this->db))->refresh(false,200);return $id;
    }
}
