import { escapeHtml, usesV10Profiles, slotLabelFr } from './unit_editor.js?v=9.7';
import { battleV6Notice, openModal, showToast } from './modals.js?v=9.7';

/**
 * Tableau Officiel des Fiascos V6 (Livre de Règles p. 137 — 2D6).
 */
const V6_MISCAST_TABLE = {
    2: { title: "2 — Explosion d'énergie !", text: "Le sorcier et toute figurine en contact socle à socle (ou sa monture monstrueuse/char) subissent immédiatement 1 touche de Force 10." },
    3: { title: "3 — Déflagration !", text: "Le sorcier est projeté d'1D6 ps (dé de dispersion) et ne peut plus lancer de sorts jusqu'à obtenir 6 sur 1D6 au début d'une phase de magie. En cas de collision, touche de Force 10." },
    4: { title: "4 — Perte de concentration", text: "L'adversaire peut immédiatement lancer GRATUITEMENT l'un de ses propres sorts de valeur de lancement égale ou inférieure (dissipable normalement)." },
    5: { title: "5 — Souffle magique", text: "Le sorcier est renversé : pas d'attaque ni de tir ce tour, touché automatiquement au corps à corps, aucun sort ce tour ni au tour suivant." },
    6: { title: "6–7 — Perte de contrôle", text: "Le sorcier perd le contrôle des vents de magie et ne peut plus lancer d'autres sorts durant cette phase de magie." },
    7: { title: "6–7 — Perte de contrôle", text: "Le sorcier perd le contrôle des vents de magie et ne peut plus lancer d'autres sorts durant cette phase de magie." },
    8: { title: "8–9 — Vortex de pouvoir", text: "Tous les Dés de Pouvoir restants dans votre réserve sont immédiatement perdus et votre phase de magie prend fin." },
    9: { title: "8–9 — Vortex de pouvoir", text: "Tous les Dés de Pouvoir restants dans votre réserve sont immédiatement perdus et votre phase de magie prend fin." },
    10: { title: "10 — Déchiré par le pouvoir", text: "Le sorcier est parcouru d'énergie brute et subit 1 blessure sans aucune sauvegarde autorisée." },
    11: { title: "11 — Ravagé par le Chaos", text: "Le sorcier perd définitivement -1 Niveau de Magie et oublie le sort. S'il tombe à Niveau 0, il ne lance plus de sorts mais génère toujours 1 Dé de Dissipation." },
    12: { title: "12 — Pouvoir Irrésistible !", text: "Le sort réussit en Pouvoir Irrésistible (indissipable), mais le sorcier est vidé : il ne peut plus lancer de sorts ni générer de dés pour le reste de la bataille." },
};

/**
 * 1. ASSISTANT PHASE DE MAGIE, GÉNÉRATEUR DE SORTS & FIASCOS V6
 */
