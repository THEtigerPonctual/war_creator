import { escapeHtml as esc } from './unit_editor.js?v=9.2';
import { openModal, showToast } from './modals.js?v=9.2';

// Collection de figurines du joueur, avancement de la peinture, et ce qui manque pour jouer la liste affichée.

const STATES = [['to_build', 'À monter'], ['to_paint', 'À peindre'], ['painted', 'Peintes']];
const MAX_COUNT = 999;
const plural = (n, word) => `${n} ${word}${n > 1 ? 's' : ''}`;
const total = item => STATES.reduce((sum, [key]) => sum + item[key], 0);
const whole = value => Math.max(0, Math.min(MAX_COUNT, parseInt(value, 10) || 0));
const percent = (part, all) => (all ? Math.floor(100 * part / all) : 0);

/** Verdict en une phrase : la liste est-elle jouable avec la collection ? */
export function checkSummary(check) {
    if (!check.needed) return 'Liste vide';
    return check.missing ? `Il manque ${plural(check.missing, 'figurine')} sur ${check.needed}` : 'Toutes les figurines sont là';
}

/**
 * @param {object} ctx
 * @param {'items'|'roster'} ctx.tab onglet ouvert en premier
 */
export async function openCollectionModal({ state, apiGet, apiPost, ensureBestiary, tab = 'items' }) {
    const system = state.roster.game_system;
    const title = `🎨 Ma collection ${system === 'w40k' ? '40K' : 'Battle'}`;
    openModal(title, '<div class="empty-state" id="collectionLoading">Chargement de la collection…</div>', { wide: true });
    const body = document.getElementById('modalBody');
    const [units, saved] = await Promise.all([ensureBestiary(), apiGet('action=collection_list')]);
    if (!document.getElementById('collectionLoading')) return; // une autre fenêtre a été ouverte entre-temps

    const armies = state.armiesBySystem[system];
    const armyOf = id => armies.find(a => a.id === id);
    const unitOf = new Map(units.map(u => [u.id, u]));
    const items = new Map(saved.items.filter(i => armyOf(i.army_id)).map(i => [i.unit_id, i]));
    const nameOf = item => unitOf.get(item.unit_id)?.name || item.unit_id;
    let filter = 'all';
    let step = '1';
    let addArmy = state.roster.army_id;

    // Un seul envoi à la fois : les clics faits pendant un envoi partent ensemble dans le suivant.
    const dirty = new Set();
    let sending = null;
    const sync = () => (sending ??= send().finally(() => { sending = null; }));
    async function send() {
        try {
            while (dirty.size) {
                const batch = [...dirty].slice(0, 200);
                batch.forEach(id => dirty.delete(id));
                try {
                    await apiPost('collection_save', { items: batch.map(id => items.get(id)) });
                } catch (err) {
                    batch.forEach(id => dirty.add(id));
                    throw err;
                }
                batch.filter(id => !dirty.has(id) && total(items.get(id)) === 0).forEach(id => items.delete(id));
            }
        } catch (err) {
            showToast(`Collection non enregistrée : ${err.message}`, true, { label: 'Réessayer', onClick: sync });
        }
    }
    const change = (...ids) => {
        ids.forEach(id => dirty.add(id));
        return sync();
    };

    const tabs = () => `<div class="cat-tabs collection-tabs">${[['items', 'Mes figurines'], ['roster', 'Pour ma liste']].map(([id, label]) =>
        `<button type="button" class="cat-tab${id === tab ? ' active' : ''}" aria-pressed="${id === tab}" data-coll-tab="${id}">${label}</button>`).join('')}</div>`;

    // ---- Onglet « Mes figurines » ----

    const owned = () => [...items.values()].filter(i => total(i) > 0);

    function summary() {
        const sums = Object.fromEntries(STATES.map(([key]) => [key, owned().reduce((sum, i) => sum + i[key], 0)]));
        const all = total(sums);
        const done = percent(sums.painted, all);
        return `<div class="analytics-grid">
                <div class="kpi-card"><small>Figurines</small><strong>${all}</strong></div>
                ${STATES.map(([key, label]) => `<div class="kpi-card"><small>${label}</small><strong>${sums[key]}</strong></div>`).join('')}
            </div>
            <div class="collection-progress"><div class="pts-bar-track"><div class="pts-bar-fill" style="width:${done}%"></div></div><span>${done} % peint</span></div>`;
    }

    const matches = item => filter === 'all' || (filter === 'painted' ? item.painted === total(item) : item[filter] > 0);

    function row(item) {
        const name = esc(nameOf(item));
        return `<div class="collection-row" data-unit="${esc(item.unit_id)}">
            <div class="collection-name"><strong>${name}</strong> <small data-count>${plural(total(item), 'figurine')}</small></div>
            <div class="collection-steps">${STATES.map(([key, label], i) => `
                <label><span>${label}</span><input type="number" inputmode="numeric" min="0" max="${MAX_COUNT}" value="${item[key]}" data-count-of="${key}" aria-label="${name}, ${label.toLowerCase()}"></label>
                ${i < 2 ? `<button type="button" class="btn btn-ghost" data-advance="${i}"${item[key] ? '' : ' disabled'}
                    title="${i ? 'Peintes' : 'Montées'}" aria-label="${name} : ${i ? 'marquer comme peintes' : 'marquer comme montées'}">→</button>` : ''}`).join('')}
            </div>
            <button type="button" class="btn-icon" data-remove title="Retirer de la collection" aria-label="Retirer ${name} de la collection">✕</button>
        </div>`;
    }

    function rows() {
        const shown = owned().filter(matches);
        if (!shown.length) {
            return `<div class="empty-state">${owned().length ? 'Aucune unité dans ce cas.' : 'Votre collection est vide. Ajoutez vos premières figurines ci-dessus, ou passez par « Pour ma liste ».'}</div>`;
        }
        return armies.map(army => {
            const list = shown.filter(i => i.army_id === army.id).sort((a, b) => nameOf(a).localeCompare(nameOf(b)));
            return list.length ? `<section><h4 class="collection-army">${esc(`${army.emblem} ${army.name}`)}</h4>${list.map(row).join('')}</section>` : '';
        }).join('');
    }

    const option = (value, label, current) => `<option value="${esc(value)}"${value === current ? ' selected' : ''}>${esc(label)}</option>`;
    const unitOptions = () => units.filter(u => u.army_id === addArmy).map(u => option(u.id, u.name)).join('');

    function renderItems() {
        body.innerHTML = `${tabs()}
            <div data-summary>${summary()}</div>
            <form class="collection-add" id="collectionAdd">
                <label class="journal-field"><span>Armée</span><select name="army">${armies.map(a => option(a.id, a.name, addArmy)).join('')}</select></label>
                <label class="journal-field"><span>Unité</span><select name="unit">${unitOptions()}</select></label>
                <label class="journal-field"><span>Nombre</span><input name="count" type="number" inputmode="numeric" min="1" max="${MAX_COUNT}" value="1" required></label>
                <label class="journal-field"><span>État</span><select name="state">${STATES.map(([key, label]) => option(key, label, 'to_paint')).join('')}</select></label>
                <button type="submit" class="btn btn-gold">Ajouter</button>
            </form>
            <div class="journal-bar">
                <label>Afficher <select data-filter>${[['all', 'Tout'], ['to_build', 'Reste à monter'], ['to_paint', 'Reste à peindre'], ['painted', 'Tout peint']].map(([v, l]) => option(v, l, filter)).join('')}</select></label>
                <label>La flèche → avance <select data-step>${[['1', '1 figurine'], ['5', '5 figurines'], ['10', '10 figurines'], ['all', "toute l'unité"]].map(([v, l]) => option(v, l, step)).join('')}</select></label>
            </div>
            <div data-rows>${rows()}</div>`;
    }

    /** Met la ligne à jour sans la redessiner, pour garder le champ actif au clavier. */
    function refresh(item) {
        const el = body.querySelector(`[data-unit="${CSS.escape(item.unit_id)}"]`);
        if (el) {
            el.querySelector('[data-count]').textContent = plural(total(item), 'figurine');
            STATES.forEach(([key], i) => {
                el.querySelector(`[data-count-of="${key}"]`).value = item[key];
                const arrow = el.querySelector(`[data-advance="${i}"]`);
                if (arrow) arrow.disabled = !item[key];
            });
        }
        const box = body.querySelector('[data-summary]');
        if (box) box.innerHTML = summary();
    }

    /** Ajoute des figurines à une unité, déjà présente ou non. */
    function add(unitId, armyId, key, count) {
        const item = items.get(unitId) || { unit_id: unitId, army_id: armyId, to_build: 0, to_paint: 0, painted: 0 };
        item[key] = whole(item[key] + count);
        items.set(unitId, item);
    }

    // ---- Onglet « Pour ma liste » ----

    async function renderRoster() {
        body.innerHTML = `${tabs()}<div class="empty-state">Vérification de la liste…</div>`;
        await sync();
        const { check } = await apiPost('collection_check', state.roster);
        if (tab !== 'roster' || !body.querySelector('.collection-tabs')) return;
        if (!check.needed) {
            body.innerHTML = `${tabs()}<div class="empty-state">La liste affichée est vide. Composez-la, puis revenez voir ce qui vous manque.</div>`;
            return;
        }
        const painted = check.painted === check.needed ? 'Elle est entièrement peinte.' : `${check.painted} sur ${check.needed} sont peintes.`;
        body.innerHTML = `${tabs()}
            <p class="score-context">Liste affichée : <strong>${esc(state.roster.name)}</strong></p>
            <div class="val-box ${check.missing ? 'warn' : 'ok'}" role="status"><strong>${checkSummary(check)}.</strong> ${painted}</div>
            <div class="table-wrap"><table class="journal-table">
                <thead><tr><th scope="col">Unité</th><th scope="col">Il faut</th><th scope="col">J'ai</th><th scope="col">Peintes</th><th scope="col">Manque</th></tr></thead>
                <tbody>${check.units.map(u => `<tr><th scope="row">${esc(u.name)}</th><td>${u.needed}</td><td>${u.owned}</td><td>${u.painted}</td>
                    <td>${u.missing ? `<strong class="collection-missing">${u.missing}</strong>` : '✓'}</td></tr>`).join('')}</tbody>
            </table></div>
            ${check.missing ? `<form class="journal-bar collection-fill" id="collectionFill">
                <label>Je les ai déjà : les ajouter comme <select name="state">${STATES.map(([key, label]) => option(key, label.toLowerCase(), 'to_paint')).join('')}</select></label>
                <button type="submit" class="btn btn-gold">Ajouter ${plural(check.missing, 'figurine')}</button>
            </form>` : ''}
            <p class="score-context">Le calcul compte les figurines de chaque unité. Il ne vérifie ni les montures, ni les armes. Une unité présente dans deux livres d'une même gamme sert aux deux.</p>`;
        document.getElementById('collectionFill')?.addEventListener('submit', async event => {
            event.preventDefault();
            const key = event.target.elements.state.value;
            event.target.querySelector('[type="submit"]').disabled = true;
            const missing = check.units.filter(u => u.missing);
            missing.forEach(u => add(u.unit_id, u.army_id, key, u.missing));
            await change(...missing.map(u => u.unit_id));
            await show();
        });
    }

    async function show() {
        if (tab === 'items') {
            renderItems();
            return;
        }
        try {
            await renderRoster();
        } catch (err) {
            showToast(err.message, true);
            tab = 'items';
            renderItems();
        }
    }

    // La fenêtre est partagée avec les autres outils : on n'écoute que nos propres éléments.
    body.onclick = event => {
        const tabButton = event.target.closest('[data-coll-tab]');
        if (tabButton) {
            tab = tabButton.dataset.collTab;
            show();
            return;
        }
        const item = items.get(event.target.closest('[data-unit]')?.dataset.unit);
        if (!item) return;
        const arrow = event.target.closest('[data-advance]');
        if (arrow) {
            const [from, to] = [STATES[arrow.dataset.advance][0], STATES[Number(arrow.dataset.advance) + 1][0]];
            const moved = Math.min(item[from], step === 'all' ? MAX_COUNT : Number(step), MAX_COUNT - item[to]);
            item[from] -= moved;
            item[to] += moved;
            refresh(item);
            change(item.unit_id);
        } else if (event.target.closest('[data-remove]')) {
            const before = { ...item };
            STATES.forEach(([key]) => { item[key] = 0; });
            body.querySelector('[data-rows]').innerHTML = rows();
            refresh(item);
            change(item.unit_id);
            showToast(`${nameOf(item)} : unité retirée.`, false, {
                label: 'Annuler',
                onClick: () => {
                    items.set(before.unit_id, before);
                    change(before.unit_id);
                    if (tab === 'items' && body.querySelector('[data-rows]')) renderItems();
                }
            });
        }
    };
    body.onchange = event => {
        const field = event.target;
        if (field.dataset.countOf) {
            const item = items.get(field.closest('[data-unit]').dataset.unit);
            item[field.dataset.countOf] = whole(field.value);
            refresh(item);
            change(item.unit_id);
        } else if (field.matches('[data-filter]')) {
            filter = field.value;
            body.querySelector('[data-rows]').innerHTML = rows();
        } else if (field.matches('[data-step]')) {
            step = field.value;
        } else if (field.form?.id === 'collectionAdd' && field.name === 'army') {
            addArmy = field.value;
            field.form.elements.unit.innerHTML = unitOptions();
        }
    };
    body.onsubmit = event => {
        if (event.target.id !== 'collectionAdd') return;
        event.preventDefault();
        const { unit, count, state: key } = event.target.elements;
        if (!unit.value) return;
        const added = whole(count.value);
        add(unit.value, addArmy, key.value, added);
        change(unit.value);
        filter = 'all';
        const chosen = [unit.value, key.value];
        renderItems();
        const form = document.getElementById('collectionAdd');
        [form.elements.unit.value, form.elements.state.value] = chosen;
        form.elements.unit.focus();
        showToast(`${plural(added, 'figurine')} : ${nameOf(items.get(chosen[0]))}.`);
    };

    await show();
}
