/* Лёгкий интерфейс без сборки. Данные и HTML результата приходят только с сервера приложения. */
(function () {
  'use strict';
  var ui={};try{ui=JSON.parse(document.body.dataset.ui||'{}');}catch(_){}
  function tr(s){return ui[s]||s;}

  var form = document.getElementById('ask');
  var turns = document.getElementById('turns');
  var status = document.getElementById('status');
  // Every quick action preserves a draft and binds a selected marketplace only to this send.
  function submitQuestion(question, marketplaceRef) {
    if(!form)return false;
    var send=form.querySelector('[type="submit"]');if(send&&send.disabled)return false;
    var field=form.elements.message;
    if(field.value.trim()){
      var old=field.value,oldRef=form.elements.marketplace_ref?form.elements.marketplace_ref.value:'';
      var restore=document.createElement('button');restore.type='button';restore.className='restore-message quick-question-draft';restore.textContent=tr('Вернуть черновик');
      restore.addEventListener('click',function(){if(!field.value.trim()){
        field.value=old;if(form.elements.marketplace_ref)form.elements.marketplace_ref.value=oldRef;
        field.dispatchEvent(new Event('input',{bubbles:true}));field.focus();restore.remove();
      }});
      var previous=document.querySelector('.quick-question-draft');if(previous)previous.remove();form.parentNode.insertBefore(restore,form.nextSibling);
    }
    field.value=question;field.dispatchEvent(new Event('input',{bubbles:true}));
    if(form.elements.report_ref)form.elements.report_ref.value='';
    if(form.elements.marketplace_ref)form.elements.marketplace_ref.value=marketplaceRef||'';
    if(form.requestSubmit)form.requestSubmit();else form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
    return true;
  }
  document.addEventListener('click',function(event){
    var link=event.target.closest('[data-ask-mirrors],[data-ask-marketplace]');if(!link)return;
    // Keep native fallback navigation, open-in-new-tab and modified clicks intact.
    if(event.ctrlKey||event.metaKey||event.shiftKey||event.altKey||event.button!==0||!form)return;
    event.preventDefault();
    submitQuestion(link.dataset.askMarketplace||link.dataset.askMirrors,link.dataset.marketplaceRef||'');
  });
  document.addEventListener('click',function(event){
    var button=event.target.closest('[data-more-results]');if(!button||!form)return;
    event.preventDefault();submitQuestion(tr('Покажи ещё'),'');
  });
  // Images are always enabled, including old browsers with ksan.photos=0 and Save-Data.
  var imageFallback = '/ksan/no-image.svg';
  function photos(root) {
    (root || document).querySelectorAll('img[data-src]').forEach(function (img) {
      img.hidden = false;
      if (!img.dataset.fallbackWired) {
        img.dataset.fallbackWired = '1';
        img.addEventListener('error', function () {
          if (img.dataset.failed) { img.hidden = true; return; }
          img.dataset.failed = '1'; img.src = imageFallback;
        });
      }
      if (!img.hasAttribute('src')) img.src = img.dataset.src;
      // The load may have failed before the deferred script attached its listener.
      if (img.complete && !img.naturalWidth && !img.dataset.failed) { img.dataset.failed='1'; img.src=imageFallback; }
    });
  }
  photos();
  var resetForm=document.getElementById('new-dialog'), resetDialog=document.getElementById('reset-dialog');
  if (resetForm && resetDialog && typeof resetDialog.showModal==='function') {
    resetForm.addEventListener('submit',function(event){
      if(resetForm.elements.confirm.value==='1')return;
      event.preventDefault();if(!resetDialog.open){resetDialog.returnValue='';resetDialog.showModal();}
    });
    resetDialog.addEventListener('close',function(){
      if(resetDialog.returnValue==='confirm'){resetForm.elements.confirm.value='1';resetForm.submit();}
    });
  }
  // Only the redirect/detail controllers write statistics. This endpoint just reads current totals.
  var activityRequests = new Map();
  var activityPending = new Map();
  function countValue(value) {
    if (value === null || value === undefined || value === '') return null;
    var n = Number(value);
    return Number.isSafeInteger(n) && n >= 0 ? n : null;
  }
  function showActivity(key, views, clicks) {
    views = countValue(views); clicks = countValue(clicks);
    document.querySelectorAll('[data-activity-key]').forEach(function (node) {
      if (node.dataset.activityKey !== key) return;
      node.dataset.views = views === null ? '' : String(views);
      node.dataset.clicks = clicks === null ? '' : String(clicks);
      var v = node.querySelector('[data-views-value]'), c = node.querySelector('[data-clicks-value]');
      if (v) v.textContent = views === null ? '—' : String(views);
      if (c) c.textContent = clicks === null ? '—' : String(clicks);
    });
  }
  function syncActivity(root) {
    // Snapshot first: writing one row must not overwrite a fresher row before it is read.
    var values = new Map();
    (root || document).querySelectorAll('[data-activity-key]').forEach(function (node) {
      var key = node.dataset.activityKey, views = countValue(node.dataset.views), clicks = countValue(node.dataset.clicks);
      var old = values.get(key);
      if (old) {
        if (old.views !== null) views = views === null ? old.views : Math.max(old.views, views);
        if (old.clicks !== null) clicks = clicks === null ? old.clicks : Math.max(old.clicks, clicks);
      }
      values.set(key, { views: views, clicks: clicks });
    });
    values.forEach(function (value, key) { showActivity(key, value.views, value.clicks); });
  }
  function refreshActivity(node) {
    if (!node || !window.fetch) return;
    var key = node.dataset.activityKey, url = node.dataset.activityUrl;
    if (!key || !url) return;
    var sequence = (activityRequests.get(key) || 0) + 1;
    activityRequests.set(key, sequence);
    fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
      .then(function (response) { if (!response.ok) throw new Error(); return response.json(); })
      .then(function (value) {
        if (activityRequests.get(key) !== sequence || !Object.prototype.hasOwnProperty.call(value, 'views') || !Object.prototype.hasOwnProperty.call(value, 'clicks')) return;
        showActivity(key, value.views, value.clicks);
      }).catch(function () { /* Do not replace real counts with guessed zeroes on a network failure. */ });
  }
  function refreshOnReturn() {
    if (document.visibilityState === 'hidden') return;
    var nodes = new Map();
    activityPending.forEach(function (node, key) { if (document.contains(node)) nodes.set(key, node); else activityPending.delete(key); });
    document.querySelectorAll('details[open] [data-activity-key], .item-page [data-activity-key]').forEach(function (node) { nodes.set(node.dataset.activityKey, node); });
    Array.from(nodes.values()).slice(0, 20).forEach(refreshActivity);
  }
  window.addEventListener('focus', refreshOnReturn);
  document.addEventListener('visibilitychange', refreshOnReturn);
  window.addEventListener('pageshow', function (event) { if (event.persisted) refreshOnReturn(); });
  function followOutbound(event) {
    if (event.type === 'auxclick' && event.button !== 1) return;
    var link = event.target.closest('[data-outbound]');
    if (!link) return;
    var parent = link.closest('.mini, .full-detail'), node = parent && parent.querySelector('[data-activity-key]');
    if (!node) return;
    activityPending.set(node.dataset.activityKey, node);
    if (activityPending.size > 40) activityPending.delete(activityPending.keys().next().value);
    // Navigation remains native (including keyboard, Ctrl+click and middle click).
    // Reading totals cannot create a click and a popup blocked by the browser isn't a visit.
    [250, 1200, 3500].forEach(function (delay) { setTimeout(function () { refreshActivity(node); }, delay); });
  }
  document.addEventListener('click', followOutbound);
  document.addEventListener('auxclick', followOutbound);
  var conversation = document.getElementById('conversation');
  var chatViewport = document.body.classList.contains('ksan-chat') && conversation;
  function scrollHeight() { return chatViewport ? conversation.scrollHeight : document.documentElement.scrollHeight; }
  function nearBottom() { return chatViewport ? conversation.scrollTop + conversation.clientHeight >= conversation.scrollHeight - 160 : window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 200; }
  function moveScroll(top, smooth) { if(chatViewport) conversation.scrollTo({top:top,behavior:smooth?'smooth':'auto'}); else window.scrollTo({top:top,behavior:smooth?'smooth':'auto'}); }
  function jumpState() {
    if(!chatViewport)return;
    var top=document.querySelector('[data-chat-jump="top"]'),bottom=document.querySelector('[data-chat-jump="bottom"]');
    if(top)top.disabled=conversation.scrollTop<8;
    if(bottom)bottom.disabled=conversation.scrollTop+conversation.clientHeight>=conversation.scrollHeight-8;
  }
  document.querySelectorAll('[data-chat-jump]').forEach(function(button){button.addEventListener('click',function(){moveScroll(button.dataset.chatJump==='top'?0:scrollHeight(),!window.matchMedia('(prefers-reduced-motion: reduce)').matches);});});
  if(chatViewport){conversation.addEventListener('scroll',jumpState,{passive:true});
    if(window.ResizeObserver){var ro=new ResizeObserver(jumpState);ro.observe(conversation);if(turns)ro.observe(turns);}
    // Mobile keyboards can resize the visual viewport without changing 100dvh.
    if(window.visualViewport){var resizeViewport=function(){document.body.style.setProperty('--chat-height',window.visualViewport.height+'px');};window.visualViewport.addEventListener('resize',resizeViewport);resizeViewport();}
    jumpState();
  }
  function setStatus(text) {
    if(!status)return;status.replaceChildren();
    var label=document.createElement('span');label.className='status-text';label.textContent=busy?text.replace(/[.…]+\s*$/,''):text;status.appendChild(label);
    status.classList.toggle('is-thinking',!!text&&!!busy);
    if(text&&busy){var dots=document.createElement('span');dots.className='thinking-dots';dots.setAttribute('aria-hidden','true');for(var i=0;i<3;i++){var d=document.createElement('i');d.textContent='.';dots.appendChild(d);}status.appendChild(dots);}
  }
  function scrollBottom() { moveScroll(scrollHeight(),false); jumpState(); }
  function moreButtons() {
    var all = document.querySelectorAll('.turn');
    all.forEach(function (turn, i) { turn.querySelectorAll('[data-more-results]').forEach(function (button) { button.hidden = i !== all.length - 1; }); });
  }
  moreButtons();
  function limitTurns(older) {
    moreButtons();
    if (!turns) return;
    var nodes = turns.querySelectorAll('.turn');
    while (nodes.length > 40) { (older ? nodes[nodes.length - 1] : nodes[0]).remove(); nodes = turns.querySelectorAll('.turn'); }
    if (nodes.length) {
      var button = document.getElementById('older');
      if (button && nodes.length >= 40) { button.dataset.before = nodes[0].dataset.turnId; button.hidden = false; }
    }
    if (older) { var latest = document.getElementById('latest'); if (latest) latest.hidden = false; }
  }
  function wireDetails(root) {
    (root || document).querySelectorAll('details[data-detail-url]').forEach(function (box) {
      if (box.dataset.wired) return; box.dataset.wired = '1';
      box.addEventListener('toggle', function () {
        if (!box.open || box.dataset.loading || !window.fetch) return;
        if (box.dataset.loaded) { refreshActivity(box.querySelector('[data-activity-key]')); return; }
        box.dataset.loading = '1'; var body = box.querySelector('.detail-content'); body.setAttribute('aria-busy','true');
        body.textContent = tr('Загружаю сведения…');
        fetch(box.dataset.detailUrl, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Ksan-Fragment': '1' } })
          .then(function (r) { if (!r.ok) throw new Error(tr('Карточка больше не доступна или временно не загрузилась.')); return r.text(); })
          .then(function (html) { body.innerHTML = html; box.dataset.loaded = '1'; var link = box.querySelector('.fallback-link'); if (link) link.hidden = true; photos(box); syncActivity(body); wireDetails(body); })
          .catch(function () { body.textContent = tr('Не удалось открыть карточку. Попробуйте ещё раз.'); })
          .finally(function () { delete box.dataset.loading; body.removeAttribute('aria-busy'); });
      });
    });
  }
  wireDetails();
  document.addEventListener('click', function (e) {
    var example = e.target.closest('[data-example]');
    if (example && form) { form.elements.message.value = example.dataset.example; if(form.elements.marketplace_ref)form.elements.marketplace_ref.value=''; form.elements.message.focus(); }
    var source = e.target.closest('[data-open-ref]');
    if (source) {
      var parent = source.closest('.turn');
      if (parent) parent.querySelectorAll('details[data-ref]').forEach(function (box) {
        if (box.dataset.ref === source.dataset.openRef) { e.preventDefault(); box.open = true; box.scrollIntoView({ block: 'nearest' }); }
      });
    }
  });
  var older = document.getElementById('older');
  if (older && window.fetch) older.addEventListener('click', function () {
    var main = document.getElementById('conversation');
    if (!older.dataset.before) return; older.disabled = true;
    var beforeHeight = scrollHeight(), beforeTop = chatViewport ? conversation.scrollTop : window.scrollY;
    var url = main.dataset.historyUrl + '?thread=' + encodeURIComponent(main.dataset.thread) + '&before=' + encodeURIComponent(older.dataset.before);
    fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error(); return r.json(); })
      .then(function (r) { turns.insertAdjacentHTML('afterbegin', r.html); older.dataset.before = r.before || ''; older.hidden = !r.before; wireDetails(turns); photos(turns); syncActivity(turns); moveScroll(beforeTop + scrollHeight() - beforeHeight,false); limitTurns(true); jumpState(); })
      .catch(function () { setStatus(tr('Не удалось загрузить историю. Попробуйте ещё раз.')); })
      .finally(function () { older.disabled = false; });
  });
  // Без ReadableStream остаётся обычная POST-форма с переходом на обновлённую страницу.
  if (!form || !window.fetch || !window.TextDecoder || !window.ReadableStream) return;
  var busy = false, uncertainAttempt = null;
  function publicError(message) { var error = new Error(message); error.publicMessage = true; return error; }
  function nextId() {
    if (window.crypto && window.crypto.getRandomValues) {
      var a = new Uint8Array(16); crypto.getRandomValues(a);
      form.elements.request_id.value = Array.from(a).map(function (x) { return x.toString(16).padStart(2, '0'); }).join('');
    } else { form.elements.request_id.value = (Date.now().toString(16) + Math.random().toString(16).slice(2) + Math.random().toString(16).slice(2)).slice(0, 32).padEnd(32, '0'); }
  }
  form.elements.message.addEventListener('input',function(e){if(e.isTrusted&&form.elements.marketplace_ref)form.elements.marketplace_ref.value='';});
  form.elements.message.addEventListener('keydown', function (e) {
    if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (!busy) form.requestSubmit ? form.requestSubmit() : form.querySelector('button').click(); }
  });
  form.addEventListener('submit', async function (e) {
    e.preventDefault(); if (busy) return;
    var message = form.elements.message.value.trim(); if (!message) return;
    var reportRef = form.elements.report_ref ? form.elements.report_ref.value : '';
    var marketplaceRef = form.elements.marketplace_ref ? form.elements.marketplace_ref.value : '';
    if(uncertainAttempt && (uncertainAttempt.message!==message || uncertainAttempt.ref!==reportRef || uncertainAttempt.marketplaceRef!==marketplaceRef)){nextId();uncertainAttempt=null;}
    var payload=new FormData(form);payload.set('message',message);
    if(form.elements.marketplace_ref)form.elements.marketplace_ref.value='';
    // Capture the request before clearing. Do not clear a draft typed while the reply is streaming.
    form.elements.message.value='';form.elements.message.style.height='';
    busy = true; setStatus(tr('Разбираю смысл запроса')); form.querySelector('button[type=submit]').disabled = true;
    if(resetForm)resetForm.querySelector('button').disabled=true;
    var keepId = true; var done = false; var got = false; var buffer = '';
    var welcome = document.querySelector('.welcome'); if (welcome) welcome.hidden = true;
    var information = document.getElementById('information-page');
    if (information) { information.hidden=true; turns.hidden=false; var historyTools=document.querySelector('.history-tools');if(historyTools)historyTools.hidden=false; if(window.history.replaceState){try{window.history.replaceState(null,'',information.dataset.chatHome);}catch(_){}} }

    var pending = document.createElement('div'); pending.className = 'pending-message user-message'; pending.textContent = message; turns.appendChild(pending); scrollBottom();
    function eventBlock(block) {
      var name = ''; var data = [];
      block.split('\n').forEach(function (line) { if (line.indexOf('event:') === 0) name = line.slice(6).trim(); if (line.indexOf('data:') === 0) data.push(line.slice(5).trimStart()); });
      if (!data.length) return;
      var value = JSON.parse(data.join('\n'));
      if (name === 'status') setStatus(value.text || '');
      if (name === 'result') {
        if(value.ui)ui=value.ui;
        var follow = nearBottom(); pending.remove(); turns.insertAdjacentHTML('beforeend', value.html);
        wireDetails(turns); photos(turns); syncActivity(turns); limitTurns(false); got = true; keepId = false;
        document.dispatchEvent(new Event('ksan:result')); setStatus(''); if (follow) scrollBottom();
      }
      if (name === 'error') { keepId = false; throw publicError(value.message || tr('Поиск не завершён.')); }
      if (name === 'done') done = true;
    }
    try {
      var response = await fetch(form.action, { method: 'POST', credentials: 'same-origin', headers: { 'Accept': 'text/event-stream' }, body: payload });
      if (!response.ok) {
        keepId = false;
        if(response.status===409){
          var recovery=null;try{recovery=await response.json();}catch(_){}
          if(recovery&&recovery.code==='THREAD_EXPIRED'&&/^[a-f0-9]{32}$/.test(recovery.thread||'')){
            form.elements.thread.value=recovery.thread;if(conversation)conversation.dataset.thread=recovery.thread;
            if(older){older.dataset.before='';older.hidden=true;}
            var latest=document.getElementById('latest');if(latest)latest.hidden=true;
            // Clear the stale fragment, never replay an uncertain send or delete server-side history.
            turns.querySelectorAll('.turn').forEach(function(node){node.remove();});
            try{var address=new URL(window.location.href);address.searchParams.delete('thread');history.replaceState(null,'',address);}catch(_){}
            throw publicError(recovery.message||tr('Диалог уже закрыт. Новый диалог готов — отправьте сообщение ещё раз.'));
          }
        }
        throw publicError(response.status === 419 ? tr('Сессия обновилась. Перезагрузите страницу.') : tr('Не получилось завершить поиск. Попробуйте ещё раз чуть позже.'));
      }
      var reader = response.body.getReader(); var decoder = new TextDecoder();
      while (true) {
        var chunk = await reader.read(); if (chunk.done) break;
        buffer += decoder.decode(chunk.value, { stream: true }).replace(/\r\n/g, '\n');
        if (buffer.length > 600000) throw publicError(tr('Ответ не удалось показать. Попробуйте ещё раз.'));
        var index; while ((index = buffer.indexOf('\n\n')) !== -1) { var block = buffer.slice(0, index); buffer = buffer.slice(index + 2); eventBlock(block); }
      }
      if (!done && !got) throw publicError(tr('Соединение прервалось. Попробуйте отправить сообщение ещё раз.'));
    } catch (err) { setStatus(err.publicMessage ? err.message : tr('Не получилось завершить поиск. Попробуйте ещё раз чуть позже.')); }
    finally {
      if (!got) {
        pending.classList.add('message-failed');
        var restore=document.createElement('button');restore.type='button';restore.className='restore-message';restore.textContent=tr('Вернуть сообщение в поле');
        restore.addEventListener('click',function(){if(!form.elements.message.value.trim()){form.elements.message.value=message;if(form.elements.report_ref)form.elements.report_ref.value=reportRef;if(form.elements.marketplace_ref)form.elements.marketplace_ref.value=marketplaceRef;form.elements.message.dispatchEvent(new Event('input',{bubbles:true}));form.elements.message.focus();}});
        pending.appendChild(restore);
      }
      uncertainAttempt=keepId&&!got?{message:message,ref:reportRef,marketplaceRef:marketplaceRef}:null;
      if (!keepId) nextId(); busy = false; if(status){status.classList.remove('is-thinking');var dots=status.querySelector('.thinking-dots');if(dots)dots.remove();} form.querySelector('button[type=submit]').disabled = false;
      if(resetForm)resetForm.querySelector('button').disabled=false;
      document.dispatchEvent(new Event('ksan:request-settled'));
    }
  });
  // A footer link opens a new tab with one explicit, bounded question, not arbitrary query text.
  var autoQuestion=document.body.dataset.autoQuestion||'';
  if(autoQuestion){
    delete document.body.dataset.autoQuestion;
    try{var address=new URL(window.location.href);address.searchParams.delete('ask');history.replaceState(null,'',address);}catch(_){}
    form.elements.message.value=autoQuestion;
    if(form.requestSubmit)form.requestSubmit();else form.dispatchEvent(new Event('submit',{bubbles:true,cancelable:true}));
  } else if(turns&&turns.querySelector('.turn')) { scrollBottom(); }
})();

