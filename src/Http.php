<?php
declare(strict_types=1);

namespace WarCreator;

use PDOException;
use RuntimeException;

/** En-têtes des pages HTML et messages d'erreur montrables aux visiteurs. */
class Http
{
    /**
     * N'autorise que les scripts servis par le site : un script injecté dans la page ne s'exécute pas.
     * Ne pas utiliser de <script> en ligne ni d'attribut onclick/onerror, ils seraient bloqués.
     */
    private const CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; "
        . "object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'";

    public static function sendPageHeaders(): void
    {
        header('Content-Security-Policy: ' . self::CSP);
    }

    /** Les erreurs prévues par l'application sont affichées ; les autres vont au journal du serveur. */
    public static function publicMessage(\Throwable $e): string
    {
        if ($e instanceof RuntimeException && !$e instanceof PDOException) {
            return $e->getMessage();
        }
        error_log((string)$e);
        return 'Erreur interne du serveur. Réessayez dans un instant.';
    }

    /** Adresses « modulepreload » des modules importés par un script, pour les charger en parallèle. */
    public static function modulePreloads(string $script): array
    {
        $source = (string)@file_get_contents(dirname(__DIR__) . '/public/assets/js/' . $script);
        preg_match_all('/\bfrom\s+[\'"]\.\/([\w.?=-]+)[\'"]/', $source, $m);
        return array_map(static fn(string $file): string => 'assets/js/' . $file, array_values(array_unique($m[1])));
    }
}
