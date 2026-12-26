<?php
declare(strict_types=1);
namespace App\Ksan;

/** Шаблоны — обычный текст с placeholders, не произвольные регулярные выражения. */
final class CurrencyIntent
{
    public function __construct(private ExchangeRates $rates,private array $config){}
    private static function norm(string $s): string
    {return trim(preg_replace('/\s+/u',' ',Text::key(str_replace(['ё','Ё'],['е','Е'],$s)))??'');}
    public static function validateAliases(string $json): array
    {
        $v=json_decode($json,true,16,JSON_THROW_ON_ERROR);if(!is_array($v)||array_diff(array_keys($v),ExchangeRates::CURRENCIES)||array_diff(ExchangeRates::CURRENCIES,array_keys($v)))throw new \RuntimeException('RATES_ALIASES');
        foreach($v as $aliases){if(!is_array($aliases)||!array_is_list($aliases)||!$aliases||count($aliases)>60)throw new \RuntimeException('RATES_ALIASES');foreach($aliases as $x)if(!is_string($x)||strlen($x)>100||trim($x)===''||preg_match('/[\x00-\x1f]/',$x))throw new \RuntimeException('RATES_ALIAS');}
        $seen=[];foreach($v as $code=>$aliases)foreach(array_merge([$code],$aliases)as $alias){$key=self::norm($alias);if(isset($seen[$key])&&$seen[$key]!==$code)throw new \RuntimeException('RATES_AMBIGUOUS_ALIAS');$seen[$key]=$code;}return $v;
    }
    public static function validatePatterns(string $json): array
    {
        $v=json_decode($json,true,16,JSON_THROW_ON_ERROR);if(!is_array($v)||!array_is_list($v)||!$v||count($v)>100)throw new \RuntimeException('RATES_PATTERNS');
        foreach($v as $p){if(!is_string($p)||strlen($p)>300||substr_count($p,'{from}')!==1||substr_count($p,'{to}')>1||substr_count($p,'{amount}')>1||preg_match('/[{}]/',str_replace(['{from}','{to}','{amount}'],'',$p)))throw new \RuntimeException('RATES_PATTERN');}return $v;
    }
    public static function validateTemplate(string $value): string
    {if(strlen($value)>1600||!str_contains($value,'{value}')||!str_contains($value,'{to}')||preg_match('/[{}]/',str_replace(['{amount}','{from}','{value}','{to}','{source}','{updated}','{stale}'],'',$value))||preg_match('~https?://|<[^>]*>~i',$value))throw new \RuntimeException('RATES_TEMPLATE');return $value;}
    public function resolve(string $message,array $previous=[]): ?array
    {
        if(!($this->config['enabled']??true))return null;
        $q=self::norm($message);$q=preg_replace('/^(?:векса[ ,:]+)?(?:пожалуйста[ ,]+)?/u','',$q);$q=preg_replace('/(?:[ ,]+пожалуйста)?[?!., ]*$/u','',$q);
        $q=preg_replace('/\s+(?:сегодня|сейчас)$/u','',$q);
        if(in_array($q,['курс валют','курсы валют','покажи курсы валют','подскажи курсы валют'],true))return ['table'=>true,'from'=>'USD','to'=>$this->config['default_quote']??'RUB','amount'=>1.0];
        $aliases=self::validateAliases($this->config['aliases']);$map=[];foreach($aliases as $code=>$names)foreach(array_merge([$code],$names)as $name)$map[self::norm($name)]=$code;
        uksort($map,static fn($a,$b)=>strlen($b)<=>strlen($a));$currency='(?:'.implode('|',array_map(static fn($s)=>preg_quote($s,'~'),array_keys($map))).')';
        if(preg_match('~^(?:(?:покажи|подскажи|скажи) )?(?:все )?курсы?(?: валют)?(?: (?:в|к|относительно|по отношению к) (?<to>'.$currency.'))?$~u',$q,$m))
            return ['table'=>true,'from'=>'USD','to'=>isset($m['to'])?$map[$m['to']]:($this->config['default_quote']??'RUB'),'amount'=>1.0];
        if(!empty($previous['from'])&&preg_match('~^(?:а )?(?:в|к|по отношению к|относительно) (?<to>'.$currency.')$~u',$q,$m))return array_replace($previous,['to'=>$map[$m['to']]]);
        foreach(self::validatePatterns($this->config['patterns'])as $p){
            $p=self::norm($p);$regex=preg_quote($p,'~');
            $regex=str_replace(['\{from\}','\{to\}','\{amount\}'],['(?<from>'.$currency.')','(?<to>'.$currency.')','(?<amount>\d{1,12}(?:[.,]\d{1,8})?)'],$regex);
            if(!preg_match('~^'.$regex.'$~u',$q,$m))continue;
            $from=$map[$m['from']];$to=isset($m['to'])?$map[$m['to']]:($this->config['default_quote']??'RUB');
            // Шаблоны с фиксированной валютой не зависят от настройки базы.
            if(str_ends_with($p,'к рублю'))$to='RUB';if(str_ends_with($p,'к доллару'))$to='USD';
            if(!isset($m['to'])&&$from===$to&&!str_ends_with($p,'к рублю')&&!str_ends_with($p,'к доллару'))$to=$from==='USD'?'RUB':'USD';
            return ['from'=>$from,'to'=>$to,'amount'=>isset($m['amount'])?(float)str_replace(',','.',$m['amount']):1.0,'table'=>false];
        }
        return null;
    }
    public function result(array $intent): array
    {
        $lines=[];$rows=[];$attributions=[];$currencies=!empty($intent['table'])?ExchangeRates::CURRENCIES:[$intent['from']];
        foreach($currencies as $from){if(!empty($intent['table'])&&$from===$intent['to'])continue;
            $q=$this->rates->quote($from,$intent['to'],(float)$intent['amount']);
            if(!$q){$lines[]=$from.' → '.$intent['to'].': курс временно недоступен.';$rows[]=['from'=>$from,'to'=>$intent['to'],'amount'=>$intent['amount'],'missing'=>true];continue;}
            $template=self::validateTemplate($this->config['answer_template']);
            $values=['{amount}'=>rtrim(rtrim(number_format((float)$intent['amount'],8,',',' '),'0'),','),'{from}'=>$from,'{value}'=>ExchangeRates::format($q['value'],$intent['to']),'{to}'=>$intent['to'],'{source}'=>$q['source'],'{updated}'=>$q['updated'],'{stale}'=>$q['stale']?' Данные устарели; последнее доступное значение.':''];
            $text=strtr($template,$values);
            $rows[]=$q+['amount'=>$intent['amount'],'formatted_value'=>ExchangeRates::format($q['value'],$intent['to']),'missing'=>false];
            foreach($q['attributions'] as $a)$attributions[$a['url']]=$a;
            // Автор шаблона не может случайно скрыть происхождение и устаревание курса.
            if(!str_contains($template,'{source}'))$text.=' '.$q['source'].'.';
            if(!str_contains($template,'{updated}'))$text.=' '.$q['updated'];
            if($q['stale']&&!str_contains($template,'{stale}'))$text.=$values['{stale}'];$lines[]=$text;
        }
        return ['paragraphs'=>array_map(static fn($t)=>['text'=>$t,'sources'=>[]],$lines),'cards'=>[],'notices'=>[],'response_source'=>'currency','mode'=>'offline','cache'=>['hit'=>true,'scope'=>'rates','ai_calls'=>0],'currency'=>$intent,'currency_rows'=>$rows,'currency_layout'=>($this->config['answer_template']==='{amount} {from} ≈ {value} {to}. {source}. {updated}{stale}'),'rate_attributions'=>array_values($attributions)];
    }
}
