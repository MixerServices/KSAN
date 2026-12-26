<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
/** Source identities and queue ownership are not ordinary editable content. */
final class RecordPolicy
{
    public static function create(string $table): bool
    {return !Registry::get($table)['readonly']&&$table!=='inventory_positions';}
    public static function delete(string $table): bool {return self::create($table);}
    public static function readonly(string $table,string $field,bool $exists=true): bool
    {
        if(Registry::get($table)['readonly'])return true;
        if($table==='inventory_positions')return $field!=='note_override';
        if($exists&&in_array($table,['platform_cities','platform_districts','platform_categories','platform_packaging_units','platform_delivery_types'],true)&&in_array($field,['platform_id','platform_city_id','external_id','external_category_id','external_subcategory_id'],true))return true;
        if($exists&&$table==='platform_packaging_units'&&in_array($field,['symbol','unit_id'],true))return true;
        return false;
    }
    public static function validate(string $table,array $input,bool $exists): void
    {
        if(!$exists&&!self::create($table))throw new \RuntimeException('ADMIN_READ_ONLY');
        foreach($input as $field=>$value)if(self::readonly($table,(string)$field,$exists))throw new FieldError([$field=>'Это поле задаётся источником или исполнителем. Для исправления используйте связанную карточку.']);
        if(in_array($table,['platform_cities','platform_districts','platform_categories'],true)&&array_intersect(array_keys($input),['city_id','district_id','category_id','confirmed']))throw new FieldError(['admin'=>'Сопоставление с внутренними справочниками KSAN отключено. Используйте данные маркетплейса.']);
        if($table==='inventory_positions'&&isset($input['note_override'])&&strlen((string)$input['note_override'])>8000)throw new FieldError(['note_override'=>'Примечание слишком длинное.']);
    }
}
