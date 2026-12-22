<?php
declare(strict_types=1);

namespace WarCreator;

use PDO;
use RuntimeException;

class Auth
{
    private Database $db;
    private Config $config;
    private bool $usePhpSession;
    /** @var array<string, mixed> */
    private array $memorySession = [];

    public function __construct(Database $db, bool $usePhpSession = true)
    {
        $this->db = $db;
        $this->config = $db->config();
        $this->usePhpSession = $usePhpSession;
    }

    public function startSession(): void
    {
        if (!$this->usePhpSession) {
            return;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        if (headers_sent()) {
            return;
        }

        $lifetime = max(3600, $this->config->getInt('SESSION_LIFETIME', 604800));
        $isSecure = $this->config->isHttpsRequest();

        @ini_set('session.use_strict_mode', '1');
        @ini_set('session.use_only_cookies', '1');
        @ini_set('session.gc_maxlifetime', (string)$lifetime);

        @session_name('war_creator_sid');
        @session_set_cookie_params([
            'lifetime' => $lifetime,
            'path' => '/',
            'domain' => '',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
    }

    public function getCsrfToken(): string
    {
        $this->startSession();
        $token = $this->sessionGet('csrf_token');
        if (!is_string($token) || strlen($token) < 32) {
            $token = bin2hex(random_bytes(32));
            $this->sessionSet('csrf_token', $token);
        }
        return $token;
    }

    public function verifyCsrfToken(?string $provided): void
    {
        $expected = $this->getCsrfToken();
        if (!is_string($provided) || $provided === '' || !hash_equals($expected, $provided)) {
            throw new RuntimeException("Jeton de sécurité (CSRF) invalide ou expiré. Rechargez la page et réessayez.", 403);
        }
    }

    public function allowRegistration(): bool
    {
        return $this->config->getBool('ALLOW_REGISTRATION', true);
    }

    public function currentUserId(): ?int
    {
        $this->startSession();
        $uid = $this->sessionGet('user_id');
        return is_int($uid) && $uid > 0 ? $uid : (is_numeric($uid) && (int)$uid > 0 ? (int)$uid : null);
    }

    public function currentUser(): ?array
    {
        $uid = $this->currentUserId();
        if ($uid === null) {
            return null;
        }
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT u.id, u.username, u.email, u.password_hash, u.role, u.created_at, u.updated_at, u.last_login_at,
                   (SELECT COUNT(*) FROM rosters r WHERE r.user_id = u.id) AS roster_count
            FROM users u
            WHERE u.id = ?
            LIMIT 1
        ');
        $stmt->execute([$uid]);
        $row = $stmt->fetch();
        // Changer le mot de passe déconnecte les autres appareils
        if (!$row || !hash_equals(self::sessionStamp((string)$row['password_hash']), (string)$this->sessionGet('auth_stamp'))) {
            $this->sessionUnset('user_id');
            return null;
        }
        return $this->formatUser($row);
    }

    public function requireUser(): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new RuntimeException("Vous devez être connecté pour effectuer cette action.", 401);
        }
        return $user;
    }

    public function register(string $username, string $email, string $password): array
    {
        if (!$this->allowRegistration()) {
            throw new RuntimeException("Les inscriptions de nouveaux comptes sont actuellement fermées.", 403);
        }

        $this->checkRateLimit('register', 6, 900);

        $cleanUsername = $this->validateUsername($username);
        $cleanEmail = $this->validateEmail($email);
        $this->validatePassword($password);

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT id, username, email FROM users WHERE LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?) LIMIT 1');
        $stmt->execute([$cleanUsername, $cleanEmail]);
        $existing = $stmt->fetch();
        if ($existing) {
            $this->recordAttempt('register');
            if (strtolower((string)$existing['email']) === $cleanEmail) {
                throw new RuntimeException("Cette adresse e-mail est déjà utilisée par un autre compte.", 409);
            }
            throw new RuntimeException("Ce pseudo est déjà pris. Choisissez-en un autre.", 409);
        }

        $this->recordAttempt('register');
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $now = gmdate('Y-m-d H:i:s');

        $ins = $pdo->prepare('
            INSERT INTO users (username, email, password_hash, role, created_at, updated_at, last_login_at)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ');
        $ins->execute([$cleanUsername, $cleanEmail, $hash, 'user', $now, $now, $now]);
        $userId = (int)$pdo->lastInsertId();

        $this->startSession();
        $this->regenerateSession();
        $this->sessionSet('user_id', $userId);
        $this->sessionSet('auth_stamp', self::sessionStamp($hash));
        // Rotate CSRF token on privilege change
        $this->sessionSet('csrf_token', bin2hex(random_bytes(32)));

        return $this->currentUser() ?? [
            'id' => $userId,
            'username' => $cleanUsername,
            'email' => $cleanEmail,
            'role' => 'user',
            'roster_count' => 0,
            'created_at' => $now,
            'last_login_at' => $now,
        ];
    }

    public function login(string $identifier, string $password): array
    {
        $this->checkRateLimit('login', 10, 900);

        $ident = trim($identifier);
        if ($ident === '' || $password === '') {
            throw new RuntimeException("Veuillez renseigner votre identifiant et votre mot de passe.", 400);
        }

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT id, username, email, password_hash, role, created_at, updated_at, last_login_at
            FROM users
            WHERE LOWER(email) = LOWER(?) OR LOWER(username) = LOWER(?)
            LIMIT 1
        ');
        $stmt->execute([$ident, $ident]);
        $row = $stmt->fetch();

        // Plafond par compte visé (pseudo et e-mail confondus), en plus du plafond par adresse IP
        $account = hash('sha256', 'war_creator_acct|' . ($row ? 'id:' . $row['id'] : mb_strtolower($ident, 'UTF-8')));
        $this->checkRateLimit('login_account', 10, 3600, $account);

        // Même durée de calcul que le compte existe ou non
        $valid = $row ? password_verify($password, (string)$row['password_hash']) : (password_hash($password, PASSWORD_DEFAULT) === '');
        if (!$valid) {
            $this->recordAttempt('login');
            $this->recordAttempt('login_account', $account);
            throw new RuntimeException("Identifiant ou mot de passe incorrect.", 401);
        }

        $now = gmdate('Y-m-d H:i:s');
        if (password_needs_rehash((string)$row['password_hash'], PASSWORD_DEFAULT)) {
            $newHash = password_hash($password, PASSWORD_DEFAULT);
            $upd = $pdo->prepare('UPDATE users SET password_hash = ?, last_login_at = ?, updated_at = ? WHERE id = ?');
            $upd->execute([$newHash, $now, $now, (int)$row['id']]);
            $row['password_hash'] = $newHash;
        } else {
            $upd = $pdo->prepare('UPDATE users SET last_login_at = ? WHERE id = ?');
            $upd->execute([$now, (int)$row['id']]);
        }

        $this->clearAttempts('login');
        $this->clearAttempts('login_account', $account);
        $this->startSession();
        $this->regenerateSession();
        $this->sessionSet('user_id', (int)$row['id']);
        $this->sessionSet('auth_stamp', self::sessionStamp((string)$row['password_hash']));
        $this->sessionSet('csrf_token', bin2hex(random_bytes(32)));

        return $this->currentUser() ?? $this->formatUser($row);
    }

    public function logout(): void
    {
        $this->startSession();
        if (!$this->usePhpSession) {
            $this->memorySession = [];
            return;
        }
        $_SESSION = [];
        if (ini_get('session.use_cookies') && !headers_sent()) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params['path'] ?? '/',
                    'domain' => $params['domain'] ?? '',
                    'secure' => (bool)($params['secure'] ?? false),
                    'httponly' => (bool)($params['httponly'] ?? true),
                    'samesite' => $params['samesite'] ?? 'Lax',
                ]
            );
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    public function updateProfile(int $userId, string $username, string $email): array
    {
        $cleanUsername = $this->validateUsername($username);
        $cleanEmail = $this->validateEmail($email);

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('
            SELECT id, username, email FROM users
            WHERE (LOWER(username) = LOWER(?) OR LOWER(email) = LOWER(?)) AND id <> ?
            LIMIT 1
        ');
        $stmt->execute([$cleanUsername, $cleanEmail, $userId]);
        $conflict = $stmt->fetch();
        if ($conflict) {
            if (strtolower((string)$conflict['email']) === $cleanEmail) {
                throw new RuntimeException("Cette adresse e-mail est déjà utilisée par un autre compte.", 409);
            }
            throw new RuntimeException("Ce pseudo est déjà utilisé par un autre compte.", 409);
        }

        $now = gmdate('Y-m-d H:i:s');
        $upd = $pdo->prepare('UPDATE users SET username = ?, email = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$cleanUsername, $cleanEmail, $now, $userId]);

        $user = $this->currentUser();
        if ($user === null) {
            throw new RuntimeException("Compte introuvable.", 404);
        }
        return $user;
    }

    public function changePassword(int $userId, string $currentPassword, string $newPassword): void
    {
        $this->validatePassword($newPassword);
        $this->checkRateLimit('password', 10, 900);

        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($currentPassword, (string)$row['password_hash'])) {
            $this->recordAttempt('password');
            throw new RuntimeException("Le mot de passe actuel est incorrect.", 400);
        }

        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $now = gmdate('Y-m-d H:i:s');
        $upd = $pdo->prepare('UPDATE users SET password_hash = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$newHash, $now, $userId]);
        $this->regenerateSession();
        $this->sessionSet('auth_stamp', self::sessionStamp($newHash));
    }

    public function deleteAccount(int $userId, string $password): void
    {
        $this->checkRateLimit('password', 10, 900);
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ? LIMIT 1');
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row || !password_verify($password, (string)$row['password_hash'])) {
            $this->recordAttempt('password');
            throw new RuntimeException("Mot de passe incorrect. Suppression annulée.", 400);
        }

        (new AccountData($this->db))->delete($userId);
        $this->logout();
    }

    private function validateUsername(string $username): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', $username) ?? '');
        $len = mb_strlen($clean, 'UTF-8');
        if ($len < 3 || $len > 32) {
            throw new RuntimeException("Le pseudo doit contenir entre 3 et 32 caractères.", 400);
        }
        if (preg_match('/^[a-zA-Z0-9À-ÿ _-]+$/u', $clean) !== 1) {
            throw new RuntimeException("Le pseudo ne peut contenir que des lettres, chiffres, espaces, tirets et underscores.", 400);
        }
        return $clean;
    }

