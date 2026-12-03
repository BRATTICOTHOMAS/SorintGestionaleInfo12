<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito.'], 405);
}

try {
    $repo = getRepository();
    $user = resolveActiveUser($repo);
    $ruolo = $user !== null ? (string)$user['ruolo'] : 'ospite';

    if ($method === 'POST') {
        $payload = readRequestPayload();
        enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);
    }

    if ($user === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
    }

    if ($ruolo !== 'admin') {
        logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'db_test', 'Diagnostica PDO consentita solo all\'account Admin.', 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Accesso negato: diagnostica DB riservata all\'account Admin.'], 403);
    }

    $meta = DatabaseConnector::getConnectionMeta();
    $diag = $repo->getDatabaseDiagnostics();

    logAudit($repo, $user, $ruolo, 'DB_HEALTH_CHECK', 'database', sprintf('Ping PDO %s OK in %.2f ms.', $meta['driver'], $diag['latency_ms']), 'info');

    sendJsonResponse([
        'ok'           => true,
        'driver'       => $meta['driver'],
        'driver_label' => $meta['driver'] === 'pgsql' ? 'PostgreSQL (PDO)' : 'MySQL / MariaDB (PDO · pgSQL ready)',
        'host'         => $meta['host'],
        'port'         => $meta['port'],
        'dbname'       => $meta['dbname'],
        'version'      => $diag['version'],
        'latency_ms'   => $diag['latency_ms'],
        'tables'       => $diag['tables'],
    ]);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Connessione PDO fallita durante il test diagnostico.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
