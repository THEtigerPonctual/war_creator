import { closeModal, openModal, showToast } from './modals.js?v=9.8';
import { openAccountModal, openAuthModal } from './auth_ui.js?v=9.8';
import { openAppSettings } from './app_settings.js?v=9.8';
import { bindDropdowns, showAccount } from './menus.js?v=9.8';
import { escapeHtml as esc } from './unit_editor.js?v=9.8';
import { createLeague, homeSection, leaguePage } from './necromunda_league.js?v=9.8';
import { PENDING_LOG_KEY, isOffline, keepCatalog, kept, keptBoot, keptKeys, forget, forgetPlayer, recall, remember, request } from './offline.js?v=9.8';
import { followArmy } from './theme.js?v=9.8';
import * as views from './necromunda_views.js?v=9.8';
import * as forms from './necromunda_forms.js?v=9.8';

// Une page par édition, avec le même code : chacune garde ses brouillons et ses copies à part.
const EDITION = document.body.dataset.edition;
const LATEST = EDITION === '2026';
const PAGE = LATEST ? 'necromunda.php' : `necromunda${EDITION}.php`;
const EDITION_PARAM = LATEST ? '' : `&edition=${EDITION}`;
const DRAFT_KEY = LATEST ? 'war_creator_necro_draft_v1' : `war_creator_necro_draft_${EDITION}_v1`;
/** Brouillon de 2017 d'avant la page commune ; le serveur sait le convertir. */
const OLD_2017_DRAFT = 'war_creator_necro2017_draft_v1';
const AUTOSAVE_DELAY = 1200;
const MAX_KEPT_GANGS = 20;
const COPIES = LATEST ? 'gang:' : `gang${EDITION}:`;
const DRAFT_COPY = `brouillon:${LATEST ? 'gang' : `gang${EDITION}`}`;
const gangCopy = id => COPIES + id;
const catalogQuery = id => `action=necro_catalog&id=${encodeURIComponent(id)}${EDITION_PARAM}`;

const state = {
    user: null, csrf: null, allowRegistration: true,
    index: null, rules: null, gangs: [], campaigns: [],
    league: null, campaign: null, // page de campagne ouverte ; campagne du gang ouvert
    gang: null, ev: null, items: {}, catalog: null,
    owner: true, author: '', revision: 0, sync: 'dirty',
    tab: 'fighters', form: null, shopQuery: '', draft: null
};
let queue = Promise.resolve();
let saveTimer = null;

// ------------------------------------------------------------------ Serveur

async function call(action, body = null, query = '', signal = undefined) {
    // Page ouverte sans réseau : la session se retrouve au premier envoi
    if (body !== null && !state.csrf) await refreshSession();
    const res = await request(`api.php?action=${action}${query}${action.startsWith('necro_') ? EDITION_PARAM : ''}`, {
        credentials: 'same-origin',
        signal,
        ...(body === null ? {} : {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', ...(state.csrf ? { 'X-CSRF-Token': state.csrf } : {}) },
            body: JSON.stringify(body)
        })
    });
    let data;
    try {
        data = await res.json();
    } catch {
        throw new Error('Le serveur a renvoyé une réponse illisible.');
    }
    if (!res.ok || data.ok === false) {
        throw Object.assign(new Error(data.error || 'Erreur serveur.'), { status: res.status });
    }
    return data;
}

/** Une seule écriture à la fois : chaque action part de l'état laissé par la précédente. */
function enqueue(task) {
    const run = queue.then(task);
    queue = run.catch(() => {});
    return run;
}

function receive(data) {
    state.gang = data.gang;
    state.ev = data.evaluation;
    state.items = data.items;
}

/** @returns {Promise<object|null>} réponse du serveur, ou null si l'action est refusée */
function op(name, params = {}, { quiet = false } = {}) {
    return enqueue(async () => {
        try {
            const data = await call('necro_op', { gang: state.gang, op: name, params });
            receive(data);
            touched();
            if (!quiet) showToast(data.message);
            return data;
        } catch (err) {
            showToast(err.message, true);
            return null;
        } finally {
            render();
        }
    });
}

// ------------------------------------------------------------------ Sauvegarde

function touched() {
    if (state.sync !== 'conflict') state.sync = 'dirty';
    storeDraft();
    clearTimeout(saveTimer);
    if (state.user && state.gang.id && state.sync !== 'conflict') {
        saveTimer = setTimeout(() => save(true), AUTOSAVE_DELAY);
    }
}

