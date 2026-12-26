<?php
declare(strict_types=1);
namespace App\Ksan;
/** Exact source types plus conservative inflection/one-character matching for the local parser. */
final class DeliveryTypes
{
    public function __construct(private Db $db){}
    private static function words(string $text): array{return array_map([OfflinePlanner::class,'stem'],Text::tokens($text));}
    private static function near(string $a,string $b): bool
    {
        if($a===$b)return true;$a=preg_split('//u',$a,-1,PREG_SPLIT_NO_EMPTY);$b=preg_split('//u',$b,-1,PREG_SPLIT_NO_EMPTY);
        if(min(count($a),count($b))<6||abs(count($a)-count($b))>1)return false;$i=0;$j=0;$n=0;
        while($i<count($a)&&$j<count($b)){if($a[$i]===$b[$j]){$i++;$j++;continue;}if(++$n>1)return false;if(count($a)>=count($b))$i++;if(count($b)>=count($a))$j++;}
        return $n+count($a)-$i+count($b)-$j<=1;
    }
    public function dictionary(string $message): array
    {
        $tokens=Text::tokens($message);$words=self::words($message);$found=[];
        foreach($this->db->all("SELECT d.id,d.platform_id,d.name,d.source_name,d.fulfillment FROM platform_delivery_types d JOIN platforms p ON p.id=d.platform_id WHERE d.enabled=1 AND p.status='published'") as $row){
            foreach(array_unique([$row['name'],$row['source_name']]) as $name){$needle=self::words($name);if(!$needle||count($needle)>8)continue;
                for($start=0;$start+count($needle)<=count($words);$start++){$ok=true;foreach($needle as $j=>$part)if(!self::near($part,$words[$start+$j])){$ok=false;break;}if($ok){$row['query_alias']=implode(' ',array_slice($tokens,$start,count($needle)));$found[(int)$row['id']]=$row;break 2;}}
            }
        }
        return array_values($found);
    }
    public function resolve(string $name,?int $platform): array
    {
        $rows=$this->dictionary($name);$key=implode(' ',self::words($name));$exact=array_values(array_filter($rows,fn($r)=>implode(' ',self::words($r['name']))===$key||implode(' ',self::words($r['source_name']))===$key));$rows=$exact?:$rows;
        $seen=[];$names=[];$out=[];
        foreach($rows as $row){if($platform&&(int)$row['platform_id']!==$platform)continue;if(isset($seen[$row['platform_id']]))throw new \RuntimeException('CLARIFY_DELIVERY');$seen[$row['platform_id']]=true;$names[implode(' ',self::words($row['source_name']?:$row['name']))]=true;$out[]=(int)$row['id'];}
        if(!$out||count($names)!==1)throw new \RuntimeException('CLARIFY_DELIVERY');return $out;
    }
}
