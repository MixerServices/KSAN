<?php
use App\Ksan\{SellerImages,Media,L};use App\Ksan\Admin\Accounts;
$preview=(new SellerImages($editor->db))->admin($table,[$row])[$row['id']]??[];
$photo=$preview['photo']??Media::picture();$name=$row['canonical_name']??$row['name'];
?>
<section class="seller-visual" aria-label="<?= e(L::t('Логотип и привязка продавца')) ?>">
<?php if(!empty($preview['available'])): ?><a class="seller-visual-logo" href="<?= e($photo['url']) ?>" target="_blank" rel="noopener noreferrer" aria-label="<?= e(L::t('Открыть оригинал логотипа')) ?>"><?php else: ?><div class="seller-visual-logo"><?php endif; ?>
<img src="<?= e($photo['thumb_url']) ?>" width="96" height="96" alt="<?= e(L::t('Логотип продавца').' · '.$name) ?>" decoding="async" data-local-logo>
<?php if(!empty($preview['available'])): ?></a><?php else: ?></div><?php endif; ?>
<div class="seller-visual-copy"><h2><?= e(L::t('Логотип продавца')) ?></h2>
<p><?= e(L::t(!empty($preview['available'])?'Оригинал хранится локально в KSAN.':(!empty($preview['missing'])?'Логотип недоступен: проверьте файл и права PHP. Повторите сбор продавцов или загрузите изображение вручную.':'Логотип ещё не загружен. Повторите сбор продавцов или добавьте изображение вручную.'))) ?></p>
<?php if($table==='seller_cards'): ?><p class="muted"><?= e(L::t('Объединённый продавец')) ?>: <?= e($preview['seller_name']??'') ?> · <?= e($preview['platform_name']??'') ?> · <?= e(L::t('ID на площадке')) ?>: <?= e($row['external_id']) ?></p>
<?php else: ?><p class="muted"><?= e(L::t(($preview['source']??'')==='override'?'Собственный логотип KSAN. Парсер его не заменяет.':'Источник логотипа:')) ?><?php if(!empty($preview['source_platform'])): ?> <?= e($preview['source_platform']) ?><?php endif; ?></p><?php endif; ?>
<p class="muted"><?= e(L::t('В поиске логотип появится после публикации продавца, его витрины и маркетплейса.')) ?></p>
<?php if($table==='seller_cards'&&Accounts::allowed($admin,'products.view')): ?><a href="<?= e(route('ksan.admin.records',['table'=>'photos','filter'=>['card_id'=>$row['id']]])) ?>"><?= e(L::t('Все фотографии этой витрины')) ?> →</a><?php endif; ?>
</div>
<?php if(count($preview['photos']??[])>1): ?><div class="seller-visual-gallery"><?php foreach($preview['photos'] as $image): ?><a href="<?= e($image['url']) ?>" target="_blank" rel="noopener noreferrer"><img src="<?= e($image['thumb_url']) ?>" width="64" height="64" alt="<?= e($image['alt']?:$name) ?>" loading="lazy" decoding="async" data-local-logo></a><?php endforeach; ?></div><?php endif; ?>
</section>
