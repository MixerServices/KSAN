<?php
declare(strict_types=1);
namespace App\Ksan;

/** Индексы и агрегаты обновляются административно, а не тяжёлым пересчётом каждого веб-запроса. */
final class Indexer
{
    public function __construct(private Db $db) {}
    public function refresh(bool $all=false,int $limit=1000): array
    {
        return $this->db->transaction(function()use($all,$limit){
            if($all){
                foreach(['card'=>'seller_cards','offer'=>'offers','platform'=>'platforms','product_stats'=>'products','card_stats'=>'seller_cards']as $kind=>$table){
                    $this->db->run("INSERT OR IGNORE INTO dirty(kind,entity_id) SELECT ?,id FROM $table",[$kind]);
                }
                $this->db->run("DELETE FROM search_documents WHERE (kind='card' AND NOT EXISTS(SELECT 1 FROM seller_cards WHERE id=entity_id)) OR (kind='offer' AND NOT EXISTS(SELECT 1 FROM offers WHERE id=entity_id)) OR (kind='platform' AND NOT EXISTS(SELECT 1 FROM platforms WHERE id=entity_id))");
            }
            $work=$this->db->all('SELECT kind,entity_id FROM dirty ORDER BY kind,entity_id LIMIT '.($all?10000000:max(1,min(5000,$limit))));
            foreach($work as $x){
                $kind=$x['kind'];$id=(int)$x['entity_id'];
                if($kind==='card_stats')$this->stats('card',$id);
                elseif($kind==='product_stats')$this->stats('product',$id);
                else $this->document($kind,$id);
                $this->db->run('DELETE FROM dirty WHERE kind=? AND entity_id=?',[$kind,$id]);
            }
            $remaining=(int)$this->db->value('SELECT COUNT(*) FROM dirty');
            if($remaining===0)$this->db->run('UPDATE meta SET indexed_revision=revision WHERE id=1');
            return ['processed'=>count($work),'remaining'=>$remaining];
        });
    }
    /** Targeted refresh for an atomic inventory snapshot; caller supplies trusted numeric IDs. */
    public function refreshOffers(array $ids): void
    {
        foreach(array_unique(array_map('intval',$ids))as $id){
            if($id<1)continue;
            $this->document('offer',$id);
            $this->db->run("DELETE FROM dirty WHERE kind='offer' AND entity_id=?",[$id]);
        }
    }
    private function document(string $kind,int $id): void
    {
        $row=match($kind){
            'card'=>$this->db->one("SELECT c.name||' '||s.canonical_name AS title,c.description||' '||c.categories_text||' '||COALESCE(s.description_override,'') AS body FROM seller_cards c JOIN sellers s ON s.id=c.seller_id WHERE c.id=?",[$id]),
            'offer'=>$this->db->one('SELECT o.title,o.description||\' \'||p.name||\' \'||p.description||\' \'||p.category AS body FROM offers o JOIN products p ON p.id=o.product_id WHERE o.id=?',[$id]),
            'platform'=>$this->db->one('SELECT name AS title,description AS body FROM platforms WHERE id=?',[$id]),
            default=>null
        };
        if(!$row){$this->db->run('DELETE FROM search_documents WHERE kind=? AND entity_id=?',[$kind,$id]);return;}
        if($kind==='offer') {
            $tags=$this->db->all("SELECT c.name FROM categories c JOIN product_categories pc ON pc.category_id=c.id JOIN offers o ON o.product_id=pc.product_id WHERE o.id=?
                UNION SELECT c.name FROM categories c JOIN offer_categories oc ON oc.category_id=c.id WHERE oc.offer_id=?
                UNION SELECT c.name FROM categories c JOIN platform_categories pc ON pc.category_id=c.id AND pc.confirmed=1 JOIN offer_platform_categories oc ON oc.platform_category_id=pc.id WHERE oc.offer_id=?
                UNION SELECT pc.name FROM platform_categories pc JOIN offer_platform_categories oc ON oc.platform_category_id=pc.id WHERE oc.offer_id=?",[$id,$id,$id,$id]);
            $row['body'].=' '.implode(' ',array_column($tags,'name'));
            $stock=$this->db->one('SELECT COALESCE(i.note_override,i.note) AS note,i.fulfillment_label,i.quantity_text,pc.name AS city,pd.name AS district,u.symbol FROM inventory_positions i JOIN platform_cities pc ON pc.id=i.platform_city_id LEFT JOIN platform_districts pd ON pd.id=i.platform_district_id JOIN platform_packaging_units u ON u.id=i.platform_unit_id WHERE i.offer_id=?',[$id]);
            if($stock)$row['body'].=' '.implode(' ',array_map(fn($v)=>(string)$v,$stock));
        } elseif($kind==='card') {
            $tags=$this->db->all('SELECT c.name FROM categories c JOIN seller_card_categories sc ON sc.category_id=c.id WHERE sc.card_id=?',[$id]);
            $row['body'].=' '.implode(' ',array_column($tags,'name'));
        }

        $this->db->run('INSERT INTO search_documents(kind,entity_id,title,body) VALUES(?,?,?,?) ON CONFLICT(kind,entity_id) DO UPDATE SET title=excluded.title,body=excluded.body',[$kind,$id,Text::key($row['title']),Text::key($row['body'])]);
    }
    private function stats(string $kind,int $id): void
    {
        $this->db->run('DELETE FROM rating_stats WHERE kind=? AND entity_id=?',[$kind,$id]);
        if($kind==='card'){
            $from='seller_reviews r JOIN seller_cards c ON c.id=r.card_id';$where='r.card_id=?';$platform='c.platform_id';
        }else{$from='product_reviews r';$where='r.product_id=?';$platform='COALESCE(r.platform_id,0)';}
        // created_at отвечает за давность. Изменение updated_at не омолаживает старый отзыв.
        $sql="SELECT $platform AS platform_id,COUNT(r.rating) AS count,AVG(r.rating) AS mean,
            SUM(CASE WHEN r.created_at>=datetime('now','-90 days') AND r.created_at<=datetime('now') AND r.rating IS NOT NULL THEN 1 ELSE 0 END) AS recent_count,
            AVG(CASE WHEN r.created_at>=datetime('now','-90 days') AND r.created_at<=datetime('now') THEN r.rating END) AS recent_mean,
            SUM(CASE WHEN r.rating<=2 THEN 1 ELSE 0 END) AS negative_count,
            SUM(CASE WHEN r.rating IS NOT NULL THEN r.rating*(CASE WHEN r.created_at IS NULL THEN 0.25 WHEN r.created_at>datetime('now') THEN 0.0 WHEN r.created_at>=datetime('now','-90 days') THEN 1.0 WHEN r.created_at>=datetime('now','-365 days') THEN 0.6 ELSE 0.3 END) END)/
            NULLIF(SUM(CASE WHEN r.rating IS NOT NULL THEN CASE WHEN r.created_at IS NULL THEN 0.25 WHEN r.created_at>datetime('now') THEN 0.0 WHEN r.created_at>=datetime('now','-90 days') THEN 1.0 WHEN r.created_at>=datetime('now','-365 days') THEN 0.6 ELSE 0.3 END END),0) AS weighted_mean
            FROM $from WHERE $where AND r.status='published' GROUP BY $platform";
        foreach($this->db->all($sql,[$id])as $row){
            $this->db->insert('rating_stats',['kind'=>$kind,'entity_id'=>$id,'platform_id'=>(int)$row['platform_id'],'count'=>(int)$row['count'],'mean'=>$row['mean'],'recent_count'=>(int)$row['recent_count'],'recent_mean'=>$row['recent_mean'],'negative_count'=>(int)$row['negative_count'],'weighted_mean'=>$row['weighted_mean'],'updated_at'=>gmdate('Y-m-d H:i:s')]);
        }
    }
}
