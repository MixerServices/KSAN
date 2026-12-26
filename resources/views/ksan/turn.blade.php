<?php $result=\App\Ksan\PublicText::result($turn['result']);
$collapseDescriptions=count(array_filter($result['cards']??[],static fn($c)=>($c['kind']??'')==='seller'))>1; ?>
<article class="turn" data-turn-id="<?= e($turn['id']??0) ?>"><div class="user-message"><?= e($turn['message']) ?></div><div class="assistant"><div class="assistant-label"><img class="vexa-avatar" src="<?= e(\App\Ksan\Assets::url('vexa-avatar.webp')) ?>" width="38" height="38" alt=""><span class="vexa-identity"><strong><?= e(\App\Ksan\L::t('Векса')) ?></strong><small class="vexa-signature" data-vexa-signature><?= e(\App\Ksan\VexaSignature::text($result,(int)($turn['id']??0))) ?></small></span></div>
<?php if(!empty($result['demo'])): ?><p class="demo-note"><?= e(\App\Ksan\L::t('Учебный каталог · вымышленные предложения и отзывы')) ?></p><?php endif; ?>
<?php if(!empty($result['currency_layout'])&&!empty($result['currency_rows'])): ?><?= view('ksan::currency-result',compact('result'))->render() ?><?php else: ?><?php foreach($result['paragraphs']??[]as $p): ?><p class="answer-text"><?= nl2br(e($p['text'])) ?></p><?php endforeach; ?><?php endif; ?>
<?= view('ksan::rate-attribution',['attributions'=>$result['rate_attributions']??[]])->render() ?>
<?php if(($result['support']['stage']??'')==='confirm'): ?><div class="support-actions"><button type="button" class="quiet" data-support-message="<?= e(\App\Ksan\L::locale()==='ru'?'Отправить':'Send') ?>"><?= e(\App\Ksan\L::t('Передать администрации')) ?></button><button type="button" class="quiet" data-support-message="<?= e(\App\Ksan\L::locale()==='ru'?'Отмена':'Cancel') ?>"><?= e(\App\Ksan\L::t('Отмена')) ?></button></div><?php endif; ?>
<?= view('ksan::project-addresses',compact('result'))->render() ?>
<div class="mini-list"><?php $pairMap=\App\Ksan\SellerPairs::presentation($result);$lastGroup=null;foreach($result['cards']??[]as $card): ?>
<?php if(isset($card['_group'])&&$lastGroup!==$card['_group']): $lastGroup=$card['_group']; ?><h3 class="result-group-title"><?= e($card['_group_label']) ?></h3><?php endif; ?>
<?php if(array_key_exists($card['ref'],$pairMap)): if($pairMap[$card['ref']]!==false): ?><?= view('ksan::seller-pair',['pair'=>$pairMap[$card['ref']],'turnId'=>$turn['id']??null])->render() ?><?php endif;continue;endif; ?>
<?= view('ksan::mini',['card'=>$card,'turnId'=>$turn['id']??null,'collapseDescription'=>$collapseDescriptions])->render() ?><?php endforeach; ?></div>
<?php foreach($result['sections']??[]as $section): if(!$section['count']): ?><p class="notice"><?= e($section['label']) ?>: <?= e(\App\Ksan\L::t('подходящих вариантов пока нет')) ?></p><?php endif;endforeach; ?>
<?php if(!empty($result['has_more'])): ?><button type="button" class="quiet show-more-results" data-more-results><?= e(\App\Ksan\L::t('Показать ещё')) ?></button><?php endif; ?>
<?php if(!empty($result['cards'])):
$sourceMarkets=[];$sourceCards=[];
foreach($result['cards']as $c){
    $markets=array_column($c['platforms']??$c['alternatives']??[],'platform');
    if(!empty($c['platform']))$markets[]=$c['platform'];
    if(($c['kind']??'')==='platform')$markets[]=$c['name'];
    foreach($markets as $market)if(is_string($market)&&trim($market)!=='')$sourceMarkets[$market]=$market;
    if(($c['kind']??'')==='seller')$sourceCards[$c['ref']]=['ref'=>$c['ref'],'name'=>$c['name']];
    elseif(($c['kind']??'')==='offer'&&!empty($c['seller_id'])&&!empty($c['seller'])){
        $sellerRef='seller:'.(int)$c['seller_id'];$sourceCards[$sellerRef]=['ref'=>$sellerRef,'name'=>$c['seller']];
    }
}
?>
<details class="answer-sources"><summary><?= e(\App\Ksan\L::t('Источники подборки')) ?> <span class="source-count"><?= count($result['cards']) ?></span><span class="source-toggle" aria-hidden="true">⌄</span></summary>
<div class="source-content">
<?php if($sourceMarkets): ?><p class="source-markets"><span><?= e(\App\Ksan\L::t('Маркетплейсы')) ?>:</span> <?= e(implode(', ',array_values($sourceMarkets))) ?></p><?php endif; ?>
<?php if($sourceCards): ?><p class="source-shops"><span><?= e(\App\Ksan\L::t('Подборка')) ?>:</span> <?php $i=0;foreach($sourceCards as $c): ?><?php if($i++): ?><span class="source-comma">, </span><?php endif; ?><a href="<?= e(route('ksan.detail',['ref'=>$c['ref']])) ?>" data-open-ref="<?= e($c['ref']) ?>"><?= e($c['name']) ?></a><?php endforeach; ?></p><?php endif; ?>
</div></details><?php endif; ?>
<?php foreach($result['notices']??[]as $notice): ?><p class="notice"><?= e($notice) ?></p><?php endforeach; ?></div></article>
