import { escapeHtml as esc } from './unit_editor.js?v=9.8';
import {
    STATUS, bothNames, button, byUid, canShop, check, cycleFields, field, gangMeta, itemProfiles, num, option, profilesTable,
    setName, skillLabel, statLabel, statTable, territory, upgradeNames, pendingReport
} from './necromunda_views.js?v=9.8';

// Formulaires : recrutement, équipement, bataille, après-cycle, avancées.

const dice = (name, faces, label) => field(label, `<select name="${name}">${option('', 'Lancer pour moi')}${Array.from({ length: faces }, (_, i) => option(i + 1, i + 1)).join('')}</select>`);
const number = (name, label, max = 30, min = 0) => field(label, `<input type="number" name="${name}" min="${min}" max="${max}" value="0" inputmode="numeric">`);
/** Catégories d'un objet saisi par le joueur, dans l'ordre attendu par le serveur. */
const FREE_CATEGORIES = ['Armes de base', 'Corps à corps', 'Pistolets', 'Armes spéciales', 'Armes lourdes', 'Grenades', 'Équipement'];
const heldOf = (gang, id) => gang.territories.some(t => t.id === id);

// ------------------------------------------------------------------ Recrutement

export function recruitForm(state) {
    const { catalog, gang, rules } = state;
    const types = catalog.fighters.filter(t => !t.subtypes.includes('Pet'));
    const left = state.ev.credits + (gang.market?.grant || 0);
    return `<p class="muted">Crédits disponibles : <b>${num(left)}</b></p>
        <div class="recruits">${types.map(t => `<article class="recruit">
            <div class="split"><div><strong>${esc(t.name)}</strong><small>${esc(t.subtypes.map(s => rules.subtypes[s] || s).filter(r => r !== t.name).join(', '))}</small></div>
            ${button('recruit-type', `${num(t.cost)} créd. ➕`, { cls: 'btn-primary', data: { id: t.id } })}</div>
            ${statTable(state, t.stats || t.profiles[0])}
            ${t.profiles ? '<small class="muted">Profil au choix après recrutement.</small>' : ''}
        </article>`).join('')}</div>
        <details class="custom"${types.length ? '' : ' open'}><summary>Combattant personnalisé (${rules.manual ? 'autre faction, ' : ''}Suiveur, mercenaire, règle maison)</summary>
        <form data-form="custom">
            ${customFields(state)}
            <div class="toolbar"><button type="submit" class="btn btn-primary">Ajouter au gang</button></div>
        </form></details>`;
}

/** Profil saisi par le joueur ; avec un combattant déjà recruté, sa fiche actuelle. */
function customFields(state, custom = null) {
    const { rules } = state;
    const start = { M: 5, S: 3, T: 3, W: 1, A: 1, I: 3, Sv: 6, Ld: 6, Cl: 6, Wil: 6, Int: 6, ...(rules.manual ? { I: 4, Ld: 7, Cl: 7, Wil: 7, Int: 7 } : {}) };
    // Un vide signifie que l'édition ou le livre ne donne pas cette valeur
    const stat = k => custom ? custom.stats[k].replace(/\D/g, '') : start[k] ?? 4;
    const roles = ['Hanger-on', 'Brute', 'Ganger', 'Champion', 'Leader', 'Prospect', 'Beast'].filter(s => rules.subtypes[s]);
    return `<div class="form-grid">
                ${field(custom ? 'Nom du profil' : 'Nom', `<input type="text" name="name" maxlength="80" required value="${esc(custom?.name || '')}">`)}
                ${field('Coût en crédits', `<input type="number" name="cost" min="0" max="2000" required value="${custom?.cost ?? 50}">`)}
                ${custom ? '' : field('XP de départ', `<input type="number" name="xp" min="0" max="500" value="${rules.manual ? 0 : 1}">`)}
                ${field('Rôle', `<select name="subtype">${roles.map(s => option(s, rules.subtypes[s], custom?.subtypes.includes(s))).join('')}</select>`)}
                ${rules.manual ? '' : field('Type', `<select name="type">${option('Fighter', 'Combattant')}${option('Vehicle', 'Véhicule', custom?.type === 'Vehicle')}</select>`)}
                ${field('Équipement inclus', `<input type="text" name="included" maxlength="120" placeholder="Armure, arme fournie…" value="${esc(custom?.included || '')}">`)}
            </div>
            <div class="stat-inputs">${Object.keys(rules.stats).map(k => field(`<abbr title="${esc(rules.stat_names[k])}">${statLabel(state, k)}</abbr>`, `<input type="number" name="stat_${k}" min="0" max="12" value="${stat(k)}">`)).join('')}</div>`;
}

export function customParams(state, form) {
    const { subtype, ...data } = Object.fromEntries(new FormData(form));
    // Une case vidée reste sans valeur (« - »)
    const stats = Object.fromEntries(Object.keys(state.rules.stats).map(k => [k, data[`stat_${k}`] || '-']));
    return { name: data.name, cost: data.cost, xp: data.xp, type: data.type, subtypes: [subtype], included: data.included, stats };
}

// ------------------------------------------------------------------ Équipement

