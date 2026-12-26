<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Indexer,Text};
final class BulkActions
{
    public const RECORDS=['approve'=>'Одобрить','pending'=>'На проверку','hide'=>'Скрыть','delete'=>'Удалить'];
    public const MEDIA=['approve'=>'Одобрить','pending'=>'На проверку','reject'=>'Отклонить','enable'=>'Включить одобренные','disable'=>'Отключить','delete'=>'Удалить','group_sellers'=>'В группу «Продавцы»','group_products'=>'В группу «Товары»','group_platforms'=>'В группу «Маркетплейсы»','group_other'=>'Без группы'];
    public static function selection(array $selected,array $etags): array
    {
        if(!$selected||count($selected)>100)throw new \RuntimeException('BULK_SELECTION');$out=[];
        foreach($selected as $key){if(!is_string($key)||strlen($key)>1200||!is_string($etags[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$etags[$key]))throw new \RuntimeException('BULK_SELECTION');$out[$key]=$etags[$key];}return $out;
    }
    public static function reason(\Throwable $e): string
    {
        $s=$e->getMessage();
        foreach(['RECORD_LOCKED'=>'защищено от изменений','ADMIN_RECORD_CHANGED'=>'изменилось — обновите страницу','ADMIN_FORBIDDEN'=>'недостаточно прав','ADMIN_NOT_FOUND'=>'не найдено','MEDIA_DELETED'=>'уже удалено','MEDIA_NOT_APPROVED'=>'сначала одобрите изображение']as $key=>$label)if(str_contains($s,$key))return $label;
        return 'не выполнено: проверьте связанные записи';
    }
    public static function message(array $r): string
    {
        $text='Выполнено: '.$r['success'].'. Не выполнено: '.count($r['errors']).'.';
        if($r['errors'])$text.=' '.implode('; ',array_slice(array_values($r['errors']),0,8)).'.';return $text;
    }
    public static function records(CatalogEditor $editor,array $actor,string $table,string $action,array $selection): array
    {
        if(!in_array($table,['sellers','seller_cards'],true)||!isset(self::RECORDS[$action]))throw new \RuntimeException('BULK_ACTION');
        Accounts::require($actor,'sellers.edit');$out=['success'=>0,'errors'=>[]];
        foreach($selection as $key=>$etag){
            try{
                $row=$editor->row($table,$key);if(!$row)throw new \RuntimeException('ADMIN_NOT_FOUND');
                if($table==='seller_cards'&&$editor->db->value('SELECT 1 FROM sellers WHERE id=? AND is_edit_locked=1',[$row['seller_id']]))throw new \RuntimeException('RECORD_LOCKED');
                if($table==='seller_cards'&&$editor->db->value('SELECT 1 FROM platforms WHERE id=? AND is_edit_locked=1',[$row['platform_id']]))throw new \RuntimeException('RECORD_LOCKED');
                if($action==='delete')$editor->delete($actor,$table,$key,$etag,false);
                else $editor->save($actor,$table,$key,['status'=>match($action){'approve'=>'published','pending'=>'pending','hide'=>'hidden'}],$etag,false);
                $out['success']++;
            }catch(\Throwable $e){$out['errors'][$key]=self::reason($e);}
        }
        if($out['success'])(new Indexer($editor->db))->refresh(false,200);return $out;
    }
    public static function media(MediaLibrary $library,Accounts $accounts,array $actor,string $action,array $selection): array
    {
        Accounts::require($actor,'media.edit');if(!isset(self::MEDIA[$action]))throw new \RuntimeException('BULK_ACTION');$out=['success'=>0,'errors'=>[]];
        $group=str_starts_with($action,'group_')?substr($action,6):null;
        foreach($selection as $uid=>$etag){try{
            $r=$library->act($actor,$uid,$group?'group':$action,$etag,null,null,$group);
            $out['success']++;$accounts->audit((int)$actor['id'],'media_bulk_'.$action,'media_assets',$uid);
            if(isset($r['file_removed'])&&!$r['file_removed'])$out['errors'][$uid]='показ отключён; файл на диске удалить не удалось';
        }catch(\Throwable $e){$out['errors'][$uid]=self::reason($e);}}
        return $out;
    }
}
