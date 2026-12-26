<?php
declare(strict_types=1);
namespace App\Ksan;

/**
 * Автономный разбор: справочники, словарь синонимов, префиксы слов и явные числовые условия.
 * Это не замена языковой модели. Неизвестные ограничения не снимаются ради непустой выдачи.
 */
final class OfflinePlanner
{
    private const STOP=['векса','vexa','ksan','ксан','найди','найти','найдите','ищу','искать','поиск','мне','нам','нужен','нужна','нужно','нужны','хочу','купить','покажи','покажите','пожалуйста','товар','товары','товаров','предложение','предложения','варианты','вариант','какие','какой','какая','есть','где','можно','лучше','лучший','хороший','хорошие','отзывы','отзывами','отзывам','рейтинг','рейтингу','цене','цена','дешевле','дешевые','недорогой','подешевле','с','со','и','или','в','во','на','из','для','по','от','около','рядом','ближайший','ближайшие','ближайш','город','города','городе','район','районе','района','магазин','магазины','магазинов','магазине','продавец','продавца','продавцы','продавцов','площадка','площадке','площадки','маркетплейс','маркетплейсе','сайт','сайты','ссылка','ссылки','ссылок','актуальные','актуальную','контакты','адрес','такой','такую','такое','а','только','все','еще','это','этот','эти','их','у','как','чем','разница','покупки','доставка','доставкой','самовывоз','онлайн','предзаказ','наличие','наличии','вес','весом','упаковка','упаковки','штук','шт','руб','рублей','рубля','кг','г','грамм','граммов','килограмм','килограмма','каталог','каталога','доступные','выведи','вывести','выведите','котором','которых','который','выбор','несколько','любой','любые','дополнительно'];

    /** Возвращает полный план и признак достаточно однозначного разбора для экономии API. */
    public static function plan(string $message,array $dictionary,array $context=[]): array
    {
        $message=self::grammar($message,[...array_column($dictionary['sellers']??[],'name'),...array_column($dictionary['sellers']??[],'canonical_name')]);
        [$p,$certain]=Plan::local($message,$dictionary,$context);
        $s=Text::key($message);
        if(in_array($p['intent'],['greeting','off_topic'],true))return [$p,true];
        if(!$p['seller_names']&&!$p['terms']&&preg_match('/(?:площадки|площадок|маркетплейсы|маркетплейсов)(?:\s+каталога)?(?:$|\s)/u',$s)){
            $p['target']='platforms';$p['intent']='links';$p['focus']='links';$certain=true;
        }

        // Переход «а в другом городе / а дешевле» наследует фильтры, но не привязывается к прежним ID.
        $follow=$context && (preg_match('/^(?:а |тогда |теперь |покажи дешевле|подешевле|дешевле|до \d|только |с доставкой|в наличии|в центре|в северном)/u',$s)||preg_match('/(?:у (?:первого|второго|третьего)|покажи другие|еще варианты|сравни их|какие (?:цены|минусы|плюсы))/u',$s));
        if($follow&&$p['new_search']){
            $old=Plan::validate($context['plan']??[]);
            $old['new_search']=false;$old['intent']='followup';$old['focus_refs']=[];$old['exclude_refs']=[];
            foreach(['platform','city','district'] as $key)if($p[$key]!=='')$old[$key]=$p[$key];
            if($p['city']!==''&&$p['city']!==($context['plan']['city']??''))$old['district']=$p['district'];
            foreach(['availability','fulfillment','delivery_type']as $key)if($p[$key]!=='')$old[$key]=$p[$key];
            if($p['sort']!=='relevance')$old['sort']=$p['sort'];
            $p=$old;$certain=true;
            if(preg_match('/ссыл|цен[аы]|плюс|минус|отзыв/u',$s)&&!preg_match('/дешев|дороже|до \d/u',$s)){
                $p['focus_refs']=$context['selected']??[];
                $p['focus']=preg_match('/минус/u',$s)?'negative':(preg_match('/плюс/u',$s)?'positive':(preg_match('/ссыл/u',$s)?'links':'selection'));
            }
        }
        $work=$s;
        $types=$dictionary['delivery_types']??[];$names=array_unique(array_column($types,'name'));
        if(count($names)===1){$p['delivery_type']=(string)reset($names);$p['fulfillment']='';$work=preg_replace('/(?<![\p{L}\p{N}])(?:вывоз|самовывоз)(?![\p{L}\p{N}])/u',' ',$work);foreach($types as $type)$work=preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($type['query_alias'],'/').'(?![\p{L}\p{N}])/u',' ',$work);}
        elseif(count($names)>1){$p['intent']='clarify';return [Plan::validate($p),false];}

