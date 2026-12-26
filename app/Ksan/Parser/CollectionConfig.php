<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Urls;

/** Приватные источники и лимиты принадлежат площадке и конкретному адаптеру. */
final class CollectionConfig
{
    public static function defaults(string $module): array
    {
        if($module!=='bumerang')return [];
        return ['login_url'=>'/login','cities_url'=>'/my/account','districts_url'=>'/products','categories_url'=>'/products','delivery_url'=>'/products','delivery_select'=>'select[name="type"]','sellers_url'=>'/stores','products_url'=>'/products','max_pages'=>1000,'pause_ms'=>500,
            'run_timeout'=>3600,'ready_timeout'=>20,'city_select'=>'select[name="city"]','district_select'=>'select[name="region"]','category_blocks'=>'details',
            'seller_links'=>'a[href*="/stores/"]','pagination_links'=>'.pages a[href]',
            'category_title'=>':scope > summary','category_links'=>'a[href]',
            'seller_name'=>'h3','seller_image'=>'img.store-image','seller_description'=>'div.w-full.ws-pl',
            'seller_sales_labels'=>'span','seller_sales_value'=>'b.text-default-50','seller_detail_path'=>'/stores/{id}',
            'product_category_links'=>'a[href*="category="][href*="subcategory="]','product_links'=>'a.group.grid[href*="/products/"]',
            'product_list_image'=>'img.product-image','product_detail_path'=>'/products/{id}',
            'product_title'=>'h2.text-xl','product_description'=>'span.description--text.ws-pl',
            'product_gallery_images'=>'#nav_slide img, img.product-image','product_stock_table'=>'.overflow-scroll table',
            'product_stock_note'=>'.text-xs span','product_empty_selector'=>'main .text-center, .empty-products, [data-empty-products]',
            'product_missing_selector'=>'[data-product-not-found], [data-store-not-found], .error-404, main h1',
            'product_max_images'=>1000,'auth_currency'=>'body','auth_logout'=>'a[href]','auth_notice'=>'div.text-default-150.mr-auto',
            'auth_notice_heading'=>'.font-semibold','auth_notice_text'=>'p'];
    }
    public static function validate(string $module,array $values): array
    {
        $defaults=self::defaults($module);
        if(!$defaults){if(array_filter(array_intersect_key($values,array_flip(['login_url','cities_url','districts_url','categories_url','sellers_url','products_url'])),fn($v)=>$v!==''&&$v!==null))throw new ParserException('COLLECTION_MODULE','У выбранного адаптера пока нет сборщиков каталогов.');return [];}
        if(array_diff(array_keys($values),array_keys($defaults)))throw new ParserException('COLLECTION_CONFIG','Неизвестная настройка сборщика.');
        $out=$defaults;
        foreach($defaults as $key=>$default){
            $value=$values[$key]??$default;
            if(is_int($default)){
                $max=match($key){'max_pages'=>10000,'product_max_images'=>1000,'pause_ms'=>30000,'run_timeout'=>86400,default=>120};
                if(!is_scalar($value)||!preg_match('/^\d{1,5}$/D',(string)$value)||(int)$value> $max || (int)$value<($key==='pause_ms'?0:1))throw new ParserException('COLLECTION_CONFIG','Проверьте числовые ограничения сборщика.');
                $out[$key]=(int)$value;continue;
            }
            if(!is_string($value)||strlen($value)>2048||preg_match('/[\x00-\x1f\x7f]/',$value))throw new ParserException('COLLECTION_CONFIG','Проверьте адреса и селекторы сборщика.');
            $value=trim($value);
            if(in_array($key,['seller_detail_path','product_detail_path'],true)){
                if(str_contains($value,'?')||substr_count($value,'{id}')!==1||\App\Ksan\DomainUrls::path(str_replace('{id}','1',$value))===null||preg_match('/[{}]/',str_replace('{id}','',$value)))throw new ParserException('COLLECTION_URL','Путь магазина должен содержать ровно один {id}.');
            }elseif(str_ends_with($key,'_url')){
                if($value!==''&&\App\Ksan\DomainUrls::path($value)===null)throw new ParserException('COLLECTION_URL','Укажите только путь, например /login или /stores?page=1. Домен задаётся в ссылках маркетплейса, не здесь.');
            }elseif($value===''||strlen($value)>500)throw new ParserException('COLLECTION_SELECTOR','CSS-селектор должен быть заполнен и короче 500 символов.');
            $out[$key]=$value;
        }
        return $out;
    }
}
