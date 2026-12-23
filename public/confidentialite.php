<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/LegalInfo.php';
require_once dirname(__DIR__) . '/src/Seo.php';

use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Seo;

Http::sendPageHeaders();
echo LegalInfo::pageStart('Confidentialité', Seo::head(
    'Confidentialité | War Creator',
    'Quelles données War Creator garde, pourquoi, combien de temps, et comment les récupérer ou les supprimer.',
    'confidentialite.php'
));
?>
<p class="legal-lead">War Creator garde le minimum pour que vous retrouviez vos listes. Le site n'affiche pas de publicité, ne mesure pas votre navigation et ne vend aucune donnée.</p>
<section>
    <h2>Qui est responsable de vos données ?</h2>
    <p><?= LegalInfo::PUBLISHER ?>, éditeur du site à titre non professionnel. Contact : <?= LegalInfo::contactLink() ?></p>
</section>
<section>
    <h2>Quelles données, pourquoi, combien de temps ?</h2>
    <div class="legal-table"><table>
        <thead><tr><th scope="col">Données</th><th scope="col">Utilité</th><th scope="col">Base légale</th><th scope="col">Durée</th></tr></thead>
        <tbody>
            <tr><th scope="row">Pseudo, e-mail, empreinte du mot de passe, dates d'inscription et de dernière connexion</th>
                <td>Créer votre compte, vous connecter, vous prévenir avant une suppression</td><td>Le service que vous demandez en créant un compte</td>
                <td>Jusqu'à la suppression du compte, ou 2 ans sans connexion</td></tr>
            <tr><th scope="row">Listes, gangs, campagnes, journal de parties (résultats, pertes), collection de figurines et notes</th>
                <td>Les enregistrer et vous les rendre</td><td>Le service que vous demandez</td><td>Comme le compte, ou jusqu'à ce que vous les supprimiez</td></tr>
            <tr><th scope="row">Nom d'un adversaire, si un joueur l'écrit dans son journal</th>
                <td>Tenir son historique de parties, visible de lui seul</td><td>Intérêt légitime du joueur</td><td>Comme le compte du joueur</td></tr>
            <tr><th scope="row">Erreur que vous signalez : votre message, la page, le navigateur, et votre pseudo si vous êtes connecté</th>
                <td>Corriger le site et vous répondre</td><td>Intérêt légitime : un site qui fonctionne</td><td>6 mois, ou la suppression du compte</td></tr>
            <tr><th scope="row">Empreintes de l'adresse IP et du compte visé, lors d'une inscription, d'un échec de connexion, d'un mot de passe oublié ou d'un signalement</th>
                <td>Bloquer les essais répétés de mots de passe et les envois en masse</td><td>Intérêt légitime : la sécurité</td><td>1 heure, effacée au plus tard à la visite du lendemain</td></tr>
            <tr><th scope="row">Journal technique de l'hébergeur : adresse IP, page demandée, date</th>
                <td>Sécurité et dépannage</td><td>Intérêt légitime : la sécurité</td><td>6 mois</td></tr>
        </tbody>
    </table></div>
    <p>Le pseudo, l'e-mail et le mot de passe sont obligatoires pour créer un compte. Le reste est facultatif, et vous pouvez composer une liste sans compte. Votre mot de passe n'est jamais enregistré en clair.</p>
</section>
<section>
    <h2>Qui peut voir vos données ?</h2>
    <ul>
        <li><strong>Les autres joueurs</strong> ne voient jamais votre e-mail. Vos listes et vos gangs sont privés, sauf si vous les rendez publics. Votre pseudo accompagne alors le lien.</li>
        <li><strong>Les participants d'une campagne</strong> que vous rejoignez voient votre pseudo et votre gang, ou le nom de votre liste, ses unités et leur progression, sans vos notes.</li>
        <li><strong>L'éditeur du site</strong> y accède seulement pour le faire fonctionner ou répondre à votre demande. Sa page de gestion montre des totaux et les erreurs signalées, pas vos listes.</li>
        <li><strong>L'hébergeur, alwaysdata</strong>, stocke les données et envoie les e-mails du site. Il s'engage à ne pas les transférer hors de l'Union européenne.</li>
    </ul>
    <p>Aucune décision vous concernant n'est prise par profilage.</p>
</section>
<section>
    <h2>Cookie et stockage dans votre navigateur</h2>
    <ul>
        <li><strong>war_creator_sid</strong> : cookie de connexion et de sécurité, valable 7 jours. Il est indispensable, c'est pourquoi le site ne vous demande pas de l'accepter.</li>
        <li><strong>Brouillon</strong> : votre liste, votre gang, votre partie ou votre feuille de score en cours reste dans votre navigateur pour ne pas être perdu. Il s'efface avec les données de navigation.</li>
        <li><strong>Copie hors réseau</strong> : les pages du site, les armées consultées et, si vous êtes connecté, votre pseudo, vos listes et vos gangs restent dans votre navigateur pour s'ouvrir sans réseau. La déconnexion efface votre pseudo, vos listes et vos gangs de cette copie.</li>
        <li><strong>Couleurs du site</strong> : votre choix, gardé sur cet appareil.</li>
    </ul>
    <p>Aucun autre traceur n'est utilisé.</p>
</section>
<section>
    <h2>Comptes inactifs</h2>
    <p>Après 23 mois sans connexion, vous recevez un e-mail. Sans connexion dans les 30 jours qui suivent, le compte et son contenu sont supprimés. Une simple connexion suffit à tout garder.</p>
</section>
<section>
    <h2>Vos droits</h2>
    <ul>
        <li><strong>Consulter et récupérer</strong> vos données : bouton « Télécharger mes données » dans Mon compte.</li>
        <li><strong>Corriger</strong> votre pseudo ou votre e-mail : dans Mon compte.</li>
        <li><strong>Effacer</strong> : « Supprimer mon compte » agit tout de suite. Les sauvegardes du site et de l'hébergeur s'effacent d'elles-mêmes sous 30 jours. Si l'une d'elles sert à réparer le site, les comptes supprimés entre-temps ne reviennent pas. Une campagne que vous arbitrez passe à un autre participant, sans votre nom.</li>
        <li><strong>Vous opposer</strong> à un usage ou le <strong>limiter</strong> : écrivez à l'adresse ci-dessous.</li>
    </ul>
    <p>Vous pouvez aussi demander tout cela à <?= LegalInfo::contactLink() ?>, même sans compte, par exemple si un joueur a écrit votre nom. La réponse arrive sous un mois. Si elle ne vous convient pas, vous pouvez saisir la <a href="https://www.cnil.fr/fr/plaintes" rel="noreferrer">CNIL</a>.</p>
</section>
<section>
    <h2>Âge minimum</h2>
    <p>Il faut avoir <?= LegalInfo::MIN_AGE ?> ans pour créer un compte. Un parent peut demander la suppression du compte de son enfant à <?= LegalInfo::contactLink() ?>.</p>
</section>
<?= LegalInfo::pageEnd() ?>
