import { escapeHtml as esc } from './unit_editor.js?v=9.5';

// Armée engagée dans une campagne Battle ou 40K : fiche, rapport de partie et choix de progression (HTML seulement).

const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const plural = (n, word) => `${n} ${word}${n > 1 ? 's' : ''}`;
const today = () => new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 10);

export const button = (act, label, { cls = 'btn-ghost', data = {}, disabled = false } = {}) =>
    `<button type="button" class="btn ${cls}" data-war="${act}"${Object.entries(data).map(([k, v]) => ` data-${k}="${esc(String(v))}"`).join('')}${disabled ? ' disabled' : ''}>${label}</button>`;
export const field = (label, control) => `<label class="journal-field"><span>${label}</span>${control}</label>`;
export const option = (value, label, selected = false) => `<option value="${esc(String(value))}"${selected ? ' selected' : ''}>${esc(label)}</option>`;
export const check = (name, label, checked = false, value = '1') => `<label class="inline-check war-check"><input type="checkbox" name="${name}" value="${esc(String(value))}"${checked ? ' checked' : ''}> <span>${label}</span></label>`;
export const submit = (label, back) => `<div class="journal-bar"><button type="submit" class="btn btn-gold">${label}</button>${button(back, 'Annuler')}</div>`;
const dieField = label => field(label, '<input name="die" type="number" inputmode="numeric" min="1" max="6" placeholder="Lancer pour moi">');

