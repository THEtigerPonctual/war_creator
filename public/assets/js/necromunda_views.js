import { escapeHtml as esc } from './unit_editor.js?v=9.8';

// Rendu HTML de la page Necromunda. Aucune fonction ici ne modifie l'état.

export const STATUS = {
    active: 'Disponible',
    recovery: 'Convalescence',
    critical: 'État critique',
    captured: 'Capturé'
};
/** État de la sauvegarde, affiché dans la barre de réglages. */
export const SYNC = { saved: '✓ Sauvegardé', dirty: 'Non sauvegardé', saving: 'Sauvegarde…', conflict: 'Modifié ailleurs' };
const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const TABS = [['fighters', 'Combattants'], ['campaign', 'Campagne'], ['history', 'Historique'], ['settings', 'Réglages']];

export const num = n => Number(n).toLocaleString('fr-FR');
const count = (n, word) => `${num(n)} ${word}${n > 1 ? 's' : ''}`;
export const phaseName = (state, phase) =>
    phase === 'creation' ? 'Création' : phase === 'ended' ? 'Campagne terminée' : state.rules.campaign.phases[phase].name;
export const gangMeta = (state, id) => state.index.gangs.find(g => g.id === id) || { name: id, emblem: '', accent: '' };
/** Territoire de la liste, ou territoire libre dont l'identifiant porte le nom et le revenu. */
export function territory(state, id) {
    const [kind, name, income] = id.split('~');
    return kind === 'libre' ? { id, name, fr: name, income } : state.rules.territories.find(t => t.id === id);
}
/** Nom d'origine suivi du nom français, sans répéter un nom déjà français. */
export const bothNames = item => item.fr && item.fr !== item.name ? `${item.name} (${item.fr})` : item.name;
export const statLabel = (state, key) => state.rules.stat_labels[key];
const incomeText = income => income === '' ? 'revenu à saisir' : `${/^\d+$/.test(income) ? num(income) : income} crédits par cycle`;

const skillSets = state => state.rules.skill_sets;
export function setName(state, id) {
    if (id === 'wyrd_gang') return 'Pouvoirs Wyrd du gang';
    if (id === 'wyrd_generic') return 'Pouvoirs Wyrd génériques';
    return skillSets(state).find(s => s.id === id)?.name || id;
}
export function skillLabel(state, id) {
    for (const set of skillSets(state)) {
        const skill = set.skills.find(s => s.id === id);
        if (skill) return skill.fr ? `${skill.name} (${skill.fr})` : skill.name;
    }
    return id;
}
export const option = (value, label, selected = false, disabled = false) =>
    `<option value="${esc(String(value))}"${selected ? ' selected' : ''}${disabled ? ' disabled' : ''}>${esc(String(label))}</option>`;
export const button = (act, label, { cls = 'btn-ghost', data = {}, disabled = false, title = '' } = {}) =>
    `<button type="button" class="btn ${cls}" data-act="${act}"${Object.entries(data).map(([k, v]) => ` data-${k}="${esc(String(v))}"`).join('')}${disabled ? ' disabled' : ''}${title ? ` title="${esc(title)}"` : ''}>${label}</button>`;

// ------------------------------------------------------------------ Accueil

