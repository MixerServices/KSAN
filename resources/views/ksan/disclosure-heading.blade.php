<summary class="card-section-heading">
<span class="card-section-label"><?= e(\App\Ksan\L::t($label)) ?></span>
<?php if(isset($count)): ?><span class="card-section-count"><?= e($count) ?></span><?php endif; ?>
<span class="disclosure-state"><span class="when-closed"><?= e(\App\Ksan\L::t('Развернуть')) ?></span><span class="when-open"><?= e(\App\Ksan\L::t('Свернуть')) ?></span></span>
<svg class="disclosure-chevron" aria-hidden="true" viewBox="0 0 20 20" width="16" height="16" fill="none"><path d="m5 7.5 5 5 5-5" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
</summary>
