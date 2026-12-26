<?= view('ksan::admin.header',['admin'=>null,'navigation'=>[],'title'=>'Подтверждение входа'])->render() ?>
<section class="login-box"><div class="eyebrow">ВХОД · ШАГ 2</div><h1>Подтвердите вход</h1><p class="muted">Введите шестизначный код из приложения-аутентификатора. При потере устройства используйте один из сохранённых резервных кодов.</p>
<form method="post" action="<?= e(route('ksan.admin.mfa.verify')) ?>"><input type="hidden" name="_token" value="<?= e(csrf_token()) ?>"><label>Код подтверждения<input name="code" maxlength="30" autocomplete="one-time-code" spellcheck="false" required autofocus></label><button class="primary">Войти</button></form><p><a href="<?= e(route('ksan.admin.login')) ?>">Вернуться к вводу пароля</a></p></section>
<?= view('ksan::admin.footer')->render() ?>
