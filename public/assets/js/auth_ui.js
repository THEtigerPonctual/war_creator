import { escapeHtml } from './unit_editor.js?v=9.8';
import { openModal, closeModal, showToast } from './modals.js?v=9.8';

export function openAuthModal({
    initialTab = 'login',
    allowRegistration = true,
    reasonMessage = '',
    onLogin,
    onRegister,
    onForgot
}) {
    const startTab = (initialTab === 'register' && allowRegistration) ? 'register' : 'login';

    openModal('👤 Compte War Creator', `
        ${reasonMessage ? `<div class="auth-info-banner">${escapeHtml(reasonMessage)}</div>` : ''}
        <div class="auth-tabs" role="group" aria-label="Connexion ou création de compte">
            <button type="button" class="auth-tab ${startTab === 'login' ? 'active' : ''}" data-auth-tab="login" aria-pressed="${startTab === 'login'}">Connexion</button>
            ${allowRegistration ? `<button type="button" class="auth-tab ${startTab === 'register' ? 'active' : ''}" data-auth-tab="register" aria-pressed="${startTab === 'register'}">Créer un compte</button>` : ''}
        </div>

        <div id="authErrorBox" class="auth-error hidden"></div>

        <form id="formLogin" class="auth-form ${startTab === 'login' ? '' : 'hidden'}" novalidate>
            <div class="auth-field">
                <label for="loginIdentifier">Pseudo ou adresse e-mail</label>
                <input type="text" id="loginIdentifier" autocomplete="username" placeholder="Ex : KarlFranz ou joueur@exemple.fr" required>
            </div>
            <div class="auth-field">
                <label for="loginPassword">Mot de passe</label>
                <input type="password" id="loginPassword" autocomplete="current-password" placeholder="Votre mot de passe" required>
            </div>
            <div class="auth-actions auth-actions-split">
                <button type="button" class="btn btn-ghost" id="btnForgotPassword">Mot de passe oublié ?</button>
                <button type="submit" class="btn btn-gold" id="btnSubmitLogin">Se connecter</button>
            </div>
        </form>

        ${allowRegistration ? `
        <form id="formRegister" class="auth-form ${startTab === 'register' ? '' : 'hidden'}" novalidate>
            <div class="auth-field">
                <label for="regUsername">Pseudo (affiché sur vos listes)</label>
                <input type="text" id="regUsername" autocomplete="username" minlength="3" maxlength="32" placeholder="3 à 32 caractères" required>
            </div>
            <div class="auth-field">
                <label for="regEmail">Adresse e-mail</label>
                <input type="email" id="regEmail" autocomplete="email" placeholder="vous@exemple.fr" required>
            </div>
            <div class="auth-field">
                <label for="regPassword">Mot de passe</label>
                <input type="password" id="regPassword" autocomplete="new-password" minlength="8" aria-describedby="regPasswordHelp" required>
                <small id="regPasswordHelp">8 caractères minimum, avec 3 types parmi : minuscule, majuscule, chiffre, caractère spécial.</small>
            </div>
            <div class="auth-field">
                <label for="regPasswordConfirm">Confirmer le mot de passe</label>
                <input type="password" id="regPasswordConfirm" autocomplete="new-password" minlength="8" placeholder="Répétez le mot de passe" required>
            </div>
            <label class="auth-check"><input type="checkbox" id="regAge" required> <span>J'ai 15 ans ou plus.</span></label>
            <p class="auth-privacy">Ces informations servent à Barracuda, éditeur du site, à gérer votre compte. Tous les champs sont obligatoires. Vous pouvez consulter, corriger ou supprimer vos données à tout moment. <a href="confidentialite.php" target="_blank" rel="noopener">En savoir plus sur vos données et vos droits</a></p>
            <div class="auth-actions">
                <button type="submit" class="btn btn-gold" id="btnSubmitRegister">Créer mon compte</button>
            </div>
        </form>
        ` : ''}
    `);

    const errBox = document.getElementById('authErrorBox');
    const showErr = (msg) => {
        errBox.textContent = msg;
        errBox.classList.remove('hidden');
    };
    const clearErr = () => {
        errBox.textContent = '';
        errBox.classList.add('hidden');
    };

    document.querySelectorAll('[data-auth-tab]').forEach(tab => {
        tab.addEventListener('click', () => {
            clearErr();
            const target = tab.dataset.authTab;
            document.querySelectorAll('[data-auth-tab]').forEach(t => {
                t.classList.toggle('active', t === tab);
                t.setAttribute('aria-pressed', String(t === tab));
            });
            document.getElementById('formLogin')?.classList.toggle('hidden', target !== 'login');
            document.getElementById('formRegister')?.classList.toggle('hidden', target !== 'register');
            if (target === 'login') document.getElementById('loginIdentifier')?.focus();
            else document.getElementById('regUsername')?.focus();
        });
    });

    if (startTab === 'login') document.getElementById('loginIdentifier')?.focus();
    else document.getElementById('regUsername')?.focus();

    document.getElementById('btnForgotPassword').addEventListener('click', () => {
        const typed = document.getElementById('loginIdentifier').value.trim();
        openForgotPasswordModal({ email: typed.includes('@') ? typed : '', onForgot });
    });

    document.getElementById('formLogin')?.addEventListener('submit', async e => {
        e.preventDefault();
        clearErr();
        const identifier = (document.getElementById('loginIdentifier')?.value || '').trim();
        const password = document.getElementById('loginPassword')?.value || '';
        if (!identifier || !password) {
            showErr('Veuillez remplir tous les champs.');
            return;
        }
        const btn = document.getElementById('btnSubmitLogin');
        btn.disabled = true;
        btn.textContent = 'Connexion...';
        try {
            await onLogin({ identifier, password });
            if (e.target.isConnected) closeModal(); // sinon la suite a déjà ouvert sa propre fenêtre
        } catch (err) {
            showErr(err.message || 'Échec de la connexion.');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Se connecter';
            }
        }
    });

    document.getElementById('formRegister')?.addEventListener('submit', async e => {
        e.preventDefault();
        clearErr();
        const username = (document.getElementById('regUsername')?.value || '').trim();
        const email = (document.getElementById('regEmail')?.value || '').trim();
        const password = document.getElementById('regPassword')?.value || '';
        const confirm = document.getElementById('regPasswordConfirm')?.value || '';

        if (username.length < 3) {
            showErr('Le pseudo doit contenir au moins 3 caractères.');
            return;
        }
        if (!email.includes('@')) {
            showErr('Veuillez saisir une adresse e-mail valide.');
            return;
        }
        if (password.length < 8) {
            showErr('Le mot de passe doit contenir au moins 8 caractères.');
            return;
        }
        if (password !== confirm) {
            showErr('Les deux mots de passe ne correspondent pas.');
            return;
        }

        if (!document.getElementById('regAge')?.checked) {
            showErr('Il faut avoir 15 ans ou plus pour créer un compte.');
            return;
        }

        const btn = document.getElementById('btnSubmitRegister');
        btn.disabled = true;
        btn.textContent = 'Création du compte...';
        try {
            await onRegister({ username, email, password, age_confirmed: true });
            if (e.target.isConnected) closeModal(); // sinon la suite a déjà ouvert sa propre fenêtre
        } catch (err) {
            showErr(err.message || "Échec de l'inscription.");
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.textContent = 'Créer mon compte';
            }
        }
    });
}

