import { escapeHtml } from './unit_editor.js?v=9.6';

let modalOpener = null;

export function openModal(title, htmlContent, opts = {}) {
    document.getElementById('modalTitle').textContent = title;
    const body = document.getElementById('modalBody');
    body.innerHTML = htmlContent;
    body.scrollTop = 0;
    const dlg = document.querySelector('#modalBackdrop .modal-dialog');
    if (dlg) {
        dlg.classList.toggle('modal-wide', !!opts.wide);
        dlg.classList.toggle('modal-full', !!opts.full);
    }
    const backdrop = document.getElementById('modalBackdrop');
    if (backdrop.classList.contains('hidden')) modalOpener = document.activeElement;
    backdrop.classList.remove('hidden');
    document.body.classList.add('modal-open');
    if (dlg) {
        dlg.tabIndex = -1;
        dlg.focus({ preventScroll: true });
    }
}

export function closeModal() {
    const backdrop = document.getElementById('modalBackdrop');
    if (backdrop.classList.contains('hidden')) return;
    backdrop.classList.add('hidden');
    document.body.classList.remove('modal-open');
    if (modalOpener?.isConnected) modalOpener.focus({ preventScroll: true });
    modalOpener = null;
}

// Tab reste dans la fenêtre ouverte
document.addEventListener('keydown', e => {
    const backdrop = document.getElementById('modalBackdrop');
    if (e.key !== 'Tab' || !backdrop || backdrop.classList.contains('hidden')) return;
    const items = [...backdrop.querySelectorAll('button, a[href], input, select, textarea, summary')]
        .filter(el => !el.disabled && el.getClientRects().length > 0);
    if (!items.length) return;
    const first = items[0];
    const last = items[items.length - 1];
    const active = document.activeElement;
    if (e.shiftKey && (active === first || !items.includes(active))) {
        e.preventDefault();
        last.focus();
    } else if (!e.shiftKey && (active === last || !backdrop.contains(active))) {
        e.preventDefault();
        first.focus();
    }
});

/** Bandeau des outils fondés sur les tables de Battle V6, affiché quand la liste ouverte est d'une autre édition. */
export function battleV6Notice(state) {
    const ed = (state.editions || []).find(e => e.id === state.roster.edition_id);
    return !ed || ed.id === 'wfb_v6' ? ''
        : `<div class="val-box warn">⚠️ Cet outil applique les règles de Warhammer Battle V6, pas celles de ${escapeHtml(ed.name)}.</div>`;
}

/** @param action bouton facultatif dans la notification : { label, onClick } */
export function showToast(msg, isError = false, action = null) {
    const container = document.getElementById('toastContainer');
    const div = document.createElement('div');
    div.className = 'toast' + (isError ? ' error' : '');
    div.textContent = msg;
    if (action) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'toast-action';
        btn.textContent = action.label;
        btn.addEventListener('click', action.onClick);
        div.appendChild(btn);
    }
    div.addEventListener('click', () => div.remove());
    // Une seule notification d'information à la fois ; les erreurs restent visibles jusqu'à leur terme
    if (!isError) container.querySelectorAll('.toast:not(.error)').forEach(t => t.remove());
    container.appendChild(div);
    setTimeout(() => div.remove(), isError || action ? 6000 : 3200);
}

export function openGrimoireModal(rules, armyLores, highlightLoreName = '') {
    const allLores = rules?.lores_of_magic || [];
    const armyLoreIds = new Set((armyLores || []).map(l => l.id));

    const renderLores = (filterMode) => {
        const list = allLores.filter(l => {
            if (filterMode === 'army') return armyLoreIds.has(l.id);
            if (filterMode === 'core') return l.core;
            return true;
        });
        return `<div class="lore-grid">
            ${list.map(lore => `
                <div class="lore-card" style="${highlightLoreName && lore.name === highlightLoreName ? 'border-color:var(--gold);' : ''}">
                    <h4>${escapeHtml(lore.name)} ${lore.core ? '<span class="mini-tag">Livre de Règles</span>' : '<span class="mini-tag slot-rare">Domaine d\'Armée</span>'}</h4>
                    ${(lore.spells || []).map(sp => `
                        <div class="spell-item">
                            <strong>${escapeHtml(sp.name)}</strong>
                            <span>${escapeHtml(sp.description || '')}</span>
                        </div>
                    `).join('')}
                </div>
            `).join('')}
        </div>`;
    };

    const initialTab = armyLoreIds.size > 0 ? 'army' : 'core';
    openModal('📖 Grimoire des Domaines de Magie', `
        <div style="display:flex;gap:6px;margin-bottom:12px;flex-wrap:wrap;">
            <button type="button" class="btn btn-sm ${initialTab === 'army' ? 'btn-gold' : ''}" data-lore-tab="army">Domaines de mon armée (${armyLoreIds.size})</button>
            <button type="button" class="btn btn-sm ${initialTab === 'core' ? 'btn-gold' : ''}" data-lore-tab="core">8 Domaines du Livre de Règles</button>
            <button type="button" class="btn btn-sm" data-lore-tab="all">Tous les Domaines (${allLores.length})</button>
        </div>
        <div id="grimoireContent">${renderLores(initialTab)}</div>
    `, { wide: true });

    document.querySelectorAll('[data-lore-tab]').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-lore-tab]').forEach(b => b.classList.remove('btn-gold'));
            btn.classList.add('btn-gold');
            document.getElementById('grimoireContent').innerHTML = renderLores(btn.dataset.loreTab);
        });
    });
}

