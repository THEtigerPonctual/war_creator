import { escapeHtml as esc } from './unit_editor.js?v=9.3';
import { openModal, showToast } from './modals.js?v=9.3';

// Feuille de score 40K, remplie pendant la partie. Elle reste dans le navigateur jusqu'à la partie suivante.

const STORE_KEY = 'war_creator_score_40k_v1';
const SIDES = ['me', 'foe'];
const KINDS = ['primary', 'secondary'];

/**
 * Plafonds des missions égales. V9 : Grand Tournoi ; V10 : Chapter Approved ; V11 : Event Companion.
 * Avant la V9, chaque mission compte à sa façon : pas de plafond, et jusqu'à sept tours.
 */
const FORMATS = {
    w40k_v9: { rounds: 5, max: { primary: 45, secondary: 45 }, roundMax: { primary: 15 }, painted: 10 },
    w40k_v10: { rounds: 5, max: { primary: 50, secondary: 40 }, roundMax: {}, painted: 10 },
    w40k_v11: { rounds: 5, max: { primary: 45, secondary: 45 }, roundMax: { primary: 15, secondary: 15 }, painted: 10 }
};
// Les points de commandement datent de la V8.
const usesCommandPoints = editionId => !/_v[1-7]$/.test(editionId);
const FREE_FORMAT = { rounds: 7, max: {}, roundMax: {}, painted: 0 };
const formatOf = editionId => FORMATS[editionId] || FREE_FORMAT;

const whole = (value, max) => Math.max(0, Math.min(max, parseInt(value, 10) || 0));
const text = value => String(value ?? '').slice(0, 120);

/** Feuille complète et sûre à partir de ce qui est enregistré ; les cases vides restent à null. */
function normalize(saved, fallback) {
    const src = saved && typeof saved === 'object' ? saved : fallback;
    const side = data => ({
        painted: !!data?.painted,
        cp: whole(data?.cp, 99),
        ...Object.fromEntries(KINDS.map(kind => [kind, Array.from({ length: FREE_FORMAT.rounds }, (_, i) => {
            const value = data?.[kind]?.[i];
            return value === null || value === undefined || value === '' ? null : whole(value, 999);
        })]))
    });
    return {
        edition_id: text(src.edition_id), army_name: text(src.army_name), points: whole(src.points, 50000),
        roster_id: src.roster_id ? text(src.roster_id) : null,
        opponent: text(src.opponent), opponent_army: text(src.opponent_army), scenario: text(src.scenario),
        me: side(src.me), foe: side(src.foe)
    };
}

/** Total d'un camp : chaque tour puis chaque catégorie s'arrête à son plafond. */
export function sideTotal(side, editionId) {
    const format = formatOf(editionId);
    const sum = kind => Math.min(format.max[kind] ?? Infinity, side[kind].slice(0, format.rounds)
        .reduce((total, value) => total + Math.min(format.roundMax[kind] ?? Infinity, value ?? 0), 0));
    const primary = sum('primary');
    const secondary = sum('secondary');
    const painted = side.painted ? format.painted : 0;
    return { primary, secondary, painted, total: primary + secondary + painted };
}

const isStarted = game => SIDES.some(s => game[s].painted || game[s].cp > 0 || KINDS.some(k => game[s][k].some(v => v !== null)));

/** Champs du journal tirés d'une feuille de score. */
function reportOf(game, state) {
    const totals = Object.fromEntries(SIDES.map(s => [s, sideTotal(game[s], game.edition_id)]));
    const gap = totals.me.total - totals.foe.total;
    const rounds = Array.from({ length: formatOf(game.edition_id).rounds }, (_, i) => i)
        .filter(i => SIDES.some(s => KINDS.some(k => game[s][k][i] !== null)))
        .map(i => `Tour ${i + 1} : ${SIDES.map(s => KINDS.map(k => game[s][k][i] ?? 0).join('+')).join(' contre ')}`);
    return {
        edition_id: game.edition_id,
        army_name: game.army_name,
        points: game.points,
        roster_id: (state.savedRosters || []).some(r => r.id === game.roster_id) ? game.roster_id : null,
        opponent: game.opponent,
        opponent_army: game.opponent_army,
        scenario: game.scenario,
        score_for: totals.me.total,
        score_against: totals.foe.total,
        result: gap === 0 ? 'draw' : gap > 0 ? 'win' : 'loss',
        notes: rounds.join('\n')
    };
}

