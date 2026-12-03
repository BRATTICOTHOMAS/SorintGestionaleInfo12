<?php
declare(strict_types=1);

ini_set('display_errors', '0');

require_once __DIR__ . '/DatabaseConnector.php';
require_once __DIR__ . '/Security.php';
require_once __DIR__ . '/Repository.php';

/**
 * Bootstrap centrale Sessione Hardened, Security Headers, RBAC e Repository
 * VaultMind AI - Enterprise Knowledge Vault & Secure AI (Team CODIX)
 */

const VALID_ROLES    = ['dipendente', 'manager', 'admin'];
const VALID_ENTITIES = ['sedi', 'team', 'progetti', 'partner', 'documenti', 'utenti'];

/**
 * @return array<string, string>
 */
function loadEnvConfig(): array
{
    return DatabaseConnector::loadEnvConfig();
}

function getDbConnection(): PDO
{
    return DatabaseConnector::getConnection();
}

function getRepository(): Repository
{
    static $repo = null;
    if ($repo instanceof Repository) {
        return $repo;
    }
    $repo = new Repository(
        DatabaseConnector::getConnection(),
        DatabaseConnector::getDriver()
    );
    return $repo;
}

function startAppSession(): void
{
    Security::applyHttpSecurityHeaders();
    $timeoutMinutes = 15;
    try {
        $meta = DatabaseConnector::getConnectionMeta();
        $timeoutMinutes = (int)($meta['session_timeout_minutes'] ?? 15);
    } catch (Throwable) {
        // fallback 15 minuti
    }
    Security::startHardenedSession($timeoutMinutes);

    if (($_SESSION['pending_timeout_log'] ?? false) === true) {
        $_SESSION['pending_timeout_log'] = false;
        try {
            $repo = getRepository();
            $expiredSid = is_string($_SESSION['expired_session_id'] ?? null) ? $_SESSION['expired_session_id'] : '';
            if ($expiredSid !== '') {
                $repo->revokeSession($expiredSid);
            }
            $expiredUid = is_numeric($_SESSION['expired_user_id'] ?? null) ? (int)$_SESSION['expired_user_id'] : null;
            $expiredUser = $expiredUid !== null ? $repo->findUserById($expiredUid) : null;
            $expiredRole = is_string($_SESSION['expired_user_role'] ?? null) ? $_SESSION['expired_user_role'] : 'dipendente';

            $repo->insertAuditLog(
                $expiredUid,
                $expiredUser ? (string)$expiredUser['nome'] : 'Sessione scaduta',
                $expiredRole,
                'SESSION_TIMEOUT',
                'auth',
                sprintf('Timeout inattività (%d minuti) raggiunto: sessione terminata.', $timeoutMinutes),
                'warning',
                Security::getClientIp()
            );

            $repo->insertAccessLog(
                $expiredUid,
                $expiredUser ? (string)$expiredUser['email'] : 'sessione@scaduta',
                $expiredUser ? (string)$expiredUser['nome'] : 'Sessione scaduta',
                $expiredRole,
                'logout',
                Security::getClientIp(),
                getSafeUserAgent(),
                sprintf('Logout automatico per timeout inattività (%d min).', $timeoutMinutes)
            );
        } catch (Throwable) {
            // Non blocca la risposta
        }
    }
}

function getSafeUserAgent(): string
{
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    return is_string($ua) ? mb_substr(trim($ua), 0, 255) : '';
}

function isSessionLoggedOut(): bool
{
    return empty($_SESSION['utente_id']) || ($_SESSION['logged_out'] ?? false) === true;
}

function consumeSessionExpiredFlag(): bool
{
    $flag = ($_SESSION['session_expired'] ?? false) === true;
    $_SESSION['session_expired'] = false;
    return $flag;
}

function consumeSessionRevokedFlag(): bool
{
    $flag = ($_SESSION['session_revoked'] ?? false) === true;
    $_SESSION['session_revoked'] = false;
    return $flag;
}

function registerAuthenticatedSession(Repository $repo, array $userRow): void
{
    $sid = session_id();
    if ($sid !== '') {
        try {
            $repo->upsertActiveSession(
                $sid,
                (int)$userRow['id'],
                (string)$userRow['email'],
                (string)$userRow['ruolo'],
                Security::getClientIp(),
                getSafeUserAgent()
            );
        } catch (Throwable) {
            // Non blocca l'autenticazione
        }
    }
}

