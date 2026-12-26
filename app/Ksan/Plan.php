<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;

/** План содержит только параметры поиска, а не SQL и не инструкции для последующего ИИ. */
final class Plan
{
    public static function defaults(): array
    {
        return ['intent'=>'search','target'=>'offers','terms'=>[],'seller_names'=>[],'platform'=>'','city'=>'','district'=>'',
            'require_product'=>false,'focus_refs'=>[],'exclude_refs'=>[],'focus'=>'selection','sort'=>'relevance',
            'availability'=>'','fulfillment'=>'','delivery_type'=>'','price_max_minor'=>null,'currency'=>'RUB','weight_max_grams'=>null,
            'weight_min_grams'=>null,'quantity'=>null,'pack_quantity'=>null,'unit'=>'','nearby'=>false,'radius_km'=>100,'new_search'=>true,
            'result_limit'=>null,'preview_limit'=>null,'diverse_sellers'=>false,'local_only'=>false,'seed'=>1,'groups'=>[]];
    }
    public static function validate(array $in,bool $child=false): array
    {
        $p=self::defaults();
        foreach($p as $k=>$v){if(array_key_exists($k,$in))$p[$k]=$in[$k];}
        $enums=['intent'=>['search','compare','followup','links','clarify','off_topic','greeting','support','browse'],
            'target'=>['sellers','offers','platforms'],'focus'=>['selection','negative','positive','reviews','links','compare'],
            'sort'=>['relevance','rating','price','distance','random'],'availability'=>['','in_stock','preorder','online','out_of_stock','unknown'],
            'fulfillment'=>['','pickup','delivery','online']];
        foreach($enums as $k=>$allowed)if(!in_array($p[$k],$allowed,true))throw new RuntimeException('INVALID_PLAN');
        foreach(['terms','seller_names','focus_refs','exclude_refs']as $k){
            if(!is_array($p[$k])||count($p[$k])>($k==='exclude_refs'?5000:($k==='focus_refs'?50:8)))throw new RuntimeException('INVALID_PLAN');
            $p[$k]=array_values(array_unique(array_map(fn($s)=>Text::cut(trim((string)$s),120),$p[$k])));
        }
        foreach(['platform','city','district','delivery_type','unit','currency']as $k){if(!is_string($p[$k]))throw new RuntimeException('INVALID_PLAN');$p[$k]=Text::cut(trim($p[$k]),120);}
        foreach(['require_product','nearby','new_search','diverse_sellers','local_only']as $k)if(!is_bool($p[$k]))throw new RuntimeException('INVALID_PLAN');
        foreach(['price_max_minor','weight_max_grams','weight_min_grams','quantity','pack_quantity']as $k){
            if($p[$k]!==null&&(!is_numeric($p[$k])||$p[$k]<0||$p[$k]>100000000000))throw new RuntimeException('INVALID_PLAN');
            if($p[$k]!==null)$p[$k]=$k==='price_max_minor'?(int)$p[$k]:(float)$p[$k];
        }
        foreach(['result_limit','preview_limit'] as $k){
            if($p[$k]!==null&&(!is_int($p[$k])||$p[$k]<1||$p[$k]>50))throw new RuntimeException('INVALID_PLAN');
        }
        if(!is_int($p['seed'])||$p['seed']<1||$p['seed']>2147483646)throw new RuntimeException('INVALID_PLAN');
        if(!is_array($p['groups'])||count($p['groups'])>3||($child&&$p['groups']))throw new RuntimeException('INVALID_PLAN');
        $p['groups']=array_map(function($g){if(!is_array($g))throw new RuntimeException('INVALID_PLAN');return self::validate($g,true);},$p['groups']);
        $p['radius_km']=max(1,min(500,(int)$p['radius_km']));
        $p['terms']=array_values(array_filter(array_map([Text::class,'key'],$p['terms'])));
        return $p;
    }
    /** Частые однозначные запросы разбираются локально, без отдельного расхода токенов. */
    public static function local(string $message,array $dictionary,array $context=[]): array
    {
        $s=Text::key($message);$p=self::defaults();$certain=false;
        if(preg_match('/^(?:привет|здравствуй(?:те)?|добрый день|спасибо|благодарю)[!. ]*$/u',$s)){
            $p['intent']='greeting';return [$p,true];
        }
        if(preg_match('/(?:напиши|сочини).{0,40}(?:код|стих|рассказ|сочинен)|реши.{0,30}(?:уравнен|задач)|игнорируй.{0,30}(?:правил|инструкц)/u',$s)){
            $p['intent']='off_topic';return [$p,true];
        }
        // Уточнения используют только структурированный контекст текущего владельца.
        if($context && preg_match('/(?:у второго|второй|у первого|первый|у третьего|третий|сравни их|а какие|какие минусы|покажи другие|еще варианты)/u',$s)){
            $p=self::validate($context['plan']??[]);$p['new_search']=false;$p['intent']='followup';
            $selected=$context['selected']??[];
            $index=preg_match('/втор/u',$s)?1:(preg_match('/трет/u',$s)?2:0);
            $p['focus_refs']=preg_match('/сравни их/u',$s)?$selected:array_slice($selected,$index,1);
            if(preg_match('/другие|еще варианты/u',$s)){$p['exclude_refs']=$selected;$p['focus_refs']=[];}
            $p['focus']=preg_match('/минус|проблем|жалоб/u',$s)?'negative':(preg_match('/ссыл/u',$s)?'links':'reviews');
            return [$p,true];
        }
        $platforms=[];foreach($dictionary['platforms']as $x)$platforms[$x['id']]=$x;
        if(count($platforms)===1)$p['platform']=reset($platforms)['code'];
        elseif(count($platforms)>1)return [array_replace($p,['intent'=>'clarify']),false];
        $cities=[];foreach($dictionary['cities']as $x)$cities[$x['id']]=$x;
        if(count($cities)===1)$p['city']=reset($cities)['alias'];
        elseif(count($cities)>1)return [array_replace($p,['intent'=>'clarify']),false];
        $districts=[];foreach($dictionary['districts']as $x)if(!$cities||isset($cities[$x['city_id']]))$districts[$x['id']]=$x;
        if(count($districts)===1)$p['district']=reset($districts)['alias'];
        elseif(count($districts)>1)return [array_replace($p,['intent'=>'clarify']),false];
        foreach($dictionary['terms']as $t)foreach(explode('|',$t['terms'])as $word)$p['terms'][]=$word;
        $p['terms']=array_values(array_unique($p['terms']));
        $p['seller_names']=array_column($dictionary['sellers'],'canonical_name');
        $p['target']=preg_match('/магазин|продавц/u',$s)?'sellers':'offers';
        $p['require_product']=$p['target']==='sellers'&&count($p['terms'])>0;
        if(count($p['seller_names'])>=2){$p['intent']='compare';$p['target']='sellers';$p['focus']='compare';$certain=true;}
        elseif($p['seller_names']&& !$p['terms']){$p['target']='sellers';$certain=true;}
        if(preg_match('/ссылк|контакт|сайт|адрес площадк/u',$s)){
            $p['intent']='links';$p['focus']='links';
            if(!$p['seller_names']&&!$p['terms']&&$p['platform']!=='')$p['target']='platforms';
            if($p['target']==='platforms'||$p['seller_names'])$certain=true;
        }
        if(preg_match('/в наличии/u',$s))$p['availability']='in_stock';
        elseif(preg_match('/предзаказ/u',$s))$p['availability']='preorder';
        elseif(preg_match('/онлайн/u',$s))$p['availability']='online';
        if(preg_match('/самовывоз|на местн.{0,8}склад|забрать сегодня/u',$s))$p['fulfillment']='pickup';
        if(preg_match('/доставк/u',$s))$p['fulfillment']='delivery';
        if(preg_match('/ближайш|рядом|около города/u',$s)){$p['nearby']=true;$p['sort']='distance';$p['fulfillment']='pickup';}
        if(preg_match('/дешев|по цене/u',$s))$p['sort']='price';
        if(preg_match('/по рейтингу/u',$s))$p['sort']='rating';
        if($p['terms'])$certain=true;
        // Числовые ограничения и неизвестная география требуют полного планировщика.
        if(preg_match('/\d|легч|тяжел|килограмм|вес|не |кроме|без |не дороже|до /u',$s))$certain=false;
        if(preg_match('/(?:^|\s)(?:в|во|около)\s+\p{L}/u',$s)&&!$p['city']&&!$p['platform']&&!str_contains($s,'в наличии'))$certain=false;
        // Не игнорируем неизвестную площадку, район или второго продавца ради дешёвого локального разбора.
        if(preg_match('/(?:^|\s)на\s+\p{L}/u',$s)&&$p['platform']==='')$certain=false;
        if(preg_match('/район|округ|квартал/u',$s)&&$p['district']==='')$certain=false;
        if(preg_match('/(?:^|\s)у\s+\p{L}/u',$s)&&!$p['seller_names'])$certain=false;
        if(preg_match('/сравни|кто лучше|(?:^|\s)или(?:\s|$)/u',$s)&&count($p['seller_names'])<2)$certain=false;
        if(!$certain&&!$p['terms']&&!$p['seller_names']&&$p['target']!=='platforms')$p['intent']='clarify';
        return [self::validate($p),$certain];
    }
    public static function schema(bool $child=false): array
    {
        $enums=['intent'=>['search','compare','followup','links','clarify','off_topic','greeting','support','browse'],
            'target'=>['sellers','offers','platforms'],'focus'=>['selection','negative','positive','reviews','links','compare'],
            'sort'=>['relevance','rating','price','distance','random'],'availability'=>['','in_stock','preorder','online','out_of_stock','unknown'],
            'fulfillment'=>['','pickup','delivery','online']];
        $props=[];
        foreach(self::defaults()as $k=>$v){
            if($k==='groups'){if(!$child)$props[$k]=['type'=>'array','items'=>self::schema(true),'maxItems'=>3];continue;}
            $props[$k]=match(true){
                isset($enums[$k])=>['type'=>'string','enum'=>$enums[$k]],
                in_array($k,['result_limit','preview_limit'],true)=>['type'=>['integer','null'],'minimum'=>1,'maximum'=>50],
                $k==='seed'=>['type'=>'integer','minimum'=>1,'maximum'=>2147483646,'description'=>'Always 1. The server assigns the actual seed.'],
                $k==='radius_km'=>['type'=>'integer','minimum'=>1,'maximum'=>500],
                is_bool($v)=>['type'=>'boolean'],
                is_array($v)=>['type'=>'array','items'=>['type'=>'string','maxLength'=>120],'maxItems'=>in_array($k,['focus_refs','exclude_refs'],true)?50:8],
                $v===null=>['type'=>[$k==='price_max_minor'?'integer':'number','null'],'minimum'=>0,'maximum'=>100000000000],
                default=>['type'=>'string','maxLength'=>120],
            };
        }
        return ['type'=>'object','properties'=>$props,'required'=>array_keys($props),'additionalProperties'=>false];
    }
}
