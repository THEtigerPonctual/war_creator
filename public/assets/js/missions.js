import { escapeHtml as esc } from './unit_editor.js?v=9.5';
import { openModal } from './modals.js?v=9.5';

// Tirage au sort de la mission et du terrain, selon l'édition de la liste ouverte.

const pick = list => list[Math.floor(Math.random() * list.length)];
const die = () => 1 + Math.floor(Math.random() * 6);

const PITCHED_V5 = ['Bataille rangée (Pitched Battle)', 'Dispositions secrètes (Secret Dispositions)', 'Rencontre (Meeting Engagement)', 'Attaque surprise (Surprise Attack)',
    'Attaque de flanc (Flank Attack)', 'Embuscade (Ambush)', 'Dernier carré (Last Stand)', 'Percée (Break Through)', 'Chasse au trésor (Treasure Hunt)', 'Bataille de tournoi (Tournament Battle)'];
// Bataille rangée sort sur 1 ou 2
const PITCHED_V6 = ['Bataille rangée (Pitched Battle)', 'Bataille rangée (Pitched Battle)', 'Percée (Breakthrough)', 'Rencontre (Meeting Engagement)', 'Attaque de flanc (Flank Attack)', 'Capture (Capture)'];
const DEPLOY_CARDS = ['Tipping Point', 'Sweeping Engagement', 'Search and Destroy', 'Hammer and Anvil', 'Dawn of War', 'Crucible of Battle'];

/** Réserve de missions du Chapter Approved Tournament Companion 1.5 : mission, déploiement, dispositions de terrain conseillées. */
const POOL_V10 = [
    ...['Take and Hold', 'Supply Drop', 'Linchpin', 'Scorched Earth'].map(m => [m, 'Tipping Point', [1, 2, 4, 6, 7, 8]]),
    ...['Take and Hold', 'Hidden Supplies', 'Purge the Foe', 'Supply Drop'].map(m => [m, 'Hammer and Anvil', [1, 7, 8]]),
    ...['Hidden Supplies', 'Linchpin', 'Scorched Earth', 'Take and Hold'].map(m => [m, 'Search and Destroy', [1, 2, 3, 4, 6]]),
    ...['Purge the Foe', 'Hidden Supplies', 'Terraform', 'Scorched Earth'].map(m => [m, 'Crucible of Battle', [1, 2, 4, 6, 8]]),
    ...['Supply Drop', 'Terraform'].map(m => [m, 'Sweeping Engagement', [3, 5]]),
    ...['Linchpin', 'Purge the Foe'].map(m => [m, 'Dawn of War', [5]])
];

/** V11, Event Companion 1.3 : la mission d'un joueur dépend de sa Force Disposition (ligne) et de celle d'en face (colonne). */
const DISPOSITIONS = ['Take and Hold', 'Purge the Foe', 'Disruption', 'Reconnaissance', 'Priority Assets'];
const MATRIX_V11 = [
    ['Battlefield Dominance', 'Immovable Object', 'Determined Acquisition', 'Purge and Secure', 'Inescapable Dominion'],
    ['Unstoppable Force', 'Meatgrinder', 'Punishment', 'Consecrate', "Destroyer's Wrath"],
    ['Death Trap', 'Delaying Action', 'Outmanoeuvre', 'Smoke and Mirrors', 'Locate and Deny'],
    ['Reconnaissance Sweep', 'Triangulation', 'Surveil the Foe', 'Gather Intel', 'Search and Scour'],
    ['Secure Asset', 'Vital Link', 'Extract Relic', 'Vanguard Operation', 'Sabotage']
];

const simple = (missions, source, deployments = null) => ({ source, draw: () => ({ mission: pick(missions), deployment: deployments ? pick(deployments) : '' }) });
const V5_40K = [['Seize Ground', 'Capture and Control', 'Annihilation'], ['Pitched Battle', 'Spearhead', 'Dawn of War']];
const V7_40K = [['Crusade', 'Purge the Alien', 'The Scouring', 'Big Guns Never Tire', "The Emperor's Will", 'The Relic'], ['Dawn of War', 'Hammer and Anvil', 'Vanguard Strike']];
const borrowed = edition => `Faute de table vérifiée pour cette édition, le tirage utilise les missions de la ${edition}.`;