export function openMagicAssistantModal(state) {
    const ev = state.evaluation;
    const ms = ev?.magic_summary || { total_casting_dice: 2, total_dispel_dice: 2 };
    const wizards = (ev?.entries || []).filter(e => e.is_wizard || e.wizard_level > 0);
    const allLores = state.rulesBySystem[state.roster.game_system]?.lores_of_magic || [];

    const findLore = (loreName) => {
        if (!loreName) return state.lores?.[0] || allLores[0] || null;
        return allLores.find(l => l.name === loreName) || state.lores?.[0] || null;
    };

    const wizardState = wizards.map(w => {
        const lore = findLore(w.lore);
        const spells = lore?.spells || [];
        const freeSpells = spells.filter(s => s.name.startsWith('0.'));
        const rollable = spells.filter(s => !s.name.startsWith('0.'));
        return {
            uid: w.uid,
            name: w.custom_name ? `${w.custom_name} (${w.name})` : w.name,
            level: Math.max(1, w.wizard_level || 1),
            loreName: lore?.name || 'Domaine non choisi',
            freeSpells,
            rollable,
            known: [],
            maxDice: Math.max(2, (w.wizard_level || 1) + 1),
        };
    });

    const rollSpellsForWizard = (w) => {
        if (state.army?.id === 'tomb_kings') {
            w.known = [...w.rollable];
            return;
        }
        const pool = [...w.rollable];
        const picked = [];
        const targetCount = Math.min(w.level, pool.length);
        while (picked.length < targetCount && pool.length > 0) {
            const idx = Math.floor(Math.random() * pool.length);
            picked.push(pool.splice(idx, 1)[0]);
        }
        picked.sort((a, b) => a.name.localeCompare(b.name, 'fr'));
        w.known = picked;
    };

    wizardState.forEach(rollSpellsForWizard);

    const renderWizardsHtml = () => wizardState.length === 0
        ? `<div class="empty-state">Aucun sorcier dans votre liste actuelle. Ajoutez un Sorcier / Mage / Chaman / Prêtre pour générer ses sorts automatiquement, ou utilisez le lanceur de dés ci-dessous !</div>`
        : wizardState.map((w, idx) => `
            <div class="sim-box" style="margin-bottom:10px;">
                <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:6px;">
                    <div>
                        <strong style="color:var(--gold-bright);">${escapeHtml(w.name)}</strong>
                        <span class="mini-tag" style="margin-left:6px;">Niv. ${w.level} • Max ${w.maxDice}D/sort</span>
                        <span class="mini-tag slot-rare">${escapeHtml(w.loreName)}</span>
                    </div>
                    <div style="display:flex;gap:5px;">
                        <button type="button" class="btn btn-sm btn-gold btn-reroll-wiz" data-widx="${idx}">🎲 Relancer les sorts</button>
                        ${w.rollable.length > 0 && state.army?.id !== 'tomb_kings' ? `<button type="button" class="btn btn-sm btn-ghost btn-swap-sig" data-widx="${idx}" title="Échanger le dernier sort contre le sort n°1 (règle V6)">⇄ Sort n°1</button>` : ''}
                    </div>
                </div>
                ${w.freeSpells.map(s => `<div class="spell-item"><strong style="color:#8cd3ff;">${escapeHtml(s.name)}</strong> <span>${escapeHtml(s.description)}</span></div>`).join('')}
                ${w.known.map(s => `<div class="spell-item"><strong>${escapeHtml(s.name)}</strong> <span>${escapeHtml(s.description)}</span></div>`).join('')}
            </div>
        `).join('');

    const renderBody = () => `
        ${battleV6Notice(state)}
        <div style="display:flex;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
            <div class="slot-pill ok" style="flex:1;"><span class="slot-label">Réserve Pouvoir V6</span><strong class="slot-val">${ms.is_khemri_incantations ? 'Incantations Auto' : ms.total_casting_dice + ' Dés'}</strong></div>
            <div class="slot-pill ok" style="flex:1;"><span class="slot-label">Réserve Dissipation V6</span><strong class="slot-val">${ms.total_dispel_dice} Dés</strong></div>
            <div class="slot-pill" style="flex:1;"><span class="slot-label">Sorciers actifs</span><strong class="slot-val">${wizardState.length}</strong></div>
        </div>

        <h4 style="color:var(--gold-bright);margin:0 0 8px;">1. Tirage des Sorts Officiel V6</h4>
        <div id="magicWizList">${renderWizardsHtml()}</div>

        <h4 style="color:var(--gold-bright);margin:12px 0 8px;">2. Lanceur de Sorts, Pouvoir Irrésistible & Table des Fiascos V6 (BRB p. 137)</h4>
        <div class="sim-box">
            <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:10px;">
                <label style="font-size:12px;">Nombre de dés :
                    <select id="magDiceCount" style="margin-left:4px;background:var(--bg-card);color:var(--text);border:1px solid var(--border);padding:4px 8px;border-radius:5px;">
                        <option value="1">1D6</option>
                        <option value="2" selected>2D6</option>
                        <option value="3">3D6</option>
                        <option value="4">4D6</option>
                        <option value="5">5D6</option>
                        <option value="6">6D6</option>
                    </select>
                </label>
                <label style="font-size:12px;">Bonus (+1 Slann/Nécrarque…) :
                    <input type="number" id="magCastBonus" value="0" min="-3" max="5" style="width:52px;margin-left:4px;background:var(--bg-card);color:var(--text);border:1px solid var(--border);padding:4px 6px;border-radius:5px;">
                </label>
                <button type="button" class="btn btn-sm btn-gold" id="btnRollCast">⚡ Lancer les Dés</button>
                <button type="button" class="btn btn-sm btn-danger-outline" id="btnRollMiscast">💥 Jet de Fiasco (2D6)</button>
            </div>
            <div id="magRollOutput" style="font-size:12.5px;color:var(--text-muted);">Cliquez sur <strong>⚡ Lancer les Dés</strong> pour simuler un lancement ou une dissipation (détection auto Double 6 = Pouvoir Irrésistible / Double 1 = Fiasco).</div>
        </div>
    `;

    const bindWizardButtons = () => {
        document.querySelectorAll('.btn-reroll-wiz').forEach(btn => {
            btn.addEventListener('click', () => {
                const w = wizardState[parseInt(btn.dataset.widx, 10)];
                if (!w) return;
                rollSpellsForWizard(w);
                document.getElementById('magicWizList').innerHTML = renderWizardsHtml();
                bindWizardButtons();
            });
        });
        document.querySelectorAll('.btn-swap-sig').forEach(btn => {
            btn.addEventListener('click', () => {
                const w = wizardState[parseInt(btn.dataset.widx, 10)];
                if (!w || !w.rollable.length) return;
                const sig = w.rollable[0];
                if (w.known.some(s => s.name === sig.name)) {
                    showToast('Ce sorcier connaît déjà le sort n°1 !');
                    return;
                }
                if (w.known.length > 0) w.known[w.known.length - 1] = sig;
                else w.known.push(sig);
                w.known.sort((a, b) => a.name.localeCompare(b.name, 'fr'));
                document.getElementById('magicWizList').innerHTML = renderWizardsHtml();
                bindWizardButtons();
            });
        });
    };

    const bind = () => {
        bindWizardButtons();
        document.getElementById('btnRollCast')?.addEventListener('click', () => {
            const n = Math.max(1, Math.min(6, parseInt(document.getElementById('magDiceCount').value, 10) || 2));
            const bonus = parseInt(document.getElementById('magCastBonus').value, 10) || 0;
            const dice = Array.from({ length: n }, () => 1 + Math.floor(Math.random() * 6));
            const sum = dice.reduce((a, b) => a + b, 0) + bonus;
            const ones = dice.filter(d => d === 1).length;
            const sixes = dice.filter(d => d === 6).length;
            let verdict = `Total : <strong style="color:var(--gold-bright);font-size:15px;">${sum}</strong>`;
            if (sixes >= 2) {
                verdict += ` — <strong style="color:#6be696;">⚡ POUVOIR IRRÉSISTIBLE ! (Indissipable — double 6)</strong>`;
            } else if (ones >= 2) {
                verdict += ` — <strong style="color:#ff7b86;">💥 FIASCO ! (Double 1 — cliquez sur « Jet de Fiasco 2D6 »)</strong>`;
            } else if (sum <= 2) {
                verdict += ` — <span style="color:#ff9c7a;">Échec automatique (total ≤ 2 en V6)</span>`;
            }
            document.getElementById('magRollOutput').innerHTML = `
                <div>Dés : <strong>[${dice.join(' • ')}]</strong> ${bonus !== 0 ? (bonus > 0 ? `+ ${bonus}` : `${bonus}`) : ''} → ${verdict}</div>
            `;
        });
        document.getElementById('btnRollMiscast')?.addEventListener('click', () => {
            const d1 = 1 + Math.floor(Math.random() * 6);
            const d2 = 1 + Math.floor(Math.random() * 6);
            const tot = d1 + d2;
            const res = V6_MISCAST_TABLE[tot];
            document.getElementById('magRollOutput').innerHTML = `
                <div style="padding:8px;border:1px solid rgba(255,100,110,0.45);border-radius:6px;background:rgba(160,30,40,0.18);">
                    <strong style="color:#ff8b94;">💥 Fiasco V6 — Jet 2D6 : [${d1} + ${d2}] = ${escapeHtml(res.title)}</strong>
                    <div style="margin-top:4px;color:var(--text);">${escapeHtml(res.text)}</div>
                </div>
            `;
        });
    };

    openModal('🔮 Assistant Phase de Magie & Fiascos V6', renderBody());
    bind();
}

