<?php
declare(strict_types=1);
namespace App\Ksan;
/** Ограниченные словарные исправления: только существующие категории/города, не генерация сущностей. */
final class SearchLexicon
{
    public function __construct(private Db $db,private ?FileCache $cache=null){}
    public function extend(string $message,array $dictionary,string $revision): array
    {
        $key='source-lexicon-v37:'.$revision;$data=$this->cache?->get($key);
        if(!$data){
            $data=['cities'=>[],'categories'=>$this->db->all("SELECT DISTINCT c.name FROM platform_categories c JOIN platforms p ON p.id=c.platform_id WHERE p.status='published' LIMIT 20000")];
            try{$this->cache?->put($key,$data,3600);}catch(\Throwable){}
        }
        $s=Text::key($message);$tokens=Text::tokens($s);
        preg_match_all('/(?:^|\s)(?:в|во|из|с|со)\s+(?:город[ае]?\s+)?([\p{L}-]+)/u',$s,$m);
        foreach($m[1]??[]as $token){
            $stem=OfflinePlanner::stem($token);$exact=[];$near=[];
            foreach($data['cities']as $city){
                if(str_contains($city['alias'],' '))continue;
                $other=OfflinePlanner::stem(Text::key($city['alias']));
                if($stem===$other||$stem===Text::key($city['alias']))$exact[$city['id']]=$city;
                elseif(self::close($stem,$other))$near[$city['id']]=$city;
            }
            $matches=$exact?:$near;
            foreach($matches as $city){$city['query_alias']=$token;$dictionary['cities'][]=$city;}
        }
        $known=array_column($dictionary['terms'],'phrase');
        foreach($tokens as $token){
            if(in_array($token,$known,true))continue;
            $stem=OfflinePlanner::stem($token);$exact=[];$near=[];
            foreach($data['categories']as $category){
                $words=Text::tokens($category['name']);if(count($words)!==1)continue;
                $other=OfflinePlanner::stem($words[0]);
                if($stem===$other)$exact[$other]=true;elseif(self::close($stem,$other))$near[$other]=true;
            }
            $matches=$exact?:$near;
            if(count($matches)===1)$dictionary['terms'][]=['phrase'=>$token,'terms'=>array_key_first($matches)];
        }
        return $dictionary;
    }
    /** Один Unicode-символ вставки/замены/удаления; короткие слова не исправляем. */
    private static function close(string $a,string $b): bool
    {
        $a=preg_split('//u',$a,-1,PREG_SPLIT_NO_EMPTY);$b=preg_split('//u',$b,-1,PREG_SPLIT_NO_EMPTY);
        if(min(count($a),count($b))<5||abs(count($a)-count($b))>1)return false;
        $i=0;$j=0;$errors=0;
        while($i<count($a)&&$j<count($b)){
            if($a[$i]===$b[$j]){$i++;$j++;continue;}
            if(++$errors>1)return false;
            if(count($a)>=count($b))$i++;if(count($b)>=count($a))$j++;
        }
        return $errors+(count($a)-$i)+(count($b)-$j)<=1;
    }
}
