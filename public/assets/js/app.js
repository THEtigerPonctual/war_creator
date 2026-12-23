import { renderUnitEditor, escapeHtml, slotLabelFr, formatSlotWeightsBadge, unitForEdition, catalogEditionId, unitInEdition, unitCostLabel, pointsSource, pointsSourceTag, magicItemsForEdition } from './unit_editor.js?v=9.7';
import {
    closeModal,
    showToast,
    openGrimoireModal,
    openMagicLibraryModal,
    openSavedRostersModal,
    openExportModal
} from './modals.js?v=9.7';
import {
    openAnalyticsModal,
    openGeneratorModal,
    openSimulatorModal,
    openBestiaryModal,
    openReferenceModal
} from './features.js?v=9.7';
import {
    openMagicAssistantModal,
    openVictoryPointsModal,
    openCombatResModal,
    openDeploymentModal,
    openUnitCardsModal,
    encodeShareCode,
    decodeShareCode
} from './battle_tools.js?v=9.7';
import { openCollectionModal } from './collection.js?v=9.7';
import { openCompareModal } from './compare.js?v=9.7';
import { openJournalModal } from './journal.js?v=9.7';
import { openWarModal } from './war_campaign.js?v=9.7';
import { openScore40kModal, score40kReport, clearScore40k } from './score40k.js?v=9.7';
import { openGameMode, drawForGame, gameReport, lostShares, clearGame } from './game_mode.js?v=9.7';
import {
    openAuthModal,
    openResetPasswordModal,
    openAccountModal
} from './auth_ui.js?v=9.7';
import { openRulesEditorModal } from './rules_ui.js?v=9.7';
import { followArmy } from './theme.js?v=9.7';
import { openAppSettings } from './app_settings.js?v=9.7';
import { BOOT_PATIENCE, forgetPlayer, isOffline, keepCatalog, keptBoot, request } from './offline.js?v=9.7';
import { readRoster, readVeterans, recallEvaluation, rememberOpenRoster, syncRosters } from './offline_rosters.js?v=9.7';

const DRAFT_KEY = 'war_creator_draft_v8';
/** Partie finie sans réseau, à noter dans le journal dès son retour. */
const PENDING_LOG_KEY = 'war_creator_partie_a_noter_v1';

const state = {
    user: null,
    csrfToken: null,
    allowRegistration: true,
    dbDriver: null,
    gameSystems: [],
    editions: [],
    rules: null,
    rulesBySystem: {},
    armiesIndex: [],
    armiesBySystem: { wfb: [], w40k: [] },
    templates: [],
    bestiaryCache: {},
    army: null,
    mercenaries: [],
    magicItems: [],
    lores: [],
    savedRosters: [],
    catalogSlotFilter: 'all',
    catalogSearch: '',
    editorMagicCat: 'all',
    editorMagicSearch: '',
    selectedUid: null,
    evaluation: null,
    undoStack: [],
    redoStack: [],
    lastSnapshot: null,
    roster: {
        id: null,
        game_system: 'wfb',
        edition_id: 'wfb_v6',
        army_id: 'empire',
        name: "Ost de l'Empire",
        mode: 'standard',
        points_limit: 2000,
        allow_special_characters: false,
        chaos_general_faction: 'mortal',
        custom_rules: {},
        notes: '',
        entries: []
    }
};

const EVALUATION_TIMEOUT = 15000;
let evalTimer = null;
let evalSeq = 0;
let evalController = null;
let lastCatalogKey = null;
let lastRosterArmyId = null;
let lastEvaluated = null; // dernière liste évaluée : on y revient quand un changement échoue sans réseau

function isMobileViewport() {
    return window.innerWidth <= 860;
}

function getActiveEdition() {
    return (state.editions || []).find(e => e.id === state.roster.edition_id)
        || (state.editions || []).find(e => e.id === (state.roster.game_system === 'w40k' ? 'w40k_v10' : 'wfb_v6'))
        || state.editions[0]
        || { id: 'wfb_v6', game_system: 'wfb', name: 'Warhammer Battle V6', short_label: 'V6 • 2000–2006', presets: [], modes: [] };
}

function getActiveRules() {
    return state.rulesBySystem[state.roster.game_system] || state.rules;
}

function setMobileTab(tab) {
    const valid = ['catalog', 'roster', 'editor'].includes(tab) ? tab : 'roster';
    document.body.dataset.mobileTab = valid;
    document.querySelectorAll('[data-mobile-nav]').forEach(btn => {
        btn.classList.toggle('active', btn.dataset.mobileNav === valid);
    });
    if (isMobileViewport()) scrollToWorkspace();
}

/** Remonte au début du panneau affiché, sans re-dérouler l'en-tête déjà passé. */
function scrollToWorkspace() {
    const bar = document.getElementById('mobileSummaryBar');
    const top = document.querySelector('.workspace').getBoundingClientRect().top + window.scrollY - (bar?.offsetHeight || 0);
    if (window.scrollY > top) window.scrollTo(0, top);
}

function closeMobileDrawer() {
    document.getElementById('mobileDrawerBackdrop')?.classList.add('hidden');
}

function closeAllDropdowns() {
    document.querySelectorAll('.nav-dropdown.open').forEach(dd => {
        dd.classList.remove('open');
        dd.querySelector('.nav-dropdown-toggle')?.setAttribute('aria-expanded', 'false');
    });
}

function clampDropdownPosition(dd) {
    const menu = dd.querySelector('.nav-dropdown-menu');
    if (!menu) return;
    menu.classList.remove('nav-dropdown-right');
    if (dd.id === 'ddAccount') {
        menu.classList.add('nav-dropdown-right');
        return;
    }
    const rect = menu.getBoundingClientRect();
    if (rect.right > window.innerWidth - 10) {
        menu.classList.add('nav-dropdown-right');
    }
}

async function parseApiResponse(res) {
    const raw = await res.text();
    let data = null;
    try {
        data = JSON.parse(raw);
    } catch {
        const snippet = raw.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 180);
        const err = new Error(snippet ? `Réponse serveur invalide : ${snippet}` : `Erreur serveur HTTP ${res.status}`);
        err.status = res.status;
        throw err;
    }
    if (!res.ok || data.ok === false) {
        const err = new Error(data.error || 'Erreur serveur PHP');
        err.status = res.status;
        throw err;
    }
    return data;
}

async function apiGet(query, signal = undefined) {
    const res = await request(`api.php?${query}`, { credentials: 'same-origin', signal });
    return parseApiResponse(res);
}

async function apiPost(action, body, signal = null) {
    // Page ouverte sans réseau : la session se retrouve au premier envoi
    if (!state.csrfToken) await reconnect();
    const headers = { 'Content-Type': 'application/json' };
    if (state.csrfToken) {
        headers['X-CSRF-Token'] = state.csrfToken;
    }
    const opts = {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify(body ?? {})
    };
    if (signal) opts.signal = signal;
    const res = await request(`api.php?action=${encodeURIComponent(action)}`, opts);
    return parseApiResponse(res);
}

function pushUndoSnapshot(explicitPrev = null) {
    const snap = explicitPrev ?? JSON.stringify(state.roster);
    if (state.undoStack[state.undoStack.length - 1] === snap) return;
    state.undoStack.push(snap);
    if (state.undoStack.length > 40) state.undoStack.shift();
    // « Annuler » d'une notification ne vaut que pour la toute dernière action
    document.querySelectorAll('.toast-action').forEach(b => b.closest('.toast').remove());
    state.redoStack = [];
    updateUndoRedoButtons();
}

function updateUndoRedoButtons() {
    const u = document.getElementById('btnUndo');
    const r = document.getElementById('btnRedo');
    if (u) u.disabled = state.undoStack.length === 0;
    if (r) r.disabled = state.redoStack.length === 0;
    document.querySelectorAll('[data-drawer-trigger="btnUndo"]').forEach(b => { b.disabled = state.undoStack.length === 0; });
    document.querySelectorAll('[data-drawer-trigger="btnRedo"]').forEach(b => { b.disabled = state.redoStack.length === 0; });
}

async function performUndo() {
    if (state.undoStack.length === 0) return;
    state.redoStack.push(JSON.stringify(state.roster));
    const prev = JSON.parse(state.undoStack.pop());
    const armyChanged = prev.army_id !== state.roster.army_id || prev.game_system !== state.roster.game_system;
    state.roster = prev;
    if (!state.roster.entries.some(e => e.uid === state.selectedUid)) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    updateUndoRedoButtons();
    syncGameSystemUi();
    if (armyChanged) await loadArmy(state.roster.army_id, true);
    else syncConfigInputs();
    await evaluateNow();
    showToast('Modification annulée.');
}

async function performRedo() {
    if (state.redoStack.length === 0) return;
    state.undoStack.push(JSON.stringify(state.roster));
    const next = JSON.parse(state.redoStack.pop());
    const armyChanged = next.army_id !== state.roster.army_id || next.game_system !== state.roster.game_system;
    state.roster = next;
    if (!state.roster.entries.some(e => e.uid === state.selectedUid)) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    updateUndoRedoButtons();
    syncGameSystemUi();
    if (armyChanged) await loadArmy(state.roster.army_id, true);
    else syncConfigInputs();
    await evaluateNow();
    showToast('Modification rétablie.');
}

async function ensureBestiary() {
    const sys = state.roster.game_system || 'wfb';
    if (!state.bestiaryCache[sys]) {
        const res = await apiGet(`action=bestiary&game_system=${encodeURIComponent(sys)}`);
        state.bestiaryCache[sys] = res.units || [];
    }
    return state.bestiaryCache[sys];
}

const loadBoot = () => keptBoot('index', signal => apiGet('action=bootstrap', signal));

function applySession(boot) {
    state.user = boot.user || null;
    state.csrfToken = boot.csrf_token || null;
    state.savedRosters = boot.rosters || [];
    renderAccountBar();
}

/** Session retrouvée après une ouverture sans réseau. */
async function reconnect() {
    const boot = await apiGet('action=bootstrap', AbortSignal.timeout(BOOT_PATIENCE));
    if ((boot.user?.id ?? null) !== (state.user?.id ?? null)) await forgetPlayer();
    applySession(boot);
}

/** Copies hors réseau des listes du compte, sans retarder la page. */
function keepRostersOffline() {
    if (!state.user || isOffline()) return;
    syncRosters(state.savedRosters, {
        apiGet,
        toRoster: saved => rosterFrom(saved, saved.id),
        evaluate: async roster => {
            const { evaluation } = await apiPost('evaluate', roster);
            if (roster.army_id === 'forces_of_chaos' && evaluation.chaos_general_faction) roster.chaos_general_faction = evaluation.chaos_general_faction;
            return evaluation;
        }
    });
}

