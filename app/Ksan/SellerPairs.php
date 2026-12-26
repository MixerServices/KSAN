<?php
declare(strict_types=1);
namespace App\Ksan;
/** Presentation-only suggestions. Never changes sellers, storefronts, reviews or source IDs. */
final class SellerPairs
{
    public function __construct(private Db $db,private Catalog $catalog){}
    public function candidates(array $cards): array
    {
        $shops=[];
        foreach(array_slice($cards,0,10)as $card){
            if(($card['kind']??'')!=='seller'||!is_int($card['id']??null))continue;
            $id=$card['id'];$platforms=array_map('intval',array_column($this->db->all('SELECT DISTINCT platform_id FROM visible_cards WHERE seller_id=?',[$id]),'platform_id'));
            if(!$platforms)continue;$contacts=[];
            foreach($this->db->all("SELECT id,value FROM seller_contacts WHERE seller_id=? AND status='published' AND availability_status='available' LIMIT 200",[$id])as $contact){
                $url=$this->catalog->redirect('c:'.$contact['id']);if($url===null)continue;
                // Exact complete destination, NOT a shared host such as t.me or a shared mirror.
                $url=trim($url);if(strlen($url)<8)continue;
                $contacts[hash('sha256',$url)]=true;
            }
            $shops[]=['ref'=>$card['ref'],'platforms'=>$platforms,'contacts'=>$contacts];
        }
        $out=[];
        for($a=0;$a<count($shops);$a++)for($b=$a+1;$b<count($shops);$b++){
            $left=$shops[$a];$right=$shops[$b];
            if(array_intersect($left['platforms'],$right['platforms'])||!array_intersect_key($left['contacts'],$right['contacts']))continue;
            $out[]=['left'=>$left['ref'],'right'=>$right['ref'],'evidence'=>'Совпадает полный публичный контакт, указанный у обоих магазинов на разных площадках. Это признак связи, не доказательство общего владельца.'];
        }
        return array_slice($out,0,20);
    }
    public static function schema(): array
    {
        return ['type'=>'array','maxItems'=>3,'items'=>['type'=>'object','properties'=>['left'=>['type'=>'string'],'right'=>['type'=>'string'],'confidence'=>['type'=>'number','minimum'=>0,'maximum'=>1]],'required'=>['left','right','confidence'],'additionalProperties'=>false]];
    }
    public static function validate(mixed $suggestions,array $candidates,array $cards): array
    {
        if(!is_array($suggestions)||!array_is_list($suggestions)||count($suggestions)>3)return [];
        $visible=[];foreach($cards as $card)if(($card['kind']??'')==='seller')$visible[$card['ref']]=true;
        $allowed=[];foreach($candidates as $c){$refs=[$c['left'],$c['right']];sort($refs);$allowed[implode('|',$refs)]=true;}
        $out=[];$used=[];
        foreach($suggestions as $pair){
            if(!is_array($pair)||array_diff(array_keys($pair),['left','right','confidence']))continue;
            $a=$pair['left']??null;$b=$pair['right']??null;$score=$pair['confidence']??null;
            if(!is_string($a)||!is_string($b)||$a===$b||!isset($visible[$a],$visible[$b])||isset($used[$a])||isset($used[$b])||(!is_int($score)&&!is_float($score))||!is_finite((float)$score)||$score<=0.99||$score>1)continue;
            $refs=[$a,$b];sort($refs);if(!isset($allowed[implode('|',$refs)]))continue;
            $out[]=['left'=>$a,'right'=>$b,'confidence'=>(float)$score];$used[$a]=$used[$b]=true;
        }
        return $out;
    }
    /** Defensive template map: only existing seller cards, one pair per card. */
    public static function presentation(array $result): array
    {
        $cards=[];foreach($result['cards']??[]as $card)if(($card['kind']??'')==='seller')$cards[$card['ref']]=$card;
        $map=[];$used=[];
        foreach($result['shop_pairs']??[]as $pair){$a=$pair['left']??'';$b=$pair['right']??'';if(!is_string($a)||!is_string($b)||$a===$b||!isset($cards[$a],$cards[$b])||isset($used[$a])||isset($used[$b])||!is_numeric($pair['confidence']??null)||$pair['confidence']<=0.99||$pair['confidence']>1)continue;$map[$a]=[$cards[$a],$cards[$b]];$map[$b]=false;$used[$a]=$used[$b]=true;}
        return $map;
    }
}