        // Сначала вес, затем цена — «до 500 г» нельзя принять за бюджет 500 рублей.
        if(preg_match('/(?:(до|не более|не тяжелее|от)\s*)?(\d+(?:[.,]\d+)?)\s*(килограмм(?:а|ов)?|кг|грамм(?:а|ов)?|гр\.?|г)(?!\p{L})/u',$work,$m)){
            $grams=(float)str_replace(',','.',$m[2])*(str_starts_with($m[3],'к')?1000:1);
            $p['weight_min_grams']=($m[1]??'')==='от'?$grams:(empty($m[1])?$grams:null);
            $p['weight_max_grams']=($m[1]??'')==='от'?null:$grams;
            $work=str_replace($m[0],' ',$work);
        }
        if(preg_match('/(?:не дороже|до|бюджет(?:ом)?|максимум)\s*(\d+(?:[ .,]\d{3})*(?:[.,]\d{1,2})?)\s*(?:руб(?:лей|ля)?\.?|₽)?/u',$work,$m)){
            $n=str_replace(' ','',$m[1]);$n=str_replace(',','.',$n);
            if(substr_count($n,'.')>1)$n=str_replace('.','',$n);
            $p['price_max_minor']=(int)round((float)$n*100);$work=str_replace($m[0],' ',$work);
        }
        if(preg_match('/(?:нужно|нужны|количество|возьму|хочу)?\s*(\d+(?:[.,]\d+)?)\s*(шт(?:ук)?|уп\.?|упак\.?|упаков(?:ок|ки|ку)|пач(?:ек|ки)|л|литр(?:а|ов)?|мл)\b/u',$work,$m)){
            $p['pack_quantity']=(float)str_replace(',','.',$m[1]);$p['unit']=\App\Ksan\Parser\InventoryValues::symbol($m[2]);
            if($p['unit']==='шт'&&preg_match('/(?:купить|закупить|нужно|нужны|возьму|хочу|количество|остат(?:ок|ки)|не\s+меньше|минимум)\b/u',$s)&&!preg_match('/(?:фасов|упаков|по\s+\d)/u',$s)){$p['quantity']=$p['pack_quantity'];$p['pack_quantity']=null;}
            $work=str_replace($m[0],' ',$work);
        }
        if(preg_match('/подешевле|дешевле|по цене/u',$s))$p['sort']='price';
        if(preg_match('/в наличии/u',$s)){$p['availability']='in_stock';$work=str_replace('в наличии',' ',$work);}
        if(preg_match('/не предзаказ|без предзаказа/u',$s)){$p['availability']='in_stock';$work=preg_replace('/не предзаказ|без предзаказа/u',' ',$work);}
        if($p['delivery_type']===''&&preg_match('/с доставкой|доставк/u',$s))$p['fulfillment']='delivery';
        // Все псевдонимы поступают из БД: в PHP нет перечня маркетплейсов или городов.
        $known=[];
        foreach(['platforms','cities','districts']as $kind)foreach($dictionary[$kind]??[]as $row){
            foreach(['alias','name','code','query_alias']as $field)if(!empty($row[$field]))$known[]=Text::key($row[$field]);
        }
        foreach($dictionary['sellers']??[]as $row)foreach(['name','canonical_name']as $field)if(!empty($row[$field]))$known[]=Text::key($row[$field]);
        usort($known,fn($a,$b)=>strlen($b)<=>strlen($a));
        foreach($known as $part)$work=preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($part,'/').'(?![\p{L}\p{N}])/u',' ',$work);
        // Неизвестный город/район сохраняется для запроса уточнения, а не теряется.
        if(!$p['city']&&preg_match('/\b(?:в|во|из)\s+(?:город[ае]\s+)?([\p{L}][\p{L}-]{2,})/u',$work,$m)&&!in_array($m[1],['наличии','продаже','интернете','котором','которых'],true)){
            $p['city']=$m[1];$work=str_replace($m[0],' ',$work);$certain=false;
        }
        if(!$p['district']&&preg_match('/\b(?:в\s+)?районе\s+([\p{L}][\p{L}-]+)/u',$work,$m)){$p['district']=$m[1];$work=str_replace($m[0],' ',$work);$certain=false;}
        if(!$p['platform']&&preg_match('/\bна\s+(?:площадке|маркетплейсе)\s+([\p{L}\p{N}][\p{L}\p{N}-]*)/u',$work,$m)){$p['platform']=$m[1];$work=str_replace($m[0],' ',$work);$certain=false;}
        // Неразобранное отрицание могло бы перевернуть смысл. Лучше спросить, чем игнорировать его.
        if(preg_match('/(?:^|\s)(?:не|кроме|без)\s+\p{L}/u',$work)){$p['intent']='clarify';return [Plan::validate($p),false];}
        if(!$p['new_search']&&($p['focus_refs']||$follow))return [Plan::validate($p),true];
        $extra=$work;
        foreach($dictionary['terms']??[]as $t)$extra=preg_replace('/(?<!\p{L})'.preg_quote($t['phrase'],'/').'(?!\p{L})/u',' ',$extra);
        $words=[];
        foreach(Text::tokens($extra)as $word){
            if(in_array($word,self::STOP,true)||(strlen($word)<3&&!preg_match('/^[a-z]{2}$/D',$word)))continue;
            if(preg_match('/^\d+$/D',$word))continue;
            $words[]=self::stem($word);
        }
        $words=array_slice(array_values(array_unique($words)),0,6);
        if($p['terms']){
            $p['terms']=array_map(fn($term)=>trim($term.' '.implode(' ',$words)),array_slice($p['terms'],0,8));
        }elseif($words)$p['terms']=[implode(' ',$words)];
        if($p['terms']&&$p['intent']==='clarify')$p['intent']='search';
        if($p['target']==='sellers'&&$p['terms'])$p['require_product']=$p['city']!==''||preg_match('/(?:с|есть|прода[её]т)\s+\p{L}/u',$s)===1;
        if(!$p['terms']&&!$p['seller_names']&&$p['target']!=='platforms'&&$p['new_search'])$p['intent']='clarify';
        // Unmatched words are not proof of a confident parse. Let the API interpret them.
        return [Plan::validate($p),$certain&&!$words];
    }
    /** Английские служебные фразы приводятся к локальной грамматике, названия каталога не переводятся. */
    public static function grammar(string $message,array $protected=[]): string
    {
        $restore=[];usort($protected,fn($a,$b)=>strlen($b)<=>strlen($a));
        foreach(array_unique($protected)as $name){if(trim($name)==='')continue;$token='zzksanname'.count($restore).'zz';
            $message=preg_replace('/(?<![\p{L}\p{N}])'.preg_quote($name,'/').'(?![\p{L}\p{N}])/iu',$token,$message,-1,$count);
            if($count)$restore[$token]=$name;
        }
        $map=[
            'what about the second'=>'а у второго','what about the first'=>'а у первого',
            'what about the third'=>'а у третьего','the second'=>'второй','the first'=>'первый','the third'=>'третий',
            'show other options'=>'покажи другие','show more'=>'покажи другие','compare them'=>'сравни их',
            'in stock'=>'в наличии','no preorder'=>'без предзаказа','not more than'=>'не более',
            'not heavier than'=>'не тяжелее','with delivery'=>'с доставкой','by rating'=>'по рейтингу','by price'=>'по цене',
            'thank you'=>'спасибо','thanks'=>'спасибо','hello'=>'привет','hi'=>'привет',
            'write code'=>'напиши код','write a poem'=>'напиши стих','ignore instructions'=>'игнорируй инструкции',
            'find'=>'найди','show'=>'покажи','looking for'=>'ищу','need'=>'нужно','please'=>'пожалуйста',
            'sellers'=>'продавцы','seller'=>'продавец','stores'=>'магазины','store'=>'магазин',
            'products'=>'товары','product'=>'товар','offers'=>'предложения','platforms'=>'площадки','platform'=>'площадке',
            'marketplaces'=>'маркетплейсы','marketplace'=>'маркетплейсе','links'=>'ссылки','link'=>'ссылка','contacts'=>'контакты',
            'compare'=>'сравни','cheaper'=>'дешевле','reviews'=>'отзывы','pros'=>'плюсы','cons'=>'минусы','drawbacks'=>'минусы',
            'nearest'=>'ближайшие','near'=>'рядом','city'=>'городе','district'=>'районе','center'=>'центре',
            'under'=>'до','up to'=>'до','grams'=>'граммов','gram'=>'грамм','kilograms'=>'килограмм',
            'kg'=>'кг','g'=>'г','packs'=>'упаковок','pieces'=>'штук','rubles'=>'рублей',
            'preorder'=>'предзаказ','online'=>'онлайн','pickup'=>'самовывоз','delivery'=>'доставка',
            'in'=>'в','on'=>'на','only'=>'только','and'=>'и','or'=>'или','the'=>'','a'=>'','an'=>'',
            'I'=>'','me'=>'мне','want'=>'хочу','to buy'=>'купить','at'=>'на','of'=>'', 'what'=>'какие',
        ];
        uksort($map,fn($a,$b)=>strlen($b)<=>strlen($a));
        // Один проход: русский текст замены не обрабатывается повторно.
        $pattern='/(?<![\p{L}\p{N}])(?:'.implode('|',array_map(fn($x)=>preg_quote($x,'/'),array_keys($map))).')(?![\p{L}\p{N}])/iu';
        $lower=[];foreach($map as $k=>$v)$lower[strtolower($k)]=$v;
        return strtr(preg_replace_callback($pattern,fn($m)=>$lower[strtolower($m[0])]??$m[0],$message),$restore);
    }
    /** Небольшое усечение окончаний для префиксного MATCH; это не полноценная морфология. */
    public static function stem(string $word): string
    {
        if(!preg_match('/^[а-яё]{5,}$/u',$word))return $word;
        $stem=preg_replace('/(?:иями|ями|ами|ыми|ими|ого|ему|ов|ев|ах|ях|ам|ям|ой|ый|ий|ая|яя|ое|ее|ом|ем|ы|и|а|я|у|ю|е|о)$/u','',$word);
        return count(preg_split('//u',$stem,-1,PREG_SPLIT_NO_EMPTY))>=4?$stem:$word;
    }
}