/** @param {string} campaigns section des campagnes partagées, déjà rendue */
export function home(state, campaigns) {
    const groups = [...new Set(state.index.gangs.map(g => g.group))];
    const draft = state.draft
        ? `<section class="next-step">
                <div><h2>Gang en cours : ${esc(state.draft.gang.name)}</h2>
                <p>Ce gang n'est gardé que dans ce navigateur. Reprenez-le puis sauvegardez-le sur votre compte.</p></div>
                <div class="actions">${button('resume-draft', 'Reprendre', { cls: 'btn-gold' })}${button('drop-draft', 'Supprimer', { cls: 'btn-danger-outline', data: { confirm: 1 } })}</div>
           </section>` : '';
    const mine = state.gangs.length
        ? `<div class="gang-list">${state.gangs.map(g => savedGang(state, g)).join('')}</div>`
        : `<p class="empty">${state.user ? 'Aucun gang sauvegardé. Choisissez une faction ci-dessous pour fonder le premier.' : 'Connectez-vous pour retrouver vos gangs sauvegardés. Vous pouvez aussi créer un gang sans compte.'}</p>`;
    return `${draft}
        <section><h2>Mes gangs</h2>${mine}</section>
        ${campaigns}
        <section><h2>Fonder un gang</h2>
            <p class="muted">${num(state.rules.creation.budget)} crédits, ${esc(state.index.edition.name)}, ${esc(state.index.edition.errata)}.</p>
            ${groups.map(group => `<h3>${esc(group)}</h3><div class="picker">${state.index.gangs.filter(g => g.group === group).map(g => `
                <button type="button" class="pick" data-act="new-gang" data-id="${g.id}" style="--accent:${esc(g.accent)}">
                    <span class="pick-emblem" aria-hidden="true">${g.emblem}</span>
                    <span><strong>${esc(g.name)}</strong><small>${g.fighters ? `${g.fighters} profils` : 'Profils saisis par vous'}</small></span>
                </button>`).join('')}</div>`).join('')}
        </section>`;
}

function savedGang(state, g) {
    const meta = gangMeta(state, g.gang_id);
    const step = g.phase === 'creation' || g.phase === 'ended' ? phaseName(state, g.phase) : `${phaseName(state, g.phase)}, cycle ${g.cycle}`;
    return `<article class="saved" style="--accent:${esc(meta.accent)}">
        <span class="pick-emblem" aria-hidden="true">${meta.emblem}</span>
        <div class="saved-text"><strong>${esc(g.name)}</strong>
            <small>${esc(meta.name)} · ${esc(step)}</small>
            <small>Valeur ${num(g.rating)} · ${g.battles} bataille${g.battles > 1 ? 's' : ''} · ${new Date(g.updated_at).toLocaleDateString('fr-FR')}</small></div>
        <div class="actions">${button('open-gang', 'Ouvrir', { cls: 'btn-gold', data: { id: g.id } })}
        ${button('delete-gang', 'Supprimer', { cls: 'btn-danger-outline', data: { id: g.id, confirm: 1 } })}</div>
    </article>`;
}

// ------------------------------------------------------------------ Gang

export function gangPage(state) {
    const { gang, ev, tab } = state;
    const meta = gangMeta(state, gang.gang_id);
    const view = { fighters, campaign, history, settings }[tab];
    const tiles = [
        ['Valeur du gang', num(ev.rating)],
        [gang.phase === 'creation' ? 'Crédits restants' : 'Crédits', num(ev.credits), ev.credits < 0],
        ['Richesse', num(ev.wealth)],
        ['Réputation', ev.reputation],
        ['Combattants', gang.phase === 'creation' ? ev.models : `${ev.available} / ${ev.models}`]
    ];
    return `<div style="--accent:${esc(meta.accent)}">
        <header class="gang-head">
            <span class="gang-emblem" aria-hidden="true">${meta.emblem}</span>
            <div><h2>${esc(gang.name)}</h2>
            <p class="muted">${esc(meta.name)} · ${esc(phaseName(state, gang.phase))}${['creation', 'ended'].includes(gang.phase) ? '' : `, cycle ${gang.cycle} sur ${ev.total_cycles}`}${gang.settings.campaign_name ? ` · ${esc(gang.settings.campaign_name)}` : ''}${state.author && !state.owner ? ` · par ${esc(state.author)}` : ''}</p></div>
            ${state.campaign ? button('open-campaign', `🏆 ${esc(state.campaign.name)}`, { data: { id: state.campaign.id }, title: 'Voir la campagne' }) : ''}
        </header>
        <dl class="tiles">${tiles.map(([label, value, bad]) => `<div${bad ? ' class="bad"' : ''}><dt>${label}</dt><dd>${value}</dd></div>`).join('')}</dl>
        ${state.owner ? pendingBox(gang) + nextStep(state) : ''}
        ${messages(ev)}
        <nav class="tabs" aria-label="Sections du gang">${TABS.filter(([id]) => state.owner || id !== 'settings').map(([id, label]) => `
            <button type="button" class="tab${tab === id ? ' active' : ''}" data-act="tab" data-id="${id}"${tab === id ? ' aria-current="true"' : ''}>${label}</button>`).join('')}</nav>
        <div class="tab-body">${view(state)}</div>
    </div>`;
}

