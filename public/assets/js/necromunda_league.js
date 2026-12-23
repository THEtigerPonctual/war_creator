import { closeModal, openModal, showToast } from './modals.js?v=9.8';
import { escapeHtml as esc } from './unit_editor.js?v=9.8';
import { bothNames, button, check, field, gangMeta, num, option, phaseName, territory } from './necromunda_views.js?v=9.8';

// Campagnes partagées : page de la campagne, invitation, classement et rencontres.

const RESULT = { win: 'Victoire', loss: 'Défaite', draw: 'Égalité' };
const plural = (n, word) => `${n} ${word}${n > 1 ? 's' : ''}`;

// ------------------------------------------------------------------ Accueil

export function homeSection(state) {
    const list = state.campaigns.length
        ? `<div class="gang-list">${state.campaigns.map(c => `<article class="saved">
            <span class="pick-emblem" aria-hidden="true">🏆</span>
            <div class="saved-text"><strong>${esc(c.name)}</strong>
                <small>${plural(c.gangs, 'gang')} · ${c.is_arbiter ? 'vous arbitrez' : `arbitre : ${esc(c.arbiter)}`}${c.status === 'ended' ? ' · terminée' : ''}</small></div>
            <div class="actions">${button('open-campaign', 'Ouvrir', { cls: 'btn-gold', data: { id: c.id } })}</div>
        </article>`).join('')}</div>`
        : '<p class="empty">Jouez à plusieurs : l\'arbitre crée la campagne et donne son code, chaque joueur y engage son gang, et le classement se met à jour tout seul.</p>';
    return `<section><h2>Campagnes entre joueurs</h2>${list}
        <div class="toolbar">${button('new-campaign', '➕ Créer une campagne', { cls: 'btn-primary' })}${button('join-form', '🔑 Rejoindre avec un code')}</div></section>`;
}

// ------------------------------------------------------------------ Page de la campagne