export function openMagicLibraryModal(army, magicItems) {
    const cats = [...new Set((magicItems || []).map(i => i.category))];
    const renderList = (cat, q) => {
        const filtered = (magicItems || []).filter(it => {
            if (cat !== 'all' && it.category !== cat) return false;
            if (q && !it.name.toLowerCase().includes(q) && !it.name_en.toLowerCase().includes(q) && !(it.description || '').toLowerCase().includes(q)) return false;
            return true;
        });
        if (!filtered.length) return `<p style="color:var(--text-muted);text-align:center;">Aucun objet trouvé.</p>`;
        return filtered.map(it => `
            <div class="saved-roster-row" style="flex-direction:column;align-items:stretch;gap:4px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
                    <div>
                        <strong>${escapeHtml(it.name)}</strong>
                        <span class="mini-tag" style="margin-left:6px;">${escapeHtml(it.category_fr)}</span>
                        ${it.common ? '<span class="mini-tag">Commun V6</span>' : ''}
                        ${it.multiple_allowed ? '<span class="mini-tag slot-core">Multiples autorisés</span>' : ''}
                    </div>
                    <strong style="color:var(--gold);white-space:nowrap;">${it.cost} pts</strong>
                </div>
                ${it.description ? `<div style="font-size:12px;color:var(--text-muted);">${escapeHtml(it.description)}</div>` : ''}
            </div>
        `).join('');
    };

    openModal(`✨ Objets Magiques — ${army?.name || ''}`, `
        <div style="display:flex;gap:8px;margin-bottom:12px;flex-wrap:wrap;">
            <input type="text" id="mlSearch" aria-label="Rechercher un objet" placeholder="Rechercher un objet ou effet..." style="flex:1;min-width:200px;background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:6px 10px;border-radius:6px;">
            <select id="mlCat" aria-label="Catégorie" style="background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:6px 10px;border-radius:6px;">
                <option value="all">Toutes les catégories (${magicItems.length})</option>
                ${cats.map(ck => {
                    const label = magicItems.find(x => x.category === ck)?.category_fr || ck;
                    return `<option value="${ck}">${escapeHtml(label)}</option>`;
                }).join('')}
            </select>
        </div>
        <div id="mlList">${renderList('all', '')}</div>
    `);

    const update = () => {
        const q = (document.getElementById('mlSearch')?.value || '').toLowerCase();
        const cat = document.getElementById('mlCat')?.value || 'all';
        document.getElementById('mlList').innerHTML = renderList(cat, q);
    };
    document.getElementById('mlSearch').addEventListener('input', update);
    document.getElementById('mlCat').addEventListener('change', update);
}

