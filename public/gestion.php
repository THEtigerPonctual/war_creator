<?php
declare(strict_types=1);
foreach (['Config', 'Database', 'Auth', 'AccountData', 'Http', 'LegalInfo', 'Seo'] as $class) {
    require_once dirname(__DIR__) . "/src/{$class}.php";
}

use WarCreator\Auth;
use WarCreator\Backup;
use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Seo;
use WarCreator\SiteAdmin;

/** Page de l'éditeur : chiffres du site, erreurs signalées, sauvegardes. */

$db = new Database(new Config());
$auth = new Auth($db);
$admin = new SiteAdmin($db);
$backup = new Backup($db);
$h = static fn(mixed $s): string => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$post = static fn(string $key): string => is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$date = static fn(int $time): string => (new DateTimeImmutable("@{$time}"))->setTimezone(new DateTimeZone('Europe/Paris'))->format('d/m/Y à H:i');

Http::sendPageHeaders();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$notices = ['sauvegarde' => 'Sauvegarde créée et vérifiée.', 'signalement' => 'Signalement mis à jour.'];
$notice = $notices[$_GET['ok'] ?? ''] ?? '';
$error = '';
$allowed = false;
try {
    $csrf = $auth->getCsrfToken();
    $user = $auth->currentUser();
    $allowed = ($user['role'] ?? '') === SiteAdmin::ROLE;
    if ($allowed && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $auth->verifyCsrfToken($post('csrf'));
        $done = null;
        switch ($post('action')) {
            case 'backup':
                $backup->create('manuelle');
                $done = 'sauvegarde';
                break;
            case 'download':
                // Le fichier contient les e-mails et les empreintes des mots de passe de tous les comptes
                $auth->confirmPassword($user['id'], $post('password'));
                $path = $backup->path($post('name'));
                header('Content-Type: application/gzip');
                header('Content-Disposition: attachment; filename="' . basename($path) . '"');
                header('Content-Length: ' . filesize($path));
                readfile($path);
                exit;
            case 'report_done':
            case 'report_open':
                $admin->setReportStatus((int)$post('id'), $post('action') === 'report_done');
                $done = 'signalement';
                break;
            case 'report_delete':
                $admin->deleteReport((int)$post('id'));
                $done = 'signalement';
                break;
        }
        if ($done !== null) {
            header("Location: gestion.php?ok={$done}", true, 303);
            exit;
        }
    }
} catch (\Throwable $e) {
    $error = Http::publicMessage($e);
    http_response_code(in_array($e->getCode(), [400, 403, 404, 429], true) ? $e->getCode() : 500);
}
if (!$allowed && $error === '') {
    http_response_code(403);
}

echo LegalInfo::pageStart('Gérer le site', Seo::head('Gérer le site | War Creator', 'Page réservée à l\'éditeur du site.', 'gestion.php'));
if ($notice !== '' && $error === ''): ?><p class="page-notice" role="status"><?= $h($notice) ?></p><?php endif;
if ($error !== ''): ?><p class="auth-error" role="alert"><?= $h($error) ?></p><?php endif;
if (!$allowed): ?>
<p>Cette page est réservée à l'éditeur du site. Si c'est vous, <a href="index.php">connectez-vous</a> d'abord avec votre compte.</p>
<?php else:
    $reports = $admin->reports();
    $open = count(array_filter($reports, static fn(array $r): bool => $r['status'] === 'open'));
    $backups = $backup->list();
    $late = $backups === [] || $backups[0]['time'] < time() - 2 * 86400;
    $button = static fn(string $action, string $label, int $id, string $style): string => '<form method="post" action="gestion.php">'
        . '<input type="hidden" name="csrf" value="' . $h($csrf) . "\"><input type=\"hidden\" name=\"action\" value=\"{$action}\">"
        . "<input type=\"hidden\" name=\"id\" value=\"{$id}\"><button type=\"submit\" class=\"btn btn-sm {$style}\">{$label}</button></form>";
