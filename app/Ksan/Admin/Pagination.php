<?php
declare(strict_types=1);
namespace App\Ksan\Admin;

/** Одно окно страниц для всех списков; COUNT использует те же фильтры и права, что SELECT. */
final class Pagination
{
    public const SIZES=[15,24,30,50,100];
    public static function size(mixed $value,int $default=30): int
    {return is_scalar($value)&&in_array((int)$value,self::SIZES,true)?(int)$value:$default;}
    public static function make(int $total,int $requested=1,int $perPage=30): array
    {
        $total=max(0,$total);$perPage=max(1,min(100,$perPage));
        $last=max(1,(int)ceil($total/$perPage));$current=max(1,min($last,$requested));
        return ['total'=>$total,'per_page'=>$perPage,'current'=>$current,'last'=>$last,
            'offset'=>($current-1)*$perPage,'from'=>$total?($current-1)*$perPage+1:0,
            'to'=>min($total,$current*$perPage),'pages'=>self::window($current,$last)];
    }
    /** Первая/последняя, соседи и многоточия; размер не зависит от числа записей. */
    public static function window(int $current,int $last): array
    {
        $last=max(1,$last);$current=max(1,min($last,$current));
        if($last<=9)return range(1,$last);
        $start=max(2,$current-2);$end=min($last-1,$current+2);
        if($current<=4){$start=2;$end=6;}
        if($current>=$last-3){$start=$last-5;$end=$last-1;}
        $numbers=array_values(array_unique([1,...range($start,$end),$last]));sort($numbers,SORT_NUMERIC);
        $out=[];$previous=0;
        foreach($numbers as $n){if($previous&&$n-$previous===2)$out[]=$n-1;elseif($previous&&$n-$previous>2)$out[]=null;$out[]=$n;$previous=$n;}
        return $out;
    }
    /** Метаданные небольшого файлового списка (например, бекапов). */
    public static function slice(array $rows,int $page=1,int $perPage=30): array
    {
        $pagination=self::make(count($rows),$page,$perPage);
        return ['rows'=>array_slice($rows,$pagination['offset'],$pagination['per_page']),'pagination'=>$pagination];
    }
}
