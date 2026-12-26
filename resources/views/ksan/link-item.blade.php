<?php
$uid=app(\App\Ksan\Outbound::class)->uid($link['ref']);
$checked=\App\Ksan\RelativeTime::checked($link['verified_at']??null);
$metrics=$metrics??\App\Ksan\LinkAnalytics::zero();
?>
<a class="entity-link" data-outbound data-link-uid="<?= e($uid) ?>" data-link-view-url="<?= e(route('ksan.link.views')) ?>" href="<?= e(route('ksan.go',['uid'=>$uid])) ?>" target="_blank" rel="noopener noreferrer">
<span class="link-main"><span class="link-label"><?php if(($showPlatform??true)&&!empty($link['platform_id'])&&!empty($link['platform_name'])): ?><?= e($link['platform_name']) ?> · <?php endif; ?><?= e($link['label']) ?></span><span class="link-arrow" aria-hidden="true">↗</span></span>
<small class="link-description"><span class="link-host"><?= e($link['host']) ?></span><?php if($checked!==''): ?><span class="link-checked" title="<?= e(\App\Ksan\RelativeTime::exact($link['verified_at'])) ?>"><?= e($checked) ?></span><?php endif; ?><span class="link-clicks"><?= e(\App\Ksan\L::t('Переходов')) ?>: <b data-link-clicks><?= $metrics['clicks']===null?'—':e(number_format((int)$metrics['clicks'],0,',',' ')) ?></b></span></small>
</a>
