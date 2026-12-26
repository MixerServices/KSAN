<?php
declare(strict_types=1);
namespace App\Ksan;

/** Public third-party providers only. Reading a quote never performs HTTP. */
final class ExchangeRates
{
    // Deliberately do not reuse the v29 CBR snapshot, even when the first refresh fails.
    public const KEY='exchange-rates-v30';
    public const CURRENCIES=['USD','RUB','BYN','EUR','UAH','KZT','BTC','USDT'];
    public const URLS=[
        'coinbase'=>'https://api.coinbase.com/v2/exchange-rates?currency=USD',
        'fiat_fallback'=>'https://open.er-api.com/v6/latest/USD',
        'crypto_fallback'=>'https://api.kraken.com/0/public/Ticker?pair=XBTUSD,USDTUSD',
    ];
    private \Closure $clock;
    public function __construct(private FileCache $cache,private array $config=[],private ?\Closure $fetch=null,?\Closure $clock=null,private ?RateSnapshot $store=null)
    {$this->clock=$clock??static fn():int=>time();}
    public function snapshot(): array {return ($this->store?->read()??$this->cache->get(self::KEY))??['groups'=>[],'checked_at'=>null];}
    public function storage(): string {return $this->store?'state_database':'file_cache';}

    public function refresh(bool $force=false): array
    {
        if(!($this->config['enabled']??true))return $this->snapshot()+['disabled'=>true];
        $lock=$this->store?$this->store->lock():$this->cache->lock(self::KEY);if(!$lock)return $this->snapshot()+['busy'=>true];
        try{
            $s=$this->snapshot();$now=($this->clock)();
            if(!$force&&$now-(int)($s['checked_at']??0)<590)return $s;
            $primary=null;
            try{$primary=$this->body(self::URLS['coinbase']);}catch(\Throwable){}
            foreach(['fiat','crypto'] as $kind){
                $old=$s['groups'][$kind]??[];
                try{
                    try{
                        if($primary===null)throw new \RuntimeException('RATES_PRIMARY_UNAVAILABLE');
                        $g=self::parseCoinbase($primary,$kind)+['received_at'=>$now,'fallback'=>false];
                    }catch(\Throwable){
                        $g=$kind==='fiat'?$this->fallbackFiat($s,$now):self::parseKraken($this->body(self::URLS['crypto_fallback']))+['received_at'=>$now];
                        $g['fallback']=true;
                    }
                    self::validateTime($g,$now);
                    $s['groups'][$kind]=$g+['checked_at'=>$now,'error'=>false];
                }catch(\Throwable){
                    $s['groups'][$kind]=array_replace($old,['checked_at'=>$now,'error'=>true]);
                }
            }
            $s['checked_at']=$now;
            if($this->store)$this->store->write($s,$lock);else $this->cache->put(self::KEY,$s,30*86400);
            // Do not report success for an in-memory result which readers cannot retrieve.
            $saved=$this->snapshot();if($saved!=$s)throw new \RuntimeException('RATES_STORAGE_READBACK');return $saved;
        }finally{if($this->store)$this->store->unlock($lock);else $this->cache->unlock($lock);}
    }

    private function fallbackFiat(array &$snapshot,int $now): array
    {
        $cached=$snapshot['fallback_fiat']??[];
        // Daily source: respect its next publication time, even with --force.
        if(!empty($cached['rates'])&&$now<(int)($cached['next_update_at']??0))return $cached;
        if($now-(int)($snapshot['fallback_fiat_attempt']??0)<3600)throw new \RuntimeException('RATES_FALLBACK_THROTTLED');
        $snapshot['fallback_fiat_attempt']=$now;
        $group=self::parseExchangeRateApi($this->body(self::URLS['fiat_fallback']))+['received_at'=>$now];
        self::validateTime($group,$now);
        $snapshot['fallback_fiat']=$group;
        return $group;
    }

