<?php
declare(strict_types=1);
namespace App\Ksan\Parser;
use App\Ksan\Text;

/** Pure, strict parsing. Package quantity is never an inferred warehouse balance. */
final class InventoryValues
{
    public static function id(mixed $value): string
    {
        if(!is_string($value)||!preg_match('/^[0-9]{1,18}$/D',$value))throw new ParserException('PRODUCT_ID','Некорректный внешний ID.');
        return $value;
    }
    public static function text(mixed $value,int $max=500): string
    {
        if(!is_string($value)||strlen($value)>$max*4||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$value))throw new ParserException('PRODUCT_DATA','Некорректный текст товарной страницы.');
        return trim($value);
    }
    public static function description(mixed $text): string
    {
        $text=self::text($text,50000);
        return trim(preg_replace('~(?:https?://|www\.)[^\s<>]+~iu','[внешняя ссылка скрыта]',strip_tags($text))??'');
    }
    public static function symbol(string $value): string
    {
        $value=rtrim(Text::key($value),'.');
        return match($value){'штук','штуки','штука','pcs','piece'=>'шт','упак','упаковка','упаковки','упаковок','pack'=>'уп',
            'килограмм','килограмма','килограммов','kg'=>'кг','грамм','грамма','граммов','гр','g'=>'г',
            'литр','литра','литров','l'=>'л','миллилитр','миллилитра','миллилитров','ml'=>'мл',
            'метр','метра','метров','m'=>'м',default=>$value};
    }
    public static function package(string $text): array
    {
        $text=Text::key(self::text($text,150));
        if(!preg_match('/^([0-9]{1,12}(?:[.,][0-9]{1,6})?)\s*([\p{L}][\p{L}.\- ]{0,39})$/uD',$text,$m))throw new ParserException('PRODUCT_PACKAGE','Не распознана фасовка. Нужны количество и единица, например «2 шт» или «0,5 кг».');
        $quantity=str_replace(',','.',$m[1]);[$whole,$fraction]=array_pad(explode('.',$quantity,2),2,'');
        $whole=ltrim($whole,'0');$whole=$whole===''?'0':$whole;$fraction=rtrim($fraction,'0');$quantity=$whole.($fraction!==''?'.'.$fraction:'');
        if((float)$quantity<=0||!is_finite((float)$quantity))throw new ParserException('PRODUCT_PACKAGE','Фасовка должна быть положительной.');
        $symbol=self::symbol($m[2]);$dimension=match($symbol){'г','кг'=>'mass','л','мл'=>'volume','м'=>'length','шт','уп','ед'=>'count',default=>'other'};
        $multiplier=in_array($symbol,['кг','л','м'],true)?1000:1;
        return ['quantity'=>$quantity,'symbol'=>$symbol,'dimension'=>$dimension,'base_multiplier'=>$multiplier,'weight_grams'=>$dimension==='mass'?(float)$quantity*$multiplier:null];
    }
    public static function price(string $text): array
    {
        $text=Text::key(self::text($text,100));
        if(!preg_match('/^([0-9][0-9\s\x{00a0}\x{202f}]*(?:[.,][0-9]{1,2})?)\s*(?:₽|руб\.?|рублей|rub)$/uD',$text,$m))throw new ParserException('PRODUCT_PRICE','Не распознана цена в рублях. Прежний снимок магазина сохранён.');
        $number=preg_replace('/[\s\x{00a0}\x{202f}]/u','',$m[1]);[$major,$minor]=array_pad(explode('.',str_replace(',','.',$number),2),2,'');
        $major=ltrim($major,'0');$major=$major===''?'0':$major;$digits=$major.str_pad($minor,2,'0');
        if(strlen($digits)>15)throw new ParserException('PRODUCT_PRICE','Цена превышает безопасный предел.');
        return ['minor'=>(int)$digits,'currency'=>'RUB'];
    }
    public static function placeKey(string $value): string
    {
        return trim(preg_replace('/[\s.]+/u',' ',str_replace('ё','е',Text::key($value)))??'');
    }
    public static function districtKey(string $value): string
    {
        return self::placeKey(preg_replace('/^(?:ст\.?\s*м\.?|метро|м\.)\s*/ui','',trim($value))??$value);
    }
    public static function image(string $path,string $product): array
    {
        self::id($product);
        if(!preg_match('~^/storage/products/'.preg_quote($product,'~').'/([a-zA-Z0-9_\-.]{1,180})$~D',$path,$m)||!preg_match('/\.(?:png|jpe?g|webp)$/iD',$m[1]))throw new ParserException('PRODUCT_IMAGE_SOURCE','Недопустимый путь изображения товара.');
        return ['key'=>$m[1],'path'=>$path];
    }
}