const MISSIONS = {
    wfb_v4: simple(PITCHED_V5, borrowed('V5')),
    wfb_v5: simple(PITCHED_V5, 'Les dix scénarios du livre de bataille V5.'),
    wfb_v6: simple(PITCHED_V6, 'Table du livre de règles V6 : scénarios à armées égales, bataille rangée sur 1 ou 2.'),
    wfb_v7: simple(PITCHED_V6, borrowed('V6')),
    wfb_v8: simple(['Ligne de bataille (Battleline)', "Attaque à l'aube (Dawn Attack)", 'Bataille pour le col (Battle for the Pass)', 'Sang et gloire (Blood and Glory)', 'Rencontre (Meeting Engagement)', 'La tour de guet (The Watchtower)'],
        'Les six batailles rangées du livre de règles V8.'),
    wfb_tow: simple(['Bataille ouverte (Open Battle)', 'Point de rupture (Break Point)', 'Attaque de flanc (Flank Attack)', 'Rencontre (Meeting Engagement)', 'Col de montagne (Mountain Pass)', 'Commandement (Command & Control)'],
        'Les six batailles rangées du livre de règles The Old World.'),
    w40k_v5: simple(V5_40K[0], 'Les trois missions standard et les trois déploiements de la V5.', V5_40K[1]),
    w40k_v6: simple(V7_40K[0], borrowed('V7'), V7_40K[1]),
    w40k_v7: simple(V7_40K[0], 'Missions Guerre Éternelle (Eternal War) et déploiements de la V7.', V7_40K[1]),
    w40k_v8: simple(['Crusade', 'Scorched Earth', 'Ascension', 'Front-Line Warfare', 'The Four Pillars', 'Lockdown'], 'Missions Guerre Éternelle de Chapter Approved 2019.',
        ['Dawn of War', 'Hammer and Anvil', 'Vanguard Strike', 'Search and Destroy', 'Spearhead Assault', 'Front-line Assault']),
    w40k_v9: simple(['Retrieval Mission', 'Front-Line Warfare', 'The Four Pillars', "No Man's Land", 'Scorched Earth', 'Vital Intelligence'],
        'Missions Force de Frappe du livre de règles V9 : chacune a son propre plan de déploiement.'),
    w40k_v10: {
        source: 'Réserve de 20 missions du Chapter Approved Tournament Companion.',
        link: 'https://assets.warhammer-community.com/eng_11-02_wh40k_core&key_chapter_approved_tournament_companion-fzhlwjzwf4-agxpall6br.pdf',
        officialTerrain: true,
        draw: () => {
            const [mission, deployment, layouts] = pick(POOL_V10);
            return { mission, deployment, layout: `Disposition de terrain ${pick(layouts)}` };
        }
    },
    w40k_v11: {
        source: "Missions du Warhammer Event Companion : chaque joueur a la sienne, selon les deux Force Dispositions. Le plan A, B ou C fixe le terrain et le déploiement.",
        link: 'https://assets.warhammer-community.com/eng_14-10_wh40k_event_companion-rdwnqprl4c-nj8oqogadv.pdf',
        officialTerrain: true,
        dispositions: true,
        draw: ({ mine, theirs }) => {
            const me = DISPOSITIONS.includes(mine) ? DISPOSITIONS.indexOf(mine) : Math.floor(Math.random() * 5);
            const foe = DISPOSITIONS.includes(theirs) ? DISPOSITIONS.indexOf(theirs) : Math.floor(Math.random() * 5);
            return {
                mission: MATRIX_V11[me][foe], foeMission: MATRIX_V11[foe][me], deployment: '', layout: `Plan ${pick(['A', 'B', 'C'])}`,
                sides: `${DISPOSITIONS[me]} contre ${DISPOSITIONS[foe]}`
            };
        }
    }
};
export function missionTable(editionId) {
    return MISSIONS[editionId] || (editionId.startsWith('w40k')
        ? { ...MISSIONS.w40k_v5, source: borrowed('V5') }
        : { ...MISSIONS.wfb_v5, source: borrowed('V5') });
}

// Terrain : 2D6 sur la table de Battle V5, sur celle de la V8, ou liste du site pour 40K avant la V10
const TERRAIN_V5 = { 2: 'Rivière profonde ou lac', 3: 'Rivière ou ruisseau', 4: 'Terrain difficile', 5: 'Colline escarpée', 6: 'Bois', 7: 'Colline ou bois, au choix', 8: 'Colline', 9: 'Murs, haies ou clôtures', 10: 'Maison ou tour', 11: 'Village', 12: 'Terrain très difficile' };
const TERRAIN_V8 = { 2: "Village de l'Ordre", 3: 'Sanctuaire', 4: 'Édifice sinistre', 5: 'Colline', 6: 'Bâtiment', 7: 'Forêt mystérieuse', 8: 'Obstacles', 9: 'Rivière mystérieuse', 10: 'Mystère magique', 11: 'Marais', 12: 'Campement de la Destruction' };
const TERRAIN_40K = ['Ruines', 'Ruines', 'Ruines', 'Cratères', 'Bois', 'Barricades', 'Colline', 'Conteneurs', 'Bâtiment fortifié', 'Épave de véhicule'];
const isRiver = name => /^Rivière/.test(name);

function terrainRules(editionId) {
    if (editionId === 'wfb_v8') return { table: TERRAIN_V8, count: () => die() + 4, source: 'D6+4 éléments, table de terrain aléatoire de la V8.' };
    if (editionId === 'wfb_tow') return { table: TERRAIN_V5, count: () => 6, source: 'Un élément par tranche de 12 pouces du grand bord, soit 6 pour une table de 6 pieds. Types tirés sur la table de Battle V5.' };
    if (editionId.startsWith('wfb')) return { table: TERRAIN_V5, count: () => 6, source: `Types tirés sur la table de Battle V5. Le nombre d'éléments est une proposition du site.` };
    return { list: TERRAIN_40K, count: () => 6 + Math.floor(Math.random() * 3), source: "Proposition du site, ce n'est pas une table officielle." };
}

