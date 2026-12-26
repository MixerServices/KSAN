<?php
$groups=$card['kind']==='seller'?($card['review_groups']??[]):[['platform'=>$card['platform']??'','reviews'=>$card['reviews']??[]]];
?>
<details class="card-disclosure card-reviews">
<?= view('ksan::disclosure-heading',['label'=>$card['kind']==='offer'?'Отзывы о товаре':'Отзывы'])->render() ?>
<div class="card-section-body">
<?php if(!$groups): ?><p class="muted empty-section"><?= e(\App\Ksan\L::t('Отзывов пока нет.')) ?></p><?php endif; ?>
<?php foreach($groups as $g): ?>
<section class="review-group storefront-reviews">
<h4 class="review-source"><?= e($g['platform']) ?></h4>
<?php if(($g['sales_count']??null)!==null): ?><p class="muted review-sales"><?= e(\App\Ksan\L::t('Продажи')) ?>: <?= e(number_format((int)$g['sales_count'],0,',',' ')) ?></p><?php endif; ?>
<?php if(empty($g['reviews'])): ?><p class="muted empty-section"><?= e(\App\Ksan\L::t('Отзывов пока нет.')) ?></p><?php endif; ?>
<?php foreach(array_slice($g['reviews']??[],0,3)as $review): ?><?= view('ksan::review',compact('review'))->render() ?><?php endforeach; ?>
<?php if(!empty($g['reviews'])): $reviewParams=['ref'=>$card['ref']];if(isset($g['card_id']))$reviewParams['card']=$g['card_id']; ?>
<a class="card-more" href="<?= e(route('ksan.reviews',$reviewParams)) ?>"><?= e(\App\Ksan\L::t('Все отзывы этого источника')) ?></a><?php endif; ?>
</section><?php endforeach; ?>
</div></details>
<?php if($card['kind']==='offer'&&!empty($card['seller_reviews'])): ?>
<details class="card-disclosure card-seller-reviews"><?= view('ksan::disclosure-heading',['label'=>'Отзывы о продавце'])->render() ?>
<div class="card-section-body"><?php foreach(array_slice($card['seller_reviews'],0,2)as $review): ?><?= view('ksan::review',compact('review'))->render() ?><?php endforeach; ?></div></details>
<?php endif; ?>
