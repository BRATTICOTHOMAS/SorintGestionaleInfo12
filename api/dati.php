<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = resolveActiveUser($repo);

    if ($user === null) {
        if ($method !== 'GET') {
            $payload = readRequestPayload();
            enforceCsrfOrFail($repo, null, 'ospite', is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);
        }
        $revoked = consumeSessionRevokedFlag();
        sendJsonResponse([
            'ok'              => false,
            'authenticated'   => false,
            'session_expired' => consumeSessionExpiredFlag(),
            'session_revoked' => $revoked,
            'csrf_token'      => Security::getCsrfToken(),
            'error'           => $revoked ? 'Sessione revocata dall\'amministratore.' : 'Autenticazione obbligatoria.',
        ], 401);
    }

    $ruolo = (string)$user['ruolo'];
    enforceMaintenanceModeForUser($repo, $user);
    $allowedLevels = getAllowedAccessLevels($ruolo);
    $isAdmin = $ruolo === 'admin';
    $utenteId = (int)$user['id'];

    if ($method === 'GET') {
        $sedi      = $repo->getSedi();
        $team      = $repo->getTeam();
        $progetti  = $repo->getProgetti();
        $partner   = $repo->getPartner();
        $documenti = $repo->getDocumenti($allowedLevels);

        // Solo l'Admin legge i log globali; Manager/Dipendente leggono solo i propri
        $logs       = $repo->getAiLogs(10, $isAdmin ? null : $utenteId);
        $logsTotal  = $repo->getTotalAiLogsCount($isAdmin ? null : $utenteId);
        $auditLogs  = $repo->getAuditLogs(80, $isAdmin ? null : $utenteId);
        $accessLogs = $isAdmin
            ? $repo->getAccessLogs(120)
            : $repo->getAccessLogsForUser($utenteId, (string)$user['email'], 60);

        $utentiList = $repo->listUsersBasic();
        $utentiFull = $isAdmin ? $repo->listUsersFullSafe() : [];

        $rateLimit = $repo->getRateLimitStatus($utenteId, getAiRateLimitPerHour());
        $dbMeta    = DatabaseConnector::getConnectionMeta();
        $hashChain = $isAdmin
            ? $repo->verifyAuditHashChain()
            : ['intact' => true, 'checked_rows' => count($auditLogs), 'tampered_id' => null];
        $posture     = Security::buildSecurityPosture($hashChain, $dbMeta);
        $siemMetrics = Security::computeSiemMetrics($auditLogs, $accessLogs, $hashChain);

        $curSid = session_id();
        $activeSessions = [];
        if ($isAdmin) {
            $activeSessions = array_map(
                static fn (array $s): array => [
                    ...$s,
                    'is_current' => $curSid !== '' && $curSid === (string)($s['session_id'] ?? ''),
                ],
                $repo->listActiveSessions(80)
            );
        }

        $progettiAttivi = count(array_filter(
            $progetti,
            static fn (array $p): bool => strtolower((string)($p['stato'] ?? 'attivo')) === 'attivo'
        ));
        $progettiCompletati = count(array_filter(
            $progetti,
            static fn (array $p): bool => strtolower((string)($p['stato'] ?? '')) === 'completato'
        ));

        sendJsonResponse([
            'ok'               => true,
            'authenticated'    => true,
            'session_expired'  => consumeSessionExpiredFlag(),
            'csrf_token'       => Security::getCsrfToken(),
            'ruolo'            => $ruolo,
            'allowed_levels'   => $allowedLevels,
            'utente'           => $user,
            'db_meta'          => $dbMeta,
            'rate_limit'       => $rateLimit,
            'security_posture' => $posture,
            'stats'            => [
                'sedi'                => count($sedi),
                'team'                => count($team),
                'progetti'            => count($progetti),
                'progetti_attivi'     => $progettiAttivi,
                'progetti_completati' => $progettiCompletati,
                'partner'             => count($partner),
                'documenti'           => count($documenti),
                'logs'                => $logsTotal,
                'access_logs'         => count($accessLogs),
            ],
            'sedi'          => $sedi,
            'team'          => $team,
            'progetti'      => $progetti,
            'partner'       => $partner,
            'documenti'     => $documenti,
            'logs'            => $logs,
            'audit_logs'      => $auditLogs,
            'access_logs'     => $accessLogs,
            'active_sessions' => $activeSessions,
            'siem_metrics'    => $siemMetrics,
            'system_flags'    => $repo->getAppSettings(),
            'client_ip'       => Security::getClientIp(),
            'blocked_ips'     => $isAdmin ? $repo->listBlockedIps() : [],
            'utenti_list'     => $utentiList,
            'utenti_manage'   => $utentiFull,
        ]);
    }

    if ($method === 'POST') {
        $payload = readRequestPayload();
        enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);

        $titolo         = is_string($payload['titolo'] ?? null) ? trim($payload['titolo']) : '';
        $contenuto      = is_string($payload['contenuto'] ?? null) ? trim($payload['contenuto']) : '';
        $categoria      = is_string($payload['categoria'] ?? null) ? trim($payload['categoria']) : 'Generale';
        $livelloAccesso = is_string($payload['livello_accesso'] ?? null) ? trim($payload['livello_accesso']) : 'dipendente';
        $rawProgettoId  = $payload['progetto_id'] ?? null;
        $tipoFile       = is_string($payload['tipo_file'] ?? null) ? strtoupper(trim($payload['tipo_file'])) : 'TXT';
        $isCanary       = ($ruolo === 'admin') && !empty($payload['is_canary']);
        if ($isCanary) {
            $livelloAccesso = 'admin';
        }

        if (!in_array($livelloAccesso, VALID_ROLES, true)) {
            sendJsonResponse(['ok' => false, 'error' => 'Livello di accesso non valido.'], 400);
        }

        if (!canPerformAction($ruolo, 'POST', 'documenti', $livelloAccesso)) {
            logAudit(
                $repo,
                $user,
                $ruolo,
                'ACCESSO_NEGATO',
                'documenti',
                sprintf('Tentativo creazione documento (%s) negato al ruolo %s.', $livelloAccesso, $ruolo),
                'critical'
            );
            sendJsonResponse(['ok' => false, 'error' => 'Permessi RBAC insufficienti per creare questo documento.'], 403);
        }

        if ($titolo === '' || $contenuto === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Titolo e contenuto del documento sono obbligatori.'], 400);
        }
        if (mb_strlen($titolo) > 150) {
            sendJsonResponse(['ok' => false, 'error' => 'Il titolo non può superare 150 caratteri.'], 400);
        }
        if ($categoria === '') {
            $categoria = 'Generale';
        }
        if (!in_array($tipoFile, ['PDF', 'CSV', 'TXT'], true)) {
            $tipoFile = 'TXT';
        }

        $progettoId = null;
        if ($rawProgettoId !== null && $rawProgettoId !== '') {
            if (!is_numeric($rawProgettoId) || (int)$rawProgettoId <= 0 || $repo->getProgettoById((int)$rawProgettoId) === null) {
                sendJsonResponse(['ok' => false, 'error' => 'Il progetto selezionato non esiste.'], 400);
            }
            $progettoId = (int)$rawProgettoId;
        }

        $payloadScan = Security::scanMaliciousPayload($titolo . "\n" . $contenuto);
        if ($payloadScan['malicious']) {
            logAudit($repo, $user, $ruolo, 'UPLOAD_PAYLOAD_BLOCCATO', 'documenti', sprintf('Payload malevolo (%s) bloccato nel documento "%s".', implode(', ', $payloadScan['matches']), $titolo), 'critical');
            sendJsonResponse(['ok' => false, 'matches' => $payloadScan['matches'], 'error' => 'Payload potenzialmente pericoloso rilevato (' . implode(', ', $payloadScan['matches']) . ').'], 422);
        }

        $indirectScan = Security::scanIndirectPromptInjection($titolo . "\n" . $contenuto);
        if ($indirectScan['blocked']) {
            logAudit($repo, $user, $ruolo, 'INDIRECT_PROMPT_INJECTION_BLOCKED', 'documenti', sprintf('Indirect Prompt Injection bloccata (%s) su "%s".', implode(', ', $indirectScan['matched_rules']), $titolo), 'critical');
            sendJsonResponse(['ok' => false, 'indirect_injection' => true, 'matched_rules' => $indirectScan['matched_rules'], 'error' => 'Documento bloccato da LLM Firewall v2: rilevata Indirect Prompt Injection.'], 422);
        }

        $newId = $repo->createDocumento(
            $titolo,
            $contenuto,
            $categoria,
            $livelloAccesso,
            $progettoId,
            $tipoFile,
            (string)$user['nome'],
            $isCanary
        );
        $createdDoc = $repo->getDocumentoById($newId);

        logAudit(
            $repo,
            $user,
            $ruolo,
            'CREAZIONE',
            'documenti',
            sprintf('Aggiunto documento "%s" (%s).', $titolo, $livelloAccesso),
            'info'
        );

        sendJsonResponse([
            'ok'                       => true,
            'id'                       => $newId,
            'visible_for_current_role' => in_array($livelloAccesso, $allowedLevels, true),
            'documento'                => $createdDoc,
        ], 201);
    }

    sendJsonResponse([
        'ok'    => false,
        'error' => 'Metodo HTTP non consentito. Usa GET o POST.',
    ], 405);
} catch (PDOException) {
    sendJsonResponse([
        'ok'    => false,
        'error' => 'Errore database durante il caricamento dei dati.',
    ], 500);
} catch (Throwable $e) {
    sendJsonResponse([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}
