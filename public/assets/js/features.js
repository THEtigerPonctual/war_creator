import { escapeHtml, slotLabelFr, catalogEditionId, unitCostLabel, unitForEdition, unitInEdition, usesV10Profiles } from './unit_editor.js?v=9.2';
import { battleV6Notice, openModal, closeModal, showToast } from './modals.js?v=9.2';

/**
 * 1. ANALYSE TACTIQUE & TABLEAU DE BORD V6
 */
export function openAnalyticsModal(army, evalData) {
    if (!evalData || !evalData.analytics) {
        showToast("Ajoutez d'abord des unités pour analyser votre armée.", true);
        return;
    }
    const an = evalData.analytics;
    const totalPts = Math.max(1, evalData.total_points || 0);
    const is40k = evalData.game_system === 'w40k';

    openModal(`📊 Analyse Tactique — ${army?.name || ''}`, `
        <div class="analytics-grid">
            <div class="kpi-card"><small>Total Points</small><strong>${evalData.total_points} / ${evalData.limits.points_limit}</strong></div>
            ${is40k ? '' : `<div class="kpi-card"><small>Puissance d'Unité (PU)</small><strong>${an.total_unit_strength}</strong></div>`}
            <div class="kpi-card"><small>Poses de Déploiement</small><strong>${an.deployment_drops}</strong></div>
            <div class="kpi-card"><small>Coût moyen / fig</small><strong>${an.avg_points_per_model} pts</strong></div>
            ${is40k ? '' : `<div class="kpi-card"><small>Unités de Tir / Mach.</small><strong>${an.ranged_units}</strong></div>`}
            <div class="kpi-card"><small>${is40k ? 'Améliorations' : 'Budget Objets Mag.'}</small><strong>${an.magic_items_points} pts</strong></div>
        </div>

        <div class="sim-grid">
            <div class="sim-box">
                <h4>Répartition par Catégorie</h4>
                ${(an.category_breakdown || []).map(c => `
                    <div class="bar-row">
                        <div class="bar-row-head">
                            <span>${escapeHtml(c.label)}</span>
                            <strong>${c.points} pts (${c.percent}%)</strong>
                        </div>
                        <div class="bar-track"><div class="bar-fill slot-${c.key}" style="width:${c.percent}%"></div></div>
                    </div>
                `).join('')}
            </div>

            <div class="sim-box">
                <h4>Répartition par Type Tactique</h4>
                ${(an.role_breakdown || []).map(r => {
                    const pct = evalData.total_points > 0 ? Math.round((r.points / totalPts) * 100) : 0;
                    return `<div class="bar-row">
                        <div class="bar-row-head">
                            <span>${escapeHtml(r.label)} (${r.count})</span>
                            <strong>${r.points} pts (${pct}%)</strong>
                        </div>
                        <div class="bar-track"><div class="bar-fill" style="width:${pct}%"></div></div>
                    </div>`;
                }).join('')}
            </div>
        </div>

        <div class="sim-box">
            <h4>Diagnostic Tactique</h4>
            ${(an.insights || []).length === 0 ? `<p style="color:var(--text-muted);margin:0;">Ajoutez des unités pour obtenir un diagnostic complet.</p>` : (an.insights || []).map(ins => `
                <div class="val-box ${ins.type === 'ok' ? 'ok' : (ins.type === 'warn' ? 'warn' : '')}" style="${ins.type === 'info' ? 'background:#1e2633;border:1px solid #3c5478;color:#c2dafc;' : ''}">
                    ${ins.type === 'ok' ? '✓ ' : (ins.type === 'warn' ? '⚠️ ' : '💡 ')}${escapeHtml(ins.text)}
                </div>
            `).join('')}
        </div>
    `);
}

/**
 * 2 & 4. GÉNÉRATEUR AUTOMATIQUE D'ARMÉE V6 + MODÈLES PRÉDÉFINIS
 */
export function openGeneratorModal({ state, onGenerate, onLoadTemplate }) {
    const is40k = state.roster.game_system === 'w40k';
    const templates = is40k ? [] : state.templates || []; // Les modèles sont des listes de Battle V6
    const edition = state.editions.find(e => e.id === state.roster.edition_id);
    const mode = edition?.modes?.find(m => m.id === state.roster.mode);
    openModal('🎲 Armée Rapide', `
        <div class="sim-box" style="margin-bottom:14px;">
            <h4>✨ Générateur Automatique</h4>
            <p style="font-size:12px;color:var(--text-muted);margin:0 0 10px;">
                Génère instantanément une liste d'armée <strong>${escapeHtml(state.army?.name || '')}</strong> valide pour <strong>${state.roster.points_limit} pts</strong> (${escapeHtml([edition?.name, mode?.name].filter(Boolean).join(', '))}).
            </p>
            <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center;">
                <select id="genStyleSelect" aria-label="Style de l'armée" style="background:#141210;border:1px solid var(--border);color:var(--text);padding:7px 10px;border-radius:6px;">
                    <option value="equilibree">⚖️ Armée Équilibrée (polyvalente)</option>
                    <option value="assaut">⚔️ Assaut & Corps à Corps</option>
                    <option value="tir">🏹 Tir & Artillerie</option>
                    <option value="magie">✨ ${is40k ? 'Psykers' : 'Magie Puissante'}</option>
                </select>
                <button type="button" class="btn btn-gold" id="btnRunGenerate">🎲 Générer cette armée</button>
            </div>
        </div>

        <div${templates.length ? '' : ' hidden'}>
            <h4 style="margin:0 0 10px;color:var(--gold);text-transform:uppercase;font-size:12.5px;">📋 Modèles Prédéfinis de Battle V6</h4>
            ${templates.map(tpl => `
                <div class="tpl-card">
                    <div>
                        <strong style="font-size:13.5px;color:var(--gold-bright);">${escapeHtml(tpl.title)}</strong>
                        <div style="font-size:11.5px;color:var(--text-muted);margin-top:2px;">${escapeHtml(tpl.subtitle)}</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-primary btn-apply-tpl" data-tpl-id="${escapeHtml(tpl.id)}">Charger</button>
                </div>
            `).join('')}
        </div>
    `);

    document.getElementById('btnRunGenerate').addEventListener('click', async () => {
        const style = document.getElementById('genStyleSelect').value;
        closeModal();
        await onGenerate(style);
    });

    document.querySelectorAll('.btn-apply-tpl').forEach(btn => {
        btn.addEventListener('click', async () => {
            const tpl = templates.find(t => t.id === btn.dataset.tplId);
            if (tpl) {
                closeModal();
                await onLoadTemplate(tpl);
            }
        });
    });
}

/**
 * 3. SIMULATEUR OFFICIEL DE CORPS À CORPS & TIR V6
 */
export async function openSimulatorModal({ state, ensureBestiary, apiSimulate }) {
    openModal('⚔️ Simulateur Officiel de Combat & Tir V6', `<div class="empty-state">Chargement du bestiaire...</div>`);
    const bestiary = editionBestiary(state, await ensureBestiary());
    const myUnits = state.evaluation?.entries || [];

    const parseNum = (v, fallback) => {
        const n = parseInt(String(v ?? '').replace(/[^0-9]/g, ''), 10);
        return Number.isFinite(n) && n > 0 ? n : fallback;
    };

    const html = `
        ${battleV6Notice(state)}
        <div style="display:flex;gap:8px;margin-bottom:12px;align-items:center;flex-wrap:wrap;">
            <strong style="font-size:12px;color:var(--gold);">Phase :</strong>
            <select id="simMode" aria-label="Phase" style="background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:5px 9px;border-radius:6px;">
                <option value="melee">⚔️ Corps à Corps (Table CC officielle V6)</option>
                <option value="shooting">🏹 Tir (Table CT officielle V6)</option>
            </select>
            <span style="font-size:11.5px;color:var(--text-muted);">Calcule les probabilités exactes selon les tables du Livre de Règles 6e édition.</span>
        </div>

        <div class="sim-grid">
            <div class="sim-box">
                <h4>⚔️ Attaquant</h4>
                ${myUnits.length > 0 ? `
                    <label class="sim-field">
                        <span>Depuis ma liste :</span>
                        <select id="simPickAtt">
                            <option value="">— Choisir une unité —</option>
                            ${myUnits.map(e => `<option value="${escapeHtml(e.uid)}">${escapeHtml(e.name)} (${e.size} figs)</option>`).join('')}
                        </select>
                    </label>
                ` : ''}
                <label class="sim-field"><span>Nombre d'attaques / tirs :</span><input type="number" id="simAttacks" value="10" min="1" max="100"></label>
                <label class="sim-field"><span>CC Attaquant :</span><input type="number" id="simWsAtt" value="4" min="1" max="10"></label>
                <label class="sim-field"><span>CT Attaquant :</span><input type="number" id="simBsAtt" value="3" min="1" max="10"></label>
                <label class="sim-field"><span>Force de base (F) :</span><input type="number" id="simStr" value="3" min="1" max="10"></label>
                <label class="sim-field"><span>Modificateur Tir (mvt/portée/couvert) :</span>
                    <select id="simShootMod">
                        <option value="0">Aucun (0)</option>
                        <option value="-1">-1 (Longue portée ou Mvt)</option>
                        <option value="-2">-2 (Longue portée + Mvt / Couvert lourd)</option>
                        <option value="-3">-3</option>
                    </select>
                </label>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:8px;font-size:11.5px;">
                    <label class="inline-check"><input type="checkbox" id="simGW"><span>Arme lourde (+2 F)</span></label>
                    <label class="inline-check"><input type="checkbox" id="simLance"><span>Lance en charge (+2 F)</span></label>
                    <label class="inline-check"><input type="checkbox" id="simHatred"><span>Haine (relance)</span></label>
                    <label class="inline-check"><input type="checkbox" id="simPoison"><span>Empoisonné (6 auto)</span></label>
                    <label class="inline-check"><input type="checkbox" id="simKB"><span>Coup Fatal</span></label>
                    <label class="inline-check"><input type="checkbox" id="simAP"><span>Perforant (-1 Svg)</span></label>
                </div>
            </div>

            <div class="sim-box">
                <h4>🛡️ Défenseur</h4>
                <label class="sim-field">
                    <span>Unité adverse :</span>
                    <select id="simPickDef">
                        <option value="">— Profil personnalisé —</option>
                        ${bestiary.filter(u => !u.is_special_character).map(u => `<option value="${escapeHtml(u.id)}">${escapeHtml(`${u.army_name} — ${u.name}`)}</option>`).join('')}
                    </select>
                </label>
                <label class="sim-field"><span>CC Défenseur :</span><input type="number" id="simWsDef" value="3" min="1" max="10"></label>
                <label class="sim-field"><span>Endurance (E) :</span><input type="number" id="simTough" value="3" min="1" max="10"></label>
                <label class="sim-field"><span>Sauvegarde d'armure :</span>
                    <select id="simArmour">
                        <option value="7">Aucune</option>
                        <option value="6">6+</option>
                        <option value="5" selected>5+</option>
                        <option value="4">4+</option>
                        <option value="3">3+</option>
                        <option value="2">2+</option>
                        <option value="1">1+</option>
                    </select>
                </label>
                <label class="sim-field"><span>Sauvegarde invulnérable :</span>
                    <select id="simWard">
                        <option value="7" selected>Aucune</option>
                        <option value="6">6+</option>
                        <option value="5">5+</option>
                        <option value="4">4+</option>
                        <option value="3">3+</option>
                    </select>
                </label>
            </div>
        </div>

        <div id="simResults" class="sim-result-box">
            <div><div class="res-val">—</div><div class="res-lbl">Pour Toucher / Blesser</div></div>
            <div><div class="res-val">—</div><div class="res-lbl">Touches moyennes</div></div>
            <div><div class="res-val">—</div><div class="res-lbl">Blessures moyennes</div></div>
            <div><div class="res-val">—</div><div class="res-lbl">Pertes finales</div></div>
        </div>
    `;

    openModal('⚔️ Simulateur Officiel de Combat & Tir V6', html);

    const runSim = async () => {
        const payload = {
            mode: document.getElementById('simMode').value,
            attacks: parseInt(document.getElementById('simAttacks').value, 10) || 10,
            ws_att: parseInt(document.getElementById('simWsAtt').value, 10) || 4,
            bs_att: parseInt(document.getElementById('simBsAtt').value, 10) || 3,
            ws_def: parseInt(document.getElementById('simWsDef').value, 10) || 3,
            strength: parseInt(document.getElementById('simStr').value, 10) || 3,
            toughness: parseInt(document.getElementById('simTough').value, 10) || 3,
            armour_save: parseInt(document.getElementById('simArmour').value, 10) || 7,
            ward_save: parseInt(document.getElementById('simWard').value, 10) || 7,
            shoot_mod: parseInt(document.getElementById('simShootMod').value, 10) || 0,
            great_weapon: document.getElementById('simGW').checked,
            lance_charge: document.getElementById('simLance').checked,
            hatred: document.getElementById('simHatred').checked,
            poison: document.getElementById('simPoison').checked,
            killing_blow: document.getElementById('simKB').checked,
            armour_piercing: document.getElementById('simAP').checked,
        };
        const res = await apiSimulate(payload);
        const r = res.result;
        document.getElementById('simResults').innerHTML = `
            <div>
                <div class="res-val">${escapeHtml(r.to_hit)} / ${escapeHtml(r.to_wound)}</div>
                <div class="res-lbl">Toucher / Blesser (F${r.effective_strength}, Svg ${escapeHtml(r.effective_armour_save)})</div>
            </div>
            <div><div class="res-val">${r.expected_hits}</div><div class="res-lbl">Touches moyennes</div></div>
            <div><div class="res-val">${r.expected_wounds}</div><div class="res-lbl">Blessures moyennes</div></div>
            <div><div class="res-val" style="color:#ff999f;">${r.expected_casualties}</div><div class="res-lbl">Pertes après Svg (${escapeHtml(r.armour_modifier)})</div></div>
        `;
    };

    const pickAtt = document.getElementById('simPickAtt');
    if (pickAtt) {
        pickAtt.addEventListener('change', () => {
            const e = myUnits.find(x => x.uid === pickAtt.value);
            if (!e || !e.profiles?.[0]) return;
            const p = e.profiles[0];
            const frontRank = e.variable_size ? Math.min(5, e.size) : 1;
            document.getElementById('simAttacks').value = String(frontRank * parseNum(p.A, 1));
            document.getElementById('simWsAtt').value = String(parseNum(p.CC, 3));
            document.getElementById('simBsAtt').value = String(parseNum(p.CT, 3));
            document.getElementById('simStr').value = String(parseNum(p.F, 3));
            runSim();
        });
    }

    const pickDef = document.getElementById('simPickDef');
    pickDef.addEventListener('change', () => {
        const u = bestiary.find(x => x.id === pickDef.value);
        if (!u || !u.profile) return;
        const p = u.profile;
        document.getElementById('simWsDef').value = String(parseNum(p.CC, 3));
        document.getElementById('simTough').value = String(parseNum(p.E, 3));
        const sv = parseNum(p.Svg, 7);
        document.getElementById('simArmour').value = String(sv <= 6 ? sv : 7);
        const inv = parseNum(p.Inv, 7);
        document.getElementById('simWard').value = String(inv <= 6 ? inv : 7);
        runSim();
    });

    document.querySelectorAll('#modalBody input, #modalBody select').forEach(el => {
        if (el.id !== 'simPickAtt' && el.id !== 'simPickDef') {
            el.addEventListener('change', runSim);
            el.addEventListener('input', runSim);
        }
    });

    await runSim();
}

/** Bestiaire tel qu'il se joue dans l'édition affichée : unités existantes, points et profil. */
function editionBestiary(state, bestiary) {
    const catalogId = catalogEditionId(state);
    return bestiary
        .filter(u => unitInEdition(u, catalogId, state.roster.edition_id))
        .map(u => unitForEdition(u, catalogId, state.roster.edition_id));
}

/** Colonnes de caractéristiques : [titre, valeur]. */
function statColumns(state, short) {
    if (usesV10Profiles(state)) {
        return [['M', 'M_v10'], ['E', 'E_v10'], ['Svg', 'Svg_v10'], ['PV', 'PV_v10'], ['Cd', 'Cd_v10'], ['CO', 'CO_v10']];
    }
    const keys = short ? ['M', 'CC', 'F', 'E', 'PV', 'A', 'Cd'] : ['M', 'CC', 'CT', 'F', 'E', 'PV', 'I', 'A', 'Cd', 'Svg'];
    return keys.map(k => [k, k]);
}

/**
 * 6. BESTIAIRE GLOBAL & COMPARATEUR DE PROFILS MULTI-ARMÉES
 */
export async function openBestiaryModal({ state, ensureBestiary }) {
    openModal('🔎 Bestiaire & Comparateur', `<div class="empty-state">Chargement des unités...</div>`, { wide: true });
    const bestiary = editionBestiary(state, await ensureBestiary());
    const comparedIds = [];
    const fullStats = statColumns(state, false);
    const shortStats = statColumns(state, true);
    const heads = cols => cols.map(([title]) => `<th>${title}</th>`).join('');
    const cells = (p, cols) => cols.map(([, key]) => `<td>${escapeHtml(p[key] || '-')}</td>`).join('');

    const renderBody = () => {
        const modalBody = document.getElementById('modalBody');
        const prevScroll = modalBody ? modalBody.scrollTop : 0;
        const q = (document.getElementById('bstSearch')?.value || '').trim().toLowerCase();
        const armyF = document.getElementById('bstArmy')?.value || 'all';
        const slotF = document.getElementById('bstSlot')?.value || 'all';

        const matches = bestiary.filter(u => {
            if (armyF !== 'all' && u.army_id !== armyF) return false;
            if (slotF !== 'all' && u.slot !== slotF) return false;
            if (q && !u.name.toLowerCase().includes(q) && !u.army_name.toLowerCase().includes(q)) return false;
            return true;
        });
        const filtered = matches.slice(0, 60);

        const compUnits = comparedIds.map(id => bestiary.find(u => u.id === id)).filter(Boolean);
        const compEl = document.getElementById('bstCompare');
        if (compUnits.length === 0) {
            compEl.innerHTML = `<div style="font-size:12px;color:var(--text-muted);">Cochez jusqu'à <strong>4 unités</strong> ci-dessous pour comparer leurs caractéristiques côte à côte.</div>`;
        } else {
            compEl.innerHTML = `
                <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:6px;">
                    <strong style="color:var(--gold-bright);font-size:12.5px;">Comparaison directe (${compUnits.length}/4)</strong>
                    <button type="button" class="btn btn-sm btn-danger-outline" id="btnClearCompare">Vider</button>
                </div>
                <div class="table-wrap">
                <table class="stat-table">
                    <thead><tr><th>Unité</th><th>Armée</th><th>Coût</th>${heads(fullStats)}</tr></thead>
                    <tbody>
                        ${compUnits.map(u => {
                            const p = u.profile || {};
                            return `<tr>
                                <td><strong>${escapeHtml(u.name)}</strong></td>
                                <td>${escapeHtml(u.army_name)}</td>
                                <td style="color:var(--gold);">${escapeHtml(unitCostLabel(u))}</td>
                                ${cells(p, fullStats)}
                            </tr>`;
                        }).join('')}
                    </tbody>
                </table>
                </div>
            `;
            document.getElementById('btnClearCompare')?.addEventListener('click', () => {
                comparedIds.length = 0;
                renderBody();
            });
        }

        const listEl = document.getElementById('bstList');
        listEl.innerHTML = `${matches.length > filtered.length ? `<p class="bst-count">${filtered.length} unités affichées sur ${matches.length}. Précisez la recherche pour voir les autres.</p>` : ''}
        <div class="table-wrap"><table class="stat-table bst-table">
            <thead><tr><th style="width:28px;">Cmp</th><th>Unité</th><th>Armée</th><th>Choix</th><th>Coût</th>${heads(shortStats)}</tr></thead>
            <tbody>
                ${filtered.map(u => {
                    const p = u.profile || {};
                    const checked = comparedIds.includes(u.id);
                    return `<tr>
                        <td><input type="checkbox" class="bst-cmp-cb" aria-label="Comparer ${escapeHtml(u.name)}" value="${escapeHtml(u.id)}" ${checked ? 'checked' : ''}></td>
                        <td><strong>${escapeHtml(u.name)}</strong></td>
                        <td>${escapeHtml(u.army_emblem + ' ' + u.army_name)}</td>
                        <td><span class="mini-tag slot-${u.slot}">${slotLabelFr(u.slot)}</span></td>
                        <td style="color:var(--gold);white-space:nowrap;">${escapeHtml(unitCostLabel(u))}</td>
                        ${cells(p, shortStats)}
                    </tr>`;
                }).join('')}
            </tbody>
        </table></div>`;

        if (modalBody) modalBody.scrollTop = prevScroll;

        listEl.querySelectorAll('.bst-cmp-cb').forEach(cb => {
            cb.addEventListener('change', () => {
                const idx = comparedIds.indexOf(cb.value);
                if (cb.checked) {
                    if (comparedIds.length >= 4) {
                        cb.checked = false;
                        showToast('Maximum 4 unités en comparaison simultanée.', true);
                        return;
                    }
                    if (idx < 0) comparedIds.push(cb.value);
                } else if (idx >= 0) {
                    comparedIds.splice(idx, 1);
                }
                renderBody();
            });
        });
    };

    // Armées et catégories du système de jeu affiché (Battle ou 40K)
    const armies = state.armiesBySystem[state.roster.game_system] || state.armiesIndex || [];
    const slots = [...new Set(bestiary.map(u => u.slot))];

    openModal('🔎 Bestiaire & Comparateur', `
        <div class="compare-tray" id="bstCompare"></div>
        <div style="display:flex;gap:8px;margin-bottom:10px;flex-wrap:wrap;">
            <input type="text" id="bstSearch" aria-label="Rechercher une unité" placeholder="Rechercher parmi ${bestiary.length} unités..." style="flex:1;min-width:180px;background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:6px 9px;border-radius:6px;">
            <select id="bstArmy" aria-label="Armée" style="background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:6px 9px;border-radius:6px;">
                <option value="all">Toutes les armées (${armies.length})</option>
                ${armies.map(a => `<option value="${escapeHtml(a.id)}">${escapeHtml(a.emblem + ' ' + a.name)}</option>`).join('')}
            </select>
            <select id="bstSlot" aria-label="Catégorie" style="background:var(--bg-card);border:1px solid var(--border);color:var(--text);padding:6px 9px;border-radius:6px;">
                <option value="all">Tous choix</option>
                ${slots.map(sl => `<option value="${escapeHtml(sl)}">${slotLabelFr(sl)}</option>`).join('')}
            </select>
        </div>
        <div id="bstList"></div>
    `, { wide: true });

    document.getElementById('bstSearch').addEventListener('input', renderBody);
    document.getElementById('bstArmy').addEventListener('change', renderBody);
    document.getElementById('bstSlot').addEventListener('change', renderBody);
    renderBody();
}

