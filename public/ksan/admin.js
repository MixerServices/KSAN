/* Лёгкие выборки по названиям. Никакой загрузки полного справочника в браузер. */
'use strict';
(() => {
  // A removed file or failed media response should not leave a broken-image icon.
  for (const img of document.querySelectorAll('img[data-local-logo]')) {
    const fallback=()=>{if(img.dataset.logoFallback)return;img.dataset.logoFallback='1';img.src='/ksan/no-image.svg';};
    img.addEventListener('error',fallback);
    if(img.complete&&img.naturalWidth===0)fallback();
  }
  // На телефоне меню занимает одну строку; без JavaScript все разделы остаются доступны.
  const navigation=document.querySelector('.navigation-shell');
  if(navigation&&window.matchMedia('(max-width:800px)').matches)navigation.open=false;
  const widgets = [...document.querySelectorAll('[data-choice]')];
  const contextOf = (el) => {
    const form = el.closest('form'); const out = {};
    if (!form) return out;
    for (const key of ['platform_id','seller_id','card_id','product_id','variant_id','offer_id','country_code','city_id','platform_city_id','target_type']) {
      const field = form.elements.namedItem(key);
      if (field && typeof field.value === 'string' && field.value) out[key] = field.value;
    }
    return out;
  };
  for (const box of widgets) {
    const search = box.querySelector('.choice-search'); const select = box.querySelector('select');
    const more = box.querySelector('.choice-more'); const status = box.querySelector('.choice-state');
    let controller; let timer; let page = 1; let sequence = 0;
    let list;
    const renderMultiple = () => {
      if (!select.multiple) return;
      if (!list) { list=document.createElement('div'); list.className='choice-list'; select.after(list); select.hidden=true; }
      list.replaceChildren();
      for (const option of select.options) {
        const label=document.createElement('label'); const check=document.createElement('input'); const text=document.createElement('span');
        check.type='checkbox'; check.checked=option.selected; text.textContent=option.textContent;
        check.addEventListener('change',()=>{option.selected=check.checked;select.dispatchEvent(new Event('change',{bubbles:true}));});
        label.append(check,text);list.append(label);
      }
    };
    renderMultiple();
    box.loadChoices = async (append = false, clearSelection = false) => {
      clearTimeout(timer); if (controller) controller.abort(); controller=new AbortController(); const ticket=++sequence;
      if (!append) page=1;
      const url=new URL(box.dataset.url,document.baseURI); url.searchParams.set('q',search.value);url.searchParams.set('page',String(page));
      for (const [k,v] of Object.entries(contextOf(box)))url.searchParams.set(`context[${k}]`,v);
      if(clearSelection){for(const opt of select.options)opt.selected=false;}
      status.textContent=document.documentElement.lang==='ru'?'Ищу…':'Searching…';
      try {
        const response=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'},signal:controller.signal});
        if(!response.ok)throw new Error('lookup');const data=await response.json();if(ticket!==sequence)return;
        const kept=append?[...select.options]:[...select.options].filter(o=>o.selected||o.value==='');
        select.replaceChildren(...kept);
        const known=new Set([...select.options].map(o=>o.value));
        for(const item of data.items||[]){if(!known.has(String(item.value))){const option=new Option(item.label,String(item.value));select.add(option);known.add(option.value);}}
        more.hidden=!data.more; status.textContent=(data.items||[]).length?'':(document.documentElement.lang==='ru'?'Ничего не найдено':'No matches');
        renderMultiple();
      } catch(error){if(error.name!=='AbortError')status.textContent=document.documentElement.lang==='ru'?'Не удалось загрузить список. Повторите поиск.':'Could not load choices. Try again.';}
    };
    search.addEventListener('input',()=>{clearTimeout(timer);timer=setTimeout(()=>box.loadChoices(),280);});
    more.addEventListener('click',()=>{page++;box.loadChoices(true);});
  }
  const depends = {
    platform_id:['card_id','platform_city_id','_platform_categories','parent_id'],
    card_id:['_platform_categories'], product_id:['variant_id'],
    country_code:['city_id'], city_id:['district_id'], platform_city_id:['platform_district_id','district_id'],target_type:['target_id']
  };
  document.addEventListener('change',event=>{
    const targets=depends[event.target.name];if(!targets)return;
    for(const box of widgets)if(box.closest('form')===event.target.closest('form')&&targets.includes(box.dataset.field))box.loadChoices(false,true);
  });
  // Confirmation belongs to submission, not just a pointer click (Enter/requestSubmit too).
  document.addEventListener('submit',event=>{
    if(event.defaultPrevented)return;
    const form=event.target,button=event.submitter;
    const fallback=!button?form.querySelector('button[data-confirm]:not([type="button"]),input[type="submit"][data-confirm]'):null;
    const text=button?.dataset.confirm||form.dataset.confirm||fallback?.dataset.confirm;
    if(text&&!window.confirm(text)){event.preventDefault();return;}
    if(form.matches('[data-submit-once]')){
      if(form.dataset.submitting){event.preventDefault();return;}
      form.dataset.submitting='1';form.setAttribute('aria-busy','true');
      // Do not disable the submitter: its name/value must reach the server.
    }
  });
  document.addEventListener('click',event=>{
    const control=event.target.closest('[data-confirm]');
    if(control&&(!control.form||control.type==='button')&&!window.confirm(control.dataset.confirm))event.preventDefault();
  });
  const resetSubmissions=()=>document.querySelectorAll('[data-submit-once]').forEach(form=>{delete form.dataset.submitting;form.removeAttribute('aria-busy');});
  window.addEventListener('pageshow',resetSubmissions);
  document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-copy-command]');if(!button)return;
    const code=button.closest('.command-line')?.querySelector('code');if(!code)return;
    const label=button.textContent;
    try{if(!navigator.clipboard?.writeText)throw new Error('clipboard');await navigator.clipboard.writeText(code.textContent.trim());button.textContent='Скопировано';}
    catch(_){const range=document.createRange();range.selectNodeContents(code);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range);button.textContent='Выделено: Ctrl+C';}
    setTimeout(()=>{button.textContent=label;},2200);
  });
  // Anchor navigation must open a collapsed section; it remains native without JavaScript.
  const revealAnchor=()=>{
    let id;try{id=decodeURIComponent(location.hash.slice(1));}catch(_){return;}if(!id)return;
    const target=document.getElementById(id);if(!target)return;
    let node=target;while(node){if(node.tagName==='DETAILS')node.open=true;node=node.parentElement;}
  };
  window.addEventListener('hashchange',revealAnchor);try{revealAnchor();}catch(_){}

})();

