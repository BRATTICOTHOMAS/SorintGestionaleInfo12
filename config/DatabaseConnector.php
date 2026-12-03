<?php
declare(strict_types=1);

/**
 * Connettore Database "Plug & Play" (MariaDB/MySQL & PostgreSQL)
 * Legge i parametri da config/.env (con supporto fallback/override per Docker).
 */
final class DatabaseConnector
{
    /** @var array<string, string>|null */
    private static ?array $envCache = null;

    private static ?PDO $pdoCache = null;

    /**
     * Carica e analizza config/.env una sola volta per richiesta.
     *
     * @return array<string, string>
     */
    public static function loadEnvConfig(): array
    {
        if (self::$envCache !== null) {
            return self::$envCache;
        }

        $env = [];
        $envPath = __DIR__ . '/.env';
        if (is_file($envPath) && is_readable($envPath)) {
            $lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines !== false) {
                foreach ($lines as $rawLine) {
                    $line = trim($rawLine);
                    if ($line === '' || str_starts_with($line, '#')) {
                        continue;
                    }
                    $eqPos = strpos($line, '=');
                    if ($eqPos === false) {
                        continue;
                    }
                    $key = trim(substr($line, 0, $eqPos));
                    $val = trim(substr($line, $eqPos + 1));
                    if ($key === '') {
                        continue;
                    }
                    $len = strlen($val);
                    if ($len >= 2) {
                        $first = $val[0];
                        $last  = $val[$len - 1];
                        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                            $val = substr($val, 1, -1);
                        }
                    }
                    $env[$key] = $val;
                }
            }
        }

        $isDocker = getenv('DOCKER_ENV') === '1';
        $supportedKeys = [
            'DB_DRIVER', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASS',
            'DB_CHARSET', 'DB_DSN', 'AI_API_KEY', 'AI_MODEL', 'AI_RATE_LIMIT_PER_HOUR',
            'SESSION_TIMEOUT_MINUTES', 'LOGIN_MAX_ATTEMPTS', 'LOGIN_LOCKOUT_MINUTES',
            'APP_ENCRYPTION_KEY', 'API_RATE_LIMIT_PER_MIN',
        ];
        foreach ($supportedKeys as $key) {
            $sysVal = getenv($key);
            if ($sysVal !== false && ($isDocker || !array_key_exists($key, $env))) {
                $env[$key] = $sysVal;
            }
        }

        if ($env === []) {
            throw new RuntimeException('Configurazione ambiente non trovata (config/.env mancante).');
        }

        self::$envCache = $env;
        return self::$envCache;
    }

    /**
     * Restituisce il driver attivo ('mysql' o 'pgsql').
     */
    public static function getDriver(): string
    {
        $env = self::loadEnvConfig();
        $customDsn = trim($env['DB_DSN'] ?? '');
        if ($customDsn !== '' && str_starts_with(strtolower($customDsn), 'pgsql:')) {
            return 'pgsql';
        }
        $driver = strtolower(trim($env['DB_DRIVER'] ?? 'mysql'));
        return $driver === 'pgsql' ? 'pgsql' : 'mysql';
    }

    /**
     * Restituisce la connessione PDO configurata con Prepared Statements nativi.
     */
    public static function getConnection(): PDO
    {
        if (self::$pdoCache instanceof PDO) {
            return self::$pdoCache;
        }

        $env       = self::loadEnvConfig();
        $driver    = self::getDriver();
        $host      = trim($env['DB_HOST'] ?? '127.0.0.1');
        $dbname    = trim($env['DB_NAME'] ?? 'prova1');
        $user      = trim($env['DB_USER'] ?? 'root');
        $pass      = $env['DB_PASS'] ?? '';
        $customDsn = trim($env['DB_DSN'] ?? '');

        if ($customDsn !== '') {
            $dsn = $customDsn;
        } elseif ($driver === 'pgsql') {
            $port = trim($env['DB_PORT'] ?? '5432');
            if ($port === '') {
                $port = '5432';
            }
            $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $dbname);
        } else {
            $port = trim($env['DB_PORT'] ?? '3306');
            if ($port === '') {
                $port = '3306';
            }
            $charset = trim($env['DB_CHARSET'] ?? 'utf8mb4');
            $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', $host, $port, $dbname, $charset);
        }

        self::$pdoCache = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);

        return self::$pdoCache;
    }

    /**
     * Restituisce metadati sicuri della configurazione (senza credenziali né API key).
     *
     * @return array<string, mixed>
     */
    public static function getConnectionMeta(): array
    {
        $env         = self::loadEnvConfig();
        $driver      = self::getDriver();
        $defaultPort = $driver === 'pgsql' ? '5432' : '3306';
        $rateLimit   = max(1, (int)($env['AI_RATE_LIMIT_PER_HOUR'] ?? 15));
        $model       = trim($env['AI_MODEL'] ?? 'gemini-2.5-flash');

        return [
            'driver'                  => $driver,
            'host'                    => trim($env['DB_HOST'] ?? '127.0.0.1'),
            'port'                    => trim($env['DB_PORT'] ?? $defaultPort),
            'dbname'                  => trim($env['DB_NAME'] ?? 'prova1'),
            'ai_model'                => $model !== '' ? $model : 'gemini-2.5-flash',
            'rate_limit_per_hour'     => $rateLimit,
            'api_rate_limit_per_min'  => max(10, (int)($env['API_RATE_LIMIT_PER_MIN'] ?? 60)),
            'session_timeout_minutes' => max(1, (int)($env['SESSION_TIMEOUT_MINUTES'] ?? 15)),
            'login_max_attempts'      => max(1, (int)($env['LOGIN_MAX_ATTEMPTS'] ?? 5)),
            'login_lockout_minutes'   => max(1, (int)($env['LOGIN_LOCKOUT_MINUTES'] ?? 5)),
        ];
    }
}