function storeDraft() {
    remember(DRAFT_COPY, { gang: state.gang, evaluation: state.ev, items: state.items });
    try {
        localStorage.setItem(DRAFT_KEY, JSON.stringify({ gang: state.gang, revision: state.revision }));
    } catch {
        // Stockage local plein ou bloqué : le gang peut toujours être sauvegardé sur le compte.
    }
}

function clearDraft() {
    localStorage.removeItem(DRAFT_KEY);
    if (EDITION === '2017') localStorage.removeItem(OLD_2017_DRAFT);
    forget(DRAFT_COPY);
    state.draft = null;
}

function readDraft() {
    try {
        const old = EDITION === '2017' ? JSON.parse(localStorage.getItem(OLD_2017_DRAFT) || 'null') : null;
        const draft = JSON.parse(localStorage.getItem(DRAFT_KEY) || 'null')
            || (old?.house_id ? { gang: { ...old, gang_id: old.house_id }, revision: 0 } : null);
        return draft?.gang?.gang_id ? draft : null;
    } catch {
        return null;
    }
}

function save(silent = false) {
    clearTimeout(saveTimer);
    return enqueue(async () => {
        if (!state.gang || !state.owner) return;
        if (!state.user) {
            login('Connectez-vous pour sauvegarder ce gang et le retrouver sur tous vos appareils.', () => save());
            return;
        }
        state.sync = 'saving';
        renderTopbar();
        try {
            const data = await call('necro_save', { gang: state.gang, revision: state.revision });
            receive(data);
            state.revision = data.revision;
            state.gangs = data.gangs;
            state.sync = 'saved';
            clearDraft();
            remember(gangCopy(state.gang.id), { ...data, gangs: undefined, is_owner: true, author: '', campaign: state.campaign });
            remember(`date-gang:${state.gang.id}`, state.gangs.find(g => g.id === state.gang.id)?.updated_at);
            setUrl(state.gang.id);
            if (!silent) showToast('Gang sauvegardé.');
        } catch (err) {
            state.sync = err.status === 409 ? 'conflict' : 'dirty';
            showToast(err.message, true);
            if (err.status === 409) conflictDialog();
        }
        if (silent) renderTopbar(); else render();
    });
}

function conflictDialog() {
    openModal('Gang modifié ailleurs', `<p>Ce gang a été sauvegardé depuis un autre onglet ou un autre appareil. Rechargez la version du compte, ou gardez la vôtre comme un nouveau gang.</p>
        <div class="toolbar">${views.button('reload-gang', 'Recharger la version du compte', { cls: 'btn-gold' })}${views.button('copy-gang', 'Garder la mienne en copie')}</div>`);
}

const setPageUrl = params => history.replaceState(null, '', `${PAGE}${Object.keys(params).length ? `?${new URLSearchParams(params)}` : ''}`);
const setUrl = id => setPageUrl(id ? { id } : {});

function login(reason = '', after = null) {
    const done = async message => {
        await refreshSession();
        closeModal();
        showToast(message);
        render();
        if (after) after();
    };
    openAuthModal({
        allowRegistration: state.allowRegistration,
        reasonMessage: reason,
        onLogin: async credentials => {
            const res = await call('auth_login', credentials);
            state.csrf = res.csrf_token || state.csrf;
            await done(`Bienvenue, ${res.user.username} !`);
        },
        onRegister: async credentials => {
            const res = await call('auth_register', credentials);
            state.csrf = res.csrf_token || state.csrf;
            await done(`Compte créé. Bienvenue, ${res.user.username} !`);
        },
        onForgot: data => call('auth_forgot_password', data)
    });
}

/** Plus de joueur : ses gangs et leurs copies quittent la page et l'appareil. */
async function signedOut(message) {
    Object.assign(state, { gang: null, league: null, form: null, campaign: null, draft: readDraft() });
    localStorage.removeItem(PENDING_LOG_KEY);
    await forgetPlayer();
    await refreshSession();
    setUrl('');
    closeModal();
    render();
    showToast(message);
}

async function logout() {
    await leaveGang();
    await call('auth_logout', {});
    await signedOut('Vous êtes déconnecté.');
}

