import { escapeHtml as h } from './unit_editor.js?v=9.7';
import { openModal, closeModal, showToast } from './modals.js?v=9.7';
import { openAuthModal } from './auth_ui.js?v=9.7';
import { forgetPlayer, isOffline, kept, keptBoot, request } from './offline.js?v=9.7';
import { followArmy } from './theme.js?v=9.7';

const DRAFT_KEY = 'war_creator_necro2017_draft_v1';
const MAX_KEPT_GANGS = 20;
const STATS = ['M', 'WS', 'BS', 'S', 'T', 'W', 'I', 'A', 'Ld', 'Cl', 'Wil', 'Int'];
const STATUS_LABELS = { active: 'Disponible', recovery: 'En convalescence', captured: 'Capturé', dead: 'Mort', retired: 'Parti du gang' };
const RESULT_LABELS = { a: 'Victoire de', b: 'Victoire de', draw: 'Égalité' };

const main = document.getElementById('necroMain');
const state = {
    user: null, csrf: null, allowRegistration: true,
    catalog: null, gangs: [], campaigns: [],
    gang: null, evaluation: null, campaign: null, dirty: false
};
let evalTimer = null;
let evalSeq = 0;
let currentHash = '';

// --- Serveur -------------------------------------------------------------------

async function api(action, { body = null, query = '', signal } = {}) {
    // Page ouverte sans réseau : la session se retrouve au premier envoi
    if (body !== null && !state.csrf) await refreshLists();
    const res = await request(`api.php?action=${action}${query}`, body === null
        ? { credentials: 'same-origin', signal }
        : {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': state.csrf || '' },
            body: JSON.stringify(body)
        });
    let data;
    try {
        data = await res.json();
    } catch {
        throw new Error(`Réponse du serveur illisible (HTTP ${res.status}).`);
    }
    if (!res.ok || data.ok === false) {
        throw new Error(data.error || 'Erreur du serveur.');
    }
    return data;
}

async function refreshLists() {
    const boot = await keptBoot('necro17', signal => api('necro17_bootstrap', { signal }));
    state.user = boot.user;
    state.csrf = boot.csrf_token;
    state.allowRegistration = boot.allow_registration;
    state.catalog = boot.catalog;
    state.gangs = boot.gangs;
    state.campaigns = boot.campaigns;
    const account = document.getElementById('btnNecroAccount');
    account.innerHTML = state.user
        ? `👤 <span class="necro-account-name">${h(state.user.username)}</span> Déconnexion`
        : '👤 Connexion';
}

/** Gang ou campagne, dont la dernière version vue reste consultable sans réseau. */
const readKept = (kind, id) => kept(`necro17-${kind}:${id}`, () => api(`necro17_${kind}`, { query: `&id=${encodeURIComponent(id)}` }));

/** Affiche toute erreur au lieu de la laisser se perdre dans la console. */
function guard(fn) {
    return async (...args) => {
        try {
            await fn(...args);
        } catch (err) {
            showToast(err.message, true);
        }
    };
}

function requireLogin(reason, then) {
    if (state.user) {
        return then();
    }
    const after = async () => {
        await refreshLists();
        // La fenêtre de connexion se ferme après ce retour : la suite peut alors ouvrir la sienne.
        setTimeout(guard(then), 0);
    };
    openAuthModal({
        initialTab: 'login',
        allowRegistration: state.allowRegistration,
        reasonMessage: reason,
        onLogin: async (payload) => { await api('auth_login', { body: payload }); await after(); },
        onRegister: async (payload) => { await api('auth_register', { body: payload }); await after(); },
        onForgot: (payload) => api('auth_forgot_password', { body: payload })
    });
}

// --- Outils --------------------------------------------------------------------

const house = (id) => state.catalog.houses.find(x => x.id === id);
const category = (id) => state.catalog.categories.find(x => x.id === id)?.name || id;
const uid = () => `f${Date.now().toString(36)}${Math.random().toString(36).slice(2, 7)}`;
const num = (value) => Math.max(0, parseInt(value, 10) || 0);
const fighter = (id) => state.gang.fighters.find(f => f.uid === id);
const onRoster = (f) => !['dead', 'retired'].includes(f.status);
const canEdit = () => state.gang && state.gang.is_owner !== false;

function options(list, selected) {
    return list.map(([value, label]) => `<option value="${h(value)}" ${value === selected ? 'selected' : ''}>${h(label)}</option>`).join('');
}

function log(text) {
    state.gang.log.push({ at: new Date().toISOString(), text });
}

/** Après la fondation, tout achat sort du magot. */
function pay(cost, label) {
    if (!state.gang.founded) return true;
    if (cost > state.gang.credits) {
        showToast(`Il manque ${cost - state.gang.credits} crédits.`, true);
        return false;
    }
    state.gang.credits -= cost;
    log(`${label} : -${cost} crédits`);
    return true;
}

function changed({ rerender = true } = {}) {
    state.dirty = true;
    if (!state.gang.id) {
        localStorage.setItem(DRAFT_KEY, JSON.stringify(state.gang));
    }
    if (rerender) renderGang();
    clearTimeout(evalTimer);
    evalTimer = setTimeout(guard(evaluate), 200);
}

async function evaluate() {
    const seq = ++evalSeq;
    const res = await api('necro17_evaluate', { body: state.gang });
    if (seq !== evalSeq || !state.gang) return;
    state.evaluation = res.evaluation;
    renderGang();
}

function modalForm(title, html, submitLabel, onSubmit, opts = {}) {
    openModal(title, `<form class="necro-form" id="necroForm">${html}
        <div class="necro-row"><button type="submit" class="btn ${opts.danger ? 'btn-danger-outline' : 'btn-gold'}">${h(submitLabel)}</button></div>
    </form>`, opts);
    const form = document.getElementById('necroForm');
    form.querySelector('input:not([type="checkbox"]), select, textarea')?.focus();
    form.addEventListener('submit', guard(async (event) => {
        event.preventDefault();
        const button = event.submitter;
        if (button) button.disabled = true;
        try {
            if (await onSubmit(Object.fromEntries(new FormData(form))) !== false) closeModal();
        } finally {
            if (button) button.disabled = false;
        }
    }));
    return form;
}

