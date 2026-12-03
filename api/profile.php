<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if ($method !== 'POST') {
    sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito. Usa POST.'], 405);
}

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = resolveActiveUser($repo);
    $ruolo = $user !== null ? (string)$user['ruolo'] : 'ospite';

    $payload = readRequestPayload();
    enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);

    if ($user === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
    }

    enforceMaintenanceModeForUser($repo, $user);

    $uid = (int)$user['id'];
    $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';

    if ($action === 'update_profile') {
        $nome     = is_string($payload['nome'] ?? null) ? trim($payload['nome']) : '';
        $username = is_string($payload['username'] ?? null) ? strtolower(trim($payload['username'])) : '';
        $email    = is_string($payload['email'] ?? null) ? strtolower(trim($payload['email'])) : '';
        $reparto  = is_string($payload['reparto'] ?? null) ? trim($payload['reparto']) : '';
        $telefono = is_string($payload['telefono'] ?? null) ? trim($payload['telefono']) : null;
        $bio      = is_string($payload['bio'] ?? null) ? trim($payload['bio']) : null;

        if ($nome === '' || mb_strlen($nome) > 100) {
            sendJsonResponse(['ok' => false, 'error' => 'Nome completo obbligatorio (max 100 caratteri).'], 400);
        }
        if (preg_match('/^[a-z0-9._-]{3,60}$/', $username) !== 1) {
            sendJsonResponse(['ok' => false, 'error' => 'Username non valido (3-60 caratteri: lettere minuscole, numeri, ".", "_" o "-").'], 400);
        }
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            sendJsonResponse(['ok' => false, 'error' => 'Inserisci un indirizzo email valido.'], 400);
        }

        $byUser = $repo->findUserByUsername($username);
        if ($byUser !== null && (int)$byUser['id'] !== $uid) {
            sendJsonResponse(['ok' => false, 'error' => 'Username già in uso da un altro account.'], 409);
        }
        $byEmail = $repo->findUserByEmail($email);
        if ($byEmail !== null && (int)$byEmail['id'] !== $uid) {
            sendJsonResponse(['ok' => false, 'error' => 'Email già in uso da un altro account.'], 409);
        }

        $repo->updateOwnProfile($uid, $nome, $username, $email, $reparto, $telefono, $bio);
        $updated = sanitizeUserForClient($repo->findUserById($uid) ?? $user);

        logAudit($repo, $updated, $ruolo, 'PROFILO_AGGIORNATO', 'profile', sprintf('Profilo aggiornato da %s (@%s).', $nome, $username), 'info');
        logUserActivity($repo, $updated, $ruolo, 'PROFILE', 'profilo', 'Dati profilo anagrafici aggiornati', $username);

        sendJsonResponse([
            'ok'         => true,
            'utente'     => $updated,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'change_password') {
        $currentPwd = is_string($payload['current_password'] ?? null) ? $payload['current_password'] : '';
        $newPwd     = is_string($payload['new_password'] ?? null) ? $payload['new_password'] : '';
        $confirmPwd = is_string($payload['confirm_password'] ?? null) ? $payload['confirm_password'] : '';

        if ($currentPwd === '' || $newPwd === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Inserisci password attuale e nuova password.'], 400);
        }
        if ($confirmPwd !== '' && $newPwd !== $confirmPwd) {
            sendJsonResponse(['ok' => false, 'error' => 'La conferma della nuova password non coincide.'], 400);
        }

        $fullUser = $repo->findUserWithSecretById($uid);
        if ($fullUser === null || !password_verify($currentPwd, (string)$fullUser['password_hash'])) {
            logAudit($repo, $user, $ruolo, 'CAMBIO_PASSWORD_FALLITO', 'profile', 'Password attuale non corretta durante cambio password.', 'warning');
            sendJsonResponse(['ok' => false, 'error' => 'La password attuale non è corretta.'], 401);
        }

        $pwCheck = Security::validatePasswordStrength($newPwd);
        if (!$pwCheck['valid']) {
            sendJsonResponse([
                'ok'    => false,
                'error' => 'Nuova password troppo debole: mancano ' . implode(', ', $pwCheck['errors']) . '.',
            ], 400);
        }

        if ($repo->isPasswordInRecentHistory($uid, $newPwd, (string)$fullUser['password_hash'], 3)) {
            sendJsonResponse([
                'ok'    => false,
                'error' => 'Policy sicurezza: non puoi riutilizzare la password attuale o una delle ultime 3 password precedenti.',
            ], 400);
        }

        $repo->recordPasswordHistory($uid, (string)$fullUser['password_hash']);
        $newHash = Security::hashPassword($newPwd);
        $repo->changeUserPassword($uid, $newHash, true);
        $updated = sanitizeUserForClient($repo->findUserById($uid) ?? $user);

        logAudit($repo, $updated, $ruolo, 'CAMBIO_PASSWORD', 'profile', 'Password account aggiornata nel rispetto della policy forte.', 'info');
        logUserActivity($repo, $updated, $ruolo, 'PROFILE', 'profilo', 'Password personale aggiornata', (string)($updated['username'] ?? $updated['email']));

        sendJsonResponse([
            'ok'         => true,
            'utente'     => $updated,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'init_2fa') {
        $secretB32 = Security::generateBase32Secret(20);
        $_SESSION['setup_2fa_secret'] = $secretB32;
        $binSecret = Security::base32Decode($secretB32);
        $label = (string)($user['email'] ?? $user['username'] ?? 'utente');

        sendJsonResponse([
            'ok'                => true,
            'secret_base32'     => $secretB32,
            'otpauth_uri'       => Security::buildTotpOtpauthUri($label, $secretB32, 'VaultMind AI'),
            'preview_code'      => Security::generateTotpCode($binSecret, null, 30),
            'seconds_remaining' => Security::getTotpSecondsRemaining(30),
            'csrf_token'        => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'enable_2fa') {
        $code = is_string($payload['code'] ?? null) ? trim($payload['code']) : '';
        $pendingSecret = is_string($_SESSION['setup_2fa_secret'] ?? null) ? trim($_SESSION['setup_2fa_secret']) : '';
        if ($pendingSecret === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Avvia prima la configurazione guidata 2FA.'], 400);
        }
        $binSecret = Security::base32Decode($pendingSecret);
        if (!Security::verifyTotpCode($binSecret, $code, 1, 30)) {
            sendJsonResponse(['ok' => false, 'error' => 'Codice OTP a 6 cifre non valido. Verifica l\'orologio o il segreto.'], 401);
        }

        $repo->setUserTotp($uid, true, $pendingSecret);
        unset($_SESSION['setup_2fa_secret']);
        $updated = sanitizeUserForClient($repo->findUserById($uid) ?? $user);

        logAudit($repo, $updated, $ruolo, '2FA_ATTIVATA', 'profile', 'Autenticazione a 2 fattori (TOTP) attivata sul profilo.', 'info');
        logUserActivity($repo, $updated, $ruolo, 'PROFILE', 'profilo', '2FA TOTP attivata', (string)($updated['username'] ?? $updated['email']));

        sendJsonResponse([
            'ok'         => true,
            'utente'     => $updated,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'disable_2fa') {
        $currentPwd = is_string($payload['current_password'] ?? null) ? $payload['current_password'] : '';
        if ($currentPwd === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Inserisci la password attuale per disattivare la 2FA.'], 400);
        }
        $fullUser = $repo->findUserWithSecretById($uid);
        if ($fullUser === null || !password_verify($currentPwd, (string)$fullUser['password_hash'])) {
            sendJsonResponse(['ok' => false, 'error' => 'Password attuale non corretta.'], 401);
        }

        $repo->setUserTotp($uid, false, null);
        unset($_SESSION['setup_2fa_secret']);
        $updated = sanitizeUserForClient($repo->findUserById($uid) ?? $user);

        logAudit($repo, $updated, $ruolo, '2FA_DISATTIVATA', 'profile', 'Autenticazione a 2 fattori (TOTP) disattivata dal profilo.', 'warning');
        logUserActivity($repo, $updated, $ruolo, 'PROFILE', 'profilo', '2FA TOTP disattivata', (string)($updated['username'] ?? $updated['email']));

        sendJsonResponse([
            'ok'         => true,
            'utente'     => $updated,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    sendJsonResponse(['ok' => false, 'error' => 'Azione profilo non valida.'], 400);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database durante l\'aggiornamento profilo.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
