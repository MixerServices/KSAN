<?php $rateRows=$result['currency_rows']??[];$rateMeta=[];$rateStale=false;$rateTable=count($rateRows)>1; ?>
<section class="currency-result currency-compact" aria-label="<?= e(\App\Ksan\L::t('Курсы валют')) ?>">
<?php if($rateTable): ?><p class="currency-heading"><?= e(\App\Ksan\L::t('Курсы валют')) ?> · <?= e($result['currency']['to']??'RUB') ?></p><?php endif; ?>
<div class="currency-lines">
<?php foreach($rateRows as $quote): $amount=rtrim(rtrim(number_format((float)$quote['amount'],8,',',' '),'0'),','); ?>
<div class="currency-line<?= !empty($quote['stale'])?' is-stale':'' ?>">
<span class="currency-unit"><?= e($amount) ?> <?= e($quote['from']) ?></span><span class="currency-equals" aria-hidden="true">≈</span>
<?php if(!empty($quote['missing'])): ?><span class="currency-unavailable"><?= e(\App\Ksan\L::t('Нет данных')) ?></span>
<?php else: ?><span class="currency-amount"><strong><?= e($quote['formatted_value']) ?></strong> <?= e($quote['to']) ?></span>
<?php $rateMeta[$quote['source'].'|'.$quote['updated']]=[$quote['source'],$quote['updated']];$rateStale=$rateStale||!empty($quote['stale']); ?>
<?php endif; ?></div><?php endforeach; ?>
</div>
<?php foreach($rateMeta as [$source,$updated]): ?><p class="currency-footnote"><?= e($source) ?> · <?= e($updated) ?></p><?php endforeach; ?>
<?php if($rateStale): ?><p class="currency-warning"><?= e(\App\Ksan\L::t('Данные устарели; последнее доступное значение.')) ?></p><?php endif; ?>
</section>
