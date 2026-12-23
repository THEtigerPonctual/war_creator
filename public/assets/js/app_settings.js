import { escapeHtml as esc } from './unit_editor.js?v=9.6';
import { openModal, closeModal, showToast } from './modals.js?v=9.6';
import { chooseColors, colorChoice, FOLLOW, ORIGINAL } from './theme.js?v=9.6';
import { askToPersist, keptKeys } from './offline.js?v=9.6';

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
 * @param {object} state état de la page
 */
export async function openAppSettings(state) {
    const { choice } = colorChoice();
    const group = (label, armies) => `<optgroup label="${label}">${armies.map(a =>
        `<option value="${esc(a.id)}"${a.id === choice ? ' selected' : ''}>${esc(`${a.emblem} ${a.name}`)}</option>`).join('')}</optgroup>`;

    openModal('📲 Couleurs et application', `<div class="app-panel">
        <section>
            <h4><label for="colorSelect">Couleurs du site</label></h4>
            <p><select id="colorSelect">
                <option value="${FOLLOW}"${choice === FOLLOW ? ' selected' : ''}>Celles de l'armée ouverte</option>
                <option value="${ORIGINAL}"${choice === ORIGINAL ? ' selected' : ''}>Couleurs d'origine</option>
                ${group('Toujours celles de (Battle)', state.armiesBySystem.wfb)}
                ${group('Toujours celles de (40K)', state.armiesBySystem.w40k)}
            </select></p>
            <p class="app-note">Le choix vaut pour cet appareil, pages Necromunda comprises.</p>
        </section>
        <section><h4>Installer l'application</h4><div id="installBox">${installHtml()}</div></section>
        <section><h4>Sans réseau</h4>
            <p>Restent disponibles : la liste ouverte, le mode partie, la feuille de score, le tirage de mission et les armées déjà consultées. <span id="offlineCount"></span></p>
            <p class="app-note">Modifier une liste, sauvegarder et noter une partie demandent le réseau.</p>
        </section>
    </div>`);

    document.getElementById('colorSelect').addEventListener('change', event => {
        const army = state.armiesIndex.find(a => a.id === event.target.value);
        chooseColors(event.target.value, army?.accent);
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

    const count = (await keptKeys('liste:')).length;
    const target = document.getElementById('offlineCount');
    if (target) {
        target.textContent = !state.user ? 'Connectez-vous pour garder aussi vos listes sauvegardées.'
            : count ? `${count} de vos listes sauvegardées ${count > 1 ? 'sont gardées' : 'est gardée'} sur cet appareil.` : '';
    }
}
