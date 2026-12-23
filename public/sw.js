// Copie hors réseau du site. Avec du réseau, tout vient du serveur ; la copie ne sert que s'il ne répond pas.
// Aucune donnée personnelle ici : les listes et les gangs sont gardés par assets/js/offline.js.

const SITE = 'war-creator-site-v1';
const DATA = 'war-creator-donnees-v1';
const PAGES = ['index.php', 'necromunda.php', 'necromunda2017.php'];
const OFFLINE_PAGE = 'hors-ligne.html';
/** Catalogues publics, les mêmes pour tous les visiteurs. */
const DATA_ACTIONS = ['army', 'bestiary', 'necro_catalog'];
const PATIENCE = 4000; // réseau trop lent : la copie s'affiche
const SLOW_PERIOD = 30000; // puis elle sert d'office pendant ce temps

let slowUntil = 0;

const absolute = path => new URL(path, self.registration.scope).href;

/** Adresses citées par une page, un script ou un style. */
function linksIn(url, text) {
    const found = /\.js(\?|$)/.test(url) ? text.matchAll(/\b(?:from|import)\s*\(?\s*['"](\.\/[^'"]+)['"]/g)
        : /\.css(\?|$)/.test(url) ? text.matchAll(/url\(['"]?([^'")]+)['"]?\)/g)
            : text.matchAll(/(?:href|src)="(assets\/[^"]+)"/g);
    return [...found].map(m => new URL(m[1].replaceAll('&amp;', '&'), url).href);
}

/** Garde une page seulement quand tous ses fichiers sont là : la copie n'est jamais un mélange de deux versions. */
async function storePage(path, response) {
    const cache = await caches.open(SITE);
    const pageUrl = absolute(path);
    const html = await response.clone().text();
    const seen = new Set();
    const queue = linksIn(pageUrl, html);
    while (queue.length) {
        const url = queue.shift();
        if (seen.has(url)) continue;
        seen.add(url);
        let file = await cache.match(url);
        if (!file) {
            file = await fetch(url);
            if (!file.ok) throw new Error(`${url} : HTTP ${file.status}`);
            await cache.put(url, file.clone());
        }
        if (/\.(js|css)(\?|$)/.test(url)) queue.push(...linksIn(url, await file.text()));
    }
    // Copie neuve : une réponse issue d'une redirection serait refusée à l'ouverture de la page
    await cache.put(pageUrl, new Response(html, { headers: response.headers }));
}

/** Retire les fichiers des versions précédentes, qu'aucune page gardée n'utilise plus. */
async function prune() {
    const cache = await caches.open(SITE);
    const used = new Set([...PAGES, OFFLINE_PAGE].map(absolute));
    const visit = async url => {
        const file = await cache.match(url);
        if (!file) return;
        for (const link of linksIn(url, await file.text())) {
            if (used.has(link)) continue;
            used.add(link);
            if (/\.(js|css)(\?|$)/.test(link)) await visit(link);
        }
    };
    for (const page of PAGES) await visit(absolute(page));
    for (const { url } of await cache.keys()) {
        if (!used.has(url)) await cache.delete(url);
    }
}

async function refresh(path, response) {
    try {
        await storePage(path, response);
        await prune();
    } catch { /* réseau coupé en route : l'ancienne copie, complète, reste en place */ }
}

self.addEventListener('install', event => {
    event.waitUntil((async () => {
        await (await caches.open(SITE)).add(new Request(OFFLINE_PAGE, { cache: 'reload' }));
        for (const page of PAGES) {
            const response = await fetch(page, { cache: 'reload' });
            if (!response.ok) throw new Error(`${page} : HTTP ${response.status}`);
            await storePage(page, response);
        }
        await self.skipWaiting();
    })());
});

self.addEventListener('activate', event => {
    event.waitUntil((async () => {
        for (const name of await caches.keys()) {
            if (/^war-creator-(site|donnees)-/.test(name) && ![SITE, DATA].includes(name)) await caches.delete(name);
        }
        await self.clients.claim();
    })());
});

/** La page sait ainsi que la réponse ne vient pas du serveur : réseau « absent », ou trop « lent ». */
function marked(copy, reason) {
    const headers = new Headers(copy.headers);
    headers.set('X-Hors-Ligne', reason);
    return new Response(copy.body, { headers });
}

/** Réponse du réseau, ou la copie s'il manque ou tarde. Sans copie, on attend le réseau. */
async function networkFirst(network, findCopy) {
    const copy = await findCopy();
    if (!copy) return network;
    if (Date.now() < slowUntil) return marked(copy, 'lent');
    let timer;
    const late = new Promise(resolve => { timer = setTimeout(resolve, PATIENCE); });
    try {
        const response = await Promise.race([network, late]);
        if (response) return response;
        slowUntil = Date.now() + SLOW_PERIOD;
        return marked(copy, 'lent');
    } catch {
        return marked(copy, 'absent');
    } finally {
        clearTimeout(timer);
    }
}

function openPage(event, path) {
    const network = fetch(event.request);
    const isKept = PAGES.includes(path);
    // Un lien partagé (?roster=…) affiche une page un peu différente : seule la page nue est gardée
    if (isKept && !new URL(event.request.url).search) {
        event.waitUntil(network.then(response => (response.ok ? refresh(path, response.clone()) : null), () => {}));
    }
    if (isKept) return networkFirst(network, () => caches.match(absolute(path)));
    return network.catch(async err => {
        const page = await caches.match(absolute(OFFLINE_PAGE));
        if (!page) throw err;
        return page;
    });
}

function openFile(event, cacheName) {
    const network = fetch(event.request);
    event.waitUntil(network.then(async response => {
        if (!response.ok) return;
        const copy = response.clone();
        await (await caches.open(cacheName)).put(event.request, copy);
    }).catch(() => {}));
    return networkFirst(network, async () => (await caches.open(cacheName)).match(event.request));
}

self.addEventListener('fetch', event => {
    const { request } = event;
    const url = new URL(request.url);
    if (request.method !== 'GET' || !url.href.startsWith(self.registration.scope)) return;
    const path = url.href.slice(self.registration.scope.length).split(/[?#]/)[0];
    if (request.mode === 'navigate') {
        event.respondWith(openPage(event, path || 'index.php'));
    } else if (path.startsWith('assets/')) {
        event.respondWith(openFile(event, SITE));
    } else if (path === 'api.php' && DATA_ACTIONS.includes(url.searchParams.get('action'))) {
        event.respondWith(openFile(event, DATA));
    }
});
