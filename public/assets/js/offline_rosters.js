import { forget, kept, keptKeys, recall, remember } from './offline.js?v=9.6';

// Listes consultables sans réseau : chacune est gardée avec son évaluation, que seul le serveur sait calculer.

const OPEN_ROSTER = 'brouillon:liste';
const MAX_ROSTERS = 30;
const MAX_AGE = 24 * 3600 * 1000;

/** Ce qui change l'évaluation d'une liste ; le nom et les notes n'en font pas partie. */
const signature = r => JSON.stringify([r.army_id, r.edition_id, r.mode, r.points_limit, r.allow_special_characters, r.chaos_general_faction, r.custom_rules, r.entries]);

export const rememberOpenRoster = (roster, evaluation) => remember(OPEN_ROSTER, { signature: signature(roster), evaluation });

/** Évaluation déjà connue de cette liste, dans l'état exact où elle est, ou null. */
export async function recallEvaluation(roster) {
    for (const key of [OPEN_ROSTER, roster.id && `liste:${roster.id}`]) {
        const copy = key && await recall(key);
        if (copy?.signature === signature(roster)) return copy.evaluation;
    }
    return null;
}

export const readRoster = (apiGet, id) => kept(`contenu:${id}`, () => apiGet(`action=roster&id=${encodeURIComponent(id)}`));

/** Rang et honneurs gagnés en campagne par les unités d'une liste. */
export const readVeterans = (apiGet, id) => kept(`campagne:${id}`, () => apiGet(`action=war_roster&roster_id=${encodeURIComponent(id)}`));

let running = false;

/**
 * Met à jour en arrière-plan les copies des listes du compte, les plus récentes d'abord.
 *
 * @param {object[]} saved listes du compte
 * @param {object} api
 * @param {(query: string) => Promise<object>} api.apiGet
 * @param {(roster: object) => Promise<object>} api.evaluate
 * @param {(saved: object) => object} api.toRoster liste telle que la page l'ouvre
 */
export async function syncRosters(saved, { apiGet, evaluate, toRoster }) {
    if (running || navigator.connection?.saveData) return;
    running = true;
    try {
        const wanted = [...saved].sort((a, b) => b.updated_at.localeCompare(a.updated_at)).slice(0, MAX_ROSTERS);
        const ids = new Set(wanted.map(r => r.id));
        for (const key of await keptKeys()) {
            const [kind, id] = key.split(':');
            if (['liste', 'contenu', 'campagne'].includes(kind) && !ids.has(id)) await forget(key);
        }
        for (const { id, updated_at } of wanted) {
            const copy = await recall(`liste:${id}`);
            if (copy?.updated_at === updated_at && Date.now() - copy.at < MAX_AGE) continue;
            const { roster } = await readRoster(apiGet, id);
            const opened = toRoster(roster);
            const evaluation = await evaluate(opened);
            // Passe aussi par sw.js, qui garde le catalogue de l'armée
            await apiGet(`action=army&id=${encodeURIComponent(opened.army_id)}`);
            await readVeterans(apiGet, id);
            await remember(`liste:${id}`, { updated_at, at: Date.now(), signature: signature(opened), evaluation });
        }
    } catch { /* réseau coupé ou liste supprimée entre-temps : la suite se fera à la prochaine visite */ } finally {
        running = false;
    }
}
