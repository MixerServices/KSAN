<?php
declare(strict_types=1);
namespace App\Ksan\Admin;
use App\Ksan\{Db,FileCache,Text};
/** Aggregates only, cached for 60 seconds. No provider calls while rendering HTML. */
final class Dashboard
{
    public function __construct(private Db $catalog,private Db $state,private FileCache $cache){}
    public function snapshot(array $actor):array
    {
        if(empty($actor['is_root']))return [];
        $key='admin-dashboard-v26';if($hit=$this->cache->get($key))return $hit;
        $rows=[];
        foreach(['platforms'=>'Площадки','sellers'=>'Продавцы','seller_cards'=>'Витрины','offers'=>'Предложения']as $table=>$label){
            $v=$this->catalog->one("SELECT COUNT(*) total, SUM(status='published') published,SUM(status='pending') pending FROM $table");
            $rows[]=['label'=>$label,'total'=>(int)$v['total'],'published'=>(int)$v['published'],'pending'=>(int)$v['pending'],'table'=>$table];
        }
        $media=$this->catalog->one('SELECT COUNT(*) total,SUM(enabled=1 AND deleted_at IS NULL) active,SUM(enabled=0 AND deleted_at IS NULL) disabled,SUM(deleted_at IS NOT NULL) deleted,COALESCE(SUM(CASE WHEN deleted_at IS NULL THEN bytes ELSE 0 END),0) bytes FROM media_assets');
        $usage=$this->state->one('SELECT COALESCE(SUM(unique_views),0) views,COALESCE(SUM(unique_clicks),0) clicks FROM analytics_totals');
        $since=time()-86400;
        $messages=(int)$this->state->value('SELECT COUNT(*) FROM turns WHERE created_at>=?',[$since]);
        $support=(int)$this->state->value("SELECT COUNT(*) FROM support_tickets WHERE status IN ('new','in_progress')");
        $ai=$this->state->all('SELECT reason,COUNT(*) count FROM ai_events WHERE created_at>=? GROUP BY reason',[$since]);
        $v=['catalog'=>$rows,'media'=>$media,'usage'=>$usage,'messages_24h'=>$messages,'support_open'=>$support,'ai_24h'=>$ai,'updated_at'=>time()];
        $this->cache->put($key,$v,60);return $v;
    }
}
