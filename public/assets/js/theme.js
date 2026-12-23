// Couleurs du site tirées de celle d'une armée (champ « accent » des données).

const STORE_KEY = 'war_creator_couleurs_v1';
/** Choix possibles, en plus de l'identifiant d'une armée. */
export const FOLLOW = 'armee';
export const ORIGINAL = 'site';

let openAccent = '';

const hex = ([r, g, b]) => `#${[r, g, b].map(v => v.toString(16).padStart(2, '0')).join('')}`;

function hueAndSaturation(accent) {
    const [r, g, b] = [1, 3, 5].map(i => parseInt(accent.slice(i, i + 2), 16) / 255);
    const max = Math.max(r, g, b);
    const d = max - Math.min(r, g, b);
    if (!d) return [0, 0];
    const light = (max + max - d) / 2;
    const hue = max === r ? ((g - b) / d + 6) % 6 : max === g ? (b - r) / d + 2 : (r - g) / d + 4;
    return [hue * 60, d / (1 - Math.abs(2 * light - 1))];
}

function rgb(h, s, l) {
    const a = s * Math.min(l, 1 - l);
    return [0, 8, 4].map(n => {
        const k = (n + h / 30) % 12;
        return Math.round(255 * (l - a * Math.max(-1, Math.min(k - 3, 9 - k, 1))));
    });
}

const luminance = color => color
    .map(v => v / 255)
    .map(v => (v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4))
    .reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);

export const contrast = (a, b) => {
    const [x, y] = [luminance(a), luminance(b)].sort((m, n) => n - m);
    return (x + 0.05) / (y + 0.05);
};

/** Teinte de l'armée, éclaircie jusqu'à ce que les textes restent lisibles (contraste AA) sur les fonds sombres. */
export function paletteOf(accent) {
    const [h, rawSaturation] = hueAndSaturation(accent);
    const s = Math.min(rawSaturation, 0.72);
    const tint = Math.min(s, 0.24);
    const elevated = rgb(h, tint, 0.155);
    const readable = (from, minimum, saturation) => {
        let l = from;
        while (l < 0.95 && contrast(rgb(h, saturation, l), elevated) < minimum) l += 0.01;
        return rgb(h, saturation, l);
    };
    const gold = readable(0.5, 4.7, s);
    const deep = gold.map(v => Math.round(v * 0.92));
    return {
        '--gold': hex(gold),
        '--gold-rgb': gold.join(', '),
        '--gold-deep': hex(deep),
        '--gold-bright': hex(readable(0.7, 9, s)),
        '--on-gold': '#0d0b09',
        '--border-gold': hex(rgb(h, s * 0.65, 0.34)),
        '--border-strong': hex(rgb(h, tint, 0.33)),
        '--border': hex(rgb(h, tint, 0.21)),
        '--bg-elevated': hex(elevated),
        '--bg-card-hover': hex(rgb(h, tint, 0.14)),
        '--bg-card': hex(rgb(h, tint, 0.11)),
        '--bg-panel': hex(rgb(h, tint, 0.08)),
        '--bg-deep': hex(rgb(h, tint, 0.052)),
        '--text-muted': hex(rgb(h, tint * 0.6, 0.67)),
        '--text-dim': hex(rgb(h, tint * 0.6, 0.62))
    };
}

export function colorChoice() {
    try {
        return { choice: FOLLOW, accent: '', ...JSON.parse(localStorage.getItem(STORE_KEY)) };
    } catch {
        return { choice: FOLLOW, accent: '' };
    }
}

function store(value) {
    try {
        localStorage.setItem(STORE_KEY, JSON.stringify(value));
    } catch { /* le choix vaut jusqu'à la fermeture de la page */ }
}

function paint(accent) {
    let sheet = document.getElementById('armyColors');
    if (!sheet) {
        sheet = document.createElement('style');
        sheet.id = 'armyColors';
        document.head.append(sheet);
    }
    const colors = /^#[0-9a-f]{6}$/i.test(accent) ? paletteOf(accent) : null;
    // À l'écran seulement : les fiches imprimées gardent leurs couleurs. L'identifiant fictif passe devant les thèmes par jeu.
    sheet.textContent = colors
        ? `@media screen { :root:not(#_), :root:not(#_) body { ${Object.entries(colors).map(([k, v]) => `${k}: ${v};`).join(' ')} } }`
        : '';
    const bar = document.querySelector('meta[name="theme-color"]');
    if (bar) bar.content = getComputedStyle(document.body).getPropertyValue('--bg-card').trim() || '#161310';
}

/** Signale l'armée ou le gang ouvert ; '' quand il n'y en a pas. */
export function followArmy(accent) {
    openAccent = accent || '';
    const { choice, accent: fixed } = colorChoice();
    if (choice === FOLLOW) store({ choice, accent: openAccent });
    paint(choice === FOLLOW ? openAccent : choice === ORIGINAL ? '' : fixed);
}

/** @param {string} choice FOLLOW, ORIGINAL ou identifiant d'une armée, avec sa couleur */
export function chooseColors(choice, accent = '') {
    store({ choice, accent });
    followArmy(openAccent);
}

// Dès l'ouverture, avant que les données n'arrivent : les dernières couleurs affichées
paint(colorChoice().accent);