function messages(ev) {
    const list = (items, cls, title) => items.length
        ? `<div class="notice ${cls}"><strong>${title}</strong><ul>${items.map(i => `<li>${esc(i)}</li>`).join('')}</ul></div>` : '';
    return list(ev.errors, 'error', 'À corriger') + list(ev.warnings, 'warn', 'À vérifier');
}

/** Rappel affiché tant que le joueur n'a pas complété une bataille saisie par l'arbitre. */
function pendingBox(gang) {
    const pending = pendingReport(gang);
    return pending ? `<section class="next-step"><div><h2>Notez vos combattants</h2><p>L'arbitre a saisi « ${esc(pending.title)} ». Il reste l'XP et les blessures à noter, de préférence avant l'après-cycle.</p></div>
        <div class="actions">${button('report-form', '📝 Noter XP et blessures', { cls: 'btn-gold' })}</div></section>` : '';
}

/** Bandeau unique qui dit quoi faire maintenant : une seule action principale par étape. */
function nextStep(state) {
    const { gang, ev } = state;
    const undo = gang.checkpoint ? button('undo', '↩️ Annuler la dernière étape', { data: { confirm: 1 }, title: gang.checkpoint.label }) : '';
    const box = (title, text, actions) => `<section class="next-step"><div><h2>${title}</h2><p>${text}</p></div><div class="actions">${actions}${undo}</div></section>`;

    if (ev.leader_candidates.length) {
        return box('Désignez un nouveau chef', 'Le chef est mort ou parti. Les candidats prioritaires sont proposés.',
            ev.leader_candidates.map(uid => button('promote-leader', esc(byUid(gang, uid).name), { cls: 'btn-gold', data: { uid } })).join(''));
    }
    const bonus = carriedBonus(state);
    const heirs = ev.veterans.filter(v => v.heir);
    if (heirs.length) {
        return box('Choisissez le nouveau chef', `L'ancien chef s'est retiré. Un vétéran prend sa place, puis vous reprenez les autres ou recrutez du sang neuf.${bonus}`,
            heirs.map(v => button('rehire', `👑 ${esc(v.name)} (${num(v.cost)} créd.)`, { cls: 'btn-gold', data: { uid: v.uid, leader: 1 } })).join(''));
    }
    if (gang.phase === 'creation') {
        return ev.valid
            ? box('Le gang est prêt', 'Lancez la campagne quand votre liste est terminée. Le recrutement passera alors par les après-cycles.' + bonus, button('start-form', 'Lancer la campagne', { cls: 'btn-gold' }))
            : box('Composez votre gang', 'Recrutez un chef et ses combattants, puis équipez-les.' + bonus, button('recruit', '➕ Recruter', { cls: 'btn-gold' }));
    }
    if (gang.phase === 'ended') {
        return box('Campagne terminée', 'Comparez les totaux de l\'onglet Campagne avec ceux des autres joueurs. Le gang peut ensuite repartir dans une nouvelle campagne avec son histoire.',
            button('next-campaign-form', '⏭️ Nouvelle campagne', { cls: 'btn-gold' }));
    }
    const legacy = gang.carry?.xp ? button('legacy-form', `⭐ Répartir ${gang.carry.xp} XP de Triomphe`, { cls: 'btn-accent' }) : '';
    if (gang.market) {
        const waiting = gang.fighters.filter(f => ev.fighters[f.uid].pending);
        const funds = [`${num(gang.credits)} crédits`];
        if (gang.market.grant) funds.push(`${gang.market.grant} crédits de Trêve à dépenser maintenant`);
        if (gang.market.trading) funds.push(`${gang.market.tp} TP au Comptoir`);
        const discounts = gang.market.discounts.map(d => `${d.kind === 'ganger' ? 'Ganger' : d.recruit} : -${d.value} crédits`);
        return box('Après-cycle ouvert',
            `Recrutez, achetez, redistribuez l'équipement. Disponible : ${esc([...funds, ...discounts].join(', '))}.${waiting.length ? ` ${waiting.length} avancée${waiting.length > 1 ? 's' : ''} à résoudre.` : ''}${state.rules.manual ? ' Dépensez l\'XP avec le bouton « Avancée » de chaque fiche.' : ''}`,
            waiting.map(f => button('advance-form', `⭐ ${esc(f.name)}`, { cls: 'btn-accent', data: { uid: f.uid } })).join('')
            + button('close-cycle', `Clôturer le cycle ${gang.cycle}`, { cls: waiting.length ? 'btn-ghost' : 'btn-gold', data: waiting.length ? { confirm: 1 } : {} }));
    }
    if (gang.phase === 'downtime') {
        return box('Trêve', `Aucun combat pendant ce cycle. L'après-cycle apporte ${state.rules.campaign.downtime_grant} crédits à dépenser aussitôt.`, legacy + button('cycle-form', 'Ouvrir l\'après-cycle', { cls: 'btn-gold' }));
    }
    const fought = gang.log.some(l => l.type === 'battle' && l.cycle === gang.cycle);
    return box(`Cycle ${gang.cycle}`, fought ? 'Bataille enregistrée. Passez à l\'après-cycle, ou saisissez une autre bataille.' : 'Jouez votre partie, puis saisissez son résultat.',
        legacy + button('battle-form', '⚔️ Saisir une bataille', { cls: fought ? 'btn-ghost' : 'btn-gold' })
        + button('cycle-form', 'Passer à l\'après-cycle', { cls: fought ? 'btn-gold' : 'btn-ghost' }));
}

