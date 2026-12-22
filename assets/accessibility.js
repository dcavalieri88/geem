/* Miglioramenti accessibilità 2026-12-22: semantica e tastiera, nessuna logica applicativa. */
(function(){
  'use strict';
  var uid=0;
  function idFor(el,prefix){if(!el.id){uid+=1;el.id=prefix+'-'+uid;}return el.id;}
  function enhance(){
    document.querySelectorAll('.nav-links a.active,.nav-top-link.active,.nav-dropdown-panel a.active').forEach(function(a){a.setAttribute('aria-current','page');});
    document.querySelectorAll('i.bi,.icon-svg').forEach(function(i){i.setAttribute('aria-hidden','true');});
    document.querySelectorAll('label').forEach(function(label){
      if(label.htmlFor||label.querySelector('input,select,textarea'))return;
      var scope=label.parentElement; if(!scope)return;
      var control=scope.querySelector('input:not([type="hidden"]),select,textarea');
      if(control)label.htmlFor=idFor(control,'campo');
    });
    document.querySelectorAll('input[placeholder],textarea[placeholder]').forEach(function(el){
      if(!el.getAttribute('aria-label')&&!(el.id&&document.querySelector('label[for="'+el.id+'"]')))el.setAttribute('aria-label',el.getAttribute('placeholder'));
    });
    document.querySelectorAll('th').forEach(function(th){if(!th.getAttribute('scope'))th.setAttribute('scope','col');});
    document.querySelectorAll('.table-responsive,.table-wrap,.card-panel').forEach(function(box){
      if(box.querySelector('table')&&box.scrollWidth>box.clientWidth+4){
        box.setAttribute('tabindex','0');box.setAttribute('role','region');box.setAttribute('aria-label','Tabella scorrevole orizzontalmente');
      }
    });
    document.querySelectorAll('.modal-overlay').forEach(function(modal){
      modal.setAttribute('role','dialog');modal.setAttribute('aria-modal','true');
      var heading=modal.querySelector('h1,h2,h3');if(heading)modal.setAttribute('aria-labelledby',idFor(heading,'modale-titolo'));
      modal.querySelectorAll('.modal-close,.db-modal-close,.rend-modal-close').forEach(function(btn){
        if(!btn.getAttribute('aria-label'))btn.setAttribute('aria-label','Chiudi finestra');
      });
    });
    document.querySelectorAll('.cam-thumb,.audio-banner,.accordion-header').forEach(function(el){
      if(el.tagName==='BUTTON'||el.tagName==='A')return;
      el.setAttribute('tabindex','0');el.setAttribute('role','button');
      if(el.classList.contains('accordion-header'))el.setAttribute('aria-expanded','false');
      if(!el.getAttribute('aria-label')){
        var text=(el.textContent||'').trim().replace(/\s+/g,' ');
        el.setAttribute('aria-label',text||'Apri elemento');
      }
      el.addEventListener('keydown',function(ev){
        if(ev.key==='Enter'||ev.key===' '){ev.preventDefault();el.click();}
      });
      el.addEventListener('click',function(){
        if(el.classList.contains('accordion-header')){
          var panel=el.nextElementSibling;
          var open=panel&&(panel.classList.contains('open')||panel.style.display==='block');
          el.setAttribute('aria-expanded',open?'true':'false');
        }
      });
    });
  }
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',enhance);else enhance();
  document.addEventListener('keydown',function(ev){
    if(ev.key!=='Escape')return;
    document.querySelectorAll('.modal-overlay.active,.modal-overlay[style*="display: flex"],.modal-overlay[style*="display:flex"]').forEach(function(modal){
      var close=modal.querySelector('.modal-close,.db-modal-close,.rend-modal-close');if(close)close.click();
    });
  });
})();
