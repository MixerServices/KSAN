<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;

/** Read-only DOM probe. Не выполняет код страницы, не кликает и не делает запросов. */
final class ProtectionProbe
{
    public const FIELDS=['cf_options','cf_orchestrate','cf_interstitial_title','cf_wrapper',
        'cf_phishing_title','cf_phishing_heading','cf_phishing_form','cf_analysis_page','cf_verifying_100'];

    public static function validate(mixed $value): array
    {
        if (!is_array($value) || count($value)!==count(self::FIELDS))
            throw new ParserException('PAGE_PROBE_INVALID','Получен некорректный набор признаков защиты.');
        $out=[];
        foreach (self::FIELDS as $key) {
            if (!array_key_exists($key,$value) || !is_bool($value[$key]))
                throw new ParserException('PAGE_PROBE_INVALID','Признаки защиты должны быть булевыми.');
            $out[$key]=$value[$key];
        }
        return $out;
    }

    public static function script(): string
    {
        return <<<'JS'
return (() => {
    const visible = (el) => {
        if (!el || !el.getClientRects().length) return false;
        const style = getComputedStyle(el);
        if (style.visibility === 'hidden' || style.visibility === 'collapse') return false;
        for (let node = el; node && node.nodeType === 1; node = node.parentElement) {
            const s = getComputedStyle(node);
            if (s.display === 'none' || Number(s.opacity) === 0) return false;
        }
        return true;
    };
    const title = document.title.trim().toLowerCase();
    const scripts = Array.from(document.scripts);
    // Считываем лишь наличие идентификатора, не значения cRay/cH/nonce/token.
    const options = !!(window._cf_chl_opt && typeof window._cf_chl_opt === 'object')
        || scripts.some(s => !s.src && /(?:window\s*\.\s*)?_cf_chl_opt\s*=/.test(s.textContent));
    const orchestrate = scripts.some(s => {
        if (!s.src) return false;
        try {
            const u = new URL(s.src, location.href);
            return u.origin === location.origin
                && /^\/cdn-cgi\/challenge-platform\/(?:h\/[^/]+\/)?orchestrate\/chl_page(?:\/|$)/.test(u.pathname);
        } catch (_) { return false; }
    });
    const bodyText = (document.body?.innerText || '').replace(/\s+/g, ' ').trim();
    const analysisPage = bodyText.toLowerCase().includes('please wait, while we are analyzing your request');
    const verifying100 = /verifying(?:…|\.{3})\s*100%/i.test(bodyText);
    const forms = Array.from(document.querySelectorAll('#cf-error-details form'));
    const phishingForm = forms.some(f => {
        try {
            const u = new URL(f.action, location.href);
            return u.origin === location.origin && u.pathname === '/cdn-cgi/phish-bypass'
                && visible(f) && visible(f.querySelector('button#bypass-button'));
        } catch (_) { return false; }
    });
    return {
        cf_options: options,
        cf_orchestrate: orchestrate,
        cf_interstitial_title: /^just a moment(?:\.{3}|…)?$/.test(title),
        cf_wrapper: !!document.querySelector('.main-wrapper[role="main"] .main-content'),
        cf_phishing_title: title === 'suspected phishing | cloudflare',
        cf_phishing_heading: Array.from(document.querySelectorAll('#cf-error-details h2'))
            .some(h => visible(h) && h.textContent.trim().toLowerCase() === 'suspected phishing'),
        cf_phishing_form: phishingForm,
        cf_analysis_page: analysisPage,
        cf_verifying_100: verifying100
    };
})();
JS;
    }
}
