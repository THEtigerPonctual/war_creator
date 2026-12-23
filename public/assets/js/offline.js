// Site utilisable sans réseau : état de la connexion, et copies des données du joueur dans son navigateur.
// Les pages, scripts et catalogues sont gardés par sw.js.

const STORE = 'war-creator-perso';
/** Ce que le navigateur garde aussi pour un visiteur sans compte, et après une déconnexion. */
const DRAFT = 'brouillon:';
/** Partie finie sans réseau, à noter au journal ; elle appartient au joueur connecté. */
export const PENDING_LOG_KEY = 'war_creator_partie_a_noter_v1';
export const BOOT_PATIENCE = 8000;
const PROBE_EVERY = 30000;

let offline = false;
let bar = null;

export const isOffline = () => offline;

function setOffline(next) {
    if (next === offline) return;
    offline = next;
    document.body.dataset.network = offline ? 'off' : 'on';
    if (!bar) {
        bar = document.createElement('div');
        bar.className = 'offline-bar';
        bar.setAttribute('role', 'status');
        (document.querySelector('.app-shell') || document.body).prepend(bar);
    }
    bar.textContent = offline ? '📡 Sans réseau : consultation et mode partie seulement, sans modification.' : '';
    if (!offline) window.dispatchEvent(new Event('war-creator:reseau'));
}

/** fetch() dont l'échec réseau se reconnaît à err.offline, et qui tient à jour l'état affiché. */
export async function request(url, options = {}) {
    let res;
    try {
        res = await fetch(url, options);
    } catch (err) {
        if (err.name === 'AbortError') throw err;
        setOffline(true);
        throw Object.assign(new Error('Pas de réseau. Réessayez quand la connexion sera revenue.'), { offline: true });
    }
    // Une copie servie parce que le réseau est lent ne dit pas s'il est revenu
    const copy = res.headers.get('X-Hors-Ligne');
    if (copy !== 'lent') setOffline(copy === 'absent');
    return res;
}

// ------------------------------------------------------------------ Copies du joueur

const address = key => `${location.origin}/copie/${encodeURIComponent(key)}`;
const keyOf = req => decodeURIComponent(new URL(req.url).pathname.slice('/copie/'.length));

/** Une copie impossible (navigation privée, place manquante) n'empêche jamais d'utiliser le site. */
async function withStore(task) {
    try {
        return await task(await caches.open(STORE));
    } catch {
        return null;
    }
}

export const remember = (key, data) => withStore(store => store.put(address(key), new Response(JSON.stringify(data))));
export const recall = key => withStore(async store => (await store.match(address(key)))?.json() ?? null);
export const forget = key => withStore(store => store.delete(address(key)));

export const keptKeys = async (prefix = '') => (await withStore(async store => (await store.keys()).map(keyOf).filter(k => k.startsWith(prefix)))) || [];

/** À la déconnexion ou au changement de compte : rien du joueur précédent ne reste sur l'appareil. */
export async function forgetPlayer() {
    for (const key of await keptKeys()) {
        if (!key.startsWith(DRAFT)) await forget(key);
    }
}

/**
 * Lecture gardée pour le hors réseau : la réponse du serveur, ou la dernière connue s'il est injoignable.
 * @param {string} key nom de la copie
 * @param {() => Promise<object>} load lecture sur le serveur
 */
export async function kept(key, load) {
    try {
        const data = await load();
        await remember(key, data);
        return data;
    } catch (err) {
        const copy = err.offline ? await recall(key) : null;
        if (!copy) throw err;
        return copy;
    }
}

/**
 * Données de démarrage d'une page. La copie laisse de côté le jeton de sécurité et l'e-mail,
 * et disparaît dès que le serveur ne reconnaît plus le même joueur.
 */
export async function keptBoot(page, load) {
    try {
        // Réseau trop lent : avec une copie sous la main, on n'attend pas indéfiniment
        const hasCopy = (await keptKeys(`${DRAFT}demarrage-${page}`)).length > 0;
        const boot = await load(hasCopy ? AbortSignal.timeout(BOOT_PATIENCE) : undefined);
        const { csrf_token: _token, user, ...rest } = boot;
        const owner = await recall('joueur');
        if ((owner?.id ?? null) !== (user?.id ?? null)) await forgetPlayer();
        if (user) await remember('joueur', { id: user.id, username: user.username });
        await remember(`${DRAFT}demarrage-${page}`, user ? stripPlayer(rest) : rest);
        if (user) await remember(`demarrage-${page}`, rest);
        return boot;
    } catch (err) {
        if (!err.offline) throw err;
        const user = await recall('joueur');
        const boot = (user && await recall(`demarrage-${page}`)) || await recall(`${DRAFT}demarrage-${page}`);
        if (!boot) throw Object.assign(new Error("Pas de réseau, et cette page n'a pas encore été ouverte sur cet appareil. Ouvrez-la une fois avec du réseau."), { offline: true });
        return { ...boot, user, csrf_token: null, from_copy: true };
    }
}

const stripPlayer = boot => ({ ...boot, ...Object.fromEntries(['rosters', 'gangs', 'campaigns'].filter(k => k in boot).map(k => [k, []])) });

// ------------------------------------------------------------------ Démarrage

/** Résolu quand sw.js voit passer les requêtes de la page ; à la toute première visite, il arrive après elles. */
const controlled = new Promise(resolve => {
    const worker = navigator.serviceWorker;
    if (worker?.controller) resolve();
    else worker?.addEventListener('controllerchange', () => resolve(), { once: true });
});

/** Fait garder par sw.js un catalogue de api.php, s'il ne l'a pas déjà. */
export async function keepCatalog(query) {
    await controlled;
    const url = `api.php?${query}`;
    if (!await caches.match(url)) await request(url, { credentials: 'same-origin' });
}

/** Demande au navigateur de ne pas effacer les copies pour faire de la place. */
export const askToPersist = () => navigator.storage?.persist?.().catch(() => false);

/** Le navigateur ne signale pas toujours le retour du réseau : on le vérifie nous-mêmes. */
const probe = () => {
    if (offline && document.visibilityState === 'visible') request('manifest.webmanifest', { cache: 'no-store' }).catch(() => {});
};
setInterval(probe, PROBE_EVERY);
document.addEventListener('visibilitychange', probe);
window.addEventListener('online', probe);
window.addEventListener('offline', () => setOffline(true));
if ('serviceWorker' in navigator) {
    const register = () => navigator.serviceWorker.register('sw.js').catch(() => { /* le site marche sans copie */ });
    if (document.readyState === 'complete') register();
    else window.addEventListener('load', register);
}
