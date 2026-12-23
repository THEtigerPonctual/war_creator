export function escapeHtml(str) {
    return String(str ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

let lastRenderedUid = null;

function currentEdition(state) {
    return (state.editions || []).find(e => e.id === state.roster.edition_id);
}

/** Édition dont on emprunte les points et profils. Identique à Repository::catalogEditionId(). */
export function catalogEditionId(state) {
    return currentEdition(state)?.catalog || state.roster.edition_id;
}

export function usesV10Profiles(state) {
    return currentEdition(state)?.profile_format === '40k_v10';
}

/** Unité jouable dans cette édition ? Doit rester identique à CostCalculator::unitInEdition(). */
export function unitInEdition(unit, catalogId, editionId = '') {
    return (!unit?.editions?.length || !catalogId || unit.editions.includes(catalogId))
        && !unit?.absent_editions?.includes(editionId);
}

/**
 * Adapte une unité à l'édition jouée : fiche du catalogue emprunté, puis points et profil
 * propres à cette édition quand le site les a.
 * Doit rester identique à CostCalculator::unitForEdition().
 */
export function unitForEdition(unit, catalogId, editionId = '') {
    const def = unitForCatalog(unit, catalogId);
    const own = unit?.by_edition?.[editionId];
    if (!own) return def;
    const merged = { ...def, cost_tiers: null, repeat: null, ...own };
    if (own.option_costs) {
        // Options et état-major dont le prix n'est pas connu dans cette édition : retirés
        merged.option_groups = (def.option_groups || []).map(g => ({
            ...g,
            options: g.options.filter(o => o.id in own.option_costs).map(o => {
                const [cost, perModel = 0] = [].concat(own.option_costs[o.id]);
                return { ...o, cost, cost_per_model: perModel };
            })
        })).filter(g => g.options.length > 0);
        merged.command_group = (def.command_group || []).filter(c => c.included).map(c => ({ ...c, cost: 0 }));
    }
    return merged;
}

/** Origine des points d'une unité. Doit rester identique à CostCalculator::pointsSource(). */
export function pointsSource(unit, edition, armyId) {
    const own = unit?.by_edition?.[edition?.id];
    if (own) return (own.sources ?? 1) >= 2 ? 'confirmed' : 'single';
    const bookOwner = unit?.is_mercenary ? 'dogs_of_war' : armyId;
    return !edition?.catalog_notice || edition.native_armies?.includes(bookOwner) ? 'native' : 'borrowed';
}

/** Étiquette des unités dont les points ne sont pas confirmés dans l'édition jouée. */
export function pointsSourceTag(source) {
    if (source === 'borrowed') return '<span class="mini-tag warn" title="Points et profil d\'une autre édition : vérifiez-les dans votre livre">📖 Emprunté</span>';
    if (source === 'single') return '<span class="mini-tag" title="Points trouvés dans une seule source">1 source</span>';
    return '';
}

/** Objets et Améliorations de l'armée, au prix de l'édition jouée. */
export function magicItemsForEdition(state) {
    const editionId = state.roster.edition_id;
    return (state.magicItems || [])
        .filter(it => !it.absent_editions?.includes(editionId))
        .map(it => ({ ...it, cost: it.cost_by_edition?.[editionId] ?? it.cost }));
}

/** Fiche du catalogue : codex en V4/V5, paliers de points et équipement gratuit en V10. */
function unitForCatalog(unit, editionId) {
    if (editionId === 'w40k_v4' && unit?.classic) return { ...unit, ...unit.classic };
    const tiers = unit?.points_v10 || [];
    if (editionId !== 'w40k_v10' || tiers.length === 0) return unit;
    return {
        ...unit,
        base_cost: tiers[0].cost,
        model_cost: 0,
        cost_tiers: tiers,
        min_size: unit.variable_size ? tiers[0].models : unit.min_size,
        max_size: unit.variable_size ? tiers[tiers.length - 1].models : unit.max_size,
        option_groups: (unit.option_groups || []).map(g => ({
            ...g,
            options: g.options.map(o => ({ ...o, cost: o.cost_v10 || 0, cost_per_model: 0 }))
        })),
        command_group: (unit.command_group || []).map(c => ({ ...c, cost: 0 })),
        magic: { ...unit.magic, level_upgrade_cost: 0 }
    };
}

/** Coût affiché d'une unité : paliers V10, points par figurine ou coût fixe. */
export function unitCostLabel(unit) {
    if (unit.cost_tiers && unit.variable_size) {
        return `${unit.cost_tiers.map(t => t.cost).join(' / ')} pts (${unit.cost_tiers.map(t => t.models).join(' / ')} fig.)`;
    }
    return unit.variable_size
        ? `${unit.base_cost ? `${unit.base_cost} + ` : ''}${unit.model_cost} pts/fig (${unit.min_size}+)`
        : `${unit.base_cost} pts`;
}

export function renderUnitEditor({ state, onUpdateEntry, onOpenLore }) {
    const titleEl = document.getElementById('editorTitle');
    const subEl = document.getElementById('editorSubtitle');
    const ptsEl = document.getElementById('editorTotalPts');
    const bodyEl = document.getElementById('editorBody');

    const entry = state.roster.entries.find(e => e.uid === state.selectedUid);
    if (!entry || !state.army) {
        lastRenderedUid = null;
        titleEl.textContent = "Éditeur d'Unité";
        subEl.textContent = "Sélectionnez une unité dans votre liste";
        ptsEl.classList.add('hidden');
        bodyEl.innerHTML = `<div class="empty-state"><p>Cliquez sur une unité de votre liste d'armée pour configurer son effectif, ses armes, son état-major, sa monture, sa magie et ses objets magiques.</p></div>`;
        return;
    }

    const sameEntry = lastRenderedUid === entry.uid;
    const prevBodyScroll = sameEntry ? bodyEl.scrollTop : 0;
    const prevPickerScroll = sameEntry ? (bodyEl.querySelector('.magic-item-picker')?.scrollTop ?? 0) : 0;
    // Préserver le focus & le curseur si l'utilisateur est en train de taper dans un champ de l'éditeur
    const activeEl = document.activeElement;
    const preserveFocusId = (sameEntry && activeEl && bodyEl.contains(activeEl) && ['edCustomName', 'edUnitSize', 'edMagicSearch'].includes(activeEl.id))
        ? activeEl.id
        : null;
    const preserveSelStart = (preserveFocusId && typeof activeEl.selectionStart === 'number') ? activeEl.selectionStart : null;
    const preserveSelEnd = (preserveFocusId && typeof activeEl.selectionEnd === 'number') ? activeEl.selectionEnd : null;
    lastRenderedUid = entry.uid;

    const def = unitForEdition(state.army.units.find(u => u.id === entry.unit_id)
        || (state.mercenaries || []).find(u => u.id === entry.unit_id), catalogEditionId(state), state.roster.edition_id);
    const evalEntry = state.evaluation?.entries?.find(e => e.uid === entry.uid);
    if (!def) return;

    const is40k = (state.roster.game_system === 'w40k') || (state.army.game_system === 'w40k');
    const is40kV10 = is40k && usesV10Profiles(state);
    const source = pointsSource(def, currentEdition(state), state.army.id);
    // Points retrouvés sans le profil : celui affiché reste emprunté
    const hasBorrowedProfile = source === 'borrowed'
        || (['single', 'confirmed'].includes(source) && !def.by_edition[state.roster.edition_id].profiles);

    titleEl.textContent = def.name;
    const effSlot = evalEntry?.slot || def.slot;
    const activeWeights = evalEntry?.slot_weights || def.slot_weights;
    const weightBadge = formatSlotWeightsBadge(effSlot, activeWeights);
    subEl.textContent = weightBadge
        ? `Choix : ${slotLabelFr(effSlot)} • ${weightBadge}`
        : `Choix : ${slotLabelFr(effSlot)}${['lord', 'hero'].includes(effSlot) ? ' (1 Perso.)' : ''}`;
    ptsEl.textContent = `${evalEntry ? evalEntry.costs.total : (def.base_cost + def.model_cost * entry.size)} pts`;
    ptsEl.classList.remove('hidden');

    // Collect profiles: base + selected champion + selected mount
    const allProfiles = [...(def.profiles || [])];
    const selectedCmdIds = new Set(entry.command || []);
    (def.command_group || []).forEach(c => {
        if (selectedCmdIds.has(c.id) && c.profiles?.length) {
            allProfiles.push(...c.profiles);
        }
    });
    const activeMount = (def.mounts || []).find(m => m.id === entry.mount);
    if (activeMount?.profiles?.length) {
        allProfiles.push(...activeMount.profiles);
    }

    const isChar = ['lord', 'hero', 'hq'].includes(def.slot);
    const hasStandard = (def.command_group || []).some(c =>
        selectedCmdIds.has(c.id) && /standard|étendard|banner|porte-enseigne/i.test((c.name_en || '') + ' ' + (c.name || ''))
    );

    // Count magic items taken on OTHER entries (for V6 uniqueness indicator)
    const takenElsewhere = new Set();
    state.roster.entries.forEach(other => {
        if (other.uid !== entry.uid) {
            (other.magic_items || []).forEach(iid => takenElsewhere.add(iid));
        }
    });

    const itemCountsOnSelf = {};
    (entry.magic_items || []).forEach(iid => {
        itemCountsOnSelf[iid] = (itemCountsOnSelf[iid] || 0) + 1;
    });

    let html = '';

    // 1. STATLINES TABLE (adapté à l'édition : WFB / 40K V4-V5 vs 40K V10)
    if (allProfiles.length > 0) {
        if (is40kV10) {
            html += `<div class="editor-block">
                <h4>${hasBorrowedProfile ? "Fiche technique d'une autre édition (V10)" : 'Fiche Technique 40K'}</h4>
                <div class="table-wrap">
                <table class="stat-table">
                    <thead>
                        <tr><th>Unité</th><th>M</th><th>E</th><th>Svg</th><th>PV</th><th>Cd</th><th>CO</th></tr>
                    </thead>
                    <tbody>
                        ${allProfiles.map(p => `
                            <tr>
                                <td><strong>${escapeHtml(p.name)}</strong></td>
                                <td>${escapeHtml(p.M_v10 || p.M)}</td>
                                <td>${escapeHtml(p.E_v10 || p.E)}</td>
                                <td>${escapeHtml((p.Svg_v10 || '-') + (p.Inv_v10 ? '/' + p.Inv_v10 + 'i' : ''))}</td>
                                <td>${escapeHtml(p.PV_v10 || p.PV)}</td>
                                <td>${escapeHtml(p.Cd_v10 || p.Cd)}</td>
                                <td>${escapeHtml(p.CO_v10 || '1')}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
                </div>
            </div>`;
        } else {
            const profHeading = hasBorrowedProfile ? "Profils d'une autre édition" : is40k ? 'Profils 40K' : 'Profils Officiels';
            html += `<div class="editor-block">
                <h4>${profHeading}</h4>
                <div class="table-wrap">
                <table class="stat-table">
                    <thead>
                        <tr><th>Nom</th><th>M</th><th>CC</th><th>CT</th><th>F</th><th>E</th><th>PV</th><th>I</th><th>A</th><th>Cd</th><th>Svg</th></tr>
                    </thead>
                    <tbody>
                        ${allProfiles.map(p => `
                            <tr>
                                <td><strong>${escapeHtml(p.name)}</strong></td>
                                <td>${escapeHtml(p.M)}</td>
                                <td>${escapeHtml(p.CC)}</td>
                                <td>${escapeHtml(p.CT)}</td>
                                <td>${escapeHtml(p.F)}</td>
                                <td>${escapeHtml(p.E)}</td>
                                <td>${escapeHtml(p.PV)}</td>
                                <td>${escapeHtml(p.I)}</td>
                                <td>${escapeHtml(p.A)}</td>
                                <td>${escapeHtml(p.Cd)}</td>
                                <td>${escapeHtml((p.Svg || '-') + (p.Inv ? '/' + p.Inv + 'i' : ''))}</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
                </div>
            </div>`;
        }
    }

    // 2. UNIT SIZE & CUSTOM NAME
    html += `<div class="editor-block">
        <h4>Effectif & Identification</h4>
        <div style="margin-bottom:8px;">
            <input type="text" id="edCustomName" aria-label="Nom personnalisé" value="${escapeHtml(entry.custom_name || '')}" placeholder="Nom personnalisé (ex: Garde du Comte)..." style="width:100%;">
        </div>
        ${def.variable_size ? `
            <div class="size-controls">
                <button type="button" class="btn btn-sm" data-size-delta="-5">-5</button>
                <button type="button" class="btn btn-sm" data-size-delta="-1">-1</button>
                <input type="number" id="edUnitSize" aria-label="Effectif" value="${escapeHtml(entry.size)}" min="${def.min_size}" max="${def.max_size}">
                <button type="button" class="btn btn-sm" data-size-delta="1">+1</button>
                <button type="button" class="btn btn-sm" data-size-delta="5">+5</button>
                <span style="font-size:11.5px;color:var(--text-muted);">${def.cost_tiers ? unitCostLabel(def) : `${def.base_cost ? `${def.base_cost} + ` : ''}${def.model_cost} pts/fig (${def.min_size}–${def.max_size})`}</span>
            </div>
        ` : `
            <div style="font-size:12px;color:var(--text-muted);">
                Coût de base : <strong style="color:var(--gold);">${def.base_cost} pts</strong> (${def.min_size} figurine${def.min_size > 1 ? 's' : ''})
            </div>
        `}
        ${def.repeat ? `<p style="font-size:11.5px;color:var(--text-muted);margin:6px 0 0;">+${def.repeat.add} pts par exemplaire à partir du ${def.repeat.from}e.</p>` : ''}
        ${pointsSourceTag(source) ? `<p style="margin:6px 0 0;">${pointsSourceTag(source)}</p>` : ''}
    </div>`;

    // Coût du livre : pour les éditions qui empruntent leurs points, ou si un coût est déjà saisi
    const hasCustomCost = Number.isFinite(entry.custom_cost);
    if (hasCustomCost || currentEdition(state)?.catalog_notice) {
        html += `<div class="editor-block">
            <h4>Coût d'après votre livre</h4>
            <div class="size-controls">
                <input type="number" id="edCustomCost" min="0" max="99999" value="${hasCustomCost ? entry.custom_cost : ''}" placeholder="${evalEntry?.costs.catalog_total ?? ''}" aria-label="Coût total de l'unité en points">
                <span style="font-size:11.5px;color:var(--text-muted);">pts pour toute l'unité, options comprises</span>
                ${hasCustomCost ? '<button type="button" class="btn btn-sm" id="btnClearCustomCost">Effacer</button>' : ''}
            </div>
            ${hasCustomCost ? `<p style="font-size:11.5px;color:var(--text-muted);margin:6px 0 0;">Calcul du site : ${evalEntry?.costs.catalog_total ?? '-'} pts. Corrigez votre coût si vous changez l'effectif ou les options.</p>` : ''}
        </div>`;
    }

    // 3. CHARACTER ROLES (GENERAL / BSB)
    if (isChar && (def.can_be_general || def.can_be_bsb)) {
        html += `<div class="editor-block">
            <h4>Rôle dans l'Armée</h4>
            ${def.can_be_general ? `
                <div class="opt-row">
                    <label>
                        <input type="checkbox" id="edIsGeneral" ${entry.is_general ? 'checked' : ''}>
                        <span>👑 Désigner comme <strong>${is40k ? 'Seigneur de Guerre' : "Général de l'Armée"}</strong></span>
                    </label>
                    <span class="opt-cost">Gratuit</span>
                </div>
            ` : ''}
            ${def.can_be_bsb ? `
                <div class="opt-row">
                    <label>
                        <input type="checkbox" id="edIsBsb" ${entry.is_bsb ? 'checked' : ''}>
                        <span>🚩 <strong>Porteur de la Grande Bannière</strong></span>
                    </label>
                    <span class="opt-cost">${def.bsb_cost > 0 ? `+${def.bsb_cost} pts` : 'Inclus'}</span>
                </div>
            ` : ''}
        </div>`;
    }

    // 4. MAGIC LEVEL & LORE (incluant Sorciers dynamiques : Hamadryade Niv. 1, Marque de Tzeentch, Prince Démon)
    const isDynamicWizard = !def.magic?.is_wizard && !!evalEntry?.is_wizard;
    if (def.magic?.is_wizard || isDynamicWizard) {
        const lores = state.lores || [];
        let levelHtml = '';
        if (def.magic?.is_wizard) {
            const curLvl = entry.wizard_level || def.magic.base_level;
            const levels = [];
            for (let l = def.magic.base_level; l <= def.magic.max_level; l++) {
                const extraCost = (l - def.magic.base_level) * (def.magic.level_upgrade_cost ?? 35);
                levels.push(`<option value="${l}" ${curLvl === l ? 'selected' : ''}>Sorcier Niveau ${l} ${extraCost > 0 ? `(+${extraCost} pts)` : '(base)'}</option>`);
            }
            levelHtml = `<select id="edWizardLevel" aria-label="Niveau de magie">${levels.join('')}</select>`;
        } else {
            levelHtml = `<div style="font-size:12px;color:var(--gold);font-weight:600;">Sorcier Niveau ${evalEntry.wizard_level} (+${evalEntry.casting_dice}D Pouvoir / +${evalEntry.dispel_dice}D Dissip.)</div>`;
        }
        html += `<div class="editor-block">
            <h4>Magie & Domaine <button type="button" class="btn btn-sm btn-ghost" id="btnViewSelectedLore">📖 Sorts</button></h4>
            <div style="display:flex;flex-direction:column;gap:7px;">
                ${levelHtml}
                ${lores.length > 0 ? `
                    <select id="edWizardLore" aria-label="Domaine de magie">
                        <option value="">— Choisir un Domaine de Magie —</option>
                        ${lores.map(l => `<option value="${escapeHtml(l.name)}" ${entry.lore === l.name ? 'selected' : ''}>${escapeHtml(l.name)}</option>`).join('')}
                    </select>
                ` : ''}
            </div>
        </div>`;
    }

    // 5. DEFAULT EQUIPMENT
    if (def.default_equipment?.length > 0) {
        html += `<div class="editor-block">
            <h4>Équipement de base inclus</h4>
            <div class="eq-pills">
                ${def.default_equipment.map(eq => `<span class="eq-pill">${escapeHtml(eq)}</span>`).join('')}
            </div>
        </div>`;
    }

    // 6. OPTION GROUPS (WEAPONS, ARMOUR, UPGRADES)
    const selectedOpts = new Set(entry.options || []);
    (def.option_groups || []).forEach((grp, gIdx) => {
        const isRadio = grp.max === 1 && grp.options.length > 1;
        const maxHint = (grp.max > 0 && grp.max < 99 && grp.options.length > 1)
            ? `<span style="font-size:12px;color:var(--text-muted);">Max ${grp.max}</span>`
            : '';
        html += `<div class="editor-block">
            <h4>${escapeHtml(grp.name)} ${maxHint}</h4>
            ${isRadio ? `
                <div class="opt-row">
                    <label>
                        <input type="radio" name="opt_grp_${gIdx}" class="ed-opt-radio" data-group="${gIdx}" value="" ${grp.options.every(o => !selectedOpts.has(o.id)) ? 'checked' : ''}>
                        <span style="color:var(--text-muted);">Aucune option</span>
                    </label>
                    <span class="opt-cost">0 pts</span>
                </div>
            ` : ''}
            ${grp.options.map(opt => {
                const checked = selectedOpts.has(opt.id);
                const costLabel = opt.cost_per_model > 0
                    ? `+${opt.cost_per_model} pts/fig (${opt.cost_per_model * entry.size} pts)`
                    : (opt.cost ? `${opt.cost > 0 ? '+' : ''}${opt.cost} pts` : 'Gratuit');
                if (isRadio) {
                    return `<div class="opt-row">
                        <label>
                            <input type="radio" name="opt_grp_${gIdx}" class="ed-opt-radio" data-group="${gIdx}" value="${escapeHtml(opt.id)}" ${checked ? 'checked' : ''}>
                            <span>${escapeHtml(opt.name)}</span>
                        </label>
                        <span class="opt-cost">${costLabel}</span>
                    </div>`;
                }
                return `<div class="opt-row">
                    <label>
                        <input type="checkbox" class="ed-opt-check" value="${escapeHtml(opt.id)}" ${checked ? 'checked' : ''}>
                        <span>${escapeHtml(opt.name)}</span>
                    </label>
                    <span class="opt-cost">${costLabel}</span>
                </div>`;
            }).join('')}
        </div>`;
    });

    // 7. COMMAND GROUP
    if (def.command_group?.length > 0) {
        html += `<div class="editor-block">
            <h4>État-major</h4>
            ${def.command_group.map(cmd => `
                <div class="opt-row">
                    <label>
                        <input type="checkbox" class="ed-cmd-check" value="${escapeHtml(cmd.id)}" ${selectedCmdIds.has(cmd.id) ? 'checked' : ''}>
                        <span>${escapeHtml(cmd.name)}</span>
                    </label>
                    <span class="opt-cost">${cmd.cost > 0 ? `+${cmd.cost} pts` : 'Inclus'}</span>
                </div>
            `).join('')}
        </div>`;
    }

    // 8. MOUNTS (avec étiquettes exactes de choix supplémentaires V6 !)
    if (def.mounts?.length > 0) {
        const mountSlotHint = (m) => {
            const mn = ((m.name_en || '') + ' ' + (m.name || '')).toLowerCase();
            if ((mn.includes('dragon') && !mn.includes('dragon ogre') && !mn.includes('sea dragon')) || mn.includes('carnosaur') || mn.includes('carnosaure')) {
                return ' • +1 choix Héros';
            }
            if (mn.includes('anvil of doom') || mn.includes('enclume du destin')) {
                return state.army.id === 'dwarfs_2006' ? ' • +1 choix Héros' : ' • +1 choix Rare';
            }
            if (state.army.id === 'orcs_and_goblins' && (mn.includes('chariot') || mn.includes('char'))) {
                return ' • +1 choix Spécial';
            }
            if (state.army.id === 'lizardmen' && (mn.includes('stegadon') || mn.includes('stégadon'))) {
                return ' • +1 choix Rare';
            }
            return '';
        };
        html += `<div class="editor-block">
            <h4>Monture</h4>
            <select id="edMountSelect" aria-label="Monture" style="width:100%;">
                <option value="">À pied (aucune monture)</option>
                ${def.mounts.map(m => `
                    <option value="${escapeHtml(m.id)}" ${entry.mount === m.id ? 'selected' : ''}>
                        ${escapeHtml(m.name)} (+${m.cost} pts${mountSlotHint(m)})
                    </option>
                `).join('')}
            </select>
        </div>`;
    }

    // 9. MAGIC ITEMS / RUNES / MAGIC BANNER / ENGINEERING RUNES
    const isDwarf = state.army.id === 'dwarfs_2001' || state.army.id === 'dwarfs_2006';
    const canTakeCharItems = isChar && !def.is_special_character && (def.magic_allowance > 0 || entry.is_bsb);
    const canTakeWarMachineRunes = !isChar && (def.allowed_magic_categories || []).includes('runes_engineering');
    const canTakeUnitBanner = !isChar && !canTakeWarMachineRunes && def.unit_banner_allowance > 0 && hasStandard;

    if (canTakeCharItems || canTakeUnitBanner || canTakeWarMachineRunes) {
        const allItems = magicItemsForEdition(state);
        let eligibleItems = [];
        let budgetText = '';
        let spent = evalEntry?.costs?.magic_items || 0;
        let isOver = false;

        if (canTakeWarMachineRunes) {
            eligibleItems = allItems.filter(it => it.category === 'runes_engineering');
            budgetText = `Runes d'Ingénierie (max 3 runes) : ${spent} / ${def.magic_allowance} pts`;
            isOver = spent > def.magic_allowance;
        } else if (canTakeUnitBanner) {
            eligibleItems = allItems.filter(it => (it.category === 'banners' || it.category === 'runes_banners') && it.cost <= def.unit_banner_allowance);
            budgetText = `${isDwarf ? 'Étendard Runique (max 3 runes)' : "Bannière d'unité"} : ${spent} / ${def.unit_banner_allowance} pts`;
            isOver = spent > def.unit_banner_allowance;
        } else {
            const allowedCats = new Set(def.allowed_magic_categories || []);
            if (entry.is_bsb) allowedCats.add(isDwarf ? 'runes_banners' : 'banners');
            const rnLow = (def.name_en || '').toLowerCase();
            // Filtrage strict V6 côté éditeur (aussi vérifié côté serveur PHP)
            if (state.army.id === 'wood_elves' && (rnLow.includes('branchwraith') || rnLow.includes('treeman ancient'))) {
                allowedCats.clear();
                allowedCats.add('spites');
            }
            const isWiz = !!def.magic?.is_wizard || !!evalEntry?.is_wizard;
            const isWarlock = state.army.id === 'skaven' && rnLow.includes('warlock');
            if (isWiz && !allowedCats.has('arcane') && state.army.id === 'forces_of_chaos' && !rnLow.includes('daemon') && !rnLow.includes('demon')) {
                allowedCats.add('arcane');
            }
            if (!isWiz && !isWarlock) {
                allowedCats.delete('arcane');
            }
            const canWizWearArmour = (state.army.id === 'forces_of_chaos') || (state.army.id === 'vampire_counts' && rnLow.includes('vampire'));
            const hasBsbBanner = entry.is_bsb && (entry.magic_items || []).some(iid => {
                const found = allItems.find(x => x.id === iid);
                return found && (found.category === 'banners' || found.category === 'runes_banners');
            });
            eligibleItems = allItems.filter(it => {
                if (!allowedCats.has(it.category)) return false;
                if (isWiz && it.category === 'armour' && !canWizWearArmour && !(it.name_en || '').toLowerCase().includes('tarnus')) {
                    return false;
                }
                return true;
            });
            if (hasBsbBanner) {
                budgetText = `Grande Bannière ${isDwarf ? 'Runique' : 'Magique'} : ${spent} pts (sans plafond — aucun autre objet)`;
            } else if (is40k) {
                budgetText = is40kV10
                    ? `Amélioration V10 (max 1 / Personnage, max 3 / armée) : ${spent} pts`
                    : `Budget Reliques & Équipements : ${spent} / ${def.magic_allowance} pts`;
                isOver = !is40kV10 && spent > def.magic_allowance;
            } else {
                budgetText = `Budget ${isDwarf ? 'Objets Runiques' : 'Objets Magiques'} : ${spent} / ${def.magic_allowance} pts`;
                isOver = spent > def.magic_allowance;
            }
        }

        const catFilter = state.editorMagicCat || 'all';
        const searchQ = (state.editorMagicSearch || '').toLowerCase();
        const catsAvailable = [...new Set(eligibleItems.map(i => i.category))];
        const filteredItems = eligibleItems.filter(it => {
            if (catFilter !== 'all' && it.category !== catFilter) return false;
            if (searchQ && !it.name.toLowerCase().includes(searchQ) && !it.name_en.toLowerCase().includes(searchQ) && !(it.description || '').toLowerCase().includes(searchQ)) return false;
            return true;
        });

        html += `<div class="editor-block">
            <h4>✨ ${is40k ? 'Améliorations & Reliques' : (canTakeWarMachineRunes ? "Runes d'Ingénierie" : (canTakeUnitBanner ? (isDwarf ? 'Étendard Runique' : 'Bannière Magique') : (isDwarf ? 'Objets Runiques' : 'Objets Magiques / Pouvoirs')))}</h4>
            <div class="magic-budget-bar ${isOver ? 'over' : ''}">
                <span>${escapeHtml(budgetText)}</span>
            </div>
            <div style="display:flex;gap:6px;margin-bottom:7px;">
                <input type="text" id="edMagicSearch" aria-label="Filtrer les objets" value="${escapeHtml(state.editorMagicSearch || '')}" placeholder="Filtrer objets..." style="flex:1;padding:4px 7px;font-size:11.5px;">
                ${catsAvailable.length > 1 ? `
                    <select id="edMagicCat" aria-label="Catégorie d'objets" style="padding:4px 6px;font-size:11.5px;">
                        <option value="all">Toutes cat.</option>
                        ${catsAvailable.map(ck => {
                            const label = eligibleItems.find(x => x.category === ck)?.category_fr || ck;
                            return `<option value="${ck}" ${catFilter === ck ? 'selected' : ''}>${escapeHtml(label)}</option>`;
                        }).join('')}
                    </select>
                ` : ''}
            </div>
            <div class="magic-item-picker">
                ${filteredItems.length === 0 ? `<div style="padding:10px;text-align:center;color:var(--text-muted);font-size:11.5px;">Aucun objet dans ce filtre.</div>` : filteredItems.map(it => {
                    const qty = itemCountsOnSelf[it.id] || 0;
                    const isSharedHonour = state.army.id === 'high_elves' && it.category === 'honours' && it.id !== 'high_elves_honours_pure_of_heart';
                    const uniqueBlocked = !it.multiple_allowed && !isSharedHonour && takenElsewhere.has(it.id);
                    return `<div class="magic-item-row ${uniqueBlocked ? 'taken-elsewhere' : ''}">
                        <div class="magic-item-top">
                            ${it.multiple_allowed ? `
                                <div style="display:flex;align-items:center;gap:5px;flex:1;">
                                    <button type="button" class="btn btn-sm ed-mi-dec" data-item="${escapeHtml(it.id)}" style="padding:1px 6px;">-</button>
                                    <strong style="min-width:16px;text-align:center;">${qty}</strong>
                                    <button type="button" class="btn btn-sm ed-mi-inc" data-item="${escapeHtml(it.id)}" style="padding:1px 6px;">+</button>
                                    <span style="font-size:12px;">${escapeHtml(it.name)}</span>
                                </div>
                            ` : `
                                <label style="display:flex;align-items:center;gap:6px;flex:1;cursor:pointer;font-size:12px;">
                                    <input type="checkbox" class="ed-mi-check" value="${escapeHtml(it.id)}" ${qty > 0 ? 'checked' : ''} ${uniqueBlocked ? 'disabled' : ''}>
                                    <span>${escapeHtml(it.name)} ${uniqueBlocked ? '<em>(déjà pris)</em>' : ''}</span>
                                </label>
                            `}
                            <span class="opt-cost">${it.cost} pts</span>
                        </div>
                        ${it.description ? `<div class="magic-item-desc">${escapeHtml(it.description.slice(0, 150))}${it.description.length > 150 ? '…' : ''}</div>` : ''}
                    </div>`;
                }).join('')}
            </div>
        </div>`;
    } else if (!isChar && def.unit_banner_allowance > 0 && !hasStandard) {
        html += `<div class="editor-block">
            <h4>✨ Bannière Magique (jusqu'à ${def.unit_banner_allowance} pts)</h4>
            <p style="margin:0;font-size:11.5px;color:var(--text-muted);">Cochez <strong>Porte-Étendard</strong> dans l'État-major ci-dessus pour débloquer l'accès aux Bannières Magiques.</p>
        </div>`;
    }

    // 10. SPECIAL RULES
    if (def.rules?.length > 0) {
        html += `<div class="editor-block">
            <h4>Règles Spéciales</h4>
            ${def.rules.map(r => `
                <div style="margin-bottom:5px;font-size:11.5px;">
                    <strong style="color:#e9d8ba;">${escapeHtml(r.name)}</strong>
                    ${r.description ? `<div style="color:var(--text-muted);">${escapeHtml(r.description)}</div>` : ''}
                </div>
            `).join('')}
        </div>`;
    }

    bodyEl.innerHTML = html;
    if (sameEntry) {
        bodyEl.scrollTop = prevBodyScroll;
        const pickerEl = bodyEl.querySelector('.magic-item-picker');
        if (pickerEl) pickerEl.scrollTop = prevPickerScroll;
        if (preserveFocusId) {
            const restored = document.getElementById(preserveFocusId);
            if (restored) {
                restored.focus({ preventScroll: true });
                if (preserveSelStart !== null && typeof restored.setSelectionRange === 'function') {
                    try { restored.setSelectionRange(preserveSelStart, preserveSelEnd ?? preserveSelStart); } catch { /* ignore number inputs */ }
                }
            }
        }
    } else {
        bodyEl.scrollTop = 0;
    }

    // Bind events
    const customInput = document.getElementById('edCustomName');
    if (customInput) {
        customInput.addEventListener('change', e => {
            entry.custom_name = e.target.value;
            onUpdateEntry();
        });
    }

    const setCustomCost = value => {
        const cost = parseInt(value, 10);
        if (cost >= 0) entry.custom_cost = Math.min(99999, cost);
        else delete entry.custom_cost;
        onUpdateEntry();
    };
    document.getElementById('edCustomCost')?.addEventListener('change', e => setCustomCost(e.target.value));
    document.getElementById('btnClearCustomCost')?.addEventListener('click', () => setCustomCost(''));

    const sizeInput = document.getElementById('edUnitSize');
    if (sizeInput) {
        sizeInput.addEventListener('change', e => {
            const val = Math.max(1, parseInt(e.target.value, 10) || def.min_size);
            entry.size = val;
            onUpdateEntry();
        });
        bodyEl.querySelectorAll('[data-size-delta]').forEach(btn => {
            btn.addEventListener('click', () => {
                const delta = parseInt(btn.dataset.sizeDelta, 10);
                entry.size = Math.max(1, Math.min(def.max_size, (entry.size || def.min_size) + delta));
                onUpdateEntry();
            });
        });
    }

    const isSlannChar = state.army.id === 'lizardmen' && (def.name_en || '').toLowerCase().includes('slann');

    const genCheck = document.getElementById('edIsGeneral');
    if (genCheck) {
        genCheck.addEventListener('change', e => {
            if (e.target.checked) {
                state.roster.entries.forEach(other => { other.is_general = false; });
                entry.is_general = true;
                if (!isSlannChar) entry.is_bsb = false;
            } else {
                entry.is_general = false;
            }
            onUpdateEntry();
        });
    }

    const bsbCheck = document.getElementById('edIsBsb');
    if (bsbCheck) {
        bsbCheck.addEventListener('change', e => {
            if (e.target.checked) {
                state.roster.entries.forEach(other => { other.is_bsb = false; });
                entry.is_bsb = true;
                if (!isSlannChar) entry.is_general = false;
            } else {
                entry.is_bsb = false;
                // Nettoyage automatique des bannières magiques/runiques devenues illégales sans Grande Bannière
                const allItems = magicItemsForEdition(state);
                entry.magic_items = (entry.magic_items || []).filter(iid => {
                    const it = allItems.find(x => x.id === iid);
                    return !it || (it.category !== 'banners' && it.category !== 'runes_banners');
                });
            }
            onUpdateEntry();
        });
    }

    const wizLvl = document.getElementById('edWizardLevel');
    if (wizLvl) {
        wizLvl.addEventListener('change', e => {
            entry.wizard_level = parseInt(e.target.value, 10);
            onUpdateEntry();
        });
    }

    const wizLore = document.getElementById('edWizardLore');
    if (wizLore) {
        wizLore.addEventListener('change', e => {
            entry.lore = e.target.value;
            onUpdateEntry();
        });
    }

    const btnLore = document.getElementById('btnViewSelectedLore');
    if (btnLore) {
        btnLore.addEventListener('click', () => onOpenLore(entry.lore));
    }

    bodyEl.querySelectorAll('.ed-opt-radio').forEach(r => {
        r.addEventListener('change', () => {
            const gIdx = parseInt(r.dataset.group, 10);
            const grpOptIds = new Set(def.option_groups[gIdx].options.map(o => o.id));
            entry.options = (entry.options || []).filter(id => !grpOptIds.has(id));
            if (r.value) entry.options.push(r.value);
            onUpdateEntry();
        });
    });

    bodyEl.querySelectorAll('.ed-opt-check').forEach(cb => {
        cb.addEventListener('change', () => {
            const set = new Set(entry.options || []);
            if (cb.checked) set.add(cb.value);
            else set.delete(cb.value);
            entry.options = [...set];
            onUpdateEntry();
        });
    });

    bodyEl.querySelectorAll('.ed-cmd-check').forEach(cb => {
        cb.addEventListener('change', () => {
            const set = new Set(entry.command || []);
            if (cb.checked) set.add(cb.value);
            else set.delete(cb.value);
            entry.command = [...set];
            // Si le Porte-Étendard est retiré, retirer aussi la bannière magique/runique d'unité devenue orpheline
            const stillHasSb = (def.command_group || []).some(c =>
                set.has(c.id) && /standard|étendard|banner|porte-enseigne/i.test((c.name_en || '') + ' ' + (c.name || ''))
            );
            if (!stillHasSb && !isChar) {
                const allItems = magicItemsForEdition(state);
                entry.magic_items = (entry.magic_items || []).filter(iid => {
                    const it = allItems.find(x => x.id === iid);
                    return !it || (it.category !== 'banners' && it.category !== 'runes_banners');
                });
            }
            onUpdateEntry();
        });
    });

    const mountSel = document.getElementById('edMountSelect');
    if (mountSel) {
        mountSel.addEventListener('change', e => {
            entry.mount = e.target.value || null;
            onUpdateEntry();
        });
    }

    const ms = document.getElementById('edMagicSearch');
    if (ms) {
        ms.addEventListener('input', e => {
            state.editorMagicSearch = e.target.value;
            renderUnitEditor({ state, onUpdateEntry, onOpenLore });
            const el = document.getElementById('edMagicSearch');
            if (el) { el.focus(); el.setSelectionRange(el.value.length, el.value.length); }
        });
    }

    const mc = document.getElementById('edMagicCat');
    if (mc) {
        mc.addEventListener('change', e => {
            state.editorMagicCat = e.target.value;
            renderUnitEditor({ state, onUpdateEntry, onOpenLore });
        });
    }

    bodyEl.querySelectorAll('.ed-mi-check').forEach(cb => {
        cb.addEventListener('change', () => {
            const list = (entry.magic_items || []).filter(id => id !== cb.value);
            if (cb.checked) list.push(cb.value);
            entry.magic_items = list;
            onUpdateEntry();
        });
    });

    bodyEl.querySelectorAll('.ed-mi-inc').forEach(btn => {
        btn.addEventListener('click', () => {
            entry.magic_items = [...(entry.magic_items || []), btn.dataset.item];
            onUpdateEntry();
        });
    });

    bodyEl.querySelectorAll('.ed-mi-dec').forEach(btn => {
        btn.addEventListener('click', () => {
            const arr = [...(entry.magic_items || [])];
            const idx = arr.indexOf(btn.dataset.item);
            if (idx >= 0) arr.splice(idx, 1);
            entry.magic_items = arr;
            onUpdateEntry();
        });
    });
}

export function slotLabelFr(slot) {
    return ({
        lord: 'Seigneur',
        hero: 'Héros',
        core: 'Base',
        special: 'Spécial',
        rare: 'Rare',
        hq: 'QG / Perso.',
        troops: 'Troupes / Ligne',
        elites: 'Élite',
        fast_attack: 'Attaque Rapide',
        heavy_support: 'Soutien Lourd',
        transport: 'Transport'
    })[slot] || slot;
}

export function formatSlotWeightsBadge(slot, weights) {
    if (!weights || typeof weights !== 'object') return '';
    const keys = Object.keys(weights).filter(k => Number(weights[k]) > 0);
    if (keys.length === 0 && (slot === 'lord' || slot === 'hero')) {
        return 'Hors quota Perso.';
    }
    const lords = Number(weights.lord || 0);
    const heroes = Number(weights.hero || 0);
    const special = Number(weights.special || 0);
    const rare = Number(weights.rare || 0);
    const totalChars = lords + heroes;
    const hasExtra = (keys.length > 1) || lords > 1 || heroes > 1 || (slot === 'lord' && (heroes > 0 || rare > 0 || special > 0)) || (slot === 'hero' && (lords > 0 || rare > 0 || special > 0));
    if (!hasExtra) return '';
    const parts = [];
    if (lords > 0) parts.push(`${lords} Seign.`);
    if (heroes > 0) parts.push(`${heroes} Héros`);
    if (special > 0) parts.push(`${special} Spé.`);
    if (rare > 0) parts.push(`${rare} Rare`);
    const charNote = totalChars > 1 ? ` (${totalChars} Perso.)` : '';
    return parts.join(' + ') + charNote;
}
