(function () {
  'use strict';
  if (window.ksanLinksObserved) return;
  window.ksanLinksObserved = true;
  var seen = new Set(), pending = new Map(), timer = null;
  function flush() {
    timer = null;
    var batch = Array.from(pending.entries()).slice(0, 30);
    if (!batch.length) return;
    batch.forEach(function (x) { pending.delete(x[0]); });
    var token = document.querySelector('meta[name="csrf-token"]') || document.querySelector('input[name="_token"]');
    if (!token) return;
    fetch(batch[0][1], {method: 'POST', credentials: 'same-origin', headers: {'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':token.content || token.value}, body: JSON.stringify({uids:batch.map(function(x){return x[0];})})})
      .then(function(r){if (!r.ok) throw Error('stats');return r.json();})
      .then(function(data){Object.keys(data.links || {}).forEach(function(uid){
        if (!/^[a-f0-9]{32}$/.test(uid)) return;
        var count = data.links[uid] && data.links[uid].clicks;
        document.querySelectorAll('[data-link-uid="'+uid+'"] [data-link-clicks]').forEach(function(node){node.textContent=count === null ? '—' : Number(count || 0).toLocaleString();});
      });}).catch(function(){ /* Statistics never block navigation or the chat. */ });
    if (pending.size) timer = setTimeout(flush, 250);
  }
  function visible(node) {
    var uid=node.dataset.linkUid;
    if (!uid || seen.has(uid)) return;
    seen.add(uid);pending.set(uid,node.dataset.linkViewUrl);
    if (!timer) timer=setTimeout(flush,250);
  }
  var observer = 'IntersectionObserver' in window ? new IntersectionObserver(function(entries){entries.forEach(function(entry){if(entry.isIntersecting && entry.intersectionRatio >= .5){visible(entry.target);observer.unobserve(entry.target);}});},{threshold:[.5]}) : null;
  function scan(root) {
    (root || document).querySelectorAll('[data-link-uid]').forEach(function(node){
      if (node.dataset.observedLink) return;
      node.dataset.observedLink='1';
      if(observer)observer.observe(node); // No invented impressions in unsupported browsers.
    });
  }
  scan(document);
  new MutationObserver(function(records){records.forEach(function(record){record.addedNodes.forEach(function(node){if(node.nodeType===1){if(node.matches('[data-link-uid]')){if(observer)observer.observe(node);}scan(node);}});});}).observe(document.body,{childList:true,subtree:true});
})();
