<?php
declare(strict_types=1);

namespace WarCreator;

/** E-mails du site, envoyés par le serveur d'hébergement (fonction mail de PHP). */
class Mailer
{
    private Config $config;

    public function __construct(Config $config)
    {
        $this->config = $config;
    }

    public function sendPasswordReset(string $to, string $username, string $token): bool
    {
        // Le jeton suit un « # » : le navigateur ne l'envoie ni au serveur, ni aux autres sites
        $link = $this->config->publicUrl() . '/index.php#reset=' . $token;
        $minutes = intdiv(Auth::RESET_LIFETIME, 60);
        return $this->send($to, 'War Creator : changer votre mot de passe', implode("\n", [
            "Bonjour {$username},",
            '',
            'Pour choisir un nouveau mot de passe, ouvrez ce lien :',
            $link,
            '',
            "Il fonctionne une seule fois, pendant {$minutes} minutes.",
            "Si vous n'avez rien demandé, ignorez ce message : votre mot de passe ne change pas.",
            '',
            'War Creator',
        ]));
    }

    private function send(string $to, string $subject, string $text): bool
    {
        // Essais en local : le message est écrit dans un fichier au lieu d'être envoyé
        $file = trim((string)$this->config->get('MAIL_FILE', ''));
        if ($file !== '') {
            return file_put_contents($file, "À : {$to}\nObjet : {$subject}\n\n{$text}\n", LOCK_EX) !== false;
        }

        $from = $this->sender();
        $sent = @mail($to, mb_encode_mimeheader($subject, 'UTF-8', 'B'), chunk_split(base64_encode($text)), [
            'From' => "War Creator <{$from}>",
            'MIME-Version' => '1.0',
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Transfer-Encoding' => 'base64',
            'Auto-Submitted' => 'auto-generated',
        ], '-f' . $from);
        if (!$sent) {
            error_log("Mailer : l'envoi depuis {$from} a échoué.");
        }
        return $sent;
    }

    /** MAIL_FROM, sinon l'adresse du compte d'hébergement : COMPTE.alwaysdata.net donne COMPTE@alwaysdata.net. */
    public function sender(): string
    {
        $from = trim((string)$this->config->get('MAIL_FROM', ''));
        if (preg_match('/^[\w.+-]+@[\w.-]+$/', $from) === 1) {
            return $from;
        }
        $host = (string)parse_url($this->config->publicUrl(), PHP_URL_HOST);
        return preg_match('/^([\w-]+)\.alwaysdata\.net$/', $host, $m) === 1 ? "{$m[1]}@alwaysdata.net" : "no-reply@{$host}";
    }
}
