import { escapeHtml as esc } from './unit_editor.js?v=9.8';
import { openModal, closeModal, showToast } from './modals.js?v=9.8';
import { chooseColors, colorChoice, FOLLOW, ORIGINAL } from './theme.js?v=9.8';
import { askToPersist, keptKeys } from './offline.js?v=9.8';

// Fenêtre « Couleurs et application » : couleurs du site, installation, et ce qui reste disponible sans réseau.

let installPrompt = null;

const isInstalled = () => matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
// Un iPad récent se présente comme un Mac, mais il est tactile
const isApple = /iPhone|iPad|iPod/.test(navigator.userAgent) || (/Macintosh/.test(navigator.userAgent) && navigator.maxTouchPoints > 1);

window.addEventListener('beforeinstallprompt', event => {
    event.preventDefault();
    installPrompt = event;
    // La fenêtre est peut-être déjà ouverte avec la marche à suivre manuelle
    const box = document.getElementById('installBox');
    if (box) box.innerHTML = installHtml();
});
window.addEventListener('appinstalled', () => {
    installPrompt = null;
    askToPersist();
});

function installHtml() {
    if (isInstalled()) return '<p>✔️ L\'application est installée : vous l\'utilisez en ce moment.</p>';
    if (installPrompt) {
        return `<p>War Creator s'ouvre alors en plein écran, avec son icône, comme une application.</p>
            <button type="button" class="btn btn-gold" data-install>📲 Installer War Creator</button>`;
    }
    if (isApple) {
        return `<p>Sur iPhone et iPad, dans Safari :</p>
            <ol><li>Touchez le bouton Partager (un carré avec une flèche vers le haut).</li>
            <li>Choisissez « Sur l'écran d'accueil », puis « Ajouter ».</li>
            <li>Ouvrez l'application une fois avec du réseau et connectez-vous.</li></ol>`;
    }
    return `<p>Ouvrez le menu de votre navigateur (⋮ ou ☰), puis choisissez « Installer l'application » ou « Ajouter à l'écran d'accueil ». Sur ordinateur, utilisez Chrome ou Edge.</p>`;
}

/**
 * @param {object} ctx
 * @param {[string, object[]][]} ctx.groups armées ou gangs dont on peut prendre la couleur, par jeu
 * @param {object|null} ctx.user joueur connecté
 */
export async function openAppSettings({ groups, user }) {
    const { choice, accent } = colorChoice();
    const all = groups.flatMap(([, armies]) => armies);
    const elsewhere = ![FOLLOW, ORIGINAL].includes(choice) && !all.some(a => a.id === choice);
    const group = (label, armies) => `<optgroup label="${label}">${armies.map(a =>
        `<option value="${esc(a.id)}"${a.id === choice ? ' selected' : ''}>${esc(`${a.emblem} ${a.name}`)}</option>`).join('')}</optgroup>`;

    openModal('📲 Couleurs et application', `<div class="app-panel">
        <section>
            <h4><label for="colorSelect">Couleurs du site</label></h4>
            <p><select id="colorSelect">
                <option value="${FOLLOW}"${choice === FOLLOW ? ' selected' : ''}>Celles de l'armée ou du gang ouvert</option>
                <option value="${ORIGINAL}"${choice === ORIGINAL ? ' selected' : ''}>Couleurs d'origine</option>
                ${elsewhere ? `<option value="${esc(choice)}" selected>Choix fait sur la page d'un autre jeu</option>` : ''}
                ${groups.map(([game, armies]) => group(`Toujours celles de (${esc(game)})`, armies)).join('')}
            </select></p>
            <p class="app-note">Le choix vaut pour cet appareil, sur toutes les pages du site.</p>
        </section>
        <section><h4>Installer l'application</h4><div id="installBox">${installHtml()}</div></section>
        <section><h4>Sans réseau</h4>
            <p>Restent disponibles : la liste ouverte, le mode partie, la feuille de score, le tirage de mission et les armées et gangs déjà consultés. <span id="offlineCount"></span></p>
            <p class="app-note">Modifier une liste ou un gang, sauvegarder et noter une partie demandent le réseau.</p>
        </section>
    </div>`);

    document.getElementById('colorSelect').addEventListener('change', event => {
        const { value } = event.target;
        chooseColors(value, value === choice ? accent : all.find(a => a.id === value)?.accent);
    });
    document.getElementById('installBox').addEventListener('click', async event => {
        if (!event.target.closest('[data-install]') || !installPrompt) return;
        const prompt = installPrompt;
        installPrompt = null; // ne sert qu'une fois
        await prompt.prompt();
        const { outcome } = await prompt.userChoice;
        if (outcome === 'accepted') {
            closeModal();
            showToast('War Creator s\'installe sur votre appareil.');
        } else {
            document.getElementById('installBox').innerHTML = installHtml();
        }
    });

    const lists = (await keptKeys('liste:')).length;
    const gangs = (await keptKeys('gang:')).length + (await keptKeys('gang2017:')).length;
    const kept = [lists ? `${lists} liste${lists > 1 ? 's' : ''}` : '', gangs ? `${gangs} gang${gangs > 1 ? 's' : ''}` : ''].filter(Boolean);
    const target = document.getElementById('offlineCount');
    if (target) {
        target.textContent = !user ? 'Connectez-vous pour garder aussi vos listes et vos gangs sauvegardés.'
            : kept.length ? `Sauvegardes gardées sur cet appareil : ${kept.join(' et ')}.` : '';
    }
}