function accountSettings() {
    openAccountModal(state.user, {
        saved: ['Gangs en ligne', state.gangs.length],
        onUpdateProfile: async profile => {
            state.user = (await call('auth_update_profile', profile)).user;
            renderTopbar();
        },
        onChangePassword: passwords => call('auth_change_password', passwords),
        onDeleteAccount: async password => {
            await call('auth_delete_account', password);
            clearDraft();
            await signedOut('Votre compte et son contenu ont été supprimés.');
        },
        onLogout: logout
    });
}

async function refreshSession() {
    const data = await keptBoot(LATEST ? 'necro' : `necro${EDITION}`, signal => call('necro_bootstrap', null, '', signal));
    Object.assign(state, {
        user: data.user, csrf: data.csrf_token, allowRegistration: data.allow_registration,
        index: data.index, rules: data.rules, gangs: data.gangs, campaigns: data.campaigns
    });
}

// ------------------------------------------------------------------ Ouverture d'un gang

async function show(data, { revision = 0, owner = true, author = '', sync = 'saved', campaign = null } = {}) {
    const { catalog } = await call('necro_catalog', null, `&id=${encodeURIComponent(data.gang.gang_id)}`);
    keepCatalog(catalogQuery(data.gang.gang_id)).catch(() => {});
    receive(data);
    Object.assign(state, { catalog, revision, owner, author, sync, campaign, league: null, tab: 'fighters', form: null });
    render();
    window.scrollTo(0, 0);
}

const loadGang = id => kept(gangCopy(id), () => call('necro_load', null, `&id=${encodeURIComponent(id)}`));

/** Copies hors réseau des gangs du compte, sans retarder la page. */
async function keepGangsOffline() {
    if (!state.user || isOffline() || navigator.connection?.saveData) return;
    try {
        const ids = state.gangs.map(g => gangCopy(g.id));
        for (const key of await keptKeys(COPIES)) {
            if (!ids.includes(key)) await forget(key);
        }
        for (const g of state.gangs.slice(0, MAX_KEPT_GANGS)) {
            if ((await recall(`date-gang:${g.id}`)) === g.updated_at && await recall(gangCopy(g.id))) continue;
            const { gang } = await loadGang(g.id);
            await keepCatalog(catalogQuery(gang.gang_id));
            await remember(`date-gang:${g.id}`, g.updated_at);
        }
    } catch { /* réseau coupé : la suite se fera à la prochaine visite */ }
}

/** Sans réseau, le dernier état connu d'un brouillon remplace le calcul du serveur. */
async function evaluateDraft(gang) {
    try {
        return await call('necro_evaluate', { gang });
    } catch (err) {
        const copy = err.offline ? await recall(DRAFT_COPY) : null;
        if (!copy || copy.gang.gang_id !== gang.gang_id || copy.gang.id !== gang.id) throw err;
        return copy;
    }
}

async function openGang(id) {
    const data = await loadGang(id);
    const draft = readDraft();
    if (data.is_owner && draft?.gang.id === id && draft.revision === data.revision) {
        await resume(draft, data.campaign);
    } else {
        // Le gang d'un autre participant garde le chemin de retour vers la campagne d'où il est ouvert.
        const campaign = data.campaign || (state.league && !data.is_owner ? { id: state.league.id, name: state.league.name, opponents: [], planned: [] } : null);
        await show(data, { revision: data.revision, owner: data.is_owner, author: data.author, campaign });
    }
    setUrl(id);
}

async function resume(draft, campaign = null) {
    await show(await evaluateDraft(draft.gang), { revision: draft.revision, sync: 'dirty', campaign });
    state.draft = null;
    touched();
    renderTopbar();
}

// ------------------------------------------------------------------ Affichage

const app = document.getElementById('necroApp');

function renderTopbar() {
    const show = (id, visible) => document.getElementById(id).classList.toggle('hidden', !visible);
    showAccount(state.user);
    document.getElementById('gangCount').textContent = state.user ? `(${state.gangs.length})` : '';
    show('btnPrintGang', !!state.gang);
    show('btnSaveGang', state.gang && state.owner);
    show('btnCopyGang', state.gang && !state.owner);
    const sync = document.getElementById('gangSync');
    sync.textContent = !state.gang ? '' : state.owner ? views.SYNC[state.sync] : 'Lecture seule';
    sync.className = `sync sync-${state.gang ? state.sync : ''}`;
}