// Настройки: секреты никогда не сохраняются в localStorage/sessionStorage.
document.querySelectorAll('[data-setting]').forEach((row)=>{
 const value=row.querySelector('[data-setting-value]'),action=row.querySelector('[data-setting-action]');
 value?.addEventListener('input',()=>{action.value='set';});
 value?.addEventListener('change',()=>{action.value='set';});
});

(function(){'use strict';var f=document.getElementById('admin-ai-form');if(!f)return;
 document.addEventListener('click',function(e){var b=e.target.closest('[data-reuse-file]');if(!b)return;e.preventDefault();f.querySelector('[name="reuse_file"]').value=b.dataset.reuseFile;var label=document.getElementById('reuse-file-label');label.hidden=false;label.textContent='Прикреплён: '+b.dataset.reuseName;document.getElementById('clear-reuse-file').hidden=false;f.scrollIntoView({behavior:'smooth'});f.querySelector('textarea').focus();});
 document.getElementById('clear-reuse-file').addEventListener('click',function(){f.querySelector('[name="reuse_file"]').value='';this.hidden=true;document.getElementById('reuse-file-label').hidden=true;});
 f.addEventListener('submit',function(){f.querySelector('[type="submit"]').disabled=true;f.querySelector('.workspace-wait').hidden=false;});
})();