/** Bonus du Triomphe choisi à la fin de la campagne précédente. */
function carriedBonus(state) {
    const triumph = state.rules.triumphs.find(t => t.id === state.gang.carry?.triumph);
    return triumph ? ` Bonus ${esc(triumph.name)} : ${esc(triumph.bonus)}.` : '';
}

/** Bataille saisie par l'arbitre dont le joueur n'a pas encore noté l'XP et les blessures. */
export const pendingReport = gang => gang.log.find(l => l.ref && !l.reported);
export const byUid = (gang, uid) => gang.fighters.find(f => f.uid === uid);
export const canShop = gang => gang.phase === 'creation' || !!gang.market || gang.settings.free_edit;

// ------------------------------------------------------------------ Combattants

function fighters(state) {
    const { gang } = state;
    const shop = canShop(gang) && gang.phase !== 'ended';
    const bar = state.owner ? `<div class="toolbar">
        ${button('recruit', '➕ Recruter', { cls: 'btn-primary', disabled: !shop })}
        ${button('equip', '📦 Réserve et achats', { data: { uid: 'stash' } })}
        ${shop ? '' : '<span class="muted">Recrutement et achats ouverts pendant l\'après-cycle.</span>'}</div>` : '';
    return `${bar}${veterans(state)}
        ${gang.fighters.length ? `<div class="cards">${gang.fighters.map(f => fighterCard(state, f)).join('')}</div>` : '<p class="empty">Aucun combattant pour l\'instant.</p>'}
        ${gang.stash.length ? `<section class="stash"><h3>Réserve</h3>${itemsTable(state, gang.stash)}</section>` : ''}`;
}

/** Combattants de la campagne précédente, à reprendre pendant la refondation. */
function veterans(state) {
    const { gang, ev } = state;
    if (!ev.veterans.length) return '';
    const waiting = ev.veterans.some(v => v.heir);
    const detail = (label, list) => list.length ? `<small>${label} : ${esc(list.join(', '))}</small>` : '';
    return `<section class="veterans"><h3>Vétérans de « ${esc(gang.chapters.at(-1)?.name || '')} »</h3>
        <p class="muted">Chacun revient à sa valeur, avec son équipement, son XP, ses compétences et ses séquelles. Ceux que vous laissez entrent au mémorial au lancement de la campagne.</p>
        <ul class="rows">${ev.veterans.map(v => `<li class="split"><div><strong>${esc(v.name)}</strong> <span class="muted">${esc(v.type_name)}, ${v.xp} XP</span>
            ${detail('Équipement', v.gear)}${detail('Compétences', v.skills.map(s => skillLabel(state, s)))}${detail('Séquelles', v.injuries)}</div>
            ${v.hired ? '<span class="tag tag-win">Repris</span>'
                : !state.owner ? `<b>${num(v.cost)} créd.</b>`
                : button('rehire', `Reprendre (${num(v.cost)} créd.)`, { cls: 'btn-primary', data: { uid: v.uid }, disabled: waiting, title: waiting ? 'Choisissez d\'abord le nouveau chef' : '' })}</li>`).join('')}</ul></section>`;
}

