import { escapeHtml as esc } from './unit_editor.js?v=9.7';
import { openModal, closeModal, showToast } from './modals.js?v=9.7';
import { armyPage, button, check, field, honourForm, needsDie, option, reportData, reportForm, requisitionForm, resolveForm, rollForm, rosterForm, rulesHtml, submit, unitForm } from './war_army.js?v=9.7';

// Campagnes Battle et 40K : invitation, classement, rencontres et progression des armées, dans une fenêtre de la page.

const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const plural = (n, word) => `${n} ${word}${n > 1 ? 's' : ''}`;

/**
 * @param {object} ctx
 * @param {object} ctx.state état de la page
 * @param {(id: string) => Promise<void>} ctx.loadRoster ouvre une liste enregistrée
 * @param {{code?: string, army?: string, game?: number}} ctx.start invitation à ouvrir, ou partie du journal à porter dans une armée
 */
export async function openWarModal({ state, apiGet, apiPost, loadRoster, start = {} }) {
    openModal('🏰 Campagnes Battle et 40K', '<div class="empty-state">Chargement…</div>', { full: true });
    const body = document.getElementById('modalBody');
    const get = (action, params = '') => apiGet(`action=${action}${params}`);
    let home = { campaigns: [], free_armies: [] };
    let campaign = null;
    let army = null;
    let invite = null;

    const editionName = id => state.editions.find(e => e.id === id)?.name || '';
    const show = html => { body.innerHTML = html; body.scrollTop = 0; };
    const unit = uid => army.units.find(u => u.uid === uid);

    async function op(name, params = {}, message = '') {
        const data = await apiPost('war_op', { op: name, id: campaign?.id || '', army: army?.id || '', ...params });
        home = { campaigns: data.campaigns, free_armies: data.free_armies };
        campaign = data.campaign;
        army = data.army;
        if (message) showToast(message);
        return data;
    }

    // -------------------------------------------------------------- Accueil

    function showHome() {
        campaign = null;
        army = null;
        const rows = home.campaigns.map(c => `<article class="saved-roster-row"><div class="journal-text"><strong>${esc(c.name)}</strong>
            <small>${esc([editionName(c.edition_id), plural(c.armies, 'armée'), c.is_arbiter ? 'vous arbitrez' : `arbitre : ${c.arbiter}`, c.status === 'ended' ? 'terminée' : ''].filter(Boolean).join(' · '))}</small></div>
            <div class="journal-actions">${button('open-campaign', 'Ouvrir', { cls: 'btn-gold', data: { id: c.id } })}</div></article>`).join('');
        const free = home.free_armies.map(a => `<article class="saved-roster-row"><div class="journal-text"><strong>${esc(a.name)}</strong><small>${esc(`${a.army_name} · ${editionName(a.edition_id)}`)}</small></div>
            <div class="journal-actions">${button('open-army', 'Voir', { data: { id: a.id } })}</div></article>`).join('');
        show(`<div class="war-tools">${button('create-form', '➕ Créer une campagne', { cls: 'btn-gold' })}${button('code-form', '🔑 Rejoindre avec un code')}</div>
            ${rows || '<div class="empty-state">Engagez une liste enregistrée : ses unités gagnent de l\'expérience, des honneurs et des cicatrices de partie en partie. Jouez seul, ou invitez vos adversaires avec un code.</div>'}
            ${free ? `<h4 class="war-section">Armées sans campagne</h4><p class="score-context">Leurs vétérans peuvent rejoindre une nouvelle campagne.</p>${free}` : ''}
            <p class="score-context">Pour Necromunda, les campagnes sont sur la <a href="necromunda.php">page Necromunda</a>.</p>`);
    }

    function createForm() {
        const current = state.roster.edition_id;
        const group = (system, label) => `<optgroup label="${label}">${state.editions.filter(e => e.game_system === system).map(e => option(e.id, `${e.name} (${e.years})`, e.id === current)).join('')}</optgroup>`;
        show(`<form data-war-form="create" class="war-form"><h4>Créer une campagne</h4>
            ${field('Nom', '<input name="name" type="text" maxlength="120" required>')}
            ${field('Édition jouée', `<select name="edition_id">${group('wfb', 'Battle')}${group('w40k', '40K')}</select>`)}
            ${countedField(0)}
            <p class="score-context">Vous en serez l'arbitre. Vous pourrez y engager votre propre armée.</p>${submit('Créer', 'home')}</form>`);
    }

    const countedField = value => field('Parties qui rapportent des points, par phase', `<select name="counted_games">${option(0, 'Toutes', value === 0)}${[1, 2, 3, 4, 5].map(n => option(n, `Les ${n} premières`.replace('Les 1 premières', 'La première'), n === value)).join('')}</select>`);

    const codeForm = () => show(`<form data-war-form="code" class="war-form"><h4>Rejoindre une campagne</h4>
        ${field('Code donné par l\'arbitre', '<input name="code" type="text" maxlength="20" required autocapitalize="characters" autocomplete="off" spellcheck="false">')}${submit('Continuer', 'home')}</form>`);

    async function preview(code) {
        invite = (await get('war_preview', `&code=${encodeURIComponent(code)}`)).preview;
        if (invite.status !== 'open') throw new Error('Cette campagne est terminée.');
        joinForm(invite, `<p><strong>${esc(invite.name)}</strong>, arbitrée par ${esc(invite.arbiter)}. ${invite.armies.length ? `Armées engagées : ${esc(invite.armies.join(', '))}.` : 'Vous serez la première armée engagée.'}</p>`, 'home');
    }

    function joinForm({ code = '', edition_id: edition, rosters, veterans }, intro, back) {
        if (!rosters.length) {
            show(`${intro}<div class="empty-state">Il vous faut une liste enregistrée en ${esc(editionName(edition))}, avec au moins une unité, qui ne suit pas déjà une campagne. Composez-la, sauvegardez-la, puis revenez ici.</div><div class="journal-bar">${button(back, '← Retour')}</div>`);
            return;
        }
        show(`<form data-war-form="join" data-code="${esc(code)}" class="war-form"><h4>Engager une armée</h4>${intro}
            ${field('Liste à engager', `<select name="roster_id" required data-war-change="join-roster">${rosters.map(r => option(r.id, `${r.name} (${r.army_name}, ${r.total_points} pts)`)).join('')}</select>`)}
            ${veterans.length ? `<div data-carry>${field('Vétérans', '<select name="carry"></select>')}</div>` : ''}
            <p class="score-context">Les participants verront votre pseudo, le nom de votre liste, ses unités et leur progression. Vos notes restent invisibles.</p>
            ${submit('Engager cette armée', back)}</form>`);
        body.querySelector('form').warVeterans = { rosters, veterans };
        fillVeterans(body.querySelector('form'));
    }

    /** Seuls les vétérans du même livre d'armée peuvent rejoindre la liste choisie. */
    function fillVeterans(form) {
        const box = form.querySelector('[data-carry]');
        if (!box) return;
        const { rosters, veterans } = form.warVeterans;
        const armyId = rosters.find(r => r.id === form.elements.roster_id.value).army_id;
        const list = veterans.filter(v => v.army_id === armyId);
        box.hidden = !list.length;
        form.elements.carry.innerHTML = option('', 'Repartir de zéro') + list.map(v => option(v.id, `Reprendre ${v.name}${v.campaign ? ` (${v.campaign})` : ''}`)).join('');
    }

    // -------------------------------------------------------------- Page de la campagne

    function showCampaign() {
        army = null;
        const c = campaign;
        const open = c.status === 'open';
        const mine = c.standings.filter(s => s.is_mine);
        show(`<div class="journal-bar">${button('home', '← Mes campagnes')}${c.is_arbiter ? button('settings-form', '⚙️ Gérer') : ''}</div>
            <h4 class="war-title">${esc(c.name)}</h4>
            <p class="score-context">${esc([editionName(c.edition_id), open ? `phase ${c.phase}` : 'terminée', plural(c.standings.length, 'armée'), `arbitre : ${c.arbiter}`].join(' · '))}</p>
            ${c.is_arbiter && open ? `<div class="war-invite"><div>Code d'invitation <strong>${esc(c.join_code)}</strong></div>${button('copy-invite', '🔗 Copier le lien')}</div>` : ''}
            ${c.notes ? `<div class="war-notes"><strong>Mot de l'arbitre</strong><p>${esc(c.notes).replaceAll('\n', '<br>')}</p></div>` : ''}
            <div class="war-tools">${mine.map(s => button('open-army', `Ouvrir ${esc(s.name)}`, { cls: 'btn-gold', data: { id: s.id } })).join('')}
                ${open ? button('engage-form', '➕ Engager une armée', { cls: mine.length ? 'btn-ghost' : 'btn-gold' }) : ''}</div>
            <h4 class="war-section">Classement</h4>${standings(c)}
            <h4 class="war-section">Rencontres</h4>${matches(c)}
            ${c.heroes.length ? `<h4 class="war-section">Unités les plus décorées</h4><ul class="war-log">${c.heroes.map(h => `<li><strong>${esc(h.name)}</strong> <small>${esc(h.army)}</small>
                ${[h.title, h.honours ? plural(h.honours, 'honneur') : '', h.kills ? `${plural(h.kills, 'ennemi')} détruit${h.kills > 1 ? 's' : ''}` : '', h.retired ? 'tombée' : ''].filter(Boolean).map(esc).join(' · ')}</li>`).join('')}</ul>` : ''}
            <h4 class="war-section">Dernières parties</h4>${c.feed.length ? `<ul class="war-log">${c.feed.map(f => `<li><small>${new Date(f.at).toLocaleDateString('fr-FR')}, phase ${f.phase}</small> <strong>${esc(f.army)}</strong>
                <span class="journal-result journal-${f.result}">${RESULT[f.result]}</span>${f.opponent ? ` contre ${esc(f.opponent)}` : ''}${f.scenario ? ` · ${esc(f.scenario)}` : ''}</li>`).join('')}</ul>` : '<div class="empty-state">Aucune partie notée.</div>'}
            ${rulesHtml(c.rules, state.editions)}`);
    }

    function standings(c) {
        if (!c.standings.length) return '<div class="empty-state">Aucune armée engagée.</div>';
        const isBattle = c.edition_id.startsWith('wfb');
        return `<div class="table-wrap" tabindex="0" role="region" aria-label="Classement"><table class="journal-table war-standings"><thead><tr><th scope="col">Armée</th><th scope="col">Points</th><th scope="col"><abbr title="Victoires, défaites, égalités">V / D / É</abbr></th><th scope="col">Ennemis détruits</th><th scope="col">Honneurs</th><th scope="col">Liste</th><th scope="col">Actions</th></tr></thead>
            <tbody>${c.standings.map((s, i) => `<tr${s.is_mine ? ' class="war-mine"' : ''}><th scope="row"><button type="button" class="war-link" data-war="open-army" data-id="${esc(s.id)}">${i + 1}. ${esc(s.name)}</button><small>${esc(`${s.army_name} · ${s.player}`)}</small></th>
                <td><strong>${s.points}</strong></td><td>${s.wins} / ${s.losses} / ${s.draws}</td><td>${s.kills}</td><td>${s.honours}</td><td>${s.total_points} pts</td>
                <td>${s.is_mine || c.is_arbiter ? button('leave', s.is_mine ? 'Quitter' : 'Exclure', { cls: 'btn-sm btn-danger-outline', data: { id: s.id, confirm: 1 } }) : ''}</td></tr>`).join('')}</tbody></table></div>
            <p class="score-context">${isBattle ? 'Victoire écrasante 3 points, victoire 2, égalité 1, et 1 de plus avec une armée entièrement peinte.' : 'Victoire 2 points, égalité 1. Barème du site : les croisades officielles n\'ont pas de classement.'}
            ${c.counted_games ? ` Parties comptées par phase : ${c.counted_games}.` : ''} À égalité : victoires, puis ennemis détruits.</p>`;
    }

    function matches(c) {
        const open = c.status === 'open';
        const few = c.standings.length < 2;
        const tools = c.is_arbiter && open ? `<div class="war-tools">${button('draw', `🎲 Tirer la phase ${c.phase}`, { disabled: few })}${button('match-form', '➕ Ajouter', { disabled: few })}${button('next-phase', `Passer à la phase ${c.phase + 1}`, { data: { confirm: 1 } })}</div>` : '';
        if (!c.matches.length) return `${tools}<div class="empty-state">Aucune rencontre prévue.</div>`;
        const label = m => ({ planned: 'À jouer', a: `Victoire de ${m.name_a}`, b: `Victoire de ${m.name_b}`, draw: 'Égalité' });
        return tools + [...new Set(c.matches.map(m => m.phase))].map((phase, i) => {
            const list = c.matches.filter(m => m.phase === phase);
            const left = list.filter(m => m.result === 'planned').length;
            return `<details class="war-phase"${i === 0 || left ? ' open' : ''}><summary>Phase ${phase} · ${left ? `${left} à jouer` : 'terminée'}</summary>${list.map(m => `<article class="saved-roster-row"><div class="journal-text"><strong>${esc(m.name_a)}</strong> contre <strong>${esc(m.name_b)}</strong>${m.scenario ? `<small>${esc(m.scenario)}</small>` : ''}</div>
                <div class="journal-actions">${m.can_report ? `<select data-war-change="match-result" data-match="${m.id}" aria-label="Résultat de ${esc(m.name_a)} contre ${esc(m.name_b)}">${Object.entries(label(m)).map(([v, l]) => option(v, l, v === m.result)).join('')}</select>` : `<span class="war-rank">${esc(label(m)[m.result])}</span>`}
                ${c.is_arbiter && open ? button('delete-match', 'Supprimer', { cls: 'btn-sm btn-danger-outline', data: { match: m.id, confirm: 1 } }) : ''}</div></article>`).join('')}</details>`;
        }).join('') + (open ? '<p class="score-context">Pour que les unités gagnent leur expérience, chaque joueur note la partie depuis son armée : le résultat se reporte ici.</p>' : '');
    }

    function settingsForm() {
        const c = campaign;
        show(`<form data-war-form="settings" class="war-form"><h4>Gérer la campagne</h4>${field('Nom', `<input name="name" type="text" maxlength="120" required value="${esc(c.name)}">`)}
            ${field('Mot de l\'arbitre (règles maison, dates, lieu)', `<textarea name="notes" rows="5" maxlength="5000">${esc(c.notes)}</textarea>`)}
            ${field('Phase en cours', `<input name="phase" type="number" min="1" max="99" value="${c.phase}">`)}${countedField(c.counted_games)}${submit('Enregistrer', 'campaign')}</form>
            <div class="war-tools">${c.status === 'open' ? button('status', '🏁 Terminer la campagne', { data: { status: 'ended', confirm: 1 } }) + button('new-code', '🔄 Changer le code', { data: { confirm: 1 } }) : button('status', 'Rouvrir la campagne', { data: { status: 'open' } })}
            ${button('delete-campaign', '🗑️ Supprimer la campagne', { cls: 'btn-danger-outline', data: { confirm: 1 } })}</div>
            <p class="score-context">Supprimer la campagne efface le classement et les rencontres. Les armées gardent leur progression et peuvent rejoindre une autre campagne.</p>`);
    }

    function matchForm() {
        const pick = (name, label) => field(label, `<select name="${name}" required>${option('', 'À choisir')}${campaign.standings.map(s => option(s.id, `${s.name} (${s.player})`)).join('')}</select>`);
        show(`<form data-war-form="match" class="war-form"><h4>Ajouter une rencontre, phase ${campaign.phase}</h4><div class="journal-form">${pick('army_a', 'Première armée')}${pick('army_b', 'Seconde armée')}</div>
            ${field('Scénario (facultatif)', '<input name="scenario" type="text" maxlength="120">')}${submit('Ajouter', 'campaign')}</form>`);
    }

    // -------------------------------------------------------------- Actions

    const showArmy = () => show(armyPage(army, state.editions));

    async function openCampaign(id) {
        ({ campaign } = await get('war_campaign', `&id=${encodeURIComponent(id)}`));
        showCampaign();
    }

    async function openArmy(id) {
        ({ army } = await get('war_army', `&id=${encodeURIComponent(id)}`));
        showArmy();
    }

    async function campaignOp(name, params, message) {
        await op(name, { army: '', ...params }, message);
        if (campaign) showCampaign();
        else showHome();
    }

    async function armyOp(name, params, message) {
        await op(name, params, message);
        showArmy();
    }

    async function copyInvite() {
        const url = `${location.origin}${location.pathname}?campagne=${campaign.join_code}`;
        try {
            await navigator.clipboard.writeText(url);
            showToast('Lien d\'invitation copié.');
        } catch {
            show(`${field('Lien d\'invitation', `<input type="text" readonly value="${esc(url)}">`)}<div class="journal-bar">${button('campaign', '← Retour')}</div>`);
        }
    }

    const actions = {
        home: async () => { home = await get('war_home'); showHome(); },
        campaign: showCampaign,
        army: showArmy,
        'create-form': createForm,
        'code-form': codeForm,
        'open-campaign': d => openCampaign(d.id),
        'open-army': d => openArmy(d.id),
        'copy-invite': copyInvite,
        'engage-form': () => joinForm(campaign, '', 'campaign'),
        'settings-form': settingsForm,
        'match-form': matchForm,
        draw: async () => {
            const { rest } = await op('draw_matches', { army: '' });
            showToast(rest ? `Rencontres tirées. ${rest} est au repos.` : 'Rencontres tirées.');
            showCampaign();
        },
        'next-phase': () => campaignOp('update', { phase: campaign.phase + 1 }, 'Nouvelle phase ouverte.'),
        'delete-match': d => campaignOp('delete_match', { match: Number(d.match) }, 'Rencontre supprimée.'),
        leave: d => campaignOp('leave', { army: d.id }, 'Armée retirée. Sa progression est gardée.'),
        status: d => campaignOp('update', { status: d.status }, d.status === 'ended' ? 'Campagne terminée.' : 'Campagne rouverte.'),
        'new-code': () => campaignOp('update', { new_code: true }, 'Nouveau code créé.'),
        'delete-campaign': () => campaignOp('delete', {}, 'Campagne supprimée.'),
        'report-form': () => show(reportForm(army)),
        'requisition-form': () => show(requisitionForm(army)),
        'roster-form': () => show(rosterForm(army)),
        'load-roster': async d => { await loadRoster(d.roster); closeModal(); },
        'resolve-form': d => show(resolveForm(army, unit(d.uid))),
        'honour-form': d => show(honourForm(army, unit(d.uid))),
        'roll-form': d => show(rollForm(army, unit(d.uid))),
        'unit-form': d => show(unitForm(army, unit(d.uid))),
        'drop-unit': d => armyOp('drop_unit', { uid: d.uid }, 'Unité retirée.'),
        undo: () => armyOp('undo', {}, 'Dernière partie annulée. Elle reste dans le journal.'),
        'delete-army': async () => { await op('delete_army', {}, 'Armée supprimée.'); showHome(); }
    };

    const toggle = (form, key, value) => form.querySelectorAll(`[data-${key}]`).forEach(el => { el.hidden = !el.dataset[key].split(' ').includes(value); });

    const changes = {
        'match-result': el => campaignOp('set_result', { match: Number(el.dataset.match), result: el.value }, 'Résultat enregistré.'),
        'join-roster': el => fillVeterans(el.form),
        'report-game': el => show(reportForm(army, el.value)),
        'report-match': el => {
            const planned = army.planned.find(m => m.id === Number(el.value));
            el.form.querySelectorAll('[data-free]').forEach(box => { box.hidden = !!planned; });
            if (planned && el.form.elements.scenario) el.form.elements.scenario.value = planned.scenario;
            if (planned?.result && el.form.elements.result) el.form.elements.result.value = planned.result;
        },
        'scar-choice': el => toggle(el.form, 'choice', el.value),
        'honour-kind': el => toggle(el.form, 'kind', el.value),
        'honour-trait': el => {
            const [group, index] = el.value.split('-').map(Number);
            const trait = el.value ? army.rules.traits[group].list[index] : { name: '', text: '' };
            el.form.elements.name.value = trait.name;
            el.form.elements.text.value = trait.text;
        }
    };

    const forms = {
        create: form => campaignOp('create', values(form), 'Campagne créée.'),
        code: form => preview(form.elements.code.value),
        join: async form => {
            await op('join', { ...values(form), code: form.dataset.code, army: '' }, 'Armée engagée dans la campagne.');
            showArmy();
        },
        settings: form => campaignOp('update', values(form), 'Campagne mise à jour.'),
        match: form => campaignOp('add_match', values(form), 'Rencontre ajoutée.'),
        report: form => armyOp('report', reportData(form), 'Partie portée dans la campagne.'),
        roll: async form => {
            await armyOp('roll', { uid: form.dataset.uid, die: form.elements.die.value });
            showToast(army.log[0].title);
        },
        resolve: async form => {
            await armyOp('resolve', { ...values(form), uid: form.dataset.uid });
            showToast(army.log[0].title);
        },
        honour: form => armyOp('honour', { ...values(form), uid: form.dataset.uid }, 'Honneur ajouté.'),
        requisition: form => {
            const data = values(form);
            // « indice|unité » : la cicatrice choisie désigne aussi son unité
            const cut = data.scar?.indexOf('|');
            return armyOp('requisition', { ...data, kind: form.dataset.kind, ...(data.scar ? { scar_index: Number(data.scar.slice(0, cut)), uid: data.scar.slice(cut + 1) } : {}) }, 'Réquisition achetée.');
        },
        unit: form => {
            const checked = name => [...form.querySelectorAll(`[name="${name}"]:checked`)].map(el => Number(el.value));
            return armyOp('edit_unit', {
                ...values(form), uid: form.dataset.uid, progresses: form.elements.progresses.checked, retired: form.elements.retired.checked,
                drop_honours: checked('drop_honours'), drop_scars: checked('drop_scars')
            }, 'Fiche corrigée.');
        },
        roster: form => armyOp('link_roster', values(form), 'Nouvelle liste suivie.')
    };
    const values = form => Object.fromEntries(new FormData(form));

    async function run(task) {
        try {
            await task();
        } catch (err) {
            showToast(err.message, true);
        }
    }

    // La fenêtre est partagée avec les autres outils : on n'écoute que nos propres éléments.
    body.onclick = event => {
        const el = event.target.closest('[data-war]');
        if (!el) return;
        if (el.dataset.confirm && !el.dataset.armed) {
            const label = el.textContent;
            el.dataset.armed = '1';
            el.textContent = 'Confirmer ?';
            setTimeout(() => { delete el.dataset.armed; el.textContent = label; }, 3500);
            return;
        }
        run(() => actions[el.dataset.war](el.dataset));
    };
    body.onchange = event => {
        const el = event.target;
        const box = el.closest('[data-report]');
        if (box && el.name === 'status') {
            box.querySelector('[data-die]').hidden = !needsDie(army, unit(box.dataset.report), el.value);
        } else if (el.dataset.warChange) {
            run(() => changes[el.dataset.warChange](el)).then(() => {
                // Un résultat refusé reprend sa valeur enregistrée
                if (el.dataset.warChange === 'match-result' && el.isConnected && campaign) showCampaign();
            });
        }
    };
    body.onsubmit = async event => {
        const form = event.target.closest('[data-war-form]');
        if (!form) return;
        event.preventDefault();
        const send = form.querySelector('[type="submit"]');
        send.disabled = true;
        await run(() => forms[form.dataset.warForm](form));
        send.disabled = false;
    };

    if (start.code) {
        await preview(start.code);
    } else if (start.army) {
        await openArmy(start.army);
        show(reportForm(army, start.game));
    } else {
        home = await get('war_home');
        showHome();
    }
}
