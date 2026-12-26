<?php
declare(strict_types=1);
namespace App\Ksan;
use RuntimeException;
final class Answer
{
    public static function schema(): array
    {
        return ['type'=>'object','properties'=>[
            'shop_pairs'=>SellerPairs::schema(),
            'selected'=>['type'=>'array','items'=>['type'=>'string'],'maxItems'=>50],
            'paragraphs'=>['type'=>'array','minItems'=>1,'maxItems'=>3,'items'=>['type'=>'object','properties'=>[
                'text'=>['type'=>'string','maxLength'=>500],'sources'=>['type'=>'array','items'=>['type'=>'string'],'maxItems'=>8]],
                'required'=>['text','sources'],'additionalProperties'=>false]]
        ],'required'=>['selected','paragraphs','shop_pairs'],'additionalProperties'=>false];
    }
    public static function validate(array $answer,array $facts): array
    {
        if(array_diff(array_keys($answer),['selected','paragraphs','shop_pairs']))throw new RuntimeException('INVALID_ANSWER');
        if(!is_array($answer['selected']??null)||!is_array($answer['paragraphs']??null)||count($answer['selected'])>50||count($answer['paragraphs'])>3)throw new RuntimeException('INVALID_ANSWER');
        $refs=[];$cardRefs=[];$ownerMap=[];
        foreach($facts as $f){$cardRefs[]=$f['ref'];$own=[$f['ref']];self::collectRefs($f,$own);foreach($own as $ref){$refs[]=$ref;$ownerMap[$ref][]=$f['ref'];}}
        if(count(array_unique($answer['selected']))!==count($answer['selected'])||array_diff($answer['selected'],$cardRefs))throw new RuntimeException('UNKNOWN_CARD');
        $length=0;
        foreach($answer['paragraphs']as $p){
            if(array_diff(array_keys($p),['text','sources'])||!is_string($p['text']??null)||!is_array($p['sources']??null))throw new RuntimeException('INVALID_PARAGRAPH');
            // Ссылки собирает только сервер. Это также исключает передачу HTML и скриптов через текст ИИ.
            if(preg_match('~https?://|www\.|<[^>]*>|mailto:|tel:|\.onion\b~iu',$p['text']))throw new RuntimeException('AI_RAW_LINK');
            if(PublicText::technical($p['text'])||PublicText::promotionNarrative($p['text']))throw new RuntimeException('AI_INTERNAL_TEXT');
            if(array_diff($p['sources'],$refs))throw new RuntimeException('UNKNOWN_SOURCE');
            foreach($p['sources']as $ref)if(!array_intersect($ownerMap[$ref]??[],$answer['selected']))throw new RuntimeException('SOURCE_NOT_SELECTED');
            if($facts&&!$p['sources'])throw new RuntimeException('MISSING_SOURCE');
            $chars=preg_match_all('/./us',$p['text']);
            if($chars===false||$chars>500)throw new RuntimeException('ANSWER_TOO_LONG');
            $length+=$chars;
        }
        if($length>1100||$length===0)throw new RuntimeException('ANSWER_TOO_LONG');
        return $answer;
    }
    private static function collectRefs(array $node,array &$refs): void
    {
        foreach($node as $key=>$value){if($key==='ref'&&is_string($value))$refs[]=$value;elseif(is_array($value))self::collectRefs($value,$refs);}
    }
    public static function fallback(array $cards,array $plan): array
    {
        $selected=array_column(array_slice($cards,0,50),'ref');
        $text=$selected?\App\Ksan\L::t('Подобрала подходящие варианты. Цены, условия и отзывы — в карточках.'):\App\Ksan\L::t('Подходящих вариантов пока нет. Уточните товар, город или площадку.');
        if(($plan['intent']??'')==='links')$text=$selected?\App\Ksan\L::t('Ссылки — в карточках площадок. Для проверяемых адресов указано время последней проверки.'):$text;
        if(count($cards)===1&&($cards[0]['kind']??'')==='seller'&&($cards[0]['inventory_status']??'')==='empty')$text=\App\Ksan\L::t('Ссылка на магазин — в карточке. По последней завершённой проверке товаров в наличии нет.');
        return ['selected'=>$selected,'paragraphs'=>[['text'=>$text,'sources'=>$selected]]];
    }
    /** Автономная речь строится из фактов: никаких придуманных отзывов и заявлений о личной покупке. */
    public static function offline(array $cards,array $plan,array $facts=[]): array
    {
        $answer=self::fallback($cards,$plan);
        if(!$cards)return $answer;
        if(count($cards)===1&&($cards[0]['kind']??'')==='seller'&&($cards[0]['inventory_status']??'')==='empty')return $answer;
        $selected=array_slice($cards,0,50);$paragraphs=[];
        if(($plan['focus']??'')==='negative'||($plan['focus']??'')==='positive'){
            $field=$plan['focus']==='negative'?'negative':'positive';
            foreach(array_slice($facts,0,2)as $fact){
                $reviews=$fact['reviews']??$fact['seller_reviews']??[];
                foreach($fact['review_groups']??[]as $g)$reviews=array_merge($reviews,$g['reviews']??[]);
                foreach($reviews as $review){
                    if(trim($review[$field]??'')==='')continue;
                    $paragraphs[]=['text'=>Text::cut($fact['name'],80).': '.($field==='negative'?\App\Ksan\L::t('замечание'):\App\Ksan\L::t('плюс')).\App\Ksan\L::t(' из отзыва').(!empty($review['source'])?\App\Ksan\L::t(' на ').Text::cut($review['source'],60):'').': «'.Text::cut($review[$field],100).\App\Ksan\L::t('». Мнение автора, не вывод обо всех покупках.'),'sources'=>[$fact['ref'],$review['ref']]];
                    break;
                }
            }
        }elseif(($plan['intent']??'')==='compare'||($plan['focus']??'')==='compare'){
            foreach(array_slice($selected,0,2)as $c){
                $stat=$c['seller_rating']??$c['rating']??[];$n=(int)($stat['count']??0);
                $text=Text::cut($c['name'],80).': '.($n>0?\App\Ksan\L::t('средняя оценка продавца ').number_format((float)$stat['mean'],2,',',' ').\App\Ksan\L::t(' из 5 по ').$n.\App\Ksan\L::t(' оценкам'):\App\Ksan\L::t('оценок продавца пока недостаточно'));
                if(!empty($c['platform']))$text.=\App\Ksan\L::t(' на площадке ').Text::cut($c['platform'],60);
                $text.='. '.($n>0&&$n<5?\App\Ksan\L::t('Отзывов мало — вывод предварительный.'):\App\Ksan\L::t('Учитывайте число отзывов и условия.'));
                $paragraphs[]=['text'=>$text,'sources'=>[$c['ref']]];
            }
        }
        if($paragraphs)$answer['paragraphs']=array_slice($paragraphs,0,2);
        elseif(($plan['focus']??'')!=='links'){
            $where=$plan['city']!==''?\App\Ksan\L::t(' для города ').$plan['city']:'';
            if($plan['district']!=='')$where.=\App\Ksan\L::t(', район ').$plan['district'];
            $answer['paragraphs'][0]['text']=\App\Ksan\L::t('Нашла ').count($answer['selected']).' '.(count($answer['selected'])===1?\App\Ksan\L::t('вариант'):(count($answer['selected'])<5?\App\Ksan\L::t('варианта'):\App\Ksan\L::t('вариантов'))).$where.\App\Ksan\L::t('. Цены, условия и отзывы — в карточках.');
        }
        return $answer;
    }
    public static function service(string $code): string
    {
        return match($code){
            'greeting'=>\App\Ksan\L::t('Я Векса, поисковая помощница KSAN.AI. Напишите, что ищем: товар, продавца или ссылки на площадку.'),
            'off_topic'=>\App\Ksan\L::t('Я помогаю с каталогом KSAN.AI: товарами, продавцами, отзывами и ссылками. Посторонние задачи оставим обычному чату — что ищем?'),
            'CLARIFY_PLATFORM'=>\App\Ksan\L::t('Какую площадку вы имеете в виду? Уточните её название.'),
            'CLARIFY_CITY'=>\App\Ksan\L::t('В каком городе ищем? Уточните название, чтобы я не перепутала место.'),
            'CLARIFY_DELIVERY'=>L::t('Уточните способ получения: доставку партнёрами, получение на складе или другой тип из карточки.'),
            'CLARIFY_DISTRICT'=>\App\Ksan\L::t('Подскажите город и район, в котором хотите найти предложение.'),
            'CLARIFY_SELLER'=>\App\Ksan\L::t('Уточните название продавца: я не хочу сравнить или объединить не те карточки.'),
            'SAME_SELLER'=>\App\Ksan\L::t('Эти карточки уже относятся к одному продавцу. Можно сравнить его предложения на разных площадках.'),
            'NO_COORDINATES'=>\App\Ksan\L::t('Для расчёта ближайших точек в каталоге не хватает координат. Могу искать по указанному городу без выдуманных километров.'),
            default=>\App\Ksan\L::t('Уточните товар, продавца, площадку или условия. Например: «Нужен холодильник в Евпатории».')
        };
    }
}
