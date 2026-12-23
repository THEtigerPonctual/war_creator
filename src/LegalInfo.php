<?php
declare(strict_types=1);

namespace WarCreator;

/** Informations affichées par les pages légales, et leurs liens en bas de chaque page. */
class LegalInfo
{
    public const PUBLISHER = 'Barracuda';

    /** Adresse publique pour les demandes sur les données. */
    public const CONTACT_EMAIL = 'war-creator@alwaysdata.net';

    public const MIN_AGE = 15;

    /** Date de la dernière modification du contenu des pages légales. */
    public const UPDATED_ON = '23 décembre 2026';

    public static function contactLink(): string
    {
        $email = htmlspecialchars(self::CONTACT_EMAIL, ENT_QUOTES, 'UTF-8');
        return $email === '' ? '<mark>[adresse e-mail à compléter]</mark>' : "<a href=\"mailto:{$email}\">{$email}</a>";
    }

    public static function footer(): string
    {
        return '<footer class="legal-footer"><a href="armees.php">Toutes les armées</a><a href="mentions-legales.php">Mentions légales</a>'
            . '<a href="confidentialite.php">Confidentialité</a><a href="signaler.php">Signaler une erreur</a></footer>';
    }

    /** En-tête commun aux pages de texte (légales, armées). $head : titre et balises, voir Seo::head(). */
    public static function pageStart(string $title, string $head): string
    {
        $title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        return <<<HTML
            <!DOCTYPE html>
            <html lang="fr">
            <head>
                <meta charset="UTF-8">
                <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
                <meta name="theme-color" content="#161310">
                <link rel="manifest" href="manifest.webmanifest">
                {$head}                <link rel="icon" type="image/svg+xml" href="assets/img/favicon.svg">
                <link rel="stylesheet" href="assets/css/style.css?v=9.6">
                <link rel="stylesheet" href="assets/css/legal.css?v=3">
            </head>
            <body class="legal">
            <header class="topbar">
                <div class="brand">
                    <div class="brand-crest"><img src="assets/img/logo-128.png" alt="" class="brand-logo-img"></div>
                    <div class="brand-text"><p class="legal-brand">WAR CREATOR</p></div>
                </div>
                <a class="btn btn-ghost" href="index.php">Retour au site</a>
            </header>
            <main>
            <h1>{$title}</h1>
            HTML;
    }

    public static function pageEnd(bool $dated = true): string
    {
        return ($dated ? '<p class="legal-date">Dernière mise à jour : ' . self::UPDATED_ON . '.</p>' : '') . '</main>' . self::footer() . '</body></html>';
    }
}
