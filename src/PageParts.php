<?php
declare(strict_types=1);

namespace WarCreator;

/** Morceaux de page identiques sur la page Battle / 40K et sur les pages Necromunda. */
class PageParts
{
    /** Bouton de connexion et menu du compte ; assets/js/menus.js affiche l'un ou l'autre. */
    public static function account(): string
    {
        return <<<'HTML'
            <button type="button" class="btn btn-account" id="btnAuthTrigger" title="Se connecter ou créer un compte" aria-label="Connexion">👤 <span class="btn-label">Connexion</span></button>

            <div class="nav-dropdown hidden" id="ddAccount">
                <button type="button" class="btn btn-account nav-dropdown-toggle" aria-expanded="false" aria-label="Mon compte">
                    👤 <span id="accountUsernameLabel">Compte</span> <span class="caret">▾</span>
                </button>
                <div class="nav-dropdown-menu nav-dropdown-right" role="menu">
                    <div class="account-menu-header">
                        <strong id="accountMenuName"></strong>
                        <small id="accountMenuEmail"></small>
                    </div>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item" id="btnAccountSettings">⚙️ Mon compte &amp; sécurité</button>
                    <a class="dropdown-item hidden" id="linkSiteAdmin" href="gestion.php" style="text-decoration:none">🛠️ Gérer le site</a>
                    <div class="dropdown-divider"></div>
                    <button type="button" class="dropdown-item dropdown-item-danger" id="btnAccountLogout">🚪 Déconnexion</button>
                </div>
            </div>
        HTML;
    }

    /** Fenêtre et messages, remplis par assets/js/modals.js. */
    public static function dialogs(): string
    {
        return <<<'HTML'
        <div class="modal-backdrop hidden" id="modalBackdrop">
            <div class="modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
                <div class="modal-header">
                    <h3 id="modalTitle">Titre</h3>
                    <button type="button" class="btn-icon modal-close" id="btnCloseModal" aria-label="Fermer">✕</button>
                </div>
                <div class="modal-body" id="modalBody" tabindex="0"></div>
            </div>
        </div>

        <div class="toast-container" id="toastContainer" role="status"></div>
        HTML;
    }
}