function fighterCard(state, f) {
    const { gang, rules } = state;
    const row = state.ev.fighters[f.uid];
    const type = state.items[`type/${f.uid}`];
    const roles = f.subtypes.map(s => rules.subtypes[s] || s).filter(r => r !== row.type_name);
    const spec = rules.specializations.find(s => s.id === f.specialization);
    const badges = [
        f.status !== 'active' ? `<span class="tag tag-${f.status}">${STATUS[f.status]}${f.status === 'captured' && f.ransom ? `, rançon ${f.ransom}` : ''}</span>` : '',
        f.veteran ? '<span class="tag">Vétéran</span>' : '',
        row.pending ? `<span class="tag tag-pending">${row.pending.count > 1 ? `${row.pending.count} avancées` : 'Avancée'} à résoudre</span>` : ''
    ].join('');
    const extras = [
        ...(type.options || []).filter(o => f.options.includes(o.id)).map(o => o.label),
        ...f.mutations.map(id => state.catalog?.mutations?.find(m => m.id === id)?.name || id.replaceAll('_', ' '))
    ];
    const line = (label, value) => value ? `<p class="line"><b>${label}</b> ${value}</p>` : '';
    const campaign = gang.phase !== 'creation';
    return `<article class="card card-${f.status}">
        <header><div><h3>${esc(f.name)}</h3>
            <p class="muted">${esc([row.type_name, roles.join(', ')].filter(Boolean).join(' · '))}${spec ? ` · ${esc(spec.fr)}` : ''}</p></div>
            <strong class="cost">${num(row.cost)}<small> créd.</small></strong></header>
        ${badges ? `<div class="tags">${badges}</div>` : ''}
        ${statTable(state, row.stats, f.mods)}
        ${profilesTable(ownProfiles(state, f, type))}
        ${line('Équipement', esc([...gearNames(state, f), ...[].concat(type.included || [])].join(', ')))}
        ${line('Options', esc(extras.join(', ')))}
        ${line('Compétences', esc([...row.skills.map(s => skillLabel(state, s)), f.skills_text].filter(Boolean).join(', ')))}
        ${line('Séquelles', esc(f.injuries.map(i => i.fr).join(', ')))}
        ${f.glitches ? line('Défaillances', f.glitches) : ''}
        ${line('Notes', esc(f.notes).replaceAll('\n', '<br>'))}
        <p class="xp"><b>${f.xp} XP</b> ${rules.manual ? 'à dépenser' : esc(row.title)}${row.next_xp ? ` · prochain palier ${row.next_xp}` : ''}${campaign ? ` · ${f.battles} bataille${f.battles > 1 ? 's' : ''}, ${f.kills} mis Hors de Combat` : ''}${f.subtypes.includes('Spyrer') ? ` · compteur ${f.kill_count}` : ''}</p>
        ${state.owner ? `<footer>
            ${(rules.manual ? campaign && gang.phase !== 'ended' && f.status !== 'captured' : row.pending) && (gang.market || gang.settings.free_edit) ? button('advance-form', '⭐ Avancée', { cls: 'btn-accent', data: { uid: f.uid } }) : ''}
            ${button('equip', '🔧 Équiper', { data: { uid: f.uid } })}
            ${button('edit', '✏️ Modifier', { data: { uid: f.uid } })}
            ${campaign || f.veteran || f.subtypes.includes('Leader') || f.subtypes.includes('Pet') ? '' : button('clone', '⧉ Copier', { data: { uid: f.uid } })}
            ${button('remove', campaign ? 'Retraite' : 'Retirer', { cls: 'btn-danger-outline', data: { uid: f.uid, confirm: 1 } })}
        </footer>` : ''}
    </article>`;
}

