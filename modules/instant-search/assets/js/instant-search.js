(function(){
  'use strict';

  // Config injected by PHP via wp_localize_script. 'version' is used to decide
  // when to refresh the localStorage cache.
  var cfg = window.dhInstantSearch || {restUrl:'', version:'0', labels:{c:'City Listings', p:'Profiles', s:'States'}};
  // localStorage keys for client-side index caching.
  var INDEX_KEY = 'dhIS_data';
  var VERSION_KEY = 'dhIS_v';
  var LM_KEY = 'dhIS_lm';
  var indexCache = null; // { version: 'n', items: [...] }
  var revalidated = false;

  function normalize(str){
    if(!str) return '';
    var s = (''+str).normalize('NFD').replace(/[\u0300-\u036f]/g,'');
    s = s.toLowerCase();
    s = s.replace(/[^a-z0-9]+/g,' ');
    s = s.replace(/\s+/g,' ').trim();
    return s;
  }

  function debounce(fn, wait){
    var t; return function(){
      var ctx=this, args=arguments; clearTimeout(t);
      t=setTimeout(function(){ fn.apply(ctx,args); }, wait);
    };
  }

  function fetchIndex(lastModified){
    return fetch(cfg.restUrl, {credentials:'omit'})
      .then(function(r){
        if(!lastModified) lastModified = r.headers.get('last-modified');
        return r.json();
      })
      .then(function(data){
        indexCache = data;
        try{
          localStorage.setItem(VERSION_KEY, String(data.version||cfg.version||'1'));
          localStorage.setItem(INDEX_KEY, JSON.stringify(data));
          if(lastModified) localStorage.setItem(LM_KEY, lastModified);
        }catch(e){}
        return indexCache;
      });
  }

  // Page HTML is cached far longer than the index, so cfg.version can name an
  // index that has since been rebuilt. Serve the localStorage copy right away,
  // then check the file's Last-Modified once per page load and refetch if it moved.
  function revalidateIndex(){
    if(revalidated) return;
    revalidated = true;
    var lm = null;
    try{ lm = localStorage.getItem(LM_KEY); }catch(e){}
    fetch(cfg.restUrl, {method:'HEAD', credentials:'omit'})
      .then(function(r){
        var cur = r.headers.get('last-modified');
        if(cur && lm && cur === lm) return null;
        return fetchIndex(cur);
      })
      .catch(function(){});
  }

  function loadIndex(){
    if(indexCache) return Promise.resolve(indexCache);
    try{
      var lv = localStorage.getItem(VERSION_KEY);
      var ld = localStorage.getItem(INDEX_KEY);
      if(lv && ld && lv === String(cfg.version)){
        var cached = JSON.parse(ld);
        if(cached && cached.items){
          indexCache = cached;
          revalidateIndex();
          return Promise.resolve(indexCache);
        }
      }
    }catch(e){}

    revalidated = true;
    return fetchIndex(null);
  }

  function rankItems(items, queryTokens){
    // scoring: 0 startsWith(full query), 1 all tokens at word-start, 2 all tokens contained; else exclude
    var fullQ = queryTokens.join(' ');
    return items.map(function(it){
      var n = it.n;
      var score;
      if(n.indexOf(fullQ) === 0){
        score = 0;
      } else {
        var allWordStart = queryTokens.every(function(tok){
          return (n.indexOf(tok) === 0) || (n.indexOf(' '+tok) !== -1);
        });
        if(allWordStart){
          score = 1;
        } else {
          var allContain = queryTokens.every(function(tok){ return n.indexOf(tok) !== -1; });
          if(allContain){ score = 2; } else { score = 99; }
        }
      }
      // modest ZIP boost: if query contains numeric tokens, slightly improve items whose it.z matches
      if(score !== 99 && it && it.z){
        var boost = 0; // subtract from score (cap at 0)
        for(var i=0;i<queryTokens.length;i++){
          var tok = queryTokens[i];
          if(/^\d{5}$/.test(tok) && tok === it.z){ boost = Math.max(boost, 0.25); }
          else if(/^\d{3,4}$/.test(tok) && it.z.indexOf(tok) === 0){ boost = Math.max(boost, 0.10); }
        }
        if(boost > 0){ score = Math.max(0, score - boost); }
      }
      return {it: it, score: score};
    }).filter(function(r){ return r.score !== 99; })
      .sort(function(a,b){
        if(a.score !== b.score) return a.score - b.score;
        // tie-breaker: shorter title length, then alpha
        var ta = a.it.t.length, tb = b.it.t.length;
        if(ta !== tb) return ta - tb;
        return a.it.t.localeCompare(b.it.t);
      });
  }

  function groupAndLimit(ranked, limit, capsOverride){
    // Per-type caps (client-side). Adjust if you want different mix per group.
    var caps = capsOverride || {c:8, p:3, s:1};
    var used = new Set();
    var groups = {c:[], p:[], s:[]};
    ranked.forEach(function(r){
      var y = r.it.y; if(!groups[y]) groups[y] = [];
      groups[y].push(r);
    });

    var ordered = [];
    ['c','s','p'].forEach(function(y){
      var cap = caps[y] || 0;
      for(var i=0;i<groups[y].length && ordered.length<limit && i<cap;i++){
        var id = groups[y][i].it.i; used.add(id); ordered.push(groups[y][i]);
      }
    });

    if(ordered.length < limit){
      ranked.forEach(function(r){
        if(ordered.length>=limit) return;
        if(used.has(r.it.i)) return;
        ordered.push(r);
      });
    }

    return ordered.map(function(r){ return r.it; });
  }

  function renderResults(state){
    var panel = state.panel;
    panel.innerHTML = '';
    var results = state.results;
    if(!results || !results.length){ state.root.setAttribute('aria-expanded','false'); return; }

    // Group with headings
    var byType = {c:[], p:[], s:[]};
    results.forEach(function(it){ if(!byType[it.y]) byType[it.y]=[]; byType[it.y].push(it); });

    var idx = 0;
    ['c','s','p'].forEach(function(y){
      var arr = byType[y]; if(!arr || !arr.length) return;
      var labels = state.labels || cfg.labels || {};
      var h = document.createElement('div'); h.className='dhis-heading'; h.textContent = labels[y] || y;
      h.setAttribute('role','presentation');
      panel.appendChild(h);
      arr.forEach(function(it){
        var opt = document.createElement('a');
        opt.className = 'dhis-item';
        opt.setAttribute('role','option');
        var oid = state.root.id+'-opt-'+(idx++);
        opt.id = oid;
        // Convert relative URL to absolute if needed
        opt.href = it.u.startsWith('http') ? it.u : (window.location.origin + it.u);
        opt.dataset.url = it.u;
        opt.dataset.type = it.y;
        opt.textContent = it.t;
        // Immediate pressed feedback for touch/mouse before navigation
        var addTap = function(){ opt.classList.add('is-tapping'); };
        var removeTap = function(){ opt.classList.remove('is-tapping'); };
        opt.addEventListener('pointerdown', addTap, {passive:true});
        opt.addEventListener('pointerup', removeTap, {passive:true});
        opt.addEventListener('pointercancel', removeTap, {passive:true});
        opt.addEventListener('mouseleave', removeTap, {passive:true});
        // Fallbacks for older browsers
        opt.addEventListener('touchstart', addTap, {passive:true});
        opt.addEventListener('touchend', removeTap, {passive:true});
        opt.addEventListener('mousedown', addTap);
        opt.addEventListener('mouseup', removeTap);
        panel.appendChild(opt);
      });
    });

    state.activeIndex = -1;
    state.root.setAttribute('aria-expanded','true');
  }

  function updateActive(state, nextIndex){
    var options = state.panel.querySelectorAll('[role="option"]');
    if(!options.length) return;
    if(state.activeIndex >= 0 && state.activeIndex < options.length){
      options[state.activeIndex].classList.remove('is-active');
      options[state.activeIndex].setAttribute('aria-selected','false');
    }
    if(nextIndex < 0) nextIndex = options.length - 1;
    if(nextIndex >= options.length) nextIndex = 0;
    state.activeIndex = nextIndex;
    var active = options[state.activeIndex];
    active.classList.add('is-active');
    active.setAttribute('aria-selected','true');
    state.input.setAttribute('aria-activedescendant', active.id);
    // ensure into view
    var panelRect = state.panel.getBoundingClientRect();
    var aRect = active.getBoundingClientRect();
    if(aRect.top < panelRect.top) active.scrollIntoView({block:'nearest'});
    else if(aRect.bottom > panelRect.bottom) active.scrollIntoView({block:'nearest'});
  }

  function attach(el){
    var input = el.querySelector('.dhis-input');
    var panel = el.querySelector('.dhis-results');
    if(!input || !panel) return;

    // Read per-instance settings from data-* set by the PHP shortcode output
    var minChars = parseInt(input.dataset.minChars || '2', 10);
    var debounceMs = parseInt(input.dataset.debounce || '120', 10);
    var limit = parseInt(input.dataset.limit || '12', 10);
    var allowed = (input.dataset.postTypes || 'c,p,s').split(',').map(function(s){return s.trim();}).filter(Boolean);

    // Per-instance label overrides from container data attributes
    var rootDS = el.dataset || {};
    var labels = {
      c: rootDS.labelC && rootDS.labelC.trim() ? rootDS.labelC : (cfg.labels && cfg.labels.c) || 'City Listings',
      p: rootDS.labelP && rootDS.labelP.trim() ? rootDS.labelP : (cfg.labels && cfg.labels.p) || 'Profiles',
      s: rootDS.labelS && rootDS.labelS.trim() ? rootDS.labelS : (cfg.labels && cfg.labels.s) || 'States'
    };

    var state = {root: el, input: input, panel: panel, limit: limit, activeIndex: -1, results: [], labels: labels};

    // Saves what visitors look for (window.gdTrack, assets/js/ph-fit.js): each search once they stop
    // typing, with how many results it found, and the result they open. Text that could be an email
    // address or a phone number is never sent.
    var settle = 0, waiting = null, saved = {};
    function saveSearch(leaving){
      clearTimeout(settle);
      var s = waiting; waiting = null;
      if(!s || saved[s.term] || !window.gdTrack) return;
      if(s.term.indexOf('@') !== -1 || s.term.replace(/\D/g, '').length > 6) return;
      saved[s.term] = true;
      window.gdTrack('site_search', {search_term: s.term.slice(0, 100), results: s.results}, leaving === true);
    }
    function savePick(opt){
      saveSearch(true);
      if(opt && window.gdTrack) window.gdTrack('site_search_pick', {picked: opt.textContent.trim().slice(0, 100), picked_type: {c:'city', s:'state', p:'trainer'}[opt.dataset.type] || ''}, true);
    }
    panel.addEventListener('click', function(e){ var opt = e.target.closest('.dhis-item'); if(opt) savePick(opt); });
    input.addEventListener('blur', function(){ saveSearch(true); });
    input.addEventListener('input', function(){ clearTimeout(settle); waiting = null; });

    function runSearch(){
      var q = normalize(input.value);
      if(q.length < minChars){ panel.innerHTML=''; el.setAttribute('aria-expanded','false'); return; }
      var tokens = q.split(' ').filter(Boolean);
      loadIndex().then(function(idx){
        var items = idx.items.filter(function(it){ return allowed.indexOf(it.y) !== -1; });
        // ZIP fast path logic (configurable minimum digits up to 5)
        var ranked;
        var zipMin = parseInt((cfg && cfg.zipMinDigits) ? cfg.zipMinDigits : 3, 10);
        if(!(zipMin >= 1 && zipMin <= 5)) zipMin = 3;
        var isAllDigits = /^\d+$/.test(q);
        var isZipNumericRange = isAllDigits && q.length >= zipMin && q.length <= 5;

        if(/^\d{5}$/.test(q)){
          // Exact 5-digit fast path
          var exact = items.filter(function(it){ return it.z && it.z === q; });
          if(exact.length){ ranked = exact.map(function(it){ return {it: it, score: 0}; }); }
          else { ranked = rankItems(items, tokens); }
        } else if(isZipNumericRange){
          // Prefix 3-4 digit (or admin-selected 1-4) fast path
          var pref = items.filter(function(it){ return it.z && it.z.indexOf(q) === 0; });
          if(pref.length){ ranked = pref.map(function(it){ return {it: it, score: 0}; }); }
          else { ranked = rankItems(items, tokens); }
        } else {
          ranked = rankItems(items, tokens);
        }

        // Increase profile cap during numeric ZIP queries: fill up to limit with profiles
        var capsOverride = null;
        if(/^\d{5}$/.test(q) || isZipNumericRange){ capsOverride = {c:0, p:limit, s:0}; }

        state.results = groupAndLimit(ranked, limit, capsOverride);
        renderResults(state);
        clearTimeout(settle);
        waiting = {term: input.value.trim().toLowerCase().replace(/\s+/g, ' '), results: state.results.length};
        if(waiting.term.length < 3) waiting = null;
        else settle = setTimeout(saveSearch, 2500);
      });
    }

    var onInput = debounce(runSearch, debounceMs);

    input.addEventListener('input', onInput);
    input.addEventListener('focus', function(){ loadIndex(); });
    input.addEventListener('keydown', function(e){
      var key = e.key;
      if(key === 'ArrowDown'){
        e.preventDefault(); updateActive(state, state.activeIndex+1);
      } else if(key === 'ArrowUp'){
        e.preventDefault(); updateActive(state, state.activeIndex-1);
      } else if(key === 'Enter'){
        var options = panel.querySelectorAll('[role="option"]');
        if(options.length && state.activeIndex >=0){
          e.preventDefault(); savePick(options[state.activeIndex]); var url = options[state.activeIndex].dataset.url;
        window.location.href = url.startsWith('http') ? url : (window.location.origin + url);
        }
      } else if(key === 'Escape'){
        panel.innerHTML=''; el.setAttribute('aria-expanded','false'); input.setAttribute('aria-activedescendant','');
      }
    });

    // Close when clicking outside
    document.addEventListener('click', function(e){
      if(!el.contains(e.target)){
        panel.innerHTML=''; el.setAttribute('aria-expanded','false'); input.setAttribute('aria-activedescendant','');
      }
    });
  }

  function init(){
    var nodes = document.querySelectorAll('.dh-instant-search');
    nodes.forEach(attach);
  }

  if(document.readyState === 'loading'){
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
