<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/src/Config.php';
require_once dirname(__DIR__) . '/src/Http.php';
require_once dirname(__DIR__) . '/src/LegalInfo.php';
require_once dirname(__DIR__) . '/src/Repository.php';
require_once dirname(__DIR__) . '/src/Seo.php';

use WarCreator\Config;
use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Repository;
use WarCreator\Seo;

Http::sendPageHeaders();
$repo = new Repository();
$h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
$id = is_string($_GET['nom'] ?? null) ? $_GET['nom'] : '';
$index = array_column($repo->getArmiesIndex('all'), null, 'id');

if (!isset($index[$id])) {
    http_response_code(404);
    echo LegalInfo::pageStart('Armée introuvable', "<title>Armée introuvable | War Creator</title>\n    <meta name=\"robots\" content=\"noindex\">\n");
    echo '<p>Cette armée n\'existe pas sur le site. <a href="armees.php">Voir toutes les armées</a></p></main>' . LegalInfo::footer() . '</body></html>';
    exit;
}

$army = $repo->getArmy($id);
$is40k = $index[$id]['game_system'] === 'w40k';
$game = $is40k ? 'Warhammer 40,000' : 'Warhammer Battle';
$slots = $is40k
    ? ['hq' => 'QG', 'troops' => 'Troupes', 'elites' => 'Élite', 'fast_attack' => 'Attaque rapide', 'heavy_support' => 'Soutien lourd', 'transport' => 'Transports']
    : ['lord' => 'Seigneurs', 'hero' => 'Héros', 'core' => 'Unités de base', 'special' => 'Unités spéciales', 'rare' => 'Unités rares'];

$bySlot = [];
foreach ($army['units'] as $unit) {
    $group = !empty($unit['is_special_character']) ? 'Personnages spéciaux' : ($slots[$unit['slot']] ?? 'Autres unités');
    $bySlot[$group][] = $unit;
}
$groups = array_filter(array_map(
    static fn(string $label): array => $bySlot[$label] ?? [],
    array_combine($order = [...array_values($slots), 'Autres unités', 'Personnages spéciaux'], $order)
));

$editions = array_filter(
    $repo->getEditions($index[$id]['game_system']),
    static fn(array $e): bool => !in_array($id, $e['absent_armies'] ?? [], true)
);
$siblings = array_filter($repo->getArmiesIndex($index[$id]['game_system']), static fn(array $a): bool => $a['id'] !== $id);

$name = $index[$id]['name'];
$path = Seo::armyPath($id);
$base = (new Config())->publicUrl();
$breadcrumb = [
    '@type' => 'BreadcrumbList',
    'itemListElement' => [
        ['@type' => 'ListItem', 'position' => 1, 'name' => 'War Creator', 'item' => "{$base}/"],
        ['@type' => 'ListItem', 'position' => 2, 'name' => 'Toutes les armées', 'item' => "{$base}/armees.php"],
        ['@type' => 'ListItem', 'position' => 3, 'name' => $name, 'item' => "{$base}/{$path}"],
    ],
];

echo LegalInfo::pageStart($name, Seo::head(
    "{$name} : liste d'armée {$game} | War Creator",
    "Composez votre liste d'armée {$name} pour {$game} : " . count($army['units'])
        . ' unités, calcul des points, règles vérifiées et fiche à imprimer. Gratuit, en français.',
    $path,
    $breadcrumb
));
?>
<p class="legal-lead"><?= $h($army['description']) ?></p>
<p><a class="btn btn-primary" href="index.php?armee=<?= $h(rawurlencode($id)) ?>">Composer une liste avec cette armée</a></p>
<section>
    <h2>Unités disponibles</h2>
    <?php foreach ($groups as $label => $units): ?>
    <h3><?= $h($label) ?></h3>
    <ul class="army-links">
        <?php foreach ($units as $u): ?>
        <li><?= $h($u['name']) ?></li>
        <?php endforeach; ?>
    </ul>
    <?php endforeach; ?>
</section>
<section>
    <h2>Éditions de <?= $h($game) ?></h2>
    <p>Vous pouvez composer cette armée avec les règles de composition de ces éditions :</p>
    <ul class="army-links">
        <?php foreach ($editions as $e): ?>
        <li><?= $h($e['name']) ?> <small><?= $h($e['years']) ?></small></li>
        <?php endforeach; ?>
    </ul>
    <p>Selon l'édition, une partie des points et profils peut venir d'une autre : l'outil le signale sur chaque unité concernée.</p>
</section>
<section>
    <h2>Autres armées de <?= $h($game) ?></h2>
    <ul class="army-links">
        <?php foreach ($siblings as $a): ?>
        <li><a href="<?= $h(Seo::armyPath($a['id'])) ?>"><?= $h($a['name']) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <p><a href="armees.php">Voir toutes les armées et les gangs Necromunda</a></p>
</section>
</main>
<?= LegalInfo::footer() ?>
</body></html>