export function statTable(state, stats, mods = {}) {
    const keys = Object.keys(state.rules.stats);
    return `<table class="stats"><thead><tr>${keys.map(k => `<th scope="col"><abbr title="${esc(state.rules.stat_names[k])}">${statLabel(state, k)}</abbr></th>`).join('')}</tr></thead>
        <tbody><tr>${keys.map(k => `<td${mods[k] ? ` class="${mods[k] > 0 ? 'up' : 'down'}"` : ''}>${esc(stats[k])}</td>`).join('')}</tr></tbody></table>`;
}

const itemOf = (state, owned) => state.items[`${owned.list}/${owned.id}`];
/** Les profils de munitions optionnelles n'apparaissent que si elles ont été achetées. */
export function itemProfiles(item, upgrades) {
    const locked = (item.upgrades || []).filter(u => !upgrades.includes(u.id)).map(u => u.name.toLowerCase());
    return (item.profiles || []).filter(p => !locked.includes(p.n.toLowerCase()));
}
const ownProfiles = (state, f, type) => [
    ...(type.weapons || []),
    ...f.equipment.flatMap(o => {
        // Une munition ou une grenade garde le nom de son arme.
        const item = itemOf(state, o);
        return itemProfiles(item, o.upgrades).map(p =>
            p.n.toLowerCase() === item.name.toLowerCase() ? p : { ...p, n: `${item.name} : ${p.n}` });
    })
];
const gearNames = (state, f) => f.equipment.map(o => [o, itemOf(state, o)]).filter(([, i]) => !i.profiles?.length)
    .map(([o, i]) => i.name + upgradeNames(i, o));
export const upgradeNames = (item, owned) => {
    const names = (item.upgrades || []).filter(u => owned.upgrades.includes(u.id)).map(u => u.name);
    return names.length ? ` (${names.join(', ')})` : '';
};

export function profilesTable(profiles) {
    if (!profiles.length) return '';
    return `<table class="weapons"><thead><tr><th scope="col">Arme</th><th scope="col"><abbr title="Portée courte">PC</abbr></th><th scope="col"><abbr title="Portée longue">PL</abbr></th><th scope="col"><abbr title="Force">F</abbr></th><th scope="col"><abbr title="Pénétration d'armure">PA</abbr></th><th scope="col"><abbr title="Dégâts">D</abbr></th></tr></thead><tbody>
        ${profiles.map(p => `<tr><td>${esc(p.n)}${p.t?.length ? `<small>${esc(p.t.join(', '))}</small>` : ''}</td><td>${esc(p.sr)}</td><td>${esc(p.lr)}</td><td>${esc(p.s)}</td><td>${esc(p.ap)}</td><td>${esc(p.l)}</td></tr>`).join('')}
    </tbody></table>`;
}

const itemsTable = (state, items) => `<ul class="plain">${items.map(o => {
    const item = itemOf(state, o);
    return `<li>${esc(item.name + upgradeNames(item, o))}</li>`;
}).join('')}</ul>`;

// ------------------------------------------------------------------ Campagne et historique

