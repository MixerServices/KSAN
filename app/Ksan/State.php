<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** История, идемпотентность и квоты привязаны к владельцу, никогда к IP. */
final class State
{
    public function __construct(public readonly Db $db,private ?FileCache $cache=null){}
    public function thread(string $owner,?string $id=null): array
    {
        if($id){$r=$this->db->one('SELECT * FROM threads WHERE id=? AND owner=?',[$id,$owner]);if(!$r)throw new RuntimeException('THREAD_NOT_FOUND');return $r;}
        return $this->db->one('SELECT * FROM threads WHERE owner=? ORDER BY updated_at DESC,id DESC LIMIT 1',[$owner])??$this->newThread($owner);
    }
    /** An obsolete browser selection must not make / permanently unavailable. */
    public function pageThread(string $owner,?string $id=null): array
    {
        if($id!==null&&preg_match('/^[a-f0-9]{32}$/D',$id)){
            $row=$this->db->one('SELECT * FROM threads WHERE id=? AND owner=?',[$id,$owner]);
            if($row)return $row;
        }
        return $this->thread($owner);
    }
    public function newThread(string $owner): array
    {
        $r=['id'=>bin2hex(random_bytes(16)),'owner'=>$owner,'created_at'=>time(),'updated_at'=>time()];$this->db->insert('threads',$r);return $r;
    }
    /** Called under the same per-owner lock as Search::run. Other visitors and sent tickets stay intact. */
    public function resetHistory(string $owner): array
    {
        return $this->db->transaction(function()use($owner){
            $this->db->run('DELETE FROM support_drafts WHERE owner=?',[$owner]);
            $this->db->run('DELETE FROM threads WHERE owner=?',[$owner]);
            return $this->newThread($owner);
        });
    }
    public function context(string $owner,string $thread): array
    {
        $this->thread($owner,$thread);
        $row=$this->db->one("SELECT id,context_json FROM turns WHERE owner=? AND thread_id=? AND state='done' ORDER BY id DESC LIMIT 1",[$owner,$thread]);
        if(!$row)return [];
        $key='history-context:'.Text::hash([$owner,$thread,$row['id']]);
        if($cached=$this->cache?->get($key))return $cached;
        $ctx=json_decode($row['context_json']?:'[]',true,64,JSON_THROW_ON_ERROR);
        try{$this->cache?->put($key,$ctx,21600);}catch(\Throwable){} // История в SQLite остаётся источником истины.
        return $ctx;
    }
    /** Не более четырёх предыдущих завершённых ходов; пользователь не может подменить историю с клиента. */
    public function conversation(string $owner,string $thread,int $limit=4): array
    {
        $this->thread($owner,$thread);$limit=max(1,min(6,$limit));
        $rows=$this->db->all("SELECT message,result_json FROM turns WHERE owner=? AND thread_id=? AND state='done' ORDER BY id DESC LIMIT ".$limit,[$owner,$thread]);
        $out=[];
        foreach(array_reverse($rows)as $r){
            $result=PublicText::result(json_decode($r['result_json']??'{}',true)?:[]);
            $out[]=['user'=>Text::cut($r['message'],400),'assistant'=>Text::cut(implode(' ',array_column($result['paragraphs']??[],'text')),700)];
        }
        return $out;
    }
    public function savedResult(string $owner,int $turn): ?array
    {
        $row=$this->db->one("SELECT result_json FROM turns WHERE owner=? AND id=? AND state='done'",[$owner,$turn]);
        return $row?json_decode($row['result_json'],true,64,JSON_THROW_ON_ERROR):null;
    }
    public function existing(string $owner,string $id): ?array{return $this->db->one('SELECT * FROM turns WHERE owner=? AND request_id=?',[$owner,$id]);}
    public function start(string $owner,string $thread,string $request,string $message): int
    {
        $this->thread($owner,$thread);
        return $this->db->insert('turns',['owner'=>$owner,'thread_id'=>$thread,'request_id'=>$request,'message'=>$message,'state'=>'pending','created_at'=>time(),'updated_at'=>time()]);
    }
    public function finish(int $turn,array $result,array $context,bool $ok=true): array
    {
        return $this->db->transaction(function()use($turn,$result,$context,$ok){
            if($ok)$result=VexaSignature::attach($this->db,$turn,$result);
            $this->db->run('UPDATE turns SET state=?,result_json=?,context_json=?,updated_at=? WHERE id=?',[$ok?'done':'failed',Text::json($result),Text::json($context),time(),$turn]);
            $this->db->run('UPDATE threads SET updated_at=? WHERE id=(SELECT thread_id FROM turns WHERE id=?)',[time(),$turn]);
            return $result;
        });
    }
    public function history(string $owner,string $thread,?int $before=null,int $limit=10): array
    {
        $this->thread($owner,$thread);$where=$before?' AND id<?':'';$b=[$owner,$thread];if($before)$b[]=$before;
        $limit=max(1,min(20,$limit));$r=$this->db->all('SELECT * FROM turns WHERE owner=? AND thread_id=?'.$where.' ORDER BY id DESC LIMIT '.($limit+1),$b);
        $more=count($r)>$limit;$r=array_slice($r,0,$limit);$cursor=$r?(int)end($r)['id']:null;
        return ['turns'=>array_reverse($r),'before'=>$more?$cursor:null];
    }
    /** При отказе любой квоты остальные счётчики не расходуются. Ноль отключает именно эту квоту. */
    public function charge(array $limits): void
    {
        $this->db->transaction(function()use($limits){
            $rows=[];
            foreach($limits as [$key,$max,$seconds]){
                if($max<=0)continue;$start=intdiv(time(),$seconds)*$seconds;
                $r=$this->db->one('SELECT * FROM quotas WHERE key=?',[$key]);
                if($r&&(int)$r['window_start']===$start&&(int)$r['count']>=$max)throw new RuntimeException('RATE_LIMIT:'.($seconds-(time()-$start)));
                $rows[]=[$key,$start];
            }
            foreach($rows as [$key,$start])$this->db->run('INSERT INTO quotas(key,window_start,count) VALUES(?,?,1) ON CONFLICT(key) DO UPDATE SET count=CASE WHEN quotas.window_start=excluded.window_start THEN quotas.count+1 ELSE 1 END,window_start=excluded.window_start',[$key,$start]);
        });
    }
    public function lease(int $max,int $ttl=180): string
    {
        return $this->db->transaction(function()use($max,$ttl){
            $this->db->run('DELETE FROM leases WHERE expires_at<=?',[time()]);
            if($max>0&&(int)$this->db->value('SELECT COUNT(*) FROM leases')>=$max)throw new RuntimeException('SEARCH_CAPACITY');
            $token=bin2hex(random_bytes(16));$this->db->run('INSERT INTO leases(token,expires_at) VALUES(?,?)',[$token,time()+max(30,min(1200,$ttl))]);return $token;
        });
    }
    public function release(string $token): void{$this->db->run('DELETE FROM leases WHERE token=?',[$token]);}
    public function prune(int $days): int
    {
        $n=$this->db->run('DELETE FROM threads WHERE updated_at<?',[time()-max(1,$days)*86400]);
        $this->db->run('DELETE FROM leases WHERE expires_at<=?',[time()]);
        $this->db->run('DELETE FROM quotas WHERE window_start<?',[time()-172800]);
        $this->db->run('DELETE FROM support_drafts WHERE updated_at<?',[time()-86400]);
        $this->db->run('DELETE FROM reconciliation_previews WHERE expires_at<?',[time()-86400]);return $n;
    }
}