/* Short operations run in a durable server queue; polling never holds the session. */
(function(){'use strict';var section=document.querySelector('[data-balances-url]');if(!section||!window.fetch)return;
 const cards=section.querySelector('[data-balance-cards]'),note=section.querySelector('[data-balance-note]');let busy=false;
 async function enqueue(provider,automatic){
   const body=new URLSearchParams({_token:section.dataset.csrf,automatic:automatic?'1':'0'});if(provider)body.set('provider',provider);
   const response=await fetch(section.dataset.balancesUrl,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'},body});
   if(!response.ok)throw Error('queue');const job=await response.json();note.textContent='Задание в очереди. Можно продолжать работу.';
   for(let i=0;i<60;i++){
     await new Promise(r=>setTimeout(r,2000));if(document.hidden)continue;
     const state=await fetch(job.status_url,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}});if(!state.ok)throw Error('status');const data=await state.json();
     if(data.html)cards.innerHTML=data.html;
     if(['done','failed','cancelled'].includes(data.status)){note.textContent=data.status==='done'?'Балансы обновлены.':'Проверка не завершена. Сохранённые значения остаются доступными.';return;}
   }
   note.textContent='Задание продолжает выполняться. Состояние доступно в разделе «Фоновые задачи».';
 }
 section.addEventListener('submit',async event=>{const form=event.target.closest('form');if(!form||form.action!==new URL(section.dataset.balancesUrl,location.href).href)return;event.preventDefault();if(busy)return;busy=true;try{await enqueue(form.querySelector('[name="provider"]')?.value,false);}catch(_){note.textContent='Не удалось получить состояние. Проверьте раздел «Фоновые задачи».';}finally{busy=false;}});
 if(cards.querySelector('[data-due="1"]')&&!document.hidden){busy=true;enqueue(null,true).catch(()=>{note.textContent='Обновление недоступно. Проверьте фонового исполнителя.';}).finally(()=>{busy=false;});}
})();

(() => {
  for (const form of document.querySelectorAll('[data-bulk-form]')) {
    const boxes=Array.from(document.querySelectorAll('input[data-bulk-item]')).filter(b=>b.form===form);
    const all=form.querySelector('[data-select-page]'),counter=form.querySelector('[data-selected-count]');
    const confirmation=form.querySelector('.bulk-confirm');
    if(confirmation){
      const mode=()=>{
        confirmation.hidden=form.elements.action.value!=='delete';
        if(confirmation.hidden)form.elements.confirm.value='';
      };
      form.elements.action.addEventListener('change',mode);mode();
    }
    const update=()=>{const n=boxes.filter(b=>b.checked).length;counter.textContent='Выбрано: '+n;all.checked=boxes.length>0&&n===boxes.length;all.indeterminate=n>0&&n<boxes.length;};
    all.addEventListener('change',()=>{for(const b of boxes)b.checked=all.checked;update();});
    for(const b of boxes)b.addEventListener('change',update);
    form.addEventListener('submit',event=>{if(!boxes.some(b=>b.checked)){event.preventDefault();counter.textContent='Сначала выберите записи.';return;}
      if(form.elements.action.value==='delete'&&form.elements.confirm.value!=='DELETE'){
        event.preventDefault();counter.textContent='Для удаления введите DELETE.';form.elements.confirm.focus();return;
      }
      if(form.elements.action.value==='delete'&&!window.confirm('Удалить выбранные записи? Это действие необратимо.')){event.preventDefault();return;}
    });update();
  }
})();

/* Local navigation filtering never sends administrative queries to the public assistant. */

(function(){
 'use strict';var labels={queued:'В очереди',running:'Выполняется',done:'Готово',failed:'Ошибка',cancelled:'Отменено'};
 document.querySelectorAll('[data-operation-url]').forEach(function(row){
  var attempts=0;async function tick(){if(!['queued','running'].includes(row.dataset.operationStatus))return;if(document.hidden){setTimeout(tick,4000);return;}
   if(++attempts>300){row.querySelector('[data-operation-result]').textContent='Автообновление остановлено. Обновите страницу для проверки результата.';return;}
   try{var response=await fetch(row.dataset.operationUrl,{headers:{'Accept':'application/json'},credentials:'same-origin'});if(!response.ok)throw new Error('status');var job=await response.json();if(!labels[job.status])throw new Error('status');row.dataset.operationStatus=job.status;row.querySelector('[data-operation-label]').textContent=labels[job.status];row.querySelector('[data-operation-result]').textContent=job.result||(job.status==='failed'?'Проверка не завершена. Посмотрите журнал исполнителя.':'');if(job.status!=='queued'){var form=row.querySelector('form');if(form)form.remove();}}
   catch(e){row.querySelector('[data-operation-result]').textContent='Связь прервалась. Проверим состояние ещё раз.';}setTimeout(tick,3000);
  }if(['queued','running'].includes(row.dataset.operationStatus))setTimeout(tick,1500);
 });
})();