export function leaguePage(state) {
    const c = state.league;
    const open = c.status === 'open';
    const mine = c.standings.filter(s => s.is_mine);
    return `<header class="gang-head">
            <span class="gang-emblem" aria-hidden="true">🏆</span>
            <div><h2>${esc(c.name)}</h2>
            <p class="muted">${open ? 'Campagne en cours' : 'Campagne terminée'} · ${plural(c.standings.length, 'gang')} · arbitre : ${esc(c.arbiter)}</p></div>
        </header>
        ${c.is_arbiter && open ? invite(c) : ''}
        ${c.notes ? `<div class="notice league-notes"><strong>Mot de l'arbitre</strong><p>${esc(c.notes).replaceAll('\n', '<br>')}</p></div>` : ''}
        <div class="toolbar">
            ${mine.map(s => button('open-gang', `Ouvrir ${esc(s.name)}`, { cls: 'btn-gold', data: { id: s.id } })).join('')}
            ${open ? button('engage-form', '➕ Engager un gang') : ''}
            ${c.is_arbiter ? button('league-settings', '⚙️ Gérer la campagne') : ''}
        </div>
        ${open && !c.is_arbiter ? mine.map(s => check(`data-change="league-consent" data-gang="${esc(s.id)}"`, `L'arbitre peut porter les résultats de campagne dans <strong>${esc(s.name)}</strong> (crédits, réputation, territoires)`, s.arbiter_writes)).join('') : ''}
        <section><h3>Classement</h3>${standings(state)}</section>
        <section><h3>Rencontres</h3>${matches(c)}</section>
        <section><h3>Territoires</h3>${territories(state)}</section>
        <section><h3>Dernières batailles</h3>${feed(c)}</section>`;
}

const invite = c => `<section class="next-step"><div><h2>Code d'invitation : <span class="join-code">${esc(c.join_code)}</span></h2>
    <p>Envoyez le lien ou le code aux joueurs. Chacun engage ensuite son propre gang.</p></div>
    <div class="actions">${button('copy-invite', '🔗 Copier le lien', { cls: 'btn-gold' })}</div></section>`;

function standings(state) {
    const c = state.league;
    if (!c.standings.length) return '<p class="empty">Aucun gang engagé pour l\'instant.</p>';
    const { triumphs } = state.rules;
    const canRemove = s => c.is_arbiter || s.is_mine;
    return `<div class="table-scroll" tabindex="0" role="region" aria-label="Classement de la campagne"><table class="league-table">
        <thead><tr><th scope="col">Gang</th><th scope="col">${state.rules.manual ? 'Classements' : 'Triomphes'} en tête</th><th scope="col" class="nowrap"><abbr title="Victoires, défaites, égalités">V / D / É</abbr></th>
            ${triumphs.map(t => `<th scope="col">${esc(t.fr)}</th>`).join('')}<th scope="col">Valeur</th><th scope="col"><span class="sr-only">Actions</span></th></tr></thead>
        <tbody>${c.standings.map((s, i) => `<tr${s.is_mine ? ' class="mine"' : ''}>
            <th scope="row"><div><span class="rank">${i + 1}</span><span>
                <button type="button" class="link" data-act="open-gang" data-id="${esc(s.id)}">${gangMeta(state, s.gang_id).emblem} ${esc(s.name)}</button>
                <small>${esc(s.player)} · ${esc(phaseName(state, s.phase))}${['creation', 'ended'].includes(s.phase) ? '' : `, cycle ${s.cycle}`}</small></span></div></th>
            <td><strong>${s.leads.length}</strong></td>
            <td class="nowrap">${s.wins} / ${s.losses} / ${s.draws}</td>
            ${triumphs.map(t => `<td${s.leads.includes(t.id) ? ` class="lead" title="En tête : ${esc(t.name)}"` : ''}>${num(s.scores[t.id])}${s.leads.includes(t.id) ? ' ★' : ''}</td>`).join('')}
            <td>${num(s.rating)}</td>
            <td>${canRemove(s) ? button('league-remove', s.is_mine ? 'Quitter' : 'Exclure', { cls: 'btn-danger-outline', data: { gang: s.id, confirm: 1 } }) : ''}</td>
        </tr>`).join('')}</tbody></table></div>
        <p class="muted">★ : en tête de cette colonne. Classement selon le nombre de colonnes en tête, puis les victoires, la réputation et la richesse. Les chiffres viennent des gangs sauvegardés par les joueurs.</p>`;
}

function matches(c) {
    const open = c.status === 'open';
    const tools = c.is_arbiter && open
        ? `<div class="toolbar">${button('draw-form', '🎲 Tirer un cycle', { disabled: c.standings.length < 2 })}${button('match-form', '➕ Ajouter une rencontre', { disabled: c.standings.length < 2 })}</div>` : '';
    if (!c.matches.length) return `${tools}<p class="empty">Aucune rencontre prévue.${c.is_arbiter ? '' : ' L\'arbitre les ajoutera ici.'}</p>`;
    const cycles = [...new Set(c.matches.map(m => m.cycle))];
    const label = m => ({ planned: 'À jouer', a: `Victoire de ${m.name_a}`, b: `Victoire de ${m.name_b}`, draw: 'Égalité' });
    return tools + cycles.map((cycle, i) => {
        const list = c.matches.filter(m => m.cycle === cycle);
        const left = list.filter(m => m.result === 'planned').length;
        // L'arbitre ne peut saisir une bataille que pour des gangs qui ont lancé leur campagne
        const toLaunch = m => c.standings.filter(s => [m.gang_a, m.gang_b].includes(s.id) && s.phase === 'creation').map(s => s.name);
        return `<details class="cycle-matches"${i === 0 || left ? ' open' : ''}><summary>Cycle ${cycle} · ${left ? `${left} à jouer` : 'terminé'}</summary><ul class="rows">${list.map(m => `<li class="split">
            <span><strong>${esc(m.name_a)}</strong> contre <strong>${esc(m.name_b)}</strong>${m.scenario ? `<small>${esc(m.scenario)}</small>` : ''}${c.is_arbiter && open && m.result === 'planned' && m.waiting.length ? `<small>Saisie par l'arbitre : accord attendu pour ${esc(m.waiting.join(' et '))}.</small>` : ''}${c.is_arbiter && open && m.result === 'planned' && !m.waiting.length && toLaunch(m).length ? `<small>Saisie par l'arbitre : campagne à lancer par le joueur pour ${esc(toLaunch(m).join(' et '))}.</small>` : ''}</span>
            <span class="actions">${m.can_report && open
                ? `<select data-change="match-result" data-match="${m.id}" aria-label="Résultat de ${esc(m.name_a)} contre ${esc(m.name_b)}">${Object.entries(label(m)).map(([v, l]) => option(v, l, v === m.result)).join('')}</select>`
                : `<span class="tag">${esc(label(m)[m.result])}</span>`}
            ${c.is_arbiter && open && m.result === 'planned' && !m.waiting.length && !toLaunch(m).length ? button('battle-entry', '⚔️ Saisir la bataille', { cls: 'btn-gold', data: { match: m.id } }) : ''}
            ${m.applied ? '<span class="muted">Portée dans les deux gangs</span>' : ''}
            ${m.applied && c.is_arbiter && open ? button('cancel-battle', '↩️ Annuler la bataille', { data: { match: m.id, confirm: 1 } }) : ''}
            ${c.is_arbiter && open && !m.applied ? button('delete-match', 'Supprimer', { cls: 'btn-danger-outline', data: { match: m.id, confirm: 1 } }) : ''}</span>
        </li>`).join('')}</ul></details>`;
    }).join('');
}

function territories(state) {
    const c = state.league;
    const edit = c.is_arbiter && c.status === 'open';
    const name = id => bothNames(territory(state, id));
    return `<ul class="rows">
        <li class="split"><span><strong>Libres</strong><small>${c.territories.length ? '' : 'Aucun territoire à conquérir pour l\'instant.'}</small></span>
            <span class="actions">${c.territories.map(id => `<span class="tag">${esc(name(id))}</span>${edit ? button('remove-territory', '✕', { cls: 'btn-danger-outline', data: { territory: id, confirm: 1 }, title: `Retirer ${name(id)}` }) : ''}`).join('')}
            ${edit ? button('territory-form', '➕ Ajouter') : ''}</span></li>
        ${c.standings.filter(s => s.territories.length).map(s => `<li class="split"><strong>${esc(s.name)}</strong><span class="actions">${s.territories.map(id => `<span class="tag">${esc(name(id))}</span>`).join('')}</span></li>`).join('')}</ul>
        <p class="muted">Un territoire libre, ou tenu par le perdant, passe au vainqueur quand l'arbitre saisit la bataille.</p>`;
}