export function equipForm(state, uid, shop) {
    const { gang, ev } = state;
    const fighter = uid === 'stash' ? null : byUid(gang, uid);
    const owned = fighter ? fighter.equipment : gang.stash;
    const open = canShop(gang) && gang.phase !== 'ended';
    const slots = fighter ? ev.fighters[uid].slots : null;
    const funds = [`${num(ev.credits)} crédits`];
    if (gang.market?.grant) funds.push(`${gang.market.grant} crédits de Trêve`);
    if (gang.market?.trading) funds.push(`${gang.market.tp} TP`);
    const targets = [...(fighter ? [['stash', 'la réserve']] : []), ...gang.fighters.filter(f => f.uid !== uid).map(f => [f.uid, f.name])];
    return `<p class="muted">Disponible : <b>${funds.join(', ')}</b>${slots ? ` · emplacements d'armes ${slots.used} / ${slots.max}` : ''}</p>
        <h4>${fighter ? 'Équipement porté' : 'Dans la réserve'}</h4>
        ${owned.length ? `<ul class="rows">${owned.map(o => {
            const item = state.items[`${o.list}/${o.id}`];
            // Pendant une refondation, un vétéran garde ce qu'il possédait déjà.
            const locked = gang.phase === 'creation' && fighter?.veteran && !o.fresh;
            const ammo = open && !locked ? (item.upgrades || []).filter(u => !o.upgrades.includes(u.id) || gang.phase === 'creation').map(u =>
                button('upgrade', `${o.upgrades.includes(u.id) ? '✓' : '➕'} ${esc(u.name)} (${u.cost})`, { cls: o.upgrades.includes(u.id) ? 'btn-accent' : 'btn-ghost', data: { item: o.uid, id: u.id } })).join('') : '';
            const removable = open && !locked && (gang.phase === 'creation' || !fighter);
            return `<li><div class="split"><strong>${esc(item.name + upgradeNames(item, o))}</strong>
                <span class="actions">${open && !locked ? `<select data-change="move" data-item="${o.uid}" aria-label="Confier ${esc(item.name)} à">${option('', 'Confier à…', true)}${targets.map(([id, name]) => option(id, name)).join('')}</select>` : ''}
                ${removable ? button('sell', gang.phase === 'creation' ? 'Retirer' : 'Vendre', { cls: 'btn-danger-outline', data: { item: o.uid } }) : ''}</span></div>
                ${ammo ? `<div class="actions">${ammo}</div>` : ''}</li>`;
        }).join('')}</ul>` : '<p class="empty">Rien pour l\'instant.</p>'}
        <h4>Acheter</h4>
        ${open ? shopList(state, shop) + customItem(shop) : '<p class="empty">Les achats se font pendant l\'après-cycle.</p>'}`;
}

/** Objet absent des listes : le joueur donne son nom et son coût. */
const customItem = shop => `<details class="custom"${shop.length ? '' : ' open'}><summary>Objet hors liste (autre livre, règle maison)</summary>
        <form data-form="custom-item"><div class="form-grid">
            ${field('Nom', '<input type="text" name="name" maxlength="80" required>')}
            ${field('Coût en crédits', '<input type="number" name="cost" min="0" max="5000" required inputmode="numeric">')}
            ${field('Catégorie', `<select name="cat">${FREE_CATEGORIES.map((c, i) => option(i, c, i === FREE_CATEGORIES.length - 1)).join('')}</select>`)}
        </div>${check('name="two_slots"', 'Arme encombrante (2 emplacements)')}
        <div class="toolbar"><button type="submit" class="btn btn-primary">Acheter cet objet</button></div></form></details>`;

function shopList(state, items) {
    if (!items.length) return '<p class="empty">Aucune liste d\'équipement ouverte pour ce combattant.</p>';
    const groups = new Map();
    for (const item of items) {
        const key = `${item.list === 'trading_post' ? 'Comptoir' : 'Liste du gang'} · ${item.cat}`;
        groups.set(key, [...(groups.get(key) || []), item]);
    }
    return `<input type="search" class="shop-search" data-input="shop-search" placeholder="Chercher une arme, une armure…" aria-label="Chercher un objet" value="${esc(state.shopQuery)}">
        ${[...groups].map(([name, list]) => `<section class="shop-group"><h5>${esc(name)}</h5>${list.map(i => `
            <div class="shop-item${i.why ? ' locked' : ''}" data-name="${esc(i.name.toLowerCase())}">
                <div class="split"><div><strong>${esc(i.name)}</strong>${i.slots === 2 ? '<small>2 emplacements</small>' : ''}${i.why ? `<small>${esc(i.why)}</small>` : ''}</div>
                ${button('buy', `${num(i.cost)} créd.${i.list === 'trading_post' && i.tp ? ` · ${i.tp} TP` : ''}`, { cls: 'btn-primary', data: { id: i.id, list: i.list }, disabled: !!i.why, title: i.why || '' })}</div>
                ${i.profiles?.length ? `<details><summary>Profil</summary>${profilesTable(itemProfiles(i, (i.upgrades || []).map(u => u.id)))}</details>` : ''}
            </div>`).join('')}</section>`).join('')}`;
}

// ------------------------------------------------------------------ Fiche du combattant

export function editForm(state, uid) {
    const { gang, rules, ev } = state;
    const f = byUid(gang, uid);
    const type = state.items[`type/${uid}`];
    const row = ev.fighters[uid];
    const creation = gang.phase === 'creation';
    const fixed = creation && f.veteran;
    const open = !fixed && (creation || !!gang.market);
    const attrs = key => `data-change="fighter" data-uid="${uid}" data-key="${key}"`;
    const blank = value => value ? '' : option('', 'À choisir', true, true);
    const mutable = gang.gang_id === 'outcast' && gang.settings.affiliation === 'mutant' && !f.custom && !f.subtypes.includes('Pet');
    const toggles = (label, act, list, chosen) => list?.length ? `<h4>${label}</h4><div class="actions">${list.map(o =>
        button(act, `${chosen.includes(o.id) ? '✓' : '➕'} ${esc(o.label || o.name)} (${o.cost})`, { cls: chosen.includes(o.id) ? 'btn-accent' : 'btn-ghost', data: { uid, id: o.id } })).join('')}</div>` : '';
    return `<div class="form-grid">
        ${field('Nom', `<input type="text" maxlength="80" ${attrs('name')} value="${esc(f.name)}">`)}
        ${f.subtypes.includes('Specialist') ? field('Spécialisation', `<select ${attrs('specialization')}${(creation && !fixed) || !f.specialization ? '' : ' disabled'}>${blank(f.specialization)}${rules.specializations.map(s => option(s.id, `${s.fr} : ${skillLabel(state, s.skill)}`, s.id === f.specialization)).join('')}</select>`) : ''}
        ${row.start_skills.length && !fixed ? field('Compétence de départ', `<select ${attrs('start_skill')}>${blank(f.start_skill)}${row.start_skills.map(s => option(s, skillLabel(state, s), s === f.start_skill)).join('')}</select>`) : ''}
        ${type.profiles && open ? field('Profil', `<select ${attrs('profile')}>${type.profiles.map((p, i) => option(i, `${i + 1} : ${Object.entries(p).map(([k, v]) => `${statLabel(state, k)} ${v}`).join(', ')}`, i === f.profile)).join('')}</select>`) : ''}
        ${type.access_by_archetype && open ? field('Archétype', `<select ${attrs('archetype')}>${Object.entries(rules.archetypes).map(([id, name]) => option(id, name, id === f.archetype)).join('')}</select>`) : ''}
        ${type.legacies && open ? field('Héritage de Maison', `<select ${attrs('legacy')}>${type.legacies.map(id => option(id, gangMeta(state, id).name, id === f.legacy)).join('')}</select>`) : ''}
        ${f.subtypes.includes('Pet') && !fixed ? field('Propriétaire', `<select ${attrs('owner')}>${byUid(gang, f.owner) ? '' : option('', 'Aucun', true, true)}${gang.fighters.filter(o => !o.subtypes.includes('Pet')).map(o => option(o.uid, o.name, o.uid === f.owner)).join('')}</select>`) : ''}
        ${rules.manual || f.skills_text ? field('Compétences', `<textarea rows="3" maxlength="400" ${attrs('skills_text')}>${esc(f.skills_text)}</textarea>`) : ''}
        ${field('Notes', `<textarea rows="3" maxlength="1000" ${attrs('notes')}>${esc(f.notes)}</textarea>`)}
    </div>
    ${fixed ? '<p class="muted">Ce vétéran revient tel quel. Son équipement et ses choix pourront changer pendant les après-cycles.</p>' : toggles('Options', 'toggle-option', type.options, f.options)}
    ${mutable && !fixed ? toggles('Mutations', 'toggle-mutation', state.catalog.mutations, f.mutations) : ''}
    ${f.injuries.length && (rules.manual || gang.settings.free_edit) ? `<h4>Séquelles</h4><ul class="plain">${f.injuries.map((i, n) => `<li class="split"><span>${esc(i.fr)}</span>${button('remove-injury', 'Retirer', { cls: 'btn-danger-outline', data: { uid, injury: n, confirm: 1 } })}</li>`).join('')}</ul>` : ''}
    ${f.custom && !fixed ? `<details class="custom"><summary>Corriger le profil et le coût</summary><form data-form="custom-edit" data-uid="${uid}">${customFields(state, f.custom)}
        <div class="toolbar"><button type="submit" class="btn btn-primary">Mettre à jour</button></div></form></details>` : ''}
    ${rules.manual ? '' : `<p class="muted">Listes primaires : ${esc(row.access.primary.map(s => setName(state, s)).join(', ') || 'aucune')}. Secondaires : ${esc(row.access.secondary.map(s => setName(state, s)).join(', ') || 'aucune')}.</p>`}`;
}

// ------------------------------------------------------------------ Lancement de campagne

export function startForm(state) {
    const { settings } = state.gang;
    const left = state.ev.veterans.filter(v => !v.hired).length;
    return `<form data-form="start">${left ? `<p><b>${left} vétéran${left > 1 ? 's' : ''}</b> non repris ${left > 1 ? 'quitteront' : 'quittera'} le gang et ${left > 1 ? 'entreront' : 'entrera'} au mémorial.</p>` : ''}<p>Les ${num(state.ev.credits)} crédits restants rejoignent la réserve.${state.rules.manual ? '' : ` Le gang commence avec ${state.gang.gang_id === 'spyre_hunting' ? 'son Camp de base' : 'sa Colonie'} et un second territoire.`}</p>
        ${startFields(state, settings.campaign_name)}
        <div class="toolbar"><button type="submit" class="btn btn-gold">Lancer la campagne</button></div></form>`;
}

const startFields = (state, name) => `<div class="form-grid">
        ${field('Nom de la campagne', `<input type="text" name="campaign_name" maxlength="120" value="${esc(name)}">`)}
        ${field(state.rules.manual ? 'Territoire de départ' : 'Second territoire', `<select name="territory">${state.rules.manual ? option('', 'Aucun') : ''}${option('random', state.rules.manual ? 'Tirer au sort' : 'Tirer au sort (D66)')}${territoryOptions(state)}</select>`)}
        ${cycleFields(state, 'name')}
        </div>`;

const territoryOptions = (state, keep = () => true) => state.rules.territories.filter(t => !t.fixed && keep(t)).map(t => option(t.id, bothNames(t))).join('');

// ------------------------------------------------------------------ Rapport de bataille

const injuryTable = (state, uid) => {
    const isVehicle = state.ev.fighters[uid].type === 'Vehicle';
    return state.rules.injuries[isVehicle ? 'vehicle' : byUid(state.gang, uid).subtypes.includes('Spyrer') ? 'spyrer' : 'fighter'];
};

/** Un rapport par combattant disponible : XP gagnée et état en fin de partie. */
function participants(state) {
    const { gang } = state;
    const ready = gang.fighters.filter(f => f.status === 'active');
    const absent = gang.fighters.filter(f => f.status !== 'active');
    const { manual } = state.rules;
    return `<p class="muted">${manual ? 'Notez l\'XP gagnée par chaque combattant, selon votre livre de règles. Les Hors de Combat comptent dans les totaux du gang.' : `Chaque participant gagne 1 XP, plus 1 par Blessure Grave infligée, 2 par Hors de Combat, 1 de plus si la victime est un Chef ou un Champion, 1 par assistance et 1 pour l'objectif.`}</p>
        ${ready.map(f => `<fieldset class="report" data-uid="${f.uid}">
            <legend>${check('name="played"', `<b>${esc(f.name)}</b>${f.name === state.ev.fighters[f.uid].type_name ? '' : ` <span class="muted">${esc(state.ev.fighters[f.uid].type_name)}</span>`}`, true)}</legend>
            <div class="report-body"><div class="report-grid">
                ${manual ? number('ooa', 'Ennemis mis Hors de Combat') + number('bonus', 'XP gagnée', 20)
        : number('si', 'Blessures Graves') + number('ooa', 'Hors de Combat') + number('elite', 'dont Chefs, Champions') + number('assist', 'Assistances', 20) + number('bonus', 'XP bonus', 20)}
                ${field('État en fin de partie', `<select name="fate" data-change="fate">${option('ok', 'Debout')}${manual ? '' : option('si', 'Gravement blessé')}${option('ooa', 'Hors de Combat')}</select>`)}
            </div>${manual ? '' : check('name="objective"', 'A rempli un objectif')}<div class="report-dice"></div></div>
        </fieldset>`).join('')}
        ${absent.length ? `<p class="muted">Absents : ${esc(absent.map(f => `${f.name} (${STATUS[f.status].toLowerCase()})`).join(', '))}.</p>` : ''}`;
}

/** En 2017, l'équipement des morts revient toujours à la réserve. */
const heldField = state => state.rules.manual ? '' : check('name="held_field"', 'Le gang tient le champ de bataille (récupère l\'équipement des morts)');

/** Bataille déjà saisie par l'arbitre : il ne reste que l'XP et les blessures. */
export function reportPage(state) {
    const entry = pendingReport(state.gang);
    return `<form data-form="report" data-ref="${entry.ref}" class="page-form">
        <h2>${esc(entry.title)}</h2>
        <p>L'arbitre a déjà porté le résultat, les crédits et la réputation. Notez ce qui est arrivé à vos combattants.</p>
        ${heldField(state)}
        <h3>Participants</h3>
        ${participants(state)}
        <div class="sticky-actions">${button('cancel-form', 'Plus tard')}<button type="submit" class="btn btn-gold">Enregistrer le rapport</button></div>
    </form>`;
}

export function battlePage(state) {
    const { gang, rules } = state;
    const reward = rules.campaign.rewards?.[gang.phase === 'takeover' ? 'takeover' : 'occupation'];
    const held = gang.territories.filter(t => !territory(state, t.id).fixed);
    const planned = state.campaign?.planned.find(m => m.cycle === gang.cycle);
    return `<form data-form="battle" class="page-form">
        <h2>Rapport de bataille, cycle ${gang.cycle}</h2>
        <section class="form-grid">
            ${field('Adversaire', `<input type="text" name="opponent" maxlength="80" list="opponents" value="${esc(planned?.opponent || '')}"><datalist id="opponents">${(state.campaign?.opponents || []).map(name => `<option value="${esc(name)}"></option>`).join('')}</datalist>`,
                planned ? 'Rencontre prévue ce cycle : son résultat sera reporté dans la campagne.' : '')}
            ${field('Résultat', `<select name="result" required>${option('', 'À choisir', true, true)}${option('win', 'Victoire')}${option('loss', 'Défaite')}${option('draw', 'Égalité')}</select>`)}
            ${field('Scénario', `<input type="text" name="scenario" maxlength="90" value="${esc(planned?.scenario || '')}">`)}
            ${field('Territoire en jeu', `<select name="stake">${option('', 'Aucun')}<optgroup label="Tenus par le gang">${held.map(t => option(t.id, territory(state, t.id).name)).join('')}</optgroup><optgroup label="Autres">${territoryOptions(state, t => !heldOf(gang, t.id))}</optgroup></select>`)}
            ${field('Sort du territoire', `<select name="territory">${option('none', 'Inchangé')}${option('gain', 'Gagné (après une victoire)')}${option('lose', 'Perdu (après une défaite)')}</select>`)}
            ${reward ? field('Récompense en crédits', '<input type="number" name="credits" min="10" max="120" step="10" placeholder="Lancer pour moi">', `Victoire ${reward.win}, défaite ou égalité ${reward.loss}`)
        : number('credits', 'Crédits gagnés', 10000) + number('bonus_reputation', 'Réputation (+ ou -)', 20, -20)}
        </section>
        ${reward ? check('name="side_job"', `Mission secondaire réussie (${reward.side_job} crédits)`) : ''}
        ${heldField(state)}
        ${rules.scenario ? `<details><summary>Tirer un scénario au sort</summary><div class="toolbar">${button('roll-scenario', '🎲 Tirer')}<span id="scenarioDraw"></span></div></details>` : ''}
        <h3>Participants</h3>
        ${participants(state)}
        <section class="form-grid">
            ${reward ? number('bonus_credits', 'Ajustement de crédits', 5000, -5000) + number('bonus_reputation', 'Ajustement de réputation', 20, -20) : ''}
            ${field('Notes', '<textarea name="notes" rows="2" maxlength="280"></textarea>')}
        </section>
        <div class="sticky-actions">${button('cancel-form', 'Annuler')}<button type="submit" class="btn btn-gold">Enregistrer la bataille</button></div>
    </form>`;
}

/** Jets utiles selon l'état du combattant et la séquelle choisie. */
export function reportDice(state, uid, fate, injury) {
    if (fate === 'ok') return '';
    const table = injuryTable(state, uid);
    const row = table.find(i => String(i.from) === injury);
    const parts = [];
    if (fate === 'si') parts.push(dice('succumb', 6, 'Survie (1-2 : Hors de Combat)'));
    parts.push(field(fate === 'si' ? 'Séquelle s\'il succombe (D66)' : 'Séquelle (D66)', `<select name="injury" data-change="fate">${option('', 'Lancer pour moi')}${table.map(i =>
        option(i.from, `${i.from === i.to ? i.from : `${i.from}-${i.to}`} ${state.rules.manual ? `${i.name} : ` : ''}${i.fr}`, String(i.from) === injury)).join('')}</select>`));
    if (row?.xp_d3 || row?.multiple) parts.push(dice('d3', 3, 'D3'));
    if (row?.captured) parts.push(dice('escape', 6, 'Évasion (1 exécuté, 2-4 rançon, 5-6 évadé)'), dice('ransom', 6, 'Rançon (D6 × 10)'));
    return `<div class="report-grid">${parts.join('')}</div>`;
}

const value = (root, name) => root.querySelector(`[name="${name}"]`)?.value ?? '';
const checked = (root, name) => !!root.querySelector(`[name="${name}"]`)?.checked;

export function battleParams(form) {
    const top = Object.fromEntries(['opponent', 'result', 'scenario', 'stake', 'territory', 'credits', 'bonus_credits', 'bonus_reputation', 'notes'].map(k => [k, value(form, k)]));
    return {
        ...top,
        side_job: checked(form, 'side_job'),
        held_field: checked(form, 'held_field'),
        fighters: [...form.querySelectorAll('.report')].filter(r => checked(r, 'played')).map(r => ({
            uid: r.dataset.uid,
            objective: checked(r, 'objective'),
            ...Object.fromEntries(['si', 'ooa', 'elite', 'assist', 'bonus', 'fate', 'succumb', 'injury', 'd3', 'escape', 'ransom'].map(k => [k, value(r, k)]))
        }))
    };
}

// ------------------------------------------------------------------ Après-cycle

const actionLabel = (rules, id, leader) => ({
    train: `S'entraîner (+${rules.xp.train} XP)`,
    work: `Exploiter un territoire (+${rules.campaign.work_income} crédits)`,
    terrorise: `Terroriser (+${rules.campaign.terrorise_income} crédits)`,
    trading: `Visiter le Comptoir (+${leader ? 2 : 1} TP)`,
    tactics: 'Préparer une tactique',
    medical: `Escorter chez le Doc (${rules.campaign.doc_cost} crédits)`,
    bionics: `Faire poser une bionique (${rules.campaign.bionics_cost} crédits par séquelle)`,
    chop_shop: `Aller au garage (${rules.campaign.chop_shop_cost} crédits par dégât)`,
    evolution: 'Faire évoluer la combinaison (4 victimes)',
    maintenance: `Entretenir la combinaison (${rules.campaign.suit_maintenance_cost} crédits)`,
    other: 'Autre action'
}[id]);

