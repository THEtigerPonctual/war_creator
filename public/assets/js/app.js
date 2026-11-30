import { renderUnitEditor, escapeHtml, slotLabelFr, formatSlotWeightsBadge } from './unit_editor.js';
import {
    closeModal,
    showToast,
    openGrimoireModal,
    openMagicLibraryModal,
    openSavedRostersModal,
    openExportModal
} from './modals.js';
import {
    openAnalyticsModal,
    openGeneratorModal,
    openSimulatorModal,
    openBestiaryModal,
    openReferenceModal
} from './features.js';
import {
    openMagicAssistantModal,
    openVictoryPointsModal,
    openCombatResModal,
    openDeploymentModal,
    openUnitCardsModal,
    encodeShareCode,
    decodeShareCode
} from './battle_tools.js';
import {
    openAuthModal,
    openAccountModal
} from './auth_ui.js';

const DRAFT_KEY = 'war_creator_v6_draft';

const state = {
    user: null,
    csrfToken: null,
    allowRegistration: true,
    dbDriver: null,
    rules: null,
    armiesIndex: [],
    templates: [],
    bestiaryCache: null,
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
        army_id: 'empire',
        name: "Ost de l'Empire",
        mode: 'standard',
        points_limit: 2000,
        allow_special_characters: false,
        chaos_general_faction: 'mortal',
        notes: '',
        entries: []
    }
};

let evalTimer = null;
let lastCatalogKey = null;
let lastRosterArmyId = null;

function closeAllDropdowns() {
    document.querySelectorAll('.nav-dropdown.open').forEach(dd => {
        dd.classList.remove('open');
        dd.querySelector('.nav-dropdown-toggle')?.setAttribute('aria-expanded', 'false');
    });
}

async function apiGet(query) {
    const res = await fetch(`api.php?${query}`, {
        credentials: 'same-origin'
    });
    const data = await res.json();
    if (!res.ok || data.ok === false) {
        const err = new Error(data.error || 'Erreur serveur PHP');
        err.status = res.status;
        throw err;
    }
    return data;
}

async function apiPost(action, body) {
    const headers = { 'Content-Type': 'application/json' };
    if (state.csrfToken) {
        headers['X-CSRF-Token'] = state.csrfToken;
    }
    const res = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
        method: 'POST',
        credentials: 'same-origin',
        headers,
        body: JSON.stringify(body ?? {})
    });
    const data = await res.json();
    if (!res.ok || data.ok === false) {
        const err = new Error(data.error || 'Erreur serveur PHP');
        err.status = res.status;
        throw err;
    }
    return data;
}

function pushUndoSnapshot(explicitPrev = null) {
    const snap = explicitPrev ?? JSON.stringify(state.roster);
    if (state.undoStack[state.undoStack.length - 1] === snap) return;
    state.undoStack.push(snap);
    if (state.undoStack.length > 40) state.undoStack.shift();
    state.redoStack = [];
    updateUndoRedoButtons();
}

function updateUndoRedoButtons() {
    const u = document.getElementById('btnUndo');
    const r = document.getElementById('btnRedo');
    if (u) u.disabled = state.undoStack.length === 0;
    if (r) r.disabled = state.redoStack.length === 0;
}

async function performUndo() {
    if (state.undoStack.length === 0) return;
    state.redoStack.push(JSON.stringify(state.roster));
    const prev = JSON.parse(state.undoStack.pop());
    const armyChanged = prev.army_id !== state.roster.army_id;
    state.roster = prev;
    if (!state.roster.entries.some(e => e.uid === state.selectedUid)) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    updateUndoRedoButtons();
    if (armyChanged) await loadArmy(state.roster.army_id, true);
    else syncConfigInputs();
    await evaluateNow();
    showToast('Modification annulée.');
}

