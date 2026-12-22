import { escapeHtml as esc } from './unit_editor.js?v=8.9';
import { openModal, showToast } from './modals.js?v=8.9';

// Journal des parties Battle et 40K : bilan, historique et saisie d'un résultat.

const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const today = () => {
    const now = new Date();
    return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};
const frenchDate = iso => iso.split('-').reverse().join('/');
const plural = (n, word) => `${n} ${word}${n > 1 ? 's' : ''}`;

/** Victoires, défaites, égalités et taux de victoire d'un ensemble de parties. */
export function record(games) {
    const count = result => games.filter(g => g.result === result).length;
    const wins = count('win');
    return { played: games.length, wins, losses: count('loss'), draws: count('draw'), rate: games.length ? Math.round(100 * wins / games.length) : 0 };
}

/** Bilan par armée jouée ou affrontée, de la plus fréquente à la plus rare. */
export function recordBy(games, key) {
    const groups = new Map();
    for (const game of games) {
        if (game[key]) groups.set(game[key], [...(groups.get(game[key]) || []), game]);
    }
    return [...groups].map(([name, list]) => ({ name, ...record(list) })).sort((a, b) => b.played - a.played || a.name.localeCompare(b.name));
}

/**
 * @param {object} ctx
 * @param {object} ctx.state état de la page (liste ouverte, listes enregistrées, éditions)
 * @param {{score_for?: number, score_against?: number, result?: string}|null} ctx.prefill ouvre directement la saisie
 */
