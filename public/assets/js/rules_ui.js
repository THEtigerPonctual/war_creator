import { openModal, closeModal, showToast } from './modals.js?v=9.8';
import { escapeHtml } from './unit_editor.js?v=9.8';

export function openRulesEditorModal({
    state,
    onSelectEdition,
    onApplyCustomRules,
    onResetRules
}) {
    const sys = state.roster.game_system || 'wfb';
    const editions = (state.editions || []).filter(e => e.game_system === sys);
    const activeEd = editions.find(e => e.id === state.roster.edition_id) || editions[0];
    if (!activeEd) return;

    const defaults = { ...activeEd.default_rules, ...activeEd.mode_rules?.[state.roster.mode] };
    const custom = state.roster.custom_rules || {};
    const merged = { ...defaults, ...custom };
    const isWfb = sys === 'wfb';
    const is40k = sys === 'w40k';

    const buildEditionCards = () => editions.map(ed => {
        const isCurrent = ed.id === activeEd.id;
        return `<button type="button" class="edition-card ${isCurrent ? 'active' : ''}" data-pick-ed="${escapeHtml(ed.id)}">
            <div class="edition-card-top">
                <strong>${escapeHtml(ed.name)}</strong>
                <span class="mini-tag ${isCurrent ? 'slot-core' : ''}">${escapeHtml(ed.years || '')}</span>
            </div>
            <p>${escapeHtml(ed.summary || '')}</p>
        </button>`;
    }).join('');

    const buildRuleControls = () => {
        if (isWfb) {
            const schema = merged.schema_type || 'slots';
            return `
                <div class="rules-form-grid">
                    <div class="rule-control">
                        <label for="ruleSchemaType">Type de schéma d'armée</label>
                        <select id="ruleSchemaType">
                            ${defaults.schema_type === 'bands' ? `<option value="bands" ${schema === 'bands' ? 'selected' : ''}>Celui de cette édition (${escapeHtml(activeEd.name)})</option>` : ''}
                            <option value="slots" ${schema === 'slots' ? 'selected' : ''}>Par choix / slots (style V6 / V7)</option>
                            <option value="percentages" ${schema === 'percentages' ? 'selected' : ''}>Par pourcentages (style V8 / The Old World)</option>
                        </select>
                    </div>
                    <div class="rule-control">
                        <label for="ruleRankWidth">Figurines par rang (bonus de rang)</label>
                        <select id="ruleRankWidth">
                            <option value="4" ${Number(merged.rank_width) === 4 ? 'selected' : ''}>4 figurines (V6)</option>
                            <option value="5" ${Number(merged.rank_width) === 5 ? 'selected' : ''}>5 figurines (V7 / V8 / TOW)</option>
                        </select>
                    </div>
                </div>

                <div id="wfbPctGroup" class="rules-subsection ${schema !== 'percentages' ? 'hidden' : ''}">
                    <h5>Plafonds & Minimums en Pourcentages (%)</h5>
                    <div class="rules-form-grid">
                        <label class="inline-check" style="grid-column:1 / -1;">
                            <input type="checkbox" id="ruleSepLordHero" ${merged.separate_lord_hero_pct ? 'checked' : ''}>
                            <span>Séparer Seigneurs % et Héros % (style V8) — sinon budget Personnages commun (style TOW)</span>
                        </label>
                        <div class="rule-control">
                            <label for="ruleLordPct">Seigneurs max (%)</label>
                            <input type="number" id="ruleLordPct" min="0" max="100" value="${Number(merged.lord_max_pct ?? 25)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleHeroPct">Héros max (%)</label>
                            <input type="number" id="ruleHeroPct" min="0" max="100" value="${Number(merged.hero_max_pct ?? 25)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleCharsPct">Personnages réunis max (%)</label>
                            <input type="number" id="ruleCharsPct" min="0" max="100" value="${Number(merged.chars_max_pct ?? 50)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleCorePct">Base minimum (%)</label>
                            <input type="number" id="ruleCorePct" min="0" max="100" value="${Number(merged.core_min_pct ?? 25)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleSpecPct">Spéciales max (%)</label>
                            <input type="number" id="ruleSpecPct" min="0" max="100" value="${Number(merged.special_max_pct ?? 50)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleRarePct">Rares max (%)</label>
                            <input type="number" id="ruleRarePct" min="0" max="100" value="${Number(merged.rare_max_pct ?? 25)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleDupSpec">Doublons max même Spéciale (0 = illimité)</label>
                            <input type="number" id="ruleDupSpec" min="0" max="10" value="${Number(merged.max_duplicate_special ?? 0)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleDupRare">Doublons max même Rare (0 = illimité)</label>
                            <input type="number" id="ruleDupRare" min="0" max="10" value="${Number(merged.max_duplicate_rare ?? 0)}">
                        </div>
                    </div>
                </div>

                <div class="rules-subsection">
                    <h5>Règles de Validation Optionnelles</h5>
                    <div class="rules-toggles-list">
                        <label class="inline-check">
                            <input type="checkbox" id="ruleStrictLd" ${merged.strict_general_ld ? 'checked' : ''}>
                            <span>Général obligatoire = plus haut Commandement (Cd)</span>
                        </label>
                        <label class="inline-check">
                            <input type="checkbox" id="ruleLordsUnder2000" ${merged.allow_lords_under_2000 ? 'checked' : ''}>
                            <span>Autoriser un Seigneur en dessous de 2 000 pts</span>
                        </label>
                        <label class="inline-check">
                            <input type="checkbox" id="ruleBsbItems" ${merged.allow_bsb_magic_items_with_banner ? 'checked' : ''}>
                            <span>Grande Bannière autorisée à cumuler étendard magique + objets magiques</span>
                        </label>
                        <label class="inline-check">
                            <input type="checkbox" id="ruleUniqueMagic" ${merged.enforce_unique_magic_items ? 'checked' : ''}>
                            <span>Unicité des objets magiques dans l'armée</span>
                        </label>
                        <label class="inline-check">
                            <input type="checkbox" id="ruleEnforce01" ${merged.enforce_0_1_limits ? 'checked' : ''}>
                            <span>Appliquer les restrictions 0–1 du Livre d'Armée</span>
                        </label>
                    </div>
                </div>
            `;
        }

        if (is40k) {
            const schema = merged.schema_type || 'v10_40k';
            return `
                <div class="rules-form-grid">
                    <div class="rule-control" style="grid-column:1 / -1;">
                        <label for="rule40kSchema">Schéma d'Armée 40K</label>
                        <select id="rule40kSchema">
                            ${defaults.schema_type === 'bands' ? `<option value="bands" ${schema === 'bands' ? 'selected' : ''}>Celui de cette édition (${escapeHtml(activeEd.name)})</option>` : ''}
                            <option value="v10_40k" ${schema === 'v10_40k' ? 'selected' : ''}>Moderne V10 / V11 (limite par fiche, Améliorations)</option>
                            <option value="foc_40k" ${schema === 'foc_40k' ? 'selected' : ''}>Classique (Schéma de Structure d'Armée : QG, Troupes, Élite, Attaque Rapide, Soutien)</option>
                        </select>
                    </div>
                </div>

                <div id="w40kV10Group" class="rules-subsection ${schema !== 'v10_40k' ? 'hidden' : ''}">
                    <h5>Paramètres modernes (V10 / V11)</h5>
                    <div class="rules-form-grid">
                        <div class="rule-control">
                            <label for="rule40kDup">Max exemplaires / fiche (Règle des 3)</label>
                            <input type="number" id="rule40kDup" min="1" max="10" value="${Number(merged.max_datasheet_copies ?? 3)}">
                        </div>
                        <div class="rule-control">
                            <label for="rule40kBattleline">Max exemplaires Ligne & Transports</label>
                            <input type="number" id="rule40kBattleline" min="1" max="12" value="${Number(merged.max_battleline_copies ?? 6)}">
                        </div>
                        <div class="rule-control">
                            <label for="rule40kEnh">Max Améliorations dans l'armée</label>
                            <input type="number" id="rule40kEnh" min="0" max="10" value="${Number(merged.max_enhancements ?? 3)}">
                        </div>
                        <div class="rule-control">
                            <label for="rule40kEnhChar">Max Améliorations par Personnage</label>
                            <input type="number" id="rule40kEnhChar" min="0" max="5" value="${Number(merged.max_enhancements_per_char ?? 1)}">
                        </div>
                    </div>
                </div>

                <div id="w40kFocGroup" class="rules-subsection ${schema !== 'foc_40k' ? 'hidden' : ''}">
                    <h5>Paramètres du Schéma de Structure d'Armée</h5>
                    <div class="rules-form-grid">
                        <div class="rule-control">
                            <label for="ruleFocMinHq">QG minimum</label>
                            <input type="number" id="ruleFocMinHq" min="0" max="6" value="${Number(merged.min_hq ?? 1)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMaxHq">QG maximum</label>
                            <input type="number" id="ruleFocMaxHq" min="1" max="6" value="${Number(merged.max_hq ?? 2)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMinTr">Troupes minimum</label>
                            <input type="number" id="ruleFocMinTr" min="0" max="6" value="${Number(merged.min_troops ?? 2)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMaxTr">Troupes maximum</label>
                            <input type="number" id="ruleFocMaxTr" min="1" max="12" value="${Number(merged.max_troops ?? 6)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMaxEl">Élite maximum</label>
                            <input type="number" id="ruleFocMaxEl" min="0" max="6" value="${Number(merged.max_elites ?? 3)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMaxFa">Attaque Rapide maximum</label>
                            <input type="number" id="ruleFocMaxFa" min="0" max="6" value="${Number(merged.max_fast_attack ?? 3)}">
                        </div>
                        <div class="rule-control">
                            <label for="ruleFocMaxHs">Soutien Lourd maximum</label>
                            <input type="number" id="ruleFocMaxHs" min="0" max="6" value="${Number(merged.max_heavy_support ?? 3)}">
                        </div>
                    </div>
                </div>

                <div class="rules-subsection">
                    <label class="inline-check">
                        <input type="checkbox" id="rule40kUnique" ${merged.enforce_unique_magic_items !== false ? 'checked' : ''}>
                        <span>Unicité des Reliques & Améliorations dans l'armée</span>
                    </label>
                </div>
            `;
        }
        return '';
    };

    openModal(`⚙️ Versions & Règles — ${is40k ? 'Warhammer 40,000' : 'Warhammer Battle'}`, `
        <div class="rules-modal-section">
            <h4 class="rules-section-title">1. Choisir une version / édition</h4>
            <div class="edition-cards-grid">
                ${buildEditionCards()}
            </div>
        </div>

        <div class="rules-modal-section">
            <div class="edition-highlights-box">
                <strong>📜 Points clés — ${escapeHtml(activeEd.name)}</strong>
                <ul>${(activeEd.highlights || []).map(h => `<li>${escapeHtml(h)}</li>`).join('')}</ul>
            </div>
        </div>

        <div class="rules-modal-section">
            <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:8px;">
                <h4 class="rules-section-title" style="margin:0;">2. Personnaliser les règles de cette version</h4>
                <button type="button" class="btn btn-sm btn-ghost" id="btnResetEditionRules">↺ Règles officielles par défaut</button>
            </div>
            ${buildRuleControls()}
            <div style="display:flex;justify-content:flex-end;gap:8px;margin-top:14px;padding-top:10px;border-top:1px solid var(--border);">
                <button type="button" class="btn btn-ghost" id="btnCancelRulesModal">Fermer</button>
                <button type="button" class="btn btn-gold" id="btnApplyEditionRules">✓ Appliquer les règles</button>
            </div>
        </div>
    `, { wide: true });

    // La liste des éditions est longue : on arrive sur celle qui est jouée
    document.querySelector('.edition-card.active')?.scrollIntoView({ block: 'nearest' });

    document.querySelectorAll('[data-pick-ed]').forEach(btn => {
        btn.addEventListener('click', async () => {
            const nextEd = btn.dataset.pickEd;
            closeModal();
            await onSelectEdition(nextEd);
            openRulesEditorModal({ state, onSelectEdition, onApplyCustomRules, onResetRules });
        });
    });

    document.getElementById('ruleSchemaType')?.addEventListener('change', e => {
        document.getElementById('wfbPctGroup')?.classList.toggle('hidden', e.target.value !== 'percentages');
    });

    document.getElementById('rule40kSchema')?.addEventListener('change', e => {
        document.getElementById('w40kV10Group')?.classList.toggle('hidden', e.target.value !== 'v10_40k');
        document.getElementById('w40kFocGroup')?.classList.toggle('hidden', e.target.value !== 'foc_40k');
    });

    document.getElementById('btnCancelRulesModal')?.addEventListener('click', closeModal);

    document.getElementById('btnResetEditionRules')?.addEventListener('click', async () => {
        await onResetRules();
        closeModal();
        showToast(`Règles officielles ${activeEd.name} restaurées.`);
    });

    document.getElementById('btnApplyEditionRules')?.addEventListener('click', async () => {
        const next = {};
        if (isWfb) {
            const draft = {
                schema_type: document.getElementById('ruleSchemaType')?.value || defaults.schema_type,
                rank_width: parseInt(document.getElementById('ruleRankWidth')?.value || '4', 10),
                separate_lord_hero_pct: !!document.getElementById('ruleSepLordHero')?.checked,
                lord_max_pct: parseInt(document.getElementById('ruleLordPct')?.value || '25', 10),
                hero_max_pct: parseInt(document.getElementById('ruleHeroPct')?.value || '25', 10),
                chars_max_pct: parseInt(document.getElementById('ruleCharsPct')?.value || '50', 10),
                core_min_pct: parseInt(document.getElementById('ruleCorePct')?.value || '25', 10),
                special_max_pct: parseInt(document.getElementById('ruleSpecPct')?.value || '50', 10),
                rare_max_pct: parseInt(document.getElementById('ruleRarePct')?.value || '25', 10),
                max_duplicate_special: parseInt(document.getElementById('ruleDupSpec')?.value || '0', 10),
                max_duplicate_rare: parseInt(document.getElementById('ruleDupRare')?.value || '0', 10),
                strict_general_ld: !!document.getElementById('ruleStrictLd')?.checked,
                allow_lords_under_2000: !!document.getElementById('ruleLordsUnder2000')?.checked,
                allow_bsb_magic_items_with_banner: !!document.getElementById('ruleBsbItems')?.checked,
                enforce_unique_magic_items: !!document.getElementById('ruleUniqueMagic')?.checked,
                enforce_0_1_limits: !!document.getElementById('ruleEnforce01')?.checked,
            };
            Object.entries(draft).forEach(([k, v]) => {
                if (defaults[k] !== undefined && defaults[k] !== v) {
                    next[k] = v;
                }
            });
        } else if (is40k) {
            const draft = {
                schema_type: document.getElementById('rule40kSchema')?.value || defaults.schema_type,
                max_datasheet_copies: parseInt(document.getElementById('rule40kDup')?.value || '3', 10),
                max_battleline_copies: parseInt(document.getElementById('rule40kBattleline')?.value || '6', 10),
                max_enhancements: parseInt(document.getElementById('rule40kEnh')?.value || '3', 10),
                max_enhancements_per_char: parseInt(document.getElementById('rule40kEnhChar')?.value || '1', 10),
                min_hq: parseInt(document.getElementById('ruleFocMinHq')?.value || '1', 10),
                max_hq: parseInt(document.getElementById('ruleFocMaxHq')?.value || '2', 10),
                min_troops: parseInt(document.getElementById('ruleFocMinTr')?.value || '2', 10),
                max_troops: parseInt(document.getElementById('ruleFocMaxTr')?.value || '6', 10),
                max_elites: parseInt(document.getElementById('ruleFocMaxEl')?.value || '3', 10),
                max_fast_attack: parseInt(document.getElementById('ruleFocMaxFa')?.value || '3', 10),
                max_heavy_support: parseInt(document.getElementById('ruleFocMaxHs')?.value || '3', 10),
                enforce_unique_magic_items: !!document.getElementById('rule40kUnique')?.checked,
            };
            Object.entries(draft).forEach(([k, v]) => {
                if (defaults[k] !== undefined && defaults[k] !== v) {
                    next[k] = v;
                }
            });
        }
        await onApplyCustomRules(next);
        closeModal();
        showToast(Object.keys(next).length > 0 ? 'Règles personnalisées appliquées !' : `Règles officielles ${activeEd.name} actives.`);
    });
}
