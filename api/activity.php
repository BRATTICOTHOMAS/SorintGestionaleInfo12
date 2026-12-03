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

    if ($method === 'POST') {
        $payload = readRequestPayload();
        enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);

        if ($user === null) {
            sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
        }

        enforceMaintenanceModeForUser($repo, $user);

        $tipoEvento = is_string($payload['tipo_evento'] ?? null) ? strtoupper(trim($payload['tipo_evento'])) : 'NAVIGAZIONE';
        $sezione    = is_string($payload['sezione'] ?? null) ? trim($payload['sezione']) : 'dashboard';
        $azione     = is_string($payload['azione'] ?? null) ? trim($payload['azione']) : 'Evento utente';
        $risorsa    = is_string($payload['risorsa'] ?? null) ? trim($payload['risorsa']) : null;
        $metadata   = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

        if ($azione === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Campo azione obbligatorio.'], 400);
        }

        $metaJson = $metadata !== []
            ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : null;
        $newId = $repo->insertUserActivity(
            (int)$user['id'],
            (string)($user['username'] ?? $user['email'] ?? $user['nome']),
            $ruolo,
            $tipoEvento,
            $sezione,
            $azione,
            $risorsa,
            is_string($metaJson) ? $metaJson : null,
            Security::getClientIp(),
            getSafeUserAgent()
        );

        sendJsonResponse([
            'ok'         => true,
            'id'         => $newId,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    if ($method !== 'GET') {
        sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito. Usa GET o POST.'], 405);
    }

    if ($user === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
    }

    if ($ruolo !== 'admin') {
        logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'activity_control_room', sprintf('Tentativo accesso Control Room Attività negato al ruolo %s.', $ruolo), 'critical');
        logUserActivity($repo, $user, $ruolo, 'UNAUTHORIZED', 'activity', 'Tentativo accesso non autorizzato a Control Room Attività', 'api/activity.php');
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Accesso negato: la Control Room monitoraggio attività è riservata esclusivamente all\'Admin.',
        ], 403);
    }

    $filters = [
        'utente_id'   => $_GET['utente_id'] ?? null,
        'tipo_evento' => $_GET['tipo_evento'] ?? 'all',
        'sezione'     => $_GET['sezione'] ?? 'all',
        'range'       => $_GET['range'] ?? 'all',
        'q'           => $_GET['q'] ?? '',
    ];
    $limitRaw = $_GET['limit'] ?? 200;
    $limit = is_numeric($limitRaw) ? max(1, min(500, (int)$limitRaw)) : 200;

    $events    = $repo->getUserActivities($filters, $limit);
    $summaries = $repo->getUserActivitySummaries();

    $download = is_string($_GET['download'] ?? null) ? strtolower(trim($_GET['download'])) : '';
    if ($download === 'json') {
        Security::applyHttpSecurityHeaders();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="vaultmind-activity-log.json"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo json_encode([
            'platform'       => 'VaultMind AI',
            'generated_at'   => (new DateTimeImmutable())->format(DATE_ATOM),
            'filters'        => $filters,
            'user_summaries' => $summaries,
            'events'         => $events,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        exit;
    }

    if ($download === 'csv') {
        Security::applyHttpSecurityHeaders();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="vaultmind-activity-log.csv"');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        $out = fopen('php://output', 'w');
        if ($out !== false) {
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['ID', 'Data/Ora', 'Username', 'Ruolo', 'Tipo Evento', 'Sezione', 'Azione', 'Risorsa', 'IP']);
            foreach ($events as $ev) {
                fputcsv($out, [
                    Security::sanitizeCsvCell($ev['id'] ?? ''),
                    Security::sanitizeCsvCell($ev['creato_il'] ?? ''),
                    Security::sanitizeCsvCell($ev['username'] ?? ''),
                    Security::sanitizeCsvCell($ev['ruolo'] ?? ''),
                    Security::sanitizeCsvCell($ev['tipo_evento'] ?? ''),
                    Security::sanitizeCsvCell($ev['sezione'] ?? ''),
                    Security::sanitizeCsvCell($ev['azione'] ?? ''),
                    Security::sanitizeCsvCell($ev['risorsa'] ?? ''),
                    Security::sanitizeCsvCell($ev['ip_address'] ?? ''),
                ]);
            }
            fclose($out);
        }
        exit;
    }

    sendJsonResponse([
        'ok'             => true,
        'events'         => $events,
        'user_summaries' => $summaries,
        'stats'          => [
            'total_events' => count($events),
            'users_count'  => count($summaries),
        ],
        'csrf_token'     => Security::getCsrfToken(),
    ]);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database nella Control Room Attività.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