/** Édition sans barème : le joueur donne l'issue des soins et des captures, et ce qu'il a payé. */
const careFields = fighters => fighters.length ? `<h3>Blessés et captifs</h3>${fighters.map(f => `<div class="action-row" data-care="${f.uid}">
        <div><strong>${esc(f.name)}</strong><small>${STATUS[f.status]}</small></div>
        <div class="report-grid">${field('Issue', `<select name="care_fate" required>${f.status === 'critical'
        ? option('', 'À choisir', true, true) + option('saved', 'Sauvé par le Doc') + option('lost', 'Meurt')
        : option('wait', 'Reste captif') + option('saved', 'Libéré') + option('lost', 'Meurt en captivité')}</select>`)}${number('care_cost', 'Crédits payés', 5000)}</div></div>`).join('')}` : '';

/** Revenus tirés aux dés, ou fixés par le joueur quand la liste ne les connaît pas. */
function incomeFields(state) {
    const open = state.gang.territories.filter(t => !/^\d+$/.test(territory(state, t.id).income));
    return open.length ? `<h3>Territoires</h3><div class="form-grid">${open.map(t => {
        const { name, income } = territory(state, t.id);
        const dice = /^\d?D\d{1,2}(\s*[x×]\s*\d{1,3})?$/i.test(income);
        return field(`${esc(name)}${income ? ` (${esc(income)})` : ''}`, `<input type="number" name="income" data-uid="${t.uid}" min="0" max="5000" inputmode="numeric" placeholder="${dice ? 'Lancer pour moi' : '0'}">`);
    }).join('')}</div>` : '';
}

