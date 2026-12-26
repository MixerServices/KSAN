<?php
declare(strict_types=1);
namespace App\Ksan;

/** The JSON Schema subset used by KSAN. This validates data, never evaluates it. */
final class JsonContract
{
    public static function errors(mixed $value,array $schema,string $path='$',int $depth=0): array
    {
        if($depth>16)return [$path.':depth'];
        $types=(array)($schema['type']??[]);$ok=!$types;
        foreach($types as $type)$ok=$ok||match($type){
            'object'=>is_array($value)&&($value===[]||!array_is_list($value)),
            'array'=>is_array($value)&&array_is_list($value),
            'string'=>is_string($value),'boolean'=>is_bool($value),'null'=>$value===null,
            'integer'=>is_int($value),'number'=>is_int($value)||is_float($value),default=>false};
        if(!$ok)return [$path.':type'];
        if(isset($schema['enum'])&&!in_array($value,$schema['enum'],true))return [$path.':enum'];
        if($value===null)return [];
        $errors=[];
        if(is_string($value)&&isset($schema['maxLength'])&&preg_match_all('/./us',$value)>$schema['maxLength'])$errors[]=$path.':maxLength';
        if(is_int($value)||is_float($value))foreach(['minimum','maximum']as $bound)if(isset($schema[$bound])&&($bound==='minimum'?$value<$schema[$bound]:$value>$schema[$bound]))$errors[]=$path.':'.$bound;
        if(in_array('object',$types,true)&&is_array($value)){
            foreach($schema['required']??[]as $key)if(!array_key_exists($key,$value))$errors[]=$path.'.'.$key.':required';
            if(($schema['additionalProperties']??true)===false&&array_diff(array_keys($value),array_keys($schema['properties']??[])))$errors[]=$path.':additionalProperties';
            foreach($schema['properties']??[]as $key=>$child)if(array_key_exists($key,$value))$errors=[...$errors,...self::errors($value[$key],$child,$path.'.'.$key,$depth+1)];
        }elseif(in_array('array',$types,true)&&is_array($value)){
            foreach(['minItems','maxItems']as $bound)if(isset($schema[$bound])&&($bound==='minItems'?count($value)<$schema[$bound]:count($value)>$schema[$bound]))$errors[]=$path.':'.$bound;
            foreach(array_slice($value,0,100)as $i=>$item)$errors=[...$errors,...self::errors($item,$schema['items']??[],$path.'['.$i.']',$depth+1)];
        }
        return array_slice($errors,0,8);
    }
}
