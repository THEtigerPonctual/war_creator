import { escapeHtml as esc } from './unit_editor.js?v=9.5';

// Statistiques du journal : bilans par armée, adversaire, mission, et tenue des unités notées en mode partie.

/** Victoires, défaites, égalités et taux de victoire d'un ensemble de parties. */
export function record(games) {
    const count = result => games.filter(g => g.result === result).length;
    const wins = count('win');
    return { played: games.length, wins, losses: count('loss'), draws: count('draw'), rate: games.length ? Math.round(100 * wins / games.length) : 0 };
}

/** Bilan par valeur d'un champ, de la plus fréquente à la plus rare ; « Léa » et « léa » comptent ensemble. */
export function recordBy(games, read) {
    const groups = new Map();
    for (const game of games) {
        const name = String(read(game) || '').trim();
        if (!name) continue;
        const key = name.toLocaleLowerCase('fr');
        if (!groups.has(key)) groups.set(key, { name, list: [] });
        groups.get(key).list.push(game);
    }
    return [...groups.values()].map(({ name, list }) => ({ name, ...record(list) })).sort((a, b) => b.played - a.played || a.name.localeCompare(b.name));
}

/** Série en cours et plus longue série de victoires ; les parties arrivent de la plus récente à la plus ancienne. */
export function streaks(games) {
    let current = 0;
    while (current < games.length && games[current].result === games[0].result) current++;
    let best = 0;
    let run = 0;
    for (const game of games) {
        run = game.result === 'win' ? run + 1 : 0;
        best = Math.max(best, run);
    }
    return { current, result: games[0]?.result || null, best };
}

/** Parties jouées, survies et unités ennemies détruites de chaque unité notée en mode partie. */
export function unitRecords(games) {
    const units = new Map();
    for (const game of games) {
        for (const u of game.losses?.units || []) {
            const key = `${game.army_name}|${u.name}`;
            const row = units.get(key) || { name: u.name, army: game.army_name, played: 0, survived: 0, kills: 0 };
            row.played++;
            row.survived += ['destroyed', 'fled'].includes(u.status) ? 0 : 1;
            row.kills += u.kills;
            units.set(key, row);
        }
    }
    return [...units.values()].map(u => ({ ...u, rate: Math.round(100 * u.survived / u.played) }))
        .sort((a, b) => b.kills - a.kills || b.played - a.played || b.rate - a.rate || a.name.localeCompare(b.name));
}

const average = values => values.length ? Math.round(values.reduce((a, b) => a + b, 0) / values.length) : null;

export function statsHtml(games, editions) {
    const total = record(games);
    const { current, result, best } = streaks(games);
    // Les barèmes de Battle et de 40K ne se comparent pas : pas de moyenne quand les deux jeux sont mêlés
    const oneGame = new Set(games.map(g => g.game_system)).size === 1;
    const scored = !oneGame ? [] : games.filter(g => g.score_for !== null && g.score_against !== null);
    const units = unitRecords(games);
    const kpi = (label, value) => `<div class="kpi-card"><small>${label}</small><strong>${value}</strong></div>`;
    const table = (title, head, rows) => rows.length ? `<section class="sim-box"><h4>${title}</h4><table class="journal-table">
        <thead><tr>${head.map(h => `<th scope="col">${h}</th>`).join('')}</tr></thead>
        <tbody>${rows.slice(0, 10).map(([name, ...cells]) => `<tr><th scope="row">${name}</th>${cells.map(c => `<td>${c}</td>`).join('')}</tr>`).join('')}</tbody></table>
        ${rows.length > 10 ? `<p class="score-context">Les 10 premiers sur ${rows.length}.</p>` : ''}</section>` : '';
    const results = (title, label, read) => table(title, [label, 'Parties', 'V / D / É', 'Victoires'],
        recordBy(games, read).map(r => [esc(r.name), r.played, `${r.wins} / ${r.losses} / ${r.draws}`, `${r.rate} %`]));
    const names = { win: 'victoire', loss: 'défaite', draw: 'égalité' };

    return `<div class="analytics-grid">
            ${kpi('Parties', total.played)}${kpi('V / D / É', `${total.wins} / ${total.losses} / ${total.draws}`)}${kpi('Victoires', `${total.rate} %`)}
            ${kpi('Série en cours', `${current} ${names[result]}${current > 1 ? 's' : ''}`)}${kpi('Record de victoires de suite', best)}
            ${scored.length ? kpi('Score moyen', `${average(scored.map(g => g.score_for))} à ${average(scored.map(g => g.score_against))}`) : ''}
        </div>
        <div class="sim-grid">
            ${results('Mes armées', 'Armée', g => g.army_name)}
            ${results('Mes adversaires', 'Joueur', g => g.opponent)}
            ${results('Armées affrontées', 'Armée', g => g.opponent_army)}
            ${results('Duels', 'Armées', g => g.opponent_army ? `${g.army_name} contre ${g.opponent_army}` : '')}
            ${results('Missions', 'Mission', g => g.scenario)}
            ${results('Versions', 'Version', g => editions.find(e => e.id === g.edition_id)?.name)}
            ${table('Mes unités', ['Unité', 'Parties', 'Survie', 'Ennemis détruits'],
                units.map(u => [`${esc(u.name)}<small>${esc(u.army)}</small>`, u.played, `${u.rate} %`, u.kills]))}
        </div>
        ${units.length ? '' : '<p class="score-context">Notez vos pertes en mode partie pour voir ici quelles unités survivent et lesquelles en détruisent le plus.</p>'}`;
}