?>
<section>
    <h2>Le site en chiffres</h2>
    <dl class="site-stats">
        <?php foreach ($admin->stats() as $label => $value): ?>
        <div><dt><?= $h($label) ?></dt><dd><?= number_format($value, 0, ',', ' ') ?></dd></div>
        <?php endforeach; ?>
    </dl>
</section>
<section>
    <h2>Erreurs signalées (<?= $open ?> à traiter)</h2>
    <?php if ($reports === []): ?><p>Aucun signalement pour le moment.</p><?php endif; ?>
    <?php foreach ($reports as $r): $isOpen = $r['status'] === 'open'; ?>
    <article class="report<?= $isOpen ? '' : ' report-done' ?>">
        <h3><?= $h(SiteAdmin::TOPICS[$r['topic']] ?? 'Autre') ?><?= $r['subject'] !== '' ? ' : ' . $h($r['subject']) : '' ?></h3>
        <p class="report-message"><?= nl2br($h($r['message'])) ?></p>
        <small><?= $isOpen ? '' : 'Traité. ' ?>Le <?= $date((int)strtotime($r['created_at'] . ' UTC')) ?>, par <?= $r['username'] !== null ? $h($r['username']) : 'un visiteur sans compte' ?>.
            <?= $r['page'] !== '' ? 'Page : ' . $h($r['page']) . '.' : '' ?> Navigateur : <?= $h($r['browser'] !== '' ? $r['browser'] : 'inconnu') ?></small>
        <div class="report-actions">
            <?php if ($r['email'] !== null): ?><a class="btn btn-sm btn-ghost" href="mailto:<?= $h($r['email']) ?>?subject=<?= rawurlencode('Votre signalement sur War Creator') ?>">Répondre</a><?php endif; ?>
            <?= $isOpen ? $button('report_done', 'Marquer traité', (int)$r['id'], 'btn-primary') : $button('report_open', 'Rouvrir', (int)$r['id'], 'btn-ghost') ?>
            <?= $isOpen ? '' : $button('report_delete', 'Effacer', (int)$r['id'], 'btn-danger-outline') ?>
        </div>
    </article>
    <?php endforeach; ?>
</section>
<section>
    <h2>Sauvegardes</h2>
    <p<?= $late ? ' class="auth-error"' : '' ?>><?= $backups === [] ? 'Aucune sauvegarde pour le moment.' : 'Dernière sauvegarde : ' . $date($backups[0]['time']) . '.' ?>
        Elle se fait seule, à la première visite du jour et avant chaque mise à jour du site.</p>
    <?= $button('backup', 'Sauvegarder maintenant', 0, 'btn-primary') ?>
    <?php if ($backups !== []): ?>
    <h3>Télécharger une copie</h3>
    <p>Une copie sur votre ordinateur protège aussi d'une panne de l'hébergeur. Ce fichier contient les e-mails des joueurs : ne le partagez pas, et effacez-le au bout de 30 jours.</p>
    <form method="post" action="gestion.php" class="auth-form page-form">
        <input type="hidden" name="csrf" value="<?= $h($csrf) ?>"><input type="hidden" name="action" value="download">
        <div class="auth-field">
            <label for="backupName">Sauvegarde</label>
            <select id="backupName" name="name">
                <?php foreach ($backups as $b): ?>
                <option value="<?= $h($b['name']) ?>"><?= $date($b['time']) ?>, <?= $h(mb_strtolower(Backup::KINDS[$b['kind']])) ?> (<?= (int)ceil($b['size'] / 1024) ?> Ko)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="auth-field">
            <label for="backupPassword">Votre mot de passe</label>
            <input type="password" id="backupPassword" name="password" autocomplete="current-password" required>
        </div>
        <div class="auth-actions"><button type="submit" class="btn btn-ghost">Télécharger</button></div>
    </form>
    <?php endif; ?>
</section>
<?php endif; ?>
<?= LegalInfo::pageEnd(false) ?>