const confirmModal = (title, text, label, onConfirm) => modalForm(title, `<p>${h(text)}</p>`, label, onConfirm, { danger: true });

// --- Liste des gangs -------------------------------------------------------------

function renderGangs() {
    followArmy('');
    const draft = readDraft();
    main.innerHTML = `<div class="necro-wrap">
        <div class="necro-head"><h2>Mes gangs</h2><button type="button" class="btn btn-gold" data-act="new-gang">Créer un gang</button></div>
        <div class="necro-grid">
            ${draft ? `<a class="necro-card" href="#/gang/brouillon"><strong>${h(draft.name)}</strong><p>Brouillon gardé dans ce navigateur</p></a>` : ''}
            ${state.gangs.map(g => `<a class="necro-card" href="#/gang/${h(g.id)}">
                <strong>${h(house(g.house_id)?.emblem || '')} ${h(g.name)}</strong>
                <p>${h(house(g.house_id)?.name || '')}, ${g.fighter_count} combattant${g.fighter_count > 1 ? 's' : ''}<br>
                Valeur ${g.rating}, ${g.founded ? `${g.credits} crédits, réputation ${g.reputation}` : 'pas encore fondé'}
                ${g.campaign_name ? `<br>Campagne : ${h(g.campaign_name)}` : ''}</p>
            </a>`).join('')}
        </div>
        ${!draft && !state.gangs.length ? `<p class="necro-empty">${state.user
            ? 'Aucun gang pour le moment. Choisissez une maison et dépensez vos 1 000 crédits de départ.'
            : 'Créez un gang sans compte pour essayer. La connexion sert à le sauvegarder et à rejoindre une campagne.'}</p>` : ''}
    </div>`;
}

function readDraft() {
    try {
        const draft = JSON.parse(localStorage.getItem(DRAFT_KEY));
        return draft && house(draft.house_id) && Array.isArray(draft.fighters) ? draft : null;
    } catch {
        return null;
    }
}

function openHousePicker() {
    openModal('Choisir une maison', `
        ${readDraft() ? '<p class="necro-muted">Le brouillon non sauvegardé de ce navigateur sera remplacé.</p>' : ''}
        <div class="necro-grid">${state.catalog.houses.map(x => `
            <button type="button" class="necro-card" data-act="pick-house" data-id="${h(x.id)}">
                <strong>${h(x.emblem)} ${h(x.name)}</strong><p>${h(x.description)}</p>
                <p>${h(x.source)}</p>
            </button>`).join('')}</div>`, { wide: true });
}

function startGang(houseId) {
    state.gang = {
        id: null, house_id: houseId, name: `Gang ${house(houseId).name.replace(/^(Maison|Gang) /, '')}`,
        founded: false, budget: state.catalog.starting_credits, credits: state.catalog.starting_credits,
        reputation: state.catalog.starting_reputation, notes: '', fighters: [], stash: [], log: [], is_owner: true
    };
    state.evaluation = null;
    localStorage.setItem(DRAFT_KEY, JSON.stringify(state.gang));
    closeModal();
    if (location.hash === '#/gang/brouillon') route();
    else location.hash = '#/gang/brouillon';
}

// --- Fiche de gang ---------------------------------------------------------------

function renderGang() {
    const g = state.gang;
    const ev = state.evaluation;
    const hs = house(g.house_id);
    followArmy(hs.accent);
    const edit = canEdit();
    const active = document.activeElement;
    const focus = active && main.contains(active) && active.dataset.key
        ? { key: active.dataset.key, pos: active.selectionStart ?? null } : null;
    const credits = g.founded ? g.credits : ev?.credits ?? g.credits;

    main.innerHTML = `<div class="necro-wrap">
        <div class="necro-head">
            ${edit ? `<input class="necro-name" data-field="name" data-key="name" aria-label="Nom du gang" maxlength="120" value="${h(g.name)}">` : `<h2>${h(g.name)}</h2>`}
            <div class="necro-row no-print">
                <button type="button" class="btn btn-ghost" data-act="print">🖨️ Imprimer</button>
                ${edit && g.id ? '<button type="button" class="btn btn-danger-outline" data-act="delete-gang">Supprimer</button>' : ''}
                ${edit ? `<button type="button" class="btn btn-primary" data-act="save-gang">${state.dirty ? 'Sauvegarder' : 'Sauvegardé'}</button>` : ''}
                ${edit && !g.founded ? '<button type="button" class="btn btn-gold" data-act="found-gang">Fonder le gang</button>' : ''}
            </div>
        </div>
        <p class="necro-muted">${h(hs.emblem)} ${h(hs.name)}${g.campaign_id ? `, campagne <a href="#/campagne/${h(g.campaign_id)}" style="color:var(--gold-bright)">${h(g.campaign_name)}</a>` : ''}${edit ? '' : `, joué par ${h(g.owner)}`}</p>
        <div class="necro-stats">
            <div><b class="${credits < 0 ? 'necro-over' : ''}">${credits}</b><span>${g.founded ? 'crédits en réserve' : `crédits restants sur ${g.budget}`}</span></div>
            <div><b>${ev?.rating ?? '…'}</b><span>valeur du gang</span></div>
            <div><b>${ev?.fighter_count ?? '…'}</b><span>combattants</span></div>
            <div><b>${g.reputation}</b><span>réputation</span></div>
        </div>
        ${ev?.errors.length ? `<ul class="necro-issues">${ev.errors.map(x => `<li>${h(x)}</li>`).join('')}</ul>` : ''}
        ${edit ? `<div class="necro-actions">
            ${hs.fighters.map(f => `<button type="button" class="btn" data-act="recruit" data-id="${h(f.id)}">+ ${h(f.name)} (${f.cost})</button>`).join('')}
            <button type="button" class="btn" data-act="recruit-custom">+ Combattant libre</button>
            ${g.founded ? '<button type="button" class="btn btn-ghost" data-act="adjust">Crédits et réputation</button>' : ''}
            ${!g.founded && hs.ruleset === 'libre' ? '<button type="button" class="btn btn-ghost" data-act="budget">Budget de départ</button>' : ''}
        </div>` : ''}
        <section class="necro-section"><h3>Combattants</h3>
            ${g.fighters.length ? `<div class="necro-fighters">${g.fighters.map(f => fighterCard(f, ev?.fighters?.[f.uid], edit)).join('')}</div>`
                : '<p class="necro-empty">Recrutez un Chef, puis les Champions, Gangers et Kids qui l\'accompagnent.</p>'}
        </section>
        ${g.founded ? `<section class="necro-section"><h3>Réserve d'équipement</h3>
            ${g.stash.length ? `<ul class="necro-list">${g.stash.map((x, i) => `<li><span>${h(x.name)} (${x.cost})</span>
                ${edit ? `<span><button type="button" class="btn btn-sm" data-act="stash-give" data-i="${i}">Donner</button>
                <button type="button" class="btn btn-sm btn-ghost" data-act="stash-sell" data-i="${i}">Vendre</button></span>` : ''}</li>`).join('')}</ul>`
                : '<p class="necro-muted">Vide. L\'équipement retiré à un combattant arrive ici.</p>'}
        </section>` : ''}
        ${edit ? `<section class="necro-section"><h3>Notes privées</h3>
            <textarea data-field="notes" data-key="notes" aria-label="Notes du gang">${h(g.notes)}</textarea>
        </section>` : ''}
        ${g.log.length ? `<section class="necro-section no-print"><h3>Journal</h3><ul class="necro-list">${g.log.slice(-30).reverse().map(x =>
            `<li><span>${h(x.text)}</span><span class="necro-muted">${h(formatDate(x.at))}</span></li>`).join('')}</ul></section>` : ''}
    </div>`;

    if (focus) {
        const target = main.querySelector(`[data-key="${CSS.escape(focus.key)}"]`);
        target?.focus({ preventScroll: true });
        if (focus.pos !== null && target?.setSelectionRange && target.type !== 'number') target.setSelectionRange(focus.pos, focus.pos);
    }
}

