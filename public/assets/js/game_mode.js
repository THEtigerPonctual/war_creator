import { escapeHtml as esc, slotLabelFr } from './unit_editor.js?v=9.5';
import { openModal, showToast } from './modals.js?v=9.5';
import { drawHtml, drawTitle, openDrawModal } from './missions.js?v=9.5';

// Mode partie : la liste ouverte en grand, avec les pertes à cocher. Tout reste dans le navigateur jusqu'au journal.

const STORE_KEY = 'war_creator_partie_v1';
const MAX_TURNS = 20;

const profileColumns = v10 => v10
    ? [['M', 'M_v10'], ['E', 'E_v10'], ['Svg', 'Svg_v10'], ['PV', 'PV_v10'], ['Cd', 'Cd_v10'], ['CO', 'CO_v10']]
    : ['M', 'CC', 'CT', 'F', 'E', 'PV', 'I', 'A', 'Cd', 'Svg'].map(k => [k, k]);

function unitFrom(entry, v10) {
    const profiles = [...(entry.profiles || []), ...(entry.resolved_command || []).flatMap(c => c.profiles || []), ...(entry.resolved_mount?.profiles || [])];
    const columns = profileColumns(v10);
    const save = p => (v10 ? p.Svg_v10 : p.Svg) || '-';
    const invulnerable = p => (v10 ? p.Inv_v10 : p.Inv);
    const wounds = (entry.profiles || []).map(p => parseInt((v10 && p.PV_v10) || p.PV, 10)).find(n => n > 0) || 1;
    const size = Math.max(1, entry.size || 1);
    return {
        uid: entry.uid, unit_id: entry.unit_id, name: entry.custom_name || entry.name, slot: slotLabelFr(entry.slot),
        general: !!entry.is_general, bsb: !!entry.is_bsb, size, wounds, points: entry.costs?.total || 0,
        left: size * wounds, fled: false, kills: 0,
        head: columns.map(([label]) => label),
        rows: profiles.map(p => [p.name, ...columns.map(([label, key]) => label === 'Svg' ? save(p) + (invulnerable(p) ? `/${invulnerable(p)}i` : '') : p[key] || p[label] || '-')]),
        gear: [...(entry.default_equipment || []), ...(entry.resolved_options || []).map(o => o.name), ...(entry.resolved_command || []).map(c => c.name),
            ...(entry.resolved_mount ? [`Monture : ${entry.resolved_mount.name}`] : [])],
        items: (entry.resolved_magic_items || []).map(i => ({ name: i.name, text: i.description || '' })),
        rules: (entry.rules || []).map(r => ({ name: r.name, text: r.description || '' }))
    };
}

function gameFrom(state) {
    const edition = state.editions.find(e => e.id === state.roster.edition_id);
    return {
        roster_id: state.roster.id, name: state.roster.name || '', game_system: state.roster.game_system, edition_id: state.roster.edition_id,
        edition_name: edition?.name || '', army_name: state.army?.name || '', points: state.roster.points_limit,
        turn: 1, draw: null,
        units: (state.evaluation?.entries || []).map(e => unitFrom(e, edition?.profile_format === '40k_v10'))
    };
}

export const aliveModels = unit => Math.ceil(unit.left / unit.wounds);
const isOut = unit => unit.left === 0 || unit.fled;

/** intact, hurt (entamée), half (moitié de l'effectif, ou des PV pour une figurine seule), destroyed, fled */
export function unitStatus(unit, gameSystem) {
    if (unit.left === 0) return 'destroyed';
    if (unit.fled) return 'fled';
    const ratio = unit.size > 1 ? aliveModels(unit) / unit.size : unit.left / unit.wounds;
    // À 40K, il faut être passé sous la moitié ; à Battle, la moitié suffit
    if (gameSystem === 'w40k' ? ratio < 0.5 : ratio <= 0.5) return 'half';
    return unit.left < unit.size * unit.wounds ? 'hurt' : 'intact';
}

function read() {
    try {
        const game = JSON.parse(localStorage.getItem(STORE_KEY));
        return game && Array.isArray(game.units) ? game : null;
    } catch {
        return null;
    }
}

function store(game) {
    try {
        localStorage.setItem(STORE_KEY, JSON.stringify(game));
    } catch {
        showToast("Votre navigateur refuse d'enregistrer la partie : gardez cette page ouverte.", true);
    }
}

const isStarted = game => game.turn > 1 || game.units.some(u => u.fled || u.kills > 0 || u.left < u.size * u.wounds);

/** Partie en cours ; tant que rien n'est noté, elle suit la liste ouverte et garde seulement la mission tirée. */
function currentGame(state) {
    const saved = read();
    if (saved && isStarted(saved)) return saved;
    const game = gameFrom(state);
    if (saved?.draw && saved.edition_id === game.edition_id) game.draw = saved.draw;
    return game;
}

