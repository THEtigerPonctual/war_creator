<?php
declare(strict_types=1);
foreach (['Config', 'Database', 'Auth', 'AccountData', 'Mailer', 'Http', 'LegalInfo', 'Seo'] as $class) {
    require_once dirname(__DIR__) . "/src/{$class}.php";
}

use WarCreator\Auth;
use WarCreator\Config;
use WarCreator\Database;
use WarCreator\Http;
use WarCreator\LegalInfo;
use WarCreator\Mailer;
use WarCreator\Seo;
use WarCreator\SiteAdmin;

$config = new Config();
$db = new Database($config);
$auth = new Auth($db);
$h = static fn(mixed $s): string => htmlspecialchars(is_scalar($s) ? (string)$s : '', ENT_QUOTES, 'UTF-8');

Http::sendPageHeaders();
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');

$error = '';
$sent = false;
$user = null;
$csrf = '';
// Page d'où vient le visiteur : chemin et paramètres seulement, et uniquement sur ce site
$from = parse_url((string)($_SERVER['HTTP_REFERER'] ?? '')) ?: [];
$sameSite = ($from['host'] ?? '') === explode(':', (string)($_SERVER['HTTP_HOST'] ?? ''))[0];
$page = $_POST['page'] ?? ($sameSite ? basename($from['path'] ?? '') . (isset($from['query']) ? '?' . $from['query'] : '') : '');

try {
    $csrf = $auth->getCsrfToken();
    $user = $auth->currentUser();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $auth->verifyCsrfToken(is_string($_POST['csrf'] ?? null) ? $_POST['csrf'] : null);
        $auth->throttle('report', 5, 3600);
        $admin = new SiteAdmin($db);
        $admin->addReport($user['id'] ?? null, ['browser' => $_SERVER['HTTP_USER_AGENT'] ?? ''] + $_POST);
        $sent = true;
        try {
            $admin->alert('report', 'une erreur a été signalée', "Un joueur a signalé une erreur. Les messages sont sur la page de gestion :", [new Mailer($config), 'send']);
        } catch (\Throwable $e) {
            error_log((string)$e);
        }
    }
} catch (\Throwable $e) {
    $error = Http::publicMessage($e);
    http_response_code(in_array($e->getCode(), [400, 403, 429, 503], true) ? $e->getCode() : 500);
}

echo LegalInfo::pageStart('Signaler une erreur', Seo::head(
    'Signaler une erreur | War Creator',
    'Un coût faux, une règle mal appliquée, un bouton qui ne répond pas : dites-le à l\'éditeur de War Creator.',
    'signaler.php'
));
?>
<?php if ($sent): ?>
<p class="legal-lead" role="status">Merci, votre message est bien enregistré.</p>
<p><a class="btn btn-primary" href="index.php">Retour au site</a></p>
<?php else: ?>
<p class="legal-lead">Un coût faux, une règle mal appliquée, un bouton qui ne répond pas ? Décrivez-le ici.</p>
<?php if ($error !== ''): ?><p class="auth-error" role="alert"><?= $h($error) ?></p><?php endif; ?>
<form method="post" action="signaler.php" class="auth-form page-form">
    <input type="hidden" name="csrf" value="<?= $h($csrf) ?>">
    <input type="hidden" name="page" value="<?= $h($page) ?>">
    <div class="auth-field">
        <label for="topic">Où est le problème ?</label>
        <select id="topic" name="topic">
            <?php foreach (SiteAdmin::TOPICS as $key => $label): ?>
            <option value="<?= $key ?>"<?= ($_POST['topic'] ?? '') === $key ? ' selected' : '' ?>><?= $h($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="auth-field">
        <label for="subject">Armée, unité et version concernées (facultatif)</label>
        <input type="text" id="subject" name="subject" maxlength="120" placeholder="Ex : Orks, Boyz, 40K V10" value="<?= $h($_POST['subject'] ?? '') ?>">
    </div>
    <div class="auth-field">
        <label for="message">Que se passe-t-il, et qu'attendiez-vous ?</label>
        <textarea id="message" name="message" rows="6" minlength="10" maxlength="<?= SiteAdmin::MAX_MESSAGE ?>" required><?= $h($_POST['message'] ?? '') ?></textarea>
    </div>
    <p class="auth-privacy"><?= $user !== null
        ? 'Votre pseudo accompagne le message, et l\'éditeur peut vous répondre par e-mail.'
        : 'Vous n\'êtes pas connecté : le message est anonyme et ne peut pas recevoir de réponse.' ?>
        La page d'où vous venez et le type de navigateur sont joints. Tout est effacé après 6 mois. <a href="confidentialite.php">Vos données et vos droits</a></p>
    <div class="auth-actions"><button type="submit" class="btn btn-primary">Envoyer</button></div>
</form>
<?php endif; ?>
<?= LegalInfo::pageEnd(false) ?>