    private function validateEmail(string $email): string
    {
        $clean = strtolower(trim($email));
        if ($clean === '' || strlen($clean) > 190 || filter_var($clean, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException("Veuillez saisir une adresse e-mail valide.", 400);
        }
        return $clean;
    }

    private function validatePassword(string $password): void
    {
        $len = strlen($password);
        if ($len < 8) {
            throw new RuntimeException("Le mot de passe doit contenir au moins 8 caractères.", 400);
        }
        if ($len > 128) {
            throw new RuntimeException("Le mot de passe ne doit pas dépasser 128 caractères.", 400);
        }
        // Exemple de la CNIL pour un accès limité en nombre d'essais : 8 caractères de 3 types différents
        $types = preg_match('/\p{Ll}/u', $password) + preg_match('/\p{Lu}/u', $password)
            + preg_match('/\d/', $password) + preg_match('/[^\p{L}\d]/u', $password);
        if ($types < 3) {
            throw new RuntimeException("Le mot de passe doit mélanger au moins 3 de ces types : minuscule, majuscule, chiffre, caractère spécial.", 400);
        }
    }

    private function formatUser(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'username' => (string)$row['username'],
            'email' => (string)$row['email'],
            'role' => (string)($row['role'] ?? 'user'),
            'roster_count' => isset($row['roster_count']) ? (int)$row['roster_count'] : 0,
            'created_at' => $this->toIsoDate((string)($row['created_at'] ?? '')),
            'last_login_at' => !empty($row['last_login_at']) ? $this->toIsoDate((string)$row['last_login_at']) : null,
        ];
    }