function campaign(state) {
    const { gang, ev, rules } = state;
    if (gang.phase === 'creation') return `<p class="empty">La campagne démarre une fois la liste validée. Territoires et totaux apparaîtront ici.</p>${chapters(state)}`;
    const totals = { dominator: gang.territories.length, slaughterer: gang.totals.ooa, creditor: num(ev.wealth), warmonger: gang.totals.battles, powerbroker: ev.reputation };
    return `<div class="columns">
        <section><h3>Territoires</h3>${gang.territories.length ? `<ul class="rows">${gang.territories.map(t => {
            const info = territory(state, t.id);
            const notes = [incomeText(info.income), info.reputation ? `+${info.reputation} réputation` : '', info.alt ? `ou : ${info.alt}` : '', info.special || ''].filter(Boolean);
            return `<li><strong>${esc(info.name)}</strong>${info.fr === info.name ? '' : ` <span class="muted">${esc(info.fr)}</span>`}<small>${esc(notes.join(' · '))}</small></li>`;
        }).join('')}</ul>` : '<p class="empty">Aucun territoire. Ajoutez-en un avec l\'ajustement manuel, ou gagnez-le en bataille.</p>'}</section>
        ${rules.tactics.length || gang.tactics.length ? `<section><h3>Tactiques</h3>${gang.tactics.length ? `<ul class="rows">${gang.tactics.map(t => `<li class="split"><strong>${esc(t)}</strong>${state.owner ? button('use-tactic', 'Utilisée', { data: { name: t } }) : ''}</li>`).join('')}</ul>` : '<p class="empty">Aucune tactique. Un Chef ou un Champion peut en préparer une pendant l\'après-cycle.</p>'}</section>` : ''}
        <section><h3>${rules.manual ? 'Totaux' : 'Course aux Triomphes'}</h3><ul class="rows">${rules.triumphs.map(t => `<li class="split"><span><strong>${esc(t.name)}</strong>${t.fr === t.name ? '' : `<small>${esc(t.fr)}</small>`}</span><b>${totals[t.id]}</b></li>`).join('')}</ul>
            <p class="muted">${count(gang.totals.wins, 'victoire')}, ${count(gang.totals.losses, 'défaite')}, ${count(gang.totals.draws, 'égalité')}.</p></section>
        <section><h3>Mémorial</h3>${gang.memorial.length ? `<ul class="rows">${gang.memorial.map(m => `<li><strong>${esc(m.name)}</strong> <span class="muted">${esc(m.type)}</span><small>${m.campaign ? `${esc(m.campaign)}, cycle` : 'Cycle'} ${m.cycle} · ${esc(m.cause)} · ${m.xp} XP, ${m.kills} mis Hors de Combat</small></li>`).join('')}</ul>` : '<p class="empty">Personne n\'est tombé. Pour l\'instant.</p>'}</section>
    </div>
    ${chapters(state)}
    ${state.owner ? `<div class="toolbar">${button('adjust-form', '🛠️ Ajustement manuel')}${gang.phase === 'ended' ? '' : button('end-campaign', '🏁 Terminer la campagne', { data: { confirm: 1 } })}</div>` : ''}`;
}

/** Bilan des campagnes déjà terminées par ce gang, la plus récente d'abord. */
function chapters({ gang, rules }) {
    if (!gang.chapters.length) return '';
    const names = ids => ids.map(id => rules.triumphs.find(t => t.id === id)?.name || id).join(', ');
    return `<section class="chapters"><h3>Campagnes passées</h3><ul class="rows">${gang.chapters.map(c => `<li>
        <div class="split"><strong>${esc(c.name)}</strong><span class="muted">${new Date(c.at).toLocaleDateString('fr-FR')}</span></div>
        <small>${c.battles} bataille${c.battles > 1 ? 's' : ''} : ${c.wins} V, ${c.losses} D, ${c.draws} É · ${c.ooa} mis Hors de Combat · ${c.territories} territoire${c.territories > 1 ? 's' : ''} · réputation ${c.reputation} · richesse ${num(c.wealth)}</small>
        ${c.triumphs.length ? `<small>🏆 ${esc(names(c.triumphs))}</small>` : ''}</li>`).reverse().join('')}</ul></section>`;
}

function history(state) {
    const { log } = state.gang;
    if (!log.length) return '<p class="empty">Chaque bataille et chaque après-cycle sera consigné ici.</p>';
    return `<ol class="timeline">${log.map((entry, i) => {
        // Les notes reprises de l'ancienne page 2017 n'ont pas gardé la valeur du gang
        const known = entry.type !== 'note';
        const delta = known && i && log[i - 1].type !== 'note' ? entry.rating - log[i - 1].rating : 0;
        return `<li><div class="split"><strong>${esc(entry.title)}</strong>${entry.result ? `<span class="tag tag-${entry.result}">${RESULT[entry.result]}</span>` : ''}</div>
            <small>Cycle ${entry.cycle} · ${new Date(entry.at).toLocaleDateString('fr-FR')}${known ? ` · valeur ${num(entry.rating)}${delta ? ` (${delta > 0 ? '+' : ''}${num(delta)})` : ''} · richesse ${num(entry.wealth)} · réputation ${entry.reputation}` : ''}</small>
            ${entry.lines.length ? `<details><summary>Détail</summary><ul class="plain">${entry.lines.map(l => `<li>${esc(l)}</li>`).join('')}</ul></details>` : ''}</li>`;
    }).reverse().join('')}</ol>`;
}

