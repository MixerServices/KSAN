<?php $id=$id??'bulk-records'; ?>
<form id="<?= e($id) ?>" class="bulk-bar panel" method="post" action="<?= e($actionUrl) ?>" data-bulk-form>
<input type="hidden" name="_token" value="<?= e(csrf_token()) ?>">
<label class="bulk-select-all"><input type="checkbox" data-select-page="<?= e($id) ?>"> Выделить страницу</label>
<span class="muted" data-selected-count>Выбрано: 0</span>
<label class="bulk-choice">Действие <select name="action"><?php foreach($actions as $value=>$label): ?><option value="<?= e($value) ?>"><?= e($label) ?></option><?php endforeach; ?></select></label>
<label class="bulk-confirm">Для удаления <input name="confirm" placeholder="DELETE" maxlength="6" autocomplete="off" aria-label="Подтверждение массового удаления"></label>
<button class="primary">Применить</button>
<small class="muted">Только отмеченные записи этой страницы. Защищённые и изменённые записи пропускаются. Удаление необратимо.</small>
</form>
