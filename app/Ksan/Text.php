<?php
declare(strict_types=1);
namespace App\Ksan;

final class Text
{
    /** Регистр и пробелы не меняют ключ кеша; числа, отрицания и порядок слов сохраняются. */
    public static function key(string $value): string
    {
        if (class_exists(\Normalizer::class)) $value=\Normalizer::normalize($value,\Normalizer::FORM_C) ?: $value;
        if (function_exists('mb_strtolower')) $value=mb_strtolower($value,'UTF-8');
        else $value=strtr(strtolower($value),array_combine(preg_split('//u','АБВГДЕЁЖЗИЙКЛМНОПРСТУФХЦЧШЩЪЫЬЭЮЯ',-1,PREG_SPLIT_NO_EMPTY),preg_split('//u','абвгдеёжзийклмнопрстуфхцчшщъыьэюя',-1,PREG_SPLIT_NO_EMPTY)));
        return trim(preg_replace('/[\s\x{00a0}]+/u',' ',$value)??$value);
    }
    public static function json(mixed $v): string { return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
    public static function tokens(string $v): array { preg_match_all('/[\p{L}\p{N}]+/u',self::key($v),$m);return $m[0]; }
    public static function cut(string $s,int $n): string
    {
        return function_exists('mb_substr')?mb_substr($s,0,$n,'UTF-8'):implode('',array_slice(preg_split('//u',$s,-1,PREG_SPLIT_NO_EMPTY)?:[],0,$n));
    }
    public static function canonical(mixed $v): mixed
    {
        if (!is_array($v)) return $v;
        if (!array_is_list($v)) ksort($v);
        foreach($v as $k=>$x)$v[$k]=self::canonical($x);
        return $v;
    }
    public static function hash(mixed $v): string {return hash('sha256',self::json(self::canonical($v)));}
    /** Общий кеш не предназначен для личных заказов, телефонов, адресов и произвольной переписки. */
    public static function privateQuery(string $s): bool
    {
        return strlen($s)>700 || preg_match('/@|https?:|\+?\d[\d\s()\-]{7,}|\b(?:passport|phone|email|my address|my name|password|secret|my order|account|паспорт|телефон|почта|заказ|парол|секрет|мой адрес|меня зовут|квартира|договор)/iu',$s)===1;
    }
    public static function fts(array $terms): string
    {
        // Синтаксис MATCH строится сервером: операторы, кавычки и SQL от модели не исполняются.
        $out=[];
        foreach(array_slice($terms,0,8) as $term){
            $parts=[];
            foreach(array_slice(self::tokens((string)$term),0,6) as $t){
                if(strlen($t)>1)$parts[]='"'.str_replace('"','""',$t).'"*';
            }
            if($parts)$out[]='('.implode(' AND ',$parts).')';
        }
        return implode(' OR ',$out);
    }
    public static function distance($a,$b,$c,$d): ?float
    {
        if($a===null||$b===null||$c===null||$d===null)return null;
        [$a,$b,$c,$d]=array_map(fn($x)=>deg2rad((float)$x),[$a,$b,$c,$d]);
        $h=sin(($c-$a)/2)**2+cos($a)*cos($c)*sin(($d-$b)/2)**2;
        return 6371.0088*2*asin(sqrt(max(0,min(1,$h))));
    }
}
