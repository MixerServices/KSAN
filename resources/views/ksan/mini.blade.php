<?php
$rating=$card['product_rating']??$card['rating']??null;
$params=['ref'=>$card['ref']];if(($card['link_scope']??'')==='city')$params['locality']='city';if(!empty($card['source_card_id']))$params['primary']=$card['source_card_id'];
if(!empty($turnId)&&isset($card['_match_plan']))$params['turn']=$turnId;
if($card['kind']==='seller'&&!empty($collapseDescription))$params['description']='collapsed';
$logoSize=in_array($card['kind'],['seller','platform'],true)?64:44;
$detail=route('ksan.detail',$params);
$markets=array_values(array_unique(array_filter(array_column($card['platforms']??[],'platform'))));
if(!$markets&&!empty($card['platform']))$markets=[$card['platform']];
?>
<details class="mini mini-compact entity-card" data-kind="<?= e($card['kind']) ?>" data-ref="<?= e($card['ref']) ?>" data-detail-url="<?= e($detail) ?>">
<summary class="entity-card-header">
    <span class="thumb<?= $card['kind']==='seller'?' seller-logo':'' ?>">
        <span class="thumb-letter" aria-hidden="true"><?= e(\App\Ksan\Text::cut($card['name'],1)) ?></span>
        <?php if(!empty($card['photo']['thumb_url'])): ?><img src="<?= e($card['photo']['thumb_url']) ?>" data-src="<?= e($card['photo']['thumb_url']) ?>" alt="" width="<?= $logoSize ?>" height="<?= $logoSize ?>" loading="lazy" decoding="async"><?php endif; ?>
    </span>
    <span class="mini-main">
        <span class="mini-title"><?= e($card['name']) ?></span>
        <span class="mini-sub"><?php if($card['kind']==='offer'): ?><?= e($card['seller']??'') ?><?php if(!empty($card['seller_partner'])): ?> <span class="partner partner-inline"><?= e(\App\Ksan\L::t("· Партнёр KSAN'a ·")) ?></span><?php endif; ?><?php if($markets): ?> <span class="separator">·</span> <?php endif; ?><?php endif; ?><?php if($card['kind']==='platform'): ?><?= e(\App\Ksan\L::t('Площадка')) ?><?php else: ?><?= view('ksan::marketplace-names',compact('card'))->render() ?><?php endif; ?></span>
        <?php if(!empty($card['variant_name'])): ?><span class="variant-caption"><?= e($card['variant_name']) ?></span><?php endif; ?>
        <?php if($card['kind']!=='seller'&&trim($card['description']??'')!==''): ?><span class="mini-description"><?= e(\App\Ksan\Text::cut($card['description'],96)) ?></span><?php endif; ?>
        <?php if(($card['merge_origin']??'')==='ai_inferred'): ?><span class="inferred"><?= e(\App\Ksan\L::t('Возможное объединение · требует проверки')) ?></span><?php endif; ?>
        <?php if(!empty($card['inventory'])): ?><span class="mini-facts inventory-facts"><span><?= e($card['inventory']['package']) ?></span><span><?= e($card['inventory']['city']) ?><?= !empty($card['inventory']['district'])?' · '.e($card['inventory']['district']):'' ?></span></span><?php endif; ?>
        <?php if($card['kind']==='seller'&&($card['inventory_status']??'')==='empty'): ?><span class="mini-description"><?= e(\App\Ksan\L::t('По последней проверке товаров в наличии нет.')) ?></span><?php endif; ?>
        <span class="mini-facts">
            <?php if($card['kind']==='seller'&&($card['sales_count']??null)!==null): ?><span><?= e(\App\Ksan\L::t('Продажи')) ?>: <?= e(number_format((int)$card['sales_count'],0,',',' ')) ?></span><?php endif; ?>
            <?php if($rating!==null): ?>
                <?php if(!empty($rating['updating'])): ?><span><?= e(\App\Ksan\L::t('Оценки обновляются')) ?></span>
                <?php elseif(($rating['count']??0)>0): ?><span>★ <?= e(number_format((float)$rating['mean'],2,',',' ')) ?> <small>(<?= e($rating['count']) ?>)</small></span>
                <?php else: ?><span><?= e(\App\Ksan\L::t('Пока без оценок')) ?></span><?php endif; ?>
            <?php endif; ?>
            <?php if($card['kind']==='offer'): ?>
                <?php if(($card['price_minor']??null)!==null): ?><span><?= e(number_format($card['price_minor']/100,2,',',' ')) ?> <?= e($card['currency']) ?><?= empty($card['fresh'])?e(\App\Ksan\L::t(' · дата требует проверки')):'' ?></span><?php endif; ?>
                <span><?= e(match($card['availability']??'unknown'){'in_stock'=>!empty($card['fresh'])?\App\Ksan\L::t('В наличии по данным каталога'):\App\Ksan\L::t('Наличие требует проверки'),'preorder'=>\App\Ksan\L::t('Предзаказ'),'online'=>\App\Ksan\L::t('Онлайн'),'out_of_stock'=>\App\Ksan\L::t('Нет в наличии'),default=>\App\Ksan\L::t('Наличие не подтверждено')}) ?></span>
            <?php endif; ?>
            <?php if(!empty($card['matched_fulfillment'])): ?><span><?= e(match($card['matched_fulfillment']){'delivery'=>\App\Ksan\L::t('Доставка'),'pickup'=>\App\Ksan\L::t('Самовывоз'),default=>\App\Ksan\L::t('Онлайн')}) ?></span><?php endif; ?>
            <?php if(!empty($card['matching_city'])): ?><span><?= e($card['matching_city']) ?><?= !empty($card['matching_district'])?' · '.e($card['matching_district']):'' ?></span><?php endif; ?>
        </span>
        <?= view('ksan::metrics',compact('card'))->render() ?>
        <?php if($card['kind']!=='platform'&&!empty($card['sponsored'])): ?><span class="partner"><?= e(\App\Ksan\L::t("· Партнёр KSAN'a ·")) ?></span><?php endif; ?>
    </span>
    <span class="chevron" aria-hidden="true"><svg viewBox="0 0 20 20" width="18" height="18" fill="none"><path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
</summary>
<div class="detail-body">
    <div class="detail-content"></div>
    <div class="card-actions"><a class="fallback-link" href="<?= e($detail) ?>"><?= e(\App\Ksan\L::t('Открыть полную карточку')) ?></a><button class="quiet report-problem" type="button" data-report-ref="<?= e($card['ref']) ?>" data-report-name="<?= e($card['name']) ?>"><?= e(\App\Ksan\L::t('Сообщить о проблеме')) ?></button></div>
</div>
</details>
