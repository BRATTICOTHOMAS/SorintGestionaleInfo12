<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

$clearPending2fa = static function (): void {
    unset(
        $_SESSION['pending_2fa_user_id'],
        $_SESSION['pending_2fa_email'],
        $_SESSION['pending_2fa_expires'],
        $_SESSION['pending_2fa_attempts']
    );
};

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);

    if ($method === 'GET') {
        $user           = resolveActiveUser($repo);
        $authenticated  = $user !== null;
        $ruolo          = $authenticated ? (string)$user['ruolo'] : null;
        $sessionExpired = consumeSessionExpiredFlag();
        $sessionRevoked = consumeSessionRevokedFlag();
        $flags          = $repo->getAppSettings();

        $pending2fa = !empty($_SESSION['pending_2fa_user_id'])
            && is_int($_SESSION['pending_2fa_expires'] ?? null)
            && time() <= (int)$_SESSION['pending_2fa_expires'];
        if (!$pending2fa) {
            $clearPending2fa();
        }

        sendJsonResponse([
            'ok'               => true,
            'authenticated'    => $authenticated,
            'requires_2fa'     => !$authenticated && $pending2fa,
            'session_expired'  => $sessionExpired,
            'session_revoked'  => $sessionRevoked,
            'maintenance_mode' => (bool)($flags['maintenance_mode'] ?? false),
            'client_ip'        => Security::getClientIp(),
            'csrf_token'       => Security::getCsrfToken(),
            'ruolo'            => $ruolo,
            'allowed_levels'   => $ruolo !== null ? getAllowedAccessLevels($ruolo) : [],
            'utente'           => $user,
        ]);
    }

    if ($method !== 'POST') {
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Metodo HTTP non consentito. Usa GET o POST.',
        ], 405);
    }

    $payload = readRequestPayload();
    $currentUser = resolveActiveUser($repo);
    $currentRole = $currentUser !== null ? (string)$currentUser['ruolo'] : 'ospite';
    enforceCsrfOrFail($repo, $currentUser, $currentRole, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);
    enforceGlobalApiRateLimit($repo, 'auth');

    $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : 'login';

    if ($action === 'logout' || ($payload['logout'] ?? false) === true) {
        $oldSid = session_id();
        if ($oldSid !== '') {
            try {
                $repo->revokeSession($oldSid);
            } catch (Throwable) {
                // Non blocca logout
            }
        }
        if ($currentUser !== null) {
            logAudit($repo, $currentUser, $currentRole, 'LOGOUT', 'auth', 'Disconnessione utente dalla sessione.', 'info');
            logAccess(
                $repo,
                (int)$currentUser['id'],
                (string)$currentUser['email'],
                (string)$currentUser['nome'],
                $currentRole,
                'logout',
                'Disconnessione volontaria dalla piattaforma.'
            );
            logUserActivity($repo, $currentUser, $currentRole, 'AUTH', 'auth', 'Logout effettuato', (string)($currentUser['username'] ?? $currentUser['email']));
        }

        $clearPending2fa();
        $_SESSION['utente_id']       = null;
        $_SESSION['ruolo']           = null;
        $_SESSION['logged_out']      = true;
        $_SESSION['session_expired'] = false;
        $_SESSION['session_revoked'] = false;
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $newCsrf = Security::rotateCsrfToken();

        sendJsonResponse([
            'ok'            => true,
            'authenticated' => false,
            'csrf_token'    => $newCsrf,
            'utente'        => null,
        ]);
    }

    if ($action === 'cancel_2fa') {
        $clearPending2fa();
        sendJsonResponse([
            'ok'         => true,
            'cancelled'  => true,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'get_demo_totp') {
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Esposizione OTP di login disabilitata. Usa il codice dalla tua app Authenticator configurata nel Profilo.',
        ], 403);
    }

    $env = loadEnvConfig();

    if ($action === 'verify_2fa') {
        $pendingUid = $_SESSION['pending_2fa_user_id'] ?? null;
        $pendingExp = $_SESSION['pending_2fa_expires'] ?? 0;
        if (empty($pendingUid) || !is_int($pendingExp) || time() > $pendingExp) {
            $clearPending2fa();
            sendJsonResponse([
                'ok'    => false,
                'error' => 'Verifica 2FA scaduta. Inserisci nuovamente username/email e password.',
            ], 401);
        }

        $pendingUser = $repo->findUserWithSecretById((int)$pendingUid);
        if ($pendingUser === null || (string)($pendingUser['stato'] ?? 'attivo') === 'sospeso') {
            $clearPending2fa();
            sendJsonResponse(['ok' => false, 'error' => 'Account non autorizzato o sospeso.'], 403);
        }

        $flags = $repo->getAppSettings();
        if (($flags['maintenance_mode'] ?? false) === true && (string)$pendingUser['ruolo'] !== 'admin') {
            $clearPending2fa();
            sendJsonResponse([
                'ok'               => false,
                'maintenance_mode' => true,
                'error'            => 'Piattaforma in Modalità Manutenzione. Accesso consentito solo all\'Amministratore.',
            ], 503);
        }

        $code = is_string($payload['code'] ?? null) ? trim($payload['code']) : '';
        $secret = Security::resolveUserTotpBinarySecret($pendingUser, $env);

        if (!Security::verifyTotpCode($secret, $code, 1, 30)) {
            $attempts = (int)($_SESSION['pending_2fa_attempts'] ?? 0) + 1;
            $_SESSION['pending_2fa_attempts'] = $attempts;
            $clientIp = Security::getClientIp();
            $pRole = (string)$pendingUser['ruolo'];

            if ($attempts >= 5) {
                $repo->recordFailedLoginAttempt((string)$pendingUser['email'], $clientIp);
                $clearPending2fa();
                $msg = sprintf('Troppi codici 2FA TOTP errati (%d/5) per %s: sessione pending annullata.', $attempts, (string)$pendingUser['email']);
                logAudit($repo, $pendingUser, $pRole, '2FA_BLOCCATA', 'auth', $msg, 'critical');
                logAccess($repo, (int)$pendingUser['id'], (string)$pendingUser['email'], (string)$pendingUser['nome'], $pRole, 'bloccato', $msg);
                logUserActivity($repo, $pendingUser, $pRole, 'UNAUTHORIZED', 'auth', '2FA bloccata per troppi tentativi errati', (string)($pendingUser['username'] ?? $pendingUser['email']));
                sendJsonResponse([
                    'ok'           => false,
                    'blocked'      => true,
                    'requires_2fa' => false,
                    'error'        => 'Troppi codici 2FA errati. Sessione 2FA annullata, riesegui il login.',
                ], 429);
            }

            $msg = sprintf('Codice 2FA TOTP errato per %s (tentativo %d/5).', (string)$pendingUser['email'], $attempts);
            logAudit($repo, $pendingUser, $pRole, '2FA_FALLITA', 'auth', $msg, 'warning');
            logAccess($repo, (int)$pendingUser['id'], (string)$pendingUser['email'], (string)$pendingUser['nome'], $pRole, 'password_errata', $msg);
            sendJsonResponse([
                'ok'           => false,
                'requires_2fa' => true,
                'error'        => sprintf('Codice 2FA OTP non valido. Tentativi rimasti: %d.', 5 - $attempts),
            ], 401);
        }

        $clearPending2fa();
        $oldSid = session_id();
        if ($oldSid !== '') {
            try {
                $repo->revokeSession($oldSid);
            } catch (Throwable) {
                // Non blocca login
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $newCsrf = Security::rotateCsrfToken();

        $pRole = (string)$pendingUser['ruolo'];
        $_SESSION['utente_id']       = (int)$pendingUser['id'];
        $_SESSION['ruolo']           = $pRole;
        $_SESSION['logged_out']      = false;
        $_SESSION['session_expired'] = false;
        $_SESSION['session_revoked'] = false;
        $_SESSION['last_activity']   = time();

        registerAuthenticatedSession($repo, $pendingUser);

        $detailMsg = sprintf('Accesso autenticato con verifica 2FA TOTP per %s (%s).', (string)$pendingUser['nome'], $pRole);
        logAudit($repo, $pendingUser, $pRole, 'LOGIN_2FA_OK', 'auth', $detailMsg, 'info');
        logAccess($repo, (int)$pendingUser['id'], (string)$pendingUser['email'], (string)$pendingUser['nome'], $pRole, 'successo', $detailMsg);
        logUserActivity($repo, $pendingUser, $pRole, 'AUTH', 'auth', 'Login completato con 2FA TOTP', (string)($pendingUser['username'] ?? $pendingUser['email']));

        $safeUser = sanitizeUserForClient($pendingUser);
        sendJsonResponse([
            'ok'             => true,
            'authenticated'  => true,
            'requires_2fa'   => false,
            'csrf_token'     => $newCsrf,
            'ruolo'          => $pRole,
            'allowed_levels' => getAllowedAccessLevels($pRole),
            'utente'         => $safeUser,
        ]);
    }

    $identifier = '';
    foreach (['identifier', 'username', 'email'] as $key) {
        if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
            $identifier = trim($payload[$key]);
            break;
        }
    }
    $password = is_string($payload['password'] ?? null) ? $payload['password'] : '';

    if ($identifier === '' || $password === '') {
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Inserisci username o email e password aziendale.',
        ], 400);
    }

    $meta = DatabaseConnector::getConnectionMeta();
    $maxAttempts    = (int)($meta['login_max_attempts'] ?? 5);
    $lockoutMinutes = (int)($meta['login_lockout_minutes'] ?? 5);
    $clientIp       = Security::getClientIp();

    $blockStatus = $repo->isLoginBlocked($identifier, $clientIp, $maxAttempts, $lockoutMinutes);
    if ($blockStatus['blocked']) {
        $msg = sprintf('Account/IP bloccato per %d minuti dopo %d tentativi falliti (%s).', $blockStatus['retry_minutes'], $blockStatus['attempts'], $identifier);
        logAudit($repo, null, 'ospite', 'BRUTE_FORCE_BLOCCATO', 'auth', $msg, 'critical');
        logAccess($repo, null, $identifier, null, null, 'bloccato', $msg);
        sendJsonResponse([
            'ok'            => false,
            'blocked'       => true,
            'retry_minutes' => $blockStatus['retry_minutes'],
            'error'         => sprintf('Troppi tentativi di accesso errati. Account bloccato per %d minuti.', $blockStatus['retry_minutes']),
        ], 429);
    }

    $userRow = $repo->findUserByIdentifier($identifier);
    if ($userRow === null || !password_verify($password, (string)$userRow['password_hash'])) {
        $repo->recordFailedLoginAttempt($identifier, $clientIp);
        $afterStatus = $repo->isLoginBlocked($identifier, $clientIp, $maxAttempts, $lockoutMinutes);

        $targetUid  = $userRow !== null ? (int)$userRow['id'] : null;
        $targetName = $userRow !== null ? (string)$userRow['nome'] : null;
        $targetRole = $userRow !== null ? (string)$userRow['ruolo'] : null;
        $logIdent   = $userRow !== null ? (string)$userRow['email'] : $identifier;

        if ($afterStatus['blocked']) {
            $msg = sprintf('Soglia di %d tentativi falliti raggiunta per %s: blocco %d min attivato.', $maxAttempts, $identifier, $lockoutMinutes);
            logAudit($repo, null, 'ospite', 'BRUTE_FORCE_BLOCCATO', 'auth', $msg, 'critical');
            logAccess($repo, $targetUid, $logIdent, $targetName, $targetRole, 'bloccato', $msg);
            sendJsonResponse([
                'ok'            => false,
                'blocked'       => true,
                'retry_minutes' => $afterStatus['retry_minutes'],
                'error'         => sprintf('Troppi tentativi errati (%d/%d). Accesso bloccato per %d minuti.', $afterStatus['attempts'], $maxAttempts, $lockoutMinutes),
            ], 429);
        }

        $remainingAttempts = max(0, $maxAttempts - $afterStatus['attempts']);
        $msg = sprintf('Password errata o account inesistente per %s (rimasti %d tentativi).', $identifier, $remainingAttempts);
        logAudit($repo, null, 'ospite', 'LOGIN_FALLITO', 'auth', $msg, 'warning');
        logAccess($repo, $targetUid, $logIdent, $targetName, $targetRole, 'password_errata', $msg);
        sendJsonResponse([
            'ok'                 => false,
            'remaining_attempts' => $remainingAttempts,
            'error'              => sprintf('Credenziali non valide. Tentativi rimasti prima del blocco: %d.', $remainingAttempts),
        ], 401);
    }

    if ((string)($userRow['stato'] ?? 'attivo') === 'sospeso') {
        $suspMsg = sprintf('Tentativo di login bloccato: account sospeso (%s).', (string)$userRow['email']);
        logAudit($repo, $userRow, (string)$userRow['ruolo'], 'ACCESSO_NEGATO', 'auth', $suspMsg, 'critical');
        logAccess($repo, (int)$userRow['id'], (string)$userRow['email'], (string)$userRow['nome'], (string)$userRow['ruolo'], 'bloccato', $suspMsg);
        sendJsonResponse([
            'ok'        => false,
            'suspended' => true,
            'error'     => 'Account sospeso dall\'amministratore. Contatta la Governance per la riattivazione.',
        ], 403);
    }

    $flags = $repo->getAppSettings();
    if (($flags['maintenance_mode'] ?? false) === true && (string)$userRow['ruolo'] !== 'admin') {
        $maintMsg = sprintf('Login bloccato per Modalità Manutenzione attiva (%s).', (string)$userRow['email']);
        logAudit($repo, $userRow, (string)$userRow['ruolo'], 'MANUTENZIONE_BLOCCO', 'auth', $maintMsg, 'warning');
        logAccess($repo, (int)$userRow['id'], (string)$userRow['email'], (string)$userRow['nome'], (string)$userRow['ruolo'], 'bloccato', $maintMsg);
        sendJsonResponse([
            'ok'               => false,
            'maintenance_mode' => true,
            'error'            => 'Piattaforma in Modalità Manutenzione. Solo l\'Amministratore può accedere al momento.',
        ], 503);
    }

    $repo->clearLoginAttempts($identifier, $clientIp);

    if (Security::passwordNeedsUpgrade((string)$userRow['password_hash'])) {
        try {
            $upgradedHash = Security::hashPassword($password);
            $repo->rehashUserPasswordSilently((int)$userRow['id'], $upgradedHash);
            $userRow['password_hash'] = $upgradedHash;
            logAudit($repo, $userRow, (string)$userRow['ruolo'], 'PASSWORD_REHASH_ARGON2ID', 'auth', 'Hash password aggiornato automaticamente ad Argon2id.', 'info');
        } catch (Throwable) {
            // Non blocca il login
        }
    }

    if (((int)($userRow['totp_enabled'] ?? 0)) === 1) {
        $oldSid = session_id();
        if ($oldSid !== '') {
            try {
                $repo->revokeSession($oldSid);
            } catch (Throwable) {
                // Non blocca
            }
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $newCsrf = Security::rotateCsrfToken();

        $_SESSION['utente_id']            = null;
        $_SESSION['ruolo']                = null;
        $_SESSION['logged_out']           = true;
        $_SESSION['pending_2fa_user_id']  = (int)$userRow['id'];
        $_SESSION['pending_2fa_email']    = (string)$userRow['email'];
        $_SESSION['pending_2fa_expires']  = time() + 180;
        $_SESSION['pending_2fa_attempts'] = 0;

        logAudit($repo, $userRow, (string)$userRow['ruolo'], 'LOGIN_2FA_RICHIESTO', 'auth', 'Credenziali primarie verificate: richiesta verifica TOTP 2FA.', 'info');

        sendJsonResponse([
            'ok'                 => true,
            'authenticated'      => false,
            'requires_2fa'       => true,
            'method'             => 'totp',
            'email'              => (string)$userRow['email'],
            'expires_in_seconds' => 180,
            'csrf_token'         => $newCsrf,
        ]);
    }

    $clearPending2fa();
    $oldSid = session_id();
    if ($oldSid !== '') {
        try {
            $repo->revokeSession($oldSid);
        } catch (Throwable) {
            // Non blocca
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $newCsrf = Security::rotateCsrfToken();

    $uRole = (string)$userRow['ruolo'];
    $_SESSION['utente_id']       = (int)$userRow['id'];
    $_SESSION['ruolo']           = $uRole;
    $_SESSION['logged_out']      = false;
    $_SESSION['session_expired'] = false;
    $_SESSION['session_revoked'] = false;
    $_SESSION['last_activity']   = time();

    registerAuthenticatedSession($repo, $userRow);

    $detailMsg = sprintf('Accesso autenticato effettuato come %s (%s).', (string)$userRow['nome'], $uRole);
    logAudit($repo, $userRow, $uRole, 'LOGIN', 'auth', $detailMsg, 'info');
    logAccess($repo, (int)$userRow['id'], (string)$userRow['email'], (string)$userRow['nome'], $uRole, 'successo', $detailMsg);
    logUserActivity($repo, $userRow, $uRole, 'AUTH', 'auth', 'Login effettuato', (string)($userRow['username'] ?? $userRow['email']));

    $safeUser = sanitizeUserForClient($userRow);
    sendJsonResponse([
        'ok'             => true,
        'authenticated'  => true,
        'requires_2fa'   => false,
        'client_ip'      => Security::getClientIp(),
        'csrf_token'     => $newCsrf,
        'ruolo'          => $uRole,
        'allowed_levels' => getAllowedAccessLevels($uRole),
        'utente'         => $safeUser,
    ]);
} catch (PDOException) {
    sendJsonResponse([
        'ok'    => false,
        'error' => 'Errore database durante l\'autenticazione.',
    ], 500);
} catch (Throwable $e) {
    sendJsonResponse([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}