function getCurrentRole(): string
{
    $role = $_SESSION['ruolo'] ?? 'dipendente';
    return in_array($role, VALID_ROLES, true) ? $role : 'dipendente';
}

/**
 * @return string[]
 */
function getAllowedAccessLevels(string $ruolo): array
{
    return match ($ruolo) {
        'admin'   => ['dipendente', 'manager', 'admin'],
        'manager' => ['dipendente', 'manager'],
        default   => ['dipendente'],
    };
}

/**
 * Rimuove campi segreti dal payload utente inviato al frontend.
 *
 * @param array<string, mixed> $userRow
 * @return array<string, mixed>
 */
function sanitizeUserForClient(array $userRow): array
{
    unset($userRow['password_hash'], $userRow['totp_secret']);
    $userRow['must_change_password'] = ((int)($userRow['must_change_password'] ?? 0)) === 1;
    $userRow['totp_enabled']         = ((int)($userRow['totp_enabled'] ?? 0)) === 1;
    return $userRow;
}

/**
 * Blocca i profili non-Admin se la Modalità Manutenzione è attiva.
 *
 * @param array<string, mixed> $user
 */
function enforceMaintenanceModeForUser(Repository $repo, array $user): void
{
    if ((string)($user['ruolo'] ?? '') === 'admin') {
        return;
    }
    $flags = $repo->getAppSettings();
    if (($flags['maintenance_mode'] ?? false) === true) {
        logUserActivity(
            $repo,
            $user,
            (string)($user['ruolo'] ?? 'dipendente'),
            'SYSTEM',
            'sistema',
            'Richiesta bloccata per Modalità Manutenzione attiva',
            null,
            ['maintenance_mode' => true]
        );
        sendJsonResponse([
            'ok'               => false,
            'maintenance_mode' => true,
            'error'            => 'Piattaforma in Modalità Manutenzione programmata. Accesso temporaneamente riservato all\'Amministratore.',
        ], 503);
    }
}

/**
 * Zero-Trust: blocca ogni richiesta proveniente da un IP nella blocklist persistente.
 */
function enforceIpBlocklist(Repository $repo): void
{
    $ip = Security::getClientIp();
    $blocked = $repo->isIpBlocked($ip);
    if ($blocked !== null) {
        sendJsonResponse([
            'ok'         => false,
            'ip_blocked' => true,
            'ip'         => $ip,
            'error'      => sprintf('Accesso bloccato dalla policy Zero-Trust per questo indirizzo IP (%s): %s.', $ip, (string)($blocked['reason'] ?? 'Blocco amministrativo')),
        ], 403);
    }
}

/**
 * Rate Limiter globale per IP su endpoint sensibili (auth, crud, upload, ai_chat).
 */
function enforceGlobalApiRateLimit(Repository $repo, string $bucket, ?int $customLimit = null): void
{
    $limit = $customLimit;
    if ($limit === null) {
        try {
            $meta = DatabaseConnector::getConnectionMeta();
            $limit = (int)($meta['api_rate_limit_per_min'] ?? 60);
        } catch (Throwable) {
            $limit = 60;
        }
    }
    $ip = Security::getClientIp();
    $res = $repo->checkAndRecordApiRateLimit($ip, $bucket, $limit);
    if (!$res['allowed']) {
        $retryAfter = max(1, (int)$res['retry_after']);
        if (!headers_sent()) {
            header('Retry-After: ' . $retryAfter);
        }
        logAudit(
            $repo,
            null,
            'ospite',
            'API_RATE_LIMIT_EXCEEDED',
            $bucket,
            sprintf('Rate limit globale API (%d req/min) superato da IP %s su "%s".', $res['limit'], $ip, $bucket),
            'warning'
        );
        sendJsonResponse([
            'ok'          => false,
            'rate_limited'=> true,
            'retry_after' => $retryAfter,
            'error'       => sprintf('Troppe richieste verso "%s" (%d/min). Riprova tra %d secondi.', $bucket, $res['limit'], $retryAfter),
        ], 429);
    }
}

/**
 * Scatta allarme rosso CANARY_TRIGGERED e revoca immediatamente tutte le sessioni dell'utente sospetto.
 *
 * @param array<string, mixed> $user
 * @param array<string, mixed> $canaryDoc
 */
