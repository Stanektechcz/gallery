// ——— Service worker aplikace Naše vzpomínky ———
// Tři úlohy: (1) držet skořápku aplikace offline, (2) data z Laravelu podávat
// „nejdřív ze sítě, pak z paměti", (3) doručit zápisy, které vznikly bez
// signálu — přes Background Sync, i když je aplikace zavřená.
const VERSION = 'v4';
const SHELL = 'galerie-shell-' + VERSION;
const DATA = 'galerie-data-private-' + VERSION;
let sessionGeneration = 0;
const QUEUE_DB = 'galerie-queue';

// Only public files belong in the shell. The main HTML includes session data.
const SHELL_FILES = [
  'offline.html',
  'manifest.webmanifest',
  'icons/icon.svg',
  'icons/icon-192.png',
  'icons/icon-512.png'
];
// Soubory, které se za vývoje mění — network-first. `mapa.html` taky: oprava
// v ní (zprávy jen od galerie) nesmí čekat jedno načtení na starou kopii z paměti.
const LIVE_RE = /^\/(support\.js|galerie-[\w-]+\.(?:js|css|svg)|image-slot\.js|mapa\.html)$/;

async function refreshShell() {
  const shell = await caches.open(SHELL);
  await Promise.all(SHELL_FILES.map(f => shell.add(new Request(f, { cache: 'reload', credentials: 'omit', redirect: 'error' })).catch(() => {})));
}

self.addEventListener('install', e => {
  e.waitUntil((async () => {
    await refreshShell();
    self.skipWaiting();
  })());
});

self.addEventListener('activate', e => {
  e.waitUntil((async () => {
    const keep = [SHELL, DATA];
    const names = await caches.keys();
    await Promise.all(names.filter(n => /^galerie-(shell|data)-/.test(n) && !keep.includes(n)).map(n => caches.delete(n)));
    await refreshShell();
    await self.clients.claim();
  })());
});