async function onNetworkBack() {
    // Page ouverte sans réseau ni copie : rien n'est chargé, on repart du début
    if (!state.armiesIndex.length) {
        window.location.reload();
        return;
    }
    try {
        if (!state.csrfToken) await reconnect();
        if (!state.evaluation || !state.army) await loadArmy(state.roster.army_id, false);
        await evaluateNow();
        keepRostersOffline();
        remindPendingLog();
    } catch { /* le réseau est reparti */ }
}

/** Partie finie sans réseau : proposée au journal dès que le compte est joignable. */
function remindPendingLog() {
    if (!state.user || isOffline()) return;
    let result = null;
    try {
        result = JSON.parse(localStorage.getItem(PENDING_LOG_KEY));
    } catch { /* note illisible */ }
    if (result) showToast('Une partie jouée sans réseau attend dans ce navigateur.', false, { label: 'La noter', onClick: () => openJournal(result) });
}

async function init() {
    bindStaticEvents();
    updateUndoRedoButtons();
    window.addEventListener('war-creator:reseau', onNetworkBack);
    try {
        const boot = await loadBoot();
        state.user = boot.user || null;
        state.csrfToken = boot.csrf_token || null;
        state.allowRegistration = boot.allow_registration !== false;
        state.dbDriver = boot.db_driver || null;
        state.gameSystems = boot.game_systems || [];
        state.editions = boot.editions || [];
        state.rules = boot.rules_by_system.wfb;
        state.rulesBySystem = boot.rules_by_system;
        state.armiesIndex = boot.armies || [];
        state.armiesBySystem = {
            wfb: state.armiesIndex.filter(a => (a.game_system || 'wfb') === 'wfb'),
            w40k: state.armiesIndex.filter(a => a.game_system === 'w40k')
        };
        state.savedRosters = boot.rosters || [];
        state.templates = boot.templates || [];
        renderAccountBar();

        if (boot.db_ready === false && boot.db_error) {
            showToast(`Base de données non disponible : ${boot.db_error}`, true);
        }

        const params = new URLSearchParams(window.location.search);
        const sharedRosterId = params.get('roster');
        let loadedFromUrl = false;

        if (sharedRosterId) {
            try {
                const res = await apiGet(`action=roster&id=${encodeURIComponent(sharedRosterId)}`);
                applyLoadedRoster(res.roster, res.roster.is_owner ? res.roster.id : null);
                loadedFromUrl = true;
                const byText = res.roster.author_username && !res.roster.is_owner ? ` (par ${res.roster.author_username})` : '';
                showToast(`Liste « ${res.roster.name} » chargée${byText}.`);
            } catch (urlErr) {
                showToast(urlErr.message, true);
            }
        }

        if (!loadedFromUrl) {
            const savedDraft = localStorage.getItem(DRAFT_KEY) || localStorage.getItem('war_creator_v6_draft');
            if (savedDraft) {
                try {
                    const parsed = JSON.parse(savedDraft);
                    if (parsed && parsed.army_id && state.armiesIndex.some(a => a.id === parsed.army_id)) {
                        const meta = state.armiesIndex.find(a => a.id === parsed.army_id);
                        const sys = parsed.game_system || meta?.game_system || 'wfb';
                        state.roster = {
                            ...state.roster,
                            ...parsed,
                            game_system: sys,
                            edition_id: parsed.edition_id || (sys === 'w40k' ? 'w40k_v10' : 'wfb_v6'),
                            custom_rules: parsed.custom_rules || {}
                        };
                    }
                } catch { /* ignore broken draft */ }
            }
        }

        syncGameSystemUi();
        syncConfigInputs();
        await loadArmy(state.roster.army_id, false);
        await evaluateNow();
        keepRostersOffline();
        remindPendingLog();

        // Lien « Battle » ou « 40K » de la page Necromunda : index.php?jeu=wfb|w40k
        const wantedSystem = params.get('jeu');
        if (wantedSystem && !loadedFromUrl) {
            window.history.replaceState(null, '', window.location.pathname);
            if (state.armiesBySystem[wantedSystem]) await switchGameSystem(wantedSystem);
        }
        // Bouton « Composer une liste » des pages d'armées : index.php?armee=<identifiant>
        const wantedArmy = params.get('armee');
        if (wantedArmy && !loadedFromUrl) {
            window.history.replaceState(null, '', window.location.pathname);
            await openArmyFromLink(wantedArmy);
        }
        // Invitation à une campagne : index.php?campagne=<code>
        const invitation = params.get('campagne');
        if (invitation) {
            window.history.replaceState(null, '', window.location.pathname);
            openWar({ code: invitation });
        }
        // Raccourcis de l'application installée : index.php?ouvrir=partie|listes
        const shortcut = { partie: openGame, listes: openRostersManager }[params.get('ouvrir')];
        if (shortcut) {
            window.history.replaceState(null, '', window.location.pathname);
            await shortcut();
        }
        openResetLink();
    } catch (err) {
        showToast(err.message, true);
    }
}

async function openArmyFromLink(armyId) {
    const meta = state.armiesIndex.find(a => a.id === armyId);
    if (!meta) return;
    const system = meta.game_system || 'wfb';
    if (system !== state.roster.game_system) {
        await switchGameSystem(system);
        if (system !== state.roster.game_system) return; // le joueur a préféré garder sa liste en cours
    }
    if (armyId === state.roster.army_id) return;
    document.getElementById('filterEra2003').checked = false;
    populateArmySelect();
    const sel = document.getElementById('armySelect');
    sel.value = armyId;
    sel.dispatchEvent(new Event('change'));
}

// Listes importées (lien, code, fichier) : contenu écrit par quelqu'un d'autre
function cleanEntries(entries) {
    const list = v => (Array.isArray(v) ? v : []);
    return list(entries).filter(e => e && typeof e === 'object').map(e => ({
        ...e,
        uid: String(e.uid || '').replace(/[^\w-]/g, '') || 'u_' + Math.random().toString(36).slice(2, 10),
        size: Math.max(1, parseInt(e.size, 10) || 1),
        wizard_level: parseInt(e.wizard_level, 10) || 0,
        options: list(e.options),
        command: list(e.command),
        magic_items: list(e.magic_items)
    }));
}

function rosterFrom(r, forcedId) {
    const meta = state.armiesIndex.find(a => a.id === r.army_id);
    const sys = r.game_system || meta?.game_system || 'wfb';
    return {
        id: forcedId,
        game_system: sys,
        edition_id: r.edition_id || (sys === 'w40k' ? 'w40k_v10' : 'wfb_v6'),
        army_id: r.army_id,
        name: r.name || 'Liste chargée',
        mode: r.mode || 'standard',
        points_limit: Number(r.points_limit) || 2000,
        allow_special_characters: !!r.allow_special_characters,
        chaos_general_faction: r.chaos_general_faction || 'mortal',
        custom_rules: r.custom_rules || {},
        notes: r.notes || '',
        entries: cleanEntries(r.entries)
    };
}

function applyLoadedRoster(r, forcedId) {
    state.roster = rosterFrom(r, forcedId);
    state.selectedUid = state.roster.entries[0]?.uid || null;
}

/** Après une connexion : les copies du compte précédent partent, celles du nouveau commencent. */
async function rememberPlayer() {
    renderAccountBar();
    try {
        applySession(await loadBoot());
    } catch { /* déjà connecté : la copie se fera à la prochaine visite */ }
    keepRostersOffline();
    remindPendingLog();
}

function renderAccountBar() {
    const btnAuth = document.getElementById('btnAuthTrigger');
    const ddAccount = document.getElementById('ddAccount');
    if (!btnAuth || !ddAccount) return;

    if (state.user) {
        btnAuth.classList.add('hidden');
        ddAccount.classList.remove('hidden');
        document.getElementById('accountUsernameLabel').textContent = state.user.username;
        document.getElementById('accountMenuName').textContent = state.user.username;
        document.getElementById('accountMenuEmail').textContent = state.user.email;
        document.getElementById('linkSiteAdmin').classList.toggle('hidden', state.user.role !== 'admin');
        const countEl = document.getElementById('accountRosterCount');
        if (countEl) countEl.textContent = `(${state.savedRosters.length})`;
    } else {
        btnAuth.classList.remove('hidden');
        ddAccount.classList.add('hidden');
        document.getElementById('accountRosterCount').textContent = '';
    }
}

function openAuthFlow(initialTab = 'login', reasonMessage = '', afterAuthCallback = null) {
    openAuthModal({
        initialTab,
        allowRegistration: state.allowRegistration,
        reasonMessage,
        onLogin: async ({ identifier, password }) => {
            const res = await apiPost('auth_login', { identifier, password });
            state.user = res.user;
            state.csrfToken = res.csrf_token || state.csrfToken;
            state.savedRosters = res.rosters || [];
            await rememberPlayer();
            showToast(`Bienvenue, ${state.user.username} !`);
            if (afterAuthCallback) await afterAuthCallback();
        },
        onRegister: async (account) => {
            const res = await apiPost('auth_register', account);
            state.user = res.user;
            state.csrfToken = res.csrf_token || state.csrfToken;
            state.savedRosters = res.rosters || [];
            await rememberPlayer();
            showToast(`Compte créé ! Bienvenue, ${state.user.username}.`);
            if (afterAuthCallback) await afterAuthCallback();
        },
        onForgot: ({ email }) => apiPost('auth_forgot_password', { email })
    });
}

/** Lien reçu par e-mail : index.php#reset=JETON. Le jeton quitte tout de suite la barre d'adresse. */
function openResetLink() {
    const token = /^#reset=([0-9a-f]{64})$/.exec(window.location.hash)?.[1];
    if (!token) return;
    window.history.replaceState(null, '', window.location.pathname);
    openResetPasswordModal({
        onReset: async ({ password }) => {
            await apiPost('auth_reset_password', { token, password });
            state.user = null;
            state.savedRosters = [];
            renderAccountBar();
            openAuthFlow('login', 'Mot de passe changé. Connectez-vous avec le nouveau.');
        }
    });
}

async function logoutUser() {
    try {
        const res = await apiPost('auth_logout', {});
        state.user = null;
        state.csrfToken = res.csrf_token || state.csrfToken;
        state.savedRosters = [];
        state.roster.id = null;
        localStorage.removeItem(PENDING_LOG_KEY);
        await forgetPlayer();
        renderAccountBar();
        showToast('Vous êtes déconnecté.');
    } catch (err) {
        showToast(err.message, true);
    }
}