function triggerCanaryAlarm(
    Repository $repo,
    array $user,
    array $canaryDoc,
    string $vector,
    string $detail
): never {
    $uid = (int)($user['id'] ?? 0);
    $ruolo = (string)($user['ruolo'] ?? 'dipendente');
    $docTitle = (string)($canaryDoc['titolo'] ?? ('Documento #' . (int)($canaryDoc['id'] ?? 0)));
    $fullDetail = sprintf('ALLARME HONEYPOT/CANARY [%s] su "%s" (#%d): %s — tutte le sessioni utente revocate.', $vector, $docTitle, (int)($canaryDoc['id'] ?? 0), $detail);

    logAudit($repo, $user, $ruolo, 'CANARY_TRIGGERED', 'security', $fullDetail, 'critical');
    logUserActivity(
        $repo,
        $user,
        $ruolo,
        'SECURITY',
        'canary',
        'Allarme Canary Trap attivato (sessione revocata)',
        $docTitle,
        ['vector' => $vector, 'documento_id' => (int)($canaryDoc['id'] ?? 0)]
    );

    $sid = session_id();
    if ($sid !== '') {
        try {
            $repo->revokeSession($sid);
        } catch (Throwable) {
            // Non blocca
        }
    }
    if ($uid > 0) {
        try {
            $repo->revokeAllSessionsForUser($uid);
        } catch (Throwable) {
            // Non blocca
        }
    }

    $_SESSION['utente_id']       = null;
    $_SESSION['ruolo']           = null;
    $_SESSION['logged_out']      = true;
    $_SESSION['session_revoked'] = true;
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }

    sendJsonResponse([
        'ok'               => false,
        'canary_triggered' => true,
        'session_revoked'  => true,
        'error'            => 'Allarme sicurezza critico (Canary Trap): accesso non autorizzato rilevato. Sessione revocata immediatamente.',
    ], 401);
}

/**
 * Registra telemetria movimenti utente in user_activity_logs.
 *
 * @param array<string, mixed>|null $user
 * @param array<string, mixed> $metadata
 */
function logUserActivity(
    Repository $repo,
    ?array $user,
    string $ruolo,
    string $tipoEvento,
    string $sezione,
    string $azione,
    ?string $risorsa = null,
    array $metadata = []
): void {
    try {
        $uid = $user !== null && isset($user['id']) ? (int)$user['id'] : null;
        $uname = $user !== null
            ? (string)($user['username'] ?? $user['email'] ?? $user['nome'] ?? 'utente')
            : 'ospite';
        $metaJson = $metadata !== []
            ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $repo->insertUserActivity(
            $uid,
            $uname,
            $ruolo,
            $tipoEvento,
            $sezione,
            $azione,
            $risorsa,
            is_string($metaJson) ? $metaJson : null,
            Security::getClientIp(),
            getSafeUserAgent()
        );
    } catch (Throwable) {
        // Non interrompe il flusso applicativo
    }
}

/**
 * Risolve esclusivamente un utente autenticato in sessione (nessun auto-login silenzioso).
 *
 * @return array<string, mixed>|null
 */
function resolveActiveUser(Repository $repo): ?array
{
    if (isSessionLoggedOut()) {
        return null;
    }

    $sid = session_id();
    if ($sid !== '' && $repo->isSessionRevoked($sid)) {
        $_SESSION['utente_id']       = null;
        $_SESSION['ruolo']           = null;
        $_SESSION['logged_out']      = true;
        $_SESSION['session_revoked'] = true;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        return null;
    }

    $sessionUserId = $_SESSION['utente_id'] ?? null;
    if (is_int($sessionUserId) || (is_string($sessionUserId) && ctype_digit($sessionUserId))) {
        $user = $repo->findUserById((int)$sessionUserId);
        if ($user !== null) {
            if ((string)($user['stato'] ?? 'attivo') === 'sospeso') {
                $_SESSION['utente_id']         = null;
                $_SESSION['ruolo']             = null;
                $_SESSION['logged_out']        = true;
                $_SESSION['account_suspended'] = true;
                return null;
            }
            $_SESSION['ruolo'] = $user['ruolo'];
            if ($sid !== '') {
                try {
                    $repo->touchActiveSession($sid);
                } catch (Throwable) {
                    // Ignora errori touch
                }
            }
            return sanitizeUserForClient($user);
        }
    }

    $_SESSION['utente_id']  = null;
    $_SESSION['logged_out'] = true;
    return null;
}

/**
 * @return array<string, mixed>|null
 */
function getActivePersona(PDO $pdo, string $ruolo): ?array
{
    $repo = new Repository($pdo, DatabaseConnector::getDriver());
    return $repo->findUserByRole($ruolo);
}

