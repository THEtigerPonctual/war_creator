<?php
declare(strict_types=1);

namespace WarCreator;

/** Ce que les moteurs de recherche et les aperçus de liens lisent : balises, pages à indexer, plan du site. */
class Seo
{
    /** Adresse écrite dans robots.txt et sitemap.xml, qui sont des fichiers fixes. */
    public const SITE_URL = 'https://war-creator.alwaysdata.net';

    private const SHARE_IMAGE = 'assets/img/partage.png';

    /** Preuve de propriété demandée par Google Search Console : la retirer annule la validation. */
    private const GOOGLE_VERIFICATION = 'zMccsU1K-LvgroJtEnzttqJoYfXimH1JpB6GFPJSlB0';

    /**
     * Balises de l'en-tête d'une page. Une page partagée par un joueur ne se retrouve pas dans les moteurs.
     *
     * @param array<string, mixed>|null $jsonLd Données structurées schema.org
     */
    public static function head(string $title, string $description, string $path, ?array $jsonLd = null): string
    {
        $base = (new Config())->publicUrl();
        $url = "{$base}/{$path}";
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $lines = [
            "<title>{$h($title)}</title>",
            "<meta name=\"description\" content=\"{$h($description)}\">",
            self::isSharedLink() ? '<meta name="robots" content="noindex">' : "<link rel=\"canonical\" href=\"{$h($url)}\">",
            '<meta property="og:type" content="website">',
            '<meta property="og:site_name" content="War Creator">',
            '<meta property="og:locale" content="fr_FR">',
            "<meta property=\"og:title\" content=\"{$h($title)}\">",
            "<meta property=\"og:description\" content=\"{$h($description)}\">",
            "<meta property=\"og:url\" content=\"{$h($url)}\">",
            "<meta property=\"og:image\" content=\"{$h($base . '/' . self::SHARE_IMAGE)}\">",
            '<meta property="og:image:width" content="1200">',
            '<meta property="og:image:height" content="630">',
            '<meta name="twitter:card" content="summary_large_image">',
        ];
        if ($path === '') {
            $lines[] = '<meta name="google-site-verification" content="' . self::GOOGLE_VERIFICATION . '">';
        }
        if ($jsonLd !== null) {
            // Bloc de données, pas un script : la politique de sécurité (CSP) ne le bloque pas
            $json = json_encode(['@context' => 'https://schema.org'] + $jsonLd, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR);
            $lines[] = "<script type=\"application/ld+json\">{$json}</script>";
        }
        return implode("\n    ", $lines) . "\n";
    }

    /** Lien vers la liste, le gang ou la campagne d'un joueur. */
    public static function isSharedLink(): bool
    {
        return isset($_GET['roster']) || isset($_GET['id']) || isset($_GET['code']);
    }

    public static function armyPath(string $armyId): string
    {
        return 'armee.php?nom=' . rawurlencode($armyId);
    }

    /** @return list<string> Pages à faire connaître aux moteurs de recherche */
    public static function publicPaths(Repository $repo): array
    {
        $paths = ['', 'armees.php', 'necromunda.php', 'necromunda2017.php'];
        foreach ($repo->getArmiesIndex('all') as $army) {
            $paths[] = self::armyPath($army['id']);
        }
        return $paths;
    }

    public static function sitemap(Repository $repo): string
    {
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        foreach (self::publicPaths($repo) as $path) {
            $xml .= '  <url><loc>' . htmlspecialchars(self::SITE_URL . '/' . $path, ENT_XML1, 'UTF-8') . "</loc></url>\n";
        }
        return $xml . "</urlset>\n";
    }
}