    private function body(string $url): string
    {
        $body=$this->fetch?($this->fetch)($url):$this->http($url);
        if(!is_string($body)||strlen($body)>1048576)throw new \RuntimeException('RATES_RESPONSE');
        return $body;
    }
    private function http(string $url): string
    {
        $options=['allow_redirects'=>false,'verify'=>true];
        if(($this->config['proxy']??'')!=='')$options['proxy']=$this->config['proxy'];
        $r=\Illuminate\Support\Facades\Http::withOptions($options)->connectTimeout(5)->timeout(max(5,min(60,(int)($this->config['timeout']??15))))
            ->withHeaders(['Accept'=>'application/json','User-Agent'=>'KSAN-Rates/30'])->get($url);
        if(!$r->successful())throw new \RuntimeException('RATES_HTTP');return $r->body();
    }
    private static function json(string $body): array
    {
        if(strlen($body)>1048576)throw new \RuntimeException('RATES_RESPONSE');
        try{$v=json_decode($body,true,32,JSON_THROW_ON_ERROR);}catch(\JsonException $e){throw new \RuntimeException('RATES_JSON',0,$e);}
        if(!is_array($v))throw new \RuntimeException('RATES_RESPONSE');return $v;
    }
    private static function number(mixed $v): float
    {
        if(!is_numeric($v)||!is_finite((float)$v)||(float)$v<=0||(float)$v>1e15)throw new \RuntimeException('RATES_NUMBER');return (float)$v;
    }
    private static function subset(array $rates,array $codes): array
    {
        if(isset($rates['USD'])&&abs(self::number($rates['USD'])-1.0)>1e-8)throw new \RuntimeException('RATES_BASE');
        $out=['USD'=>1.0];foreach($codes as $code)$out[$code]=self::number($rates[$code]??null);return $out;
    }
    public static function parseCoinbase(string $json,string $kind='crypto'): array
    {
        $v=self::json($json);
        if(($v['data']['currency']??null)!=='USD'||!is_array($v['data']['rates']??null))throw new \RuntimeException('RATES_BASE');
        if(!in_array($kind,['fiat','crypto'],true))throw new \RuntimeException('RATES_GROUP');
        $codes=$kind==='fiat'?['RUB','BYN','EUR','UAH','KZT']:['BTC','USDT'];
        return ['rates'=>self::subset($v['data']['rates'],$codes),'source'=>'Coinbase','provider'=>'coinbase','frequency'=>'spot'];
    }
    public static function parseExchangeRateApi(string $json): array
    {
        $v=self::json($json);
        if(($v['result']??null)!=='success'||($v['base_code']??null)!=='USD'||!is_array($v['rates']??null))throw new \RuntimeException('RATES_BASE');
        $at=filter_var($v['time_last_update_unix']??null,FILTER_VALIDATE_INT);
        $next=filter_var($v['time_next_update_unix']??null,FILTER_VALIDATE_INT);
        if($at===false||$next===false||$at<1||$next<=$at||$next-$at>3*86400)throw new \RuntimeException('RATES_DATE');
        return ['rates'=>self::subset($v['rates'],['RUB','BYN','EUR','UAH','KZT']),'source'=>'ExchangeRate-API','provider'=>'exchange_rate_api','frequency'=>'daily','source_at'=>$at,'next_update_at'=>$next];
    }
    public static function parseKraken(string $json): array
    {
        $v=self::json($json);
        if(($v['error']??null)!==[]||!is_array($v['result']??null))throw new \RuntimeException('RATES_KRAKEN');
        $pairs=$v['result'];$btc=$pairs['XXBTZUSD']??$pairs['XBTUSD']??$pairs['BTC/USD']??[];
        $usdt=$pairs['USDTZUSD']??$pairs['USDTUSD']??$pairs['USDT/USD']??[];
        // Kraken gives USD per asset. Store all providers as units per one USD.
        return ['rates'=>['USD'=>1.0,'BTC'=>1/self::number($btc['c'][0]??null),'USDT'=>1/self::number($usdt['c'][0]??null)],'source'=>'Kraken','provider'=>'kraken','frequency'=>'spot'];
    }
    private static function validateTime(array $group,int $now): void
    {
        if(isset($group['source_at'])&&((int)$group['source_at']>$now+300||$now-(int)$group['source_at']>7*86400))throw new \RuntimeException('RATES_DATE');
    }
    public static function attribution(array $providers): array
    {
        // The URL is never taken from a remote payload or editable text.
        return in_array('exchange_rate_api',$providers,true)?[['label'=>'Rates By Exchange Rate API','url'=>'https://www.exchangerate-api.com']]:[];
    }
    public function quote(string $from,string $to,float $amount=1): ?array
    {
        if(!in_array($from,self::CURRENCIES,true)||!in_array($to,self::CURRENCIES,true)||!is_finite($amount)||$amount<0||$amount>1e12)return null;
        if($from===$to)return ['value'=>$amount,'source'=>'Расчёт','updated'=>'','stale'=>false,'from'=>$from,'to'=>$to,'attributions'=>[]];
        $s=$this->snapshot();$rates=['USD'=>1.0];$sources=[];$dates=[];$providers=[];$stale=false;$now=($this->clock)();
        foreach(array_unique([$from,$to])as $code){
            if($code==='USD')continue;$kind=in_array($code,['BTC','USDT'],true)?'crypto':'fiat';$g=$s['groups'][$kind]??[];
            $received=(int)($g['received_at']??0);$at=(int)($g['source_at']??$received);
            if(!isset($g['rates'][$code])||$received<1||$now-$at>7*86400||$at>$now+300)return null;
            try{$rates[$code]=self::number($g['rates'][$code]);}catch(\Throwable){return null;}
            $sources[$kind]=(string)$g['source'];$providers[$kind]=(string)($g['provider']??'');
            $daily=($g['frequency']??'spot')==='daily';
            $dates[$kind]=($daily?'Дневная котировка: ':'Получено: ').gmdate('d.m.Y H:i',$at).' UTC';
            $stale=$stale||!empty($g['error'])||($daily?($now>$g['next_update_at']+3600||$now-$at>2*86400):$now-$received>1800);
        }
        $value=$amount*$rates[$to]/$rates[$from];if(!is_finite($value))return null;
        return ['value'=>$value,'from'=>$from,'to'=>$to,'source'=>implode(' + ',array_unique($sources)),
            'updated'=>implode('; ',array_unique($dates)).'.','stale'=>$stale,'attributions'=>self::attribution($providers)];
    }
    public static function format(float $number,string $currency='USD'): string
    {return number_format($number,$currency==='BTC'?8:2,',',' ');}
}