/** Affiche une petite fenêtre à un seul formulaire ; submit reçoit les valeurs saisies et peut lever une erreur. */
function openPasswordForm(title, fields, submitLabel, submit) {
    openModal(title, `
        <div id="authErrorBox" class="auth-error hidden" role="alert"></div>
        <form id="passwordForm" class="auth-form" novalidate>
            ${fields}
            <div class="auth-actions"><button type="submit" class="btn btn-gold">${submitLabel}</button></div>
        </form>
    `);
    const form = document.getElementById('passwordForm');
    form.querySelector('input').focus();
    form.addEventListener('submit', async e => {
        e.preventDefault();
        const errBox = document.getElementById('authErrorBox');
        const btn = form.querySelector('[type="submit"]');
        errBox.classList.add('hidden');
        btn.disabled = true;
        try {
            await submit(Object.fromEntries(new FormData(form)));
        } catch (err) {
            errBox.textContent = err.message;
            errBox.classList.remove('hidden');
            btn.disabled = false;
        }
    });
}

export function openForgotPasswordModal({ email = '', onForgot }) {
    openPasswordForm('🔑 Mot de passe oublié', `
        <p class="auth-hint">Indiquez l'adresse e-mail de votre compte. Vous recevrez un lien pour choisir un nouveau mot de passe.</p>
        <div class="auth-field">
            <label for="forgotEmail">Adresse e-mail</label>
            <input type="email" id="forgotEmail" name="email" value="${escapeHtml(email)}" autocomplete="email" placeholder="vous@exemple.fr" required>
        </div>`, 'Recevoir le lien', async ({ email: address }) => {
        await onForgot({ email: address });
        document.getElementById('modalBody').innerHTML = `<p class="auth-hint" role="status">Si un compte utilise l'adresse
            <strong>${escapeHtml(address)}</strong>, un e-mail vient de partir. Le lien fonctionne une heure.
            Rien reçu après quelques minutes ? Regardez dans les courriers indésirables.</p>`;
    });
}

