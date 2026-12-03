<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = resolveActiveUser($repo);
    $ruolo = $user !== null ? (string)$user['ruolo'] : 'ospite';

    $payload = $method === 'GET' ? [] : readRequestPayload();
    if ($method !== 'GET') {
        enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);
    }

    if ($user === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
    }

    enforceMaintenanceModeForUser($repo, $user);

    $allowedLevels = getAllowedAccessLevels($ruolo);

    if ($method === 'GET') {
        $docIdRaw = $_GET['documento_id'] ?? null;
        $docId = ($docIdRaw !== null && is_numeric($docIdRaw)) ? (int)$docIdRaw : 0;
        if ($docId <= 0) {
            sendJsonResponse(['ok' => false, 'error' => 'Parametro documento_id obbligatorio.'], 400);
        }

        $doc = $repo->getDocumentoById($docId);
        if ($doc === null) {
            sendJsonResponse(['ok' => false, 'error' => 'Documento non trovato.'], 404);
        }

        if ((bool)($doc['is_canary'] ?? false) === true && $ruolo !== 'admin') {
            triggerCanaryAlarm($repo, $user, $doc, 'API_DOC_VERSIONS_GET', sprintf('Tentativo lettura versioni Canary doc #%d.', $docId));
        }

        if (!in_array((string)$doc['livello_accesso'], $allowedLevels, true)) {
            logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'document_versions', sprintf('Lettura versioni documento #%d negata al ruolo %s.', $docId, $ruolo), 'critical');
            sendJsonResponse(['ok' => false, 'error' => 'Permessi RBAC insufficienti per consultare le versioni di questo documento.'], 403);
        }

        $versions = $repo->getDocumentVersions($docId);
        sendJsonResponse([
            'ok'         => true,
            'documento'  => $doc,
            'versions'   => $versions,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($method !== 'POST') {
        sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito. Usa GET o POST.'], 405);
    }

    $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
    if ($action !== 'restore') {
        sendJsonResponse(['ok' => false, 'error' => 'Azione non riconosciuta.'], 400);
    }

    $docId = is_numeric($payload['documento_id'] ?? null) ? (int)$payload['documento_id'] : 0;
    $verId = is_numeric($payload['version_id'] ?? null) ? (int)$payload['version_id'] : 0;
    if ($docId <= 0 || $verId <= 0) {
        sendJsonResponse(['ok' => false, 'error' => 'Parametri documento_id e version_id obbligatori.'], 400);
    }

    $doc = $repo->getDocumentoById($docId);
    if ($doc === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Documento non trovato.'], 404);
    }

    if ((bool)($doc['is_canary'] ?? false) === true && $ruolo !== 'admin') {
        triggerCanaryAlarm($repo, $user, $doc, 'API_DOC_VERSIONS_RESTORE', sprintf('Tentativo ripristino versione Canary doc #%d.', $docId));
    }

    $ver = $repo->getDocumentVersionById($verId);
    if ($ver === null || (int)$ver['documento_id'] !== $docId) {
        sendJsonResponse(['ok' => false, 'error' => 'Versione documento non trovata.'], 404);
    }

    if (!canPerformAction($ruolo, 'PUT', 'documenti', (string)$ver['livello_accesso'], (string)$doc['livello_accesso'])) {
        logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'document_versions', sprintf('Ripristino versione #%d su doc #%d negato al ruolo %s.', $verId, $docId, $ruolo), 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Permessi RBAC insufficienti per ripristinare questa versione.'], 403);
    }

    $repo->saveDocumentVersion($doc, (string)$user['nome']);
    $repo->updateDocumento(
        $docId,
        (string)$ver['titolo'],
        (string)$ver['contenuto'],
        (string)($ver['categoria'] ?? $doc['categoria'] ?? 'Generale'),
        (string)$ver['livello_accesso'],
        $doc['progetto_id'] !== null ? (int)$doc['progetto_id'] : null,
        (string)($doc['tipo_file'] ?? 'TXT'),
        (string)$user['nome']
    );

    logAudit(
        $repo,
        $user,
        $ruolo,
        'RIPRISTINO_VERSIONE',
        'documenti',
        sprintf('Ripristinata versione v%d su documento #%d "%s".', (int)$ver['version_number'], $docId, (string)$ver['titolo']),
        'warning'
    );
    logUserActivity(
        $repo,
        $user,
        $ruolo,
        'DOCUMENT_RESTORE',
        'documenti',
        sprintf('Ripristinata versione v%d', (int)$ver['version_number']),
        (string)$ver['titolo'],
        ['documento_id' => $docId, 'version_id' => $verId]
    );

    sendJsonResponse([
        'ok'         => true,
        'documento'  => $repo->getDocumentoById($docId),
        'versions'   => $repo->getDocumentVersions($docId),
        'csrf_token' => Security::getCsrfToken(),
    ]);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database nella cronologia versioni.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