// ------------------------------------------------------------------ Réglages

export const field = (label, control, hint = '') => `<label class="field"><span>${label}</span>${control}${hint ? `<small>${hint}</small>` : ''}</label>`;
export const check = (attrs, label, checked = false) => `<label class="check"><input type="checkbox" ${attrs}${checked ? ' checked' : ''}> <span>${label}</span></label>`;

/** Durée de la campagne. @param {string} attr attribut qui porte le nom du réglage */
export function cycleFields({ gang, rules }, attr) {
    const input = key => `<input type="number" min="1" max="20" ${attr}="${key}" value="${gang.settings[key]}">`;
    return rules.campaign.phases.takeover
        ? field('Cycles d\'Occupation', input('occupation_cycles')) + field('Cycles de Conquête', input('takeover_cycles'))
        : field('Nombre de cycles', input('occupation_cycles'));
}

function settings(state) {
    const { gang, rules } = state;
    const s = gang.settings;
    const creation = gang.phase === 'creation';
    const select = (key, pairs, label) => field(label, `<select data-change="setting" data-key="${key}">${pairs.map(([v, l]) => option(v, l, s[key] === v)).join('')}</select>`);
    const houses = state.index.gangs.filter(g => g.group === 'Maisons de clan').map(g => [g.id, g.name]);
    const sets = rules.skill_sets.slice(0, 6);
    return `<div class="form-grid">
        ${field('Nom du gang', `<input type="text" maxlength="140" data-change="gang-field" data-key="name" value="${esc(gang.name)}">`)}
        ${field('Nom de la campagne', `<input type="text" maxlength="120" data-change="setting" data-key="campaign_name" value="${esc(s.campaign_name)}">`)}
        ${creation ? field('Budget de départ (crédits)', `<input type="number" min="100" max="10000" step="50" data-change="setting" data-key="budget" value="${s.budget}">`) : ''}
        ${['creation', 'ended'].includes(gang.phase) ? '' : cycleFields(state, 'data-change="setting" data-key')}
        ${creation && gang.gang_id === 'house_cawdor' ? select('path', [['pious', 'Pieux (Pious)'], ['fanatic', 'Fanatique (Fanatic)']], 'Voie du gang') : ''}
        ${creation && gang.gang_id === 'outcast' ? select('affiliation', [['clanless', 'Sans clan'], ['clan_house', 'Maison de clan'], ['mutant', 'Mutants'], ['aranthian', 'Aranthian']], 'Affiliation') : ''}
        ${creation && gang.gang_id === 'outcast' && s.affiliation === 'clan_house' ? select('clan_house', houses, 'Maison affiliée') : ''}
        ${creation && gang.gang_id === 'venator' ? s.skill_ranks.map((id, i) => field(`Liste de compétences ${i + 1}`, `<select data-change="skill-rank" data-key="${i}">${sets.map(x => option(x.id, x.name, x.id === id)).join('')}</select>`)).join('') : ''}
        ${field('Notes', `<textarea rows="5" maxlength="10000" data-change="gang-field" data-key="notes">${esc(gang.notes)}</textarea>`)}
    </div>
    ${check('data-change="setting" data-key="free_edit"', 'Mode libre : achats, avancées et combats à tout moment (arbitre ou campagne maison)', s.free_edit)}
    ${check('data-change="public"', 'Gang public : toute personne ayant le lien peut le consulter', gang.is_public)}
    ${gang.is_public && gang.id ? `<div class="toolbar">${button('share', '🔗 Copier le lien')}</div>` : ''}
    ${gang.is_public && !gang.id ? '<p class="muted">Sauvegardez le gang pour obtenir son lien.</p>' : ''}`;
}