async function performRedo() {
    if (state.redoStack.length === 0) return;
    state.undoStack.push(JSON.stringify(state.roster));
    const next = JSON.parse(state.redoStack.pop());
    const armyChanged = next.army_id !== state.roster.army_id;
    state.roster = next;
    if (!state.roster.entries.some(e => e.uid === state.selectedUid)) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    updateUndoRedoButtons();
    if (armyChanged) await loadArmy(state.roster.army_id, true);
    else syncConfigInputs();
    await evaluateNow();
    showToast('Modification rétablie.');
}

async function ensureBestiary() {
    if (!state.bestiaryCache) {
        const res = await apiGet('action=bestiary');
        state.bestiaryCache = res.units || [];
    }
    return state.bestiaryCache;
}

async function init() {
    bindStaticEvents();
    try {
        const boot = await apiGet('action=bootstrap');
        state.user = boot.user || null;
        state.csrfToken = boot.csrf_token || null;
        state.allowRegistration = boot.allow_registration !== false;
        state.dbDriver = boot.db_driver || null;
        state.rules = boot.rules;
        state.armiesIndex = boot.armies || [];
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
                const r = res.roster;
                state.roster = {
                    id: r.is_owner ? r.id : null,
                    army_id: r.army_id,
                    name: r.name,
                    mode: r.mode || 'standard',
                    points_limit: r.points_limit || 2000,
                    allow_special_characters: !!r.allow_special_characters,
                    chaos_general_faction: r.chaos_general_faction || 'mortal',
                    notes: r.notes || '',
                    entries: r.entries || []
                };
                state.selectedUid = state.roster.entries[0]?.uid || null;
                loadedFromUrl = true;
                const byText = r.author_username && !r.is_owner ? ` (par ${r.author_username})` : '';
                showToast(`Liste « ${r.name} » chargée${byText}.`);
            } catch (urlErr) {
                showToast(urlErr.message, true);
            }
        }

        if (!loadedFromUrl) {
            const savedDraft = localStorage.getItem(DRAFT_KEY);
            if (savedDraft) {
                try {
                    const parsed = JSON.parse(savedDraft);
                    if (parsed && parsed.army_id && state.armiesIndex.some(a => a.id === parsed.army_id)) {
                        state.roster = { ...state.roster, ...parsed };
                    }
                } catch { /* ignore broken draft */ }
            }
        }

        syncConfigInputs();
        await loadArmy(state.roster.army_id, false);
        await evaluateNow();
    } catch (err) {
        showToast(err.message, true);
    }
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
        const countEl = document.getElementById('accountRosterCount');
        if (countEl) countEl.textContent = String(state.savedRosters.length ?? state.user.roster_count ?? 0);
    } else {
        btnAuth.classList.remove('hidden');
        ddAccount.classList.add('hidden');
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
            renderAccountBar();
            showToast(`Bienvenue, ${state.user.username} !`);
            if (afterAuthCallback) await afterAuthCallback();
        },
        onRegister: async ({ username, email, password }) => {
            const res = await apiPost('auth_register', { username, email, password });
            state.user = res.user;
            state.csrfToken = res.csrf_token || state.csrfToken;
            state.savedRosters = res.rosters || [];
            renderAccountBar();
            showToast(`Compte créé ! Bienvenue, ${state.user.username}.`);
            if (afterAuthCallback) await afterAuthCallback();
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
            renderAccountBar();
            showToast('Votre compte et vos listes ont été supprimés.');
        },
        onLogout: logoutUser
    });
}