/** Règles de progression appliquées, avec leur origine. */
export function rulesHtml(rules, editions) {
    const from = editions.find(e => e.id === rules.borrowed_from);
    return `<details class="war-rules"><summary>Règles de progression : ${esc(rules.name)}</summary>
        ${from ? `<div class="val-box warn">Aucune règle de progression n'a été trouvée pour cette édition. Le site applique celles de ${esc(from.name)}.</div>` : ''}
        <ul>${rules.help.map(line => `<li>${esc(line)}</li>`).join('')}</ul>
        <p class="score-context">Résumé fait par le site. Sources : ${rules.sources.map((url, i) => `<a href="${esc(url)}" target="_blank" rel="noopener noreferrer">${i + 1}</a>`).join(', ')}.</p></details>`;
}

// ------------------------------------------------------------------ Fiche de l'armée

const waits = u => (u.pending.length || u.owed > 0) && !u.retired;

function progressLine(army, u) {
    const { rules } = army;
    if (!u.progresses) return 'Ne gagne pas d\'expérience';
    if (rules.family === 'feats') return u.honours.length ? '' : (u.character ? 'Aucun haut fait' : 'Aucun étendard pris');
    if (rules.family === 'glory') return `${u.xp} XP`;
    const next = rules.ranks[u.rank + 1];
    const stopped = rules.unit_xp_cap !== null && !u.character && !u.veteran && u.xp >= rules.unit_xp_cap;
    return `${u.xp} XP${stopped ? ', maximum hors Vétérans légendaires' : next ? `, rang suivant à ${next.xp}` : ''}`;
}

function unitActions(army, u) {
    const data = { uid: u.uid };
    const out = [];
    if (u.pending.length) out.push(button('resolve-form', '⚠️ Choisir', { cls: 'btn-gold', data }));
    if (u.owed > 0) out.push(button('honour-form', `🎖️ ${plural(u.owed, 'honneur')} à choisir`, { cls: 'btn-gold', data }));
    if (army.rules.family === 'glory' && u.can_roll && u.xp > 0 && !u.pending.length) out.push(button('roll-form', '🎲 Tenter une capacité', { cls: 'btn-gold', data }));
    out.push(button('unit-form', '✏️ Corriger', { data }));
    if (!u.in_list) out.push(button('drop-unit', 'Retirer', { cls: 'btn-danger-outline', data: { ...data, confirm: 1 } }));
    return `<div class="war-actions">${out.join('')}</div>`;
}

function unitCard(army, u) {
    const crusade = army.rules.family === 'crusade';
    const list = (items, cls) => items.length ? `<ul class="${cls}">${items.map(h => `<li><strong>${esc(h.name)}</strong>${h.text ? ` ${esc(h.text)}` : ''}</li>`).join('')}</ul>` : '';
    const elite = u.honours.find(h => h.kind === 'elite');
    return `<article class="play-unit${u.retired ? ' play-destroyed' : ''}${army.editable && waits(u) ? ' war-waits' : ''}">
        <h4>${esc(u.name)}${u.general ? ' 👑' : ''} ${u.title ? `<span class="war-rank">${esc(u.title)}</span>` : ''}${u.retired ? ' <span class="play-badge">Hors campagne</span>' : ''}</h4>
        <p class="score-context">${[progressLine(army, u), u.battles ? plural(u.battles, 'partie') : '', u.kills ? `${plural(u.kills, 'ennemi')} détruit${u.kills > 1 ? 's' : ''}` : '',
            crusade && u.crusade_points ? `${u.crusade_points} pt${Math.abs(u.crusade_points) > 1 ? 's' : ''} de croisade` : ''].filter(Boolean).join(' · ')}</p>
        ${list(u.honours, 'war-honours')}${list(u.scars, 'war-scars')}
        ${elite && u.size > elite.size ? `<p class="war-warn">L'unité compte ${u.size} figurines. Une troupe d'élite ne dépasse pas son effectif d'alors, ${elite.size}.</p>` : ''}
        ${u.note ? `<p class="score-context">${esc(u.note)}</p>` : ''}
        ${army.editable ? unitActions(army, u) : ''}</article>`;
}

function logHtml(log) {
    if (!log.length) return '<div class="empty-state">Aucune partie pour l\'instant.</div>';
    return `<ul class="war-log">${log.map(e => {
        const day = new Date(e.at).toLocaleDateString('fr-FR');
        if (e.type !== 'battle') return `<li><small>${day}</small> ${esc(e.title)}</li>`;
        return `<li><small>${day}, phase ${e.phase}</small> <span class="journal-result journal-${e.result}">${RESULT[e.result]}</span>
            ${e.opponent ? `contre <strong>${esc(e.opponent)}</strong>` : ''} · ${plural(e.points, 'point')} de campagne
            ${e.notes.length ? `<details><summary>Expérience et pertes</summary><ul>${e.notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul></details>` : ''}</li>`;
    }).join('')}</ul>`;
}

const kpi = (label, value) => `<div class="kpi-card"><small>${label}</small><strong>${value}</strong></div>`;

export function armyPage(army, editions) {
    const crusade = army.rules.family === 'crusade';
    const t = army.totals;
    const listed = army.units.filter(u => u.in_list);
    const reserve = army.units.filter(u => !u.in_list);
    const waiting = army.editable ? army.units.filter(waits) : [];
    const force = army.units.filter(u => !u.retired).reduce((sum, u) => sum + u.points, 0);
    const edition = editions.find(e => e.id === army.edition_id);
    const over = crusade && army.rules.supply_unit === 'pts' && force > army.supply;
    return `<div class="journal-bar">${army.campaign ? button('open-campaign', `← ${esc(army.campaign.name)}`, { data: { id: army.campaign.id } }) : button('home', '← Mes campagnes')}
            ${army.editable ? button('report-form', '⚔️ Noter une partie', { cls: 'btn-gold' }) : ''}</div>
        <h4 class="war-title">${esc(army.name)}</h4>
        <p class="score-context">${esc([army.army_name, edition?.name, army.player].filter(Boolean).join(' · '))}</p>
        ${army.warning ? `<div class="val-box warn">${esc(army.warning)}</div>` : ''}
        ${waiting.length ? `<div class="val-box warn">Des choix vous attendent : ${esc(waiting.map(u => u.name).join(', '))}.</div>` : ''}
        ${over ? `<div class="val-box warn">Vos unités valent ${force} pts, au-delà de votre limite d'approvisionnement de ${army.supply} pts.</div>` : ''}
        <div class="analytics-grid">${kpi('V / D / É', `${t.wins} / ${t.losses} / ${t.draws}`)}${kpi('Points de campagne', t.points)}
            ${crusade ? kpi('Points de réquisition', `${army.rp} / ${army.rules.rp_max}`) + kpi('Approvisionnement', `${army.supply} <small class="war-unit">${esc(army.rules.supply_unit)}</small>`) : kpi('Ennemis détruits', t.kills)}</div>
        ${army.editable ? `<div class="war-tools">${crusade ? button('requisition-form', '📜 Réquisitions') : ''}${button('roster-form', '📋 Liste suivie')}
            ${army.can_undo ? button('undo', '↩️ Annuler la dernière partie', { data: { confirm: 1 } }) : ''}</div>` : ''}
        <h4 class="war-section">Unités</h4>
        ${listed.length ? `<div class="play-units">${listed.map(u => unitCard(army, u)).join('')}</div>` : '<div class="empty-state">Aucune unité.</div>'}
        ${reserve.length ? `<h4 class="war-section">En réserve</h4><p class="score-context">Ces unités ne sont plus dans la liste. Elles gardent leur expérience et la retrouvent si vous les y remettez.</p><div class="play-units">${reserve.map(u => unitCard(army, u)).join('')}</div>` : ''}
        <h4 class="war-section">Historique</h4>${logHtml(army.log)}
        ${rulesHtml(army.rules, editions)}
        ${army.is_mine && !army.campaign ? `<div class="war-tools">${button('delete-army', '🗑️ Supprimer cette armée', { cls: 'btn-danger-outline', data: { confirm: 1 } })}</div>` : ''}`;
}

// ------------------------------------------------------------------ Rapport de partie

const STATUS = {
    crusade: () => [['ok', 'A survécu'], ['destroyed', 'Détruite']],
    glory: u => u.character ? [['ok', 'A survécu'], ['destroyed', 'Tué'], ['fled', 'En fuite']]
        : [['ok', 'Moitié ou plus'], ['half', 'Moins de la moitié'], ['quarter', 'Moins du quart'], ['destroyed', 'Détruite'], ['fled', 'En fuite']],
    feats: u => u.character ? [['ok', 'A survécu'], ['destroyed', 'Tué']] : [['ok', 'A tenu'], ['fled', 'Démoralisée au corps à corps'], ['destroyed', 'Détruite']]
};

/** État d'une unité d'après les pertes notées en mode partie. */
function statusFrom(family, u, loss) {
    if (loss.status === 'destroyed') return 'destroyed';
    if (family !== 'crusade' && loss.status === 'fled') return family === 'feats' && u.character ? 'ok' : 'fled';
    const share = loss.alive / loss.size;
    return family === 'glory' && !u.character && share < 0.5 ? (share < 0.25 ? 'quarter' : 'half') : 'ok';
}

/** Un dé n'est lancé que si l'unité peut perdre quelque chose. */
export function needsDie(army, u, status) {
    if (!u.progresses) return false;
    if (army.rules.family === 'crusade') return status === 'destroyed';
    return army.rules.family === 'glory' && u.honours.length > 0 && (['destroyed', 'fled'].includes(status) || status === 'quarter');
}

function reportUnit(army, u, losses) {
    const { family } = army.rules;
    const loss = losses?.find(l => l.uid === u.uid);
    const status = losses ? (loss ? statusFrom(family, u, loss) : 'absent') : 'ok';
    const number = (key, label, value = 0, max = 20) => field(label, `<input name="${key}" type="number" inputmode="numeric" min="0" max="${max}" value="${value}">`);
    const barred = u.scars.some(s => ['disgraced', 'shame'].includes(s.id));
    return `<fieldset class="war-report" data-report="${esc(u.uid)}"><legend>${esc(u.name)}</legend><div class="journal-form">
        ${field('État en fin de partie', `<select name="status">${option('absent', 'N\'a pas joué', status === 'absent')}${STATUS[family](u).map(([v, l]) => option(v, l, v === status)).join('')}</select>`)}
        ${family === 'feats' ? '' : number('kills', 'Unités ennemies détruites', loss?.kills || 0, 99)}
        ${family === 'glory' || (family === 'feats' && !u.character) ? number('standards', family === 'glory' ? 'Trophées pris' : 'Étendards tenus à la fin') : ''}
        ${family === 'feats' && u.character ? number('feats', 'Hauts faits', 0, 5) : ''}
        ${family === 'crusade' && u.progresses ? number('xp', 'XP en plus', 0, 30) : ''}
        <div data-die${needsDie(army, u, status) ? '' : ' hidden'}>${dieField('D6 du test')}</div></div>
        ${family === 'crusade' && u.progresses && !barred ? `<label class="inline-check war-check"><input type="radio" name="marked" value="${esc(u.uid)}"> <span>Promise à la grandeur (+3 XP)</span></label>` : ''}</fieldset>`;
}

export function reportForm(army, gameId = '') {
    const isBattle = army.edition_id.startsWith('wfb');
    const game = army.games.find(g => g.id === Number(gameId));
    const units = army.units.filter(u => u.in_list && !u.retired);
    const { phase, counted_games: counted } = army.campaign;
    const gameLabel = g => [g.played_on.split('-').reverse().join('/'), RESULT[g.result], g.opponent || g.opponent_army].filter(Boolean).join(', ');
    const armies = [...new Set(army.opponents.map(o => o.army_name))];
    return `<form data-war-form="report" class="war-form"><h4>Noter une partie, phase ${phase}</h4>
        ${army.games.length ? field('Partie du journal', `<select name="game_id" data-war-change="report-game">${option('', 'Nouvelle partie, à ajouter au journal')}${army.games.map(g => option(g.id, gameLabel(g), g === game)).join('')}</select>`) : ''}
        ${game?.losses ? '<p class="score-context">Les états viennent des pertes notées en mode partie. Vérifiez-les avant d\'enregistrer.</p>' : ''}
        <div class="journal-form">
            ${army.planned.length ? field('Rencontre prévue', `<select name="match" data-war-change="report-match">${option('', 'Aucune')}${army.planned.map(m => option(m.id, `Phase ${m.phase}, contre ${m.opponent}${m.result ? ` (${RESULT[m.result]} déjà annoncée)` : ''}`)).join('')}</select>`) : ''}
            ${game ? '' : `${field('Résultat', `<select name="result" required>${option('', 'À choisir')}${Object.entries(RESULT).map(([v, l]) => option(v, l)).join('')}</select>`)}
            ${field('Date', `<input name="played_on" type="date" required value="${today()}">`)}
            <div data-free>${field('Adversaire (pseudo)', `<input name="opponent" type="text" maxlength="80" list="warOpponents">`)}</div>
            <div data-free>${field('Armée adverse', `<input name="opponent_army" type="text" maxlength="120" list="warArmies">`)}</div>
            ${field('Scénario', '<input name="scenario" type="text" maxlength="120">')}`}
        </div>
        <datalist id="warOpponents">${army.opponents.map(o => option(o.player, o.name)).join('')}</datalist><datalist id="warArmies">${armies.map(a => option(a, a)).join('')}</datalist>
        ${isBattle ? check('crushing', 'Victoire écrasante (3 points de campagne au lieu de 2)') + check('painted', 'Armée entièrement peinte (+1 point de campagne)', army.painted) : ''}
        ${counted ? `<p class="score-context">Les ${counted} premières parties de chaque phase rapportent des points de campagne. L'expérience compte à chaque partie.</p>` : ''}
        ${units.length ? units.map(u => reportUnit(army, u, game?.losses?.units)).join('') : '<div class="empty-state">Votre liste est vide.</div>'}
        ${army.rules.family === 'crusade' ? '<label class="inline-check war-check"><input type="radio" name="marked" value="" checked> <span>Aucune unité Promise à la grandeur</span></label>' : ''}
        ${submit('Enregistrer la partie', 'army')}</form>`;
}

export function reportData(form) {
    const marked = new FormData(form).get('marked');
    const units = Object.fromEntries([...form.querySelectorAll('[data-report]')].map(box => {
        const values = Object.fromEntries([...box.querySelectorAll('input:not([type=radio]), select')].map(el => [el.name, el.closest('[hidden]') ? '' : el.value]));
        return [box.dataset.report, { ...values, marked: box.dataset.report === marked }];
    }));
    const value = name => form.elements[name]?.value ?? '';
    return {
        units, game_id: Number(value('game_id')) || 0, match: Number(value('match')) || 0, result: value('result'), played_on: value('played_on'),
        opponent: value('opponent'), opponent_army: value('opponent_army'), scenario: value('scenario'),
        crushing: !!form.elements.crushing?.checked, painted: !!form.elements.painted?.checked
    };
}

// ------------------------------------------------------------------ Choix de progression

const honourSelect = (u, label, name = 'honour') => field(label, `<select name="${name}" required>${option('', 'À choisir')}${u.honours.map((h, i) => option(i, h.name)).join('')}</select>`);
const nameAndText = label => field(label, '<input name="name" type="text" maxlength="120" required>') + field('Effet', '<input name="text" type="text" maxlength="300">');
const tableHtml = (rows, min) => `<table class="journal-table war-table"><thead><tr><th scope="col">Total</th><th scope="col">Résultat</th></tr></thead><tbody>${rows.map((row, i) => {
    const from = i ? rows[i - 1].max + 1 : min;
    return `<tr><th scope="row">${row.max === null ? `${from} et plus` : `${from} à ${row.max}`}</th><td>${esc(row.name)} : ${esc(row.text)}</td></tr>`;
}).join('')}</tbody></table>`;

export function rollForm(army, u) {
    return `<form data-war-form="roll" data-uid="${esc(u.uid)}" class="war-form"><h4>${esc(u.name)} : D6 + ${u.xp}</h4>
        ${tableHtml(u.character ? army.rules.character_table : army.rules.unit_table, 2)}
        <p class="score-context">Un seul essai par partie. Attendre augmente le total, mais l'XP peut être perdue si l'unité est détruite.</p>
        ${dieField('Votre D6')}${submit('Lancer', 'army')}</form>`;
}

export function resolveForm(army, u) {
    const { rules } = army;
    const pending = u.pending[0];
    const start = `<form data-war-form="resolve" data-uid="${esc(u.uid)}" class="war-form">`;
    if (pending.type === 'skill') {
        return `${start}<h4>${esc(u.name)} : ${esc(pending.name)}</h4>${field('Caractéristique améliorée de 1', `<select name="choice">${option('CC', 'Capacité de Combat')}${option('CT', 'Capacité de Tir')}</select>`)}${submit('Valider', 'army')}</form>`;
    }
    if (pending.type === 'ap') {
        return `${start}<h4>${esc(u.name)} : ${esc(pending.name)}</h4>${field('Arme dont la pénétration d\'armure s\'améliore de 1', '<input name="weapon" type="text" maxlength="120" required>')}${submit('Valider', 'army')}</form>`;
    }
    if (pending.type === 'lose') {
        return `${start}<h4>${esc(u.name)} : pertes terribles</h4>${u.honours.length ? honourSelect(u, 'Capacité perdue') : '<p>Cette unité n\'a plus de capacité à perdre.</p>'}${submit('Valider', 'army')}</form>`;
    }
    const full = rules.scars_max !== null && u.scars.length >= rules.scars_max;
    const canBlow = rules.blow === 'xp' || u.honours.length > 0;
    const free = rules.scars.filter(s => !u.scars.some(mine => mine.id === s.id));
    return `${start}<h4>${esc(u.name)} : Mise hors de combat ratée</h4>
        ${field('Conséquence', `<select name="choice" data-war-change="scar-choice">${full ? '' : option('scar', 'Gagner une cicatrice')}${canBlow ? option('blow', rules.blow === 'xp' ? `Coup dévastateur : perdre D6 XP et ${pending.xp} XP de cette partie` : 'Coup dévastateur : perdre un honneur') : ''}</select>`)}
        <div data-choice="scar"${full ? ' hidden' : ''}>${rules.scars.length ? field('Cicatrice', `<select name="scar">${option('', 'Au hasard')}${free.map(s => option(s.id, `${s.name} : ${s.text}`)).join('')}</select>`)
            : field('Nom de la cicatrice', '<input name="name" type="text" maxlength="120">') + field('Effet', '<input name="text" type="text" maxlength="200">')}</div>
        ${rules.blow === 'honour' && canBlow ? `<div data-choice="blow"${full ? '' : ' hidden'}>${field('Honneur perdu', `<select name="honour">${u.honours.map((h, i) => option(i, h.name)).join('')}</select>`)}</div>` : ''}
        ${submit('Valider', 'army')}</form>`;
}

export function honourForm(army, u) {
    const { rules } = army;
    const max = u.character || u.veteran ? rules.honours_max_character : rules.honours_max;
    const full = u.honours.filter(h => h.kind !== 'enhancement').length >= max;
    const kinds = rules.honours.filter(h => h.id !== 'relic' || u.character);
    const mods = name => `<select name="${name}">${option('', 'Au hasard')}${rules.weapon_mods.map(m => option(m.name, `${m.name} : ${m.text}`)).join('')}</select>`;
    return `<form data-war-form="honour" data-uid="${esc(u.uid)}" class="war-form"><h4>${esc(u.name)} : Honneur de bataille</h4>
        ${full ? honourSelect(u, `Déjà ${max} honneurs. Honneur abandonné`, 'replace') : ''}
        ${field('Type', `<select name="kind" data-war-change="honour-kind">${kinds.map(h => option(h.id, h.name)).join('')}</select>`)}
        ${rules.traits.length ? `<div data-kind="trait">${field('Trait du site', `<select name="trait" data-war-change="honour-trait">${option('', 'Écrire un autre trait')}${rules.traits.map((g, i) => `<optgroup label="${esc(g.for)}">${g.list.map((t, j) => option(`${i}-${j}`, `${t.name} : ${t.text}`)).join('')}</optgroup>`).join('')}</select>`)}</div>` : ''}
        ${rules.weapon_mods.length ? `<div data-kind="weapon" hidden>${field('Arme', '<input name="weapon" type="text" maxlength="120">')}${field('Première modification', mods('mod_1'))}${field('Seconde modification', mods('mod_2'))}</div>` : ''}
        <div data-kind="relic" hidden>${field('Catégorie', `<select name="tier">${rules.relics.filter(r => u.rank >= r.rank).map(r => option(r.id, `${r.name} (+${r.cp} pts de croisade)`)).join('')}</select>`)}</div>
        <div data-kind="trait relic psychic${rules.weapon_mods.length ? '' : ' weapon'}">${field('Nom', '<input name="name" type="text" maxlength="120">')}${field('Effet', '<input name="text" type="text" maxlength="300">')}</div>
        ${submit('Ajouter l\'honneur', 'army')}</form>`;
}

export function requisitionForm(army) {
    const { rules, units } = army;
    const v10 = rules.blow === 'honour';
    const alive = units.filter(u => !u.retired);
    const honours = u => u.honours.filter(h => h.kind !== 'enhancement').length;
    const cost = n => ` (${n} PR)`;
    const box = (kind, title, text, content, label = 'Acheter') => `<form data-war-form="requisition" data-kind="${kind}" class="war-report war-form"><h4>${title}</h4><p class="score-context">${text}</p>${content}<div class="journal-bar"><button type="submit" class="btn btn-gold">${label}</button></div></form>`;
    const pick = (list, price) => field('Unité', `<select name="uid" required>${option('', 'À choisir')}${list.map(u => option(u.uid, u.name + cost(price(u)))).join('')}</select>`);
    const scarred = alive.flatMap(u => u.scars.map((s, i) => option(`${i}|${u.uid}`, `${u.name}, ${s.name}${cost(v10 ? Math.min(5, 1 + honours(u)) : 1)}`)));
    const veterans = alive.filter(u => v10 && !u.character && !u.veteran && u.xp >= rules.unit_xp_cap);
    const enhanced = alive.filter(u => u.honours.some(h => h.kind === 'enhancement'));
    const heroes = alive.filter(u => u.character && u.progresses && (!v10 || (!enhanced.includes(u) && (u.owed > 0 || (!army.totals.battles && !enhanced.length)))));
    return `<div class="journal-bar">${button('army', '← Retour à l\'armée')}<strong>${plural(army.rp, 'point')} de réquisition</strong></div>
        ${box('supply', 'Approvisionnement', `Augmente la limite de ${rules.supply_step} ${esc(rules.supply_unit)}. Coût : 1 PR.`, '')}
        ${scarred.length ? box('repair', 'Réparation et récupération', 'Soigne une cicatrice.', field('Cicatrice', `<select name="scar" required>${option('', 'À choisir')}${scarred.join('')}</select>`), 'Soigner') : ''}
        ${veterans.length ? box('veterans', 'Vétérans légendaires', 'L\'unité dépasse 30 XP et peut avoir 6 honneurs.', pick(veterans, () => 3)) : ''}
        ${heroes.length ? box('hero', v10 ? 'Héros renommés' : 'Trait de seigneur de guerre ou relique', v10 ? 'Donne une Amélioration, au départ de la croisade ou à la place d\'un honneur de rang.' : 'Pour un Personnage.', pick(heroes, () => v10 ? Math.min(3, 1 + enhanced.length) : 1) + nameAndText('Nom')) : ''}
        ${alive.length ? box('recruits', 'Recrues fraîches', 'Permet d\'ajouter des figurines à une unité. Changez ensuite l\'effectif dans votre liste.', pick(alive, u => v10 ? Math.min(4, 1 + Math.ceil(honours(u) / 2)) : 1))
            + box('rearm', 'Réarmement', 'Permet de changer l\'équipement d\'une unité. Faites ensuite le changement dans votre liste.', pick(alive, () => 1)) : ''}`;
}

export function unitForm(army, u) {
    const drops = (name, items) => items.map((h, i) => check(name, `Retirer « ${esc(h.name)} »`, false, i)).join('');
    const xp = army.rules.family !== 'feats';
    return `<form data-war-form="unit" data-uid="${esc(u.uid)}" class="war-form"><h4>Corriger ${esc(u.name)}</h4>
        <div class="journal-form">${xp ? field('XP', `<input name="xp" type="number" min="0" max="999" value="${u.xp}">`) : ''}${field('Unités ennemies détruites', `<input name="kills" type="number" min="0" max="9999" value="${u.kills}">`)}</div>
        ${check('progresses', 'Cette unité gagne de l\'expérience', u.progresses)}${check('retired', 'Perdue : elle ne joue plus dans cette campagne', u.retired)}
        ${drops('drop_honours', u.honours)}${drops('drop_scars', u.scars)}
        <div class="journal-form">${field('Ajouter une capacité ou un honneur', '<input name="extra_name" type="text" maxlength="120" placeholder="Récompense de scénario…">')}${field('Son effet', '<input name="extra_text" type="text" maxlength="300">')}</div>
        ${field('Note (visible de vous seul)', `<textarea name="note" rows="2" maxlength="500">${esc(u.note)}</textarea>`)}
        ${submit('Enregistrer', 'army')}</form>`;
}

export function rosterForm(army) {
    return `<form data-war-form="roster" class="war-form"><h4>Liste suivie</h4>
        <p>Les unités de la campagne suivent votre liste enregistrée : ajoutez, renforcez ou retirez une unité, l'armée se met à jour toute seule.</p>
        ${army.roster_id ? `<div class="journal-bar">${button('load-roster', '📂 Ouvrir la liste', { cls: 'btn-gold', data: { roster: army.roster_id } })}</div>` : ''}
        ${army.rosters.length ? `${field('Suivre une autre liste', `<select name="roster_id" required>${option('', 'À choisir')}${army.rosters.map(r => option(r.id, `${r.name} (${r.total_points} pts)`)).join('')}</select>`)}
            <p class="score-context">Les unités identiques gardent leur expérience. Les autres vont en réserve.</p>${submit('Suivre cette liste', 'army')}`
            : `<p class="score-context">Vous n'avez pas d'autre liste de cette armée dans cette édition.</p><div class="journal-bar">${button('army', '← Retour à l\'armée')}</div>`}</form>`;
}