// Search titles and hints only. No account data or field values are indexed.
(() => {
  const clean = text => text.trim().toLocaleLowerCase().replaceAll('ё','е');
  const matches = (text,q) => q.split(/\s+/).every(word => clean(text).includes(word));
  const menu = document.querySelector('.navigation-shell');
  for (const [selector,groupSelector,itemSelector] of [
    ['[data-nav-search]','[data-nav-group]','.nav-link'],
    ['[data-map-search]','[data-map-group]','[data-map-item]']
  ]) {
    const input=document.querySelector(selector);
    if(!input) continue;
    const groups=[...document.querySelectorAll(groupSelector)];
    const note=document.createElement('small');
    note.setAttribute('role','status');
    input.closest('label').after(note);
    let initial;
    input.addEventListener('input',()=>{
      const q=clean(input.value);
      if(q&&!initial) initial=new Map([...document.querySelectorAll('.nav-section,.nav-branch')].map(el=>[el,el.open]));
      let total=0;
      for(const group of groups){
        let count=0;
        for(const link of group.querySelectorAll(itemSelector)){
          const heading=group.querySelector('summary,h2')?.textContent||'';
          link.hidden=!!q&&!matches(heading+' '+link.textContent+' '+link.title,q);
          if(!link.hidden) count++;
        }
        total+=count;
        group.hidden=!count;
        if(q&&count&&group.tagName==='DETAILS')group.open=true;
        for(const sub of group.querySelectorAll('.nav-branch')){
          sub.hidden=!sub.querySelector('.nav-link:not([hidden])');
          if(q&&!sub.hidden)sub.open=true;
        }
      }
      if(!q&&initial){initial.forEach((open,el)=>el.open=open); initial=null;}
      note.textContent=q?(total?'Найдено · '+total:'Совпадений нет. Попробуйте другое слово.'):'';
      note.hidden=!q;
    });
    input.addEventListener('keydown',event=>{
      if(event.key==='Enter'){
        const hit=document.querySelector(groupSelector+' '+itemSelector+':not([hidden])');
        if(input.value.trim()&&hit){event.preventDefault();hit.click();}
      }
    });
  }
  if(menu){
    const small=matchMedia('(max-width:800px)');
    small.addEventListener('change',()=>menu.open=!small.matches);
    document.addEventListener('keydown',e=>{
      if(e.key==='/'&&!e.ctrlKey&&!e.metaKey&&!e.altKey&&!e.target.closest('input,textarea,select,[contenteditable]')){
        e.preventDefault();menu.open=true;menu.querySelector('input').focus();
      }
    });
  }
  const settings=document.querySelector('[data-system-settings]');
  const tools=document.querySelector('.setting-tools');
  if(settings&&tools){
    tools.hidden=false;
    const search=tools.querySelector('[data-find-setting]');
    const only=tools.querySelector('[data-show-changes]');
    const groups=[...settings.querySelectorAll('[data-settings-group]')];
    const tabs=[...document.querySelectorAll('a[href^="#settings-"]')];
    const summary=tools.querySelector('[data-change-count]');
    const target=document.getElementById(location.hash.slice(1));
    let selected=target?.closest('[data-settings-group]')||groups[0];
    const selector=document.createElement('select');
    selector.className='setting-picker';
    selector.setAttribute('aria-label','Раздел настроек');
    selector.add(new Option('Все разделы',''));
    for(const tab of tabs)selector.add(new Option(tab.textContent,tab.hash.slice(1)));
    tabs[0]?.parentElement.before(selector);
    const index=new Map();
    for(const field of settings.querySelectorAll('[data-setting]')){
      const group=field.closest('[data-settings-group]');
      const heading=group.querySelector('h2').firstChild.textContent+' '+(tabs.find(tab=>tab.hash==='#'+group.id)?.textContent||'');
      index.set(field,heading+' '+field.querySelector('.setting-caption').textContent+' '+field.querySelector('code').textContent);
    }
    function refresh(){
      let total=0,changed=0;
      const q=clean(search.value);
      for(const group of groups){
        let shown=0;
        for(const field of group.querySelectorAll('[data-setting]')){
          const dirty=field.querySelector('[data-setting-action]').value!=='keep';
          field.classList.toggle('changed',dirty);
          if(dirty)changed++;
          const title=index.get(field);
          field.hidden=(only.checked&&!dirty)||!matches(title,q);
          if(!field.hidden)shown++;
        }
        group.hidden=!shown||!!(selected&&selected!==group&&!q&&!only.checked);
        if(!group.hidden)total+=shown;
      }
      selector.value=selected&&!q&&!only.checked?selected.id:'';
      for(const tab of tabs){
        const current=!!selector.value&&tab.hash==='#'+selector.value;
        tab.toggleAttribute('data-current',current);
        if(current)tab.setAttribute('aria-current','location');else tab.removeAttribute('aria-current');
      }
      summary.textContent=(total?'Показано · '+total:'Ничего не найдено')+'  /  Изменено · '+changed;
    }
    function show(group){selected=group;search.value='';only.checked=false;refresh();}
    function selectGroup(id){
      show(document.getElementById(id));
      history.replaceState(null,'',location.pathname+location.search+(id?'#'+id:''));
    }
    selector.addEventListener('change',()=>selectGroup(selector.value));
    tools.querySelector('[data-show-all]').onclick=()=>selectGroup('');
    tabs.forEach(tab=>tab.addEventListener('click',e=>{
      e.preventDefault();selectGroup(tab.hash.slice(1));
    }));
    window.addEventListener('hashchange',()=>{const group=groups.find(g=>'#'+g.id===location.hash);if(group)show(group);});
    tools.oninput=refresh;
    settings.addEventListener('change',refresh);
    settings.addEventListener('input',e=>{if(e.target.matches('[data-setting-value]'))refresh();});
    settings.addEventListener('invalid',()=>show(null),true);
    refresh();
    if(target?.matches('[data-setting-value]'))target.focus();
  }
  // An index keeps the original section order even on complex marketplace cards.
  const form=document.querySelector('[data-record-form]');
  if(form){
    const headings=[...form.querySelectorAll('[data-section],.parser-settings>legend')];
    if(headings.length>2){
      const nav=document.createElement('nav');
      nav.className='jump';nav.setAttribute('aria-label','Поля карточки');
      headings.forEach((h,i)=>{
        if(!h.id)h.id='entry-section-'+i;
        const a=document.createElement('a');a.href='#'+h.id;a.textContent=h.textContent.trim();
        nav.append(a);
      });
      form.before(nav);
    }
    const note=form.querySelector('[data-save-state]');
    form.addEventListener('input',e=>{if(note&&e.target.name)note.textContent='Изменения не сохранены';});
  }
  document.addEventListener('invalid',e=>{
    let node=e.target.parentElement;
    while(node){if(node.tagName==='DETAILS')node.open=true;node=node.parentElement;}
  },true);
  for(const editor of document.querySelectorAll('main form')){
    if(!editor.matches('[data-record-form],[data-system-settings]')&&!editor.querySelector('.vexa-text-row'))continue;
    const warn=e=>{e.preventDefault();e.returnValue='';};
    editor.addEventListener('input',e=>{
      if(e.target.name)window.addEventListener('beforeunload',warn);
    });
    editor.addEventListener('submit',e=>queueMicrotask(()=>{
      if(!e.defaultPrevented)window.removeEventListener('beforeunload',warn);
    }));
  }
  for(const field of document.querySelectorAll('input[type=password]')){
    if(field.disabled||field.closest('fieldset[disabled]'))continue;
    const toggle=document.createElement('button');
    toggle.type='button';toggle.className='reveal';toggle.textContent='Показать';
    toggle.setAttribute('aria-pressed','false');
    toggle.onclick=()=>{
      const reveal=field.type==='password';
      field.type=reveal?'text':'password';
      toggle.textContent=reveal?'Скрыть':'Показать';toggle.setAttribute('aria-pressed',String(reveal));
    };
    if(!field.id)field.id='private-field-'+document.querySelectorAll('button.reveal').length;
    toggle.setAttribute('aria-controls',field.id);
    const wrapper=document.createElement('span');
    wrapper.className='password-input';
    field.before(wrapper);wrapper.append(field,toggle);
  }
})();