function openAccountSettingsFlow() {
    if (!state.user) {
        openAuthFlow('login');
        return;
    }
    const userWithCount = { ...state.user, roster_count: state.savedRosters.length };
    openAccountModal(userWithCount, {
        onUpdateProfile: async ({ username, email }) => {
            const res = await apiPost('auth_update_profile', { username, email });
            state.user = res.user;
            renderAccountBar();
        },
        onChangePassword: async ({ current_password, new_password }) => {
            await apiPost('auth_change_password', { current_password, new_password });
        },
        onDeleteAccount: async ({ password }) => {
            const res = await apiPost('auth_delete_account', { password });
            state.user = null;
            state.csrfToken = res.csrf_token || state.csrfToken;
            state.savedRosters = [];
            state.roster.id = null;
            localStorage.removeItem(PENDING_LOG_KEY);
            await forgetPlayer();
            renderAccountBar();
            showToast('Votre compte et son contenu ont été supprimés.');
        },
        onLogout: logoutUser
    });
}

function showSavedRostersDialog() {
    openSavedRostersModal(state.savedRosters, {
        editions: state.editions,
        user: state.user,
        onOpenAuth: (tab) => openAuthFlow(tab, '', () => openRostersManager()),
        onLoad: loadSavedRoster,
        onDuplicate: cloneSavedRoster,
        onToggleVisibility: toggleRosterVisibility,
        onCopyShareLink: copyRosterShareLink,
        onDelete: deleteSavedRoster,
        onCompare: openCompare,
        onImportJson: importRosterJson,
        onImportShareCode: (code) => importRosterJson(decodeShareCode(code))
    });
}

async function openRostersManager() {
    if (state.user) {
        try {
            const res = await apiGet('action=rosters');
            state.savedRosters = res.rosters || [];
            renderAccountBar();
        } catch { /* fallback cached */ }
    }
    showSavedRostersDialog();
}

/** Journal des parties ; prefill ouvre la saisie avec le score déjà calculé. */
async function openJournal(prefill = null) {
    if (!state.user) {
        openAuthFlow('login', 'Connectez-vous pour tenir votre journal de parties.', () => openJournal(prefill));
        return;
    }
    try {
        await openJournalModal({ state, apiGet, apiPost, prefill, onCampaign: openWar, onLogged: () => { clearGame(); clearScore40k(); localStorage.removeItem(PENDING_LOG_KEY); } });
    } catch (err) {
        closeModal();
        if (err.offline && prefill) {
            localStorage.setItem(PENDING_LOG_KEY, JSON.stringify(prefill));
            showToast('Sans réseau, la partie est gardée dans ce navigateur. Le site vous proposera de la noter au retour du réseau.', true);
            return;
        }
        showToast(err.message, true);
    }
}

/** Campagnes Battle et 40K ; start ouvre une invitation (code) ou porte une partie du journal dans une armée (army, game). */
async function openWar(start = {}) {
    if (!state.user) {
        openAuthFlow('login', start.code ? 'Connectez-vous ou créez un compte pour rejoindre la campagne.' : 'Connectez-vous pour jouer une campagne et faire progresser vos unités.', () => openWar(start));
        return;
    }
    try {
        await openWarModal({ state, apiGet, apiPost, loadRoster: loadSavedRoster, start });
    } catch (err) {
        closeModal();
        showToast(err.message, true);
    }
}

/** Résultat venu d'un outil : le journal reçoit aussi la mission et les pertes de la partie en cours. */
function logGame(result) {
    const report = gameReport(state, result.army_name, result.edition_id);
    openJournal({ ...report, ...result, scenario: result.scenario || report.scenario || '' });
}

const openScore = (link = {}) => openScore40kModal(state, logGame, link);
const openVictoryPoints = (onBack = null) => openVictoryPointsModal(state, logGame, lostShares(state), onBack);

function openGame() {
    openGameMode({
        state,
        readVeterans: id => readVeterans(apiGet, id),
        onScore: (gameSystem, mission) => (gameSystem === 'w40k' ? openScore({ mission, onBack: openGame }) : openVictoryPoints(openGame)),
        onLog: report => logGame({ ...report, ...score40kReport(state, report.army_name, report.edition_id) }),
        onReset: clearScore40k
    });
}

/** Figurines du joueur ; tab « roster » ouvre directement ce qui manque pour la liste affichée. */
async function openCollection(tab = 'items') {
    if (!state.user) {
        openAuthFlow('login', 'Connectez-vous pour noter vos figurines et suivre leur peinture.', () => openCollection(tab));
        return;
    }
    try {
        await openCollectionModal({ state, apiGet, apiPost, ensureBestiary, tab });
    } catch (err) {
        closeModal();
        showToast(err.message, true);
    }
}

function openCompare() {
    openCompareModal({ state, apiGet, apiPost });
}

function openRulesModalFlow() {
    openRulesEditorModal({
        state,
        onSelectEdition: async (nextEdId) => {
            await switchEdition(nextEdId);
        },
        onApplyCustomRules: async (customRules) => {
            pushUndoSnapshot();
            state.roster.custom_rules = customRules;
            await evaluateNow();
        },
        onResetRules: async () => {
            pushUndoSnapshot();
            state.roster.custom_rules = {};
            await evaluateNow();
        }
    });
}

async function switchGameSystem(nextSys) {
    if (nextSys === state.roster.game_system) return;
    if (state.roster.entries.length > 0) {
        const label = nextSys === 'w40k' ? 'Warhammer 40,000' : 'Warhammer Battle';
        if (!confirm(`Passer sur ${label} va démarrer une nouvelle liste. Continuer ?`)) {
            return;
        }
    }
    pushUndoSnapshot();
    const sysEditions = state.editions.filter(e => e.game_system === nextSys);
    const defaultEd = nextSys === 'w40k'
        ? (sysEditions.find(e => e.id === 'w40k_v10') || sysEditions[0])
        : (sysEditions.find(e => e.id === 'wfb_v6') || sysEditions[0]);
    const sysArmies = state.armiesBySystem[nextSys] || [];
    const firstArmy = sysArmies[0];

    state.roster = {
        id: null,
        game_system: nextSys,
        edition_id: defaultEd ? defaultEd.id : (nextSys === 'w40k' ? 'w40k_v10' : 'wfb_v6'),
        army_id: firstArmy ? firstArmy.id : 'empire',
        name: firstArmy ? (nextSys === 'w40k' ? `Force — ${firstArmy.name}` : `Ost — ${firstArmy.name}`) : 'Nouvelle armée',
        mode: 'standard',
        points_limit: defaultEd?.default_points || 2000,
        allow_special_characters: false,
        chaos_general_faction: 'mortal',
        custom_rules: {},
        notes: '',
        entries: []
    };
    state.selectedUid = null;
    syncGameSystemUi();
    syncConfigInputs();
    if (firstArmy) {
        await loadArmy(firstArmy.id, true);
    }
    await evaluateNow();
    showToast(`Système actif : ${nextSys === 'w40k' ? 'Warhammer 40,000' : 'Warhammer Battle'} (${defaultEd?.name || ''})`);
}

async function switchEdition(nextEdId) {
    const ed = state.editions.find(e => e.id === nextEdId);
    if (!ed) return;
    pushUndoSnapshot();
    state.roster.edition_id = ed.id;
    state.roster.custom_rules = {};
    // Ajuster le mode si non supporté par la nouvelle version
    const validModes = (ed.modes || []).map(m => m.id);
    if (validModes.length > 0 && !validModes.includes(state.roster.mode)) {
        state.roster.mode = validModes[0];
    }
    syncGameSystemUi();
    syncConfigInputs();
    renderCatalog();
    await evaluateNow();
    showToast(`Version active : ${ed.name}`);
}

function populateArmySelect() {
    const sys = state.roster.game_system || 'wfb';
    const sel = document.getElementById('armySelect');
    const only2003 = sys === 'wfb' && document.getElementById('filterEra2003')?.checked;
    const baseList = state.armiesBySystem[sys] || [];
    const list = only2003 ? baseList.filter(a => a.era_2003) : baseList;

    let optHtml = '';
    if (sys === 'w40k') {
        optHtml = `<optgroup label="Factions Warhammer 40,000">${list.map(a =>
            `<option value="${escapeHtml(a.id)}">${escapeHtml(`${a.emblem} ${a.name}`)}</option>`
        ).join('')}</optgroup>`;
    } else {
        const mainList = list.filter(a => !a.is_special_army);
        const specList = list.filter(a => a.is_special_army);
        if (mainList.length > 0) {
            optHtml += `<optgroup label="Livres d'Armée Officiels">${mainList.map(a =>
                `<option value="${escapeHtml(a.id)}">${escapeHtml(`${a.emblem} ${a.name} (${a.year})`)}</option>`
            ).join('')}</optgroup>`;
        }
        if (specList.length > 0) {
            optHtml += `<optgroup label="Armées Spéciales & Campagnes">${specList.map(a =>
                `<option value="${escapeHtml(a.id)}">${escapeHtml(`${a.emblem} ${a.name} (${a.year})`)}</option>`
            ).join('')}</optgroup>`;
        }
    }
    sel.innerHTML = optHtml;
    if (list.some(a => a.id === state.roster.army_id)) {
        sel.value = state.roster.army_id;
    } else if (list.length > 0) {
        sel.value = list[0].id;
    }
}

