/* GEEM Hub PWA service worker.
   Sicurezza: cache solo asset statici pubblici in allowlist. Mai HTML autenticato,
   API/PHP, POST, export/PDF, allegati, login, sessioni o dati operativi. */
const CACHE='pwa-geemt-20261222-6';
const PRECACHE=["offline.html", "assets/pwa/pwa.css?v=20261222pwa3", "assets/pwa/pwa.js?v=20261222pwa3", "assets/pwa/icon-192.png", "assets/pwa/icon-512.png", "assets/pwa/icon-512-maskable.png", "assets/pwa/apple-touch-icon.png", "assets/geem.css?v=20261220multiorg1", "assets/multiorg.css?v=20261220multiorg2", "assets/comitato-autocomplete.css?v=20261218switchermobile1", "assets/comitato-autocomplete.js?v=20261220multiorg1", "assets/design-system.css?v=20261222grafica4", "assets/accessibility.js?v=20261222grafica4"];
const STATIC_PATHS=new Set(["/geemt/assets/geem.css", "/geemt/assets/multiorg.css", "/geemt/assets/comitato-autocomplete.css", "/geemt/assets/comitato-autocomplete.js", "/geemt/assets/design-system.css", "/geemt/assets/accessibility.js"]);
const PWA_PREFIX='/geemt/assets/pwa/';
self.addEventListener('install',event=>{event.waitUntil(caches.open(CACHE).then(cache=>cache.addAll(PRECACHE)).then(()=>self.skipWaiting()));});
self.addEventListener('activate',event=>{event.waitUntil(caches.keys().then(keys=>Promise.all(keys.filter(k=>k.startsWith('pwa-geemt-')&&k!==CACHE).map(k=>caches.delete(k)))).then(()=>self.clients.claim()));});
function isAllowedStatic(url){
  if(url.origin!==self.location.origin) return false;
  if(url.pathname==='/geemt/offline.html') return true;
  if(url.pathname.startsWith(PWA_PREFIX)&&/\.(?:css|js|png)$/.test(url.pathname)) return true;
  return STATIC_PATHS.has(url.pathname);
}
self.addEventListener('fetch',event=>{
  const req=event.request;
  if(req.method!=='GET') return;
  const url=new URL(req.url);
  if(req.mode==='navigate'){
    const target=url.pathname+url.search;
    if(/(?:export|allegato|download|stampa|pdf)/i.test(target)||/[?&](?:download|preview)=1(?:&|$)/.test(url.search)) return; // PDF/download: gestione nativa browser/PWA, nessuna cache
    event.respondWith(fetch(req).catch(()=>caches.match('offline.html'))); return;
  }
  if(!isAllowedStatic(url)) return; // PHP/API/export/allegati: rete, nessuna cache
  event.respondWith(caches.match(req,{ignoreSearch:false}).then(cached=>{
    const network=fetch(req).then(res=>{
      if(res&&res.ok&&res.type==='basic'){const copy=res.clone();caches.open(CACHE).then(c=>c.put(req,copy));}
      return res;
    }).catch(()=>cached);
    return cached||network;
  }));
});
