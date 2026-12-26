<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
use App\Ksan\Parser\ParserException;

/** All evidence belongs to one committed document, not eleven sequential WebDriver reads. */
final class PageProbe
{
    public const FIELDS=[
        'deleted'=>'deleted_selector','blocked'=>'blocked_selector','prechallenge'=>'prechallenge_selector',
        'challenge'=>'challenge_selector','error'=>'error_selector','authenticated'=>'success_selector',
        'guest'=>'guest_selector','login'=>'login_selector','password'=>'password_selector','submit'=>'submit_selector',
    ];
    public static function script(array $selectors,bool $protection,bool $bumerang,array $collection=[]): string
    {
        $map=[];foreach(self::FIELDS as $name=>$field)$map[$name]=(string)($selectors[$field]??'');
        return 'const selectors='.json_encode($map,JSON_THROW_ON_ERROR).';'.<<<'JS'
const visible=(el,structural=false)=>{
    if(!el)return false;
    for(let n=el;n&&n.nodeType===1;n=n.parentElement){const s=getComputedStyle(n);if(s.display==='none'||s.visibility==='hidden'||s.visibility==='collapse'||Number(s.opacity)===0)return false;}
    return !!el.getClientRects().length||(structural&&el.tagName==='IMG'&&(!el.complete||!el.naturalWidth));
};
const signals={};
try{
    for(const [name,selector] of Object.entries(selectors))signals[name]=!!selector&&[...document.querySelectorAll(selector)].some(e=>visible(e,name==='challenge'||name==='prechallenge'));
}catch(_){return {invalid_selector:true};}
const url=location.href;
const health={url,uri:document.documentURI,code:(document.querySelector('#main-frame-error .error-code,.neterror .error-code')?.textContent||'').trim()};
JS
         .<<<'JS'
const verificationNotice = /^\/challenge\/?$/.test(location.pathname)
    && (document.body?.innerText || '').replace(/\s+/g,' ').includes('Verification failed. Please reload the page and try again.');
JS
        .'try{return {url,health,signals,verificationNotice,protection:'.($protection?'(function(){'.ProtectionProbe::script().'})()':'null')
        .',bumerang:'.($bumerang?'(function(){'.BumerangProbe::script($collection).'})()':'null')
        .'};}catch(_){return {invalid_selector:true};}';
    }
    public static function validate(mixed $value,bool $protection,bool $bumerang): array
    {
        if(is_array($value)&&($value['invalid_selector']??false)===true)throw new ParserException('SELECTOR_INVALID','Проверьте CSS-селекторы в административной карточке.');
        if(!is_array($value)||!is_string($value['url']??null)||!is_array($value['health']??null)||!is_array($value['signals']??null))
            throw new ParserException('PAGE_PROBE_INVALID','Не удалось прочитать цельный снимок признаков страницы.');
        BrowserFailure::checkHealth($value['health']);
        foreach(self::FIELDS as $name=>$field)if(!is_bool($value['signals'][$name]??null))throw new ParserException('PAGE_PROBE_INVALID','Неполный набор признаков страницы.');
        if($protection)$value['protection']=ProtectionProbe::validate($value['protection']??null);
        if($bumerang)$value['bumerang']=BumerangProbe::validate($value['bumerang']??null);
        return $value;
    }
}
