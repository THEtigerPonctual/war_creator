<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/LegalInfo.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/Seo.php';

use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Repository;
use WarCreator\Seo;

Http::sendPageHeaders();
$repo = new Repository();
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$battle = $repo->getArmiesIndex('wfb');
$w40k = $repo->getArmiesIndex('w40k');
$gangs = json_decode((string)file_get_contents(dirname(__DIR__) . '/data/necromunda/index.json'), true)['gangs'] ?? [];

$sections = [
    'Warhammer Battle : livres d\'armée' => array_filter($battle, static fn(array $a): bool => !$a['is_special_army']),
    'Warhammer Battle : armées spéciales et campagnes' => array_filter($battle, static fn(array $a): bool => (bool)$a['is_special_army']),
    'Warhammer 40,000 : factions' => $w40k,
];

echo LegalInfo::pageStart('Toutes les armées', Seo::head(
    'Armées Warhammer Battle, 40K et gangs Necromunda | War Creator',
    count($battle) . ' armées Warhammer Battle, ' . count($w40k) . ' factions Warhammer 40,000 et ' . count($gangs)
        . ' gangs Necromunda pour composer votre liste d\'armée en ligne, gratuitement et en français.',
    'armees.php'
));
?>
<p class="legal-lead">Choisissez votre armée pour voir ses unités et composer votre liste en ligne, gratuitement et sans compte.</p>
<?php foreach ($sections as $heading => $armies): ?>
<section>
    <h2><?= $h($heading) ?></h2>
    <ul class="army-links">
        <?php foreach ($armies as $a): ?>
        <li><a href="<?= $h(Seo::armyPath($a['id'])) ?>"><?= $h($a['name']) ?></a> <small><?= (int)$a['unit_count'] ?> unités</small></li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endforeach; ?>
<section>
    <h2>Necromunda : gangs</h2>
    <p>Recrutez votre gang, suivez ses blessures, son expérience et sa campagne dans <a href="necromunda.php">l'outil Necromunda</a>. L'<a href="necromunda2017.php">édition 2017</a> y a les mêmes fonctions.</p>
    <ul class="army-links">
        <?php foreach ($gangs as $g): ?>
        <li><?= $h($g['name']) ?></li>
        <?php endforeach; ?>
    </ul>
</section>
</main>
<?= LegalInfo::footer() ?>
</body></html>
