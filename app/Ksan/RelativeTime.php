<?php
declare(strict_types=1);
namespace App\Ksan;
final class RelativeTime
{
    public static function timestamp(mixed $value): ?int
    {
        if($value===null||$value==='')return null;
        if(is_int($value)||(is_string($value)&&ctype_digit($value)))return (int)$value>0?(int)$value:null;
        if(!is_string($value))return null;
        try{return (new \DateTimeImmutable($value,new \DateTimeZone('UTC')))->getTimestamp();}catch(\Throwable){return null;}
    }
    private static function plural(int $n,array $forms):string{return $forms[($n%100>=11&&$n%100<=14)?2:match($n%10){1=>0,2,3,4=>1,default=>2}];}
    public static function checked(mixed $value,?int $now=null,?string $locale=null): string
    {
        $time=self::timestamp($value);if($time===null)return '';$now??=time();if($time>$now+60)return '';
        $delta=max(0,$now-$time);$en=($locale??L::locale())==='en';
        if($delta<60)return $en?'Checked just now':'Проверено только что';
        if($delta<3600){$n=(int)floor($delta/60);return $en?'Checked '.$n.' minute'.($n===1?'':'s').' ago':'Проверено '.$n.' '.self::plural($n,['минуту','минуты','минут']).' назад';}
        if($delta<86400){$n=(int)floor($delta/3600);return $en?'Checked '.$n.' hour'.($n===1?'':'s').' ago':'Проверено '.$n.' '.self::plural($n,['час','часа','часов']).' назад';}
        if($delta<172800)return $en?'Checked over a day ago':'Проверено более суток назад';
        if($delta<2592000){$n=(int)floor($delta/86400);return $en?'Checked '.$n.' days ago':'Проверено '.$n.' '.self::plural($n,['день','дня','дней']).' назад';}
        return $en?'Checked over a month ago':'Проверено более месяца назад';
    }
    public static function exact(mixed $value):string{$t=self::timestamp($value);return $t?gmdate('Y-m-d H:i:s',$t).' UTC':'';}
}
