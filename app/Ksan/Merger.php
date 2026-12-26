<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** Сходство текста — кандидат на связь, а не доказательство того, что продавцы юридически одинаковы. */
final class Merger
{
    public function __construct(private Db $db,private ?Ai $ai=null){}
    private function jaccard(array $a,array $b): float
    {
        $a=array_unique($a);$b=array_unique($b);$union=array_unique(array_merge($a,$b));return $union?count(array_intersect($a,$b))/count($union):0;
    }
    public function suggest(int $limit=100,bool $withAi=false,bool $apply=false,bool $applySimilar=false): array
    {
        $out=[];$seen=[];
        $cards=$this->db->all("SELECT * FROM seller_cards WHERE status='published' ORDER BY id LIMIT ".max(1,min(10000,$limit)));
        foreach($cards as $a){
            $q=Text::fts([implode(' ',array_slice(Text::tokens($a['name']),0,5))]);if($q==='')continue;
            $matches=$this->db->all("SELECT c.* FROM search_fts f JOIN search_documents d ON d.id=f.rowid AND d.kind='card' JOIN seller_cards c ON c.id=d.entity_id WHERE search_fts MATCH ? AND c.seller_id<>? AND c.platform_id<>? AND c.status='published' ORDER BY bm25(search_fts) LIMIT 8",[$q,$a['seller_id'],$a['platform_id']]);
            foreach($matches as $b){
                [$left,$right]=[$a,$b];if($left['id']>$right['id'])[$left,$right]=[$right,$left];$pair=$left['id'].':'.$right['id'];
                if(isset($seen[$pair]))continue;$seen[$pair]=true;
                $old=$this->db->one('SELECT * FROM merge_suggestions WHERE card_a=? AND card_b=?',[$left['id'],$right['id']]);
                if($old&&in_array($old['status'],['accepted','rejected'],true))continue;
                $name=$this->jaccard(Text::tokens($left['name']),Text::tokens($right['name']));
                $description=$this->jaccard(Text::tokens($left['description']),Text::tokens($right['description']));
                $identity=$left['identity_verified']&&$right['identity_verified']&&$left['identity_key']!==null&&$left['identity_key']!==''&&hash_equals($left['identity_key'],$right['identity_key']);
                $score=$identity?0.995:0.65*$name+0.35*$description;
                if(!$identity&&($name<0.55||$description<0.15))continue;
                $evidence=['name_similarity'=>round($name,4),'description_similarity'=>round($description,4),'verified_identity_match'=>(bool)$identity];$method='text';
                $fingerprint=Text::hash([$left['name'],$left['description'],$right['name'],$right['description'],$identity]);
                $oldEvidence=$old?json_decode($old['evidence_json'],true):[];
                if($withAi&&$this->ai?->enabled()){
                    if(($oldEvidence['fingerprint']??'')===$fingerprint&&!empty($oldEvidence['ai']))$ai=$oldEvidence['ai'];
                    else $ai=$this->ai->complete('merge',['a'=>['name'=>$left['name'],'description'=>Text::cut($left['description'],2500)],'b'=>['name'=>$right['name'],'description'=>Text::cut($right['description'],2500)],'verified_identity_match'=>(bool)$identity],['type'=>'object','properties'=>['same'=>['type'=>'boolean'],'confidence'=>['type'=>'number'],'reason'=>['type'=>'string']],'required'=>['same','confidence','reason'],'additionalProperties'=>false]);
                    if(!is_bool($ai['same']??null)||!is_numeric($ai['confidence']??null))throw new RuntimeException('INVALID_MERGE_ASSESSMENT');
                    $evidence['ai']=['same'=>$ai['same'],'confidence'=>max(0,min(1,(float)$ai['confidence'])),'reason'=>Text::cut((string)($ai['reason']??''),1000)];$method='ai_assisted';
                    if(!$identity)$score=min(0.94,($score+(float)$evidence['ai']['confidence'])/2);
                }
                $evidence['fingerprint']=$fingerprint;
                $this->db->run("INSERT INTO merge_suggestions(card_a,card_b,score,method,evidence_json,status,created_at) VALUES(?,?,?,?,?,'pending',?) ON CONFLICT(card_a,card_b) DO UPDATE SET score=excluded.score,method=excluded.method,evidence_json=excluded.evidence_json,updated_at=excluded.created_at",[$left['id'],$right['id'],$score,$method,Text::json($evidence),gmdate('Y-m-d H:i:s')]);
                // ИИ по одному сходству названий не получает права объединять репутацию разных продавцов.
                $applied=false;
                $locked=(bool)$this->db->value('SELECT 1 FROM sellers WHERE id IN (?,?) AND merge_locked=1 LIMIT 1',[$left['seller_id'],$right['seller_id']]);
                $inferred=$applySimilar&&!$identity&&$name>=0.65&&$description>=0.80
                    && count(array_unique(Text::tokens($left['description'])))>=12
                    && !empty($evidence['ai']['same'])&&($evidence['ai']['confidence']??0)>=0.97&&$score>=0.92;
                if(!$locked&&(($apply&&$identity&&(!isset($evidence['ai'])||$evidence['ai']['same']))||$inferred)){
                    $this->merge([(int)$right['id']],(int)$left['seller_id'],$inferred?'ai_inferred':'ai_confirmed');
                    $this->db->run("UPDATE merge_suggestions SET status='accepted' WHERE card_a=? AND card_b=?",[$left['id'],$right['id']]);$applied=true;
                }
                $out[]=['card_a'=>(int)$left['id'],'card_b'=>(int)$right['id'],'score'=>$score,'applied'=>$applied,'evidence'=>$evidence];
            }
        }
        return $out;
    }
    public function merge(array $cards,int $target,string $actor='manual'): int
    {
        $cards=array_values(array_unique(array_map('intval',$cards)));
        if(!$cards||!$this->db->value('SELECT 1 FROM sellers WHERE id=?',[$target]))throw new RuntimeException('MERGE_ARGUMENTS');
        return $this->db->transaction(function()use($cards,$target,$actor){
            $rows=$this->db->all('SELECT * FROM seller_cards WHERE id IN('.Db::marks($cards).')',$cards);
            if(count($rows)!==count($cards))throw new RuntimeException('MERGE_CARD_NOT_FOUND');
            $snapshot=['cards'=>$rows,'target'=>$this->db->one('SELECT * FROM sellers WHERE id=?',[$target]),'rules'=>$this->db->all('SELECT * FROM seller_platform_rules WHERE seller_id=?',[$target])];
            foreach($rows as $row){
                if((int)$row['seller_id']===$target)continue;
                $sourceRule=$this->db->one('SELECT * FROM seller_platform_rules WHERE seller_id=? AND platform_id=?',[$row['seller_id'],$row['platform_id']]);
                if($sourceRule&&!(int)$sourceRule['enabled'])$this->db->run('INSERT INTO seller_platform_rules(seller_id,platform_id,enabled) VALUES(?,?,0) ON CONFLICT(seller_id,platform_id) DO UPDATE SET enabled=0',[$target,$row['platform_id']]);
                $this->db->run('UPDATE seller_cards SET seller_id=?,updated_at=? WHERE id=?',[$target,gmdate('Y-m-d H:i:s'),$row['id']]);
                $this->db->run('UPDATE seller_contacts SET seller_id=? WHERE card_id=?',[$target,$row['id']]);
            }
            $isAuto=in_array($actor,['ai_confirmed','ai_inferred'],true);
            $this->db->run('UPDATE sellers SET merge_origin=?,merge_locked=?,updated_at=? WHERE id=?',[$isAuto?$actor:'manual',$isAuto?0:1,gmdate('Y-m-d H:i:s'),$target]);
            return $this->db->insert('merge_audit',['action'=>'merge','target_seller_id'=>$target,'snapshot_json'=>Text::json($snapshot),'actor'=>$actor,'created_at'=>gmdate('Y-m-d H:i:s')]);
        });
    }
    public function separate(int $card,string $name): int
    {
        if(!$this->db->value('SELECT 1 FROM seller_cards WHERE id=?',[$card]))throw new RuntimeException('CARD_NOT_FOUND');
        $seller=$this->db->insert('sellers',['canonical_name'=>$name,'status'=>'published','merge_origin'=>'manual','created_at'=>gmdate('Y-m-d H:i:s')]);
        $this->merge([$card],$seller,'manual_unmerge');return $seller;
    }
}
