<?php
use App\Ksan\{L,Urls};
$site=$site??['extra_label_ru'=>'','extra_label_en'=>'','extra_url'=>''];
$extraLabel=L::locale()==='ru'?($site['extra_label_ru']??''):($site['extra_label_en']??'');
?>
<div class="composer-meta project-footer"><span>© <?= e(date('Y')) ?> <a href="<?= e(Urls::tracked(route('ksan.index'))) ?>" target="_blank" rel="noopener noreferrer">KSAN.AI</a></span><span aria-hidden="true">·</span><span><?= e(L::t('Векса может ошибаться')) ?></span><span aria-hidden="true">·</span><a href="<?= e(Urls::tracked(route('ksan.api.docs'))) ?>" target="_blank" rel="noopener noreferrer"><?= e(L::t('API')) ?></a><span aria-hidden="true">·</span><button type="button" class="footer-link" data-ask-mirrors="<?= e(L::t('Покажи зеркала KSAN.AI')) ?>" data-chat-home="<?= e(route('ksan.index',['ask'=>'mirrors'])) ?>" title="<?= e(L::t('Спросить Вексу о зеркалах')) ?>"><?= e(L::t('Зеркала')) ?></button><?php if(($site['extra_url']??'')!==''&&$extraLabel!==''): ?><span aria-hidden="true">·</span><a href="<?= e(Urls::tracked($site['extra_url'])) ?>" target="_blank" rel="noopener noreferrer"><?= e($extraLabel) ?></a><?php endif; ?></div>
