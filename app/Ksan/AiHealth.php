<?php
declare(strict_types=1);
namespace App\Ksan;

/** Connection status is independent of whether an individual reply used cache/local rules. */
final class AiHealth
{
    public function __construct(private array $config,private State $state,private mixed $transport=null) {}
    public static function observe(Db $db,string $key,string $reason,int $status,array $config): void
    {
        $now=time();$online=$status>=200&&$status<300;
        $next=$now+($online?max(30,(int)($config['ai']['health_ttl']??120)):max(10,(int)($config['ai']['probe_interval']??15)));
        $db->run('INSERT INTO ai_health(key,reason,http_status,checked_at,last_success,next_probe_at) VALUES(?,?,?,?,?,?) ON CONFLICT(key) DO UPDATE SET reason=excluded.reason,http_status=excluded.http_status,checked_at=excluded.checked_at,last_success=CASE WHEN excluded.last_success>0 THEN excluded.last_success ELSE ai_health.last_success END,next_probe_at=excluded.next_probe_at',[$key,$reason,$status,$now,$online?$now:0,$next]);
    }
    public function snapshot(): array
    {
        $ai=new Ai($this->config,$this->state,'health');$key=$ai->identity();$reason=$ai->reason();
        $row=$this->state->db->one('SELECT * FROM ai_health WHERE key=?',[$key]);
        $circuit=$this->state->db->one('SELECT open_until FROM ai_circuits WHERE key=?',[$key]);
        $now=time();$ttl=max(30,(int)($this->config['ai']['health_ttl']??120));
        $state=$reason==='forced_offline'?'local':($reason!==null?'offline':(!$row?'unknown':(((int)$row['http_status']>=200&&(int)$row['http_status']<300)?((int)$row['checked_at']+$ttl>$now?'online':'unknown'):'offline')));
        $retry=max((int)($row['next_probe_at']??0),(int)($row['lock_until']??0),(int)($circuit['open_until']??0));
        $can=!empty($this->config['ai']['auto_probe'])&&!in_array($reason,['forced_offline','missing_key','missing_model','provider_configuration','proxy_configuration'],true);
        return ['state'=>$state,'label'=>match($state){'online'=>L::t('Онлайн'),'offline'=>L::t('Офлайн · поиск работает'),'local'=>L::t('Локальный режим'),default=>L::t('Связь ещё не проверена')},
            'checked_at'=>$row?(int)$row['checked_at']:null,'retry_in'=>max(0,$retry-$now),'can_probe'=>$can&&$retry<=$now&&$state!=='online',
            'probe_timeout'=>max(5,min(120,(int)($this->config['ai']['probe_timeout']??45))),
            'poll_seconds'=>max(10,min(300,(int)($this->config['ai']['probe_interval']??15)))];
    }
    /** Atomic global slot: a hundred tabs still run at most one probe per interval. */
    public function probe(bool $onlyRecovering=false): array
    {
        $status=$this->snapshot();if(!$status['can_probe']||($onlyRecovering&&$status['state']!=='offline'))return $status;
        $identity=(new Ai($this->config,$this->state,'health'))->identity();$timeout=max(5,min(120,(int)($this->config['ai']['probe_timeout']??45)));
        $now=time();$claimed=$this->state->db->transaction(function()use($identity,$now,$timeout){
            $this->state->db->run('INSERT OR IGNORE INTO ai_health(key) VALUES(?)',[$identity]);
            return $this->state->db->run('UPDATE ai_health SET lock_until=?,next_probe_at=? WHERE key=? AND lock_until<=? AND next_probe_at<=?',[$now+$timeout+15,$now+max(10,(int)($this->config['ai']['probe_interval']??15)),$identity,$now,$now])===1;
        });
        if(!$claimed)return $this->snapshot();
        // Keep the configured identity unchanged: a probe tests the very same model/key/proxy.
        $cfg=$this->config;$cfg['ai']['attempts']=1;
        $transport=$this->transport;
        if(!$transport)$transport=function(array $a,array $payload)use($timeout){
            return AiGateway::chat($a,$payload,$timeout);
        };
        try {(new Ai($cfg,$this->state,'system:health',$transport))->talk([['role'=>'user','content'=>'Reply with OK.']],1024,'health_probe');}
        catch(AiFailure){}finally{$this->state->db->run('UPDATE ai_health SET lock_until=0 WHERE key=?',[$identity]);}
        return $this->snapshot();
    }
}
