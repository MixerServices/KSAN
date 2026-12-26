<?php
declare(strict_types=1);
namespace App\Ksan;
use App\Ksan\Parser\InventoryValues;
/** Search indices over source records only; no canonical city or district entities are created. */
final class InventoryGeography
{
    private ?array $memo=null;
    public function __construct(private Db $db,private ?FileCache $cache=null){}
    private function stem(string $name): string{return implode(' ',array_map([OfflinePlanner::class,'stem'],Text::tokens($name)));}
    private function data(?string $revision=null): array
    {
        if($this->memo!==null)return $this->memo;
        $revision??=(string)$this->db->value("SELECT instance_id || ':' || revision FROM meta WHERE id=1");$key='source-geography-v37:'.$revision;
        $data=$this->cache?->get($key);if(is_array($data)&&isset($data['cities_by_stem'],$data['districts_by_stem']))return $this->memo=$data;
        $data=['cities'=>[],'districts'=>[],'cities_by_stem'=>[],'districts_by_stem'=>[]];
        foreach($this->db->all("SELECT pc.id,pc.platform_id,pc.external_id,pc.name FROM platform_cities pc JOIN platforms p ON p.id=pc.platform_id WHERE p.status='published' ORDER BY pc.id") as $row){
            $data['cities'][(int)$row['id']]=$row;$data['cities_by_stem'][$this->stem(InventoryValues::placeKey($row['name']))][]=(int)$row['id'];
        }
        foreach($this->db->all("SELECT pd.id,pd.platform_city_id,pd.external_id,pd.name,pc.name AS city_name,pc.platform_id FROM platform_districts pd JOIN platform_cities pc ON pc.id=pd.platform_city_id JOIN platforms p ON p.id=pc.platform_id WHERE p.status='published' ORDER BY pd.id") as $row){
            $data['districts'][(int)$row['id']]=$row;$data['districts_by_stem'][$this->stem(InventoryValues::districtKey($row['name']))][]=(int)$row['id'];
        }
        try{$this->cache?->put($key,$data,3600);}catch(\Throwable){}return $this->memo=$data;
    }
    public function cities(string $name,?int $platform=null): array
    {
        $data=$this->data();$key=InventoryValues::placeKey($name);$rows=[];$exact=[];
        foreach($data['cities_by_stem'][$this->stem($key)]??[] as $id){$row=$data['cities'][$id];if($platform&&(int)$row['platform_id']!==$platform)continue;$rows[]=$row;if(InventoryValues::placeKey($row['name'])===$key)$exact[]=$row;}
        return $exact?:$rows;
    }
    public function districts(string $name,array $cities=[],?int $platform=null): array
    {
        $data=$this->data();$key=InventoryValues::districtKey($name);$rows=[];$exact=[];$citySet=array_fill_keys($cities,true);
        foreach($data['districts_by_stem'][$this->stem($key)]??[] as $id){$row=$data['districts'][$id];if(($platform&&(int)$row['platform_id']!==$platform)||($cities&&!isset($citySet[$row['platform_city_id']])))continue;$rows[]=$row;if(InventoryValues::districtKey($row['name'])===$key)$exact[]=$row;}
        return $exact?:$rows;
    }
    public function unambiguous(array $rows,bool $district=false): bool
    {
        if(!$rows)return false;$seen=[];$names=[];
        foreach($rows as $row){$parent=(int)($district?$row['platform_city_id']:$row['platform_id']);if(isset($seen[$parent]))return false;$seen[$parent]=true;$names[$district?InventoryValues::districtKey($row['name']):InventoryValues::placeKey($row['name'])]=true;}
        return count($names)===1;
    }
    public function extend(string $message,array $dictionary,string $revision): array
    {
        $data=$this->data($revision);$tokens=array_slice(Text::tokens($message),0,80);$phrases=[];
        for($i=0;$i<count($tokens);$i++)for($n=1;$n<=8&&$i+$n<=count($tokens);$n++){$phrase=implode(' ',array_slice($tokens,$i,$n));$phrases[$this->stem($phrase)]=$phrase;}
        $platforms=array_unique(array_column($dictionary['platforms'],'id'));$platform=count($platforms)===1?(int)reset($platforms):null;$cities=[];$districts=[];
        foreach($phrases as $stem=>$phrase)foreach($data['cities_by_stem'][$stem]??[] as $id){$row=$data['cities'][$id];if(!$platform||(int)$row['platform_id']===$platform){$row['query_alias']=$phrase;$cities[$id]=$row;}}
        foreach($phrases as $stem=>$phrase)foreach($data['districts_by_stem'][$stem]??[] as $id){$row=$data['districts'][$id];if(($platform&&(int)$row['platform_id']!==$platform)||($cities&&!isset($cities[$row['platform_city_id']])))continue;$row['query_alias']=$phrase;$districts[$id]=$row;}
        if(!$cities&&$districts){$parents=[];foreach($districts as $row)$parents[$row['platform_city_id']]=$data['cities'][$row['platform_city_id']];if($this->unambiguous(array_values($parents)))$cities=$parents;}
        $dictionary['cities']=[];$dictionary['districts']=[];$logical=[];
        foreach($cities as $row){$name=InventoryValues::placeKey($row['name']);if(isset($logical[$name]))continue;$logical[$name]=-(int)$row['id'];$dictionary['cities'][]=['id'=>$logical[$name],'name'=>$row['name'],'alias'=>$name,'query_alias'=>$row['query_alias']??$name,'source_platform_id'=>(int)$row['platform_id']];}
        $seen=[];foreach($districts as $row){$city=InventoryValues::placeKey($row['city_name']);$name=InventoryValues::districtKey($row['name']);$key=$city.'|'.$name;if(isset($seen[$key]))continue;$seen[$key]=true;$dictionary['districts'][]=['id'=>-(int)$row['id'],'name'=>$row['name'],'alias'=>$name,'query_alias'=>$row['query_alias'],'city_id'=>$logical[$city]??-(int)$row['platform_city_id'],'source_platform_id'=>(int)$row['platform_id']];}
        return $dictionary;
    }
}