function formatDate(iso) {
    const date = new Date(iso);
    return Number.isNaN(date.getTime()) ? '' : date.toLocaleDateString('fr-FR', { day: 'numeric', month: 'short' });
}

function fighterCard(f, ev, edit) {
    const labels = state.catalog.stat_labels;
    const stats = ev?.stats || f.stats;
    const founded = state.gang.founded;
    const remove = (act, i, label) => edit ? `<button type="button" class="necro-x" data-act="${act}" data-uid="${h(f.uid)}" data-i="${i}" aria-label="${h(label)}">✕</button>` : '';
    const btn = (act, label) => `<button type="button" class="btn btn-sm" data-act="${act}" data-uid="${h(f.uid)}">${label}</button>`;
    return `<article class="necro-card necro-fighter ${onRoster(f) ? '' : 'off'}">
        <header>${edit ? `<input data-uid="${h(f.uid)}" data-field="name" data-key="n-${h(f.uid)}" aria-label="Nom du combattant" maxlength="80" value="${h(f.name)}">` : `<strong style="flex:1">${h(f.name)}</strong>`}
            <b>${ev?.cost ?? '…'} cr.</b></header>
        <p class="necro-meta">${h(category(f.category))}${f.armour ? `, ${h(f.armour)}` : ''}${founded ? `, ${f.xp} XP` : ''}${f.status !== 'active' ? `, <b>${h(STATUS_LABELS[f.status])}</b>` : ''}</p>
        <div class="necro-profile"><table><thead><tr>${STATS.map(s => `<th>${h(labels[s])}</th>`).join('')}</tr></thead>
            <tbody><tr>${STATS.map(s => `<td class="${stats[s] !== f.stats[s] ? 'changed' : ''}">${h(stats[s])}</td>`).join('')}</tr></tbody></table></div>
        <ul class="necro-list">
            ${f.equipment.map((x, i) => `<li><span>${h(x.name)}${x.unwieldy ? ' (encombrant)' : ''}</span><span>${x.cost} ${remove('item-remove', i, `Retirer ${x.name}`)}</span></li>`).join('')}
            ${f.advances.map((x, i) => `<li><span>${h(x.label)}</span><span>+${x.credits} ${remove('advance-remove', i, `Annuler ${x.label}`)}</span></li>`).join('')}
            ${f.injuries.map((x, i) => `<li><span>${h(x.name)}</span><span>${remove('injury-remove', i, `Retirer ${x.name}`)}</span></li>`).join('')}
        </ul>
        ${f.skills ? `<p class="necro-meta">Compétences : ${h(f.skills)}</p>` : ''}
        ${edit ? `<div class="necro-actions">
            ${onRoster(f) ? btn('equip', 'Équiper') : ''}
            ${btn('skills', 'Compétences')}
            ${founded && onRoster(f) ? btn('xp', 'XP') + btn('advance', 'Progression') + btn('injury', 'Blessure') : ''}
            ${founded ? `<select data-uid="${h(f.uid)}" data-field="status" data-key="s-${h(f.uid)}" aria-label="État du combattant">${options(Object.entries(STATUS_LABELS), f.status)}</select>` : ''}
            ${f.type === 'custom' ? btn('edit-custom', 'Profil') : ''}
            ${btn('fighter-remove', 'Retirer')}
        </div>` : ''}
    </article>`;
}

function recruit(data) {
    const f = {
        uid: uid(), type: 'custom', equipment: [], skills: '', advances: [], injuries: [], xp: 0, status: 'active', armour: '', ...data
    };
    if (!pay(f.cost, `Recrutement de ${f.name}`)) return false;
    state.gang.fighters.push(f);
    changed();
    return true;
}