function syncGameSystemUi() {
    const sys = state.roster.game_system || 'wfb';
    const is40k = sys === 'w40k';
    const ed = getActiveEdition();

    document.body.dataset.game = sys;
    document.querySelectorAll('[data-game-switch]').forEach(btn => {
        const active = btn.dataset.gameSwitch === sys;
        btn.classList.toggle('active', active);
        btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });

    const pill = document.getElementById('headerEditionPill');
    if (pill) pill.textContent = ed.short_label || ed.name;
    const sub = document.getElementById('headerSubtitle');
    if (sub) sub.textContent = is40k
        ? `Créateur d'armée — ${ed.name}`
        : `Créateur de listes d'armée — ${ed.name}`;

    // Populate Edition selector
    const edSel = document.getElementById('editionSelect');
    const sysEditions = state.editions.filter(e => e.game_system === sys);
    if (edSel && sysEditions.length > 0) {
        edSel.innerHTML = sysEditions.map(e =>
            `<option value="${escapeHtml(e.id)}">${escapeHtml(`${e.name} (${e.years})`)}</option>`
        ).join('');
        edSel.value = ed.id;
    }

    // Populate Modes selector
    const modeSel = document.getElementById('modeSelect');
    if (modeSel && ed.modes?.length) {
        modeSel.innerHTML = ed.modes.map(m =>
            `<option value="${escapeHtml(m.id)}">${escapeHtml(m.name)}</option>`
        ).join('');
        modeSel.value = state.roster.mode;
    }

    // Populate Points Presets
    const presetBox = document.getElementById('presetBtnsContainer');
    if (presetBox && ed.presets?.length) {
        presetBox.innerHTML = ed.presets.map(p =>
            `<button type="button" class="preset-btn ${state.roster.points_limit === p.pts ? 'active' : ''}" data-pts="${p.pts}" data-mode="${escapeHtml(p.mode)}">${escapeHtml(p.label)}</button>`
        ).join('');
        presetBox.querySelectorAll('.preset-btn').forEach(btn => {
            btn.addEventListener('click', () => {
                pushUndoSnapshot();
                const pts = parseInt(btn.dataset.pts, 10);
                const mode = btn.dataset.mode;
                state.roster.points_limit = pts;
                state.roster.mode = mode;
                document.getElementById('pointsLimitInput').value = String(pts);
                document.getElementById('modeSelect').value = mode;
                updatePresetButtons(pts);
                scheduleEvaluate();
            });
        });
    }

    // Army label & Era 2003 toggle
    const armyLabel = document.getElementById('armySelectLabel');
    if (armyLabel) armyLabel.textContent = is40k ? 'Faction / Codex 40K' : 'Armée officielle';
    const hideEra = is40k || ed.id !== 'wfb_v6';
    document.getElementById('era2003Wrapper')?.classList.toggle('hidden', hideEra);
    // Filtre masqué, ou liste chargée d'une armée qu'il exclut : on le retire, sinon le choix d'armée resterait faux
    if (hideEra || !state.armiesIndex.find(a => a.id === state.roster.army_id)?.era_2003) {
        document.getElementById('filterEra2003').checked = false;
    }
    const spLbl = document.getElementById('specialCharsLabel');
    if (spLbl) spLbl.textContent = is40k ? 'Héros Épiques' : 'Perso. Spéciaux';

    // Populate Army Select & Catalog Tabs
    populateArmySelect();
    renderCatalogTabs();
}

function renderCatalogTabs() {
    const tabsEl = document.getElementById('catalogTabs');
    if (!tabsEl) return;
    const is40k = state.roster.game_system === 'w40k';
    const tabs = is40k ? [
        ['all', 'Tous'],
        ['hq', 'QG'],
        ['troops', 'Troupes'],
        ['elites', 'Élite'],
        ['fast_attack', 'Att. Rapide'],
        ['heavy_support', 'Soutien'],
        ['transport', 'Transports'],
        ['special_char', 'Héros Épiques']
    ] : [
        ['all', 'Tous'],
        ['lord', 'Seigneurs'],
        ['hero', 'Héros'],
        ['core', 'Base'],
        ['special', 'Spécial'],
        ['rare', 'Rare'],
        ['mercenary', `💰 Mercenaires (${(state.mercenaries || []).length})`],
        ['special_char', 'Perso. Spé.']
    ];

    if (!tabs.some(([k]) => k === state.catalogSlotFilter)) {
        state.catalogSlotFilter = 'all';
    }

    tabsEl.innerHTML = tabs.map(([slot, label]) => {
        const hideMerc = slot === 'mercenary' && (!state.mercenaries || state.mercenaries.length === 0);
        return `<button type="button" class="cat-tab ${state.catalogSlotFilter === slot ? 'active' : ''} ${hideMerc ? 'hidden' : ''}" data-slot="${slot}" ${slot === 'mercenary' ? 'id="tabMercenaries"' : ''}>${escapeHtml(label)}</button>`;
    }).join('');
}

function bindStaticEvents() {
    document.getElementById('btnCloseModal').addEventListener('click', closeModal);
    document.getElementById('modalBackdrop').addEventListener('click', e => {
        if (e.target.id === 'modalBackdrop') closeModal();
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            closeAllDropdowns();
            closeMobileDrawer();
            closeModal();
        }
        if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'z' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
            e.preventDefault();
            performUndo();
        }
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'y' && !['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) {
            e.preventDefault();
            performRedo();
        }
    });

    // Game System switch buttons (Battle / 40K)
    document.querySelectorAll('[data-game-switch]').forEach(btn => {
        btn.addEventListener('click', () => switchGameSystem(btn.dataset.gameSwitch));
    });

    // Edition select & Rules modal
    document.getElementById('editionSelect')?.addEventListener('change', e => switchEdition(e.target.value));
    document.getElementById('btnOpenRulesEditor')?.addEventListener('click', openRulesModalFlow);
    document.getElementById('btnConfigRules')?.addEventListener('click', openRulesModalFlow);

    // Topbar dropdown menus (avec détection anti-débordement)
    document.querySelectorAll('.nav-dropdown').forEach(dd => {
        const toggle = dd.querySelector('.nav-dropdown-toggle');
        toggle?.addEventListener('click', e => {
            e.stopPropagation();
            const wasOpen = dd.classList.contains('open');
            closeAllDropdowns();
            if (!wasOpen) {
                dd.classList.add('open');
                toggle.setAttribute('aria-expanded', 'true');
                clampDropdownPosition(dd);
            }
        });
        dd.querySelectorAll('.dropdown-item').forEach(item => {
            item.addEventListener('click', () => closeAllDropdowns());
        });
    });
    document.addEventListener('click', () => closeAllDropdowns());

    // Mobile summary bar & config collapse
    const btnMobCfg = document.getElementById('btnToggleMobileConfig');
    const cfgBar = document.getElementById('configBar');
    btnMobCfg?.addEventListener('click', () => {
        const expanded = cfgBar.classList.toggle('mobile-open');
        // La barre reste collée en haut : si la page est défilée, on revient à la configuration
        if (expanded) window.scrollTo(0, Math.max(0, cfgBar.getBoundingClientRect().top + window.scrollY - btnMobCfg.parentElement.offsetHeight));
        btnMobCfg.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        const caret = btnMobCfg.querySelector('.mobile-caret');
        if (caret) caret.textContent = expanded ? '⚙️ ▴' : '⚙️ ▾';
    });

    // Mobile Bottom Nav
    document.querySelectorAll('[data-mobile-nav]').forEach(btn => {
        btn.addEventListener('click', () => {
            setMobileTab(btn.dataset.mobileNav);
            cfgBar?.classList.remove('mobile-open');
        });
    });
    document.getElementById('validationBadge')?.addEventListener('click', () => {
        if (isMobileViewport()) setMobileTab('roster');
        document.getElementById('validationPanel').scrollIntoView({ block: 'nearest' });
    });
    document.getElementById('btnMobileBackToRoster')?.addEventListener('click', () => setMobileTab('roster'));

    // Mobile Tools Drawer
    const drawerBg = document.getElementById('mobileDrawerBackdrop');
    document.getElementById('btnOpenMobileMenu')?.addEventListener('click', () => {
        drawerBg?.classList.remove('hidden');
    });
    document.getElementById('btnCloseMobileDrawer')?.addEventListener('click', closeMobileDrawer);
    drawerBg?.addEventListener('click', e => {
        if (e.target.id === 'mobileDrawerBackdrop') closeMobileDrawer();
    });
    document.querySelectorAll('[data-drawer-trigger]').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetId = btn.dataset.drawerTrigger;
            closeMobileDrawer();
            document.getElementById(targetId)?.click();
        });
    });

    document.getElementById('btnUndo').addEventListener('click', performUndo);
    document.getElementById('btnRedo').addEventListener('click', performRedo);

    // Army switcher
    document.getElementById('armySelect').addEventListener('change', async e => {
        const nextArmyId = e.target.value;
        if (state.roster.entries.length > 0 && nextArmyId !== state.roster.army_id) {
            if (!confirm("Changer d'armée va vider la liste en cours. Continuer ?")) {
                if (![...e.target.options].some(o => o.value === state.roster.army_id)) {
                    document.getElementById('filterEra2003').checked = false;
                    populateArmySelect();
                }
                e.target.value = state.roster.army_id;
                return;
            }
        }
        pushUndoSnapshot();
        const meta = state.armiesIndex.find(a => a.id === nextArmyId);
        state.roster.id = null;
        state.roster.army_id = nextArmyId;
        const prefix = state.roster.game_system === 'w40k' ? 'Force' : 'Ost';
        state.roster.name = meta ? `${prefix} — ${meta.name}` : 'Nouvelle armée';
        state.roster.notes = '';
        state.roster.entries = [];
        state.selectedUid = null;
        syncConfigInputs();
        await loadArmy(nextArmyId, false);
        await evaluateNow();
    });

    // Era 2003 filter
    document.getElementById('filterEra2003').addEventListener('change', () => {
        populateArmySelect();
        const sel = document.getElementById('armySelect');
        if (sel.value && sel.value !== state.roster.army_id) {
            sel.dispatchEvent(new Event('change'));
        }
    });

    document.getElementById('rosterNameInput').addEventListener('input', e => {
        state.roster.name = e.target.value;
        saveDraft();
    });

    document.getElementById('btnToggleNotes').addEventListener('click', () => {
        document.getElementById('rosterNotesBox').classList.toggle('hidden');
    });

    document.getElementById('rosterNotesInput').addEventListener('input', e => {
        state.roster.notes = e.target.value;
        saveDraft();
    });

    document.getElementById('modeSelect').addEventListener('change', e => {
        pushUndoSnapshot();
        state.roster.mode = e.target.value;
        if (state.roster.mode === 'border_patrol') {
            state.roster.points_limit = 500;
            document.getElementById('pointsLimitInput').value = '500';
            updatePresetButtons(500);
        } else if (state.roster.mode === 'patrol_40k') {
            const p = getActiveEdition().presets.find(x => x.mode === 'patrol_40k')?.pts || 500;
            state.roster.points_limit = p;
            document.getElementById('pointsLimitInput').value = String(p);
            updatePresetButtons(p);
        } else if (getActiveEdition().mode_rules?.[state.roster.mode] || state.roster.points_limit <= 500) {
            const ed = getActiveEdition();
            const defPts = ed.presets.find(x => x.mode === state.roster.mode)?.pts || ed.default_points || 2000;
            state.roster.points_limit = defPts;
            document.getElementById('pointsLimitInput').value = String(defPts);
            updatePresetButtons(defPts);
        }
        scheduleEvaluate();
    });

    document.getElementById('pointsLimitInput').addEventListener('change', e => {
        pushUndoSnapshot();
        const v = Math.max(100, parseInt(e.target.value, 10) || 2000);
        state.roster.points_limit = v;
        if ((v > 500 && state.roster.mode === 'border_patrol')
            || (v > 1000 && state.roster.mode === 'patrol_40k')
            || (v < 2000 && state.roster.mode === 'double_foc')) {
            state.roster.mode = 'standard';
            document.getElementById('modeSelect').value = 'standard';
        }
        updatePresetButtons(v);
        scheduleEvaluate();
    });

    document.getElementById('chaosFactionSelect').addEventListener('change', e => {
        pushUndoSnapshot();
        state.roster.chaos_general_faction = e.target.value;
        renderCatalog();
        scheduleEvaluate();
    });

    document.getElementById('allowSpecialChars').addEventListener('change', e => {
        state.roster.allow_special_characters = e.target.checked;
        renderCatalog();
        scheduleEvaluate();
    });

    document.getElementById('btnNewRoster').addEventListener('click', () => {
        if (state.roster.entries.length > 0 && !confirm('Vider toutes les unités de cette liste ?')) return;
        pushUndoSnapshot();
        state.roster.id = null;
        state.roster.entries = [];
        state.roster.notes = '';
        state.selectedUid = null;
        document.getElementById('rosterNotesInput').value = '';
        scheduleEvaluate();
    });

    // Catalog search & tabs
    document.getElementById('catalogSearch').addEventListener('input', e => {
        state.catalogSearch = e.target.value.trim().toLowerCase();
        renderCatalog();
    });

    document.getElementById('catalogTabs').addEventListener('click', e => {
        const btn = e.target.closest('.cat-tab');
        if (!btn) return;
        state.catalogSlotFilter = btn.dataset.slot;
        document.querySelectorAll('.cat-tab').forEach(t => t.classList.remove('active'));
        btn.classList.add('active');
        renderCatalog();
    });

    document.getElementById('btnToggleArmyRules').addEventListener('click', () => {
        document.getElementById('armyRulesBox').classList.toggle('hidden');
    });

    // Feature Modals & Actions
    document.getElementById('btnOpenGenerator').addEventListener('click', () => {
        openGeneratorModal({
            state,
            onGenerate: async (style) => {
                try {
                    pushUndoSnapshot();
                    const res = await apiPost('generate', {
                        army_id: state.roster.army_id,
                        edition_id: state.roster.edition_id,
                        points_limit: state.roster.points_limit,
                        mode: state.roster.mode,
                        style
                    });
                    state.roster = { ...state.roster, ...res.roster };
                    state.selectedUid = state.roster.entries[0]?.uid || null;
                    syncConfigInputs();
                    await evaluateNow();
                    if (isMobileViewport()) setMobileTab('roster');
                    showToast(`Armée générée (${res.evaluation.total_points} pts) — ${res.evaluation.valid ? 'Valide ✓' : 'À ajuster'}`);
                } catch (err) {
                    showToast(err.message, true);
                }
            },
            onLoadTemplate: async (tpl) => {
                pushUndoSnapshot();
                applyLoadedRoster(JSON.parse(JSON.stringify(tpl.roster)), null);
                syncGameSystemUi();
                await loadArmy(state.roster.army_id, true);
                await evaluateNow();
                if (isMobileViewport()) setMobileTab('roster');
                showToast(`Modèle « ${tpl.title} » chargé !`);
            }
        });
    });

    document.getElementById('btnOpenAnalytics').addEventListener('click', () => {
        openAnalyticsModal(state.army, state.evaluation);
    });

    document.getElementById('btnOpenSimulator').addEventListener('click', () => {
        openSimulatorModal({
            state,
            ensureBestiary,
            apiSimulate: (payload) => apiPost('simulate', payload)
        });
    });

    document.getElementById('btnOpenCombatRes').addEventListener('click', () => openCombatResModal(state));
    document.getElementById('btnOpenMagicAssist').addEventListener('click', () => openMagicAssistantModal(state));
    document.getElementById('btnOpenDeployment').addEventListener('click', () => {
        openDeploymentModal(state, (planText) => {
            // Le plan s'ajoute aux notes déjà écrites
            const notes = state.roster.notes.trim();
            state.roster.notes = notes ? `${notes}\n\n${planText}` : planText;
            document.getElementById('rosterNotesInput').value = state.roster.notes;
            document.getElementById('rosterNotesBox').classList.remove('hidden');
            saveDraft();
        });
    });
    document.getElementById('btnOpenUnitCards').addEventListener('click', () => openUnitCardsModal(state));
    document.getElementById('btnOpenVictoryPts').addEventListener('click', () => openVictoryPoints());
    document.getElementById('btnOpenScore40k').addEventListener('click', () => openScore());
    document.getElementById('btnOpenGameMode').addEventListener('click', openGame);
    document.getElementById('btnOpenDraw').addEventListener('click', () => drawForGame(state, openGame));
    document.getElementById('btnOpenJournal').addEventListener('click', () => openJournal());
    document.getElementById('btnOpenWar').addEventListener('click', () => openWar());
    document.getElementById('btnOpenCollection').addEventListener('click', () => openCollection());
    document.getElementById('btnCheckCollection').addEventListener('click', () => openCollection('roster'));
    document.getElementById('btnOpenCompare').addEventListener('click', openCompare);
    document.getElementById('btnOpenAppSettings').addEventListener('click', () => openAppSettings(state));
    document.getElementById('btnOpenBestiary').addEventListener('click', () => openBestiaryModal({ state, ensureBestiary }));
    document.getElementById('btnOpenReference').addEventListener('click', () => openReferenceModal(state));
    document.getElementById('btnOpenGrimoire').addEventListener('click', () => openGrimoireModal(getActiveRules(), state.lores));
    document.getElementById('btnOpenMagicLib').addEventListener('click', () => openMagicLibraryModal(state.army, magicItemsForEdition(state)));

    document.getElementById('btnOpenRosters').addEventListener('click', openRostersManager);
    document.getElementById('btnSaveRoster').addEventListener('click', saveRosterToServer);

    document.getElementById('btnAuthTrigger')?.addEventListener('click', () => openAuthFlow('login'));
    document.getElementById('btnAccountSettings')?.addEventListener('click', openAccountSettingsFlow);
    document.getElementById('btnAccountLogout')?.addEventListener('click', logoutUser);

    document.getElementById('btnExportModal').addEventListener('click', () => {
        openExportModal(
            state.roster,
            (fmt) => apiPost('export', { ...state.roster, format: fmt }),
            encodeShareCode
        );
    });

    document.getElementById('btnPrintSheet').addEventListener('click', openPrintSheet);
}