export function clearGame() {
    localStorage.removeItem(STORE_KEY);
}

export function drawForGame(state, onDone) {
    const game = currentGame(state);
    openDrawModal({
        editionId: game.edition_id,
        editionName: game.edition_name,
        current: game.draw,
        onUse: draw => {
            store({ ...game, draw });
            onDone();
        }
    });
}

/** Ce que le journal garde d'une partie : l'état final de chaque unité, repris ensuite par les statistiques. */
function lossesOf(game) {
    return {
        turns: game.turn,
        units: game.units.map(u => ({
            uid: u.uid, unit_id: u.unit_id, name: u.name, points: u.points, size: u.size, alive: aliveModels(u),
            wounds_lost: u.left > 0 ? aliveModels(u) * u.wounds - u.left : 0,
            status: unitStatus(u, game.game_system), kills: u.kills
        }))
    };
}

/** Champs du journal tirés de la partie en cours, ou {} si elle concerne une autre armée. */
export function gameReport(state, armyName = state.army?.name, editionId = state.roster.edition_id) {
    const game = read();
    if (!game || game.army_name !== armyName || game.edition_id !== editionId || (!isStarted(game) && !game.draw)) return {};
    return {
        edition_id: game.edition_id, army_name: game.army_name, points: game.points,
        roster_id: (state.savedRosters || []).some(r => r.id === game.roster_id) ? game.roster_id : null,
        ...(game.draw ? { scenario: drawTitle(game.draw) } : {}),
        ...(isStarted(game) ? { losses: lossesOf(game) } : {})
    };
}

/** Écran allumé tant que la fenêtre du mode partie est ouverte. */
async function keepScreenOn() {
    const backdrop = document.getElementById('modalBackdrop');
    const showing = () => !backdrop.classList.contains('hidden') && document.querySelector('.play-head');
    if (!navigator.wakeLock || backdrop.dataset.wakeLock) return;
    backdrop.dataset.wakeLock = '1';
    let lock = null;
    let pending = false;
    const sync = async () => {
        if (pending) return;
        pending = true;
        try {
            if (showing() && document.visibilityState === 'visible') {
                if (!lock || lock.released) lock = await navigator.wakeLock.request('screen');
            } else if (lock) {
                await lock.release();
                lock = null;
            }
        } catch { /* batterie faible ou refus : l'écran suit son réglage habituel */ }
        pending = false;
    };
    new MutationObserver(sync).observe(backdrop, { attributes: true, attributeFilter: ['class'] });
    new MutationObserver(sync).observe(document.getElementById('modalBody'), { childList: true });
    document.addEventListener('visibilitychange', sync);
    sync();
}

/**
 * @param {object} ctx
 * @param {object} ctx.state état de la page
 * @param {(query: string) => Promise<object>} ctx.apiGet lit la progression d'une liste engagée en campagne
 * @param {(gameSystem: string, mission: string) => void} ctx.onScore ouvre la feuille de score (40K) ou les points de victoire (Battle)
 * @param {(report: object) => void} ctx.onLog ouvre le journal prérempli
 * @param {() => void} ctx.onReset efface aussi la feuille de score
 */
