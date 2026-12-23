import { escapeHtml as esc } from './unit_editor.js?v=9.8';
import { openModal, showToast } from './modals.js?v=9.8';
import { record, statsHtml } from './journal_stats.js?v=9.8';

// Journal des parties Battle et 40K : bilan, historique et saisie d'un résultat.

const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const today = () => {
    const now = new Date();
    return new Date(now.getTime() - now.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
};
const frenchDate = iso => iso.split('-').reverse().join('/');

/**
 * @param {object} ctx
 * @param {object} ctx.state état de la page (liste ouverte, listes sauvegardées, éditions)
 * @param {{score_for?: number, score_against?: number, result?: string, losses?: object}|null} ctx.prefill ouvre directement la saisie
 * @param {(start: {army: string, game: number}) => void} ctx.onCampaign porte la partie enregistrée dans la campagne de la liste
 * @param {() => void} ctx.onLogged appelé quand une partie arrivée avec ses pertes est enregistrée
 */
export async function openJournalModal({ state, apiGet, apiPost, prefill = null, onCampaign, onLogged = () => {} }) {
    openModal('📓 Journal de parties', '<div class="empty-state">Chargement du journal…</div>', { wide: true });
    let games = (await apiGet('action=journal_list')).games;
    let filter = 'all';
    let year = 'all';
    let stats = false;
    const body = document.getElementById('modalBody');

    const STATUS = { half: 'moitié ou moins', destroyed: 'détruite', fled: 'en fuite' };
    const lossesHtml = losses => {
        const units = (losses?.units || []).filter(u => u.status !== 'intact' || u.kills);
        const line = u => [STATUS[u.status], u.size > 1 && u.alive < u.size && u.alive ? `${u.alive} / ${u.size} figurines` : '',
            u.wounds_lost ? `${u.wounds_lost} PV perdu${u.wounds_lost > 1 ? 's' : ''}` : '',
            u.kills ? `${u.kills} ennemi${u.kills > 1 ? 's' : ''} détruit${u.kills > 1 ? 's' : ''}` : ''].filter(Boolean).join(', ');
        return units.length ? `<details><summary>Pertes et faits d'armes</summary><ul class="journal-losses">${units.map(u => `<li>${esc(u.name)} : ${line(u)}</li>`).join('')}</ul></details>` : '';
    };

    const row = g => {
        const score = g.score_for !== null && g.score_against !== null ? ` ${g.score_for} à ${g.score_against}` : '';
        const against = [g.opponent, g.opponent_army].filter(Boolean).join(', ');
        const edition = state.editions.find(e => e.id === g.edition_id);
        const details = [frenchDate(g.played_on), edition?.name, g.points ? `${g.points} pts` : '', g.roster_name, g.scenario].filter(Boolean);
        return `<article class="saved-roster-row"><div class="journal-text">
            <strong>${esc(g.army_name)}</strong>${against ? ` contre ${esc(against)}` : ''}
            <span class="journal-result journal-${g.result}">${RESULT[g.result]}${score}</span>
            <small>${esc(details.join(' · '))}</small>
            ${g.notes ? `<details><summary>Notes</summary><p>${esc(g.notes).replaceAll('\n', '<br>')}</p></details>` : ''}${lossesHtml(g.losses)}</div>
            <div class="journal-actions"><button type="button" class="btn btn-sm btn-ghost" data-journal="edit" data-id="${g.id}">Modifier</button>
            <button type="button" class="btn btn-sm btn-danger-outline" data-journal="delete" data-id="${g.id}">Supprimer</button></div></article>`;
    };

    function showList() {
        const years = [...new Set(games.map(g => g.played_on.slice(0, 4)))];
        const shown = games.filter(g => (filter === 'all' || g.game_system === filter) && (year === 'all' || g.played_on.startsWith(year)));
        const total = record(shown);
        const select = (id, label, value, options) => `<label>${label} <select id="${id}">${options.map(([v, l]) => `<option value="${v}"${v === value ? ' selected' : ''}>${l}</option>`).join('')}</select></label>`;
        body.innerHTML = `<div class="journal-bar">
                <button type="button" class="btn btn-gold" data-journal="new">➕ Ajouter une partie</button>
                ${games.length ? `<button type="button" class="btn btn-ghost" data-journal="stats">${stats ? '📓 Parties' : '📊 Statistiques'}</button>` : ''}
                ${select('journalFilter', 'Jeu', filter, [['all', 'Tous'], ['wfb', 'Battle'], ['w40k', '40K']])}
                ${years.length > 1 ? select('journalYear', 'Année', year, [['all', 'Toutes'], ...years.map(y => [y, y])]) : ''}
            </div>
            ${!shown.length ? `<div class="empty-state">${games.length ? 'Aucune partie pour ce choix.' : 'Aucune partie notée. Ajoutez votre dernière bataille pour commencer votre bilan.'}</div>`
            : stats ? statsHtml(shown, state.editions) : `<div class="analytics-grid">
                <div class="kpi-card"><small>Parties</small><strong>${total.played}</strong></div>
                <div class="kpi-card"><small>V / D / É</small><strong>${total.wins} / ${total.losses} / ${total.draws}</strong></div>
                <div class="kpi-card"><small>Victoires</small><strong>${total.rate} %</strong></div>
                <div class="kpi-card"><small>5 dernières</small><strong>${shown.slice(0, 5).map(g => RESULT[g.result][0]).join(' ')}</strong></div></div>
                ${shown.map(row).join('')}`}`;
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
            ${!editing && game.losses ? '<p class="score-context">Les pertes notées en mode partie seront gardées avec le résultat.</p>' : ''}
            <div class="journal-form">
                ${field('Date', input('played_on', 'type="date" required'))}
                ${field('Résultat', `<select name="result" required><option value="" disabled${game.result ? '' : ' selected'}>À choisir</option>${Object.entries(RESULT).map(([v, l]) => `<option value="${v}"${v === game.result ? ' selected' : ''}>${l}</option>`).join('')}</select>`)}
                ${field('Mon score', input('score_for', 'type="number" min="-99999" max="99999"'))}
                ${field('Score adverse', input('score_against', 'type="number" min="-99999" max="99999"'))}
                ${field('Liste jouée', `<select name="roster_id"><option value="">Aucune liste sauvegardée</option>${rosters.map(r => `<option value="${esc(r.id)}"${r.id === game.roster_id ? ' selected' : ''}>${esc(r.name)}</option>`).join('')}</select>`)}
                ${field('Mon armée', input('army_name', 'type="text" maxlength="120" list="journalArmies" required'))}
                ${field('Version', `<select name="edition_id">${editions}</select>`)}
                ${field('Format (pts)', input('points', 'type="number" min="0" max="50000"'))}
                ${field('Adversaire (pseudo plutôt que nom complet)', input('opponent', 'type="text" maxlength="80"'))}
                ${field('Armée adverse', input('opponent_army', 'type="text" maxlength="120" list="journalArmies"'))}
                ${field('Scénario', input('scenario', 'type="text" maxlength="120"'))}
            </div>
            <datalist id="journalArmies">${armies.map(a => `<option value="${esc(a)}"></option>`).join('')}</datalist>
            <div data-campaign></div>
            ${field('Notes (moments forts, leçons à retenir)', `<textarea name="notes" rows="4" maxlength="4000">${value('notes')}</textarea>`)}
            <div class="journal-bar"><button type="submit" class="btn btn-gold">Enregistrer la partie</button><button type="button" class="btn btn-ghost" data-journal="list">Annuler</button></div>
        </form>`;
        body.scrollTop = 0;
        const form = document.getElementById('journalForm');
        let campaign = null;
        /** Une liste engagée propose de porter la partie dans sa campagne. */
        const findCampaign = async () => {
            const id = form.roster_id.value;
            const found = !editing && id ? (await apiGet(`action=war_roster&roster_id=${encodeURIComponent(id)}`).catch(() => null))?.progress : null;
            if (form.roster_id.value !== id) return;
            campaign = found || null;
            form.querySelector('[data-campaign]').innerHTML = campaign
                ? `<label class="inline-check"><input type="checkbox" name="to_campaign" checked> <span>Porter ensuite la partie dans la campagne « ${esc(campaign.campaign)} »</span></label>` : '';
        };
        findCampaign();
        form.roster_id.addEventListener('change', () => {
            findCampaign();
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
                const report = await apiPost('journal_save', {
                    ...data,
                    id: game.id || 0,
                    // Une correction ne renvoie pas les pertes : le serveur garde celles de la partie
                    ...(!editing && game.losses ? { losses: game.losses } : {}),
                    // Le nom d'une liste supprimée depuis reste attaché à la partie.
                    roster_name: roster?.name || (editing && !game.roster_id ? game.roster_name : ''),
                    game_system: state.editions.find(e => e.id === data.edition_id)?.game_system || 'wfb'
                });
                games = report.games;
                if (!editing && game.losses) onLogged();
                showToast('Partie enregistrée.');
                if (campaign && data.to_campaign) onCampaign({ army: campaign.army, game: report.saved });
                else showList();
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
        ({ new: () => showForm(blank()), list: showList, stats: () => { stats = !stats; showList(); }, edit: () => showForm(game), delete: () => remove(button) })[button.dataset.journal]();
    };
    body.onchange = event => {
        if (event.target.id === 'journalFilter') {
            filter = event.target.value;
            showList();
        } else if (event.target.id === 'journalYear') {
            year = event.target.value;
            showList();
        }
    };

    if (prefill) showForm({ ...blank(), ...prefill });
    else showList();
}