export function openSavedRostersModal(rosters, {
    editions = [],
    user = null,
    onOpenAuth,
    onLoad,
    onDelete,
    onDuplicate,
    onToggleVisibility,
    onCopyShareLink,
    onCompare,
    onImportJson,
    onImportShareCode
}) {
    const headerNote = user
        ? `Synchronisées sur le compte <strong>${escapeHtml(user.username)}</strong> (base de données en ligne)`
        : `Connectez-vous pour sauvegarder et retrouver vos listes depuis n'importe quel appareil.`;

    openModal('📂 Mes Listes d\'Armée Sauvegardées', `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;gap:8px;flex-wrap:wrap;">
            <span style="font-size:12px;color:var(--text-muted);">${headerNote}</span>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="btn btn-sm btn-ghost" id="btnCompareRosters">🆚 Comparer</button>
                <button type="button" class="btn btn-sm btn-gold" id="btnPasteShareCode">🔗 Importer Code Partage</button>
                <label class="btn btn-sm btn-accent" style="cursor:pointer;">
                    📥 Importer JSON
                    <input type="file" id="importJsonFile" accept=".json" class="hidden">
                </label>
            </div>
        </div>
        <div id="shareCodeImportBox" class="share-import-box hidden">
            <label for="shareCodeInput" style="font-size:11.5px;color:var(--gold);font-weight:700;">Collez votre code de partage War Creator (<code>WCV6:...</code>) :</label>
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <input type="text" id="shareCodeInput" placeholder="WCV6:eyJhIjoi..." style="flex:1;min-width:220px;padding:6px 9px;font-size:12px;">
                <button type="button" class="btn btn-sm btn-primary" id="btnConfirmShareCode">Charger</button>
                <button type="button" class="btn btn-sm btn-ghost" id="btnCancelShareCode">Annuler</button>
            </div>
        </div>
        <div id="savedRostersList">
            ${!user ? `
                <div class="auth-callout-box">
                    <div style="font-size:28px;margin-bottom:6px;">🛡️</div>
                    <h4 style="margin:0 0 6px;color:var(--gold-bright);">Espace personnel en ligne</h4>
                    <p style="margin:0 0 14px;color:var(--text-muted);font-size:12.5px;">
                        Créez un compte gratuit ou connectez-vous pour enregistrer vos listes d'armée en base de données, les gérer et les partager par lien direct.
                    </p>
                    <div style="display:flex;gap:8px;justify-content:center;flex-wrap:wrap;">
                        <button type="button" class="btn btn-gold" id="btnRostersLogin">👤 Se connecter</button>
                        <button type="button" class="btn btn-primary" id="btnRostersRegister">✨ Créer un compte</button>
                    </div>
                </div>
            ` : ((!rosters || rosters.length === 0) ? `
                <div class="empty-state">Aucune liste sauvegardée sur votre compte pour le moment. Cliquez sur <strong>💾 Sauvegarder</strong> pour enregistrer votre armée.</div>
            ` : rosters.map(r => {
                const edition = editions.find(e => e.id === (r.edition_id || 'wfb_v6'));
                const edLabel = edition ? edition.short_label.split(' • ')[0].replace(/^V/, 'Battle V') : r.edition_id;
                return `
                <div class="saved-roster-row">
                    <div>
                        <strong style="font-size:14px;">${escapeHtml(r.name)}</strong>
                        <span class="mini-tag ${r.game_system === 'w40k' ? 'slot-special' : 'slot-hero'}" style="margin-left:6px;">${escapeHtml(edLabel)}</span>
                        <span class="mini-tag ${r.valid ? 'slot-core' : 'slot-lord'}" style="margin-left:4px;">${r.valid ? '✓ Valide' : '✗ Incomplète'}</span>
                        <span class="mini-tag ${r.is_public ? 'vis-public' : 'vis-private'}" style="margin-left:4px;">${r.is_public ? '🌐 Publique' : '🔒 Privée'}</span>
                        <div style="font-size:11.5px;color:var(--text-muted);margin-top:2px;">
                            ${escapeHtml(r.army_name)} • <strong>${r.total_points} / ${r.points_limit} pts</strong> • ${r.character_count !== null && r.character_count !== undefined ? `${r.character_count} perso. • ` : ''}${r.unit_count} unité(s) • ${new Date(r.updated_at).toLocaleString('fr-FR')}
                        </div>
                    </div>
                    <div style="display:flex;gap:5px;flex-wrap:wrap;justify-content:flex-end;">
                        <button type="button" class="btn btn-sm btn-gold btn-load-roster" data-id="${escapeHtml(r.id)}">Charger</button>
                        ${onDuplicate ? `<button type="button" class="btn btn-sm btn-ghost btn-clone-roster" data-id="${escapeHtml(r.id)}" title="Dupliquer cette liste">⧉ Cloner</button>` : ''}
                        ${onToggleVisibility ? `<button type="button" class="btn btn-sm btn-ghost btn-vis-roster" data-id="${escapeHtml(r.id)}" data-public="${r.is_public ? '1' : '0'}" title="${r.is_public ? 'Rendre privée' : 'Rendre publique pour partager le lien'}">${r.is_public ? '🔒 Privée' : '🌐 Partager'}</button>` : ''}
                        ${(r.is_public && onCopyShareLink) ? `<button type="button" class="btn btn-sm btn-accent btn-link-roster" data-id="${escapeHtml(r.id)}" title="Copier le lien de partage direct">🔗 Lien</button>` : ''}
                        <button type="button" class="btn btn-sm btn-danger-outline btn-del-roster" data-id="${escapeHtml(r.id)}">Suppr.</button>
                    </div>
                </div>
            `;
            }).join(''))}
        </div>
    `);

    document.getElementById('btnRostersLogin')?.addEventListener('click', () => {
        if (onOpenAuth) onOpenAuth('login');
    });
    document.getElementById('btnRostersRegister')?.addEventListener('click', () => {
        if (onOpenAuth) onOpenAuth('register');
    });

    document.querySelectorAll('.btn-load-roster').forEach(btn => {
        btn.addEventListener('click', () => {
            onLoad(btn.dataset.id);
            closeModal();
        });
    });
    document.querySelectorAll('.btn-clone-roster').forEach(btn => {
        btn.addEventListener('click', () => {
            onDuplicate(btn.dataset.id);
            closeModal();
        });
    });
    document.querySelectorAll('.btn-vis-roster').forEach(btn => {
        btn.addEventListener('click', () => {
            const nextPublic = btn.dataset.public !== '1';
            onToggleVisibility(btn.dataset.id, nextPublic);
        });
    });
    document.querySelectorAll('.btn-link-roster').forEach(btn => {
        btn.addEventListener('click', () => onCopyShareLink(btn.dataset.id));
    });
    document.querySelectorAll('.btn-del-roster').forEach(btn => {
        btn.addEventListener('click', () => onDelete(btn.dataset.id));
    });
    document.getElementById('btnCompareRosters').addEventListener('click', onCompare);
    document.getElementById('btnPasteShareCode')?.addEventListener('click', () => {
        const box = document.getElementById('shareCodeImportBox');
        box?.classList.toggle('hidden');
        if (box && !box.classList.contains('hidden')) {
            document.getElementById('shareCodeInput')?.focus();
        }
    });
    document.getElementById('btnCancelShareCode')?.addEventListener('click', () => {
        document.getElementById('shareCodeImportBox')?.classList.add('hidden');
    });
    document.getElementById('btnConfirmShareCode')?.addEventListener('click', () => {
        const code = (document.getElementById('shareCodeInput')?.value || '').trim();
        if (!code || !onImportShareCode) {
            showToast('Veuillez coller un code de partage valide.', true);
            return;
        }
        try {
            onImportShareCode(code);
            closeModal();
        } catch {
            showToast('Code de partage invalide ou corrompu.', true);
        }
    });
    document.getElementById('importJsonFile').addEventListener('change', e => {
        const file = e.target.files?.[0];
        if (!file) return;
        const reader = new FileReader();
        reader.onload = () => {
            try {
                const parsed = JSON.parse(reader.result);
                onImportJson(parsed.roster || parsed);
                closeModal();
            } catch {
                showToast('Fichier JSON invalide.', true);
            }
        };
        reader.readAsText(file);
    });
}