/** Éléments de décor répartis sur six zones, chaque zone servant avant qu'une autre ne resserve. */
export function drawTerrain(editionId) {
    const rules = terrainRules(editionId);
    const pieces = [];
    const count = rules.count();
    let zones = [];
    while (pieces.length < count) {
        const name = rules.list ? pick(rules.list) : rules.table[die() + die()];
        // Une seule rivière par table
        if (isRiver(name) && pieces.some(p => isRiver(p.name))) continue;
        if (!zones.length) zones = [0, 1, 2, 3, 4, 5];
        pieces.push({ name, zone: zones.splice(Math.floor(Math.random() * zones.length), 1)[0] });
    }
    return pieces;
}

/** Résumé d'un tirage pour le champ « Scénario » du journal. */
export const drawTitle = draw => [draw.mission, draw.deployment, draw.layout].filter(Boolean).join(', ').slice(0, 120);

export function drawHtml(draw) {
    const fact = (label, value) => value ? `<div><dt>${label}</dt><dd>${esc(value)}</dd></div>` : '';
    return `<dl class="draw-facts">${fact(draw.foeMission ? 'Votre mission' : 'Mission', draw.mission)}${fact('Mission adverse', draw.foeMission)}
            ${fact('Force Dispositions', draw.sides)}${fact('Déploiement', draw.deployment)}${fact('Terrain', draw.layout)}</dl>
        ${draw.terrain?.length ? `<div class="draw-map" role="group" aria-label="Décors sur la table, vue de dessus">${[0, 1, 2, 3, 4, 5].map(zone =>
            `<ul>${draw.terrain.filter(p => p.zone === zone).map(p => `<li>${esc(p.name)}</li>`).join('')}</ul>`).join('')}</div>` : ''}`;
}

/**
 * @param {object} ctx
 * @param {string} ctx.editionId édition jouée
 * @param {string} ctx.editionName
 * @param {object|null} ctx.current tirage déjà retenu pour la partie
 * @param {(draw: object) => void} ctx.onUse garde le tirage pour la partie en cours
 */
export function openDrawModal({ editionId, editionName, current = null, onUse }) {
    const table = missionTable(editionId);
    const sides = { mine: '', theirs: '' };
    const roll = keep => ({
        ...(keep === 'mission' ? { ...draw, terrain: null } : table.draw(sides)),
        terrain: table.officialTerrain ? null : keep === 'terrain' ? draw.terrain : drawTerrain(editionId)
    });
    let draw = current;
    if (!draw) draw = roll();

    openModal('🎲 Mission et terrain', '');
    const body = document.getElementById('modalBody');
    const side = (key, label) => `<label class="journal-field"><span>${label}</span><select data-side="${key}">
        <option value="">Au hasard</option>${DISPOSITIONS.map(d => `<option${sides[key] === d ? ' selected' : ''}>${d}</option>`).join('')}</select></label>`;
    const render = () => {
        body.innerHTML = `<p class="score-context">${esc(editionName)}</p>
            ${table.dispositions ? `<div class="journal-form">${side('mine', 'Votre Force Disposition')}${side('theirs', "Celle de l'adversaire")}</div>` : ''}
            <div role="status">${drawHtml(draw)}</div>
            <div class="journal-bar">
                <button type="button" class="btn btn-gold" data-draw="use">✔️ Jouer cette mission</button>
                <button type="button" class="btn btn-ghost" data-draw="${table.officialTerrain ? 'all' : 'mission'}">🎲 ${table.officialTerrain ? 'Tirer à nouveau' : 'Autre mission'}</button>
                ${table.officialTerrain ? '' : '<button type="button" class="btn btn-ghost" data-draw="terrain">🎲 Autre terrain</button>'}
            </div>
            <p class="score-context">${esc(table.source)}${table.link ? ` <a href="${esc(table.link)}" target="_blank" rel="noreferrer">Voir les plans officiels (PDF, en anglais)</a>` : ''}
                ${table.officialTerrain ? '' : `<br>Terrain : ${esc(terrainRules(editionId).source)}`}
                ${editionId.startsWith('w40k') ? '<br>Les noms sont ceux des cartes anglaises.' : ''}</p>`;
    };
    body.oninput = null;
    body.onchange = event => {
        if (!event.target.dataset.side) return;
        sides[event.target.dataset.side] = event.target.value;
        draw = roll();
        render();
    };
    body.onclick = event => {
        const what = event.target.closest('[data-draw]')?.dataset.draw;
        if (!what) return;
        if (what === 'use') {
            onUse(draw);
            return;
        }
        // « Autre mission » garde le terrain, « Autre terrain » garde la mission
        draw = roll(what === 'mission' ? 'terrain' : what === 'terrain' ? 'mission' : '');
        render();
        body.querySelector(`[data-draw="${what}"]`)?.focus();
    };
    render();
}
