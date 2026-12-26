<?php $metrics=$card['_metrics']??app(\App\Ksan\Analytics::class)->display($card); ?>
<span class="mini-metrics" data-activity-key="<?= e(\App\Ksan\Analytics::key($card)) ?>" data-activity-url="<?= e(route('ksan.activity',['ref'=>$card['ref']])) ?>" data-views="<?= e($metrics['unique_views']??'') ?>" data-clicks="<?= e($metrics['unique_clicks']??'') ?>" title="<?= e(\App\Ksan\L::t('Уникальные просмотры и переходы. Повторные действия одного посетителя не увеличивают счётчик.')) ?>">
<span>◉ <?= e(\App\Ksan\L::t('Просмотры')) ?>: <span data-views-value><?= e($metrics['unique_views']??'—') ?></span></span>
<span>↗ <?= e(\App\Ksan\L::t('Переходы')) ?>: <span data-clicks-value><?= e($metrics['unique_clicks']??'—') ?></span></span>
</span>
