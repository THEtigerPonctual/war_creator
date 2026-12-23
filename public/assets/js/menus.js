// Menus déroulants de l'en-tête et état du compte, communs à toutes les pages.

export function closeAllDropdowns() {
    document.querySelectorAll('.nav-dropdown.open').forEach(dd => {
        dd.classList.remove('open');
        dd.querySelector('.nav-dropdown-toggle')?.setAttribute('aria-expanded', 'false');
    });
}

function clampDropdownPosition(dd) {
    const menu = dd.querySelector('.nav-dropdown-menu');
    if (!menu) return;
    menu.classList.remove('nav-dropdown-right');
    if (dd.id === 'ddAccount' || menu.getBoundingClientRect().right > window.innerWidth - 10) {
        menu.classList.add('nav-dropdown-right');
    }
}

export function bindDropdowns() {
    document.querySelectorAll('.nav-dropdown').forEach(dd => {
        const toggle = dd.querySelector('.nav-dropdown-toggle');
        toggle?.addEventListener('click', e => {
            e.stopPropagation();
            const wasOpen = dd.classList.contains('open');
            closeAllDropdowns();
            if (!wasOpen) {
                dd.classList.add('open');
                toggle.setAttribute('aria-expanded', 'true');
                clampDropdownPosition(dd);
            }
        });
        dd.querySelectorAll('.dropdown-item').forEach(item => {
            item.addEventListener('click', () => closeAllDropdowns());
        });
    });
    document.addEventListener('click', () => closeAllDropdowns());
}

/** Bouton « Connexion » pour un visiteur, menu du compte pour un joueur connecté. */
export function showAccount(user) {
    document.getElementById('btnAuthTrigger').classList.toggle('hidden', !!user);
    document.getElementById('ddAccount').classList.toggle('hidden', !user);
    if (!user) return;
    document.getElementById('accountUsernameLabel').textContent = user.username;
    document.getElementById('accountMenuName').textContent = user.username;
    document.getElementById('accountMenuEmail').textContent = user.email || '';
    document.getElementById('linkSiteAdmin').classList.toggle('hidden', user.role !== 'admin');
}