function syncConfigInputs() {
    const edSel = document.getElementById('editionSelect');
    if (edSel && state.roster.edition_id) edSel.value = state.roster.edition_id;
    document.getElementById('armySelect').value = state.roster.army_id;
    document.getElementById('rosterNameInput').value = state.roster.name || '';
    document.getElementById('rosterNotesInput').value = state.roster.notes || '';
    document.getElementById('modeSelect').value = state.roster.mode || 'standard';
    document.getElementById('pointsLimitInput').value = String(state.roster.points_limit || 2000);
    document.getElementById('allowSpecialChars').checked = !!state.roster.allow_special_characters;
    updatePresetButtons(state.roster.points_limit);

    const chaosGrp = document.getElementById('chaosFactionGroup');
    if (state.roster.army_id === 'forces_of_chaos') {
        chaosGrp.classList.remove('hidden');
        document.getElementById('chaosFactionSelect').value = state.roster.chaos_general_faction || 'mortal';
    } else {
        chaosGrp.classList.add('hidden');
    }
}

function updatePresetButtons(pts) {
    document.querySelectorAll('.preset-btn').forEach(b => {
        b.classList.toggle('active', parseInt(b.dataset.pts, 10) === pts);
    });
}

async function loadArmy(armyId, resetFilter = true) {
    let data;
    try {
        data = await apiGet(`action=army&id=${encodeURIComponent(armyId)}`);
    } catch (err) {
        if (!err.offline || !lastEvaluated) throw err;
        showToast('Sans réseau, cette armée n\'est pas disponible : elle n\'a pas encore été ouverte sur cet appareil.', true);
        await backToLastEvaluated();
        return;
    }
    state.army = data.army;
    keepCatalog(`action=army&id=${encodeURIComponent(armyId)}`).catch(() => {});
    state.mercenaries = data.mercenaries || [];
    state.magicItems = data.magic_items || [];
    state.lores = data.lores || [];

    document.getElementById('catalogArmyTitle').textContent = `${state.army.emblem || ''} ${state.army.name}`;
    document.getElementById('catalogArmyBook').textContent = state.army.book;

    const rulesList = state.army.special_rules || state.army.army_rules || [];
    const rulesBox = document.getElementById('armyRulesBox');
    rulesBox.innerHTML = `
        <p>${escapeHtml(state.army.description || '')}</p>
        <ul>${rulesList.map(r => `<li>${escapeHtml(r)}</li>`).join('')}</ul>
    `;

    if (resetFilter || (state.catalogSlotFilter === 'mercenary' && state.mercenaries.length === 0)) {
        state.catalogSlotFilter = 'all';
    }
    followArmy(state.armiesIndex.find(a => a.id === state.army.id)?.accent);
    renderCatalogTabs();
    syncConfigInputs();
    renderCatalog();
}

function effectiveCatalogSlot(u) {
    if (u.is_mercenary || state.roster.game_system === 'w40k') return u.slot;
    if (state.army?.id === 'wood_elves' && (u.name_en || '').toLowerCase().includes('eternal guard')) {
        const hasHighbornGen = state.roster.entries.some(e => {
            if (!e.is_general) return false;
            const d = state.army.units.find(x => x.id === e.unit_id);
            return d && (d.name_en || '').toLowerCase().includes('highborn');
        });
        if (hasHighbornGen) return 'core';
    }
    if (state.army?.id === 'tomb_kings' && (u.name_en || '').toLowerCase() === 'chariots') {
        const hasTombKing = state.roster.entries.some(e => {
            const d = state.army.units.find(x => x.id === e.unit_id);
            const rn = (d?.name_en || '').toLowerCase();
            return rn.includes('tomb king') || rn.includes('settra');
        });
        return hasTombKing ? 'core' : 'special';
    }
    if (state.army?.id === 'high_elves' && (u.name_en || '').toLowerCase().includes('white lions')) {
        const hasLionGuard = state.roster.entries.some(e => (e.magic_items || []).includes('high_elves_honours_lion_guard'));
        if (hasLionGuard) return 'special';
    }
    if (state.army?.id !== 'forces_of_chaos' || ['lord', 'hero', 'rare'].includes(u.slot)) {
        return u.slot;
    }
    const cf = state.roster.chaos_general_faction || 'mortal';
    const hasDoombullGen = state.roster.entries.some(e => {
        if (!e.is_general) return false;
        const d = state.army.units.find(x => x.id === e.unit_id);
        return d && (d.name_en || '').toLowerCase().includes('doombull');
    });
    const rn = (u.name_en || '').toLowerCase();
    const mortalCore = ['warriors of chaos', 'marauders of chaos', 'marauder horsemen', 'knights of chaos', 'chariot of chaos', 'warhounds of chaos'];
    const beastCore = ['beast herd', 'bestigor herd', 'warhounds of chaos', 'tuskgor chariot'];
    if (hasDoombullGen) beastCore.push('minotaurs');
    const daemonCore = ['bloodletters', 'plaguebearers', 'daemonettes', 'horrors', 'nurglings', 'flesh hounds', 'flamers', 'screamers', 'mounted daemonettes'];
    if (cf === 'mortal') return mortalCore.includes(rn) ? 'core' : 'special';
    if (cf === 'beast') return beastCore.includes(rn) ? 'core' : 'special';
    if (cf === 'daemon') return daemonCore.includes(rn) ? 'core' : 'special';
    return u.slot;
}

