<?php
declare(strict_types=1);
namespace App\Ksan;

/** Ограниченный бонус релевантным результатам. Не влияет на факты, отзывы и обязательные фильтры. */
final class Promotions
{
    private array $rules=[];
    public function __construct(private Db $db) {}
    public function prepare(string $message,?string $userId=null): void
    {
        $now=gmdate('Y-m-d H:i:s');$text=Text::key($message);$this->rules=[];
        $rows=$this->db->all("SELECT * FROM promotion_rules WHERE enabled=1 AND (starts_at IS NULL OR starts_at<=?) AND (ends_at IS NULL OR ends_at>?) AND (audience='all' OR audience=? OR (audience='user' AND audience_user_id=?)) ORDER BY id",[$now,$now,$userId===null?'guest':'authenticated',$userId]);
        foreach($rows as $row){
            $terms=array_filter(array_map([Text::class,'key'],explode('|',$row['query_terms'])));
            if($terms&&!array_filter($terms,fn($t)=>str_contains($text,$t)))continue;
            $this->rules[]=$row;
        }
    }
    public function fingerprint(): string { return Text::hash($this->rules); }
    public function applicable(array $card): array
    {
        $out=[];
        foreach($this->rules as $r){
            if($r['platform_id']!==null&&(int)$r['platform_id']!==(int)($card['platform_id']??0))continue;
            $target=match($r['target_type']){
                'platform'=>($card['kind']??'')==='platform'? (int)($card['id']??0):(int)($card['platform_id']??0),
                'seller'=>($card['kind']??'')==='seller'?(int)$card['id']:(int)($card['seller_id']??0),
                'product'=>(int)($card['product_id']??0),
                'offer'=>($card['kind']??'')==='offer'?(int)$card['id']:0,
                default=>0,
            };
            // Поля card_id/product_id заполняет сервер, а не модель.
            if($target!==(int)$r['target_id'])continue;
            if($r['category']!==''&&!str_contains(Text::key((string)($card['category']??$card['categories_text']??'')),Text::key($r['category'])))continue;
            $out[]=$r;
        }
        return $out;
    }
    public function bonus(array $card): float
    {
        $rules=$this->applicable($card);
        return $rules?min(0.15,max(array_map(fn($r)=>(int)$r['weight'],$rules))/100*0.15):0.0;
    }
    public function paid(array $card): bool
    {
        $kind=$card['kind']??'';
        return (bool)array_filter($this->applicable($card),static fn($r)=>(bool)$r['sponsored']
            &&($r['target_type']===$kind||($kind==='offer'&&$r['target_type']==='product')));
    }
}
