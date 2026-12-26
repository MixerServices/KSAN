<?php
declare(strict_types=1);
/** Минимальные обезличенные DOM-образцы. Никаких живых URL, токенов или кода сайта. */
function bumerangFixtures(): array
{
    $login='<form method="post" action="https://fixture.example/login"><input name="login"><input name="password" type="password"><button type="submit" class="btn btn--primary">Войти</button>';
    $captcha='<img id="captcha-img" alt="fixture" width="300" height="100"><input name="captcha">';
    $account='<span class="ml-auto header__currency">Текущий курс: тест</span>';
    $cfTitle='<title>Just a moment...</title><div class="main-wrapper" role="main"><div class="main-content"></div></div>';
    $cfInline='<script>window._cf_chl_opt = {};</script>'; // CSP prevents execution in DOM tests.
    $cfScript='<script src="/cdn-cgi/challenge-platform/h/g/orchestrate/chl_page/v1"></script>';
    $phish='<title>Suspected Phishing | Cloudflare</title><div id="cf-error-details"><h2>Suspected Phishing</h2><form action="/cdn-cgi/phish-bypass"><button id="bypass-button" disabled>Ignore &amp; Proceed</button><div class="cf-turnstile"></div></form></div>';
    return [
        'additional_captcha'=>['html'=>'<form id="elem" method="post" action="/check">'.$captcha.'</form>','state'=>'prechallenge'],
        'login_captcha'=>['html'=>$login.$captcha.'</form>','state'=>'login_challenge'],
        'login_input_only_captcha'=>['html'=>$login.'<input name="captcha"></form>','state'=>'login_challenge'],
        'login_captcha_hidden_image'=>['html'=>$login.'<img id="captcha-img" style="display:none"><input name="captcha"></form>','state'=>'login_challenge'],
        'login_without_captcha'=>['html'=>$login.'</form>','state'=>'guest'],
        'login_uppercase_method'=>['html'=>str_replace('method="post"','method="POST"',$login).'</form>','state'=>'guest'],
        'authenticated_marker'=>['html'=>$account,'state'=>'authenticated'],
        'authenticated_different_rate'=>['html'=>str_replace('тест','1 ₿ = 1 ₽',$account),'state'=>'authenticated'],
        'auth_and_login_conflict'=>['html'=>$account.$login.'</form>','state'=>'unknown'],
        'captcha_priority'=>['html'=>$account.'<form id="elem">'.$captcha.'</form>','state'=>'prechallenge'],
        'cf_original_inline'=>['html'=>$cfTitle.$cfInline,'state'=>'cloudflare'],
        'cf_orchestrate_fallback'=>['html'=>$cfTitle.$cfScript,'state'=>'cloudflare'],
        'cf_options_and_script'=>['html'=>$cfInline.$cfScript,'state'=>'cloudflare'],
        'cf_and_login_conflict'=>['html'=>$cfTitle.$cfInline.$login.'</form>','state'=>'unknown'],
        'cf_and_auth_conflict'=>['html'=>$cfTitle.$cfInline.$account,'state'=>'unknown'],
        'cf_title_only'=>['html'=>'<title>Just a moment...</title>','state'=>'unknown'],
        'cf_options_only'=>['html'=>$cfInline,'state'=>'unknown'],
        'cf_script_only'=>['html'=>$cfScript,'state'=>'unknown'],
        'generic_cdn_cgi'=>['html'=>'<script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script>'.$account,'state'=>'authenticated'],
        'turnstile_only'=>['html'=>'<div class="cf-turnstile"></div><script src="https://challenges.cloudflare.com/turnstile/v0/api.js"></script>','state'=>'unknown'],
        'foreign_orchestrator'=>['html'=>$cfTitle.'<script src="https://foreign.example/cdn-cgi/challenge-platform/h/g/orchestrate/chl_page/v1"></script>','state'=>'unknown'],
        'cf_phishing'=>['html'=>$phish,'state'=>'phishing'],
        'cf_phishing_with_jsd'=>['html'=>$phish.'<script src="/cdn-cgi/challenge-platform/scripts/jsd/main.js"></script>','state'=>'phishing'],
        'cf_phishing_priority'=>['html'=>$phish.$cfTitle.$cfInline,'state'=>'phishing'],
        'phishing_title_only'=>['html'=>'<title>Suspected Phishing | Cloudflare</title>','state'=>'unknown'],
        'phishing_hidden'=>['html'=>str_replace('id="cf-error-details"','id="cf-error-details" style="display:none"',$phish),'state'=>'unknown'],
        'phishing_foreign_form'=>['html'=>str_replace('action="/cdn-cgi/phish-bypass"','action="https://foreign.example/cdn-cgi/phish-bypass"',$phish),'state'=>'unknown'],
        'hidden_auth'=>['html'=>'<div style="display:none">'.$account.'</div>','state'=>'unknown'],
        'unrelated_image'=>['html'=>$captcha,'state'=>'unknown'],
        'unrelated_form'=>['html'=>str_replace('/login','/register',$login).$captcha.'</form>','state'=>'unknown'],
        'get_login_form'=>['html'=>str_replace('method="post"','method="get"',$login).'</form>','state'=>'unknown'],
        'error_symbol_only'=>['html'=>'<svg style="display:none"><symbol id="icon--alert-error"></symbol></svg>','state'=>'unknown'],
        'empty_page'=>['html'=>'<main>fixture</main>','state'=>'unknown'],
    ];
}
if (realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__) {
    require __DIR__.'/bootstrap.php';
    echo json_encode(['cases'=>bumerangFixtures(),'selectors'=>\App\Ksan\Parser\Modules\Bumerang\Selectors::defaults(),
        'protection_script'=>\App\Ksan\Parser\Browser\ProtectionProbe::script()],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
}