function renderCatalog() {
    const listEl = document.getElementById('catalogList');
    if (!state.army) return;

    const is40k = state.roster.game_system === 'w40k';
    const is40kV10 = is40k && getActiveEdition().profile_format === '40k_v10';
    const q = state.catalogSearch;
    const filter = state.catalogSlotFilter;
    const catKey = `${state.army.id}|${state.roster.edition_id}|${filter}|${q}`;
    const keepScroll = lastCatalogKey === catKey;
    const prevScroll = keepScroll ? listEl.scrollTop : 0;
    lastCatalogKey = catKey;

    const sourcePool = filter === 'mercenary'
        ? (state.mercenaries || [])
        : (q.length >= 2 && filter === 'all' ? [...state.army.units, ...(state.mercenaries || [])] : state.army.units);

    const catalogId = catalogEditionId(state);
    const units = sourcePool
        .filter(u => unitInEdition(u, catalogId, state.roster.edition_id))
        .map(u => unitForEdition(u, catalogId, state.roster.edition_id))
        .filter(u => {
        const effSlot = effectiveCatalogSlot(u);
        if (filter === 'mercenary') {
            if (u.is_special_character && !state.roster.allow_special_characters) return false;
        } else if (filter === 'special_char') {
            if (!u.is_special_character) return false;
        } else if (filter === 'all') {
            if (u.is_special_character && !state.roster.allow_special_characters) return false;
        } else {
            if (u.is_special_character) return false;
            if (effSlot !== filter) return false;
        }
        if (q) {
            const hay = `${u.name} ${u.name_en}`.toLowerCase();
            if (!hay.includes(q)) return false;
        }
        return true;
    });

    if (units.length === 0) {
        listEl.innerHTML = `<div class="empty-state">Aucune unité dans ce filtre. ${filter === 'mercenary' ? '(Cette armée interdit les Mercenaires.)' : (filter === 'special_char' ? '' : `(Activez « ${is40k ? 'Héros Épiques' : 'Perso. Spéciaux'} » pour voir les héros nommés.)`)}</div>`;
        return;
    }

    const mercBannerHtml = (!is40k && filter === 'rare' && (state.mercenaries || []).length > 0)
        ? `<div class="merc-shortcut-banner">
            <span>💰 <strong>${state.mercenaries.length} unités Mercenaires</strong> sont aussi recrutables en choix Rare.</span>
            <button type="button" class="btn btn-sm btn-gold" id="btnJumpMercTab">Voir les Mercenaires →</button>
        </div>`
        : '';

    listEl.innerHTML = mercBannerHtml + units.map(u => {
        const effSlot = effectiveCatalogSlot(u);
        const costStr = unitCostLabel(u);
        const p = u.profiles?.[0];
        const is2for1 = Object.values(u.slot_weights || {}).some(v => v === 0.5);
        const multiSlotBadge = formatSlotWeightsBadge(effSlot, u.slot_weights);

        let statsHtml = '';
        if (p) {
            if (is40kV10) {
                statsHtml = `<div class="mini-stats mini-stats-6">
                    <span><small>M</small><b>${escapeHtml(p.M_v10 || p.M)}</b></span>
                    <span><small>E</small><b>${escapeHtml(p.E_v10 || p.E)}</b></span>
                    <span><small>Svg</small><b>${escapeHtml((p.Svg_v10 || '-') + (p.Inv_v10 ? '/' + p.Inv_v10 + 'i' : ''))}</b></span>
                    <span><small>PV</small><b>${escapeHtml(p.PV_v10 || p.PV)}</b></span>
                    <span><small>Cd</small><b>${escapeHtml(p.Cd_v10 || p.Cd)}</b></span>
                    <span><small>CO</small><b>${escapeHtml(p.CO_v10 || '1')}</b></span>
                </div>`;
            } else {
                statsHtml = `<div class="mini-stats">
                    <span><small>M</small><b>${escapeHtml(p.M)}</b></span><span><small>CC</small><b>${escapeHtml(p.CC)}</b></span><span><small>CT</small><b>${escapeHtml(p.CT)}</b></span>
                    <span><small>F</small><b>${escapeHtml(p.F)}</b></span><span><small>E</small><b>${escapeHtml(p.E)}</b></span><span><small>PV</small><b>${escapeHtml(p.PV)}</b></span>
                    <span><small>I</small><b>${escapeHtml(p.I)}</b></span><span><small>A</small><b>${escapeHtml(p.A)}</b></span><span><small>Cd</small><b>${escapeHtml(p.Cd)}</b></span>
                </div>`;
            }
        }

        return `<div class="cat-unit-card slot-${effSlot}">
            <div class="cat-unit-top">
                <div>
                    <div class="cat-unit-name">${escapeHtml(u.name)}</div>
                </div>
                <div class="cat-unit-cost">${costStr}</div>
            </div>
            ${statsHtml}
            <div class="cat-unit-meta">
                <div class="tag-list">
                    <span class="mini-tag slot-${effSlot}">${slotLabelFr(effSlot)}</span>
                    ${u.is_mercenary ? `<span class="mini-tag warn">💰 ${u.is_regiment_of_renown ? 'Régiment de Renom' : 'Mercenaire'}</span>` : ''}
                    ${multiSlotBadge ? `<span class="mini-tag warn">${escapeHtml(multiSlotBadge)}</span>` : ''}
                    ${u.is_special_character ? `<span class="mini-tag warn">${is40k ? 'Héros Épique' : 'Perso. Spécial'}</span>` : ''}
                    ${u.max_per_army ? `<span class="mini-tag warn">0–${u.max_per_army}</span>` : ''}
                    ${is2for1 ? '<span class="mini-tag">2 pour 1</span>' : ''}
                    ${pointsSourceTag(pointsSource(u, getActiveEdition(), state.army.id))}
                    ${u.magic?.is_wizard ? `<span class="mini-tag">${is40k ? 'Psyker' : 'Sorcier Niv.' + u.magic.base_level}</span>` : ''}
                    ${!is40k && effSlot === 'core' && !u.counts_toward_core ? '<span class="mini-tag warn">Hors min. Base</span>' : ''}
                </div>
                <button type="button" class="btn-add-unit" data-add-unit="${escapeHtml(u.id)}">+ Ajouter</button>
            </div>
        </div>`;
    }).join('');

    if (keepScroll) listEl.scrollTop = prevScroll;

    listEl.querySelectorAll('[data-add-unit]').forEach(btn => {
        btn.addEventListener('click', () => addUnitToRoster(btn.dataset.addUnit));
    });
    document.getElementById('btnJumpMercTab')?.addEventListener('click', () => {
        document.getElementById('tabMercenaries')?.click();
    });
}

function addUnitToRoster(unitId) {
    const def = unitForEdition(state.army?.units?.find(u => u.id === unitId)
        || (state.mercenaries || []).find(u => u.id === unitId), catalogEditionId(state), state.roster.edition_id);
    if (!def) return;

    pushUndoSnapshot();
    const uid = 'u_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6);
    const hasGeneral = state.roster.entries.some(e => e.is_general);
    const autoGeneral = !hasGeneral && def.can_be_general && ['lord', 'hero', 'hq'].includes(def.slot);

    const includedCmds = (def.command_group || []).filter(c => c.included).map(c => c.id);

    const newEntry = {
        uid,
        unit_id: def.id,
        custom_name: '',
        size: def.min_size || 1,
        options: [],
        command: includedCmds,
        mount: null,
        wizard_level: def.magic?.is_wizard ? def.magic.base_level : 0,
        lore: (def.magic?.is_wizard && state.lores.length === 1) ? state.lores[0].name : '',
        is_general: autoGeneral,
        is_bsb: (state.army.id === 'bretonnia' && (def.name_en || '').toLowerCase().includes('battle standard')) ||
                (state.army.id === 'dogs_of_war' && (def.name_en || '').toLowerCase().includes('paymaster')) ||
                (state.army.id === 'tomb_kings' && (def.name_en || '').toLowerCase().includes('icon bearer')),
        magic_items: []
    };

    if (def.is_special_character && !state.roster.allow_special_characters) {
        state.roster.allow_special_characters = true;
        document.getElementById('allowSpecialChars').checked = true;
    }

    state.roster.entries.push(newEntry);
    state.selectedUid = uid;
    state.editorMagicCat = 'all';
    state.editorMagicSearch = '';
    evaluateNow();
    if (isMobileViewport()) {
        showToast(`${def.name} : ajouté à la liste`);
    }
}

function moveEntry(uid, delta) {
    const idx = state.roster.entries.findIndex(e => e.uid === uid);
    if (idx < 0) return;
    const targetIdx = idx + delta;
    if (targetIdx < 0 || targetIdx >= state.roster.entries.length) return;
    pushUndoSnapshot();
    const [item] = state.roster.entries.splice(idx, 1);
    state.roster.entries.splice(targetIdx, 0, item);
    evaluateNow();
}

function duplicateEntry(uid) {
    const src = state.roster.entries.find(e => e.uid === uid);
    if (!src) return;
    pushUndoSnapshot();
    const copy = JSON.parse(JSON.stringify(src));
    copy.uid = 'u_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6);
    copy.is_general = false;
    copy.is_bsb = false;
    copy.magic_items = (copy.magic_items || []).filter(iid => {
        const it = state.magicItems.find(x => x.id === iid);
        return it && it.multiple_allowed;
    });
    state.roster.entries.push(copy);
    state.selectedUid = copy.uid;
    evaluateNow();
}

function removeEntry(uid) {
    const removed = state.evaluation?.entries?.find(e => e.uid === uid);
    pushUndoSnapshot();
    state.roster.entries = state.roster.entries.filter(e => e.uid !== uid);
    if (state.selectedUid === uid) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    evaluateNow();
    showToast(`${removed?.custom_name || removed?.name || 'Unité'} : retiré de la liste`, false, { label: 'Annuler', onClick: performUndo });
}

function saveDraft() {
    try {
        localStorage.setItem(DRAFT_KEY, JSON.stringify(state.roster));
    } catch { /* ignore quota */ }
}