const feed = c => c.feed.length
    ? `<ul class="rows">${c.feed.map(f => `<li class="split"><span><strong>${esc(f.gang)}</strong> · ${esc(f.title)}
        <small>Cycle ${f.cycle} · ${new Date(f.at).toLocaleDateString('fr-FR')}</small></span><span class="tag tag-${esc(f.result)}">${RESULT[f.result] || ''}</span></li>`).join('')}</ul>`
    : '<p class="empty">Les batailles saisies par les joueurs apparaîtront ici.</p>';

// ------------------------------------------------------------------ Fenêtres

const submit = label => `<div class="toolbar"><button type="submit" class="btn btn-gold">${label}</button></div>`;
const cycleField = c => field('Cycle', `<input type="number" name="cycle" min="1" max="99" required value="${Math.max(1, ...c.standings.map(s => s.cycle))}">`);
const gangSelect = (c, name, label) => field(label, `<select name="${name}" required>${option('', 'À choisir', true, true)}${c.standings.map(s => option(s.id, `${s.name} (${s.player})`)).join('')}</select>`);

function joinForm({ code, name, arbiter, gangs, available }) {
    if (!available.length) {
        return '<p>Tous vos gangs sauvegardés suivent déjà une campagne, ou vous n\'en avez pas encore. Fondez un gang, sauvegardez-le, puis revenez avec le code.</p>';
    }
    return `<form data-form="league-join" data-code="${esc(code)}">
        ${name ? `<p><strong>${esc(name)}</strong>, arbitrée par ${esc(arbiter)}. ${gangs.length ? `Gangs engagés : ${esc(gangs.join(', '))}.` : 'Vous serez le premier gang engagé.'}</p>` : ''}
        ${field('Gang à engager', `<select name="gang_id" required>${available.map(g => option(g.id, g.name)).join('')}</select>`)}
        <p class="muted">Les participants et l'arbitre verront votre pseudo et pourront consulter ce gang, même s'il est privé. Vos notes de gang restent invisibles.</p>
        ${check('name="arbiter_writes" value="1"', 'Autoriser l\'arbitre à porter le résultat des rencontres dans ce gang : crédits, réputation, territoires et totaux. Vous notez vous-même l\'XP et les blessures. Modifiable à tout moment.', false)}
        ${submit('Engager ce gang')}</form>`;
}

