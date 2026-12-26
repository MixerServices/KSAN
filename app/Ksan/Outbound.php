<?php
declare(strict_types=1);
namespace App\Ksan;

/** Случайные постоянные UID вместо внешних href. Целевой URL каждый раз строится из актуального каталога. */
final class Outbound
{
    private array $memo=[];
    public function __construct(private Db $state,private Catalog $catalog) {}
    public function uid(string $ref): string
    {
        if(!preg_match('/^[msocli]:[1-9][0-9]*(?::[1-9][0-9]*)?$/D',$ref))throw new \InvalidArgumentException('OUTBOUND_REF');
        if(isset($this->memo[$ref]))return $this->memo[$ref];
        $uid=$this->state->value('SELECT uid FROM outbound_routes WHERE ref=?',[$ref]);
        if(!$uid){
            $this->state->run('INSERT OR IGNORE INTO outbound_routes(uid,ref,created_at) VALUES(?,?,?)',[bin2hex(random_bytes(16)),$ref,time()]);
            $uid=$this->state->value('SELECT uid FROM outbound_routes WHERE ref=?',[$ref]);
        }
        return $this->memo[$ref]=(string)$uid;
    }
    public function resolve(string $uid): ?array
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$uid))return null;
        $ref=$this->state->value('SELECT ref FROM outbound_routes WHERE uid=?',[$uid]);
        if(!$ref)return null;
        $url=$this->catalog->redirect($ref);if(!$url)return null;
        [$kind,$id]=explode(':',$ref);$id=(int)$id;
        $db=$this->catalog->db;
        $entity=match($kind){
            'm'=>['platform',(int)$db->value('SELECT platform_id FROM platform_endpoints WHERE id=?',[$id])],
            's'=>['seller',(int)$db->value('SELECT seller_id FROM seller_cards WHERE id=?',[$id])],
            'c'=>['seller',(int)$db->value('SELECT seller_id FROM seller_contacts WHERE id=?',[$id])],
            'o','i'=>['product',(int)$db->value('SELECT product_id FROM offers WHERE id=?',[$id])],
            'l'=>['product',(int)$db->value('SELECT o.product_id FROM offer_links l JOIN offers o ON o.id=l.offer_id WHERE l.id=?',[$id])],
            default=>null,
        };
        return $entity&&$entity[1]>0?['url'=>Urls::tracked($url),'entity'=>$entity,'ref'=>$ref]:null;
    }
}
