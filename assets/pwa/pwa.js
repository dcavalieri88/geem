/* PWA installabile + overlay caricamento.
   Nessun dato operativo viene letto, salvato o intercettato. */
(function(){
  'use strict';
  var script=document.currentScript;
  var appName=(script&&script.dataset.appName)||document.title.split('•')[0].trim()||'Applicazione';
  var base=new URL('./',window.location.href);
  // Se pwa.js è in assets/pwa/, risali alla root app; se caricato dalla root resta corretto.
  if(/\/assets\/pwa\/$/.test(base.pathname)) base=new URL('../../',base);
  function ensureHead(){
    if(!document.head.querySelector('link[rel="manifest"]')){
      var m=document.createElement('link');m.rel='manifest';m.href=new URL('manifest.webmanifest',base).href;document.head.appendChild(m);
    }
    if(!document.head.querySelector('meta[name="theme-color"]')){
      var t=document.createElement('meta');t.name='theme-color';t.content='#b2040f';document.head.appendChild(t);
    }
    if(!document.head.querySelector('link[rel="apple-touch-icon"]')){
      var a=document.createElement('link');a.rel='apple-touch-icon';a.href=new URL('assets/pwa/apple-touch-icon.png',base).href;document.head.appendChild(a);
    }
    var meta=document.createElement('meta');meta.name='mobile-web-app-capable';meta.content='yes';document.head.appendChild(meta);
    var apple=document.createElement('meta');apple.name='apple-mobile-web-app-capable';apple.content='yes';document.head.appendChild(apple);
    var title=document.createElement('meta');title.name='apple-mobile-web-app-title';title.content=appName;document.head.appendChild(title);
  }
  ensureHead();
  if('serviceWorker' in navigator){
    window.addEventListener('load',function(){
      navigator.serviceWorker.register(new URL('service-worker.js',base).href,{scope:base.pathname}).catch(function(){});
    });
  }
  // Overlay: creato subito, mostrato solo dopo breve attesa per evitare lampeggi.
  var overlay=document.createElement('div');
  overlay.className='pwa-loading';overlay.setAttribute('role','status');overlay.setAttribute('aria-live','polite');overlay.setAttribute('aria-hidden','true');
  overlay.innerHTML='<div class="pwa-loading-card"><img alt="" src="'+new URL('assets/pwa/icon-192.png',base).href+'"><strong></strong><div class="pwa-spinner" aria-hidden="true"></div><span>Caricamento in corso…</span></div>';
  overlay.querySelector('strong').textContent=appName;
  function mount(){if(document.body&&!overlay.isConnected)document.body.appendChild(overlay);}
  if(document.body)mount();else document.addEventListener('DOMContentLoaded',mount,{once:true});
  var showTimer=null,hideTimer=null,visibleSince=0;
  function show(delay){
    mount();clearTimeout(hideTimer);
    if(overlay.classList.contains('is-visible'))return;
    clearTimeout(showTimer);
    showTimer=setTimeout(function(){overlay.classList.add('is-visible');overlay.setAttribute('aria-hidden','false');visibleSince=Date.now();},delay==null?180:delay);
  }
  function hide(){
    clearTimeout(showTimer);
    var wait=visibleSince?Math.max(0,320-(Date.now()-visibleSince)):0;
    clearTimeout(hideTimer);
    hideTimer=setTimeout(function(){overlay.classList.remove('is-visible');overlay.setAttribute('aria-hidden','true');visibleSince=0;},wait);
  }
  // Avvio PWA/pagina: se il parsing è lento, overlay dopo 180ms; sparisce a DOM pronto.
  if(document.readyState==='loading'){show(180);document.addEventListener('DOMContentLoaded',hide,{once:true});}
  window.addEventListener('pageshow',hide);
  window.addEventListener('load',hide);
  setTimeout(hide,12000); // mai bloccato
  function isDownloadOrExternal(a,url){
    if(a.hasAttribute('download')||a.hasAttribute('data-no-loading'))return true;
    if(a.target&&a.target!=='_self')return true;
    if(url.origin!==window.location.origin)return true;
    if(!url.pathname.startsWith(base.pathname))return true;
    if(/\.(?:pdf|csv|xlsx?|zip|docx?|png|jpe?g)$/i.test(url.pathname))return true;
    if(/(?:export|allegato|download|stampa|pdf)/i.test(url.pathname+url.search))return true;
    if(/(?:[?&](?:download|preview)=1(?:&|$)|[?&](?:export|action)=(?:pdf|donazioni_pdf|pdf_triennale|export_pdf|csv|donazioni_csv|zip)(?:&|$))/i.test(url.search))return true;
    return false;
  }
  document.addEventListener('click',function(ev){
    if(ev.defaultPrevented||ev.button!==0||ev.metaKey||ev.ctrlKey||ev.shiftKey||ev.altKey)return;
    var a=ev.target.closest&&ev.target.closest('a[href]');if(!a)return;
    var href=a.getAttribute('href');if(!href||href.charAt(0)==='#'||/^(?:mailto:|tel:|javascript:)/i.test(href))return;
    var url;try{url=new URL(a.href,window.location.href);}catch(e){return;}
    if(url.href===window.location.href)return;
    if(isDownloadOrExternal(a,url))return;
    show(120);setTimeout(hide,15000);
  },true);
  document.addEventListener('submit',function(ev){
    var form=ev.target;
    if(!form||form.target&&form.target!=='_self')return;
    var action=form.getAttribute('action')||window.location.href;
    var url;try{url=new URL(action,window.location.href);}catch(e){return;}
    if(url.origin!==window.location.origin||!url.pathname.startsWith(base.pathname))return;
    if(/(?:export|allegato|download|stampa|pdf)/i.test(url.pathname+url.search))return;
    show(120);
    setTimeout(hide,15000);
  },true);

  // Stato connessione: avviso visibile solo offline, nessun dato operativo.
  var connection=document.createElement('div');
  connection.className='pwa-connection';connection.setAttribute('role','status');connection.setAttribute('aria-live','polite');connection.hidden=true;
  connection.textContent='Connessione non disponibile. I dati operativi non sono salvati sul dispositivo.';
  function mountConnection(){if(document.body&&!connection.isConnected)document.body.appendChild(connection);}
  function updateConnection(){mountConnection();connection.hidden=navigator.onLine;}
  if(document.body)updateConnection();else document.addEventListener('DOMContentLoaded',updateConnection,{once:true});
  window.addEventListener('online',updateConnection);window.addEventListener('offline',updateConnection);
  // Install prompt non invasivo.
  var deferred=null;
  var standalone=window.matchMedia('(display-mode: standalone)').matches||window.navigator.standalone===true;
  var dismissed=false;
  try{dismissed=sessionStorage.getItem('pwa-install-dismissed-'+base.pathname)==='1';}catch(e){}
  function banner(kind){
    if(standalone||dismissed||document.querySelector('.pwa-install'))return;
    var box=document.createElement('div');box.className='pwa-install';box.setAttribute('role','region');box.setAttribute('aria-label','Installa '+appName);
    var text=document.createElement('span');
    text.textContent=kind==='ios'?'Installa '+appName+': Condividi → Aggiungi a Home':'Installa '+appName+' sul dispositivo';
    var go=document.createElement('button');go.type='button';go.className='pwa-install-go';go.textContent=kind==='ios'?'Ho capito':'Installa';
    var close=document.createElement('button');close.type='button';close.className='pwa-install-close';close.textContent='×';close.setAttribute('aria-label','Chiudi avviso installazione');
    function dismiss(){box.remove();try{sessionStorage.setItem('pwa-install-dismissed-'+base.pathname,'1');}catch(e){}}
    close.addEventListener('click',dismiss);
    go.addEventListener('click',function(){
      if(kind==='ios'||!deferred){dismiss();return;}
      deferred.prompt();
      deferred.userChoice.finally(function(){deferred=null;dismiss();});
    });
    box.append(text,go,close);document.body.appendChild(box);
  }
  window.addEventListener('beforeinstallprompt',function(ev){ev.preventDefault();deferred=ev;banner('prompt');});
  window.addEventListener('appinstalled',function(){standalone=true;var b=document.querySelector('.pwa-install');if(b)b.remove();});
  var isIOS=/iphone|ipad|ipod/i.test(navigator.userAgent)||(navigator.platform==='MacIntel'&&navigator.maxTouchPoints>1);
  if(isIOS&&!standalone)window.addEventListener('load',function(){setTimeout(function(){banner('ios');},900);});
})();