function openCustomFighter(existing = null) {
    const f = existing || { name: '', category: 'ganger', cost: 50, armour: '', stats: {} };
    modalForm(existing ? 'Modifier le profil' : 'Combattant libre', `
        <p class="necro-muted">Pour une autre maison, une Brute ou un Acolyte : saisissez son profil et son coût.</p>
        <label>Nom <input name="name" maxlength="80" required value="${h(f.name)}"></label>
        <div class="necro-cols">
            <label>Rôle <select name="category">${options(state.catalog.categories.map(c => [c.id, c.name]), f.category)}</select></label>
            <label>Coût <input name="cost" type="number" min="0" max="5000" required value="${f.cost}"></label>
            <label>Armure <input name="armour" maxlength="60" value="${h(f.armour)}"></label>
        </div>
        <div class="necro-statgrid">${STATS.map(s => `<label>${h(state.catalog.stat_labels[s])}
            <input name="stat_${s}" maxlength="3" pattern="[0-9]{1,2}\\+?" title="Un nombre, par exemple 3 ou 4+" value="${h(f.stats[s] && f.stats[s] !== '-' ? f.stats[s] : '')}"></label>`).join('')}</div>
    `, existing ? 'Enregistrer' : 'Recruter', (data) => {
        const next = {
            name: data.name.trim(), category: data.category, cost: num(data.cost), armour: data.armour.trim(),
            stats: Object.fromEntries(STATS.map(s => [s, data[`stat_${s}`].trim() || '-']))
        };
        if (!existing) return recruit(next);
        Object.assign(existing, next);
        changed();
    });
}

function openShop(f) {
    const hs = house(state.gang.house_id);
    openModal(`Équiper ${f.name}`, `<div class="necro-shop">
        ${state.catalog.item_categories.map(cat => {
            const items = hs.equipment.filter(x => x.category === cat.id);
            return items.length ? `<h4>${h(cat.name)}</h4>${items.map(x => `<button type="button" class="btn" data-act="buy" data-uid="${h(f.uid)}" data-id="${h(x.id)}">
                <span>${h(x.name)}${x.unwieldy ? ' (encombrant, 2 emplacements)' : ''}</span><span>${x.cost}</span></button>`).join('')}` : '';
        }).join('')}
        <h4>Autre objet (comptoir commercial, autre livre)</h4>
        <form class="necro-form" id="necroCustomItem">
            <label>Nom <input name="name" maxlength="80" required></label>
            <div class="necro-cols">
                <label>Type <select name="category">${options(state.catalog.item_categories.map(c => [c.id, c.name]), 'basic')}</select></label>
                <label>Coût <input name="cost" type="number" min="0" max="5000" value="0" required></label>
            </div>
            <label class="necro-check"><input type="checkbox" name="unwieldy"> Encombrant (2 emplacements d'arme)</label>
            <div><button type="submit" class="btn btn-gold">Ajouter</button></div>
        </form></div>`);
    document.getElementById('necroCustomItem').addEventListener('submit', (event) => {
        event.preventDefault();
        const data = Object.fromEntries(new FormData(event.target));
        buy(f, { id: '', name: data.name.trim(), category: data.category, cost: num(data.cost), unwieldy: !!data.unwieldy });
    });
}

function buy(f, item) {
    if (!pay(item.cost, `${item.name} pour ${f.name}`)) return;
    f.equipment.push({ ...item });
    showToast(`${item.name} ajouté à ${f.name}.`);
    changed();
}

function openAdvance(f) {
    modalForm(`Progression de ${f.name}`, `
        <p class="necro-muted">${f.xp} XP disponibles. Aucune source fiable ne donne les coûts d'XP de 2017 : convenez-en avec votre groupe.</p>
        <label>Amélioration <select name="stat"><option value="">Compétence ou autre</option>${options(STATS.map(s => [s, `${state.catalog.stat_labels[s]} : un cran de mieux`]), '')}</select></label>
        <label>Nom de la compétence (facultatif) <input name="label" maxlength="80"></label>
        <div class="necro-cols">
            <label>Coût en XP <input name="xp" type="number" min="0" max="500" value="0" required></label>
            <label>Hausse de valeur (crédits) <input name="credits" type="number" min="0" max="1000" value="0" required></label>
        </div>`, 'Appliquer', (data) => {
        const xp = num(data.xp);
        if (xp > f.xp) {
            showToast(`Il manque ${xp - f.xp} XP.`, true);
            return false;
        }
        const label = data.label.trim() || (data.stat ? `Progression ${state.catalog.stat_labels[data.stat]}` : 'Progression');
        f.xp -= xp;
        f.advances.push({ label, stat: data.stat, xp, credits: num(data.credits) });
        log(`${f.name} : ${label} (-${xp} XP)`);
        changed();
    });
}

function openInjury(f) {
    const list = state.catalog.injuries;
    const form = modalForm(`Blessure de ${f.name}`, `
        <label>Résultat D66 <select name="id">${options(list.map(x => [x.id, `${x.min === x.max ? x.min : `${x.min}-${x.max}`} ${x.name} : ${x.effect}`]), list[1].id)}</select></label>
        <div class="necro-row"><button type="button" class="btn" id="btnRollD66">🎲 Lancer le D66</button><span id="d66Result" aria-live="polite"></span></div>
    `, 'Appliquer', (data) => {
        const injury = list.find(x => x.id === data.id);
        if (injury.id === 'mort') {
            f.status = 'dead';
        } else if (injury.recovery) {
            f.status = 'recovery';
        }
        if (injury.id !== 'ko') f.injuries.push({ id: injury.id, name: injury.name });
        let extra = '';
        if (injury.id === 'lecon') {
            const gain = 1 + Math.floor(Math.random() * 3);
            f.xp += gain;
            extra = ` (+${gain} XP)`;
        }
        log(`${f.name} : ${injury.name}${extra}`);
        if (extra || injury.id === 'critique') {
            showToast(injury.id === 'critique' ? 'Sans Doc, passez le combattant à « Mort ».' : `${f.name} gagne${extra.slice(2, -1).replace('+', ' ')}.`);
        }
        changed();
    });
    form.querySelector('#btnRollD66').addEventListener('click', () => {
        const die = () => 1 + Math.floor(Math.random() * 6);
        const roll = die() * 10 + die();
        const injury = list.find(x => roll >= x.min && roll <= x.max);
        form.elements.id.value = injury.id;
        form.querySelector('#d66Result').textContent = `${roll} : ${injury.name}`;
    });
}

