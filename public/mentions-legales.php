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
echo LegalInfo::pageStart('Mentions légales', Seo::head(
    'Mentions légales | War Creator',
    'Éditeur, hébergeur, contact et marques citées sur War Creator, site de passionnés non affilié à Games Workshop.',
    'mentions-legales.php'
));
?>
<section>
    <h2>Éditeur</h2>
    <p>War Creator est un site gratuit, édité à titre non professionnel par un particulier sous le pseudonyme <strong><?= LegalInfo::PUBLISHER ?></strong>.</p>
    <p>Comme la loi le permet à un éditeur non professionnel (article 1-1 de la loi n° 2004-575 du 21 juin 2004), son identité a été communiquée à l'hébergeur et n'est pas publiée ici.</p>
    <p>Contact : <?= LegalInfo::contactLink() ?></p>
</section>
<section>
    <h2>Hébergeur</h2>
    <address>
        ALWAYSDATA, SARL<br>
        91 rue du Faubourg Saint-Honoré, 75008 Paris, France<br>
        RCS Paris 492 893 490<br>
        Téléphone : <a href="tel:+33184162349">+33 1 84 16 23 49</a><br>
        <a href="https://www.alwaysdata.com/fr/" rel="noreferrer">www.alwaysdata.com</a>
    </address>
</section>
<section>
    <h2>Marques</h2>
    <p>War Creator est un site de passionnés. Il n'est ni affilié à Games Workshop, ni approuvé par cette société. Warhammer, Warhammer 40,000, Necromunda et les noms associés appartiennent à leurs propriétaires respectifs.</p>
</section>
<section>
    <h2>Sources des données</h2>
    <p>Une partie des points et profils de The Old World est adaptée d'<a href="https://github.com/nthiebes/old-world-builder" rel="noreferrer">Old World Builder</a>, de Nico Thiebes, sous licence <a href="https://creativecommons.org/licenses/by/4.0/deed.fr" rel="noreferrer">CC BY 4.0</a>.</p>
</section>
<section>
    <h2>Signaler un contenu</h2>
    <p>Les joueurs peuvent partager leurs listes et leurs gangs par un lien. Pour signaler un contenu illicite ou blessant, écrivez à <?= LegalInfo::contactLink() ?> en joignant le lien.</p>
</section>
<section>
    <h2>Données personnelles</h2>
    <p>Tout est expliqué dans la page <a href="confidentialite.php">Confidentialité</a>.</p>
</section>
<?= LegalInfo::pageEnd() ?>
