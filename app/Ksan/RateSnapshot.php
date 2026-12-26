<?php
declare(strict_types=1);
namespace App\Ksan;

/** Shared state DB; only public numeric rates. No API keys or customer data. */
final class RateSnapshot
{
    private const KEY='public-exchange-rates-v32';
    public function __construct(private Db $db) {}
    public function read(): ?array
    {
        $row=$this->db->one('SELECT payload FROM exchange_rate_snapshots WHERE name=?',[self::KEY]);
        if(!$row||$row['payload']===null)return null;
        $value=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
        if(!is_array($value))throw new \RuntimeException('RATES_STORAGE_INVALID');
        return $value;
    }
    /** Lease avoids holding a SQLite transaction during HTTP. A crashed updater expires. */
    public function lock(): ?string
    {
        return $this->db->transaction(function(){
            $this->db->run('INSERT OR IGNORE INTO exchange_rate_snapshots(name) VALUES(?)',[self::KEY]);
            $token=bin2hex(random_bytes(16));$now=time();
            return $this->db->run('UPDATE exchange_rate_snapshots SET lock_owner=?,lock_until=? WHERE name=? AND (lock_owner IS NULL OR lock_until<?)',[$token,$now+300,self::KEY,$now])===1?$token:null;
        });
    }
    public function write(array $snapshot,string $token): void
    {
        $json=Text::json($snapshot);if(strlen($json)>524288)throw new \RuntimeException('RATES_STORAGE_SIZE');
        if($this->db->run('UPDATE exchange_rate_snapshots SET payload=?,updated_at=? WHERE name=? AND lock_owner=? AND lock_until>=?',[$json,time(),self::KEY,$token,time()])!==1)throw new \RuntimeException('RATES_STORAGE_LEASE_LOST');
    }
    public function unlock(string $token): void
    {$this->db->run('UPDATE exchange_rate_snapshots SET lock_owner=NULL,lock_until=NULL WHERE name=? AND lock_owner=?',[self::KEY,$token]);}
}
