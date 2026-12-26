<?php
declare(strict_types=1);
namespace App\Ksan\Parser\Modules\Bumerang;
/** Возвращаются только поля каталога, без HTML, токенов и полей авторизации. */
final class Extractors
{
    public static function cities(array $c): string
    {
        $selector=json_encode($c['city_select'],JSON_THROW_ON_ERROR);
        return "const s=document.querySelectorAll($selector);if(s.length!==1)return {ready:false};const rows=Array.from(s[0].options).filter(x=>x.value.trim()!=='').map(x=>({external_id:x.value.trim(),name:x.textContent.replace(/\s+/g,' ').trim()}));return {ready:rows.length>0,rows};";
    }
    public static function districts(array $c,string $city): string
    {
        $c+=\App\Ksan\Parser\CollectionConfig::defaults('bumerang');
        $cfg=json_encode(['selector'=>$c['district_select'],'citySelector'=>$c['city_select'],'city'=>$city],JSON_THROW_ON_ERROR);
        return "const cfg=$cfg;".<<<'JS'
const current=new URL(location.href), cities=current.searchParams.getAll('city');
if(cities.length!==1||cities[0]!==cfg.city)return {ready:false,context_ok:false};
const citySelect=document.querySelectorAll(cfg.citySelector);
if(citySelect.length>1||(citySelect.length===1&&citySelect[0].value!==cfg.city))return {ready:false,context_ok:false};
const selects=document.querySelectorAll(cfg.selector);
if(selects.length!==1||selects[0].tagName!=='SELECT'||selects[0].disabled||selects[0].getAttribute('aria-busy')==='true')return {ready:false,context_ok:true};
// Native select can be display:none behind a custom control. Do not click, select or submit it.
const rows=Array.from(selects[0].options).filter(x=>x.value.trim()!=='').map(x=>({external_id:x.value.trim(),name:x.textContent.replace(/\s+/g,' ').trim()}));
return {ready:true,context_ok:true,rows};
JS;
    }
    public static function delivery(array $c): string
    {
        $c+=\App\Ksan\Parser\CollectionConfig::defaults('bumerang');
        $selector=json_encode($c['delivery_select'],JSON_THROW_ON_ERROR);
        return "const nodes=document.querySelectorAll($selector);if(nodes.length!==1||nodes[0].tagName!=='SELECT'||nodes[0].disabled)return {ready:false};const rows=Array.from(nodes[0].options).filter(o=>o.value.trim()!=='').map(o=>({external_id:o.value.trim(),name:o.textContent.replace(/\\s+/g,' ').trim()}));return {ready:rows.length>0,rows};";
    }
    public static function categories(array $c): string
    {
        $c+=\App\Ksan\Parser\CollectionConfig::defaults('bumerang');$selectors=json_encode($c,JSON_THROW_ON_ERROR);
        $selector=json_encode($c['category_blocks'],JSON_THROW_ON_ERROR);
        return "const selector=$selector,cfg=$selectors;".<<<'JS'
const rows=[];let conflicts=0;
for(const block of document.querySelectorAll(selector)){
 const summary=block.querySelector(cfg.category_title);if(!summary)continue;
 const title=summary.textContent.replace(/\s+/g,' ').trim(), parents=new Set();
 for(const a of block.querySelectorAll(cfg.category_links)){
  if(a.closest(selector)!==block)continue;
  let u;try{u=new URL(a.getAttribute('href'),location.href);}catch(e){continue;}
  if(u.origin!==location.origin||u.username||u.password)continue;
  const cs=u.searchParams.getAll('category'),ss=u.searchParams.getAll('subcategory');
  if(cs.length!==1||ss.length!==1||!cs[0]||!ss[0])continue;
  parents.add(cs[0]);rows.push({category_id:cs[0],category_name:title,subcategory_id:ss[0],name:a.textContent.replace(/\s+/g,' ').trim()});
 }
 if(parents.size>1)conflicts++;
}
return {ready:rows.length>0,rows,conflicts};
JS;
    }
    public static function sellers(array $c): string
    {
        $c+=\App\Ksan\Parser\CollectionConfig::defaults('bumerang');$selectors=json_encode($c,JSON_THROW_ON_ERROR);
        $selector=json_encode($c['seller_links'],JSON_THROW_ON_ERROR);$pages=json_encode($c['pagination_links'],JSON_THROW_ON_ERROR);
        return "const selector=$selector,pages=$pages,cfg=$selectors;".<<<'JS'
const rows=[], ids=new Set();let last=1;
const pathPattern=new RegExp('^'+cfg.seller_detail_path.split('{id}').map(x=>x.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('([0-9]{1,18})')+'/?$');
const imageUrl=(value)=>{try{if(!value||!value.trim())return '';const u=new URL(value.trim(),location.href);if(!['http:','https:'].includes(u.protocol)||u.username||u.password)return '';u.hash='';return u.href;}catch(e){return '';}};
for(const a of document.querySelectorAll(selector)){
 let u;try{u=new URL(a.getAttribute('href'),location.href);}catch(e){continue;}
 if(!['http:','https:'].includes(u.protocol)||u.username||u.password||u.origin!==location.origin)continue;
 const match=u.pathname.match(pathPattern);if(!match||ids.has(match[1]))continue;
 const name=a.querySelector(cfg.seller_name)?.textContent.replace(/\s+/g,' ').trim(),img=a.querySelector(cfg.seller_image);
 if(!name)continue;
 // Не ждём lazy-отрисовки: адрес берём прямо из этой карточки, а не строим по её ID.
 const sourceSets=img?[img.getAttribute('data-srcset'),img.getAttribute('srcset')].filter(Boolean).flatMap(x=>x.split(',').map(v=>v.trim().split(/\s+/)[0]).reverse()):[];
 const candidates=img?[img.getAttribute('data-src'),img.getAttribute('data-original'),img.getAttribute('data-lazy-src'),...sourceSets,img.currentSrc,img.getAttribute('src')]:[];
 let image='';for(const candidate of candidates){const x=imageUrl(candidate);if(x){image=x;break;}}
 ids.add(match[1]);rows.push({external_id:match[1],name,seller_path:u.pathname,logo_url:image});
}
const here=new URL(location.href);
for(const a of document.querySelectorAll(pages)){
 let u;try{u=new URL(a.getAttribute('href'),location.href);}catch(e){continue;}
 if(u.origin!==here.origin||u.pathname!==here.pathname)continue;
 const values=u.searchParams.getAll('page');if(values.length!==1||!/^\d+$/.test(values[0]))continue;
 const n=Number(values[0]);if(Number.isSafeInteger(n)&&n>last)last=n;
}
// Пустая/неизвестная страница не трактуется как успешно завершённый импорт.
return {ready:rows.length>0,rows,last_page:last};
JS;
    }

    public static function descriptions(array $c): string
    {
        $c+=\App\Ksan\Parser\CollectionConfig::defaults('bumerang');$cfg=json_encode($c,JSON_THROW_ON_ERROR);
        return "const cfg=$cfg;".<<<'JS'
const blocks=document.querySelectorAll(cfg.seller_description);
if(blocks.length!==1)return {ready:false};
const clone=blocks[0].cloneNode(true);
for(const el of clone.querySelectorAll('script,style,noscript,iframe,object,svg'))el.remove();
for(const a of clone.querySelectorAll('a'))a.replaceWith(document.createTextNode('[внешняя ссылка скрыта]'));
for(const el of clone.querySelectorAll('br'))el.replaceWith(document.createTextNode('\n'));
for(const el of clone.querySelectorAll('p,div,li'))el.append(document.createTextNode('\n'));
const description=clone.textContent.replace(/(?:https?:\/\/|www\.)[^\s<>]+/giu,'[внешняя ссылка скрыта]').replace(/[ \t\u00a0]+/g,' ').replace(/\n\s*\n\s*\n/g,'\n\n').trim().slice(0,20000);
const counts=[];
for(const el of document.querySelectorAll(cfg.seller_sales_labels)){
 if(!/^Продаж\s*:/u.test(el.textContent.trim()))continue;
 const value=el.querySelector(cfg.seller_sales_value)?.textContent.trim();
 if(value&&/^[0-9\s\u00a0\u202f]+$/.test(value)){
  const n=Number(value.replace(/[\s\u00a0\u202f]/g,''));if(Number.isSafeInteger(n)&&n>=0)counts.push(n);
 }
}
const unique=[...new Set(counts)];
return {ready:true,description,sales_found:unique.length===1,sales_count:unique.length===1?unique[0]:null};
JS;
    }
}