// ——— fronta zápisů (IndexedDB, aby přežila zavření aplikace) ———
//
// Zápis patří účtu, který ho napsal: aplikace posílá autora v těle (`ucet`)
// a worker si ho čte odtamtud. Fronta dřív nesla jen hlavičky a „Odeslat"
// do nich dosadilo token toho, kdo byl přihlášený **teď** — takže co napsala
// ona bez signálu, po jejím odhlášení a jeho přihlášení odešlo do jeho
// galerie a pod jeho jménem.
//
// A na jednu adresu a jeden účet je ve frontě jediná položka. Každá změna
// bez signálu byla dřív vlastní položka se stejnou, starou revizí: po návratu
// signálu prošla první, druhá narazila na střet s tou první a novější hodnota
// se zahodila, aniž by se to kdokoli dozvěděl.
function idb() {
  return new Promise((res, rej) => {
    const r = indexedDB.open(QUEUE_DB, 1);
    r.onupgradeneeded = () => r.result.createObjectStore('patches', { autoIncrement: true });
    r.onsuccess = () => {
      const db = r.result;
      // Odhlášení frontu maže (`deleteDatabase`) a otevřené spojení by ho zdrželo.
      db.onversionchange = () => db.close();
      res(db);
    };
    r.onerror = () => rej(r.error);
  });
}
// Kdo zápis napsal — `null` u zápisů z doby, kdy to aplikace ještě neposílala.
function autorZapisu(telo) {
  try {
    const u = JSON.parse(telo).ucet;
    return u === undefined || u === null || u === '' ? null : String(u);
  } catch (e) { return null; }
}
function tokenZapisu(hlavicky) {
  const k = Object.keys(hlavicky || {}).find(h => h.toLowerCase() === 'authorization');
  return k ? hlavicky[k] : null;
}
// Dva zápisy v jeden. Novější klíč přepíše starší; rozdíly seznamů se slučují
// jako ve frontě aplikace (`save` a `vratDoFronty` v galerie-api.js). Revize
// zůstává **nejstarší**: od ní se počítá, co mezitím změnil ten druhý.
function slozZapisy(starsi, novejsi) {
  const a = (starsi && starsi.data) || {};
  const b = (novejsi && novejsi.data) || {};
  const data = Object.assign({}, a);
  const mapa = v => !!v && typeof v === 'object' && !Array.isArray(v);
  Object.keys(b).forEach(k => {
    if (k === '__zmenene' && mapa(a[k]) && mapa(b[k])) {
      const spojene = Object.assign({}, a[k]);
      Object.keys(b[k]).forEach(s => {
        spojene[s] = Array.isArray(spojene[s]) && Array.isArray(b[k][s])
          ? spojene[s].concat(b[k][s].filter(id => spojene[s].indexOf(id) < 0))
          : b[k][s];
      });
      data[k] = spojene;
    } else if ((k === '__odebrane' || k === 'xRows' || k === 'evDoneMap') && mapa(a[k]) && mapa(b[k])) {
      data[k] = Object.assign({}, a[k], b[k]);
    } else {
      data[k] = b[k];
    }
  });
  const revize = [starsi && starsi.rev, novejsi && novejsi.rev].filter(r => typeof r === 'number');
  return Object.assign({}, novejsi, { data: data, rev: revize.length ? Math.min.apply(null, revize) : null });
}
async function queuePush(item) {
  const db = await idb();
  const autor = autorZapisu(item.body);
  return new Promise(res => {
    const tx = db.transaction('patches', 'readwrite');
    const st = tx.objectStore('patches');
    let slouceno = false;
    st.openCursor().onsuccess = ev => {
      const cur = ev.target.result;
      if (!cur) { if (!slouceno) st.add(item); return; }
      const it = cur.value;
      // Bez autora se slučuje jen se zápisem pod týmž tokenem — účet se tu nedá poznat jinak.
      const tentyz = it.url === item.url && autorZapisu(it.body) === autor
        && (autor !== null || tokenZapisu(it.headers) === tokenZapisu(item.headers));
      if (!slouceno && tentyz) {
        try {
          const telo = slozZapisy(JSON.parse(it.body), JSON.parse(item.body));
          cur.update(Object.assign({}, item, { body: JSON.stringify(telo) }));
          slouceno = true;
        } catch (e) {}
      }
      cur.continue();
    };
    tx.oncomplete = tx.onabort = () => { db.close(); res(); };
  });
}
async function queueAll() {
  const db = await idb();
  return new Promise(res => {
    const tx = db.transaction('patches', 'readwrite');
    const st = tx.objectStore('patches');
    const out = [];
    st.openCursor().onsuccess = ev => {
      const cur = ev.target.result;
      if (cur) { out.push({ key: cur.key, body: cur.value }); cur.continue(); }
    };
    tx.oncomplete = tx.onabort = () => { db.close(); res(out); };
  });
}
async function queueDrop(key) {
  const db = await idb();
  return new Promise(res => {
    const tx = db.transaction('patches', 'readwrite');
    tx.objectStore('patches').delete(key);
    tx.oncomplete = tx.onabort = () => { db.close(); res(); };
  });
}
// `auth` a `ucet` posílá aplikace při „Odeslat": aktuální přihlášení a čí je.
// Bez nich (Background Sync se zavřenou aplikací) jde každý zápis se svým tokenem.
async function flush(auth, ucet) {
  const items = await queueAll();
  const strety = {};
  let doruceno = 0;
  for (const it of items) {
    const zapsal = autorZapisu(it.body.body);
    // Token z aplikace jen pro zápis téhož účtu; cizí zápis jde s tím svým.
    const svuj = !!auth && !!ucet && zapsal === ucet;
    const cizi = !!ucet && zapsal !== ucet;
    try {
      const hlavicky = Object.assign({}, it.body.headers);
      if (svuj) {
        Object.keys(hlavicky).forEach(k => { if (k.toLowerCase() === 'authorization') delete hlavicky[k]; });
        hlavicky['Authorization'] = auth;
      }
      // Zápis bez autora bez cookie: jinak by server poznal přihlášeného, ne pisatele.
      const r = await fetch(it.body.url, { method: 'PATCH', headers: hlavicky, body: it.body.body, credentials: zapsal ? 'same-origin' : 'omit' });
      // Natrvalo odmítnutý zápis ven z fronty — jinak by se posílal při každém probuzení.
      // 401/403 je natrvalo s čerstvým tokenem téhož účtu, a u cizího zápisu,
      // jehož vlastní token skončil: pod jiným účtem už neodejde nikdy.
      const odmitnuto = r.status === 400 || r.status === 413 || r.status === 422
        || ((svuj || cizi) && (r.status === 401 || r.status === 403));
      if (r.ok || r.status === 409) {
        if (r.ok) doruceno++;
        // Co mezitím změnil ten druhý, musí aplikace říct — ne to tiše zahodit.
        const b = await r.json().catch(() => null);
        if (b && Array.isArray(b.strety) && b.strety.length) strety[zapsal || ''] = (strety[zapsal || ''] || []).concat(b.strety);
      }
      if (r.ok || r.status === 409 || odmitnuto) await queueDrop(it.key);
    } catch (e) { return; } // pořád offline — zkusí se při dalším sync
  }
  const cs = await self.clients.matchAll();
  cs.forEach(c => c.postMessage({ type: 'galerie-sync-done', doruceno: doruceno, strety: strety }));
}