export function openGameMode({ state, apiGet, onScore, onLog, onReset }) {
    let game = currentGame(state);
    let campaign = null;
    const is40k = game.game_system === 'w40k';
    const save = () => store(game);

    const counter = (i, act, value, label, what, disabled) => `<div class="play-counter">
        <button type="button" class="btn btn-ghost" data-play="${act}-" data-unit="${i}" aria-label="${esc(what)} : retirer"${disabled[0] ? ' disabled' : ''}>−</button>
        <span><strong>${value}</strong><small>${label}</small></span>
        <button type="button" class="btn btn-ghost" data-play="${act}+" data-unit="${i}" aria-label="${esc(what)} : ajouter"${disabled[1] ? ' disabled' : ''}>+</button></div>`;

    /** Rang, honneurs et cicatrices gagnés en campagne : ils comptent pendant la partie. */
    function veteranHtml(uid) {
        const v = campaign?.units[uid];
        if (!v || !(v.title || v.effects.length || v.retired)) return '';
        return `<div class="play-veteran">${v.retired ? '⚠️ Perdue dans la campagne. ' : ''}${v.title ? `<strong>🎖️ ${esc(v.title)}</strong>` : ''}
            ${v.effects.map(e => `<div>${esc(e.name)}${e.text ? ` : ${esc(e.text)}` : ''}</div>`).join('')}</div>`;
    }

    function unitHtml(unit, i) {
        const status = unitStatus(unit, game.game_system);
        const badge = { half: is40k ? 'Sous la moitié' : 'Moitié ou moins', destroyed: 'Détruite', fled: 'En fuite', hurt: '', intact: '' }[status];
        const alive = aliveModels(unit);
        const full = unit.left === unit.size * unit.wounds;
        // PV restants de la figurine déjà blessée, ou de la suivante si toutes sont intactes
        const current = unit.left === 0 ? 0 : unit.left - (alive - 1) * unit.wounds;
        const notes = [...unit.items, ...unit.rules];
        return `<article class="play-unit play-${status}" data-card="${i}">
            <h4>${esc(unit.name)}${unit.general ? ' 👑' : ''}${unit.bsb ? ' 🚩' : ''} ${badge ? `<span class="play-badge">${badge}</span>` : ''}</h4>
            <p class="score-context">${esc(unit.slot)} · ${unit.points} pts</p>
            ${veteranHtml(unit.uid)}
            <div class="play-counters">
                ${unit.size > 1 ? counter(i, 'model', `${alive} / ${unit.size}`, 'figurines', `${unit.name}, figurines`, [unit.left === 0, alive === unit.size]) : ''}
                ${unit.wounds > 1 ? counter(i, 'wound', `${current} / ${unit.wounds}`, unit.size > 1 ? 'PV de la figurine touchée' : 'points de vie', `${unit.name}, points de vie`, [unit.left === 0, full]) : ''}
                ${counter(i, 'kill', unit.kills, 'unités ennemies détruites', `${unit.name}, unités ennemies détruites`, [unit.kills === 0, unit.kills >= 99])}
            </div>
            <div class="play-actions">
                <button type="button" class="btn ${unit.left === 0 ? 'btn-gold' : 'btn-danger-outline'}" data-play="destroy" data-unit="${i}" aria-pressed="${unit.left === 0}">💀 ${unit.left === 0 ? 'Remettre en jeu' : 'Détruite'}</button>
                ${is40k || unit.left === 0 ? '' : `<button type="button" class="btn ${unit.fled ? 'btn-gold' : 'btn-ghost'}" data-play="flee" data-unit="${i}" aria-pressed="${unit.fled}">🏃 ${unit.fled ? 'Ralliée' : 'En fuite'}</button>`}
            </div>
            <details><summary>Profil, équipement et règles</summary>
                ${unit.rows.length ? `<div class="table-wrap"><table class="stat-table"><thead><tr><th scope="col">Profil</th>${unit.head.map(h => `<th scope="col">${h}</th>`).join('')}</tr></thead>
                    <tbody>${unit.rows.map(([name, ...cells]) => `<tr><th scope="row">${esc(name)}</th>${cells.map(c => `<td>${esc(c)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>` : ''}
                ${unit.gear.length ? `<p><strong>Équipement :</strong> ${esc(unit.gear.join(', '))}</p>` : ''}
                ${notes.map(n => `<p><strong>${esc(n.name)}${n.text ? ' :' : ''}</strong> ${esc(n.text)}</p>`).join('')}
            </details>
        </article>`;
    }

    const summary = () => {
        const standing = game.units.filter(u => !isOut(u));
        const points = list => list.reduce((total, u) => total + u.points, 0);
        return `<strong>${standing.length} / ${game.units.length}</strong> unités en jeu, <strong>${points(standing)} / ${points(game.units)}</strong> pts`;
    };

    function render() {
        const other = isStarted(game) && (game.army_name !== state.army?.name || game.edition_id !== state.roster.edition_id || game.name !== (state.roster.name || ''));
        const canScore = is40k || !other;
        document.getElementById('modalBody').innerHTML = `
            <div class="play-head">
                <div class="play-counter play-turn">
                    <button type="button" class="btn btn-ghost" data-play="turn-" aria-label="Tour précédent">−</button>
                    <span><small>Tour</small><strong data-turn>${game.turn}</strong></span>
                    <button type="button" class="btn btn-ghost" data-play="turn+" aria-label="Tour suivant">+</button>
                </div>
                <p data-summary role="status">${summary()}</p>
            </div>
            <p class="score-context">${esc([game.name, game.army_name, game.edition_name, campaign && `campagne ${campaign.campaign}`].filter(Boolean).join(' · '))}</p>
            ${other ? '<div class="val-box warn">Cette partie a commencé avec une autre liste que celle ouverte. Terminez-la, ou choisissez « Nouvelle partie » pour jouer la liste ouverte.</div>' : ''}
            <section class="play-mission">${game.draw ? `<details open><summary>Mission et terrain</summary>${drawHtml(game.draw)}</details>` : ''}
                <button type="button" class="btn btn-ghost" data-play="draw">🎲 ${game.draw ? 'Changer la mission ou le terrain' : 'Tirer la mission et le terrain'}</button></section>
            ${game.units.length ? `<div class="play-units">${game.units.map(unitHtml).join('')}</div>`
                : '<div class="empty-state">Votre liste est vide. Ajoutez des unités ou ouvrez une de vos listes, puis revenez ici.</div>'}
            <div class="journal-bar play-end">
                ${canScore ? `<button type="button" class="btn btn-ghost" data-play="score">🏆 ${is40k ? 'Score' : 'Points de victoire'}</button>` : ''}
                <button type="button" class="btn btn-gold" data-play="log">📓 Finir et noter</button>
                <button type="button" class="btn btn-danger-outline" data-play="new">Nouvelle partie</button>
            </div>
            <p class="score-context">La partie s'enregistre dans ce navigateur au fur et à mesure. Vous pouvez fermer cette fenêtre et y revenir.</p>`;
    }

    const actions = {
        'model-': u => { u.left = (aliveModels(u) - 1) * u.wounds; },
        'model+': u => { u.left = Math.min(u.size * u.wounds, u.left + u.wounds); },
        'wound-': u => { u.left -= 1; },
        'wound+': u => { u.left += 1; },
        'kill-': u => { u.kills -= 1; },
        'kill+': u => { u.kills += 1; },
        destroy: u => {
            // « Remettre en jeu » rend l'effectif d'avant, pour réparer un appui par erreur
            if (u.left === 0) u.left = u.before || u.size * u.wounds;
            else {
                u.before = u.left;
                u.left = 0;
                u.fled = false;
            }
        },
        flee: u => { u.fled = !u.fled; }
    };

    openModal('📱 Mode partie', '', { full: true });
    const body = document.getElementById('modalBody');
    body.oninput = null;
    body.onchange = null;
    body.onclick = event => {
        const button = event.target.closest('[data-play]');
        if (!button) return;
        const act = button.dataset.play;
        if (button.dataset.unit !== undefined) {
            const i = Number(button.dataset.unit);
            actions[act](game.units[i]);
            save();
            const card = body.querySelector(`[data-card="${i}"]`);
            const open = card.querySelector('details').open;
            card.outerHTML = unitHtml(game.units[i], i);
            const fresh = body.querySelector(`[data-card="${i}"]`);
            fresh.querySelector('details').open = open;
            (fresh.querySelector(`[data-play="${act}"]:not(:disabled)`) || fresh.querySelector('[data-play="destroy"]')).focus({ preventScroll: true });
            body.querySelector('[data-summary]').innerHTML = summary();
        } else if (act === 'turn-' || act === 'turn+') {
            game.turn = Math.max(1, Math.min(MAX_TURNS, game.turn + (act === 'turn+' ? 1 : -1)));
            body.querySelector('[data-turn]').textContent = game.turn;
            save();
        } else if (act === 'draw') {
            save();
            drawForGame(state, () => openGameMode({ state, apiGet, onScore, onLog, onReset }));
        } else if (act === 'score') {
            save();
            onScore(game.game_system, game.draw ? drawTitle(game.draw) : '');
        } else if (act === 'log') {
            save();
            onLog({ ...gameReport(state, game.army_name, game.edition_id), edition_id: game.edition_id, army_name: game.army_name, points: game.points });
        } else if ((isStarted(game) || game.draw) && !button.dataset.armed) {
            // Effacement définitif : le premier clic demande confirmation
            button.dataset.armed = '1';
            button.textContent = 'Effacer pertes et score ?';
            setTimeout(() => { delete button.dataset.armed; button.textContent = 'Nouvelle partie'; }, 3500);
        } else {
            clearGame();
            onReset();
            openGameMode({ state, apiGet, onScore, onLog, onReset });
        }
    };
    render();
    keepScreenOn();
    if (state.user && game.roster_id) {
        // Sans réseau, la partie se joue quand même
        apiGet(`action=war_roster&roster_id=${encodeURIComponent(game.roster_id)}`).then(({ progress }) => {
            if (!progress || !document.querySelector('.play-head')) return;
            campaign = progress;
            render();
        }).catch(() => {});
    }
}

/** Part des points perdus par unité (0, 0.5 ou 1), pour préremplir les points de victoire de Battle. */
export function lostShares(state) {
    const game = read();
    if (!game || !isStarted(game) || game.army_name !== state.army?.name || game.edition_id !== state.roster.edition_id) return {};
    return Object.fromEntries(game.units.map(u => {
        const status = unitStatus(u, 'wfb');
        return [u.uid, isOut(u) ? 1 : status === 'half' ? 0.5 : 0];
    }));
}
