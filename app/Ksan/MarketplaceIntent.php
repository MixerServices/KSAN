<?php
declare(strict_types=1);
namespace App\Ksan;

/** A user-selected published marketplace. IDs are hints, not authorization or a client plan. */
final class MarketplaceIntent
{
    public static function question(string $name): string
    { return L::t('Покажи площадку «:name».',['name'=>$name]); }

    /** Narrow exact-name requests only; do not reinterpret products, comparisons or unknown filters. */
    public static function namedReference(Catalog $catalog,string $message): ?string
    {
        if(!preg_match('/^\s*(?:покажи(?:те)?\s+(?:площадку|маркетплейс)|show\s+(?:the\s+)?(?:marketplace|platform))\s+(.+?)\s*[.!?]?\s*$/iu',$message,$match))return null;
        $name=preg_replace('/^[«»“”"\']+|[«»“”"\']+$/u','',trim($match[1]));
        $key=Text::key($name??'');if($key==='')return null;
        $rows=$catalog->db->all("SELECT DISTINCT p.id FROM platforms p LEFT JOIN platform_aliases a ON a.platform_id=p.id WHERE p.status='published' AND (p.name=? COLLATE NOCASE OR p.code=? COLLATE NOCASE OR a.alias=?) LIMIT 2",[$name,$key,$key]);
        return count($rows)===1?'platform:'.$rows[0]['id']:null;
    }

    public static function resolve(Catalog $catalog,string $ref): array
    {
        if(!preg_match('/^platform:([1-9][0-9]{0,17})$/D',$ref,$match))throw new \InvalidArgumentException('MARKETPLACE_REF');
        $card=$catalog->platform((int)$match[1],true);
        $cards=$card?[$card]:[];
        $plan=$card?Plan::validate(array_replace(Plan::defaults(),['intent'=>'browse','target'=>'platforms','platform'=>$card['platform_code']])):null;
        return ['plan'=>$plan,'result'=>[
            'paragraphs'=>[['text'=>L::t($card?'Вот информация об этой площадке.':'Эта площадка сейчас недоступна.'),'sources'=>array_column($cards,'ref')]],
            'cards'=>$cards,'has_more'=>false,'sections'=>[],'notices'=>[],
            'mode'=>'offline','mode_reason'=>'local_service','response_source'=>'local','_marketplace_ref'=>$ref,
            'locale'=>L::locale(),'cache'=>['hit'=>false,'scope'=>'selection','ai_calls'=>0],
        ]];
    }
}