export function cyclePage(state) {
    const { gang, ev, rules } = state;
    const { manual } = rules;
    const captured = gang.fighters.filter(f => f.status === 'captured');
    const critical = gang.fighters.filter(f => f.status === 'critical');
    const spyrers = gang.gang_id === 'spyre_hunting' ? gang.fighters.filter(f => f.status === 'recovery' && f.subtypes.includes('Spyrer')) : [];
    const boons = gang.gang_id === 'spyre_hunting' ? [] : gang.territories.filter(t => territory(state, t.id).alt);
    const possible = f => ev.fighters[f.uid].actions.filter(a =>
        a === 'chop_shop' ? f.injuries.length || f.status === 'critical'
            : f.status === 'active' && (a !== 'evolution' || f.kill_count >= 4)
              && (a !== 'medical' || doctorTargets(state).length) && (a !== 'bionics' || bionicTargets(state, f.uid).length));
    return `<form data-form="cycle" class="page-form">
        <h2>Après-cycle ${gang.cycle}</h2>
        <p class="muted">Les revenus arrivent d'abord, puis les soins et rançons sont payés.${manual ? '' : ` Réputation ${ev.reputation} : +${ev.reputation * rules.campaign.reputation_income} crédits.`}</p>
        ${manual ? careFields([...critical, ...captured]) + incomeFields(state) : ''}
        ${critical.length && !manual ? `<div class="notice error"><strong>État critique</strong><ul>${critical.map(f => `<li>${esc(f.name)} ${ev.fighters[f.uid].type === 'Vehicle' ? 'reste immobilisé sans passage au garage' : 'mourra sans être escorté chez le Doc'}.</li>`).join('')}</ul></div>` : ''}
        ${captured.length && !manual ? `<h3>Rançons</h3>${captured.map(f => check(`name="ransom" value="${f.uid}"`, `Payer ${f.ransom} crédits pour ${esc(f.name)} (sinon le combattant est perdu)`)).join('')}` : ''}
        ${boons.length ? `<h3>Territoires</h3><div class="form-grid">${boons.map(t => {
            const info = territory(state, t.id);
            return field(esc(info.name), `<select name="boon" data-uid="${t.uid}">${option('', `+${info.income} crédits`)}${option('alt', info.alt)}</select>`);
        }).join('')}</div>` : ''}
        ${spyrers.length ? field('Repos au camp de base', `<select name="rested">${option('', 'Personne')}${spyrers.map(f => option(f.uid, f.name)).join('')}</select>`) : ''}
        <h3>Actions des combattants</h3>
        <p class="muted">${manual ? 'Facultatif : ce que vous notez s\'inscrit dans l\'historique.' : `Une action par combattant. ${rules.campaign.work_max + (gang.gang_id === 'house_orlock' ? 1 : 0)} au maximum peuvent exploiter les territoires.`}</p>
        ${gang.fighters.map(f => {
            const list = possible(f);
            const leader = f.subtypes.includes('Leader');
            return `<div class="action-row" data-uid="${f.uid}"><div><strong>${esc(f.name)}</strong><small>${f.status === 'active' ? esc(ev.fighters[f.uid].type_name) : STATUS[f.status]}</small></div>
                ${list.length ? `<select name="action" data-change="cycle-action" aria-label="Action de ${esc(f.name)}">${option('', 'Aucune action')}${list.map(a => option(a, actionLabel(rules, a, leader))).join('')}</select><div class="action-extra"></div>` : ''}</div>`;
        }).join('')}
        <div class="sticky-actions">${button('cancel-form', 'Annuler')}<button type="submit" class="btn btn-gold">Résoudre l'après-cycle</button></div>
    </form>`;
}