/**
 * 7. AIDE-MÉMOIRE & TABLES OFFICIELLES WARHAMMER BATTLE V6
 */
export function openReferenceModal(state) {
    openModal('⚖️ Aide-Mémoire Officiel — Warhammer Battle 6e édition (V6)', `
        ${battleV6Notice(state)}
        <h4 style="color:var(--gold-bright);margin:0 0 8px;">1. Schéma d'Organisation d'Armée V6 (Livre de Règles p. 240)</h4>
        <div class="table-wrap">
        <table class="ref-table">
            <thead><tr><th>Format (points)</th><th>Perso. max</th><th>Seigneurs max</th><th>Base min.</th><th>Spécial max</th><th>Rare max</th></tr></thead>
            <tbody>
                <tr><td>Moins de 2 000 pts</td><td>3</td><td>0</td><td>2+</td><td>0–3</td><td>0–1</td></tr>
                <tr><td>2 000 à 2 999 pts</td><td>4</td><td>1</td><td>3+</td><td>0–4</td><td>0–2</td></tr>
                <tr><td>3 000 à 3 999 pts</td><td>6</td><td>2</td><td>4+</td><td>0–5</td><td>0–3</td></tr>
                <tr><td>Par tranche de +1 000 pts</td><td>+2</td><td>+1</td><td>+1</td><td>+1</td><td>+1</td></tr>
                <tr><td>Patrouille Frontalière (500 pts)</td><td>1 Héros exact</td><td>0</td><td>1+ (et 1 inf. 10+)</td><td colspan="2">0–1 Spécial OU Rare (max 1 char/mach.)</td></tr>
            </tbody>
        </table>
        </div>

        <h4 style="color:var(--gold-bright);margin:12px 0 8px;">2. Table Pour Toucher (Corps à Corps — CC vs CC) & Pour Blesser (F vs E)</h4>
        <div class="sim-grid">
            <div class="sim-box">
                <h4>Corps à Corps (CC)</h4>
                <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.6;">
                    <li><strong>CC Attaquant &gt; CC Défenseur</strong> : touche sur <strong>3+</strong></li>
                    <li><strong>CC Attaquant ≤ CC Défenseur</strong> (jusqu'au double) : touche sur <strong>4+</strong></li>
                    <li><strong>CC Défenseur &gt; 2 × CC Attaquant</strong> : touche sur <strong>5+</strong></li>
                </ul>
                <h4 style="margin-top:10px;">Modificateurs de Sauvegarde d'Armure</h4>
                <div style="font-size:12px;color:var(--text-muted);">
                    F1–3 : <strong>0</strong> • F4 : <strong>-1</strong> • F5 : <strong>-2</strong> • F6 : <strong>-3</strong> • F7 : <strong>-4</strong> • F8 : <strong>-5</strong> • F9 : <strong>-6</strong>
                </div>
            </div>
            <div class="sim-box">
                <h4>Pour Blesser (Force vs Endurance)</h4>
                <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.6;">
                    <li><strong>F ≥ E + 2</strong> : blesse sur <strong>2+</strong></li>
                    <li><strong>F = E + 1</strong> : blesse sur <strong>3+</strong></li>
                    <li><strong>F = E</strong> : blesse sur <strong>4+</strong></li>
                    <li><strong>F = E - 1</strong> : blesse sur <strong>5+</strong></li>
                    <li><strong>F = E - 2 ou E - 3</strong> : blesse sur <strong>6+</strong></li>
                    <li><strong>F ≤ E - 4</strong> : <strong>Impossible</strong></li>
                </ul>
            </div>
        </div>

        <h4 style="color:var(--gold-bright);margin:12px 0 8px;">3. Résultat de Combat, Puissance d'Unité & Fiascos Magiques V6 (BRB p. 71, 73, 137)</h4>
        <div class="sim-grid">
            <div class="sim-box">
                <h4>Bonus de Résultat de Combat (BRB p. 73)</h4>
                <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.55;">
                    <li>Chaque blessure non sauvegardée : <strong>+1</strong></li>
                    <li>Bonus de rangs (<strong>4 figs min./rang</strong> en V6, annulé si flanc/dos PU 5+) : <strong>+1 par rang (max +3)</strong></li>
                    <li>Étendard d'unité (<strong>+1 max</strong> même si plusieurs) + Grande Bannière (<strong>+1</strong> cumulable)</li>
                    <li>Supériorité numérique (PU totale supérieure) : <strong>+1</strong></li>
                    <li>Attaque de flanc / de dos / terrain surélevé : <strong>+1 / +2 / +1</strong></li>
                </ul>
                <h4 style="margin-top:10px;">Puissance d'Unité (PU — BRB p. 71) & Magie</h4>
                <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.55;">
                    <li>Infanterie / Perso à pied : <strong>1</strong> • Cavalerie : <strong>2</strong> • Ogre/Troll/Machine : <strong>3</strong> • Char : <strong>4</strong> (+1 perso) • Monstre : <strong>PV initiaux</strong> (+1 cavalier)</li>
                    <li>Dés de Pouvoir max par sort : <strong>Niveau du Sorcier + 1</strong> (Niv.1 = 2D, Niv.2 = 3D, Niv.3 = 4D, Niv.4 = 5D)</li>
                </ul>
            </div>
            <div class="sim-box">
                <h4>Tableau Officiel des Fiascos V6 (Double 1 — 2D6, BRB p. 137)</h4>
                <ul style="margin:0;padding-left:18px;font-size:12px;line-height:1.5;">
                    <li><strong>2</strong> : Explosion d'énergie — le sorcier et toute figurine en contact (ou sa monture monstrueuse/char) subissent <strong>1 touche F10</strong>.</li>
                    <li><strong>3</strong> : Déflagration — projeté d'<strong>1D6 ps</strong> (dé de dispersion), ne lance plus de sorts jusqu'à obtenir 6 sur 1D6 (touche F10 si collision).</li>
                    <li><strong>4</strong> : Perte de concentration — <strong>l'adversaire lance gratuitement</strong> l'un de ses sorts de valeur égale ou inférieure (dissipable).</li>
                    <li><strong>5</strong> : Souffle magique — renversé : pas d'attaque/tir ce tour, touché auto au CàC, aucun sort ce tour ni le suivant.</li>
                    <li><strong>6–7</strong> : Perte de contrôle — le sorcier ne peut plus lancer d'autres sorts durant cette phase.</li>
                    <li><strong>8–9</strong> : Vortex de pouvoir — tous les Dés de Pouvoir restants sont perdus, fin immédiate de la phase de magie.</li>
                    <li><strong>10</strong> : Déchiré par le pouvoir — le sorcier subit <strong>1 blessure sans aucune sauvegarde</strong>.</li>
                    <li><strong>11</strong> : Ravagé par le Chaos — perd <strong>-1 Niveau de Magie</strong> et oublie le sort (si Niv. 0 : génère encore 1D Dissip.).</li>
                    <li><strong>12</strong> : <strong>Pouvoir Irrésistible !</strong> Le sort réussit, mais le sorcier ne peut plus lancer de sorts ni générer de dés de la partie.</li>
                </ul>
            </div>
        </div>
    `, { wide: true });
}
