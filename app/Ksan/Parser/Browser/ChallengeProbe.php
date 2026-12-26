<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Browser;
/** Локальные данные только картинки и текущего документа. Значения формы не читаются. */
final class ChallengeProbe
{
    public static function script(string $image,string $input,string $button): string
    {
        $args=json_encode([$image,$input,$button],JSON_THROW_ON_ERROR);
        return 'const selectors='.$args.'; const es=selectors.map(s=>document.querySelectorAll(s));
if(es.some(a=>a.length!==1))return null;
const [img,input,button]=es.map(a=>a[0]),form=input.form;
if(img.tagName!=="IMG"||!img.complete||!img.naturalWidth||!form||button.form!==form||!form.contains(img)||input.tagName!=="INPUT"||input.type==="password"||input.disabled||button.disabled)return null;
const r=img.getBoundingClientRect();if(r.width<1||r.height<1||r.width>600||r.height>600)return null;
let pixels=null;
try{if(img.naturalWidth<=600&&img.naturalHeight<=600){const c=document.createElement("canvas");c.width=img.naturalWidth;c.height=img.naturalHeight;c.getContext("2d").drawImage(img,0,0);pixels=c.toDataURL("image/png");}}catch(e){}
return {url:location.href,document_id:String(performance.timeOrigin),src:img.currentSrc||img.src,
action:button.hasAttribute("formaction")?button.formAction:form.action,method:button.hasAttribute("formmethod")?button.formMethod:form.method,
name:input.name,pixels: pixels};';
    }

    /** Причины ожидания отделены от небезопасной/неоднозначной формы. Значения полей не возвращаются. */
    public static function readinessScript(string $image,string $input,string $button): string
    {
        $args=json_encode([$image,$input,$button],JSON_THROW_ON_ERROR);
        return 'const es='.$args.'.map(s=>document.querySelectorAll(s));
if(es.some(a=>a.length>1))return "ambiguous";
if(es.some(a=>a.length===0))return "missing";
const [img,input,button]=es.map(a=>a[0]),form=input.form;
if(img.tagName!=="IMG"||!form||button.form!==form||!form.contains(img)||input.tagName!=="INPUT"||input.type==="password")return "invalid";
const action=button.hasAttribute("formaction")?button.formAction:form.action,method=button.hasAttribute("formmethod")?button.formMethod:form.method;
if(method.toLowerCase()!=="post"||new URL(action,location.href).origin!==location.origin)return "unsafe";
const visible=e=>!!(e.getClientRects().length&&getComputedStyle(e).visibility!=="hidden"&&getComputedStyle(e).display!=="none");
if(!["interactive","complete"].includes(document.readyState)||input.disabled||button.disabled||![img,input,button].every(visible))return "loading";
const r=img.getBoundingClientRect();if(r.width>600||r.height>600)return "invalid";
return img.complete&&img.naturalWidth>0&&img.naturalHeight>0&&r.width>0&&r.height>0?"ready":"loading";';
    }
}