    private function toIsoDate(string $dt): string
    {
        if ($dt === '') {
            return gmdate('c');
        }
        if (str_contains($dt, 'T')) {
            return $dt;
        }
        return str_replace(' ', 'T', $dt) . 'Z';
    }

    /** Empreinte gardée en session : elle change avec le mot de passe. */
    private static function sessionStamp(string $passwordHash): string
    {
        return hash('sha256', 'war_creator_session|' . $passwordHash);
    }

    private function clientIpHash(): string
    {
        // Le proxy alwaysdata retire cet en-tête s'il vient du visiteur, puis y met la vraie adresse
        $ip = '';
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
            $ip = trim($parts[0]);
        } elseif (!empty($_SERVER['REMOTE_ADDR'])) {
            $ip = (string)$_SERVER['REMOTE_ADDR'];
        } else {
            $ip = 'cli';
        }
        return hash('sha256', 'war_creator_rl|' . $ip);
    }

    private function checkRateLimit(string $action, int $maxAttempts, int $windowSeconds, ?string $subject = null): void
    {
        $pdo = $this->db->pdo();
        $cutoff = time() - $windowSeconds;
        // Opportunistic cleanup of old entries
        $pdo->prepare('DELETE FROM auth_attempts WHERE attempted_at < ?')->execute([time() - 3600]);

        $stmt = $pdo->prepare('SELECT COUNT(*) FROM auth_attempts WHERE ip_hash = ? AND action = ? AND attempted_at >= ?');
        $stmt->execute([$subject ?? $this->clientIpHash(), $action, $cutoff]);
        $count = (int)$stmt->fetchColumn();
        if ($count >= $maxAttempts) {
            throw new RuntimeException("Trop de tentatives récentes. Veuillez patienter quelques minutes avant de réessayer.", 429);
        }
    }

    private function recordAttempt(string $action, ?string $subject = null): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('INSERT INTO auth_attempts (ip_hash, action, attempted_at) VALUES (?, ?, ?)');
        $stmt->execute([$subject ?? $this->clientIpHash(), $action, time()]);
    }

    private function clearAttempts(string $action, ?string $subject = null): void
    {
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare('DELETE FROM auth_attempts WHERE ip_hash = ? AND action = ?');
        $stmt->execute([$subject ?? $this->clientIpHash(), $action]);
    }

    private function regenerateSession(): void
    {
        if ($this->usePhpSession && session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
            @session_regenerate_id(true);
        }
    }

    private function sessionGet(string $key): mixed
    {
        if (!$this->usePhpSession) {
            return $this->memorySession[$key] ?? null;
        }
        return $_SESSION[$key] ?? null;
    }

    private function sessionSet(string $key, mixed $value): void
    {
        if (!$this->usePhpSession) {
            $this->memorySession[$key] = $value;
            return;
        }
        $_SESSION[$key] = $value;
    }

    private function sessionUnset(string $key): void
    {
        if (!$this->usePhpSession) {
            unset($this->memorySession[$key]);
            return;
        }
        unset($_SESSION[$key]);
    }
}