function scheduleEvaluate() {
    clearTimeout(evalTimer);
    evalTimer = setTimeout(evaluateNow, 90);
}

async function evaluateNow() {
    saveDraft();
    state.lastSnapshot = JSON.stringify(state.roster);
    const reqSeq = ++evalSeq;
    if (evalController) {
        try { evalController.abort(); } catch { /* ignore */ }
    }
    const controller = new AbortController();
    evalController = controller;

    if (isOffline()) {
        const known = await recallEvaluation(state.roster);
        if (reqSeq !== evalSeq) return;
        if (known) {
            showEvaluation(known);
            return;
        }
    }

    // Sans réponse au bout de ce délai, le réseau est considéré comme absent
    const timer = setTimeout(() => controller.abort(new DOMException('Délai dépassé', 'TimeoutError')), EVALUATION_TIMEOUT);
    try {
        const res = await apiPost('evaluate', state.roster, controller.signal);
        // Ignorer les réponses obsolètes si une nouvelle requête a été lancée entre-temps
        if (reqSeq !== evalSeq) return;

        showEvaluation(res.evaluation);
        rememberOpenRoster(state.roster, state.evaluation);
    } catch (err) {
        if (err.name === 'AbortError' || reqSeq !== evalSeq) return;
        if (!err.offline) {
            showToast(err.message, true);
            return;
        }
        const known = await recallEvaluation(state.roster);
        if (reqSeq !== evalSeq) return;
        if (known) {
            showEvaluation(known);
        } else if (lastEvaluated) {
            await backToLastEvaluated();
            showToast('Sans réseau, la liste ne peut pas être modifiée. Elle reste comme avant.', true);
        } else {
            showToast('Sans réseau, cette liste ne peut pas être affichée : elle n\'a pas encore été ouverte sur cet appareil.', true);
        }
    } finally {
        clearTimeout(timer);
    }
}

function showEvaluation(evaluation) {
    state.evaluation = evaluation;
    if (state.roster.army_id === 'forces_of_chaos' && evaluation.chaos_general_faction) {
        state.roster.chaos_general_faction = evaluation.chaos_general_faction;
        document.getElementById('chaosFactionSelect').value = evaluation.chaos_general_faction;
    }
    lastEvaluated = JSON.stringify(state.roster);
    renderCatalog();
    renderRibbon();
    renderRoster();
    renderEditor();
}

/** Annule un changement que le serveur n'a pas pu évaluer ; le nom et les notes saisis restent. */
async function backToLastEvaluated() {
    const failed = state.roster;
    state.roster = JSON.parse(lastEvaluated);
    if (failed.id === state.roster.id && failed.army_id === state.roster.army_id) {
        state.roster.name = failed.name;
        state.roster.notes = failed.notes;
    }
    if (state.undoStack[state.undoStack.length - 1] === lastEvaluated) state.undoStack.pop();
    if (!state.roster.entries.some(e => e.uid === state.selectedUid)) state.selectedUid = state.roster.entries[0]?.uid || null;
    document.querySelectorAll('.toast-action').forEach(b => b.closest('.toast').remove());
    updateUndoRedoButtons();
    syncGameSystemUi();
    syncConfigInputs();
    saveDraft();
    if (state.army?.id !== state.roster.army_id) await loadArmy(state.roster.army_id, false);
    showEvaluation(state.evaluation);
}

function renderRibbon() {
    const ev = state.evaluation;
    if (!ev) return;

    const lim = ev.limits;
    const ms = ev.magic_summary;
    const is40k = ev.game_system === 'w40k';
    const hasEntries = (ev.entry_count ?? ev.entries?.length ?? 0) > 0;

    document.getElementById('totalPointsDisplay').textContent = ev.total_points.toLocaleString('fr-FR');
    document.getElementById('limitPointsDisplay').textContent = lim.points_limit.toLocaleString('fr-FR');

    // Mise à jour barre compacte mobile
    const mobArmy = document.getElementById('mobileArmySummary');
    if (mobArmy) {
        mobArmy.textContent = `${state.army?.emblem || '⚔️'} ${state.army?.name || ''} • ${ev.edition_short || ''}`;
    }
    const mobPts = document.getElementById('mobilePtsSummary');
    if (mobPts) {
        mobPts.textContent = `${ev.total_points} / ${lim.points_limit} pts`;
        mobPts.classList.toggle('over', ev.points_remaining < 0);
    }
    const mobBadge = document.getElementById('mobileRosterCountBadge');
    if (mobBadge) {
        mobBadge.textContent = String(ev.entry_count ?? 0);
        mobBadge.classList.toggle('badge-ok', hasEntries && ev.valid);
        mobBadge.classList.toggle('badge-err', hasEntries && !ev.valid);
    }

    const remBadge = document.getElementById('remainingPointsBadge');
    const bar = document.getElementById('pointsBarFill');
    const pct = Math.min(100, Math.round((ev.total_points / Math.max(1, lim.points_limit)) * 100));
    bar.style.width = `${pct}%`;

    if (ev.points_remaining < 0) {
        remBadge.textContent = `+${Math.abs(ev.points_remaining)} pts en trop`;
        remBadge.classList.add('over');
        bar.classList.add('over');
    } else {
        remBadge.textContent = `${ev.points_remaining} restants`;
        remBadge.classList.remove('over');
        bar.classList.remove('over');
    }

    // Slots dynamiques selon la version (V6/V7 slots, V8/TOW %, 40K FOC, 40K V10)
    const slotsEl = document.getElementById('orgSlots');
    const ribbonSlots = ev.ribbon_slots || [];
    if (slotsEl && ribbonSlots.length > 0) {
        slotsEl.innerHTML = ribbonSlots.map(rs => `
            <div class="slot-pill ${rs.status || ''}" title="${escapeHtml(rs.title || rs.label)}">
                <span class="slot-label">${escapeHtml(rs.label)}</span>
                <strong class="slot-val">${escapeHtml(rs.value)}</strong>
            </div>
        `).join('');
    }

    // Magie / PU (WFB uniquement) + Figurines
    document.getElementById('pillCastDice')?.classList.toggle('hidden', is40k);
    document.getElementById('pillDispelDice')?.classList.toggle('hidden', is40k);
    document.getElementById('pillUnitStrength')?.classList.toggle('hidden', is40k);
    if (!is40k) {
        document.getElementById('castingDiceVal').textContent = ms.is_khemri_incantations ? 'Auto' : String(ms.total_casting_dice);
        document.getElementById('dispelDiceVal').textContent = String(ms.total_dispel_dice);
        document.getElementById('totalPuVal').textContent = String(ev.analytics?.total_unit_strength ?? 0);
    }
    document.getElementById('totalModelsVal').textContent = String(ev.total_models);

    const customTag = document.getElementById('customRulesIndicator');
    if (customTag) {
        customTag.classList.toggle('hidden', !ev.has_custom_rules);
    }

    const badge = document.getElementById('validationBadge');
    badge.className = 'status-badge';
    if (!hasEntries) {
        badge.classList.add('status-warn');
        badge.textContent = 'Liste vide';
    } else if (ev.valid) {
        badge.classList.add('status-ok');
        badge.textContent = `✓ Valide (${ev.edition_short || 'OK'})`;
    } else {
        badge.classList.add('status-err');
        badge.textContent = `✗ ${ev.errors.length} erreur${ev.errors.length > 1 ? 's' : ''}`;
    }

    document.getElementById('rosterFormatHint').textContent = lim.label;
}