export function openResetPasswordModal({ onReset }) {
    openPasswordForm('🔑 Nouveau mot de passe', `
        <div class="auth-field">
            <label for="resetPassword">Nouveau mot de passe (8 caractères, 3 types parmi minuscule, majuscule, chiffre, spécial)</label>
            <input type="password" id="resetPassword" name="password" autocomplete="new-password" minlength="8" required>
        </div>
        <div class="auth-field">
            <label for="resetConfirm">Confirmer le mot de passe</label>
            <input type="password" id="resetConfirm" name="confirm" autocomplete="new-password" minlength="8" required>
        </div>`, 'Changer le mot de passe', async ({ password, confirm }) => {
        if (password !== confirm) throw new Error('Les deux mots de passe ne correspondent pas.');
        await onReset({ password });
    });
}

/** @param {[string, number]} actions.saved ce que le joueur garde en ligne sur cette page : libellé et nombre */
export function openAccountModal(user, { saved, onUpdateProfile, onChangePassword, onDeleteAccount, onLogout }) {
    const memberSince = user.created_at
        ? new Date(user.created_at).toLocaleDateString('fr-FR', { day: '2-digit', month: 'long', year: 'numeric' })
        : '—';

    openModal('⚙️ Mon Compte War Creator', `
        <div class="account-stats-bar">
            <div class="kpi-card">
                <small>Pseudo</small>
                <strong style="font-size:16px;">${escapeHtml(user.username)}</strong>
            </div>
            <div class="kpi-card">
                <small>${escapeHtml(saved[0])}</small>
                <strong>${saved[1]}</strong>
            </div>
            <div class="kpi-card">
                <small>Membre depuis</small>
                <strong style="font-size:14px;">${escapeHtml(memberSince)}</strong>
            </div>
        </div>

        <div id="accountErrorBox" class="auth-error hidden"></div>

        <div class="account-section">
            <h4>Informations du profil</h4>
            <form id="formUpdateProfile" class="auth-form" novalidate>
                <div class="auth-field">
                    <label for="profUsername">Pseudo</label>
                    <input type="text" id="profUsername" value="${escapeHtml(user.username)}" minlength="3" maxlength="32" required>
                </div>
                <div class="auth-field">
                    <label for="profEmail">Adresse e-mail</label>
                    <input type="email" id="profEmail" value="${escapeHtml(user.email)}" required>
                </div>
                <div class="auth-actions">
                    <button type="submit" class="btn btn-primary" id="btnSaveProfile">Enregistrer le profil</button>
                </div>
            </form>
        </div>

        <div class="account-section">
            <h4>Changer de mot de passe</h4>
            <form id="formChangePassword" class="auth-form" novalidate>
                <div class="auth-field">
                    <label for="curPassword">Mot de passe actuel</label>
                    <input type="password" id="curPassword" autocomplete="current-password" required>
                </div>
                <div class="auth-field">
                    <label for="newPassword">Nouveau mot de passe (8 caractères, 3 types parmi minuscule, majuscule, chiffre, spécial)</label>
                    <input type="password" id="newPassword" autocomplete="new-password" minlength="8" required>
                </div>
                <div class="auth-field">
                    <label for="newPasswordConfirm">Confirmer le nouveau mot de passe</label>
                    <input type="password" id="newPasswordConfirm" autocomplete="new-password" minlength="8" required>
                </div>
                <div class="auth-actions">
                    <button type="submit" class="btn btn-accent" id="btnChangePwd">Mettre à jour le mot de passe</button>
                </div>
            </form>
        </div>

        <div class="account-section">
            <h4>Mes données</h4>
            <p class="auth-privacy">Un fichier avec votre profil, vos listes, vos gangs, vos campagnes et votre journal. <a href="confidentialite.php" target="_blank" rel="noopener">Confidentialité</a></p>
            <div class="auth-actions"><a class="btn btn-primary" href="api.php?action=auth_export" download>Télécharger mes données</a></div>
        </div>

        <div class="account-section danger-zone">
            <h4>Zone de danger</h4>
            <p style="font-size:12px;color:var(--text-muted);margin:0 0 8px;">
                La suppression de votre compte efface définitivement votre profil, vos listes, vos gangs, vos armées en campagne et votre journal de parties. Une campagne que vous arbitrez passe à un autre participant ; s'il n'y en a pas, elle est effacée aussi.
            </p>
            <form id="formDeleteAccount" class="auth-form" novalidate>
                <div class="auth-field">
                    <label for="delAccountPwd">Confirmez avec votre mot de passe</label>
                    <input type="password" id="delAccountPwd" autocomplete="current-password" placeholder="Votre mot de passe actuel">
                </div>
                <div class="auth-actions" style="justify-content:space-between;">
                    <button type="button" class="btn btn-ghost" id="btnModalLogout">🚪 Se déconnecter</button>
                    <button type="submit" class="btn btn-danger-outline" id="btnDeleteAccount">Supprimer mon compte</button>
                </div>
            </form>
        </div>
    `);

    const errBox = document.getElementById('accountErrorBox');
    const showErr = (msg) => {
        errBox.textContent = msg;
        errBox.classList.remove('hidden');
        errBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    };
    const clearErr = () => {
        errBox.textContent = '';
        errBox.classList.add('hidden');
    };

    document.getElementById('formUpdateProfile')?.addEventListener('submit', async e => {
        e.preventDefault();
        clearErr();
        const username = (document.getElementById('profUsername')?.value || '').trim();
        const email = (document.getElementById('profEmail')?.value || '').trim();
        const btn = document.getElementById('btnSaveProfile');
        btn.disabled = true;
        try {
            await onUpdateProfile({ username, email });
            showToast('Profil mis à jour !');
            closeModal();
        } catch (err) {
            showErr(err.message || 'Impossible de mettre à jour le profil.');
        } finally {
            if (btn) btn.disabled = false;
        }
    });

    document.getElementById('formChangePassword')?.addEventListener('submit', async e => {
        e.preventDefault();
        clearErr();
        const current_password = document.getElementById('curPassword')?.value || '';
        const new_password = document.getElementById('newPassword')?.value || '';
        const confirm = document.getElementById('newPasswordConfirm')?.value || '';
        if (new_password.length < 8) {
            showErr('Le nouveau mot de passe doit contenir au moins 8 caractères.');
            return;
        }
        if (new_password !== confirm) {
            showErr('Les deux nouveaux mots de passe ne correspondent pas.');
            return;
        }
        const btn = document.getElementById('btnChangePwd');
        btn.disabled = true;
        try {
            await onChangePassword({ current_password, new_password });
            document.getElementById('curPassword').value = '';
            document.getElementById('newPassword').value = '';
            document.getElementById('newPasswordConfirm').value = '';
            showToast('Mot de passe modifié avec succès !');
        } catch (err) {
            showErr(err.message || 'Impossible de changer le mot de passe.');
        } finally {
            if (btn) btn.disabled = false;
        }
    });

    document.getElementById('btnModalLogout')?.addEventListener('click', async () => {
        closeModal();
        await onLogout();
    });

    document.getElementById('formDeleteAccount')?.addEventListener('submit', async e => {
        e.preventDefault();
        clearErr();
        const password = document.getElementById('delAccountPwd')?.value || '';
        if (!password) {
            showErr('Saisissez votre mot de passe pour confirmer la suppression.');
            return;
        }
        if (!confirm('Êtes-vous sûr de vouloir supprimer définitivement votre compte et tout son contenu ?')) {
            return;
        }
        const btn = document.getElementById('btnDeleteAccount');
        btn.disabled = true;
        try {
            await onDeleteAccount({ password });
            closeModal();
        } catch (err) {
            showErr(err.message || 'Suppression impossible.');
        } finally {
            if (btn) btn.disabled = false;
        }
    });
}