const doctorTargets = state => state.gang.fighters.filter(f => f.status === 'critical' && state.ev.fighters[f.uid].type !== 'Vehicle');
const bionicTargets = (state, uid) => state.gang.fighters.filter(f => f.uid !== uid && f.injuries.length && f.status !== 'captured' && state.ev.fighters[f.uid].type !== 'Vehicle');
const injuryChecks = f => f.injuries.map((i, n) => check(`name="injuries" value="${n}"`, esc(i.fr))).join('');

export function actionExtra(state, uid, action, target = '') {
    const { rules } = state;
    const f = byUid(state.gang, uid);
    const pick = list => field('Patient', `<select name="target" data-change="cycle-target">${option('', 'À choisir', !target, true)}${list.map(t => option(t.uid, t.name, t.uid === target)).join('')}</select>`);
    switch (action) {
        case 'medical':
            return pick(doctorTargets(state))
                + field(`Bonus payés (+1 au jet, ${rules.campaign.doc_bonus_cost} crédits chacun)`, '<input type="number" name="extra" min="0" max="5" value="0">')
                + dice('roll', 6, 'Jet du Doc (1 mort, 2-3 séquelle, 4+ guéri)') + dice('roll2', 6, 'Séquelle en cas de 2-3');
        case 'bionics':
            return pick(bionicTargets(state, uid)) + (target ? injuryChecks(byUid(state.gang, target)) : '');
        case 'chop_shop':
            return injuryChecks(f) + (f.status === 'critical' ? check('name="critical"', 'Réparer les dégâts critiques', true) : '');
        case 'evolution':
            return check('name="clear"', 'Effacer les défaillances au lieu d\'augmenter un palier');
        case 'other':
            return field('Précision', '<input type="text" name="note" maxlength="200">');
        default:
            return '';
    }
}