export async function openExportModal(roster, fetchExport, encodeShareCodeFn = null) {
    openModal('📤 Exporter & Partager la Liste', `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
            <div style="display:flex;gap:6px;flex-wrap:wrap;">
                <button type="button" class="btn btn-sm btn-gold" data-exp-fmt="text">Texte clair</button>
                <button type="button" class="btn btn-sm" data-exp-fmt="bbcode">BBCode (Forum)</button>
                <button type="button" class="btn btn-sm" data-exp-fmt="json">JSON</button>
                ${encodeShareCodeFn ? `<button type="button" class="btn btn-sm" data-exp-fmt="sharecode">🔗 Code Partage</button>` : ''}
            </div>
            <div style="display:flex;gap:6px;">
                <button type="button" class="btn btn-sm btn-primary" id="btnCopyExport">📋 Copier</button>
                <button type="button" class="btn btn-sm btn-accent" id="btnDownloadExport">⬇️ Télécharger</button>
            </div>
        </div>
        <textarea class="export-textarea" id="exportOutput" aria-label="Liste exportée" readonly>Génération en cours...</textarea>
    `);

    let currentFormat = 'text';
    const loadFormat = async (fmt) => {
        currentFormat = fmt;
        const out = document.getElementById('exportOutput');
        if (fmt === 'sharecode' && encodeShareCodeFn) {
            out.value = encodeShareCodeFn(roster);
            return;
        }
        out.value = 'Génération...';
        const data = await fetchExport(fmt);
        out.value = data.content || '';
    };

    document.querySelectorAll('[data-exp-fmt]').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('[data-exp-fmt]').forEach(b => b.classList.remove('btn-gold'));
            btn.classList.add('btn-gold');
            loadFormat(btn.dataset.expFmt);
        });
    });

    document.getElementById('btnCopyExport').addEventListener('click', async () => {
        const text = document.getElementById('exportOutput').value;
        try {
            await navigator.clipboard.writeText(text);
            showToast('Liste copiée dans le presse-papiers !');
        } catch {
            document.getElementById('exportOutput').select();
            document.execCommand('copy');
            showToast('Liste copiée !');
        }
    });

    document.getElementById('btnDownloadExport').addEventListener('click', () => {
        const text = document.getElementById('exportOutput').value;
        const ext = currentFormat === 'json' ? 'json' : 'txt';
        const slug = (roster.name || 'armee_v6').toLowerCase().replace(/[^a-z0-9]+/g, '_');
        const blob = new Blob([text], { type: 'text/plain;charset=utf-8' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${slug}.${ext}`;
        a.click();
        URL.revokeObjectURL(url);
    });

    await loadFormat('text');
}