/**
 * 2. CALCULATEUR DE POINTS DE VICTOIRE & RÉSULTAT DE BATAILLE V6 (BRB p. 198)
 */
/**
 * @param {Record<string, number>} lost part perdue de chaque unité (0, 0.5 ou 1), notée en mode partie
 * @param {(() => void)|null} onBack retour à la partie en cours
 */
export function openVictoryPointsModal(state, onLogGame, lost = {}, onBack = null) {
    const ev = state.evaluation;
    const entries = ev?.entries || [];
    const ptsLimit = state.roster.points_limit || 2000;

    // État par unité : 0 = intacte, 0.5 = demi-effectif / blessé <=50%, 1 = détruite / en fuite
    const option = (uid, value, label) => `<option value="${value}"${(lost[uid] || 0) === value ? ' selected' : ''}>${label}</option>`;
    const general = entries.find(e => e.is_general);
    const bsb = entries.find(e => e.is_bsb);
    const checked = entry => entry && lost[entry.uid] === 1 ? ' checked' : '';

    const computeVerdict = (diff, formatPts) => {
        // Tableau officiel BRB V6 p. 198 adapté par tranche de format
        const mult = formatPts < 1500 ? 0.5 : (formatPts < 2000 ? 0.75 : (formatPts < 3000 ? 1.0 : 1.5));
        const drawMax = Math.round(299 * mult);
        const minorMax = Math.round(599 * mult);
        const solidMax = Math.round(1199 * mult);
        const abs = Math.abs(diff);
        if (abs <= drawMax) return { label: 'Égalité (Draw)', color: '#d8c28a' };
        const side = diff > 0 ? 'Victoire' : 'Défaite';
        const color = diff > 0 ? '#6be696' : '#ff7b86';
        if (abs <= minorMax) return { label: `${side} Mineure`, color };
        if (abs <= solidMax) return { label: `${side} Majeure`, color };
        return { label: diff > 0 ? 'Massacre (Victoire Totale) !' : 'Massacre subi (Défaite Totale)', color };
    };

    openModal('🏆 Calculateur de Points de Victoire V6 (BRB p. 198)', `
        ${onBack ? '<p><button type="button" class="btn btn-ghost" id="btnVpBack">← Retour à la partie</button></p>' : ''}
        ${battleV6Notice(state)}
        <div style="font-size:12px;color:var(--text-muted);margin-bottom:10px;">
            ${Object.keys(lost).length ? 'Les pertes notées en mode partie sont déjà reportées. ' : ''}Cochez l'état de fin de bataille de vos unités et les objectifs V6 pour calculer les <strong>Points de Victoire (PV)</strong> et le résultat officiel (Format ${ptsLimit} pts).
        </div>
        <div class="sim-grid" style="margin-bottom:12px;">
            <div class="sim-box">
                <h4>⚔️ Vos Points de Victoire gagnés</h4>
                <label class="sim-field"><span>Unités ennemies détruites / demi-effectif (pts) :</span><input type="number" id="vpEnemyUnits" value="0" min="0" max="10000" step="10"></label>
                <label class="sim-field"><span>Étendards ennemis capturés (+100 PV chacun) :</span><input type="number" id="vpMyBanners" value="0" min="0" max="20"></label>
                <label class="sim-field"><span>Quarts de table tenus (+100 PV chacun) :</span><input type="number" id="vpMyQuarters" value="0" min="0" max="4"></label>
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:6px;font-size:12px;">
                    <label class="inline-check"><input type="checkbox" id="vpEnemyGen"><span>Général ennemi tué (+100)</span></label>
                    <label class="inline-check"><input type="checkbox" id="vpEnemyBsb"><span>GB ennemie capturée (+100)</span></label>
                </div>
            </div>
            <div class="sim-box">
                <h4>🛡️ Bonus concédés à l'adversaire</h4>
                <label class="sim-field"><span>Vos étendards perdus (+100 PV chacun) :</span><input type="number" id="vpLostBanners" value="0" min="0" max="20"></label>
                <label class="sim-field"><span>Quarts de table adverses (+100 PV chacun) :</span><input type="number" id="vpEnemyQuarters" value="0" min="0" max="4"></label>
                <div style="display:flex;gap:10px;flex-wrap:wrap;margin-top:6px;font-size:12px;">
                    <label class="inline-check"><input type="checkbox" id="vpMyGen"${checked(general)}><span>Votre Général tué (+100)</span></label>
                    <label class="inline-check"><input type="checkbox" id="vpMyBsb"${checked(bsb)}><span>Votre GB capturée (+100)</span></label>
                    <label class="inline-check"><input type="checkbox" id="vpExtra100"><span>Bonus spécial Cœur Pur / Slann (+100)</span></label>
                </div>
            </div>
        </div>

        <div id="vpVerdictBox" class="sim-result-box" style="margin-bottom:12px;"></div>
        <button type="button" class="btn btn-gold" id="btnVpLog" style="margin-bottom:12px;">📓 Noter cette partie dans le journal</button>

        <h4 style="color:var(--gold-bright);margin:0 0 8px;">État de votre armée en fin de partie (${ev?.character_count ?? 0} perso. • ${ev?.unit_count ?? 0} unité(s))</h4>
        <div class="table-wrap" style="max-height:240px;overflow:auto;">
            ${entries.length === 0 ? `<div class="empty-state">Ajoutez des unités à votre liste pour suivre leurs pertes automatiquement.</div>` : `
                <table class="stat-table">
                    <thead><tr><th>Unité</th><th>Coût</th><th>État final</th><th>PV concédés</th></tr></thead>
                    <tbody>
                        ${entries.map(e => `
                            <tr>
                                <td><strong>${escapeHtml(e.custom_name || e.name)}</strong> ${e.is_general ? '👑' : ''}${e.is_bsb ? '🚩' : ''}</td>
                                <td style="color:var(--gold);">${e.costs.total} pts</td>
                                <td>
                                    <select class="vp-unit-sel" aria-label="État de ${escapeHtml(e.name)}" data-uid="${escapeHtml(e.uid)}" data-cost="${e.costs.total}" style="background:var(--bg-card);color:var(--text);border:1px solid var(--border);padding:3px 6px;border-radius:4px;font-size:11.5px;">
                                        ${option(e.uid, 0, 'Intacte (0%)')}
                                        ${option(e.uid, 0.5, '≤ 50% effectif / PV (50%)')}
                                        ${option(e.uid, 1, 'Détruite ou en fuite (100%)')}
                                    </select>
                                </td>
                                <td class="vp-unit-lost" data-uid="${escapeHtml(e.uid)}">0 PV</td>
                            </tr>
                        `).join('')}
                    </tbody>
                </table>
            `}
        </div>
    `);

    let outcome = null;
    const recalc = () => {
        let myLostUnitsVp = 0;
        document.querySelectorAll('.vp-unit-sel').forEach(sel => {
            const frac = parseFloat(sel.value) || 0;
            const cost = parseInt(sel.dataset.cost, 10) || 0;
            const lost = Math.round(cost * frac);
            myLostUnitsVp += lost;
            const cell = document.querySelector(`.vp-unit-lost[data-uid="${CSS.escape(sel.dataset.uid)}"]`);
            if (cell) cell.textContent = `${lost} PV`;
        });
        const myVp = (parseInt(document.getElementById('vpEnemyUnits').value, 10) || 0)
            + (parseInt(document.getElementById('vpMyBanners').value, 10) || 0) * 100
            + (parseInt(document.getElementById('vpMyQuarters').value, 10) || 0) * 100
            + (document.getElementById('vpEnemyGen').checked ? 100 : 0)
            + (document.getElementById('vpEnemyBsb').checked ? 100 : 0);

        const enemyVp = myLostUnitsVp
            + (parseInt(document.getElementById('vpLostBanners').value, 10) || 0) * 100
            + (parseInt(document.getElementById('vpEnemyQuarters').value, 10) || 0) * 100
            + (document.getElementById('vpMyGen').checked ? 100 : 0)
            + (document.getElementById('vpMyBsb').checked ? 100 : 0)
            + (document.getElementById('vpExtra100').checked ? 100 : 0);

        const diff = myVp - enemyVp;
        const v = computeVerdict(diff, ptsLimit);
        outcome = {
            score_for: myVp,
            score_against: enemyVp,
            result: v.label.startsWith('Égalité') ? 'draw' : (diff > 0 ? 'win' : 'loss')
        };
        document.getElementById('vpVerdictBox').innerHTML = `
            <div><div class="res-val" style="color:#6be696;">${myVp} PV</div><div class="res-lbl">Votre score</div></div>
            <div><div class="res-val" style="color:#ff999f;">${enemyVp} PV</div><div class="res-lbl">Score adverse</div></div>
            <div><div class="res-val">${diff >= 0 ? '+' : ''}${diff}</div><div class="res-lbl">Écart de PV</div></div>
            <div><div class="res-val" style="color:${v.color};font-size:15px;">${escapeHtml(v.label)}</div><div class="res-lbl">Résultat V6</div></div>
        `;
    };

    document.querySelectorAll('#modalBody input, #modalBody select').forEach(el => {
        el.addEventListener('change', recalc);
        el.addEventListener('input', recalc);
    });
    recalc();
    document.getElementById('btnVpBack')?.addEventListener('click', onBack);
    document.getElementById('btnVpLog').addEventListener('click', () => onLogGame(outcome));
}