function showSavedRostersDialog() {
    openSavedRostersModal(state.savedRosters, {
        user: state.user,
        onOpenAuth: (tab) => openAuthFlow(tab, '', () => openRostersManager()),
        onLoad: loadSavedRoster,
        onDuplicate: cloneSavedRoster,
        onToggleVisibility: toggleRosterVisibility,
        onCopyShareLink: copyRosterShareLink,
        onDelete: deleteSavedRoster,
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

function bindStaticEvents() {
    document.getElementById('btnCloseModal').addEventListener('click', closeModal);
    document.getElementById('modalBackdrop').addEventListener('click', e => {
        if (e.target.id === 'modalBackdrop') closeModal();
    });
    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            closeAllDropdowns();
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

    // Topbar dropdown menus
    document.querySelectorAll('.nav-dropdown').forEach(dd => {
        const toggle = dd.querySelector('.nav-dropdown-toggle');
        toggle?.addEventListener('click', e => {
            e.stopPropagation();
            const wasOpen = dd.classList.contains('open');
            closeAllDropdowns();
            if (!wasOpen) {
                dd.classList.add('open');
                toggle.setAttribute('aria-expanded', 'true');
            }
        });
        dd.querySelectorAll('.dropdown-item').forEach(item => {
            item.addEventListener('click', () => closeAllDropdowns());
        });
    });
    document.addEventListener('click', () => closeAllDropdowns());

    document.getElementById('btnUndo').addEventListener('click', performUndo);
    document.getElementById('btnRedo').addEventListener('click', performRedo);

    // Army switcher
    document.getElementById('armySelect').addEventListener('change', async e => {
        const nextArmyId = e.target.value;
        if (state.roster.entries.length > 0 && nextArmyId !== state.roster.army_id) {
            if (!confirm("Changer d'armée va vider la liste en cours. Continuer ?")) {
                e.target.value = state.roster.army_id;
                return;
            }
        }
        pushUndoSnapshot();
        const meta = state.armiesIndex.find(a => a.id === nextArmyId);
        state.roster.id = null;
        state.roster.army_id = nextArmyId;
        state.roster.name = meta ? `Ost — ${meta.name}` : 'Nouvelle armée';
        state.roster.notes = '';
        state.roster.entries = [];
        state.selectedUid = null;
        syncConfigInputs();
        await loadArmy(nextArmyId, false);
        await evaluateNow();
    });

    // Era 2003 filter
    document.getElementById('filterEra2003').addEventListener('change', e => {
        const only2003 = e.target.checked;
        const sel = document.getElementById('armySelect');
        const list = only2003 ? state.armiesIndex.filter(a => a.era_2003) : state.armiesIndex;
        const mainList = list.filter(a => !a.is_special_army);
        const specList = list.filter(a => a.is_special_army);
        let optHtml = '';
        if (mainList.length > 0) {
            optHtml += `<optgroup label="Livres d'Armée Officiels V6">${mainList.map(a =>
                `<option value="${escapeHtml(a.id)}">${escapeHtml(`${a.emblem} ${a.name} (${a.year})`)}</option>`
            ).join('')}</optgroup>`;
        }
        if (specList.length > 0) {
            optHtml += `<optgroup label="Armées Spéciales & Campagnes V6">${specList.map(a =>
                `<option value="${escapeHtml(a.id)}">${escapeHtml(`${a.emblem} ${a.name} (${a.year})`)}</option>`
            ).join('')}</optgroup>`;
        }
        sel.innerHTML = optHtml;
        if (list.some(a => a.id === state.roster.army_id)) {
            sel.value = state.roster.army_id;
        } else if (list.length > 0) {
            sel.value = list[0].id;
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
        } else if (state.roster.points_limit === 500) {
            state.roster.points_limit = 2000;
            document.getElementById('pointsLimitInput').value = '2000';
            updatePresetButtons(2000);
        }
        scheduleEvaluate();
    });

    document.getElementById('pointsLimitInput').addEventListener('change', e => {
        pushUndoSnapshot();
        const v = Math.max(100, parseInt(e.target.value, 10) || 2000);
        state.roster.points_limit = v;
        if (v > 500 && state.roster.mode === 'border_patrol') {
            state.roster.mode = 'standard';
            document.getElementById('modeSelect').value = 'standard';
        }
        updatePresetButtons(v);
        scheduleEvaluate();
    });

    document.querySelectorAll('.preset-btn').forEach(btn => {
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

    // 7 Feature Modals & Actions
    document.getElementById('btnOpenGenerator').addEventListener('click', () => {
        openGeneratorModal({
            state,
            onGenerate: async (style) => {
                try {
                    pushUndoSnapshot();
                    const res = await apiPost('generate', {
                        army_id: state.roster.army_id,
                        points_limit: state.roster.points_limit,
                        mode: state.roster.mode,
                        style
                    });
                    state.roster = res.roster;
                    state.selectedUid = state.roster.entries[0]?.uid || null;
                    syncConfigInputs();
                    await evaluateNow();
                    showToast(`Armée générée (${res.evaluation.total_points} pts) — ${res.evaluation.valid ? 'Valide V6 ✓' : 'À ajuster'}`);
                } catch (err) {
                    showToast(err.message, true);
                }
            },
            onLoadTemplate: async (tpl) => {
                pushUndoSnapshot();
                state.roster = JSON.parse(JSON.stringify(tpl.roster));
                state.roster.id = null;
                state.selectedUid = state.roster.entries[0]?.uid || null;
                await loadArmy(state.roster.army_id, true);
                await evaluateNow();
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

    document.getElementById('btnOpenCombatRes').addEventListener('click', () => {
        openCombatResModal();
    });

    document.getElementById('btnOpenMagicAssist').addEventListener('click', () => {
        openMagicAssistantModal(state);
    });

    document.getElementById('btnOpenDeployment').addEventListener('click', () => {
        openDeploymentModal(state, (planText) => {
            state.roster.notes = planText;
            document.getElementById('rosterNotesInput').value = planText;
            document.getElementById('rosterNotesBox').classList.remove('hidden');
            saveDraft();
        });
    });

    document.getElementById('btnOpenUnitCards').addEventListener('click', () => {
        openUnitCardsModal(state);
    });

    document.getElementById('btnOpenVictoryPts').addEventListener('click', () => {
        openVictoryPointsModal(state);
    });

    document.getElementById('btnOpenBestiary').addEventListener('click', () => {
        openBestiaryModal({ state, ensureBestiary });
    });

    document.getElementById('btnOpenReference').addEventListener('click', () => {
        openReferenceModal();
    });

    document.getElementById('btnOpenGrimoire').addEventListener('click', () => {
        openGrimoireModal(state.rules, state.lores);
    });

    document.getElementById('btnOpenMagicLib').addEventListener('click', () => {
        openMagicLibraryModal(state.army, state.magicItems);
    });

    document.getElementById('btnOpenRosters').addEventListener('click', openRostersManager);

    document.getElementById('btnSaveRoster').addEventListener('click', saveRosterToServer);

    document.getElementById('btnAuthTrigger')?.addEventListener('click', () => openAuthFlow('login'));
    document.getElementById('btnAccountRosters')?.addEventListener('click', openRostersManager);
    document.getElementById('btnAccountSettings')?.addEventListener('click', openAccountSettingsFlow);
    document.getElementById('btnAccountLogout')?.addEventListener('click', logoutUser);

    document.getElementById('btnExportModal').addEventListener('click', () => {
        openExportModal(
            state.roster,
            (fmt) => apiPost('export', { ...state.roster, format: fmt }),
            openPrintSheet,
            encodeShareCode
        );
    });

    document.getElementById('btnPrintSheet').addEventListener('click', openPrintSheet);
}

function syncConfigInputs() {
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
    const data = await apiGet(`action=army&id=${encodeURIComponent(armyId)}`);
    state.army = data.army;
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

    const mercTab = document.getElementById('tabMercenaries');
    if (mercTab) {
        mercTab.classList.toggle('hidden', state.mercenaries.length === 0);
        mercTab.textContent = `💰 Mercenaires (${state.mercenaries.length})`;
    }

    if (resetFilter || (state.catalogSlotFilter === 'mercenary' && state.mercenaries.length === 0)) {
        state.catalogSlotFilter = 'all';
        document.querySelectorAll('.cat-tab').forEach(t => t.classList.toggle('active', t.dataset.slot === 'all'));
    }
    syncConfigInputs();
    renderCatalog();
}

function effectiveCatalogSlot(u) {
    if (u.is_mercenary) return u.slot;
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

    const q = state.catalogSearch;
    const filter = state.catalogSlotFilter;
    const catKey = `${state.army.id}|${filter}|${q}`;
    const keepScroll = lastCatalogKey === catKey;
    const prevScroll = keepScroll ? listEl.scrollTop : 0;
    lastCatalogKey = catKey;

    const sourcePool = filter === 'mercenary'
        ? (state.mercenaries || [])
        : (q.length >= 2 && filter === 'all' ? [...state.army.units, ...(state.mercenaries || [])] : state.army.units);

    const units = sourcePool.filter(u => {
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
        listEl.innerHTML = `<div class="empty-state">Aucune unité dans ce filtre. ${filter === 'mercenary' ? '(La Bretonnie et certaines armées spéciales interdisent les Mercenaires.)' : (filter === 'special_char' ? '' : '(Activez « Perso. Spéciaux » pour voir les héros nommés.)')}</div>`;
        return;
    }

    const mercBannerHtml = (filter === 'rare' && (state.mercenaries || []).length > 0)
        ? `<div class="merc-shortcut-banner">
            <span>💰 <strong>${state.mercenaries.length} unités Mercenaires</strong> (Chiens de Guerre & Régiments de Renom) sont aussi recrutables en choix Rare V6.</span>
            <button type="button" class="btn btn-sm btn-gold" id="btnJumpMercTab">Voir les Mercenaires →</button>
        </div>`
        : '';

    listEl.innerHTML = mercBannerHtml + units.map(u => {
        const effSlot = effectiveCatalogSlot(u);
        const costStr = u.variable_size
            ? `${u.model_cost} pts/fig (${u.min_size}+)`
            : `${u.base_cost} pts`;
        const p = u.profiles?.[0];
        const is2for1 = Object.values(u.slot_weights || {}).some(v => v === 0.5);
        const multiSlotBadge = formatSlotWeightsBadge(effSlot, u.slot_weights);
        return `<div class="cat-unit-card slot-${effSlot}">
            <div class="cat-unit-top">
                <div>
                    <div class="cat-unit-name">${escapeHtml(u.name)}</div>
                </div>
                <div class="cat-unit-cost">${costStr}</div>
            </div>
            ${p ? `<div class="mini-stats">
                <span><small>M</small><b>${escapeHtml(p.M)}</b></span><span><small>CC</small><b>${escapeHtml(p.CC)}</b></span><span><small>CT</small><b>${escapeHtml(p.CT)}</b></span>
                <span><small>F</small><b>${escapeHtml(p.F)}</b></span><span><small>E</small><b>${escapeHtml(p.E)}</b></span><span><small>PV</small><b>${escapeHtml(p.PV)}</b></span>
                <span><small>I</small><b>${escapeHtml(p.I)}</b></span><span><small>A</small><b>${escapeHtml(p.A)}</b></span><span><small>Cd</small><b>${escapeHtml(p.Cd)}</b></span>
            </div>` : ''}
            <div class="cat-unit-meta">
                <div class="tag-list">
                    <span class="mini-tag slot-${effSlot}">${slotLabelFr(effSlot)}</span>
                    ${u.is_mercenary ? `<span class="mini-tag warn">💰 ${u.is_regiment_of_renown ? 'Régiment de Renom' : 'Mercenaire'}</span>` : ''}
                    ${multiSlotBadge ? `<span class="mini-tag warn">${escapeHtml(multiSlotBadge)}</span>` : ''}
                    ${u.is_special_character ? '<span class="mini-tag warn">Perso. Spécial</span>' : ''}
                    ${u.max_per_army ? `<span class="mini-tag warn">0–${u.max_per_army}</span>` : ''}
                    ${is2for1 ? '<span class="mini-tag">2 pour 1</span>' : ''}
                    ${u.magic?.is_wizard ? `<span class="mini-tag">Sorcier Niv.${u.magic.base_level}</span>` : ''}
                    ${effSlot === 'core' && !u.counts_toward_core ? '<span class="mini-tag warn">Hors min. Base</span>' : ''}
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
        const tab = document.getElementById('tabMercenaries');
        if (tab) tab.click();
    });
}

function addUnitToRoster(unitId) {
    const def = state.army?.units?.find(u => u.id === unitId)
        || (state.mercenaries || []).find(u => u.id === unitId);
    if (!def) return;

    pushUndoSnapshot();
    const uid = 'u_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 6);
    const hasGeneral = state.roster.entries.some(e => e.is_general);
    const autoGeneral = !hasGeneral && def.can_be_general && ['lord', 'hero'].includes(def.slot);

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
        is_bsb: (state.army.id === 'bretonnia' && def.name_en.toLowerCase().includes('battle standard')) ||
                (state.army.id === 'dogs_of_war' && def.name_en.toLowerCase().includes('paymaster')) ||
                (state.army.id === 'tomb_kings' && def.name_en.toLowerCase().includes('icon bearer')),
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
    pushUndoSnapshot();
    state.roster.entries = state.roster.entries.filter(e => e.uid !== uid);
    if (state.selectedUid === uid) {
        state.selectedUid = state.roster.entries[0]?.uid || null;
    }
    evaluateNow();
}

function saveDraft() {
    try {
        localStorage.setItem(DRAFT_KEY, JSON.stringify(state.roster));
    } catch { /* ignore quota */ }
}

function scheduleEvaluate() {
    clearTimeout(evalTimer);
    evalTimer = setTimeout(evaluateNow, 80);
}

async function evaluateNow() {
    saveDraft();
    state.lastSnapshot = JSON.stringify(state.roster);
    try {
        const res = await apiPost('evaluate', state.roster);
        state.evaluation = res.evaluation;
        if (state.roster.army_id === 'forces_of_chaos' && state.evaluation.chaos_general_faction) {
            state.roster.chaos_general_faction = state.evaluation.chaos_general_faction;
            document.getElementById('chaosFactionSelect').value = state.roster.chaos_general_faction;
        }
        renderCatalog();
        renderRibbon();
        renderRoster();
        renderEditor();
    } catch (err) {
        showToast(err.message, true);
    }
}

function renderRibbon() {
    const ev = state.evaluation;
    if (!ev) return;

    const lim = ev.limits;
    const slots = ev.slots;
    const ms = ev.magic_summary;

    document.getElementById('totalPointsDisplay').textContent = ev.total_points.toLocaleString('fr-FR');
    document.getElementById('limitPointsDisplay').textContent = lim.points_limit.toLocaleString('fr-FR');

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

    const setSlot = (elId, text, status) => {
        const el = document.getElementById(elId);
        el.querySelector('.slot-val').textContent = text;
        el.classList.remove('ok', 'err');
        if (status) el.classList.add(status);
    };

    const hasEntries = (ev.entry_count ?? ev.entries?.length ?? 0) > 0;
    setSlot('slotChars', `${slots.characters_total} / ${lim.max_characters}`,
        !hasEntries ? '' : (slots.characters_total >= 1 && slots.characters_total <= lim.max_characters ? 'ok' : 'err'));
    setSlot('slotLords', `${slots.lords} / ${lim.max_lords}`,
        !hasEntries ? '' : (slots.lords <= lim.max_lords ? 'ok' : 'err'));
    setSlot('slotCore', `${slots.core_counted} / ${lim.min_core}+`,
        !hasEntries ? '' : (slots.core_counted >= lim.min_core ? 'ok' : 'err'));
    setSlot('slotSpecial', `${slots.special} / ${lim.max_special}`,
        !hasEntries ? '' : (slots.special <= lim.max_special ? 'ok' : 'err'));
    setSlot('slotRare', `${slots.rare} / ${lim.max_rare}`,
        !hasEntries ? '' : (slots.rare <= lim.max_rare ? 'ok' : 'err'));

    document.getElementById('castingDiceVal').textContent = ms.is_khemri_incantations ? 'Auto' : String(ms.total_casting_dice);
    document.getElementById('dispelDiceVal').textContent = String(ms.total_dispel_dice);
    document.getElementById('totalPuVal').textContent = String(ev.analytics?.total_unit_strength ?? 0);
    document.getElementById('totalModelsVal').textContent = String(ev.total_models);

    const badge = document.getElementById('validationBadge');
    badge.className = 'status-badge';
    if (!hasEntries) {
        badge.classList.add('status-warn');
        badge.textContent = 'Liste vide';
    } else if (ev.valid) {
        badge.classList.add('status-ok');
        badge.textContent = '✓ Liste Valide V6';
    } else {
        badge.classList.add('status-err');
        badge.textContent = `✗ ${ev.errors.length} erreur${ev.errors.length > 1 ? 's' : ''} V6`;
    }

    document.getElementById('rosterFormatHint').textContent = lim.label;
}

function renderRoster() {
    const ev = state.evaluation;
    const valPanel = document.getElementById('validationPanel');
    const sectionsEl = document.getElementById('rosterSections');
    const statsEl = document.getElementById('rosterHeaderStats');

    if (!ev) return;

    const charCnt = ev.character_count ?? 0;
    const unitCnt = ev.unit_count ?? 0;
    const hasEntries = (ev.entry_count ?? ev.entries?.length ?? 0) > 0;
    statsEl.innerHTML = `<span class="mini-tag" title="Personnages (Seigneurs et Héros)">${charCnt} perso.</span> <span class="mini-tag" title="Unités hors personnages (Base, Spécial, Rare)">${unitCnt} unité${unitCnt > 1 ? 's' : ''}</span>`;

    let valHtml = '';
    if (ev.errors?.length > 0) {
        valHtml += `<div class="val-box err">
            <strong>⚠️ Règles V6 non respectées (${ev.errors.length}) :</strong>
            <ul>${ev.errors.map(e => `<li>${escapeHtml(e)}</li>`).join('')}</ul>
        </div>`;
    }
    if (ev.warnings?.length > 0 && hasEntries) {
        valHtml += `<div class="val-box warn">
            <strong>💡 Rappels tactiques V6 :</strong>
            <ul>${ev.warnings.map(w => `<li>${escapeHtml(w)}</li>`).join('')}</ul>
        </div>`;
    }
    if (ev.valid && hasEntries) {
        valHtml += `<div class="val-box ok"><strong>✓ Votre liste respecte intégralement les règles officielles Warhammer Battle V6 !</strong></div>`;
    }
    valPanel.innerHTML = valHtml;

    if (ev.entries.length === 0) {
        lastRosterArmyId = state.roster.army_id;
        sectionsEl.innerHTML = `<div class="empty-roster">
            <div class="empty-icon">${escapeHtml(state.army?.emblem || '⚔️')}</div>
            <h3>Votre ost attend ses ordres</h3>
            <p>Ajoutez des unités à gauche ou cliquez sur <strong>🎲 Armée Rapide</strong> pour générer une liste valide V6.</p>
        </div>`;
        return;
    }

    const keepRosterScroll = lastRosterArmyId === state.roster.army_id;
    const prevRosterScroll = keepRosterScroll ? sectionsEl.scrollTop : 0;
    lastRosterArmyId = state.roster.army_id;

    const slotDefs = [
        ['lord', 'Seigneurs'],
        ['hero', 'Héros'],
        ['core', 'Unités de Base'],
        ['special', 'Unités Spéciales'],
        ['rare', 'Unités Rares']
    ];

    const bySlot = { lord: [], hero: [], core: [], special: [], rare: [] };
    ev.entries.forEach(e => {
        if (bySlot[e.slot]) bySlot[e.slot].push(e);
    });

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
                            <span>${e.variable_size ? `${e.size}× ` : ''}${escapeHtml(title)}</span>
                            ${e.is_general ? '<span class="role-badge role-general">👑 Général</span>' : ''}
                            ${e.is_bsb ? '<span class="role-badge role-bsb">🚩 Grande Bannière</span>' : ''}
                            ${e.wizard_level > 0 ? `<span class="role-badge role-wizard">✨ Niv.${e.wizard_level}${e.lore ? ' • ' + escapeHtml(e.lore) : ''}</span>` : ''}
                            ${e.is_mercenary ? '<span class="mini-tag warn">💰 Mercenaire</span>' : ''}
                            ${multiSlotBadge ? `<span class="mini-tag warn">${escapeHtml(multiSlotBadge)}</span>` : ''}
                        </div>
                        <div class="roster-entry-right">
                            <span class="roster-entry-pts">${e.costs.total} pts</span>
                            <button type="button" class="btn-icon btn-up-entry" data-uid="${escapeHtml(e.uid)}" title="Monter">↑</button>
                            <button type="button" class="btn-icon btn-down-entry" data-uid="${escapeHtml(e.uid)}" title="Descendre">↓</button>
                            <button type="button" class="btn-icon btn-dup-entry" data-uid="${escapeHtml(e.uid)}" title="Dupliquer">⧉</button>
                            <button type="button" class="btn-icon btn-del-entry" data-uid="${escapeHtml(e.uid)}" title="Supprimer">✕</button>
                        </div>
                    </div>
                    ${summaryParts.length > 0 ? `<div class="roster-entry-summary">${escapeHtml(summaryParts.join(' • '))}</div>` : ''}
                </div>`;
            }).join('')}
        </div>`;
    }).join('');

    if (keepRosterScroll) sectionsEl.scrollTop = prevRosterScroll;

    sectionsEl.querySelectorAll('[data-select-uid]').forEach(el => {
        el.addEventListener('click', () => {
            state.selectedUid = el.dataset.selectUid;
            state.editorMagicCat = 'all';
            state.editorMagicSearch = '';
            renderRoster();
            renderEditor();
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
        onOpenLore: (loreName) => openGrimoireModal(state.rules, state.lores, loreName)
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
        showToast(`Liste « ${res.roster.name} » sauvegardée en ligne !`);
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
        const res = await apiGet(`action=roster&id=${encodeURIComponent(id)}`);
        const r = res.roster;
        state.roster = {
            id: r.id,
            army_id: r.army_id,
            name: r.name,
            mode: r.mode || 'standard',
            points_limit: r.points_limit || 2000,
            allow_special_characters: !!r.allow_special_characters,
            chaos_general_faction: r.chaos_general_faction || 'mortal',
            notes: r.notes || '',
            entries: r.entries || []
        };
        state.selectedUid = state.roster.entries[0]?.uid || null;
        await loadArmy(state.roster.army_id, true);
        await evaluateNow();
        showToast(`Liste « ${r.name} » chargée.`);
    } catch (err) {
        showToast(err.message, true);
    }
}

async function cloneSavedRoster(id) {
    try {
        pushUndoSnapshot();
        const res = await apiGet(`action=roster&id=${encodeURIComponent(id)}`);
        const r = res.roster;
        state.roster = {
            id: null,
            army_id: r.army_id,
            name: `${r.name} (Copie)`,
            mode: r.mode || 'standard',
            points_limit: r.points_limit || 2000,
            allow_special_characters: !!r.allow_special_characters,
            chaos_general_faction: r.chaos_general_faction || 'mortal',
            notes: r.notes || '',
            entries: r.entries || []
        };
        state.selectedUid = state.roster.entries[0]?.uid || null;
        await loadArmy(state.roster.army_id, true);
        await evaluateNow();
        showToast(`Copie de « ${r.name} » prête à éditer !`);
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
    pushUndoSnapshot();
    state.roster = {
        id: null,
        army_id: imported.army_id,
        name: imported.name || 'Liste importée',
        mode: imported.mode || 'standard',
        points_limit: imported.points_limit || 2000,
        allow_special_characters: !!imported.allow_special_characters,
        chaos_general_faction: imported.chaos_general_faction || 'mortal',
        notes: imported.notes || '',
        entries: imported.entries || []
    };
    state.selectedUid = state.roster.entries[0]?.uid || null;
    await loadArmy(state.roster.army_id, true);
    await evaluateNow();
    showToast(`Liste « ${state.roster.name} » importée !`);
}

function openPrintSheet() {
    document.getElementById('printPayloadInput').value = JSON.stringify(state.roster);
    document.getElementById('printForm').submit();
}

init();
