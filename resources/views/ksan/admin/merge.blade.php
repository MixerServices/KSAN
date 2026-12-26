<?php
use App\Ksan\Admin\Forms;
$forms=$forms??new Forms($editor);$table='seller_cards';$context=[];
?>
<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>\App\Ksan\L::t('Объединение')])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'seller_cards sellers'])->render() ?>

<h1><?= e(\App\Ksan\L::t('Объединить карточки продавца')) ?></h1>
<p><?= e(\App\Ksan\L::t('Карточки разных площадок связываются с единым продавцом. Их описания, ссылки, ассортимент и источники отзывов не смешиваются.')) ?></p>
<p class="muted"><?= e(\App\Ksan\L::t('Проверьте совпадение личности продавца. Одного похожего названия недостаточно.')) ?></p>
<p class="muted">В поиске останется одна карточка общего профиля со всеми опубликованными витринами. Название, ручное описание и основной логотип настраиваются у общего продавца; ссылки, продажи и отзывы сохраняют свою площадку. Партнёрская отметка площадки не переносится на продавца.</p>
<form class="panel narrow" method="post" action="<?= e(route('ksan.admin.merge.save')) ?>"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
<label><?= e(\App\Ksan\L::t('Карточки продавца на маркетплейсах')) ?>
<?php $field='_cards';$value=[]; ?>
<?= view('ksan::admin.choice',compact('forms','admin','table','field','value','context')+['fieldName'=>'cards','multiple'=>true])->render() ?></label>
<label><?= e(\App\Ksan\L::t('Объединённый продавец')) ?>
<?php $field='seller_id';$value=null; ?>
<?= view('ksan::admin.choice',compact('forms','admin','table','field','value','context')+['fieldName'=>'seller'])->render() ?></label>
<button class="primary" data-confirm="Связать выбранные карточки с одним продавцом? Проверьте, что это один магазин."><?= e(\App\Ksan\L::t('Связать карточки')) ?></button></form>
<?= view('ksan::admin.footer')->render() ?>