async function saveGang(found = false) {
    const wasDraft = !state.gang.id;
    clearTimeout(evalTimer);
    evalSeq++;
    main.inert = true;
    let res;
    try {
        res = await api('necro17_save_gang', { body: { ...state.gang, founded: state.gang.founded || found } });
    } finally {
        main.inert = false;
    }
    state.gang = res.gang;
    state.evaluation = res.evaluation;
    state.dirty = false;
    if (wasDraft) {
        localStorage.removeItem(DRAFT_KEY);
        currentHash = `#/gang/${res.gang.id}`;
        history.replaceState(null, '', currentHash);
    }
    renderGang();
    showToast(found ? 'Gang fondé. Il peut rejoindre une campagne.' : 'Gang sauvegardé.');
    await refreshLists();
}

// --- Campagnes ---------------------------------------------------------------------

function renderCampaigns() {
    followArmy('');
    main.innerHTML = `<div class="necro-wrap">
        <div class="necro-head"><h2>Campagnes</h2><div class="necro-row">
            <button type="button" class="btn" data-act="join-campaign">Rejoindre avec un code</button>
            <button type="button" class="btn btn-gold" data-act="new-campaign">Créer une campagne</button></div></div>
        ${state.campaigns.length ? `<div class="necro-grid">${state.campaigns.map(c => `<a class="necro-card" href="#/campagne/${h(c.id)}">
            <strong>${h(c.name)}</strong><p>${c.status === 'finished' ? 'Terminée' : `Cycle ${c.cycle}`}, ${c.gang_count} gang${c.gang_count > 1 ? 's' : ''}, ${c.battle_count} bataille${c.battle_count > 1 ? 's' : ''}<br>
            ${c.is_arbitrator ? 'Vous êtes l\'arbitre' : `Arbitre : ${h(c.arbitrator)}`}</p></a>`).join('')}</div>`
            : '<p class="necro-empty">Créez une campagne pour en être l\'arbitre, puis partagez son code d\'invitation. Chaque joueur la rejoint avec un gang fondé.</p>'}
    </div>`;
}

function renderCampaign() {
    followArmy('');
    const c = state.campaign;
    const arb = c.is_arbitrator;
    const gangName = (id) => c.gangs.find(g => g.id === id)?.name || 'Personne';
    main.innerHTML = `<div class="necro-wrap">
        <div class="necro-head"><h2>${h(c.name)}</h2>
            <div class="necro-row">${arb ? `<button type="button" class="btn btn-ghost" data-act="edit-campaign">Modifier</button>` : ''}
                ${arb && c.status !== 'finished' ? `<button type="button" class="btn" data-act="next-cycle">Passer au cycle ${c.cycle + 1}</button>
                <button type="button" class="btn btn-gold" data-act="battle" ${c.gangs.length < 2 ? 'disabled title="Il faut au moins deux gangs"' : ''}>Enregistrer une bataille</button>` : ''}</div></div>
        <p class="necro-muted">${c.status === 'finished' ? 'Campagne terminée' : `Cycle ${c.cycle}`}, ${arb ? 'vous êtes l\'arbitre' : `arbitre : ${h(c.arbitrator)}`}</p>
        ${arb && c.status !== 'finished' ? `<p>Code d'invitation : <span class="necro-code">${h(c.join_code)}</span>
            <button type="button" class="btn btn-sm" data-act="add-own-gang">Ajouter un de mes gangs</button></p>` : ''}
        <section class="necro-section"><h3>Classement</h3>
            ${c.gangs.length ? `<div class="necro-table"><table><thead><tr><th>Gang</th><th>Joueur</th><th class="num">Réputation</th><th class="num">V / N / D</th><th class="num">Valeur</th><th class="num">Crédits</th><th></th></tr></thead><tbody>
            ${c.gangs.map(g => `<tr><td><a href="#/gang/${h(g.id)}" style="color:var(--gold-bright)">${h(g.name)}</a></td><td>${h(g.owner)}</td>
                <td class="num">${g.reputation}</td><td class="num">${g.wins} / ${g.draws} / ${g.losses}</td><td class="num">${g.rating}</td><td class="num">${g.credits}</td>
                <td class="num">${arb || g.is_owner ? `<button type="button" class="necro-x" data-act="leave" data-id="${h(g.id)}" aria-label="Retirer ${h(g.name)} de la campagne">✕</button>` : ''}</td></tr>`).join('')}
            </tbody></table></div>` : '<p class="necro-muted">Aucun gang pour le moment. Partagez le code d\'invitation.</p>'}
        </section>
        <section class="necro-section"><h3>Territoires</h3>
            ${c.territories.length ? `<div class="necro-table"><table><thead><tr><th>Territoire</th><th>Revenu</th><th>Contrôlé par</th><th></th></tr></thead><tbody>
            ${c.territories.map((t, i) => `<tr><td>${h(t.name)}</td><td>${h(t.income || 'Aucun')}</td>
                <td>${arb ? `<select data-territory="${i}" aria-label="Contrôle de ${h(t.name)}">${options([['', 'Personne'], ...c.gangs.map(g => [g.id, g.name])], t.holder)}</select>` : h(gangName(t.holder))}</td>
                <td class="num">${arb ? `<button type="button" class="necro-x" data-act="territory-remove" data-i="${i}" aria-label="Supprimer ${h(t.name)}">✕</button>` : ''}</td></tr>`).join('')}
            </tbody></table></div>` : '<p class="necro-muted">Aucun territoire.</p>'}
            ${arb ? '<div class="necro-actions"><button type="button" class="btn" data-act="territory-add">+ Territoire</button></div>' : ''}
        </section>
        <section class="necro-section"><h3>Batailles</h3>
            ${c.battles.length ? `<ul class="necro-list">${c.battles.map(b => `<li><span><b>${h(b.scenario)}</b>, cycle ${b.cycle} : ${h(b.a.name)} contre ${h(b.b.name)}.
                ${h(RESULT_LABELS[b.result])}${b.result === 'draw' ? '' : ` ${h(b[b.result].name)}`}${b.territory ? `, qui prend ${h(b.territory.name)}` : ''}.
                ${b.notes ? `<br><span class="necro-muted">${h(b.notes)}</span>` : ''}</span>
                ${arb ? `<button type="button" class="necro-x" data-act="battle-delete" data-id="${h(b.id)}" aria-label="Annuler cette bataille">✕</button>` : ''}</li>`).join('')}</ul>`
                : '<p class="necro-muted">Aucune bataille enregistrée.</p>'}
        </section>
        ${c.notes ? `<section class="necro-section"><h3>Notes de l'arbitre</h3><p style="white-space:pre-wrap">${h(c.notes)}</p></section>` : ''}
    </div>`;
}

async function updateCampaign(patch) {
    const c = state.campaign;
    const res = await api('necro17_update_campaign', { body: { id: c.id, territories: c.territories, ...patch } });
    state.campaign = res.campaign;
    renderCampaign();
}

function openJoin(code = '') {
    const free = state.gangs.filter(g => g.founded && !g.campaign_id);
    if (!free.length) {
        showToast('Il vous faut un gang fondé qui ne participe à aucune campagne.', true);
        return;
    }
    modalForm('Rejoindre une campagne', `
        ${code ? `<input type="hidden" name="code" value="${h(code)}">` : '<label>Code d\'invitation <input name="code" maxlength="16" required autocomplete="off"></label>'}
        <label>Gang <select name="gang_id">${options(free.map(g => [g.id, g.name]), free[0].id)}</select></label>
        <p class="necro-muted">L'arbitre pourra modifier les crédits et la réputation de ce gang en enregistrant les batailles. Les autres joueurs verront sa fiche.</p>
    `, 'Rejoindre', async (data) => {
        const res = await api('necro17_join_campaign', { body: { ...data, code: data.code.trim() } });
        await refreshLists();
        openCampaign(res.campaign);
    });
}

function openCampaign(campaign) {
    state.campaign = campaign;
    const target = `#/campagne/${campaign.id}`;
    if (location.hash === target) renderCampaign();
    else location.hash = target;
}

