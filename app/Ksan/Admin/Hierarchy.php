<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Навигация предметной области. Внутренние связи доступны из родительской карточки. */
final class Hierarchy
{
    public static function children(string $table): array
    {
        return match($table){
            'platforms'=>[
                ['seller_cards','platform_id','Магазины'],['platform_products','platform_id','Товары источника'],['platform_delivery_types','platform_id','Типы доставки'],['inventory_scans','platform_id','Снимки магазинов'],['parser_sync_runs','platform_id','Синхронизации'],['platform_endpoints','platform_id','Ссылки'],
                ['platform_photos','platform_id','Фотографии'],['platform_aliases','platform_id','Другие названия'],
                ['platform_categories','platform_id','Категории площадки'],['platform_cities','platform_id','Города площадки'],['platform_packaging_units','platform_id','Единицы и упаковка площадки']],
            'seller_cards'=>[['platform_products','card_id','Исходные товары'],['inventory_scans','card_id','История обновлений магазина'],['offers','card_id','Товары продавца'],['photos','card_id','Фотографии'],['seller_contacts','card_id','Контакты'],['seller_reviews','card_id','Отзывы']],
            'sellers'=>[['seller_cards','seller_id','Представительства на маркетплейсах'],['seller_platform_rules','seller_id','Приоритеты площадок'],['seller_contacts','seller_id','Общие контакты']],
            'platform_products'=>[['inventory_positions','source_id','Наличие и примечания'],['platform_product_categories','platform_product_id','Категории источника'],['inventory_image_sources','source_id','Исходные фотографии']],
            'inventory_positions'=>[['inventory_history','offer_id','История цены и наличия']],
            'parser_sync_runs'=>[['parser_sync_tasks','run_id','Задания работников'],['inventory_scans','run_id','Снимки магазинов']],
            'inventory_scans'=>[['inventory_pages','scan_id','Страницы категорий'],['inventory_products','scan_id','Товары снимка'],['inventory_history','scan_id','Изменения наличия'],['inventory_scan_tasks','scan_id','Связанные задания']],
            'inventory_products'=>[['inventory_stock_pages','scan_product_id','Города и позиции'],['inventory_product_categories','scan_product_id','Категории']],
            'platform_delivery_types'=>[['inventory_positions','platform_delivery_type_id','Наличие с этим способом получения']],
            'offers'=>[['offer_coverage','offer_id','Где продаётся и по какой цене'],['inventory_positions','offer_id','Данные источника и примечание'],['inventory_history','offer_id','История цены и наличия'],['offer_links','offer_id','Ссылки на товар'],['photos','offer_id','Фотографии'],['product_reviews','offer_id','Отзывы о товаре']],
            'products'=>[['platform_products','product_id','Происхождение товара'],['product_variants','product_id','Фасовки и комплектации'],['offers','product_id','Продавцы этого товара'],['photos','product_id','Общие фотографии'],['product_reviews','product_id','Отзывы о модели']],
            'product_variants'=>[['offers','variant_id','Предложения этой фасовки']],
            'countries'=>[['cities','country_code','Города']],
            'cities'=>[['districts','city_id','Районы'],['city_aliases','city_id','Варианты названия'],['platform_cities','city_id','Соответствия маркетплейсов']],
            'districts'=>[['district_aliases','district_id','Варианты названия'],['platform_districts','district_id','Соответствия маркетплейсов']],
            'platform_cities'=>[['platform_districts','platform_city_id','Районы площадки']],
            'categories'=>[['categories','parent_id','Подкатегории'],['platform_categories','category_id','Соответствия маркетплейсов']],
            'platform_categories'=>[['platform_categories','parent_id','Подкатегории площадки']],
            default=>[],
        };
    }
    /** Дочерние записи показываются у владельца, а не отдельными плоскими пунктами меню. */
    public static function childGroups(string $table): array
    {
        $groups=[];
        foreach(self::children($table)as $child){
            $name=match(true){
                in_array($child[0],['platform_endpoints','platform_photos','platform_aliases','photos','seller_contacts'],true)=>'Ссылки и оформление',
                in_array($child[0],['platform_categories','platform_packaging_units','platform_cities','platform_districts','countries','cities','districts','categories','city_aliases','district_aliases'],true)=>'Справочники площадки',
                in_array($child[0],['seller_reviews','product_reviews'],true)=>'Отзывы',
                default=>'Каталог и предложения',
            };
            $groups[$name][]=$child;
        }
        return $groups;
    }
    public static function filterFields(string $table): array
    {
        $fields=[];
        foreach(['platforms','seller_cards','sellers','offers','products','product_variants','countries','cities','districts','platform_cities','categories','platform_categories','platform_products','inventory_positions','parser_sync_runs','inventory_scans','inventory_products','platform_delivery_types']as $parent)
            foreach(self::children($parent)as [$child,$field])if($child===$table)$fields[]=$field;
        return array_values(array_unique($fields));
    }
    public static function primaryParent(string $table): ?array
    {
        return match($table){
            'platform_products'=>['seller_cards','card_id'],
            'inventory_positions'=>['platform_products','source_id'],
            'inventory_scans'=>['seller_cards','card_id'],
            'inventory_products','inventory_pages'=>['inventory_scans','scan_id'],
            'inventory_stock_pages','inventory_product_categories'=>['inventory_products','scan_product_id'],
            'parser_sync_runs','platform_delivery_types'=>['platforms','platform_id'],
            'parser_sync_tasks'=>['parser_sync_runs','run_id'],
            'categories'=>['categories','parent_id'],
            'seller_cards','platform_endpoints','platform_photos','platform_aliases','platform_categories','platform_packaging_units','platform_cities'=>['platforms','platform_id'],
            'offers','seller_reviews'=>['seller_cards','card_id'],
            'product_variants'=>['products','product_id'],
            'offer_coverage','offer_links'=>['offers','offer_id'],
            'cities'=>['countries','country_code'], 'districts','city_aliases'=>['cities','city_id'],
            'district_aliases'=>['districts','district_id'], 'platform_districts'=>['platform_cities','platform_city_id'],
            default=>null,
        };
    }
    /** Цепочка родителей без ручных ID в ссылках и без раскрытия недоступных по роли записей. */
    public static function breadcrumbs(\App\Ksan\Db $db,array $actor,string $table,array $row): array
    {
        $path=[];$seen=[];
        for($i=0;$i<8;$i++) {
            $parent=in_array($table,['categories','platform_categories'],true)&&!empty($row['parent_id'])?[$table,'parent_id']:self::primaryParent($table);
            if(!$parent&&$table==='photos')foreach(['offer_id'=>'offers','card_id'=>'seller_cards','product_id'=>'products']as $field=>$owner)if(!empty($row[$field])){$parent=[$owner,$field];break;}
            if(!$parent||empty($row[$parent[1]])||!Accounts::allowed($actor,Registry::get($parent[0])['group'].'.view'))break;
            $id=$row[$parent[1]];$signature=$parent[0].':'.$id;if(isset($seen[$signature]))break;$seen[$signature]=true;
            $key=$parent[0]==='countries'?'code':'id';$next=$db->one('SELECT * FROM '.$parent[0].' WHERE '.$key.'=?',[$id]);if(!$next)break;
            array_unshift($path,['table'=>$parent[0],'row'=>$next]);$table=$parent[0];$row=$next;
        }
        return $path;
    }
    /** Не показываем технические атрибуты; внешние идентификаторы доступны импортам, а не ручному вводу. */
    public static function hidden(string $table,string $field): bool
    {
        if(in_array($table,['platform_cities','platform_districts','platform_categories'],true)&&in_array($field,['city_id','district_id','category_id','confirmed'],true))return true;
        if($field==='external_id'&&str_starts_with($table,'platform_'))return false;
        if(in_array($field,['id','code','uid','creation_source','created_by_admin_id','is_edit_locked','created_at','updated_at','external_id','external_key','legacy_id','legacy_source','identity_key','identity_verified','merge_origin','views','recommendation_count'],true))return true;
        if(in_array($table,['products','product_variants','offers'],true)&&$field==='unit')return true;
        if(in_array($field,['category','categories_text'],true)&&in_array($table,['products','seller_cards'],true))return true;
        if($table==='platform_endpoints'&&$field==='parser_role')return true;
        if($table==='photos'&&$field==='position')return false;
        return false;
    }
    public static function mainTables(): array
    {
        return ['platforms','seller_cards','offers','products','sellers','platform_products','platform_cities','platform_districts','platform_categories','platform_delivery_types','platform_packaging_units','inventory_positions','inventory_scans','parser_sync_runs','seller_reviews','product_reviews','promotion_rules'];
    }
}