/**
 * 3. RÉSOLVEUR DE RÉSULTAT DE COMBAT & PROBABILITÉS DE TEST DE MORAL V6 (BRB p. 73)
 */
export function openCombatResModal(state) {
    openModal('⚖️ Résolveur de Combat & Test de Moral V6 (BRB p. 73)', `
        ${battleV6Notice(state)}
        <div class="sim-grid" style="margin-bottom:12px;">
            <div class="sim-box">
                <h4>⚔️ Camp A (Votre camp)</h4>
                <label class="sim-field"><span>Blessures infligées :</span><input type="number" id="crAWounds" value="3" min="0" max="50"></label>
                <label class="sim-field"><span>Rangs complets (4 figs+, max +3) :</span><input type="number" id="crARanks" value="3" min="0" max="3"></label>
                <label class="sim-field"><span>Puissance d'Unité totale (PU) :</span><input type="number" id="crAPu" value="20" min="1" max="100"></label>
                <label class="sim-field"><span>Bonus divers (Bannière de Guerre…) :</span><input type="number" id="crAMisc" value="0" min="0" max="10"></label>
                <label class="sim-field"><span>Commandement (Cd) :</span><input type="number" id="crALd" value="8" min="2" max="10"></label>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px;font-size:11.5px;">
                    <label class="inline-check"><input type="checkbox" id="crAStd" checked><span>Étendard (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crABsb"><span>Grande Bannière (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crAFlank"><span>Flanc (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crARear"><span>Dos (+2)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crAHigh"><span>Colline (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crANeg"><span>Rangs annulés (PU 5+ flanc/dos)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crAFear"><span>Provoque la Peur</span></label>
                </div>
            </div>
            <div class="sim-box">
                <h4>🛡️ Camp B (Adversaire)</h4>
                <label class="sim-field"><span>Blessures infligées :</span><input type="number" id="crBWounds" value="1" min="0" max="50"></label>
                <label class="sim-field"><span>Rangs complets (4 figs+, max +3) :</span><input type="number" id="crBRanks" value="2" min="0" max="3"></label>
                <label class="sim-field"><span>Puissance d'Unité totale (PU) :</span><input type="number" id="crBPu" value="15" min="1" max="100"></label>
                <label class="sim-field"><span>Bonus divers :</span><input type="number" id="crBMisc" value="0" min="0" max="10"></label>
                <label class="sim-field"><span>Commandement (Cd) :</span><input type="number" id="crBLd" value="7" min="2" max="10"></label>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:6px;font-size:11.5px;">
                    <label class="inline-check"><input type="checkbox" id="crBStd" checked><span>Étendard (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBBsb"><span>Grande Bannière (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBFlank"><span>Flanc (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBRear"><span>Dos (+2)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBHigh"><span>Colline (+1)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBNeg"><span>Rangs annulés (PU 5+ flanc/dos)</span></label>
                    <label class="inline-check"><input type="checkbox" id="crBFear"><span>Provoque la Peur</span></label>
                </div>
            </div>
        </div>
        <div class="sim-box" style="margin-bottom:12px;">
            <h4>Règles spéciales du perdant pour le Test de Moral V6</h4>
            <div style="display:flex;gap:12px;flex-wrap:wrap;font-size:12px;">
                <label class="inline-check"><input type="checkbox" id="crLoserBsbReroll"><span>Relance Grande Bannière (12 ps)</span></label>
                <label class="inline-check"><input type="checkbox" id="crLoserColdBlood"><span>Sang Froid / Flegme (3D6 garde 2 plus bas)</span></label>
                <label class="inline-check"><input type="checkbox" id="crLoserStubborn"><span>Tenace (ignore malus de combat)</span></label>
                <label class="inline-check"><input type="checkbox" id="crLoserUndead"><span>Morts-Vivants / Indémoralisable (Instabilité)</span></label>
            </div>
        </div>
        <div id="crOutput" class="sim-result-box"></div>
    `);

    const prob2D6 = (target) => {
        if (target >= 12) return 1.0;
        if (target < 2) return 0.0;
        let ok = 0;
        for (let a = 1; a <= 6; a++) for (let b = 1; b <= 6; b++) if (a + b <= target) ok++;
        return ok / 36;
    };
    const prob3D6Low2 = (target) => {
        if (target >= 12) return 1.0;
        if (target < 2) return 0.0;
        let ok = 0;
        for (let a = 1; a <= 6; a++) for (let b = 1; b <= 6; b++) for (let c = 1; c <= 6; c++) {
            const arr = [a, b, c].sort((x, y) => x - y);
            if (arr[0] + arr[1] <= target) ok++;
        }
        return ok / 216;
    };

    const calc = () => {
        const puA = parseInt(document.getElementById('crAPu').value, 10) || 1;
        const puB = parseInt(document.getElementById('crBPu').value, 10) || 1;
        const scoreSide = (p, outnum) => {
            const w = parseInt(document.getElementById(`cr${p}Wounds`).value, 10) || 0;
            const r = document.getElementById(`cr${p}Neg`).checked ? 0 : Math.min(3, parseInt(document.getElementById(`cr${p}Ranks`).value, 10) || 0);
            const m = parseInt(document.getElementById(`cr${p}Misc`).value, 10) || 0;
            return w + r + m
                + (document.getElementById(`cr${p}Std`).checked ? 1 : 0)
                + (document.getElementById(`cr${p}Bsb`).checked ? 1 : 0)
                + (document.getElementById(`cr${p}Flank`).checked ? 1 : 0)
                + (document.getElementById(`cr${p}Rear`).checked ? 2 : 0)
                + (document.getElementById(`cr${p}High`).checked ? 1 : 0)
                + (outnum ? 1 : 0);
        };
        const sA = scoreSide('A', puA > puB);
        const sB = scoreSide('B', puB > puA);
        const diff = Math.abs(sA - sB);

        if (diff === 0) {
            document.getElementById('crOutput').innerHTML = `
                <div><div class="res-val">${sA}</div><div class="res-lbl">Score Camp A</div></div>
                <div><div class="res-val">${sB}</div><div class="res-lbl">Score Camp B</div></div>
                <div style="grid-column: span 2;"><div class="res-val" style="color:var(--gold-bright);">Égalité</div><div class="res-lbl">Aucun test de moral (Musicien tranche en V6)</div></div>
            `;
            return;
        }
        const winner = sA > sB ? 'A' : 'B';
        const loser = winner === 'A' ? 'B' : 'A';
        const loserLd = parseInt(document.getElementById(`cr${loser}Ld`).value, 10) || 7;
        const winnerFear = document.getElementById(`cr${winner}Fear`).checked;
        const loserFear = document.getElementById(`cr${loser}Fear`).checked;
        const winnerOutnumbers = winner === 'A' ? (puA > puB) : (puB > puA);
        const autoBreakFear = winnerFear && !loserFear && winnerOutnumbers && !document.getElementById('crLoserUndead').checked;

        let holdText = '';
        if (document.getElementById('crLoserUndead').checked) {
            holdText = `Indémoralisable — subit ${diff} PV d'Instabilité`;
        } else if (autoBreakFear) {
            holdText = `FUITE AUTOMATIQUE ! (Peur + PU supérieure V6)`;
        } else {
            const target = document.getElementById('crLoserStubborn').checked ? loserLd : (loserLd - diff);
            const pBase = document.getElementById('crLoserColdBlood').checked ? prob3D6Low2(target) : prob2D6(target);
            const pFinal = document.getElementById('crLoserBsbReroll').checked ? (pBase + (1 - pBase) * pBase) : pBase;
            holdText = target < 2 ? `0 % (Test à ${target} — échec auto en V6, pas de règle Double 1)` : `${Math.round(pFinal * 100)} % (Test ≤ ${target})`;
        }

        document.getElementById('crOutput').innerHTML = `
            <div><div class="res-val">${sA}</div><div class="res-lbl">Score Camp A</div></div>
            <div><div class="res-val">${sB}</div><div class="res-lbl">Score Camp B</div></div>
            <div><div class="res-val" style="color:var(--gold-bright);">Camp ${winner} (+${diff})</div><div class="res-lbl">Vainqueur du round</div></div>
            <div><div class="res-val" style="font-size:13.5px;color:${autoBreakFear ? '#ff7b86' : '#6be696'};">${escapeHtml(holdText)}</div><div class="res-lbl">Chances de tenir (Camp ${loser})</div></div>
        `;
    };

    document.querySelectorAll('#modalBody input').forEach(el => {
        el.addEventListener('change', calc);
        el.addEventListener('input', calc);
    });
    calc();
}

