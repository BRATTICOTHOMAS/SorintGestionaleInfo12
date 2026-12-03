<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $repo = getRepository();
    $user = resolveActiveUser($repo);

    if ($user === null) {
        sendJsonResponse([
            'ok'            => false,
            'authenticated' => false,
            'csrf_token'    => Security::getCsrfToken(),
            'error'         => 'Autenticazione richiesta per verificare o gestire i ruoli.',
        ], 401);
    }

    $actualRole = (string)$user['ruolo'];

    if ($method === 'GET') {
        sendJsonResponse([
            'ok'             => true,
            'authenticated'  => true,
            'csrf_token'     => Security::getCsrfToken(),
            'ruolo'          => $actualRole,
            'allowed_levels' => getAllowedAccessLevels($actualRole),
            'utente'         => $user,
        ]);
    }

    if ($method !== 'POST') {
        sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito. Usa GET o POST.'], 405);
    }

    $payload = readRequestPayload();
    enforceCsrfOrFail($repo, $user, $actualRole, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);

    $requestedRole = is_string($payload['ruolo'] ?? null) ? trim($payload['ruolo']) : '';
    if (!in_array($requestedRole, VALID_ROLES, true)) {
        sendJsonResponse(['ok' => false, 'error' => 'Ruolo non valido.'], 400);
    }

    // Impedisce qualsiasi escalation di privilegio verso admin o sopra il proprio ruolo
    $rank = ['dipendente' => 1, 'manager' => 2, 'admin' => 3];
    if ($rank[$requestedRole] > $rank[$actualRole]) {
        logAudit($repo, $user, $actualRole, 'ACCESSO_NEGATO', 'rbac', sprintf('Tentativo di escalation ruolo %s -> %s bloccato.', $actualRole, $requestedRole), 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Non puoi elevare il tuo ruolo sopra i privilegi del tuo account.'], 403);
    }

    $_SESSION['ruolo'] = $requestedRole;
    logAudit($repo, $user, $actualRole, 'CAMBIO_RUOLO', 'rbac', sprintf('Anteprima ruolo RBAC impostata su %s.', $requestedRole), 'warning');

    sendJsonResponse([
        'ok'             => true,
        'csrf_token'     => Security::getCsrfToken(),
        'ruolo'          => $requestedRole,
        'allowed_levels' => getAllowedAccessLevels($requestedRole),
        'utente'         => $user,
    ]);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