function render() {
    renderTopbar();
    followArmy(state.gang ? views.gangMeta(state, state.gang.gang_id).accent : '');
    if (state.league) {
        app.innerHTML = leaguePage(state);
        document.title = `${state.league.name} — Necromunda`;
        return;
    }
    if (!state.gang) {
        app.innerHTML = views.home(state, homeSection(state));
        document.title = 'Necromunda — War Creator';
        return;
    }
    document.title = `${state.gang.name} — Necromunda`;
    // Un formulaire de page en cours de saisie n'est jamais redessiné par une action annexe.
    if (state.form) {
        if (!app.querySelector(`[data-form="${state.form}"]`)) {
            app.innerHTML = { battle: forms.battlePage, report: forms.reportPage, cycle: forms.cyclePage }[state.form](state);
            window.scrollTo(0, 0);
        }
        return;
    }
    app.innerHTML = views.gangPage(state);
    // Sur téléphone, les onglets défilent : l'onglet ouvert reste visible
    const tabs = app.querySelector('.tabs');
    const active = tabs?.querySelector('.tab.active');
    if (active) tabs.scrollLeft = active.offsetLeft - (tabs.clientWidth - active.offsetWidth) / 2;
}

function openForm(form) {
    state.form = form;
    render();
}

function report(title, data) {
    openModal(title, `<ul class="plain">${data.lines.map(l => `<li>${esc(l)}</li>`).join('')}</ul><div class="toolbar">${views.button('close-modal', 'Continuer', { cls: 'btn-gold' })}</div>`);
}

async function equipModal(uid) {
    const body = document.getElementById('modalBody');
    const scroll = document.getElementById('modalBackdrop').classList.contains('hidden') ? 0 : body.scrollTop;
    const open = views.canShop(state.gang) && state.gang.phase !== 'ended';
    try {
        const shop = open ? (await call('necro_shop', { gang: state.gang, uid })).items : [];
        openModal(uid === 'stash' ? 'Réserve et achats' : `Équiper ${views.byUid(state.gang, uid).name}`, `<div data-equip="${uid}">${forms.equipForm(state, uid, shop)}</div>`, { wide: true });
        filterShop();
        body.scrollTop = scroll;
    } catch (err) {
        showToast(err.message, true);
    }
}

function filterShop() {
    const query = state.shopQuery.trim().toLowerCase();
    for (const group of document.querySelectorAll('.shop-group')) {
        let any = false;
        for (const item of group.querySelectorAll('.shop-item')) {
            const match = item.dataset.name.includes(query);
            item.hidden = !match;
            any = any || match;
        }
        group.hidden = !any;
    }
}

const editModal = uid => openModal(`Modifier ${views.byUid(state.gang, uid).name}`, forms.editForm(state, uid));
const advanceModal = (uid, roll, choice) => openModal('Avancée', forms.advanceForm(state, uid, roll, choice));
const d6 = () => 1 + crypto.getRandomValues(new Uint32Array(1))[0] % 6;

async function equipOp(name, params) {
    const uid = document.querySelector('[data-equip]').dataset.equip;
    if (await op(name, params)) await equipModal(uid);
}

// ------------------------------------------------------------------ Actions

/** Le gang ouvert devient une copie, sauvegardée à part ; l'original reste tel quel sur le compte. */
function detach() {
    state.gang.id = '';
    state.gang.is_public = false;
    Object.assign(state, { revision: 0, owner: true, author: '', sync: 'dirty', campaign: null });
    return save();
}

/** Sauvegarde puis referme le gang ouvert. */
async function leaveGang() {
    if (state.gang) {
        if (state.sync === 'dirty' && state.user && state.gang.id) await save(true);
        await queue;
        state.draft = state.sync === 'dirty' ? readDraft() : null;
    }
    Object.assign(state, { gang: null, form: null, campaign: null });
}

const league = createLeague({ state, call, render, login, leaveGang, setUrl: setPageUrl });