self.addEventListener('sync', e => { if (e.tag === 'galerie-patch') e.waitUntil(flush()); });
self.addEventListener('periodicsync', e => { if (e.tag === 'galerie-refresh') e.waitUntil(flush()); });
self.addEventListener('message', e => {
  if (e.data && e.data.type === 'galerie-flush') e.waitUntil(flush(e.data.auth || null, e.data.ucet ? String(e.data.ucet) : null));
  if (e.data && e.data.type === 'galerie-clear-data') {
    sessionGeneration++;
    e.waitUntil(caches.delete(DATA));
  }
});

// Never persist an Authorization header in the read cache or reuse a cookie-only key.
// Cache API does not enforce Cache-Control itself.
async function dataKey(req) {
  const auth = req.headers.get('Authorization');
  if (!auth || !/^Bearer \S+$/i.test(auth) || req.cache === 'no-store') return null;
  const bytes = new TextEncoder().encode(auth + '\n' + req.url);
  const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', bytes));
  return new Request(self.location.origin + '/.galerie-offline/' + Array.from(digest, b => b.toString(16).padStart(2, '0')).join(''));
}

function cacheableData(r) {
  return r && r.status === 200 && !r.redirected
    && /^application\/json\b/i.test(r.headers.get('Content-Type') || '')
    && !/\bno-store\b/i.test(r.headers.get('Cache-Control') || '')
    && /\bauthorization\b/i.test(r.headers.get('Vary') || '');
}

function cacheableAsset(r) {
  return r && r.status === 200 && !r.redirected
    && !/\b(private|no-store)\b/i.test(r.headers.get('Cache-Control') || '');
}

// API responses outside this list (including exports and attachments) always
// go straight to the network. A URL alone is never permission to cache.
function handleData(e, req, url) {
    if (!/^\/api\/(state|data(\/[^/]+)?|mechanisms|admin|storage)$/.test(url.pathname)) return;
    const generation = sessionGeneration;
    e.respondWith((async () => {
      const key = await dataKey(req).catch(() => null);
      let r;
      try {
        r = await fetch(req);
      } catch (err) {
        const hit = key && await caches.match(key, { cacheName: DATA }).catch(() => null);
        if (generation === sessionGeneration && cacheableData(hit)) return hit;
        // A missing snapshot must not overwrite the client's pending local state.
        return new Response(JSON.stringify({ offline: true }), { status: 503, headers: { 'Content-Type': 'application/json' } });
      }
      try {
        if (generation !== sessionGeneration) return r;
        if (key && cacheableData(r)) {
          const c = await caches.open(DATA);
          if (generation === sessionGeneration) await c.put(key, r.clone());
        } else if (r.status === 401) {
          await caches.delete(DATA);
          sessionGeneration++;
        } else if (key && (r.ok || r.status === 403 || r.status === 404)) {
          const c = await caches.open(DATA);
          await c.delete(key);
        }
      } catch (err) { /* A missing or full cache must not mask a successful network response. */ }
      return r;
    })());
}

