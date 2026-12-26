<?php
declare(strict_types=1);
namespace App\Ksan;

/** Anchored conversational catalogue requests. Does not discard a named product/city/filter. */
final class CatalogBrowse
{
    public static function plan(string $message,array $context,int $page,?int $catalogPage=null): ?array
    {
        $s=Text::key($message);
        $s=preg_replace('/[.!?,;:]+$/u','',$s);
        $s=preg_replace('/\bвкаталоге\b/u','в каталоге',$s);
        $s=preg_replace('/\bчто[-\s]?(?:то|нибудь)\b/u','что-нибудь',$s);
        $s=trim(preg_replace('/\s+/u',' ',$s));
        $s=preg_replace('/^(?:пожалуйста\s+|а\s+)/u','',$s);
        $command='(?:(?:покажи(?:те)?|выведи(?:те)?|дай(?:те)?|показать)\s+(?:мне\s+)?)?';
        $scope=null;$additional=false;
        if(preg_match('/^'.$command.'(?:вс[её](?: что (?:есть|имеется)(?: в каталоге)?)?|(?:весь )?каталог|что-нибудь(?: из каталога)?|что есть(?: в каталоге)?)$/u',$s))$scope='all';
        if(preg_match('/^(?:есть (?:ли )?(?:еще )?что-нибудь|еще что-нибудь(?: есть)?|что еще (?:есть|имеется))(?: в каталоге)?$/u',$s)){$scope='all';$additional=true;}
        if(preg_match('/^'.$command.'(?:все |весь |любые |какие есть )?(товар(?:ы)?|продукция|предложения|магазины|продавцы|площадки|маркетплейсы)(?: (?:из |в )?каталог[ае]?)?$/u',$s,$m))
            $scope=in_array($m[1],['магазины','продавцы'],true)?'sellers':(in_array($m[1],['площадки','маркетплейсы'],true)?'platforms':'offers');
        if(in_array($s,['show everything','show anything','show the catalog','show the catalogue','what is in the catalog','what else is in the catalog'],true)){$scope='all';$additional=str_contains($s,'else');}
        if(in_array($s,['show all products','all products','show all stores','show all marketplaces'],true))$scope=str_contains($s,'stores')?'sellers':(str_contains($s,'marketplaces')?'platforms':'offers');
        if($scope===null)return null;
        $p=Plan::defaults();$p['intent']='browse';$p['result_limit']=$scope==='all'?max(1,min(50,$catalogPage??$page)):$page;
        $p['target']=$scope==='all'?'offers':$scope;$p['sort']='random';
        if($scope==='all')foreach(['platforms','sellers','offers']as $target)$p['groups'][]=array_replace(Plan::defaults(),['target'=>$target,'sort'=>'random']);
        if($additional&&!empty($context['plan'])){
            $p['new_search']=false;$p['exclude_refs']=array_values(array_unique($context['seen']??$context['selected']??[]));
            if(count($p['exclude_refs'])>=5000)return array_replace(Plan::defaults(),['intent'=>'clarify']);
        }
        return Plan::validate($p);
    }
    public static function summary(array $counts): string
    {
        // Counts are used only for availability decisions, never for public inventory disclosure.
        return L::t('Здесь можно найти площадки, магазины и товары.');
    }
    public static function answer(array $plan,array $counts,array $cards,bool $more=false): array
    {
        if($cards){
            $text=L::t($more?'Вот следующая подборка.':(!empty($plan['groups'])?'Вот что удалось найти.':match($plan['target']??'offers'){
                'platforms'=>'Вот доступные площадки.','sellers'=>'Вот подходящие магазины.',default=>'Вот подходящие товары.'
            }));
        }elseif($more)$text=L::t('Других подходящих вариантов пока нет.');
        elseif(array_sum($counts)===0)$text=L::t('В каталоге пока нет опубликованных площадок, магазинов и товаров.');
        else $text=L::t(match($plan['target']??'offers'){
            'platforms'=>'Доступных площадок пока нет.','sellers'=>'Опубликованных магазинов пока нет.',
            default=>'Опубликованных предложений товаров пока нет.'
        });
        return ['selected'=>array_column($cards,'ref'),'paragraphs'=>[['text'=>$text,'sources'=>array_column($cards,'ref')]]];
    }
}
