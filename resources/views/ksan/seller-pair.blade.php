<section class="seller-pair" aria-label="<?= e(\App\Ksan\L::t('Предположительно связанный магазин')) ?>">
<div class="seller-pair-caption"><strong><?= e(\App\Ksan\L::t('Вероятно один магазин')) ?></strong><span title="<?= e(\App\Ksan\L::t('Это оценка модели по совпадающим публичным контактам. Личность владельца не подтверждена, записи магазинов не объединены.')) ?>"><?= e(\App\Ksan\L::t('Оценка ИИ >99% · не подтверждено')) ?></span></div>
<div class="seller-pair-stores"><?php foreach($pair as $card): ?><?= view('ksan::mini',['card'=>$card,'turnId'=>$turnId??null,'collapseDescription'=>true])->render() ?><?php endforeach; ?></div>
</section>
