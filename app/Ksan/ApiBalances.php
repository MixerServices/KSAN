<?php
declare(strict_types=1);
namespace App\Ksan;

/** Read-only provider accounting. Cache never contains credentials or raw provider errors. */
final class ApiBalances
{
    public const TTL=1800;
    private \Closure $clock;
    public function __construct(private FileCache $cache,private array $ai,private array $captcha,private \Closure $fetchAi,private \Closure $fetchCaptcha,?\Closure $clock=null)
    {$this->clock=$clock??static fn():int=>time();}
    private function definitions():array
    {
        $out=['ai'=>['label'=>'ИИ · '.Text::cut((string)($this->ai['provider']??'не настроен'),60),'kind'=>'ai','config'=>$this->ai,
            'configured'=>trim((string)($this->ai['key']??''))!=='','supported'=>($this->ai['provider']??'')==='venice']];
        foreach($this->captcha['providers']??[]as $id=>$d){
            if(!preg_match('/^[a-z][a-z0-9_-]{0,47}$/D',(string)$id))continue;
            $out['captcha-'.$id]=['label'=>Text::cut((string)($d['label']??$id),100),'kind'=>'captcha','provider'=>$id,
                'config'=>[$d,$this->captcha['proxy']??'',$this->captcha['allow_direct']??false],
                'configured'=>trim((string)($d['key']??''))!=='','supported'=>true];
        }
        return $out;
    }
    private function key(string $id,array $d):string{return 'api-balances-v29:'.$id.':'.Text::hash($d['config']);}
    private function empty(string $id,array $d):array
    {
        $status=!$d['configured']?'not_configured':(!$d['supported']?'unsupported':'pending');
        return ['id'=>$id,'label'=>$d['label'],'status'=>$status,'values'=>[],'checked_at'=>null,'last_success'=>null,'next_check'=>0,'stale'=>false,'reason'=>''];
    }
    public function snapshot():array
    {
        $out=[];$now=($this->clock)();
        foreach($this->definitions()as $id=>$d){$v=$d['configured']&&$d['supported']?$this->cache->get($this->key($id,$d)):null;$v=$v??$this->empty($id,$d);
            $v['due']=$d['configured']&&$d['supported']&&(int)$v['next_check']<=$now;
            $v['stale']=!empty($v['values'])&&($v['status']!=='ok'||$v['due']);$out[]=$v;}
        return $out;
    }
    public function refresh(?string $only=null,bool $force=false):array
    {
        foreach($this->definitions()as $id=>$d){
            if(($only!==null&&$only!==$id)||!$d['configured']||!$d['supported'])continue;
            $key=$this->key($id,$d);$lock=$this->cache->lock('balances:'.$key);if(!$lock)continue;
            try{
                $old=$this->cache->get($key);$now=($this->clock)();if(!$force&&$old&&(int)$old['next_check']>$now)continue;
                $v=$this->empty($id,$d);
                try{
                    $values=$d['kind']==='ai'?($this->fetchAi)($this->ai):[['unit'=>($d['provider']==='rucaptcha'?'RUB':'account_units'),'amount'=>($this->fetchCaptcha)($d['provider'])]];
                    if(!is_array($values)||!$values||count($values)>12)throw new AiFailure('invalid_response');
                    foreach($values as $x)if(!is_array($x)||!is_string($x['unit']??null)||!preg_match('/^[A-Z_a-z0-9]{1,32}$/D',$x['unit'])||!is_numeric($x['amount']??null)||!is_finite((float)$x['amount']))throw new AiFailure('invalid_response');
                    $v['values']=array_map(static fn($x)=>['unit'=>$x['unit'],'amount'=>(float)$x['amount']],$values);$v['status']='ok';$v['last_success']=($this->clock)();
                }catch(\Throwable $e){
                    $v['status']='error';$v['values']=$old['values']??[];$v['last_success']=$old['last_success']??null;$v['stale']=!empty($v['values']);
                    $v['reason']=$e instanceof AiFailure?$e->reason:($e instanceof \App\Ksan\Captcha\CaptchaException?'captcha_error':'connection_or_response');
                    // A registered adapter must not be able to reflect a credential in its reason.
                    if(!in_array($v['reason'],['invalid_response','authentication','permission','quota','rate_limit','network','provider_unavailable','provider_configuration','proxy_configuration','captcha_error'],true))$v['reason']='connection_or_response';
                }
                $v['checked_at']=($this->clock)();$v['next_check']=$v['checked_at']+self::TTL;
                $this->cache->put($key,$v,7*86400);
            }finally{$this->cache->unlock($lock);}
        }
        return $this->snapshot();
    }
}
