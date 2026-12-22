<?php
declare(strict_types=1);

namespace WarCreator;

class Config
{
    /** @var array<string, string> */
    private array $values = [];
    private string $rootDir;

    public function __construct(?string $rootDir = null, ?array $overrides = null)
    {
        $this->rootDir = $rootDir ?? dirname(__DIR__);
        $envFile = $this->rootDir . DIRECTORY_SEPARATOR . '.env';
        if (is_file($envFile) && is_readable($envFile)) {
            $this->values = $this->parseEnvFile($envFile);
        }
        if ($overrides !== null) {
            foreach ($overrides as $k => $v) {
                $this->values[(string)$k] = (string)$v;
            }
        }
    }

    public function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $this->values)) {
            return $this->values[$key];
        }
        $envVal = getenv($key);
        if ($envVal !== false) {
            return (string)$envVal;
        }
        if (isset($_ENV[$key])) {
            return (string)$_ENV[$key];
        }
        if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
            return $_SERVER[$key];
        }
        return $default;
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $val = $this->get($key);
        if ($val === null || trim($val) === '') {
            return $default;
        }
        return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
    }

    public function getInt(string $key, int $default = 0): int
    {
        $val = $this->get($key);
        if ($val === null || trim($val) === '') {
            return $default;
        }
        return (int)$val;
    }

    public function isProduction(): bool
    {
        $env = strtolower(trim((string)($this->get('APP_ENV', 'development') ?? 'development')));
        return in_array($env, ['prod', 'production'], true);
    }

    /**
     * Adresse publique du site, sans barre finale. Elle ne vient jamais de l'en-tête Host envoyé par le visiteur,
     * sauf en local : sinon un lien envoyé par e-mail pourrait mener vers un autre site.
     */
    public function publicUrl(): string
    {
        $url = rtrim(trim((string)$this->get('APP_URL', '')), '/');
        if (preg_match('#^https?://[\w.-]+(:\d+)?(/[\w./-]*)?$#', $url) === 1 && !str_contains($url, 'VOTRE_COMPTE')) {
            return $url;
        }
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if (preg_match('/^(localhost|127\.0\.0\.1)(:\d+)?$/', $host) === 1) {
            return "http://{$host}";
        }
        return 'https://war-creator.alwaysdata.net';
    }

    public function isHttpsRequest(): bool
    {
        $secureCfg = strtolower(trim((string)($this->get('SESSION_SECURE', 'auto') ?? 'auto')));
        if (in_array($secureCfg, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($secureCfg, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if ((int)($_SERVER['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        // alwaysdata & reverse proxies forward original scheme via X-Forwarded-Proto
        $proto = strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''));
        if ($proto === 'https') {
            return true;
        }
        $ssl = strtolower((string)($_SERVER['HTTP_X_FORWARDED_SSL'] ?? ''));
        return $ssl === 'on';
    }

    /**
     * Resolves database connection parameters.
     * Priority: explicit DB_DRIVER -> MySQL if DB_HOST & DB_NAME are provided -> SQLite fallback for local dev.
     *
     * @return array{driver: string, host: string, port: int, database: string, username: string, password: string, charset: string, sqlite_path: string}
     */
    public function dbConfig(): array
    {
        $host = trim((string)($this->get('DB_HOST', '') ?? ''));
        $database = trim((string)($this->get('DB_NAME', '') ?? ''));
        $driver = strtolower(trim((string)($this->get('DB_DRIVER', '') ?? '')));

        if ($driver === '') {
            $driver = ($host !== '' && $database !== '') ? 'mysql' : 'sqlite';
        }

        $sqliteRel = trim((string)($this->get('DB_SQLITE_PATH', 'storage/war_creator.sqlite') ?? 'storage/war_creator.sqlite'));
        $sqlitePath = $this->resolvePath($sqliteRel);

        return [
            'driver' => $driver,
            'host' => $host !== '' ? $host : '127.0.0.1',
            'port' => $this->getInt('DB_PORT', 3306),
            'database' => $database,
            'username' => trim((string)($this->get('DB_USER', '') ?? '')),
            'password' => (string)($this->get('DB_PASS', '') ?? ''),
            'charset' => trim((string)($this->get('DB_CHARSET', 'utf8mb4') ?? 'utf8mb4')),
            'sqlite_path' => $sqlitePath,
        ];
    }

    public function rootDir(): string
    {
        return $this->rootDir;
    }

    private function resolvePath(string $path): string
    {
        if ($path === ':memory:') {
            return ':memory:';
        }
        if (preg_match('/^([a-zA-Z]:[\\\\\\/]|\\/)/', $path) === 1) {
            return $path;
        }
        return $this->rootDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }

    /**
     * @return array<string, string>
     */
    private function parseEnvFile(string $path): array
    {
        $result = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return $result;
        }
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            if (str_starts_with($trimmed, 'export ')) {
                $trimmed = trim(substr($trimmed, 7));
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if ($key === '') {
                continue;
            }
            $len = strlen($val);
            if ($len >= 2 && (($val[0] === '"' && $val[$len - 1] === '"') || ($val[0] === "'" && $val[$len - 1] === "'"))) {
                $quote = $val[0];
                $val = substr($val, 1, -1);
                if ($quote === '"') {
                    $val = str_replace(['\\n', '\\r', '\\t', '\\"', '\\\\'], ["\n", "\r", "\t", '"', '\\'], $val);
                }
            } else {
                // Strip inline comment after unquoted value
                $hashPos = strpos($val, ' #');
                if ($hashPos !== false) {
                    $val = trim(substr($val, 0, $hashPos));
                }
            }
            // Do not override real OS environment variables (e.g. alwaysdata Web > Sites > Environment)
            if (getenv($key) === false) {
                $result[$key] = $val;
            }
        }
        return $result;
    }
}