export function cycleParams(form) {
    return {
        rested: value(form, 'rested'),
        ransoms: Object.fromEntries([...form.querySelectorAll('[name="ransom"]:checked')].map(i => [i.value, true])),
        boons: Object.fromEntries([...form.querySelectorAll('[name="boon"]')].filter(s => s.value).map(s => [s.dataset.uid, s.value])),
        incomes: Object.fromEntries([...form.querySelectorAll('[name="income"]')].filter(i => i.value !== '').map(i => [i.dataset.uid, i.value])),
        care: Object.fromEntries([...form.querySelectorAll('[data-care]')].map(r => [r.dataset.care, { fate: value(r, 'care_fate'), cost: value(r, 'care_cost') }])),
        actions: [...form.querySelectorAll('.action-row')].filter(r => value(r, 'action')).map(r => ({
            uid: r.dataset.uid,
            ...Object.fromEntries(['action', 'target', 'extra', 'roll', 'roll2', 'note'].map(k => [k, value(r, k)])),
            clear: checked(r, 'clear'),
            critical: checked(r, 'critical'),
            injuries: [...r.querySelectorAll('[name="injuries"]:checked')].map(i => Number(i.value))
        }))
    };
}

// ------------------------------------------------------------------ Avancées

export function advanceForm(state, uid, roll = '', choice = '') {
    const f = byUid(state.gang, uid);
    const row = state.ev.fighters[uid];
    const { rules } = state;
    if (rules.manual) return manualAdvance(state, f);
    if (row.pending.kind === 'promotion') {
        return `<form data-form="advance" data-uid="${uid}"><p>${esc(f.name)} atteint ${row.pending.threshold} XP et devient Ganger spécialiste (+${rules.xp.prospect_promotion_cost} crédits de valeur).</p>
            ${field('Spécialisation', `<select name="specialization" required>${option('', 'À choisir', true, true)}${rules.specializations.map(s => option(s.id, `${s.fr} : ${skillLabel(state, s.skill)}`)).join('')}</select>`)}
            <div class="toolbar"><button type="submit" class="btn btn-gold">Promouvoir</button></div></form>`;
    }
    const open = row.advances;
    const total = Number(roll);
    const within = rules.advancements.filter(a => a.min <= total && open[a.id]);
    // Si le jet ne laisse rien de possible, la règle permet de prendre n'importe quelle avancée.
    const list = within.length ? within : rules.advancements.filter(a => open[a.id]);
    const picked = list.find(a => a.id === choice);
    const sets = picked?.skill ? open[picked.id] : null;
    return `<form data-form="advance" data-uid="${uid}">
        <p>${esc(f.name)} a franchi le palier de ${row.pending.threshold} XP.${row.pending.count > 1 ? ` ${row.pending.count} avancées l'attendent.` : ''}</p>
        <div class="form-grid">
        ${field('Résultat des 2D6', `<select name="roll" data-change="advance" required>${option('', 'À choisir', !roll, true)}${Array.from({ length: 11 }, (_, i) => option(i + 2, i + 2, String(i + 2) === String(roll))).join('')}</select>`)}
        <div class="field"><span>Pas de dés sous la main ?</span>${button('roll-advance', '🎲 Lancer 2D6', { data: { uid } })}</div>
        ${roll ? field('Avancée', `<select name="choice" data-change="advance" required>${option('', 'À choisir', !picked, true)}${list.map(a => option(a.id, `${a.label} (+${a.cost} crédits)`, a.id === choice)).join('')}</select>`) : ''}
        ${sets && picked.random ? field('Liste à tirer', `<select name="set" required>${Object.keys(sets).map(s => option(s, setName(state, s))).join('')}</select>`) : ''}
        ${sets && !picked.random ? field('Compétence', `<select name="skill" required>${Object.entries(sets).map(([s, names]) => `<optgroup label="${esc(setName(state, s))}">${names.map(n => option(n, skillLabel(state, n))).join('')}</optgroup>`).join('')}</select>`) : ''}
        </div>
        <div class="toolbar"><button type="submit" class="btn btn-gold"${picked ? '' : ' disabled'}>Valider l'avancée</button></div></form>`;
}