/** Saisie unique d'une rencontre pour les deux gangs. */
function battleEntry(state, m) {
    const c = state.league;
    const gangOf = side => c.standings.find(s => s.id === m[`gang_${side}`]);
    const stakes = (from, ids) => ids.map(id => territory(state, id)).filter(t => !t.fixed).map(t => option(`${from}:${t.id}`, bothNames(t))).join('');
    const side = s => {
        const gang = gangOf(s);
        const reward = state.rules.campaign.rewards?.[gang.phase === 'takeover' ? 'takeover' : 'occupation'];
        return `<fieldset class="report"><legend><strong>${esc(gang.name)}</strong></legend>
            ${field('Ennemis mis Hors de Combat', `<input type="number" name="ooa_${s}" min="0" max="99" value="0">`)}
            ${reward ? field('Récompense en crédits', `<input type="number" name="credits_${s}" min="10" max="120" step="10" placeholder="Lancer pour moi">`, `Victoire ${reward.win}, défaite ou égalité ${reward.loss}`)
                + check(`name="side_job_${s}" value="1"`, `Mission secondaire réussie (${reward.side_job} crédits)`)
            : field('Crédits gagnés', `<input type="number" name="credits_${s}" min="0" max="10000" value="0">`)
                + field('Réputation (+ ou -)', `<input type="number" name="reputation_${s}" min="-20" max="20" value="0">`)}</fieldset>`;
    };
    return `<form data-form="league-battle" data-match="${m.id}">
        ${field('Résultat', `<select name="result" required>${option('', 'À choisir', true, true)}${option('a', `Victoire de ${m.name_a}`)}${option('b', `Victoire de ${m.name_b}`)}${option('draw', 'Égalité')}</select>`)}
        ${field('Territoire remporté par le vainqueur', `<select name="stake">${option('', 'Aucun')}<optgroup label="Libres">${stakes('free', c.territories)}</optgroup><optgroup label="Tenus par ${esc(m.name_a)}">${stakes('a', gangOf('a').territories)}</optgroup><optgroup label="Tenus par ${esc(m.name_b)}">${stakes('b', gangOf('b').territories)}</optgroup></select>`)}
        <div class="form-grid battle-sides">${side('a')}${side('b')}</div>
        <p class="muted">Crédits, réputation et territoire sont portés dans les deux gangs. Chaque joueur n'a plus qu'à noter l'XP et les blessures de ses combattants.</p>
        ${submit('Porter dans les deux gangs')}</form>`;
}

const settingsForm = c => `<form data-form="league-settings">
        ${field('Nom', `<input type="text" name="name" maxlength="120" required value="${esc(c.name)}">`)}
        ${field('Mot de l\'arbitre (règles maison, dates, lieu)', `<textarea name="notes" rows="6" maxlength="5000">${esc(c.notes)}</textarea>`)}
        ${submit('Enregistrer')}</form>
    <hr>
    <div class="toolbar">
        ${c.status === 'open'
            ? button('league-status', '🏁 Terminer la campagne', { data: { status: 'ended', confirm: 1 } }) + button('league-code', '🔄 Changer le code', { data: { confirm: 1 } })
            : button('league-status', 'Rouvrir la campagne', { data: { status: 'open' } })}
        ${button('league-delete', '🗑️ Supprimer la campagne', { cls: 'btn-danger-outline', data: { confirm: 1 } })}
    </div>
    <p class="muted">Changer le code rend l'ancien inutilisable. Supprimer la campagne efface le classement et les rencontres, pas les gangs.</p>`;

