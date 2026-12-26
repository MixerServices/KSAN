<?php
// routeName + параметры только конкретного списка, не произвольный URI из запроса.
$pagination=$pagination??\App\Ksan\Admin\Pagination::make(0);
$parameters=$parameters??[];$current=$pagination['current'];$last=$pagination['last'];
$url=static fn(int $n)=>route($routeName,array_replace($parameters,['page'=>$n]));
$ru=\App\Ksan\L::locale()==='ru';
?>
<nav class="pagination" aria-label="<?= $ru?'Постраничная навигация':'Pagination' ?>">
<p class="pagination-summary"><?= $ru?'Показано':'Showing' ?> <strong><?= e($pagination['from']) ?>–<?= e($pagination['to']) ?></strong> <?= $ru?'из':'of' ?> <?= e(number_format($pagination['total'],0,',',' ')) ?></p>
<?php if($last>1): ?><div class="pagination-pages">
<?php if($current>1): ?><a class="page-direction" rel="prev" href="<?= e($url($current-1)) ?>" aria-label="<?= $ru?'Предыдущая страница':'Previous page' ?>">‹</a><?php else: ?><span class="page-direction is-disabled" aria-disabled="true">‹</span><?php endif; ?>
<?php foreach($pagination['pages'] as $n): ?>
<?php if($n===null): ?><span class="page-ellipsis" aria-hidden="true">…</span>
<?php elseif($n===$current): ?><span class="page-number is-current" aria-current="page" aria-label="<?= $ru?'Текущая страница':'Current page' ?> <?= e($n) ?>"><?= e($n) ?></span>
<?php else: ?><a class="page-number<?= $n===$last?' page-last':($n===1?' page-first':'') ?>" href="<?= e($url($n)) ?>" aria-label="<?= $n===$last?($ru?'Последняя страница':'Last page'):($n===1?($ru?'Первая страница':'First page'):($ru?'Страница':'Page')) ?> <?= e($n) ?>"><?= e($n) ?></a><?php endif; ?>
<?php endforeach; ?>
<?php if($current<$last): ?><a class="page-direction" rel="next" href="<?= e($url($current+1)) ?>" aria-label="<?= $ru?'Следующая страница':'Next page' ?>">›</a><?php else: ?><span class="page-direction is-disabled" aria-disabled="true">›</span><?php endif; ?>
</div><?php endif; ?></nav>