/* v18: connection health is not inferred from historical response mode. */
(function(){
 'use strict';var badge=document.getElementById('ai-connection'),form=document.getElementById('ask'),busy=false,timer;
 if(!form)return;
 var words={};try{words=JSON.parse(document.body.dataset.ui||'{}');}catch(_){}function translate(s){return words[s]||s;}
 function csrf(){return form.querySelector('[name="_token"]').value;}
 var latest=null;
 function show(s){if(!s||typeof s.label!=='string'||!['online','offline','local','unknown'].includes(s.state))throw Error('Invalid health response');latest=s;document.querySelectorAll('[data-ai-state]').forEach(function(node){node.textContent=s.label;node.dataset.state=s.state;});}
 document.addEventListener('ksan:result',function(){if(latest)show(latest);});
 if(window.MutationObserver){new MutationObserver(function(){if(latest)document.querySelectorAll('[data-ai-state]').forEach(function(node){if(node.dataset.state!==latest.state||node.textContent!==latest.label){node.textContent=latest.label;node.dataset.state=latest.state;}});}).observe(document.getElementById('turns'),{childList:true,subtree:true});}
 document.addEventListener('ksan:request-settled',function(){clearTimeout(timer);tick();});
 async function healthFetch(url,options,ms){var controller=window.AbortController?new AbortController():null;var cancel=controller?setTimeout(function(){controller.abort();},ms):null;if(controller)options.signal=controller.signal;try{return await fetch(url,options);}finally{if(cancel)clearTimeout(cancel);}}
 async function tick(){
  if(!badge||busy||document.hidden)return;busy=true;var delay=15000;
  try {
   var r=await healthFetch(badge.dataset.statusUrl,{credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json'}},10000);if(!r.ok)throw Error();
   var s=await r.json();show(s);delay=Math.max(10,Math.min(300,Number(s.poll_seconds)||15))*1000;
   if(s.can_probe===true){
    r=await healthFetch(badge.dataset.probeUrl,{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Accept':'application/json','X-CSRF-TOKEN':csrf()}},(Math.min(120,s.probe_timeout||45)+15)*1000);
    if(r.ok)show(await r.json());
   }
  }catch(_){show({state:'unknown',label:translate('Статус связи неизвестен')});}
  finally{busy=false;clearTimeout(timer);timer=setTimeout(tick,delay);}
 }
 document.addEventListener('visibilitychange',function(){if(!document.hidden){clearTimeout(timer);tick();}});
 window.addEventListener('online',function(){clearTimeout(timer);tick();});
 window.addEventListener('offline',function(){show({state:'offline',label:translate('Нет соединения')});});
 document.addEventListener('click',function(e){
  var report=e.target.closest('[data-report-ref]'),support=e.target.closest('[data-support-message]');
  if(!report&&!support)return;e.preventDefault();
  if(form.querySelector('[type="submit"]').disabled)return;
  var input=form.querySelector('[name="message"]'),ref=form.querySelector('[name="report_ref"]');
  if(form.elements.marketplace_ref)form.elements.marketplace_ref.value='';
  if(report){ref.value=report.dataset.reportRef;input.value=translate('Сообщить о проблеме с')+' «'+report.dataset.reportName+'»';input.focus();}
  else {input.value=support.dataset.supportMessage;ref.value='';}
  if(form.requestSubmit)form.requestSubmit();
 });
 // Clear report binding after FormData was captured by the original submit listener.
 form.addEventListener('submit',function(){setTimeout(function(){var r=form.querySelector('[name="report_ref"]');if(r)r.value='';},0);});
 tick();
})();
