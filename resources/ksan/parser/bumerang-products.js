const text=e=>(e?.textContent||'').replace(/[\s\u00a0\u202f]+/gu,' ').trim();
const plain=e=>{
 if(!e)return '';
 const c=e.cloneNode(true);
 for(const el of c.querySelectorAll('script,style,noscript,iframe,object,svg'))el.remove();
 for(const a of c.querySelectorAll('a'))a.replaceWith(document.createTextNode('[внешняя ссылка скрыта]'));
 for(const el of c.querySelectorAll('br'))el.replaceWith(document.createTextNode('\n'));
 for(const el of c.querySelectorAll('p,div,li'))el.append(document.createTextNode('\n'));
 return c.textContent.replace(/(?:https?:\/\/|www\.)[^\s<>]+/giu,'[внешняя ссылка скрыта]').replace(/\r\n?/g,'\n').trim();
};
const here=new URL(location.href),id=v=>typeof v==='string'&&/^[0-9]{1,18}$/.test(v);
const expectedPath=kind==='product_store'||kind==='product_page'?cfg.seller_detail_path.replace('{id}',target.store):cfg.product_detail_path.replace('{id}',target.product);
if(here.pathname.replace(/\/$/,'')!==expectedPath.replace(/\/$/,''))return {ready:false,error:'PRODUCT_CONTEXT'};
for(const [key,value] of Object.entries(target.query||{})){
 const actual=here.searchParams.getAll(key);
 if(actual.length!==1||actual[0]!==String(value)){
  if(key==='page'&&String(value)==='1'&&actual.length===0)continue;
  return {ready:false,error:'PRODUCT_CONTEXT'};
 }
}
// No stale locality filters are allowed on discovery/detail pages.
for(const key of ['city','region','category','subcategory'])if(!(key in (target.query||{}))&&here.searchParams.has(key))return {ready:false,error:'PRODUCT_CONTEXT'};
const one=(selector)=>{const a=document.querySelectorAll(selector);return a.length===1?a[0]:null;};
const missing=[...document.querySelectorAll(cfg.product_missing_selector)].some(e=>/^(?:404|магазин не найден[.!]?|товар не найден[.!]?|страница не найдена[.!]?)$/iu.test(text(e)));
if(missing)return {ready:true,missing:true};
const urlOf=a=>{try{const u=new URL(a.getAttribute('href'),here);return u.origin===here.origin&&!u.username&&!u.password?u:null;}catch{return null;}};
const imagePath=(el,product)=>{
 if(!el)return '';
 for(const raw of [el.getAttribute('data-src'),el.getAttribute('data-original'),el.getAttribute('src'),el.currentSrc]){
  try{if(!raw)continue;const u=new URL(raw,here);if(u.origin!==here.origin||u.username||u.password)continue;
   if(new RegExp('^/storage/products/'+product+'/[a-zA-Z0-9_.-]+\\.(?:png|jpe?g|webp)$','i').test(u.pathname))return u.pathname;
  }catch{}
 }return '';
};
const empty=()=>[...document.querySelectorAll(cfg.product_empty_selector)].some(e=>/^(?:ничего не найдено|нет товаров|товаров пока нет|товары не найдены)[.!]?$/iu.test(text(e)));
if(kind==='product_store'){
 const pairs=new Map();
 for(const a of document.querySelectorAll(cfg.product_category_links)){
  const u=urlOf(a);if(!u||u.pathname.replace(/\/$/,'')!==expectedPath.replace(/\/$/,''))continue;
  const c=u.searchParams.getAll('category'),s=u.searchParams.getAll('subcategory');
  if(c.length!==1||s.length!==1||!id(c[0])||!id(s[0]))continue;
  pairs.set(c[0]+':'+s[0],{category_id:c[0],subcategory_id:s[0]});
 }
 return {ready:pairs.size>0||empty(),categories:[...pairs.values()],empty:pairs.size===0&&empty()};
}
if(kind==='product_page'){
 const rows=new Map();
 const pattern=new RegExp('^'+cfg.product_detail_path.split('{id}').map(x=>x.replace(/[.*+?^${}()|[\]\\]/g,'\\$&')).join('([0-9]{1,18})')+'/?$');
 for(const a of document.querySelectorAll(cfg.product_links)){
  const u=urlOf(a),m=u?.pathname.match(pattern);if(!m)continue;
  const image=imagePath(a.querySelector(cfg.product_list_image),m[1]);
  if(!rows.has(m[1]))rows.set(m[1],{external_id:m[1],image_path:image});
  else if(image&&!rows.get(m[1]).image_path)rows.get(m[1]).image_path=image;
 }
 let last=Number(target.page||1);
 for(const a of document.querySelectorAll(cfg.pagination_links)){
  const u=urlOf(a);if(!u||u.pathname.replace(/\/$/,'')!==expectedPath.replace(/\/$/,''))continue;
  if(['category','subcategory'].some(k=>u.searchParams.has(k)&&(u.searchParams.getAll(k).length!==1||u.searchParams.get(k)!==String(target.query[k]))))continue;
  const pages=u.searchParams.getAll('page');if(pages.length===0)continue;if(pages.length!==1||!/^\d+$/.test(pages[0]))return {ready:false,error:'PRODUCT_PAGE_LIMIT'};
  const n=Number(pages[0]);if(!Number.isSafeInteger(n)||n<1||n>cfg.max_pages)return {ready:false,error:'PRODUCT_PAGE_LIMIT'};
  last=Math.max(last,n);
 }
 const current=[...document.querySelectorAll(cfg.pagination_links)].filter(a=>a.getAttribute('aria-current')==='page');
 if(current.length===1&&/^\d+$/.test(text(current[0]))&&Number(text(current[0]))!==Number(target.page))return {ready:false,error:'PRODUCT_PAGE_REPEAT'};
 return {ready:rows.size>0||empty(),rows:[...rows.values()],last_page:last,empty:rows.size===0&&empty()};
}
if(kind==='product_detail'){
 const title=one(cfg.product_title),description=one(cfg.product_description),cities=one(cfg.city_select);
 if(!title||!text(title)||!description||!cities||cities.tagName!=='SELECT'||cities.disabled||cities.getAttribute('aria-busy')==='true')return {ready:false};
 const cityIds=[];
 for(const o of cities.options){const value=o.value.trim();if(!value)continue;if(!id(value))return {ready:false,error:'PRODUCT_CITY'};cityIds.push(value);}
 const images=new Map();
 for(const img of document.querySelectorAll(cfg.product_gallery_images)){
  const path=imagePath(img,target.product);if(path)images.set(path.split('/').pop(),path);
 }
 if(images.size>cfg.product_max_images)return {ready:false,error:'PRODUCT_IMAGE_LIMIT'};
 return {ready:true,name:text(title),description:plain(description),cities:[...new Set(cityIds)],images:[...images.values()]};
}
if(kind==='product_stock'){
 const citySelect=document.querySelectorAll(cfg.city_select);
 if(citySelect.length>1||(citySelect.length===1&&citySelect[0].value!==''&&citySelect[0].value!==target.city))return {ready:false,error:'PRODUCT_CITY_MISMATCH'};
 const tables=[...document.querySelectorAll(cfg.product_stock_table)].filter(t=>{
  const heads=[...t.querySelectorAll('tr:first-child th')].map(e=>text(e).toLowerCase());
  return heads.length>=4&&['где','упаковка','тип','цена'].every((v,i)=>heads[i]===v);
 });
 if(tables.length!==1)return {ready:false};
 const rows=[],emptyRows=[];let malformed=false;
 for(const tr of tables[0].querySelectorAll('tr')){
  if(tr.querySelector('th'))continue;
  const tds=[...tr.children].filter(e=>e.tagName==='TD');if(tds.length===0)continue;
  if(tds.length===1&&tds[0].hasAttribute('colspan')){emptyRows.push(/^ничего не найдено[.!]?$/iu.test(text(tds[0])));continue;}
  if(tds.length<4){malformed=true;continue;}
  const where=tds[0],spans=[...where.children].filter(e=>e.tagName==='SPAN');
  if(spans.length<1||spans.length>2){malformed=true;continue;}
  const note=where.querySelector(cfg.product_stock_note),price=[...tds[3].children].filter(e=>e.tagName==='SPAN'&&!e.classList.contains('line-through'));
  if(price.length!==1){malformed=true;continue;}
  rows.push({city_name:text(spans[0]),district_name:spans.length===2?text(spans[1]):'',note:note?plain(note):'',package:text(tds[1]),fulfillment:text(tds[2]),price:text(price[0])});
 }
 if(malformed||emptyRows.some(x=>!x)||(rows.length&&emptyRows.length))return {ready:false,error:'PRODUCT_STOCK_STRUCTURE'};
 return {ready:rows.length>0||emptyRows.length===1,rows,empty:rows.length===0&&emptyRows.length===1};
}
return {ready:false,error:'PRODUCT_STAGE'};