/**
 * 4. PLANIFICATEUR DE DÉPLOIEMENT & LARGEURS DE FRONT (SOCLES V6)
 */
export function openDeploymentModal(state, onCopyToNotes) {
    const ev = state.evaluation;
    const entries = ev?.entries || [];

    const parseBaseMm = (entry) => {
        const p = entry.profiles?.[0] || {};
        const raw = String(p.Socle || '').toLowerCase();
        const m = raw.match(/(\d+)\s*x\s*(\d+)/);
        if (m) return { w: parseInt(m[1], 10), d: parseInt(m[2], 10) };
        const nl = ((entry.name_en || '') + ' ' + (entry.name || '')).toLowerCase();
        if (/chariot|char/.test(nl)) return { w: 50, d: 100 };
        if (/knight|chevalier|cavalier|horse|helm|rider|boar|wolf|cold one|lancer|pistolier/.test(nl)) return { w: 25, d: 50 };
        if (/ogre|troll|kroxigor|ushabti|minotaur|tree kin/.test(nl)) return { w: 40, d: 40 };
        if (/orc|saurus|chaos warrior|bestigor/.test(nl)) return { w: 25, d: 25 };
        return { w: 20, d: 20 };
    };

    const classifyPhase = (e) => {
        const rulesTxt = (e.rules || []).map(r => r.name.toLowerCase()).join(' ');
        const nl = ((e.name_en || '') + ' ' + (e.name || '')).toLowerCase();
        if (rulesTxt.includes('éclaireur') || nl.includes('scout') || nl.includes('éclaireur') || nl.includes('caméléon')) return 6;
        if (['lord', 'hero'].includes(e.slot)) return 5;
        if (/canon|cannon|mortier|baliste|bolt thrower|catapult|trébuchet|orgue|feu d'enfer|lance-roc/.test(nl)) return 1;
        if (rulesTxt.includes('tirailleur') || rulesTxt.includes('vol') || /skirmish|tirailleur|aigle|eagle|harpie|furie|chauve-souris|ombre|shade/.test(nl)) return 2;
        if (/knight|chevalier|cavalier|char|chariot|loup|sanglier|horse|rider|helm|lancer/.test(nl)) return 4;
        return 3;
    };

    const phaseMeta = {
        1: { title: "1. Machines de guerre (toutes posées en 1 seul choix en V6 !)", icon: "💣" },
        2: { title: "2. Écrans, Tirailleurs & Volants (poser tôt pour garder l'info)", icon: "🦅" },
        3: { title: "3. Blocs d'Infanterie de ligne (centre, portée Cd Général 12 ps)", icon: "🛡️" },
        4: { title: "4. Cavalerie lourde, Chars & Unités d'impact (sur les flancs)", icon: "🐎" },
        5: { title: "5. Personnages (déployés en dernier en V6 dans/près des unités)", icon: "👑" },
        6: { title: "6. Éclaireurs (déployés après toutes les armées, à >10 ps hors LdV)", icon: "🏹" },
    };

    let frontage = 5;
    const render = () => {
        const byPhase = { 1: [], 2: [], 3: [], 4: [], 5: [], 6: [] };
        entries.forEach(e => byPhase[classifyPhase(e)].push(e));
        const drops = entries.filter(e => !['lord', 'hero'].includes(e.slot) && classifyPhase(e) !== 6).length;
        const machines = byPhase[1].length;
        const effectiveDrops = Math.max(0, drops - Math.max(0, machines - 1));

        return `
            ${battleV6Notice(state)}
            <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;margin-bottom:12px;">
                <div style="font-size:12px;color:var(--text-muted);">
                    Poses de déploiement V6 estimées : <strong style="color:var(--gold-bright);">${effectiveDrops}</strong> (machines groupées = 1 pose, personnages posés en dernier).
                </div>
                <div style="display:flex;gap:8px;align-items:center;">
                    <label style="font-size:12px;">Largeur de rangs infanterie :
                        <select id="depFrontage" style="background:var(--bg-card);color:var(--text);border:1px solid var(--border);padding:3px 7px;border-radius:5px;">
                            <option value="4" ${frontage === 4 ? 'selected' : ''}>4 figs (min. bonus rang V6)</option>
                            <option value="5" ${frontage === 5 ? 'selected' : ''}>5 figs (standard)</option>
                            <option value="6" ${frontage === 6 ? 'selected' : ''}>6 figs (front large)</option>
                        </select>
                    </label>
                    <button type="button" class="btn btn-sm btn-primary" id="btnCopyPlanToNotes">📝 Copier dans Notes</button>
                </div>
            </div>
            ${entries.length === 0 ? `<div class="empty-state">Ajoutez des unités à votre liste pour générer votre plan de déploiement V6.</div>` : Object.entries(phaseMeta).map(([ph, meta]) => {
                const list = byPhase[ph];
                if (!list.length) return '';
                return `<div class="sim-box" style="margin-bottom:10px;">
                    <h4>${meta.icon} ${meta.title}</h4>
                    <div class="table-wrap" tabindex="0" role="group" aria-label="Tableau de déploiement">
                    <table class="stat-table">
                        <thead><tr><th>Unité</th><th>Eff.</th><th>Socle V6</th><th>Formation & Emprise (mm)</th><th>Bonus rangs V6</th></tr></thead>
                        <tbody>
                            ${list.map(e => {
                                const b = parseBaseMm(e);
                                const cols = e.variable_size ? Math.min(e.size, b.w >= 40 ? Math.min(4, e.size) : frontage) : 1;
                                const rows = e.variable_size ? Math.ceil(e.size / Math.max(1, cols)) : 1;
                                const widthMm = cols * b.w;
                                const depthMm = rows * b.d;
                                const fullRanks = e.variable_size && cols >= 4 ? Math.min(3, Math.floor(e.size / cols) - 1) : 0;
                                return `<tr>
                                    <td><strong>${escapeHtml(e.custom_name || e.name)}</strong></td>
                                    <td>${e.size}</td>
                                    <td>${b.w}×${b.d} mm</td>
                                    <td>${cols}×${rows} (${widthMm}×${depthMm} mm)</td>
                                    <td>${fullRanks > 0 ? `<strong style="color:#6be696;">+${fullRanks}</strong>` : '—'}</td>
                                </tr>`;
                            }).join('')}
                        </tbody>
                    </table>
                    </div>
                </div>`;
            }).join('')}
        `;
    };

    const bind = () => {
        document.getElementById('depFrontage')?.addEventListener('change', e => {
            frontage = parseInt(e.target.value, 10) || 5;
            const mb = document.getElementById('modalBody');
            const prevScroll = mb ? mb.scrollTop : 0;
            mb.innerHTML = render();
            mb.scrollTop = prevScroll;
            bind();
        });
        document.getElementById('btnCopyPlanToNotes')?.addEventListener('click', () => {
            const byPhase = { 1: [], 2: [], 3: [], 4: [], 5: [], 6: [] };
            entries.forEach(e => byPhase[classifyPhase(e)].push(e));
            const lines = Object.entries(phaseMeta)
                .filter(([ph]) => byPhase[ph].length > 0)
                .map(([ph, m]) => `${m.title}: ${byPhase[ph].map(u => `${u.variable_size ? u.size + 'x ' : ''}${u.custom_name || u.name}`).join(', ')}`);
            onCopyToNotes(lines.join('\n'));
            showToast('Plan de déploiement copié dans vos Notes tactiques !');
        });
    };

    openModal('🗺️ Planificateur de Déploiement & Largeurs de Front V6', render(), { wide: true });
    bind();
}

/**
 * 5. CARTES D'UNITÉS DE TABLE (AIDE DE JEU COMPACTE & IMPRIMABLE V6)
 */
export function openUnitCardsModal(state) {
    const isV10 = usesV10Profiles(state);
    const ev = state.evaluation;
    const entries = ev?.entries || [];

    const cardsHtml = entries.length === 0
        ? `<div class="empty-state">Votre liste est vide. Ajoutez des unités pour générer leurs Cartes de Référence de Table.</div>`
        : `<div id="unitCardsGrid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(min(360px,100%),1fr));gap:10px;">
            ${entries.map(e => {
                const profs = [...(e.profiles || [])];
                (e.resolved_command || []).forEach(c => { if (c.profiles?.length) profs.push(...c.profiles); });
                if (e.resolved_mount?.profiles?.length) profs.push(...e.resolved_mount.profiles);
                const eq = [
                    ...(e.default_equipment || []),
                    ...(e.resolved_options || []).map(o => o.name),
                    ...(e.resolved_command || []).map(c => c.name),
                    ...(e.resolved_mount ? [`Monture : ${e.resolved_mount.name}`] : []),
                ];
                return `<div class="sim-box" style="border-color:rgba(200,157,60,0.45);page-break-inside:avoid;">
                    <div style="display:flex;justify-content:space-between;align-items:baseline;gap:6px;margin-bottom:6px;border-bottom:1px solid var(--border);padding-bottom:4px;">
                        <div>
                            <strong style="color:var(--gold-bright);font-size:13.5px;">${e.variable_size ? `${e.size}× ` : ''}${escapeHtml(e.custom_name || e.name)}</strong>
                            <div style="font-size:12px;color:var(--text-muted);">${slotLabelFr(e.slot)}${e.is_general ? ' • 👑 Général' : ''}${e.is_bsb ? ' • 🚩 Grande Bannière' : ''}${e.wizard_level > 0 ? ` • ✨ Niv.${e.wizard_level}${e.lore ? ' (' + escapeHtml(e.lore) + ')' : ''}` : ''}</div>
                        </div>
                        <strong style="color:var(--gold);white-space:nowrap;">${e.costs.total} pts</strong>
                    </div>
                    ${profs.length ? `<div class="table-wrap"><table class="stat-table" style="font-size:12px;margin-bottom:6px;">
                        <thead><tr><th>Profil</th>${isV10 ? '<th>M</th><th>E</th><th>Svg</th><th>PV</th><th>Cd</th><th>CO</th>' : '<th>M</th><th>CC</th><th>CT</th><th>F</th><th>E</th><th>PV</th><th>I</th><th>A</th><th>Cd</th><th>Svg</th>'}</tr></thead>
                        <tbody>${profs.map(p => isV10 ? `<tr>
                            <td><strong>${escapeHtml(p.name)}</strong></td>
                            <td>${escapeHtml(p.M_v10)}</td><td>${escapeHtml(p.E_v10)}</td>
                            <td>${escapeHtml((p.Svg_v10 || '-') + (p.Inv_v10 ? '/' + p.Inv_v10 + 'i' : ''))}</td>
                            <td>${escapeHtml(p.PV_v10)}</td><td>${escapeHtml(p.Cd_v10)}</td><td>${escapeHtml(p.CO_v10)}</td>
                        </tr>` : `<tr>
                            <td><strong>${escapeHtml(p.name)}</strong></td>
                            <td>${escapeHtml(p.M)}</td><td>${escapeHtml(p.CC)}</td><td>${escapeHtml(p.CT)}</td>
                            <td>${escapeHtml(p.F)}</td><td>${escapeHtml(p.E)}</td><td>${escapeHtml(p.PV)}</td>
                            <td>${escapeHtml(p.I)}</td><td>${escapeHtml(p.A)}</td><td>${escapeHtml(p.Cd)}</td>
                            <td>${escapeHtml((p.Svg || '-') + (p.Inv ? '/' + p.Inv + 'i' : ''))}</td>
                        </tr>`).join('')}</tbody>
                    </table></div>` : ''}
                    ${eq.length ? `<div style="font-size:11px;margin-bottom:4px;"><strong>Équipement :</strong> ${escapeHtml(eq.join(', '))}</div>` : ''}
                    ${(e.resolved_magic_items || []).length ? `<div style="font-size:11px;color:#e8c766;margin-bottom:4px;"><strong>Objets Magiques :</strong> ${escapeHtml(e.resolved_magic_items.map(m => `${m.name} (${m.cost})`).join(', '))}</div>` : ''}
                    ${(e.rules || []).length ? `<div style="font-size:12px;color:var(--text-muted);"><strong>Règles :</strong> ${escapeHtml(e.rules.map(r => r.name).join(' • '))}</div>` : ''}
                </div>`;
            }).join('')}
        </div>`;

    openModal(`🃏 Cartes d'Unités de Table — ${state.roster.name || state.army?.name || ''}`, `
        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">
            <span style="font-size:12px;color:var(--text-muted);">Fiches compactes prêtes à poser sur la table de jeu (sans FAQ parasites).</span>
            <button type="button" class="btn btn-sm btn-gold" id="btnPrintUnitCards">🖨️ Imprimer les Cartes</button>
        </div>
        ${cardsHtml}
    `, { wide: true });

    document.getElementById('btnPrintUnitCards')?.addEventListener('click', () => {
        const grid = document.getElementById('unitCardsGrid');
        if (!grid) return;
        const win = window.open('', '_blank', 'width=980,height=760');
        if (!win) { showToast('Autorisez les fenêtres pop-up pour imprimer les cartes.', true); return; }
        win.document.write(`<!DOCTYPE html><html lang="fr"><head><meta charset="UTF-8"><title>Cartes d'Unités — ${escapeHtml(state.roster.name)}</title>
            <style>
                body{font-family:Segoe UI,Arial,sans-serif;background:#fff;color:#111;margin:12px;}
                h2{margin:0 0 10px;border-bottom:2px solid #333;padding-bottom:4px;}
                #unitCardsGrid{display:grid;grid-template-columns:repeat(2,1fr);gap:10px;}
                .sim-box{border:1px solid #333;border-radius:6px;padding:8px;break-inside:avoid;}
                table{width:100%;border-collapse:collapse;font-size:10px;margin:4px 0;}
                th,td{border:1px solid #888;padding:2px 3px;text-align:center;}
                th{background:#eee;}
                td:first-child{text-align:left;}
            </style></head><body>
            <h2>${escapeHtml(state.roster.name)} — ${escapeHtml(state.army?.name || '')} (${ev?.total_points || 0} / ${escapeHtml(state.roster.points_limit)} pts)</h2>
            ${grid.outerHTML}
        </body></html>`);
        win.document.close();
        setTimeout(() => win.print(), 150);
    });
}

/**
 * 6. ENCODAGE / DÉCODAGE DE CODE DE PARTAGE COMPACT (UTF-8 Base64)
 */
export function encodeShareCode(roster) {
    const clean = {
        a: roster.army_id,
        ed: roster.edition_id,
        n: roster.name,
        m: roster.mode || 'standard',
        p: roster.points_limit || 2000,
        s: roster.allow_special_characters ? 1 : 0,
        c: roster.chaos_general_faction || 'mortal',
        no: roster.notes || '',
        r: Object.keys(roster.custom_rules || {}).length ? roster.custom_rules : undefined,
        e: (roster.entries || []).map(x => ({
            u: x.unit_id,
            cn: x.custom_name || undefined,
            sz: x.size,
            cc: x.custom_cost,
            o: x.options?.length ? x.options : undefined,
            cm: x.command?.length ? x.command : undefined,
            mt: x.mount || undefined,
            wl: x.wizard_level || undefined,
            l: x.lore || undefined,
            g: x.is_general ? 1 : undefined,
            b: x.is_bsb ? 1 : undefined,
            mi: x.magic_items?.length ? x.magic_items : undefined,
        }))
    };
    const json = JSON.stringify(clean);
    const bytes = new TextEncoder().encode(json);
    let bin = '';
    bytes.forEach(b => { bin += String.fromCharCode(b); });
    return 'WCV6:' + btoa(bin);
}

export function decodeShareCode(code) {
    const raw = String(code || '').trim();
    const b64 = raw.startsWith('WCV6:') ? raw.slice(5) : raw;
    const bin = atob(b64);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    const parsed = JSON.parse(new TextDecoder().decode(bytes));
    if (!parsed || !parsed.a) throw new Error('Code de partage invalide.');
    return {
        army_id: parsed.a,
        edition_id: parsed.ed,
        name: parsed.n || 'Liste partagée',
        mode: parsed.m || 'standard',
        points_limit: parsed.p || 2000,
        allow_special_characters: !!parsed.s,
        chaos_general_faction: parsed.c || 'mortal',
        notes: parsed.no || '',
        custom_rules: parsed.r || {},
        entries: (parsed.e || []).map((x, i) => ({
            uid: `sh_${Date.now().toString(36)}_${i}`,
            unit_id: x.u,
            custom_name: x.cn || '',
            size: x.sz || 1,
            custom_cost: x.cc,
            options: x.o || [],
            command: x.cm || [],
            mount: x.mt || null,
            wizard_level: x.wl || 0,
            lore: x.l || '',
            is_general: !!x.g,
            is_bsb: !!x.b,
            magic_items: x.mi || [],
        }))
    };
}