const actions = {
    ...league.actions,
    'app-settings': () => openAppSettings({ groups: [[`Necromunda ${EDITION}`, state.index.gangs]], user: state.user }),
    save: () => save(),
    print: () => window.print(),
    'close-modal': closeModal,
    home: async () => {
        await leaveGang();
        state.league = null;
        setUrl('');
        render();
    },
    tab: d => { state.tab = d.id; render(); },
    'new-gang': async d => {
        await show(await call('necro_new', { gang_id: d.id }), { sync: 'dirty' });
        setUrl('');
        touched();
    },
    'open-gang': d => openGang(d.id),
    'reload-gang': async () => { closeModal(); clearDraft(); await openGang(state.gang.id); },
    'copy-gang': () => { closeModal(); return detach(); },
    'delete-gang': async d => {
        state.gangs = (await call('necro_delete', { id: d.id })).gangs;
        showToast('Gang supprimé.');
        render();
    },
    'resume-draft': () => resume(state.draft),
    'drop-draft': () => { clearDraft(); render(); },

    recruit: () => openModal('Recruter', forms.recruitForm(state), { wide: true }),
    'recruit-type': async d => {
        if (await op('add_fighter', { type_id: d.id })) actions.recruit();
    },
    clone: d => op('clone_fighter', { uid: d.uid }),
    remove: d => op('remove_fighter', { uid: d.uid }),
    edit: d => editModal(d.uid),
    'remove-injury': async d => { if (await op('remove_injury', { uid: d.uid, injury: d.injury })) editModal(d.uid); },
    'toggle-option': async d => { if (await op('toggle_option', { uid: d.uid, id: d.id })) editModal(d.uid); },
    'toggle-mutation': async d => { if (await op('toggle_mutation', { uid: d.uid, id: d.id })) editModal(d.uid); },
    equip: d => { state.shopQuery = ''; return equipModal(d.uid); },
    buy: d => equipOp('buy', { uid: document.querySelector('[data-equip]').dataset.equip, id: d.id, list: d.list }),
    sell: d => equipOp('sell', { item: d.item }),
    upgrade: d => equipOp('upgrade_item', { item: d.item, upgrade: d.id }),

    'start-form': () => openModal('Lancer la campagne', forms.startForm(state)),
    'battle-form': () => openForm('battle'),
    'report-form': () => openForm('report'),
    'cycle-form': () => openForm('cycle'),
    'cancel-form': () => openForm(null),
    'roll-scenario': () => {
        const { deployment, objective, side_job: side, crew } = state.rules.scenario;
        const pick = list => list[d6() - 1];
        const goal = pick(objective);
        document.getElementById('scenarioDraw').textContent = `Déploiement ${pick(deployment)}, objectif ${goal}, mission secondaire ${pick(side)}, équipe ${pick(crew)}`;
        const input = app.querySelector('[name="scenario"]');
        if (!input.value) input.value = goal;
    },
    'close-cycle': async () => {
        const data = await op('close_cycle');
        if (data) report(data.message, data);
    },
    'end-campaign': async () => {
        const data = await op('end_campaign');
        if (data) report(data.message, data);
    },
    'advance-form': d => advanceModal(d.uid),
    'roll-advance': d => advanceModal(d.uid, String(d6() + d6())),
    'promote-leader': d => op('promote_leader', { uid: d.uid }),
    rehire: d => op('rehire', { uid: d.uid, leader: !!d.leader }),
    'next-campaign-form': () => openModal('Nouvelle campagne', forms.nextCampaignForm(state)),
    'legacy-form': () => openModal('XP de Triomphe', forms.legacyForm(state)),
    'adjust-form': () => openModal('Ajustement manuel', forms.adjustForm(state)),
    'use-tactic': d => op('adjust', { use_tactic: d.name, reason: 'tactique jouée' }),
    undo: () => op('undo'),
    share: async () => {
        const url = `${location.origin}${location.pathname}?id=${encodeURIComponent(state.gang.id)}`;
        try {
            await navigator.clipboard.writeText(url);
            showToast('Lien copié.');
        } catch {
            openModal('Lien du gang', `<input type="text" class="wide-input" readonly value="${esc(url)}">`);
        }
    }
};