function openBattle() {
    const c = state.campaign;
    const gangs = c.gangs.map(g => [g.id, g.name]);
    const side = (key, title, selected) => `<div class="necro-cols">
        <label>${title} <select name="${key}_gang">${options(gangs, selected)}</select></label>
        <label>Crédits gagnés <input name="${key}_credits" type="number" min="0" max="10000" value="0" required></label>
        <label>Réputation (+ ou -) <input name="${key}_reputation" type="number" min="-100" max="100" value="0" required></label></div>`;
    modalForm('Enregistrer une bataille', `
        <label>Scénario <input name="scenario" maxlength="120" required></label>
        ${side('a', 'Premier gang', gangs[0][0])}${side('b', 'Second gang', gangs[1][0])}
        <div class="necro-cols">
            <label>Résultat <select name="result">${options([['a', 'Le premier gang gagne'], ['b', 'Le second gang gagne'], ['draw', 'Égalité']], 'a')}</select></label>
            <label>Territoire pris par le vainqueur <select name="territory_id">${options([['', 'Aucun'], ...c.territories.map(t => [t.id, t.name])], '')}</select></label>
        </div>
        <label>Notes <textarea name="notes" maxlength="2000"></textarea></label>
        <p class="necro-muted">Les gains sont versés tout de suite aux deux gangs. Chaque joueur note ensuite l'XP et les blessures sur sa fiche.</p>
    `, 'Enregistrer', async (d) => {
        const pick = (key) => ({ gang_id: d[`${key}_gang`], credits: d[`${key}_credits`], reputation: d[`${key}_reputation`] });
        const res = await api('necro17_record_battle', { body: {
            campaign_id: c.id, scenario: d.scenario, result: d.result, territory_id: d.territory_id, notes: d.notes, a: pick('a'), b: pick('b')
        } });
        state.campaign = res.campaign;
        renderCampaign();
        showToast('Bataille enregistrée.');
    }, { wide: true });
}

// --- Actions -------------------------------------------------------------------------