/** Édition sans barème : le joueur donne ce que coûte l'avancée. */
const manualAdvance = (state, f) => `<form data-form="advance" data-uid="${f.uid}">
        <p>${esc(f.name)} a <b>${f.xp} XP</b> à dépenser. Le coût en XP et la hausse de valeur se trouvent dans votre livre de règles.</p>
        <div class="form-grid">
            ${field('Caractéristique améliorée', `<select name="stat">${option('', 'Aucune')}${Object.keys(state.rules.stats).map(k => option(k, `${statLabel(state, k)} : ${state.rules.stat_names[k]}`)).join('')}</select>`)}
            ${field('Compétence apprise', '<input type="text" name="label" maxlength="80">')}
            ${number('xp', 'XP dépensée', f.xp)}
            ${number('value', 'Hausse de valeur (crédits)', 1000)}
        </div>
        <div class="toolbar"><button type="submit" class="btn btn-gold">Valider l'avancée</button></div></form>`;

// ------------------------------------------------------------------ Ajustement manuel

export function adjustForm(state) {
    const { gang } = state;
    const held = gang.territories.filter(t => !territory(state, t.id).fixed);
    return `<form data-form="adjust"><p class="muted">Pour une décision d'arbitre, un objet spécial ou une erreur de saisie. Tout est noté dans l'historique.</p><div class="form-grid">
        ${number('credits', 'Crédits (+ ou -)', 10000, -10000)}${number('reputation', 'Réputation (+ ou -)', 100, -100)}
        ${field('Ajouter un territoire', `<select name="add_territory">${option('', 'Aucun')}${option('random', 'Tirer au sort')}${territoryOptions(state)}</select>`)}
        ${field('Ajouter un territoire hors liste', '<input type="text" name="territory_name" maxlength="80" placeholder="Nom du territoire">')}
        ${field('Revenu de ce territoire', '<input type="text" name="territory_income" maxlength="40" placeholder="15 ou D6x10">')}
        ${field('Retirer un territoire', `<select name="remove_territory">${option('', 'Aucun')}${held.map(t => option(t.uid, territory(state, t.id).name)).join('')}</select>`)}
        ${field('Combattant', `<select name="uid">${option('', 'Aucun')}${gang.fighters.map(f => option(f.uid, f.name)).join('')}</select>`)}
        ${number('xp', 'XP du combattant (+ ou -)', 500, -500)}
        ${field('État du combattant', `<select name="status">${option('', 'Inchangé')}${Object.entries(STATUS).map(([id, l]) => option(id, l)).join('')}</select>`)}
        ${field('Raison', '<input type="text" name="reason" maxlength="160">')}
        </div><div class="toolbar"><button type="submit" class="btn btn-gold">Enregistrer</button></div></form>`;
}