const changes = {
    ...league.changes,
    'gang-field': el => op('set', { [el.dataset.key]: el.value }, { quiet: true }),
    setting: el => op('set', { settings: { [el.dataset.key]: el.type === 'checkbox' ? el.checked : el.value } }, { quiet: true }),
    'skill-rank': el => {
        // Choisir une liste déjà classée échange les deux rangs.
        const ranks = [...state.gang.settings.skill_ranks];
        const index = Number(el.dataset.key);
        const other = ranks.indexOf(el.value);
        if (other >= 0) ranks[other] = ranks[index];
        ranks[index] = el.value;
        return op('set', { settings: { skill_ranks: ranks } }, { quiet: true });
    },
    public: el => {
        state.gang.is_public = el.checked;
        touched();
        render();
    },
    fighter: async el => {
        const { uid, key } = el.dataset;
        await op('update_fighter', { uid, [key]: el.value }, { quiet: true });
        // Après une saisie de texte, redessiner la fenêtre ferait perdre le champ suivant.
        if (el.tagName === 'SELECT') editModal(uid);
    },
    move: el => el.value && equipOp('move', { item: el.dataset.item, to: el.value }),
    fate: el => {
        const row = el.closest('.report');
        const fate = row.querySelector('[name="fate"]').value;
        row.querySelector('.report-dice').innerHTML = forms.reportDice(state, row.dataset.uid, fate, row.querySelector('[name="injury"]')?.value || '');
    },
    'cycle-action': el => {
        const row = el.closest('.action-row');
        row.querySelector('.action-extra').innerHTML = forms.actionExtra(state, row.dataset.uid, el.value);
    },
    'cycle-target': el => {
        const row = el.closest('.action-row');
        if (row.querySelector('[name="action"]').value === 'bionics') {
            row.querySelector('.action-extra').innerHTML = forms.actionExtra(state, row.dataset.uid, 'bionics', el.value);
        }
    },
    'next-mode': el => { el.form.querySelector('[data-start]').hidden = el.value !== 'keep'; },
    'next-triumph': el => {
        const won = new FormData(el.form).getAll('triumphs');
        const { bonus } = el.form;
        bonus.innerHTML = forms.bonusOptions(state, won, bonus.value || won[0]);
        el.form.querySelector('[data-bonus]').hidden = !won.length;
    },
    advance: el => {
        const form = el.closest('form');
        advanceModal(form.dataset.uid, form.roll.value, el.name === 'choice' ? el.value : '');
    }
};

const submits = {
    ...league.submits,
    custom: async form => {
        if (await op('add_custom', forms.customParams(state, form))) actions.recruit();
    },
    'custom-edit': async form => {
        const { uid } = form.dataset;
        if (await op('update_fighter', { uid, custom: forms.customParams(state, form) })) editModal(uid);
    },
    'custom-item': form => {
        const { two_slots: twoSlots, ...item } = Object.fromEntries(new FormData(form));
        return equipOp('buy_custom', { uid: document.querySelector('[data-equip]').dataset.equip, ...item, two_slots: !!twoSlots });
    },
    start: async form => {
        const { territory, ...settings } = Object.fromEntries(new FormData(form));
        const data = await op('start_campaign', { territory, settings });
        if (data) report(data.message, data);
    },
    battle: async form => {
        const params = forms.battleParams(form);
        const data = await op('battle', params);
        if (!data) return;
        openForm(null);
        report(data.message, data);
        await league.report(params.opponent, params.result);
    },
    report: async form => {
        const { held_field, fighters } = forms.battleParams(form);
        const data = await op('fighter_reports', { ref: form.dataset.ref, held_field, fighters });
        if (data) { openForm(null); report(data.message, data); }
    },
    cycle: async form => {
        const data = await op('cycle', forms.cycleParams(form));
        if (data) { openForm(null); report('Après-cycle résolu', data); }
    },
    advance: async form => {
        const { uid } = form.dataset;
        if (!await op('advance', { uid, ...Object.fromEntries(new FormData(form)) })) return;
        if (state.ev.fighters[uid].pending) advanceModal(uid); else closeModal();
    },
    'next-campaign': async form => {
        const values = new FormData(form);
        const { mode, bonus, territory, campaign_name, occupation_cycles, takeover_cycles, copy } = Object.fromEntries(values);
        // La copie part de l'état sauvegardé : l'original garde ses derniers changements.
        if (copy && state.sync === 'dirty') await save(true);
        if (copy && state.sync !== 'saved') return;
        const settings = { campaign_name, occupation_cycles, takeover_cycles };
        const data = await op('new_campaign', { mode, bonus: bonus || '', triumphs: values.getAll('triumphs'), territory, settings });
        if (!data) return;
        report(data.message, data);
        state.tab = 'fighters';
        if (copy) await detach(); else render();
    },
    legacy: async form => {
        const fighters = [...new FormData(form)].map(([uid, xp]) => ({ uid, xp: Number(xp) }));
        const data = await op('legacy_xp', { fighters });
        if (data) closeModal();
    },
    adjust: async form => {
        if (await op('adjust', Object.fromEntries(new FormData(form)))) closeModal();
    }
};

