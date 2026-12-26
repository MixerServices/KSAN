<?php
declare(strict_types=1);
namespace App\Ksan;

/** Несколько независимых подборок + продолжение текущей, без объединения их фильтров. */
final class QueryPlanner
{
    public static function more(string $message): bool
    {
        return preg_match('/^(?:(?:покажи(?:те)?|выведи(?:те)?|дай(?:те)?)\s+)?(?:ещ[её]|дальше|следующие|следующую)(?:\s+(?:варианты|товары|магазины|страницу|10))?[.!?\s]*$/u',Text::key($message))===1
            ||preg_match('/^show more[.!?\s]*$/i',trim($message))===1;
    }
    public static function plan(string $message,Catalog $catalog,array $context,array $config): array
    {
        $page=max(1,min(50,(int)($config['page_size']??10)));
        if(self::more($message)){
            if(count($context['seen']??[])>=5000)return [array_replace(Plan::defaults(),['intent'=>'clarify']),true];
            if(empty($context['plan']))return [array_replace(Plan::defaults(),['intent'=>'clarify']),true];
            $p=Plan::validate($context['plan']);$p['new_search']=false;$p['intent']=$p['intent']==='browse'?'browse':'followup';$p['focus']='selection';$p['focus_refs']=[];
            $p['exclude_refs']=array_values(array_unique($context['seen']??$context['selected']??[]));$p['result_limit']=$p['intent']==='browse'&&!empty($p['groups'])?max(1,min(50,(int)($config['catalog_page_size']??3))):$page;
            foreach($p['groups']as &$g){$g['focus_refs']=[];$g['exclude_refs']=$p['exclude_refs'];$g['new_search']=false;$g['result_limit']=null;}unset($g);
            return [Plan::validate($p),true];
        }
        if($browse=CatalogBrowse::plan($message,$context,$page,max(1,min(50,(int)($config['catalog_page_size']??3)))))return [$browse,true];
        $names=$catalog->dictionary($message)['sellers'];
        $message=OfflinePlanner::grammar($message,[...array_column($names,'name'),...array_column($names,'canonical_name')]);
        $parts=preg_split('/\s*[,;]?\s+(?:и|а)\s+(?:на\s+выбор\s+)?(?:ещ[её]\s+)?(?=(?:несколько|\d+\s|покажи|выведи|добавь|товар[а-яё]*\s|магазин[а-яё]*\s))/iu',$message,-1,PREG_SPLIT_NO_EMPTY);
        if(count($parts)>1&&count($parts)<=3){
            $groups=[];$certain=true;
            foreach($parts as $part){[$g,$ok]=self::single($part,$catalog,[],$config);$groups[]=$g;$certain=$certain&&$ok;}
            $p=Plan::defaults();$p['groups']=$groups;$p['result_limit']=$page;
            if(array_filter($groups,fn($g)=>in_array($g['intent'],['clarify','off_topic','greeting'],true)))$certain=false;
            return [Plan::validate($p),$certain];
        }
        return self::single($message,$catalog,$context,$config);
    }
    private static function single(string $message,Catalog $catalog,array $context,array $config): array
    {
        $s=Text::key($message);$count=null;
        $random=preg_match('/рандом|случайн|любые|на выбор/u',$s)===1;
        $top=preg_match('/топов|топыв|топ\b|лучш|высок.{0,12}рейтинг|по рейтингу/u',$s)===1;
        $diverse=preg_match('/(?:разн|рандомн|случайн)[а-яё]*\s+продав/u',$s)===1;
        $work=preg_replace('/от\s+(?:(?:разн|рандомн|случайн)[а-яё]*\s+)?продав[а-яё]*/u',' ',$s);
        $work=preg_replace('/\bлг\b/u','lg',$work);
        $work=preg_replace('/\b(?:топов[а-яё]*|топыв[а-яё]*|топ|рандомн[а-яё]*|случайн[а-яё]*|любые|любой|на выбор|добавь)\b/u',' ',$work);
        // «Нужно купить / остаток / в наличии N шт» оставляет количественный фильтр прежнему планировщику.
        $stock=preg_match('/купить|возьму|остат[ок]|запас|(?:в наличии|нужн[оы])\s+(?:не менее\s+)?\d/u',$s)===1;
        if(!$stock&&preg_match('/(?:\b(\d{1,3})\s*(?:шт(?:ук)?\.?|товар[а-яё]*|вариант[а-яё]*|магазин[а-яё]*)\b)/u',$work,$m)){
            $count=max(1,min(50,(int)$m[1]));
            // Сохраняем «магазины»/«товары» как указание типа результата, убираем лишь число и «шт».
            $replacement=preg_match('/магазин/u',$m[0])?'магазины':(preg_match('/товар/u',$m[0])?'товары':'');
            $work=str_replace($m[0],$replacement,$work);
        }
        if(!$stock&&$count===null&&preg_match('/^(?:покажи|выведи|найди)\s+(?:мне\s+)?(\d{1,3})\s+/u',$work,$m)){$count=max(1,min(50,(int)$m[1]));$work=str_replace($m[1],'',$work);}
        if(preg_match('/несколько/u',$work)){$count??=max(1,min(10,(int)($config['suggestion_count']??3)));$work=str_replace('несколько','',$work);}
        $dictionary=$catalog->dictionary($work);
        [$p,$certain]=OfflinePlanner::plan($work,$dictionary,$context);
        if(in_array($p['intent'],['greeting','off_topic'],true))return [$p,$certain];
        // Do not reinterpret a shop name as a required product. OfflinePlanner already distinguishes 'магазин X' and 'магазины с холодильниками'.
        if($count!==null){
            if($p['target']==='sellers'&&$p['terms']&&!preg_match('/\d+\s*магазин/u',$s))$p['preview_limit']=$count;
            else $p['result_limit']=$count;
        }
        if($top)$p['sort']='rating';elseif($random)$p['sort']='random';
        // Без специального порядка выборка товара вариативна. Сид назначает Search и хранит в диалоге.
        if($p['target']==='offers'&&$p['sort']==='relevance'&&$p['terms']&&$count===null)$p['sort']='random';
        $p['diverse_sellers']=$diverse;
        if($p['city']!==''&&!preg_match('/доставк/u',$s)){
            // «с холодильниками в Тамбове» — не то же, что «из Тамбова».
            foreach($dictionary['cities']??[]as $city)foreach(['query_alias','alias','name']as $key){
                $alias=Text::key((string)($city[$key]??''));
                if($alias!==''&&preg_match('/(?:^|\s)(?:из|с|со)\s+(?:города\s+)?'.preg_quote($alias,'/').'(?!\p{L})/u',$s))$p['local_only']=true;
            }
        }
        return [Plan::validate($p),$certain];
    }
    public static function seed(array $plan,int $seed): array
    {
        $plan['seed']=$seed;foreach($plan['groups']as &$g)$g['seed']=$seed;unset($g);return $plan;
    }
}