self.addEventListener('fetch', e => {
  const req = e.request;
  const url = new URL(req.url);
  if (url.origin !== self.location.origin) return;

  // Zápisy do API: offline je uložíme do fronty a slíbíme doručení.
  if (req.method === 'PATCH' && url.pathname.indexOf('/api/state') >= 0) {
    if (url.pathname !== '/api/state') return;
    e.respondWith((async () => {
      const clone = req.clone();
      try {
        return await fetch(req);
      } catch (err) {
        const body = await clone.text();
        const headers = {};
        clone.headers.forEach((v, k) => { headers[k] = v; });
        await queuePush({ url: req.url, headers: headers, body: body });
        try { await self.registration.sync.register('galerie-patch'); } catch (e2) {}
        return new Response(JSON.stringify({ queued: true, rev: null }), { status: 202, headers: { 'Content-Type': 'application/json' } });
      }
    })());
    return;
  }
  if (req.method !== 'GET') return;

  // Soubory z knihovny (náhled, velký obrázek, video, obrázek z chatu) jdou
  // mimo worker, rovnou přes prohlížeč. Větev pro data níž je ukládala do
  // paměti celé — každé otevřené video i fotku v plné velikosti — a offline
  // místo obrázku podala JSON. Video se navíc stahuje po částech (`Range`,
  // odpověď 206), kterou paměť uložit neumí (`put` ji odmítne), a přehrávání
  // přes worker je v Safari známý zdroj černého přehrávače. Podepsané adresy
  // si prohlížeč drží v HTTP mezipaměti sám (`private, max-age`).
  if (/^\/api\/(media|chat)\/[^/]+\/(thumb|raw|nahled|obrazek|video)$|\/api\/v1\/voice-notes\/[^/]+\/stream$|^\/files\//.test(url.pathname)) return;
  // Archiv sady k tisku taky: ZIP s originály by v paměti workeru ležel celý
  // a offline by místo něj přišel JSON.
  if (/^\/api\/k-tisku\/sady\/[^/]+\/archiv$/.test(url.pathname)) return;

  // Filter API requests only; navigation and public assets have their own rules below.
  if (url.pathname.indexOf('/api/') >= 0) {
    return handleData(e, req, url);
  }

  if (/^\/s\//.test(url.pathname) || req.headers.get('X-Inertia') || req.headers.has('Authorization')) return;

  // Never cache a navigation. A page may contain a name, email or CSRF token.
  if (req.mode === 'navigate') {
    e.respondWith((async () => {
      try {
        return await fetch(req, { cache: 'no-store' });
      } catch (err) {
        try {
          return await fetch(url.href, { credentials: 'same-origin' });
        } catch (retryError) {
          const fallback = await caches.match('offline.html', { cacheName: SHELL }).catch(() => null);
          return fallback || new Response('Bez připojení', { status: 503, headers: { 'Content-Type': 'text/plain; charset=utf-8' } });
        }
      }
    })());
    return;
  }

  if (LIVE_RE.test(url.pathname)) {
    e.respondWith((async () => {
      const bare = new Request(url.origin + url.pathname, { credentials: 'same-origin' });
      try {
        const r = await fetch(req, { cache: 'no-store' });
        if (cacheableAsset(r)) {
          const copy = r.clone();
          await caches.open(SHELL).then(c => c.put(bare, copy)).catch(() => {});
        }
        return r;
      } catch (err) {
        const hit = await caches.match(bare, { cacheName: SHELL }).catch(() => null);
        if (hit) return hit;
        return new Response('', { status: 504 });
      }
    })());
    return;
  }

  // Zbytek (ikony, manifest, fonty, design systém): nejdřív z paměti.
  if (!/^\/((_ds|build|icons|fonts)\/|favicon\.ico$|manifest\.webmanifest$)/.test(url.pathname)) return;
  e.respondWith((async () => {
    const hit = await caches.match(req, { ignoreSearch: true, ignoreVary: true }).catch(() => null);
    if (cacheableAsset(hit)) {
      const stari = Date.now() - Date.parse(hit.headers.get('Date') || '');
      if (!(stari >= 0 && stari < 60000)) {
        e.waitUntil(fetch(req).then(r => cacheableAsset(r) && caches.open(SHELL).then(c => c.put(req, r))).catch(() => {}));
      }
      return hit;
    }
    try {
      const r = await fetch(req);
      if (cacheableAsset(r)) {
        const copy = r.clone();
        await caches.open(SHELL).then(c => c.put(req, copy)).catch(() => {});
      }
      return r;
    } catch (err) {
      return new Response('', { status: 504 });
    }
  })());
});

// ——— Upozornění ———
// Chodí jen dvojí: vypršelá domluva a revize rozhodnutí. Server posílá
// { title, body, route } — route otevře přímo tu obrazovku, ne úvod.
self.addEventListener('push', e => {
  let d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
  const title = d.title || 'Naše vzpomínky';
  e.waitUntil(self.registration.showNotification(title, {
    body: d.body || '',
    icon: 'icons/icon-192.png',
    badge: 'icons/icon-192.png',
    tag: d.tag || 'galerie',
    data: { route: d.route || null },
    requireInteraction: false
  }));
});

self.addEventListener('notificationclick', e => {
  e.notification.close();
  const route = (e.notification.data || {}).route;
  const target = 'Galerie%20mobil%20aplikace.dc.html' + (route ? '#' + route : '');
  e.waitUntil((async () => {
    const all = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
    for (const c of all) {
      if (c.url.indexOf('Galerie') >= 0) {
        if (route) c.postMessage({ type: 'galerie-open', route: route });
        return c.focus();
      }
    }
    return self.clients.openWindow(target);
  })());
});
