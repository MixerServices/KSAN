<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;

final class BumerangProbe
{
    public static function validate(mixed $value): array
    {
        if(!is_array($value))throw new ParserException('PAGE_PROBE_INVALID','Не удалось прочитать признаки Bumerang.');
        foreach(['ready','currency','logout','captcha_error','notice'] as $key)
            if(!isset($value[$key])||!is_bool($value[$key]))throw new ParserException('PAGE_PROBE_INVALID','Некорректные признаки Bumerang.');
        foreach(['message','notice_id'] as $key)
            if(!isset($value[$key])||!is_string($value[$key])||strlen($value[$key])>65536)throw new ParserException('PAGE_PROBE_INVALID','Некорректное уведомление Bumerang.');
        return array_intersect_key($value,array_flip(['ready','currency','logout','captcha_error','notice','message','notice_id']));
    }
    public static function script(array $configured=[]): string
    {
        $c=$configured+\App\Ksan\Parser\CollectionConfig::defaults('bumerang');
        return 'const cfg='.json_encode($c,JSON_THROW_ON_ERROR).';'.<<<'JS'
return (() => {
    const visible = el => !!el && !!el.getClientRects().length && (() => {
        for(let n=el;n&&n.nodeType===1;n=n.parentElement){const s=getComputedStyle(n);if(s.display==='none'||s.visibility==='hidden'||Number(s.opacity)===0)return false;}
        return true;
    })();
    const norm = s => String(s||'').replace(/[\s\u00a0\u202f]+/g,' ').trim();
    const ready = (document.readyState === 'interactive' || document.readyState === 'complete');
    // innerText исключает script/style и скрытые шаблоны; значения input не читаются.
    const body = norm([...document.querySelectorAll(cfg.auth_currency)].filter(visible).map(el=>el.innerText).join(' '));
    const currency = /(?:^|[^\d])1\s*₿\s*=\s*\d[\d\s]*(?:[.,]\d+)?\s*₽/u.test(body);
    const logout = [...document.querySelectorAll(cfg.auth_logout)].some(a => {
        if(!visible(a)||norm(a.textContent).toLocaleLowerCase('ru')!=='выйти')return false;
        try {const u=new URL(a.getAttribute('href'),location.href);return u.origin===location.origin&&/^\/logout\/?$/.test(u.pathname);}catch(_){return false;}
    });
    // Именно контейнер сообщения из шаблона Bumerang, не любой текст «Ошибка» на странице.
    const panels=[...document.querySelectorAll(cfg.auth_notice)].filter(el =>
        visible(el)&&el.querySelector(cfg.auth_notice_heading)&&el.querySelector(cfg.auth_notice_text)&&norm(el.innerText));
    const message=panels.map(el=>el.innerText.trim()).join('\n\n').slice(0,16000);
    const paragraphs=panels.flatMap(el=>[...el.querySelectorAll(cfg.auth_notice_text)].map(p=>norm(p.innerText))).filter(Boolean);
    const captcha_error=paragraphs.length>0&&paragraphs.every(t=>/^вы не прошли кап[т]?чу[.!]?$/iu.test(t));
    // Идентичность узлов позволяет не отправлять форму заново из-за старого toast.
    // DOM не изменяется; счётчик живёт только в памяти текущего документа.
    const key='__ksanBumerangNoticeV21';
    if(!window[key])Object.defineProperty(window,key,{value:{nodes:new WeakMap(),seq:0},configurable:true});
    const state=window[key];
    const ids=panels.map(el=>{if(!state.nodes.has(el))state.nodes.set(el,++state.seq);return state.nodes.get(el);});
    return {ready,currency:ready&&currency,logout:ready&&logout,notice:ready&&panels.length>0,
        captcha_error:ready&&captcha_error,message,notice_id:String(performance.timeOrigin)+':'+ids.join(',')};
})();
JS;
    }
}
