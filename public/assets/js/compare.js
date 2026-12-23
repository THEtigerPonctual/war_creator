import { escapeHtml as esc, slotLabelFr } from './unit_editor.js?v=9.4';
import { openModal } from './modals.js?v=9.4';
import { checkSummary } from './collection.js?v=9.4';

// Deux listes côte à côte : points, composition, unités, et laquelle est jouable avec la collection du joueur.

const LINK = '*lien';
const CURRENT = '*affichee';

/** Identifiant contenu dans un lien de partage, ou null si l'adresse n'en contient pas. */
export function rosterIdFromLink(text) {
    return /[?&]roster=([\w-]+)/.exec(String(text))?.[1] || null;
}

/** Effectifs et points par unité, régiments identiques additionnés. */
export function unitTotals(evaluation) {
    const totals = new Map();
    for (const entry of evaluation.entries) {
        const key = entry.unit_id.replace(/^merc__/, '');
        const unit = totals.get(key) || { name: entry.name, count: 0, models: 0, points: 0 };
        unit.count += 1;
        unit.models += entry.size;
        unit.points += entry.costs.total;
        totals.set(key, unit);
    }
    return totals;
}

export function openCompareModal({ state, apiGet, apiPost }) {
    const saved = state.savedRosters || [];
    const choices = [
        [CURRENT, `Liste affichée : ${state.roster.name}`],
        ...saved.map(r => [r.id, `${r.name} (${r.total_points} pts)`]),
        [LINK, 'Lien de partage d\'une autre liste…']
    ];
    const other = saved.find(r => r.id !== state.roster.id)?.id || LINK;
    const picker = (side, label, value) => `<div>
        <label class="journal-field"><span>${label}</span><select data-side="${side}">${choices.map(([id, text]) => `<option value="${esc(id)}"${id === value ? ' selected' : ''}>${esc(text)}</option>`).join('')}</select></label>
        <label class="journal-field${value === LINK ? '' : ' hidden'}" data-link-field="${side}"><span>Lien de partage</span><input type="url" data-link="${side}" placeholder="https://…?roster=…"></label>
    </div>`;
    openModal('🆚 Comparer deux listes', `
        <div class="compare-pickers">${picker('a', 'Liste A', CURRENT)}${picker('b', 'Liste B', other)}</div>
        <div id="compareResult" role="status"></div>`, { wide: true });
    const body = document.getElementById('modalBody');
    const result = document.getElementById('compareResult');

    /** Liste évaluée et comparée à la collection ; null tant qu'aucun lien n'est collé. */
    async function load(side) {
        const choice = body.querySelector(`[data-side="${side}"]`).value;
        let roster = state.roster;
        let evaluation;
        if (choice === CURRENT) {
            evaluation = (await apiPost('evaluate', roster)).evaluation;
        } else {
            const link = body.querySelector(`[data-link="${side}"]`).value.trim();
            if (choice === LINK && !link) return null;
            const id = choice === LINK ? rosterIdFromLink(link) : choice;
            if (!id) throw new Error('Ce lien ne mène pas à une liste partagée. Il doit contenir « ?roster= ».');
            ({ roster, evaluation } = await apiGet(`action=roster&id=${encodeURIComponent(id)}`));
        }
        const check = state.user ? (await apiPost('collection_check', roster)).check : null;
        return { roster, evaluation, check };
    }

    function render(lists) {
        const row = (label, values) => `<tr${String(values[0]) === String(values[1]) ? '' : ' class="compare-diff"'}><th scope="row">${label}</th>${values.map(v => `<td>${v}</td>`).join('')}</tr>`;
        const each = read => lists.map(read);
        const evs = each(l => l.evaluation);
        const isBattle = evs.some(e => e.game_system !== 'w40k');
        const magic = (e, key) => (e.game_system === 'w40k' ? '–' : e.magic_summary?.[key] ?? '–');
        const slots = [...new Set(evs.flatMap(e => Object.keys(e.category_points || {})))]
            .filter(slot => slot !== 'mercenaries' && evs.some(e => e.category_points?.[slot]));
        const units = evs.map(unitTotals);
        const keys = [...new Set(units.flatMap(u => [...u.keys()]))];
        const unitCell = unit => (unit ? `${unit.count > 1 ? `${unit.count} unités, ` : ''}${unit.models} fig.<br><small>${unit.points} pts</small>` : '–');
        const head = first => `<thead><tr><th scope="col">${first}</th>${lists.map((l, i) => `<th scope="col">${'AB'[i]}<br><small>${esc(l.roster.name)}</small></th>`).join('')}</tr></thead>`;
        const editionName = e => esc(e.edition_name || '');

        result.innerHTML = `
            <div class="table-wrap"><table class="journal-table compare-table">${head('Liste')}<tbody>
                ${row('Armée', each(l => esc(state.armiesIndex.find(a => a.id === l.roster.army_id)?.name || l.roster.army_id)))}
                ${row('Version', evs.map(editionName))}
                ${row('Points', each(l => `${l.evaluation.total_points} / ${l.roster.points_limit}`))}
                ${row('Règles', evs.map(e => (e.valid ? '✓ Respectées' : `✗ ${(e.errors || []).length} à corriger`)))}
                ${row('Figurines', evs.map(e => e.total_models))}
                ${row('Personnages', evs.map(e => e.character_count))}
                ${row('Unités', evs.map(e => e.unit_count))}
                ${isBattle ? row('Dés de pouvoir', evs.map(e => magic(e, 'total_casting_dice'))) + row('Dés de dissipation', evs.map(e => magic(e, 'total_dispel_dice'))) : ''}
                ${slots.map(slot => row(`Points ${esc(slotLabelFr(slot))}`, evs.map(e => e.category_points?.[slot] || 0))).join('')}
                ${lists[0].check ? row('Jouable avec ma collection', each(l => (l.check.needed && !l.check.missing ? '✓ ' : '') + checkSummary(l.check)))
                    + row('Figurines peintes', each(l => `${l.check.painted} / ${l.check.needed}`)) : ''}
            </tbody></table></div>
            ${lists[0].check ? '' : '<p class="score-context">Connectez-vous et remplissez votre collection pour savoir laquelle vous pouvez jouer.</p>'}
            ${keys.length ? `<div class="table-wrap"><table class="journal-table compare-table">${head('Unité')}<tbody>
                ${keys.map(key => row(esc((units[0].get(key) || units[1].get(key)).name), units.map(u => unitCell(u.get(key))))).join('')}
            </tbody></table></div>` : ''}
            <p class="score-context">Les lignes marquées d'un trait doré diffèrent entre les deux listes.</p>`;
    }

    let turn = 0;
    async function update() {
        const mine = ++turn;
        result.innerHTML = '<div class="empty-state">Comparaison en cours…</div>';
        let html = '';
        try {
            const lists = await Promise.all([load('a'), load('b')]);
            if (mine !== turn || !result.isConnected) return;
            if (lists.every(Boolean)) {
                render(lists);
                return;
            }
            html = '<div class="empty-state">Collez le lien de partage de la liste à comparer.</div>';
        } catch (err) {
            if (mine !== turn) return;
            html = `<div class="val-box err">${esc(err.message)}</div>`;
        }
        result.innerHTML = html;
    }

    body.onchange = event => {
        const { side, link } = event.target.dataset;
        if (side) body.querySelector(`[data-link-field="${side}"]`).classList.toggle('hidden', event.target.value !== LINK);
        if (side || link) update();
    };
    return update();
}