// ------------------------------------------------------------------ Campagne suivante

/** Fin de campagne : Triomphes, bonus, et façon de repartir. */
export function nextCampaignForm(state) {
    const { rules, campaign, ev } = state;
    const budget = rules.creation.budget;
    const mode = (value, title, text, checked) => `<label class="mode"><input type="radio" name="mode" value="${value}" data-change="next-mode"${checked ? ' checked' : ''}>
        <span><strong>${title}</strong><small>${text}</small></span></label>`;
    return `<form data-form="next-campaign">
        <p>L'historique, le mémorial et le bilan de cette campagne restent attachés au gang. Territoires, réputation et totaux repartent de zéro.</p>
        <fieldset class="modes"><legend>Comment repartir</legend>
            ${mode('enduring', `Refonder le gang${rules.manual ? '' : ' (règle officielle)'}`, `Le chef se retire et un vétéran le remplace. Vous reprenez les anciens à leur valeur, dans un budget de ${num(budget)} crédits. La réserve et les crédits restants sont perdus.`, true)}
            ${mode('keep', `Garder tout le gang${rules.manual ? '' : ' (règle maison)'}`, `Chef, combattants, réserve et crédits sont conservés, soit ${num(ev.wealth)} de richesse. À convenir avec les autres joueurs.`, false)}
        </fieldset>
        <fieldset class="modes"><legend>${rules.manual ? 'Classements remportés' : 'Triomphes remportés'}</legend><div class="form-grid">
            ${rules.triumphs.map(t => check(`name="triumphs" value="${t.id}"${rules.manual ? '' : ' data-change="next-triumph"'}`, `${esc(t.name)}${t.fr === t.name ? '' : ` <span class="muted">${esc(t.fr)}</span>`}`)).join('')}</div></fieldset>
        <div data-bonus hidden>${field('Bonus pour la prochaine campagne (un seul)', '<select name="bonus"></select>')}</div>
        <div data-start hidden>${startFields(state, '')}</div>
        ${campaign ? `${check('name="copy"', `Laisser ce gang dans « ${esc(campaign.name)} » et continuer avec une copie`, true)}
            <p class="muted">Son classement final y reste intact. La copie est libre de rejoindre une autre campagne partagée.</p>` : ''}
        <div class="toolbar"><button type="submit" class="btn btn-gold">Passer à la nouvelle campagne</button></div></form>`;
}

/** Seul un Triomphe coché peut donner son bonus. */
export function bonusOptions(state, won, chosen) {
    return option('', 'Aucun') + state.rules.triumphs.filter(t => won.includes(t.id)).map(t => option(t.id, `${t.name} : ${t.bonus}`, t.id === chosen)).join('');
}

export function legacyForm(state) {
    const { gang, rules } = state;
    const max = rules.next_campaign.xp_each;
    return `<form data-form="legacy"><p>Répartissez jusqu'à ${gang.carry.xp} XP entre les vétérans, ${max} au plus chacun. La répartition se fait en une seule fois.</p>
        <div class="form-grid">${gang.fighters.filter(f => f.veteran).map(f => field(esc(f.name), `<input type="number" name="${f.uid}" min="0" max="${max}" value="0" inputmode="numeric">`)).join('')}</div>
        <div class="toolbar"><button type="submit" class="btn btn-gold">Donner l'XP</button></div></form>`;
}
