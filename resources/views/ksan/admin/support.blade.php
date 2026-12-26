<?= view('ksan::admin.header',compact('admin','navigation')+['title'=>'Обращения посетителей'])->render() ?>
<?= view('ksan::admin.related',compact('admin','navigation')+['topics'=>'seller_reviews product_reviews'])->render() ?>

<h1>Обращения посетителей <small data-help="Статусы обращений">Выберите «Новые и в работе», чтобы увидеть все незакрытые обращения. Изменение статуса не меняет данные каталога.</small></h1><p class="muted">Сообщения, переданные через Вексу после подтверждения посетителя. Жалобы не являются подтверждёнными фактами и сами не меняют каталог.</p>
<form method="get" class="panel workspace-filter"><label>Показывать<select name="status"><?php foreach(['open'=>'Новые и в работе','all'=>'Все']+\App\Ksan\Support::STATUSES as $key=>$label): ?><option value="<?= e($key) ?>" <?= $status===$key?'selected':'' ?>><?= e($label) ?></option><?php endforeach; ?></select></label><button>Применить</button></form>
<?php if(!$rows): ?><div class="panel">Пока нет обращений в этом статусе.</div><?php endif; ?>
<div class="workspace-list"><?php foreach($rows as $t): $messages=json_decode($t['messages_json'],true); ?>
<a class="panel workspace-card" href="<?= e(route('ksan.admin.support.show',['id'=>$t['id']])) ?>"><strong><?= e(\App\Ksan\Support::CATEGORIES[$t['category']]??'Обращение') ?></strong><span><?= e(\App\Ksan\Support::STATUSES[$t['status']]) ?> · <?= e(gmdate('d.m.Y H:i',$t['created_at'])) ?> UTC</span><p><?= e(\App\Ksan\Text::cut(implode(' / ',array_slice($messages,0,2)),240)) ?></p><small>№<?= e($t['id']) ?></small></a>
<?php endforeach; ?></div>
<?= view('ksan::admin.pagination',['pagination'=>$pagination??\App\Ksan\Admin\Pagination::make(count($rows)),'routeName'=>'ksan.admin.support','parameters'=>['status'=>$status]])->render() ?>
<?= view('ksan::admin.footer')->render() ?>