const actions = {
    'new-gang': openHousePicker,
    'pick-house': (el) => startGang(el.dataset.id),
    'print': () => window.print(),
    'save-gang': () => requireLogin('Connectez-vous pour sauvegarder ce gang sur votre compte.', () => saveGang()),
    'found-gang': () => requireLogin('Connectez-vous pour fonder ce gang.', () => modalForm('Fonder le gang', `
        <p>Les crédits restants passent en réserve. Ensuite, chaque achat est payé avec cette réserve et la maison ne change plus.</p>`,
        'Fonder le gang', () => saveGang(true))),
    'delete-gang': () => confirmModal('Supprimer ce gang', `« ${state.gang.name} » sera supprimé définitivement.`, 'Supprimer', async () => {
        await api('necro17_delete_gang', { body: { id: state.gang.id } });
        state.dirty = false;
        await refreshLists();
        location.hash = '#/gangs';
    }),
    'recruit': (el) => {
        const type = house(state.gang.house_id).fighters.find(f => f.id === el.dataset.id);
        const count = state.gang.fighters.filter(f => f.type === type.id).length;
        recruit({ type: type.id, category: type.category, name: count ? `${type.name} ${count + 1}` : type.name, cost: type.cost, stats: { ...type.stats }, armour: type.armour });
    },
    'recruit-custom': () => openCustomFighter(),
    'edit-custom': (el) => openCustomFighter(fighter(el.dataset.uid)),
    'budget': () => modalForm('Budget de départ', `<label>Crédits <input name="budget" type="number" min="0" max="100000" required value="${state.gang.budget}"></label>`, 'Enregistrer', (d) => {
        state.gang.budget = num(d.budget);
        changed();
    }),
    'adjust': () => modalForm('Crédits et réputation', `
        <div class="necro-cols"><label>Crédits (+ ou -) <input name="credits" type="number" min="-100000" max="100000" value="0" required></label>
        <label>Réputation (+ ou -) <input name="reputation" type="number" min="-1000" max="1000" value="0" required></label></div>
        <label>Raison <input name="reason" maxlength="120" required></label>`, 'Appliquer', (d) => {
        const g = state.gang;
        const dc = parseInt(d.credits, 10) || 0;
        const dr = parseInt(d.reputation, 10) || 0;
        if (g.credits + dc < 0) {
            showToast('La réserve ne peut pas devenir négative.', true);
            return false;
        }
        g.credits += dc;
        g.reputation = Math.max(0, g.reputation + dr);
        log(`${d.reason.trim()} (${dc >= 0 ? '+' : ''}${dc} crédits, ${dr >= 0 ? '+' : ''}${dr} réputation)`);
        changed();
    }),
    'equip': (el) => openShop(fighter(el.dataset.uid)),
    'buy': (el) => buy(fighter(el.dataset.uid), house(state.gang.house_id).equipment.find(x => x.id === el.dataset.id)),
    'item-remove': (el) => {
        const f = fighter(el.dataset.uid);
        const [item] = f.equipment.splice(Number(el.dataset.i), 1);
        if (state.gang.founded) {
            state.gang.stash.push(item);
            showToast(`${item.name} rejoint la réserve.`);
        }
        changed();
    },
    'stash-give': (el) => {
        const i = Number(el.dataset.i);
        const item = state.gang.stash[i];
        const targets = state.gang.fighters.filter(onRoster);
        if (!targets.length) return showToast('Aucun combattant disponible.', true);
        modalForm(`Donner ${item.name}`, `<label>Combattant <select name="uid">${options(targets.map(f => [f.uid, f.name]), targets[0].uid)}</select></label>`, 'Donner', (d) => {
            state.gang.stash.splice(i, 1);
            fighter(d.uid).equipment.push(item);
            changed();
        });
    },
    'stash-sell': (el) => {
        const i = Number(el.dataset.i);
        const item = state.gang.stash[i];
        modalForm(`Vendre ${item.name}`, `<label>Prix obtenu <input name="price" type="number" min="0" max="5000" required value="${Math.floor(item.cost / 2)}"></label>`, 'Vendre', (d) => {
            state.gang.stash.splice(i, 1);
            state.gang.credits += num(d.price);
            log(`Vente de ${item.name} : +${num(d.price)} crédits`);
            changed();
        });
    },
    'skills': (el) => {
        const f = fighter(el.dataset.uid);
        modalForm(`Compétences de ${f.name}`, `<label>Compétences et règles spéciales <textarea name="skills" maxlength="400">${h(f.skills)}</textarea></label>`, 'Enregistrer', (d) => {
            f.skills = d.skills.trim();
            changed();
        });
    },
    'xp': (el) => {
        const f = fighter(el.dataset.uid);
        modalForm(`Expérience de ${f.name}`, `<label>XP à ajouter (ou retirer) <input name="xp" type="number" min="-1000" max="1000" required value="1"></label>`, 'Appliquer', (d) => {
            const delta = parseInt(d.xp, 10) || 0;
            f.xp = Math.max(0, f.xp + delta);
            log(`${f.name} : ${delta >= 0 ? '+' : ''}${delta} XP`);
            changed();
        });
    },
    'advance': (el) => openAdvance(fighter(el.dataset.uid)),
    'advance-remove': (el) => {
        const f = fighter(el.dataset.uid);
        const [advance] = f.advances.splice(Number(el.dataset.i), 1);
        f.xp += advance.xp;
        changed();
    },
    'injury': (el) => openInjury(fighter(el.dataset.uid)),
    'injury-remove': (el) => {
        fighter(el.dataset.uid).injuries.splice(Number(el.dataset.i), 1);
        changed();
    },
    'fighter-remove': (el) => {
        const f = fighter(el.dataset.uid);
        const drop = () => {
            state.gang.fighters = state.gang.fighters.filter(x => x !== f);
            changed();
        };
        if (!state.gang.founded) return drop();
        confirmModal(`Retirer ${f.name}`, 'Le combattant et son équipement disparaissent sans remboursement. Pour garder sa trace, changez plutôt son état en « Mort » ou « Parti du gang ».', 'Retirer', () => {
            log(`${f.name} retiré de la fiche`);
            drop();
        });
    },
    'new-campaign': () => requireLogin('Connectez-vous pour créer une campagne.', () => modalForm('Créer une campagne', '<label>Nom <input name="name" maxlength="120" required></label>', 'Créer', async (d) => {
        const res = await api('necro17_create_campaign', { body: d });
        await refreshLists();
        openCampaign(res.campaign);
    })),
    'join-campaign': () => requireLogin('Connectez-vous pour rejoindre une campagne.', () => openJoin()),
    'add-own-gang': () => openJoin(state.campaign.join_code),
    'leave': (el) => {
        const gang = state.campaign.gangs.find(g => g.id === el.dataset.id);
        confirmModal('Retirer de la campagne', `« ${gang.name} » quitte la campagne et libère ses territoires. Le gang n'est pas supprimé.`, 'Retirer', async () => {
            await api('necro17_leave_campaign', { body: { gang_id: gang.id } });
            await refreshLists();
            if (state.campaigns.some(c => c.id === state.campaign.id)) await route();
            else location.hash = '#/campagnes';
        });
    },
    'next-cycle': () => updateCampaign({ cycle: state.campaign.cycle + 1 }),
    'edit-campaign': () => {
        const c = state.campaign;
        const form = modalForm('Modifier la campagne', `
            <label>Nom <input name="name" maxlength="120" required value="${h(c.name)}"></label>
            <div class="necro-cols"><label>Cycle <input name="cycle" type="number" min="1" max="999" required value="${c.cycle}"></label>
            <label>État <select name="status">${options([['active', 'En cours'], ['finished', 'Terminée']], c.status)}</select></label></div>
            <label>Notes visibles par les joueurs <textarea name="notes" maxlength="10000">${h(c.notes)}</textarea></label>
        `, 'Enregistrer', (d) => updateCampaign(d));
        const del = document.createElement('button');
        del.type = 'button';
        del.className = 'btn btn-danger-outline';
        del.textContent = 'Supprimer la campagne';
        del.addEventListener('click', () => confirmModal('Supprimer la campagne', 'Les batailles et territoires seront supprimés. Les gangs sont conservés.', 'Supprimer', async () => {
            await api('necro17_delete_campaign', { body: { id: c.id } });
            await refreshLists();
            location.hash = '#/campagnes';
        }));
        form.querySelector('.necro-row:last-child').append(del);
    },
    'territory-add': () => {
        const presets = state.catalog.territories;
        const form = modalForm('Ajouter un territoire', `
            <label>Modèle <select id="territoryPreset"><option value="">Territoire libre</option>${options(presets.map((t, i) => [String(i), t.income ? `${t.name} (${t.income})` : t.name]), '')}</select></label>
            <div class="necro-cols"><label>Nom <input name="name" maxlength="80" required></label><label>Revenu <input name="income" maxlength="40" placeholder="D6x10"></label></div>
        `, 'Ajouter', (d) => updateCampaign({ territories: [...state.campaign.territories, { name: d.name, income: d.income, holder: '' }] }));
        form.querySelector('#territoryPreset').addEventListener('change', (event) => {
            const preset = presets[event.target.value];
            form.elements.name.value = preset?.name || '';
            form.elements.income.value = preset?.income || '';
        });
    },
    'territory-remove': (el) => updateCampaign({ territories: state.campaign.territories.filter((_, i) => i !== Number(el.dataset.i)) }),
    'battle': openBattle,
    'battle-delete': (el) => confirmModal('Annuler la bataille', 'Les crédits, la réputation et le territoire gagnés seront repris.', 'Annuler la bataille', async () => {
        const res = await api('necro17_delete_battle', { body: { id: el.dataset.id } });
        state.campaign = res.campaign;
        renderCampaign();
    })
};