function getAiRateLimitPerHour(): int
{
    $meta = DatabaseConnector::getConnectionMeta();
    return (int)$meta['rate_limit_per_hour'];
}

function canPerformAction(
    string $ruolo,
    string $method,
    string $entity,
    ?string $targetLevel = null,
    ?string $existingLevel = null
): bool {
    if ($method === 'GET') {
        if ($entity === 'utenti') {
            return $ruolo === 'admin';
        }
        return true;
    }

    if ($ruolo === 'admin') {
        return true;
    }

    if ($ruolo === 'manager') {
        if ($method === 'DELETE' || $entity === 'sedi' || $entity === 'utenti') {
            return false;
        }
        if (!in_array($entity, ['team', 'progetti', 'partner', 'documenti'], true)) {
            return false;
        }
        if ($entity === 'documenti') {
            if ($targetLevel === 'admin' || $existingLevel === 'admin') {
                return false;
            }
        }
        return in_array($method, ['POST', 'PUT', 'PATCH'], true);
    }

    return false;
}

/**
 * @param array<string, mixed>|null $user
 */
function logAudit(
    Repository $repo,
    ?array $user,
    string $ruolo,
    string $azione,
    string $entita,
    string $dettagli,
    string $severity = 'info'
): void {
    try {
        $uid   = $user !== null ? (int)$user['id'] : null;
        $uname = $user !== null ? (string)$user['nome'] : 'Sessione ospite';
        $repo->insertAuditLog(
            $uid,
            $uname,
            $ruolo,
            $azione,
            $entita,
            $dettagli,
            $severity,
            Security::getClientIp()
        );
    } catch (Throwable) {
        // Non interrompe il flusso applicativo
    }
}

function logAccess(
    Repository $repo,
    ?int $utenteId,
    string $emailTentata,
    ?string $utenteNome,
    ?string $ruolo,
    string $esito,
    string $dettagli
): void {
    try {
        $repo->insertAccessLog(
            $utenteId,
            $emailTentata,
            $utenteNome,
            $ruolo,
            $esito,
            Security::getClientIp(),
            getSafeUserAgent(),
            $dettagli
        );
    } catch (Throwable) {
        // Non interrompe il flusso di auth
    }
}

function enforceCsrfOrFail(Repository $repo, ?array $user, string $ruolo, ?string $fallbackBodyToken = null): void
{
    if (!Security::verifyCsrfRequest($fallbackBodyToken)) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'CSRF_BLOCCATO',
            'security',
            'Richiesta bloccata: token X-CSRF-Token mancante o non valido.',
            'critical'
        );
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Token CSRF mancante o non valido. Ricarica la pagina e riprova.',
        ], 403);
    }
}

/**
 * @return array<string, mixed>
 */
function readRequestPayload(): array
{
    $raw = file_get_contents('php://input');
    if ($raw !== false && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return $decoded;
        }
    }

    return is_array($_POST) ? $_POST : [];
}

/**
 * @param array<string, mixed> $body
 */
function callGeminiApi(array $body, string $model, string $apiKey): string
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Estensione PHP cURL non disponibile sul server.', 500);
    }

    $endpoint = sprintf(
        'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
        rawurlencode($model)
    );

    $requestBody = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($requestBody === false) {
        throw new RuntimeException('Errore codifica JSON della richiesta verso Gemini.', 500);
    }

    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $requestBody,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'x-goog-api-key: ' . $apiKey,
        ],
    ]);

    $rawResponse = curl_exec($ch);
    $curlErrno   = curl_errno($ch);
    $curlError   = curl_error($ch);
    $httpCode    = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    unset($ch);

    if ($rawResponse === false || $curlErrno !== 0) {
        throw new RuntimeException('Errore cURL verso Gemini: ' . $curlError, 502);
    }

    $decoded = json_decode((string)$rawResponse, true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Risposta non valida dal servizio Gemini.', 502);
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $apiMsg = $decoded['error']['message'] ?? ('Errore HTTP ' . $httpCode . ' dal servizio Gemini.');
        throw new RuntimeException('Errore API Gemini: ' . $apiMsg, 502);
    }

    $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
    $textSegments = [];
    if (is_array($parts)) {
        foreach ($parts as $part) {
            if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                $textSegments[] = $part['text'];
            }
        }
    }

    return trim(implode("\n", $textSegments));
}

/**
 * @param array<string, mixed> $payload
 */
function sendJsonResponse(array $payload, int $statusCode = 200): never
{
    Security::applyHttpSecurityHeaders();
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }

    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