export async function openJournalModal({ state, apiGet, apiPost, prefill = null }) {
    openModal('📓 Journal de parties', '<div class="empty-state">Chargement du journal…</div>', { wide: true });
    let games = (await apiGet('action=journal_list')).games;
    let filter = 'all';
    const body = document.getElementById('modalBody');

    const breakdown = (title, rows) => rows.length ? `<section class="sim-box"><h4>${title}</h4><table class="journal-table">
        <thead><tr><th scope="col">Armée</th><th scope="col">Parties</th><th scope="col">V / D / É</th><th scope="col">Victoires</th></tr></thead>
        <tbody>${rows.slice(0, 8).map(r => `<tr><th scope="row">${esc(r.name)}</th><td>${r.played}</td><td>${r.wins} / ${r.losses} / ${r.draws}</td><td>${r.rate} %</td></tr>`).join('')}</tbody></table></section>` : '';

    const row = g => {
        const score = g.score_for !== null && g.score_against !== null ? ` ${g.score_for} à ${g.score_against}` : '';
        const against = [g.opponent, g.opponent_army].filter(Boolean).join(', ');
        const edition = state.editions.find(e => e.id === g.edition_id);
        const details = [frenchDate(g.played_on), edition?.name, g.points ? `${g.points} pts` : '', g.roster_name, g.scenario].filter(Boolean);
        return `<article class="saved-roster-row"><div class="journal-text">
            <strong>${esc(g.army_name)}</strong>${against ? ` contre ${esc(against)}` : ''}
            <span class="journal-result journal-${g.result}">${RESULT[g.result]}${score}</span>
            <small>${esc(details.join(' · '))}</small>
            ${g.notes ? `<details><summary>Notes</summary><p>${esc(g.notes).replaceAll('\n', '<br>')}</p></details>` : ''}</div>
            <div class="journal-actions"><button type="button" class="btn btn-sm btn-ghost" data-journal="edit" data-id="${g.id}">Modifier</button>
            <button type="button" class="btn btn-sm btn-danger-outline" data-journal="delete" data-id="${g.id}">Supprimer</button></div></article>`;
    };

    function showList() {
        const shown = filter === 'all' ? games : games.filter(g => g.game_system === filter);
        const total = record(shown);
        body.innerHTML = `<div class="journal-bar">
                <button type="button" class="btn btn-gold" data-journal="new">➕ Ajouter une partie</button>
                <label>Jeu <select id="journalFilter">${[['all', 'Tous'], ['wfb', 'Battle'], ['w40k', '40K']].map(([v, l]) => `<option value="${v}"${v === filter ? ' selected' : ''}>${l}</option>`).join('')}</select></label>
            </div>
            ${shown.length ? `<div class="analytics-grid">
                <div class="kpi-card"><small>Parties</small><strong>${total.played}</strong></div>
                <div class="kpi-card"><small>V / D / É</small><strong>${total.wins} / ${total.losses} / ${total.draws}</strong></div>
                <div class="kpi-card"><small>Victoires</small><strong>${total.rate} %</strong></div>
                <div class="kpi-card"><small>5 dernières</small><strong>${shown.slice(0, 5).map(g => RESULT[g.result][0]).join(' ')}</strong></div></div>
                <div class="sim-grid">${breakdown('Mes armées', recordBy(shown, 'army_name'))}${breakdown('Armées affrontées', recordBy(shown, 'opponent_army'))}</div>
                ${shown.map(row).join('')}`
            : '<div class="empty-state">Aucune partie notée. Ajoutez votre dernière bataille pour commencer votre bilan.</div>'}`;
    }

    function showForm(game) {
        const editing = !!game.id;
        const value = key => esc(String(game[key] ?? ''));
        const field = (label, control) => `<label class="journal-field"><span>${label}</span>${control}</label>`;
        const input = (key, attrs) => `<input name="${key}" value="${value(key)}" ${attrs}>`;
        const rosters = state.savedRosters || [];
        const armies = [...new Set([...state.armiesBySystem.wfb, ...state.armiesBySystem.w40k].map(a => a.name))].sort((a, b) => a.localeCompare(b));
        const editions = state.editions.map(e => `<option value="${esc(e.id)}"${e.id === game.edition_id ? ' selected' : ''}>${esc(e.name)}</option>`).join('');
        body.innerHTML = `<form id="journalForm">
            <h4>${editing ? 'Modifier la partie' : 'Nouvelle partie'}</h4>
            <div class="journal-form">
                ${field('Date', input('played_on', 'type="date" required'))}
                ${field('Résultat', `<select name="result" required><option value="" disabled${game.result ? '' : ' selected'}>À choisir</option>${Object.entries(RESULT).map(([v, l]) => `<option value="${v}"${v === game.result ? ' selected' : ''}>${l}</option>`).join('')}</select>`)}
                ${field('Mon score', input('score_for', 'type="number" min="-99999" max="99999"'))}
                ${field('Score adverse', input('score_against', 'type="number" min="-99999" max="99999"'))}
                ${field('Liste jouée', `<select name="roster_id"><option value="">Aucune liste enregistrée</option>${rosters.map(r => `<option value="${esc(r.id)}"${r.id === game.roster_id ? ' selected' : ''}>${esc(r.name)}</option>`).join('')}</select>`)}
                ${field('Mon armée', input('army_name', 'type="text" maxlength="120" list="journalArmies" required'))}
                ${field('Version', `<select name="edition_id">${editions}</select>`)}
                ${field('Format (pts)', input('points', 'type="number" min="0" max="50000"'))}
                ${field('Adversaire (pseudo plutôt que nom complet)', input('opponent', 'type="text" maxlength="80"'))}
                ${field('Armée adverse', input('opponent_army', 'type="text" maxlength="120" list="journalArmies"'))}
                ${field('Scénario', input('scenario', 'type="text" maxlength="120"'))}
            </div>
            <datalist id="journalArmies">${armies.map(a => `<option value="${esc(a)}"></option>`).join('')}</datalist>
            ${field('Notes (moments forts, leçons à retenir)', `<textarea name="notes" rows="4" maxlength="4000">${value('notes')}</textarea>`)}
            <div class="journal-bar"><button type="submit" class="btn btn-gold">Enregistrer la partie</button><button type="button" class="btn btn-ghost" data-journal="list">Annuler</button></div>
        </form>`;
        body.scrollTop = 0;
        const form = document.getElementById('journalForm');
        form.roster_id.addEventListener('change', () => {
            const roster = rosters.find(r => r.id === form.roster_id.value);
            if (!roster) return;
            form.army_name.value = roster.army_name;
            form.edition_id.value = roster.edition_id;
            form.points.value = roster.points_limit;
        });
        form.addEventListener('submit', async event => {
            event.preventDefault();
            const data = Object.fromEntries(new FormData(form));
            const roster = rosters.find(r => r.id === data.roster_id);
            const button = form.querySelector('[type="submit"]');
            button.disabled = true;
            try {
                games = (await apiPost('journal_save', {
                    ...data,
                    id: game.id || 0,
                    // Le nom d'une liste supprimée depuis reste attaché à la partie.
                    roster_name: roster?.name || (editing && !game.roster_id ? game.roster_name : ''),
                    game_system: state.editions.find(e => e.id === data.edition_id)?.game_system || 'wfb'
                })).games;
                showToast('Partie enregistrée.');
                showList();
            } catch (err) {
                showToast(err.message, true);
                button.disabled = false;
            }
        });
    }

    const blank = () => ({
        played_on: today(),
        army_name: state.army?.name || '',
        edition_id: state.roster.edition_id,
        points: state.roster.points_limit,
        roster_id: (state.savedRosters || []).some(r => r.id === state.roster.id) ? state.roster.id : null
    });

    async function remove(button) {
        // Suppression définitive : le premier clic demande confirmation.
        if (!button.dataset.armed) {
            button.dataset.armed = '1';
            button.textContent = 'Confirmer ?';
            setTimeout(() => { delete button.dataset.armed; button.textContent = 'Supprimer'; }, 3500);
            return;
        }
        try {
            games = (await apiPost('journal_delete', { id: Number(button.dataset.id) })).games;
            showToast('Partie supprimée.');
            showList();
        } catch (err) {
            showToast(err.message, true);
        }
    }

    // La fenêtre est partagée avec les autres outils : on n'écoute que nos propres boutons.
    body.onclick = event => {
        const button = event.target.closest('[data-journal]');
        if (!button) return;
        const game = games.find(g => g.id === Number(button.dataset.id));
        ({ new: () => showForm(blank()), list: showList, edit: () => showForm(game), delete: () => remove(button) })[button.dataset.journal]();
    };
    body.onchange = event => {
        if (event.target.id === 'journalFilter') {
            filter = event.target.value;
            showList();
        }
    };

    if (prefill) showForm({ ...blank(), ...prefill });
    else showList();
}