// Keep contextual links near the path and out of the primary actions.
(() => {
  const menu=document.querySelector('.context-nav');
  if(!menu)return;
  const path=document.querySelector('main > .trail,main > .breadcrumbs');
  if(path){
    const row=document.createElement('div');row.className='path-row';
    menu.before(row);row.append(path,menu);
  }
  document.addEventListener('click',event=>{if(!menu.contains(event.target))menu.open=false;});
  document.addEventListener('keydown',event=>{
    if(event.key==='Escape'&&menu.open){menu.open=false;menu.querySelector('summary').focus();}
  });
})();

// One dialog per page. Without dialog support the same help remains inline.
(() => {
  const help=document.createElement('dialog');
  if(typeof help.showModal!=='function'||!document.querySelector('[data-help],.field-help,.parser-settings'))return;
  help.className='explanation';
  help.id='ksan-explanation';
  const heading=document.createElement('h2'),copy=document.createElement('p'),close=document.createElement('button');
  heading.id='ksan-help-title';copy.id='ksan-help-copy';
  help.setAttribute('aria-labelledby',heading.id);
  help.setAttribute('aria-describedby',copy.id);
  close.type='button';close.setAttribute('aria-label','Закрыть подсказку');close.textContent='×';
  help.append(heading,copy,close);
  document.body.append(help);
  let source;
  function place(){
    if(!help.open||!source)return;
    const rect=source.getBoundingClientRect();
    const mobile=window.innerWidth<600, gutter=12, gap=10;
    const x=Math.max(gutter,Math.min(innerWidth-help.offsetWidth-gutter,rect.left+rect.width/2-help.offsetWidth/2));
    const below=rect.bottom+gap;
    const y=below+help.offsetHeight<=innerHeight-gutter?below:rect.top-help.offsetHeight-gap;
    help.style.left=(mobile?gutter:x)+'px';
    help.style.top=Math.max(gutter,Math.min(innerHeight-help.offsetHeight-gutter,mobile?innerHeight:y))+'px';
  }
  close.addEventListener('click',()=>help.close());
  help.addEventListener('click',event=>{
    if(event.target!==help)return;
    const r=help.getBoundingClientRect();
    if(event.clientX<r.left||event.clientX>r.right||event.clientY<r.top||event.clientY>r.bottom)help.close();
  });
  help.addEventListener('close',()=>{
    document.documentElement.classList.remove('showing-explanation');
    if(source){source.setAttribute('aria-expanded','false');source.focus({preventScroll:true});}
    source=null;
  });
  window.addEventListener('resize',place);
  function trigger(label,text){
    const button=document.createElement('button');
    button.type='button';button.className='help-trigger';button.textContent='?';
    button.setAttribute('aria-label','Подсказка: '+label);
    button.setAttribute('aria-haspopup','dialog');button.setAttribute('aria-controls',help.id);
    button.setAttribute('aria-expanded','false');
    button.addEventListener('click',()=>{
      source=button;heading.textContent=label;copy.textContent=text;
      source.setAttribute('aria-expanded','true');
      document.documentElement.classList.add('showing-explanation');
      help.showModal();place();
    });
    return button;
  }
  for(const note of document.querySelectorAll('small[data-help]')){
    if(note.textContent.trim())note.replaceWith(trigger(note.dataset.help,note.textContent.trim()));
  }
  // Existing field instructions stay available as accessible descriptions.
  let id=0;
  for(const note of document.querySelectorAll('.form-grid label > small.field-help,.parser-settings label > small:not([class])')){
    const label=note.parentElement,caption=label.querySelector(':scope > span:first-child');
    if(!caption||!note.textContent.trim()||label.closest('fieldset[disabled]'))continue;
    const box=document.createElement('div');
    box.className='guided-field'+(label.classList.contains('wide')?' wide':'');
    label.before(box);
    box.append(label,trigger(caption.textContent.trim(),note.textContent.trim()));
    note.id='ksan-field-hint-'+(++id);
    const input=label.querySelector('input:not([type=hidden]),textarea,select');
    if(input)input.setAttribute('aria-describedby',[input.getAttribute('aria-describedby'),note.id].filter(Boolean).join(' '));
    note.hidden=true;
  }
})();