/** Score déjà noté pour cette armée, ou {} : le mode partie le joint au journal. */
export function score40kReport(state, armyName, editionId) {
    try {
        const game = normalize(JSON.parse(localStorage.getItem(STORE_KEY)), {});
        return isStarted(game) && game.army_name === armyName && game.edition_id === editionId ? reportOf(game, state) : {};
    } catch {
        return {};
    }
}

export function clearScore40k() {
    localStorage.removeItem(STORE_KEY);
}

/** @param {{mission?: string, onBack?: () => void}} link partie en cours d'où vient la feuille */
export function openScore40kModal(state, onLogGame, { mission = '', onBack = null } = {}) {
    const fresh = () => normalize({
        edition_id: state.roster.edition_id,
        army_name: state.army?.name,
        points: state.roster.points_limit,
        roster_id: state.roster.id
    });
    let game;
    try {
        game = normalize(JSON.parse(localStorage.getItem(STORE_KEY)), fresh());
    } catch {
        game = fresh();
    }
    // Rien de noté : la feuille suit la liste ouverte
    if (!isStarted(game)) {
        const { opponent, opponent_army, scenario } = game;
        game = { ...fresh(), opponent, opponent_army, scenario };
    }
    if (mission) game.scenario = text(mission);

    const save = () => {
        try {
            localStorage.setItem(STORE_KEY, JSON.stringify(game));
        } catch {
            showToast("Votre navigateur refuse d'enregistrer la feuille : gardez cette page ouverte.", true);
        }
    };

    function render() {
        const format = formatOf(game.edition_id);
        const edition = state.editions.find(e => e.id === game.edition_id);
        const capped = !!format.painted;
        const kindLabel = capped ? { primary: 'Primaire', secondary: 'Secondaire' } : { primary: 'Objectifs', secondary: 'Autres' };
        const sideLabel = { me: 'Moi', foe: 'Adversaire' };
        const max = kind => format.max[kind] ? ` <small>/ ${format.max[kind]}</small>` : '';
        const cell = (side, kind, i) => `<td><input type="number" inputmode="numeric" min="0" max="${format.roundMax[kind] ?? 99}" data-score="${side}.${kind}.${i}"
            value="${game[side][kind][i] ?? ''}" aria-label="${sideLabel[side]}, ${kindLabel[kind]}, tour ${i + 1}"></td>`;
        const field = (key, label) => `<label class="journal-field"><span>${label}</span><input type="text" maxlength="${key === 'opponent' ? 80 : 120}" data-info="${key}" value="${esc(game[key])}"></label>`;

        document.getElementById('modalBody').innerHTML = `
            ${onBack ? '<p><button type="button" class="btn btn-ghost" data-score-action="back">← Retour à la partie</button></p>' : ''}
            <p class="score-context">${esc(game.army_name)} · ${esc(edition?.name || 'Warhammer 40,000')} · ${game.points} pts</p>
            <div class="score-board" role="status">
                ${SIDES.map(s => `<div><small>${sideLabel[s]}</small><strong data-total="${s}"></strong></div>`).join('<span data-verdict></span>')}
            </div>
            <table class="journal-table score-table">
                <thead>
                    <tr><td></td>${SIDES.map(s => `<th colspan="2" scope="colgroup">${sideLabel[s]}</th>`).join('')}</tr>
                    <tr><th scope="col">Tour</th>${SIDES.map(() => KINDS.map(k => `<th scope="col">${kindLabel[k]}</th>`).join('')).join('')}</tr>
                </thead>
                <tbody>${Array.from({ length: format.rounds }, (_, i) => `<tr><th scope="row">${i + 1}</th>
                    ${SIDES.map(s => KINDS.map(k => cell(s, k, i)).join('')).join('')}</tr>`).join('')}</tbody>
                <tfoot><tr><th scope="row">Total</th>${SIDES.map(s => KINDS.map(k => `<td><strong data-sum="${s}.${k}"></strong>${max(k)}</td>`).join('')).join('')}</tr></tfoot>
            </table>
            ${usesCommandPoints(game.edition_id) ? `<div class="score-sides">${SIDES.map(s => `<fieldset><legend>${sideLabel[s]}</legend>
                <div class="score-cp"><span>Points de commandement</span>
                    <button type="button" class="btn btn-ghost" data-cp="${s}" data-step="-1" aria-label="${sideLabel[s]} : retirer un point de commandement">−</button>
                    <strong data-cp-value="${s}">${game[s].cp}</strong>
                    <button type="button" class="btn btn-ghost" data-cp="${s}" data-step="1" aria-label="${sideLabel[s]} : ajouter un point de commandement">+</button></div>
                ${capped ? `<label class="inline-check"><input type="checkbox" data-painted="${s}"${game[s].painted ? ' checked' : ''}><span>Armée peinte (+${format.painted})</span></label>` : ''}
            </fieldset>`).join('')}</div>` : ''}
            <div class="journal-form">${field('opponent', 'Adversaire')}${field('opponent_army', 'Armée adverse')}${field('scenario', 'Mission')}</div>
            <div class="journal-bar">
                <button type="button" class="btn btn-gold" data-score-action="log">📓 Noter dans le journal</button>
                <button type="button" class="btn btn-danger-outline" data-score-action="new">Nouvelle partie</button>
            </div>
            <p class="score-context">La feuille s'enregistre dans ce navigateur au fur et à mesure.${capped ? ' Les points au-delà des plafonds de l\'édition ne comptent pas.' : ' Avant la V9, chaque mission a son propre barème : notez les points qu\'elle donne.'}</p>`;
        refresh();
    }

    function refresh() {
        const body = document.getElementById('modalBody');
        const totals = Object.fromEntries(SIDES.map(s => [s, sideTotal(game[s], game.edition_id)]));
        SIDES.forEach(s => {
            body.querySelector(`[data-total="${s}"]`).textContent = totals[s].total;
            KINDS.forEach(k => { body.querySelector(`[data-sum="${s}.${k}"]`).textContent = totals[s][k]; });
        });
        const gap = totals.me.total - totals.foe.total;
        body.querySelector('[data-verdict]').textContent = !isStarted(game) ? 'à' : gap === 0 ? 'Égalité' : gap > 0 ? `+${gap}` : `−${-gap}`;
    }

    function log() {
        if (!isStarted(game)) {
            showToast('Notez au moins un score avant de remplir le journal.', true);
            return;
        }
        onLogGame(reportOf(game, state));
    }

    openModal('🏆 Score de la partie', '');
    const body = document.getElementById('modalBody');
    // Fenêtre partagée : on n'écoute que nos propres champs, et on remplace l'écoute de l'outil précédent
    body.onchange = null;
    body.oninput = event => {
        const { score, info, painted } = event.target.dataset;
        if (score) {
            const [side, kind, i] = score.split('.');
            game[side][kind][i] = event.target.value === '' ? null : whole(event.target.value, 999);
        } else if (info) game[info] = event.target.value;
        else if (painted) game[painted].painted = event.target.checked;
        else return;
        refresh();
        save();
    };
    body.onclick = event => {
        const button = event.target.closest('[data-cp], [data-score-action]');
        if (!button) return;
        if (button.dataset.cp) {
            const side = game[button.dataset.cp];
            side.cp = whole(side.cp + Number(button.dataset.step), 99);
            body.querySelector(`[data-cp-value="${button.dataset.cp}"]`).textContent = side.cp;
            refresh();
            save();
        } else if (button.dataset.scoreAction === 'back') {
            onBack();
        } else if (button.dataset.scoreAction === 'log') {
            log();
        } else if (isStarted(game) && !button.dataset.armed) {
            // Effacement définitif : le premier clic demande confirmation
            button.dataset.armed = '1';
            button.textContent = 'Effacer la feuille ?';
            setTimeout(() => { delete button.dataset.armed; button.textContent = 'Nouvelle partie'; }, 3500);
        } else {
            game = fresh();
            save();
            render();
        }
    };
    render();
    if (mission) save();
}