/** Exécute une action en bloquant son bouton, et signale toute erreur. */
async function guard(el, task) {
    if (el) el.disabled = true;
    try {
        await task();
    } catch (err) {
        showToast(err.message, true);
        if (err.status === 401) login('Votre session a expiré.');
    } finally {
        if (el) el.disabled = false;
    }
}

document.addEventListener('click', event => {
    const el = event.target.closest('[data-act]');
    if (!el || el.disabled) return;
    // Action irréversible : le premier clic demande confirmation sur le bouton lui-même.
    if (el.dataset.confirm && !el.classList.contains('confirming')) {
        const label = el.innerHTML;
        el.classList.add('confirming');
        el.textContent = 'Confirmer ?';
        setTimeout(() => { el.classList.remove('confirming'); el.innerHTML = label; }, 3500);
        return;
    }
    guard(el, () => actions[el.dataset.act]({ ...el.dataset }));
});
document.addEventListener('change', event => {
    const el = event.target.closest('[data-change]');
    if (el) guard(null, () => changes[el.dataset.change](el));
});
document.addEventListener('input', event => {
    if (event.target.dataset.input === 'shop-search') {
        state.shopQuery = event.target.value;
        filterShop();
    }
});
document.addEventListener('submit', event => {
    const form = event.target.closest('[data-form]');
    if (!form) return;
    event.preventDefault();
    guard(form.querySelector('[type="submit"]'), () => submits[form.dataset.form](form));
});
document.getElementById('btnCloseModal').addEventListener('click', closeModal);
document.getElementById('modalBackdrop').addEventListener('click', event => {
    if (event.target.id === 'modalBackdrop') closeModal();
});
document.addEventListener('keydown', event => {
    if (event.key === 'Escape') closeModal();
});

document.getElementById('editionSelect').addEventListener('change', event => guard(null, async () => {
    const { value } = event.target;
    await leaveGang();
    location.href = value;
}));
document.getElementById('btnAuthTrigger').addEventListener('click', () => login());
document.getElementById('btnAccountSettings').addEventListener('click', accountSettings);
document.getElementById('btnAccountLogout').addEventListener('click', () => guard(null, logout));
bindDropdowns();

// ------------------------------------------------------------------ Démarrage

/** Liens de l'ancienne page 2017 : necromunda2017.php#/gang/ID et #/campagne/ID. */
function oldLink() {
    const [, kind, id] = /^#\/(gang|campagne)\/([\w-]+)$/.exec(location.hash) || [];
    if (!kind || id === 'brouillon') return {};
    return { [kind === 'gang' ? 'id' : 'campagne']: id };
}

async function openCampaignLink(id) {
    if (state.user) return league.open(id);
    render();
    login('Connectez-vous pour voir cette campagne.', () => guard(null, () => league.open(id)));
}

window.addEventListener('war-creator:reseau', () => guard(null, async () => {
    // Page ouverte sans réseau ni copie : rien n'est chargé, on repart du début
    if (!state.index) {
        location.reload();
        return;
    }
    if (!state.csrf) await refreshSession();
    if (state.gang?.id && state.user && state.owner && state.sync === 'dirty') await save(true);
    renderTopbar();
}));

(async () => {
    try {
        await refreshSession();
    } catch (err) {
        app.innerHTML = `<div class="notice error"><strong>Chargement impossible</strong><p>${esc(err.message)}</p></div>`;
        return;
    }
    const params = new URLSearchParams({ ...oldLink(), ...Object.fromEntries(new URLSearchParams(location.search)) });
    state.draft = readDraft();
    try {
        if (params.has('id')) return await openGang(params.get('id'));
        if (params.has('campagne')) return await openCampaignLink(params.get('campagne'));
    } catch (err) {
        showToast(err.message, true);
    }
    render();
    keepGangsOffline();
    if (params.has('code')) await guard(null, () => league.invitation(params.get('code')));
})();