// ------------------------------------------------------------------ Actions

/** @param {{state: object, call: Function, render: Function, login: Function, leaveGang: Function, setUrl: Function}} ctx */
export function createLeague({ state, call, render, login, leaveGang, setUrl }) {
    async function run(op, params = {}, message = '') {
        const data = await call('necro_campaign_op', { op, id: state.league?.id, ...params });
        state.league = data.campaign;
        state.campaigns = data.campaigns;
        setUrl(state.league ? { campagne: state.league.id } : {});
        closeModal();
        if (message) showToast(message);
        render();
        return data;
    }

    async function open(id) {
        const { campaign } = await call('necro_campaign', null, `&id=${encodeURIComponent(id)}`);
        await leaveGang();
        state.league = campaign;
        setUrl({ campagne: id });
        render();
        window.scrollTo(0, 0);
    }

    async function invitation(code) {
        if (!state.user) {
            login('Connectez-vous ou créez un compte pour rejoindre la campagne.', () => invitation(code));
            return;
        }
        const { preview } = await call('necro_campaign_preview', null, `&code=${encodeURIComponent(code)}`);
        if (preview.status !== 'open') throw new Error('Cette campagne est terminée.');
        openModal('Rejoindre une campagne', joinForm(preview));
    }

    const withAccount = (reason, task) => state.user ? task() : login(reason, task);

    return {
        open,
        invitation,

        /** Reporte le résultat d'une bataille sur la rencontre prévue contre cet adversaire. */
        async report(opponent, result) {
            const planned = state.campaign?.status === 'open'
                ? state.campaign.planned.filter(m => m.opponent === opponent) : [];
            const match = planned.find(m => m.cycle === state.gang.cycle) || planned[0];
            if (!match) return;
            const winner = { win: match.side, loss: match.side === 'a' ? 'b' : 'a', draw: 'draw' }[result];
            state.campaign.planned = state.campaign.planned.filter(m => m !== match);
            await call('necro_campaign_op', { op: 'set_result', id: state.campaign.id, match: match.id, result: winner, first_only: true });
            showToast(`Résultat reporté dans la campagne ${state.campaign.name}.`);
        },

        actions: {
            'open-campaign': d => open(d.id),
            'new-campaign': () => withAccount('Connectez-vous pour créer une campagne.', () => openModal('Créer une campagne',
                `<form data-form="league-create">${field('Nom de la campagne', '<input type="text" name="name" maxlength="120" required>')}
                <p class="muted">Vous en serez l'arbitre. Vous pourrez aussi y engager votre propre gang.</p>${submit('Créer')}</form>`)),
            'join-form': () => withAccount('Connectez-vous pour rejoindre une campagne.', () => openModal('Rejoindre une campagne',
                `<form data-form="league-code">${field('Code donné par l\'arbitre', '<input type="text" name="code" maxlength="20" required autocapitalize="characters" autocomplete="off" spellcheck="false">')}${submit('Continuer')}</form>`)),
            'engage-form': () => openModal('Engager un gang', joinForm({ code: '', available: state.league.available })),
            'copy-invite': async () => {
                const url = `${location.origin}${location.pathname}?code=${state.league.join_code}`;
                try {
                    await navigator.clipboard.writeText(url);
                    showToast('Lien d\'invitation copié.');
                } catch {
                    openModal('Lien d\'invitation', `<input type="text" class="wide-input" readonly value="${esc(url)}">`);
                }
            },
            'league-remove': d => run('remove_gang', { gang_id: d.gang }, 'Gang retiré de la campagne.'),
            'league-settings': () => openModal('Gérer la campagne', settingsForm(state.league)),
            'league-status': d => run('update', { status: d.status }, d.status === 'ended' ? 'Campagne terminée.' : 'Campagne rouverte.'),
            'league-code': () => run('update', { new_code: true }, 'Nouveau code créé.'),
            'league-delete': () => run('delete', {}, 'Campagne supprimée.'),
            'draw-form': () => openModal('Tirer un cycle', `<form data-form="league-draw">${cycleField(state.league)}
                <p class="muted">Les gangs sans rencontre à ce cycle sont associés au hasard, en évitant les revanches. Si leur nombre est impair, celui qui a le plus joué se repose.</p>${submit('Tirer les rencontres')}</form>`),
            'match-form': () => openModal('Ajouter une rencontre', `<form data-form="league-match"><div class="form-grid">${gangSelect(state.league, 'gang_a', 'Premier gang')}${gangSelect(state.league, 'gang_b', 'Second gang')}
                ${cycleField(state.league)}${field('Scénario (facultatif)', '<input type="text" name="scenario" maxlength="90">')}</div>${submit('Ajouter')}</form>`),
            'battle-entry': d => openModal('Saisir la bataille', battleEntry(state, state.league.matches.find(m => m.id === Number(d.match)))),
            'cancel-battle': async d => {
                const { notes } = await run('cancel_battle', { match: d.match }, 'Bataille annulée dans les deux gangs.');
                if (notes.length) openModal('Bataille annulée', `<p>À corriger par les joueurs dans leur gang :</p><ul class="plain">${notes.map(n => `<li>${esc(n)}</li>`).join('')}</ul>`);
            },
            'territory-form': () => openModal('Ajouter un territoire libre', `<form data-form="league-territory">${field('Territoire', `<select name="territory" required>${state.rules.territories.filter(t => !t.fixed).map(t => option(t.id, bothNames(t))).join('')}</select>`)}
                <div class="form-grid">${field('Ou un territoire hors liste', '<input type="text" name="name" maxlength="80" placeholder="Nom du territoire">')}${field('Son revenu', '<input type="text" name="income" maxlength="40" placeholder="15 ou D6x10">')}</div>${submit('Ajouter')}</form>`),
            'remove-territory': d => run('remove_territory', { territory: d.territory }, 'Territoire retiré.'),
            'delete-match': d => run('delete_match', { match: d.match }, 'Rencontre supprimée.')
        },

        changes: {
            'league-consent': el => run('consent', { gang_id: el.dataset.gang, allowed: el.checked }, el.checked ? 'L\'arbitre peut saisir vos batailles.' : 'L\'arbitre ne peut plus modifier ce gang.'),
            'match-result': async el => {
                try {
                    await run('set_result', { match: el.dataset.match, result: el.value }, 'Résultat enregistré.');
                } catch (err) {
                    render();
                    throw err;
                }
            }
        },

        submits: {
            'league-create': async form => {
                await leaveGang();
                await run('create', { name: form.elements.name.value }, 'Campagne créée. Invitez vos joueurs !');
            },
            'league-code': form => invitation(form.elements.code.value),
            'league-join': form => {
                // Depuis la page de la campagne, un participant n'a pas besoin de retaper le code.
                const code = form.dataset.code;
                return run('join', { ...(code ? { code } : { engage: true }), gang_id: form.elements.gang_id.value, arbiter_writes: form.elements.arbiter_writes.checked }, 'Gang engagé dans la campagne.');
            },
            'league-settings': form => run('update', { name: form.elements.name.value, notes: form.elements.notes.value }, 'Campagne mise à jour.'),
            'league-draw': async form => {
                const { rest } = await run('draw_matches', { cycle: form.elements.cycle.value });
                showToast(rest ? `Rencontres tirées. ${rest} est au repos.` : 'Rencontres tirées.');
            },
            'league-battle': form => run('enter_battle', { match: form.dataset.match, ...Object.fromEntries(new FormData(form)) }, 'Bataille portée dans les deux gangs.'),
            'league-territory': form => run('add_territory', Object.fromEntries(new FormData(form)), 'Territoire ajouté.'),
            'league-match': form => run('add_match', Object.fromEntries(new FormData(form)), 'Rencontre ajoutée.')
        }
    };
}