document.addEventListener('click', (event) => {
    const el = event.target.closest('[data-act]');
    if (el && !el.disabled) guard(async () => actions[el.dataset.act](el))();
});

main.addEventListener('input', (event) => {
    const { field, uid: id } = event.target.dataset;
    if (!field || field === 'status') return;
    (id ? fighter(id) : state.gang)[field] = event.target.value;
    changed({ rerender: false });
});

main.addEventListener('change', guard(async (event) => {
    const { field, uid: id, territory } = event.target.dataset;
    if (field === 'status') {
        const f = fighter(id);
        f.status = event.target.value;
        log(`${f.name} : ${STATUS_LABELS[f.status]}`);
        changed();
    } else if (territory !== undefined) {
        const holder = event.target.value;
        await updateCampaign({ territories: state.campaign.territories.map((t, i) => i === Number(territory) ? { ...t, holder } : t) });
    }
}));

document.getElementById('btnCloseModal').addEventListener('click', closeModal);
document.getElementById('modalBackdrop').addEventListener('mousedown', (event) => {
    if (event.target.id === 'modalBackdrop') closeModal();
});
document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape') closeModal();
});
document.getElementById('btnNecroAccount').addEventListener('click', guard(async () => {
    if (!state.user) return requireLogin('', route);
    if (state.dirty && state.gang?.id) return showToast('Sauvegardez le gang avant de vous déconnecter.', true);
    await api('auth_logout', { body: {} });
    await forgetPlayer();
    await refreshLists();
    if (location.hash === '#/gangs') renderGangs();
    else location.hash = '#/gangs';
}));
window.addEventListener('beforeunload', (event) => {
    if (state.dirty && state.gang?.id) event.preventDefault();
});

// --- Navigation -----------------------------------------------------------------------

async function route() {
    const hash = location.hash || '#/gangs';
    // Un gang déjà sauvegardé n'a pas de brouillon local : on retient avant de perdre ses changements.
    if (state.dirty && state.gang?.id && hash !== currentHash) {
        history.replaceState(null, '', currentHash);
        modalForm('Changements non sauvegardés', `<p>« ${h(state.gang.name)} » a été modifié.</p>`, 'Sauvegarder et continuer', async () => {
            await saveGang();
            location.hash = hash;
        });
        const leave = document.createElement('button');
        leave.type = 'button';
        leave.className = 'btn btn-danger-outline';
        leave.textContent = 'Abandonner les changements';
        leave.addEventListener('click', () => { state.dirty = false; closeModal(); location.hash = hash; });
        document.querySelector('#necroForm .necro-row').append(leave);
        return;
    }
    currentHash = hash;
    clearTimeout(evalTimer);
    evalSeq++;
    const [, view, id] = hash.split('/');
    document.querySelectorAll('[data-nav]').forEach(a => a.classList.toggle('btn-gold', a.dataset.nav === (view.startsWith('campagne') ? 'campagnes' : 'gangs')));
    main.scrollTop = 0;

    if (view === 'gang' && id === 'brouillon' && readDraft()) {
        state.gang = readDraft();
        state.evaluation = null;
        state.dirty = true;
        renderGang();
        // Sans réseau, le brouillon s'affiche quand même, sans ses totaux
        await evaluate().catch(err => { if (!err.offline) throw err; });
    } else if (view === 'gang' && id && id !== 'brouillon') {
        const res = await readKept('gang', id);
        state.gang = res.gang;
        state.evaluation = res.evaluation;
        state.dirty = false;
        renderGang();
    } else if (view === 'campagne' && id) {
        const res = await readKept('campaign', id);
        state.campaign = res.campaign;
        renderCampaign();
    } else if (view === 'campagnes') {
        await refreshLists();
        renderCampaigns();
    } else {
        await refreshLists();
        renderGangs();
    }
}

const safeRoute = async () => {
    try {
        await route();
    } catch (err) {
        main.innerHTML = `<div class="necro-wrap"><p class="necro-empty">${h(err.message)}</p><a class="btn" href="#/gangs">Retour à mes gangs</a></div>`;
    }
};
window.addEventListener('hashchange', safeRoute);

/** Garde les gangs du compte pour les consulter sans réseau. */
async function keepGangsOffline() {
    if (!state.user || isOffline() || navigator.connection?.saveData) return;
    for (const g of state.gangs.slice(0, MAX_KEPT_GANGS)) {
        await readKept('gang', g.id);
    }
}

window.addEventListener('war-creator:reseau', guard(async () => {
    // Page ouverte sans réseau ni copie : rien n'est chargé, on repart du début
    if (!state.catalog) location.reload();
    else if (!state.csrf) await refreshLists();
}));

guard(async () => {
    try {
        await refreshLists();
    } catch (err) {
        main.innerHTML = `<div class="necro-wrap"><p class="necro-empty">${h(err.message)}</p></div>`;
        return;
    }
    await safeRoute();
    await keepGangsOffline().catch(() => {});
})();