function renderRoster() {
    const ev = state.evaluation;
    const valPanel = document.getElementById('validationPanel');
    const sectionsEl = document.getElementById('rosterSections');
    const statsEl = document.getElementById('rosterHeaderStats');
    if (!ev) return;

    const is40k = ev.game_system === 'w40k';
    const charCnt = ev.character_count ?? 0;
    const unitCnt = ev.unit_count ?? 0;
    const hasEntries = (ev.entry_count ?? ev.entries?.length ?? 0) > 0;
    statsEl.innerHTML = `<span class="mini-tag">${charCnt} ${is40k ? 'QG' : 'perso.'}</span> <span class="mini-tag">${unitCnt} unité${unitCnt > 1 ? 's' : ''}</span>`;

    let valHtml = '';
    if (ev.errors?.length > 0) {
        valHtml += `<div class="val-box err">
            <strong>⚠️ Règles ${escapeHtml(ev.edition_name || '')} non respectées (${ev.errors.length}) :</strong>
            <ul>${ev.errors.map(e => `<li>${escapeHtml(e)}</li>`).join('')}</ul>
        </div>`;
    }
    if (ev.catalog_notice) {
        valHtml += `<div class="val-box warn"><strong>📖 ${escapeHtml(ev.catalog_notice)}</strong></div>`;
    }
    if (ev.warnings?.length > 0 && hasEntries) {
        valHtml += `<div class="val-box warn">
            <strong>💡 Rappels tactiques :</strong>
            <ul>${ev.warnings.map(w => `<li>${escapeHtml(w)}</li>`).join('')}</ul>
        </div>`;
    }
    if (ev.valid && hasEntries) {
        valHtml += `<div class="val-box ok"><strong>✓ ${ev.catalog_notice ? 'La composition de votre liste est permise en' : 'Votre liste respecte intégralement les règles'} ${escapeHtml(ev.edition_name || '')}${ev.has_custom_rules ? ' (règles personnalisées)' : ''} !</strong></div>`;
    }
    valPanel.innerHTML = valHtml;

    if (ev.entries.length === 0) {
        lastRosterArmyId = state.roster.army_id;
        sectionsEl.innerHTML = `<div class="empty-roster">
            <div class="empty-icon">${escapeHtml(state.army?.emblem || '⚔️')}</div>
            <h3>Votre armée attend ses ordres</h3>
            <p>Ajoutez des unités depuis le catalogue ou cliquez sur <strong>🎲 Auto</strong> pour générer une liste valide.</p>
            <div class="empty-actions">
                <button type="button" class="btn btn-gold mobile-only-inline" id="btnEmptyGoCatalog">📖 Ouvrir le Catalogue</button>
                <button type="button" class="btn" id="btnEmptyAuto">🎲 Générer une liste</button>
            </div>
        </div>`;
        document.getElementById('btnEmptyGoCatalog')?.addEventListener('click', () => setMobileTab('catalog'));
        document.getElementById('btnEmptyAuto')?.addEventListener('click', () => document.getElementById('btnOpenGenerator').click());
        return;
    }

    const keepRosterScroll = lastRosterArmyId === state.roster.army_id;
    const prevRosterScroll = keepRosterScroll ? sectionsEl.scrollTop : 0;
    lastRosterArmyId = state.roster.army_id;

    const slotDefs = is40k ? [
        ['hq', 'QG / Personnages'],
        ['troops', 'Troupes / Ligne'],
        ['elites', 'Unités d\'Élite'],
        ['fast_attack', 'Attaque Rapide'],
        ['heavy_support', 'Soutien Lourd'],
        ['transport', 'Transports Assignés']
    ] : [
        ['lord', 'Seigneurs'],
        ['hero', 'Héros'],
        ['core', 'Unités de Base'],
        ['special', 'Unités Spéciales'],
        ['rare', 'Unités Rares']
    ];

    const bySlot = {};
    slotDefs.forEach(([k]) => { bySlot[k] = []; });
    ev.entries.forEach(e => {
        if (bySlot[e.slot]) bySlot[e.slot].push(e);
    });

    // La liste est redessinée à chaque action : on rend le focus au même bouton (navigation au clavier)
    const focused = sectionsEl.contains(document.activeElement) ? document.activeElement : null;
    const focusUid = focused?.closest('[data-select-uid]')?.dataset.selectUid;
    const focusClass = focused?.classList[focused.classList.length - 1];

    sectionsEl.innerHTML = slotDefs.map(([sk, label]) => {
        const list = bySlot[sk];
        if (!list.length) return '';
        const catPts = ev.category_points?.[sk] || 0;
        return `<div class="roster-section">
            <div class="roster-section-header slot-${sk}">
                <span>${label} (${list.length})</span>
                <span>${catPts} pts</span>
            </div>
            ${list.map(e => {
                const summaryParts = [];
                if (e.resolved_options?.length) summaryParts.push(e.resolved_options.map(o => o.name).join(', '));
                if (e.resolved_command?.length) summaryParts.push(e.resolved_command.map(c => c.name).join(', '));
                if (e.resolved_mount) summaryParts.push(`Monture : ${e.resolved_mount.name}`);
                if (e.resolved_magic_items?.length) summaryParts.push(`✨ ${e.resolved_magic_items.map(m => `${m.name} (${m.cost})`).join(', ')}`);
                const title = e.custom_name ? `${e.custom_name} (${e.name})` : e.name;
                const multiSlotBadge = formatSlotWeightsBadge(e.slot, e.slot_weights);
                return `<div class="roster-entry ${e.uid === state.selectedUid ? 'selected' : ''}" data-select-uid="${escapeHtml(e.uid)}">
                    <div class="roster-entry-top">
                        <div class="roster-entry-title">
                            <button type="button" class="entry-open" title="Modifier cette unité">${e.variable_size ? `${e.size}× ` : ''}${escapeHtml(title)}</button>
                            ${e.is_general ? `<span class="role-badge role-general">👑 ${is40k ? 'Seign. Guerre' : 'Général'}</span>` : ''}
                            ${e.is_bsb ? '<span class="role-badge role-bsb">🚩 Grande Bannière</span>' : ''}
                            ${e.wizard_level > 0 ? `<span class="role-badge role-wizard">✨ ${is40k ? 'Psyker' : 'Niv.' + e.wizard_level}${e.lore ? ' • ' + escapeHtml(e.lore) : ''}</span>` : ''}
                            ${e.costs.is_custom ? '<span class="mini-tag">✏️ Coût saisi</span>' : pointsSourceTag(e.points_source)}
                            ${e.is_mercenary ? '<span class="mini-tag warn">💰 Mercenaire</span>' : ''}
                            ${multiSlotBadge ? `<span class="mini-tag warn">${escapeHtml(multiSlotBadge)}</span>` : ''}
                        </div>
                        <div class="roster-entry-right">
                            <span class="roster-entry-pts">${e.costs.total} pts</span>
                            <button type="button" class="btn-icon btn-up-entry" data-uid="${escapeHtml(e.uid)}" title="Monter" aria-label="Monter">↑</button>
                            <button type="button" class="btn-icon btn-down-entry" data-uid="${escapeHtml(e.uid)}" title="Descendre" aria-label="Descendre">↓</button>
                            <button type="button" class="btn-icon btn-dup-entry" data-uid="${escapeHtml(e.uid)}" title="Dupliquer" aria-label="Dupliquer">⧉</button>
                            <button type="button" class="btn-icon btn-del-entry" data-uid="${escapeHtml(e.uid)}" title="Supprimer" aria-label="Supprimer">✕</button>
                        </div>
                    </div>
                    ${summaryParts.length > 0 ? `<div class="roster-entry-summary">${escapeHtml(summaryParts.join(' • '))}</div>` : ''}
                </div>`;
            }).join('')}
        </div>`;
    }).join('');

    if (keepRosterScroll) sectionsEl.scrollTop = prevRosterScroll;
    if (focusUid) {
        sectionsEl.querySelector(`[data-select-uid="${CSS.escape(focusUid)}"] .${focusClass}`)?.focus({ preventScroll: true });
    }

    sectionsEl.querySelectorAll('[data-select-uid]').forEach(el => {
        el.addEventListener('click', () => {
            state.selectedUid = el.dataset.selectUid;
            state.editorMagicCat = 'all';
            state.editorMagicSearch = '';
            renderRoster();
            renderEditor();
            if (isMobileViewport()) {
                setMobileTab('editor');
            } else {
                document.getElementById('editorPanel').scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        });
    });
    sectionsEl.querySelectorAll('.btn-up-entry').forEach(btn => {
        btn.addEventListener('click', evClick => { evClick.stopPropagation(); moveEntry(btn.dataset.uid, -1); });
    });
    sectionsEl.querySelectorAll('.btn-down-entry').forEach(btn => {
        btn.addEventListener('click', evClick => { evClick.stopPropagation(); moveEntry(btn.dataset.uid, 1); });
    });
    sectionsEl.querySelectorAll('.btn-dup-entry').forEach(btn => {
        btn.addEventListener('click', evClick => { evClick.stopPropagation(); duplicateEntry(btn.dataset.uid); });
    });
    sectionsEl.querySelectorAll('.btn-del-entry').forEach(btn => {
        btn.addEventListener('click', evClick => { evClick.stopPropagation(); removeEntry(btn.dataset.uid); });
    });
}

function renderEditor() {
    renderUnitEditor({
        state,
        onUpdateEntry: () => {
            if (state.lastSnapshot) pushUndoSnapshot(state.lastSnapshot);
            scheduleEvaluate();
        },
        onOpenLore: (loreName) => openGrimoireModal(getActiveRules(), state.lores, loreName)
    });
}

async function saveRosterToServer() {
    if (!state.user) {
        openAuthFlow(
            'login',
            'Connectez-vous ou créez un compte gratuit pour sauvegarder cette liste dans votre espace en ligne.',
            () => saveRosterToServer()
        );
        return;
    }
    try {
        const res = await apiPost('save_roster', state.roster);
        state.roster.id = res.roster.id;
        state.savedRosters = res.rosters || [];
        if (res.user) state.user = res.user;
        renderAccountBar();
        saveDraft();
        keepRostersOffline();
        showToast(`Liste « ${res.roster.name} » sauvegardée sur votre compte !`);
    } catch (err) {
        if (err.status === 401) {
            state.user = null;
            renderAccountBar();
            openAuthFlow('login', 'Votre session a expiré. Reconnectez-vous pour sauvegarder.', () => saveRosterToServer());
            return;
        }
        showToast(err.message, true);
    }
}

async function toggleRosterVisibility(id, isPublic) {
    try {
        const res = await apiPost('toggle_roster_visibility', { id, is_public: isPublic });
        state.savedRosters = res.rosters || [];
        showSavedRostersDialog();
        showToast(isPublic ? 'Liste rendue publique ! Vous pouvez copier son lien direct.' : 'Liste repassée en privé.');
    } catch (err) {
        showToast(err.message, true);
    }
}

async function copyRosterShareLink(id) {
    const url = `${window.location.origin}${window.location.pathname}?roster=${encodeURIComponent(id)}`;
    try {
        await navigator.clipboard.writeText(url);
        showToast('Lien de partage copié dans le presse-papiers !');
    } catch {
        window.prompt('Copiez ce lien de partage :', url);
    }
}

async function loadSavedRoster(id) {
    try {
        pushUndoSnapshot();
        const res = await readRoster(apiGet, id);
        applyLoadedRoster(res.roster, res.roster.id);
        syncGameSystemUi();
        await loadArmy(state.roster.army_id, true);
        await evaluateNow();
        if (isMobileViewport()) setMobileTab('roster');
        showToast(`Liste « ${res.roster.name} » chargée.`);
    } catch (err) {
        showToast(err.message, true);
    }
}

async function cloneSavedRoster(id) {
    try {
        pushUndoSnapshot();
        const res = await apiGet(`action=roster&id=${encodeURIComponent(id)}`);
        const r = { ...res.roster, name: `${res.roster.name} (Copie)` };
        applyLoadedRoster(r, null);
        syncGameSystemUi();
        await loadArmy(state.roster.army_id, true);
        await evaluateNow();
        showToast(`Copie de « ${res.roster.name} » prête à éditer !`);
    } catch (err) {
        showToast(err.message, true);
    }
}

async function deleteSavedRoster(id) {
    if (!confirm('Supprimer définitivement cette liste sauvegardée ?')) return;
    try {
        const res = await apiPost('delete_roster', { id });
        state.savedRosters = res.rosters || [];
        if (res.user) state.user = res.user;
        if (state.roster.id === id) state.roster.id = null;
        renderAccountBar();
        showSavedRostersDialog();
        showToast('Liste supprimée.');
    } catch (err) {
        showToast(err.message, true);
    }
}

async function importRosterJson(imported) {
    if (!imported || !imported.army_id) {
        showToast("Format JSON non reconnu (army_id manquant).", true);
        return;
    }
    const meta = state.armiesIndex.find(a => a.id === imported.army_id);
    if (!meta) {
        showToast('Import impossible : cette armée n\'existe pas sur le site.', true);
        return;
    }
    const system = meta.game_system || 'wfb';
    const knownEdition = state.editions.some(e => e.id === imported.edition_id && e.game_system === system);
    pushUndoSnapshot();
    applyLoadedRoster({ ...imported, game_system: system, edition_id: knownEdition ? imported.edition_id : '' }, null);
    syncGameSystemUi();
    await loadArmy(state.roster.army_id, true);
    await evaluateNow();
    showToast(`Liste « ${state.roster.name} » importée !`);
}

function openPrintSheet() {
    if (isOffline()) {
        showToast('Sans réseau, la fiche ne peut pas être préparée.', true);
        return;
    }
    document.getElementById('printPayloadInput').value = JSON.stringify(state.roster);
    document.getElementById('printForm').submit();
}

init();
