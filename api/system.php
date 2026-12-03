<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
if (!in_array($method, ['GET', 'POST'], true)) {
    sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito. Usa GET o POST.'], 405);
}

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = resolveActiveUser($repo);
    $ruolo = $user !== null ? (string)$user['ruolo'] : 'ospite';

    $payload = $method === 'POST' ? readRequestPayload() : [];
    if ($method === 'POST') {
        enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);
    }

    if ($user === null) {
        sendJsonResponse(['ok' => false, 'error' => 'Autenticazione richiesta.'], 401);
    }

    if ($method === 'GET') {
        $download = is_string($_GET['download'] ?? null) ? strtolower(trim($_GET['download'])) : '';
        if ($download === 'snapshot') {
            if ($ruolo !== 'admin') {
                logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'system', 'Tentativo export snapshot negato a ruolo non-Admin.', 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Export snapshot completo riservato esclusivamente all\'Admin.'], 403);
            }

            $snapshot = $repo->exportDataSnapshot();
            logAudit($repo, $user, $ruolo, 'SNAPSHOT_EXPORT', 'system', 'Esportato snapshot JSON completo dei dati aziendali.', 'info');
            logUserActivity($repo, $user, $ruolo, 'EXPORT', 'impostazioni', 'Export snapshot completo JSON', 'vaultmind-snapshot.json');

            Security::applyHttpSecurityHeaders();
            $dateStr = (new DateTimeImmutable())->format('Y-m-d');
            header('Content-Type: application/json; charset=utf-8');
            header('Content-Disposition: attachment; filename="vaultmind-snapshot-' . $dateStr . '.json"');
            header('Cache-Control: no-store, no-cache, must-revalidate');
            echo json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
            exit;
        }

        enforceMaintenanceModeForUser($repo, $user);
        sendJsonResponse([
            'ok'           => true,
            'system_flags' => $repo->getAppSettings(),
            'csrf_token'   => Security::getCsrfToken(),
        ]);
    }

    if ($ruolo !== 'admin') {
        logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'system', sprintf('Modifica impostazioni di emergenza negata al ruolo %s.', $ruolo), 'critical');
        logUserActivity($repo, $user, $ruolo, 'UNAUTHORIZED', 'impostazioni', 'Tentativo modifica impostazioni sistema riservate', 'api/system.php');
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Operazione di governance riservata esclusivamente all\'Admin.',
        ], 403);
    }

    $action = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
    $uid = (int)$user['id'];

    if ($action === 'toggle_ai_kill_switch') {
        $enabled = !empty($payload['enabled']);
        $repo->setAppSetting('ai_kill_switch', $enabled ? '1' : '0', $uid);
        $sev = $enabled ? 'critical' : 'warning';
        $msg = $enabled
            ? 'AI Kill-Switch ATTIVATO dall\'Admin: accesso Chat AI disabilitato per utenti non-Admin.'
            : 'AI Kill-Switch DISATTIVATO dall\'Admin: assistente AI nuovamente operativo.';
        logAudit($repo, $user, $ruolo, 'AI_KILL_SWITCH', 'system', $msg, $sev);
        logUserActivity($repo, $user, $ruolo, 'GOVERNANCE', 'system', $enabled ? 'Attivato AI Kill-Switch' : 'Disattivato AI Kill-Switch', 'ai_kill_switch');

        sendJsonResponse([
            'ok'           => true,
            'system_flags' => $repo->getAppSettings(),
            'csrf_token'   => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'toggle_maintenance_mode') {
        $enabled = !empty($payload['enabled']);
        $repo->setAppSetting('maintenance_mode', $enabled ? '1' : '0', $uid);
        $msg = $enabled
            ? 'Modalità Manutenzione ATTIVATA dall\'Admin: accesso consentito al solo Admin.'
            : 'Modalità Manutenzione DISATTIVATA dall\'Admin: piattaforma riaperta a tutti i ruoli.';
        logAudit($repo, $user, $ruolo, 'MAINTENANCE_MODE', 'system', $msg, 'warning');
        logUserActivity($repo, $user, $ruolo, 'GOVERNANCE', 'system', $enabled ? 'Attivata Modalità Manutenzione' : 'Disattivata Modalità Manutenzione', 'maintenance_mode');

        sendJsonResponse([
            'ok'           => true,
            'system_flags' => $repo->getAppSettings(),
            'csrf_token'   => Security::getCsrfToken(),
        ]);
    }

    if ($action === 'restore_snapshot') {
        $snapshot = $payload['snapshot'] ?? null;
        if (!is_array($snapshot)) {
            sendJsonResponse(['ok' => false, 'error' => 'Payload snapshot JSON non valido.'], 400);
        }
        foreach (['sedi', 'team', 'progetti', 'partner', 'documenti'] as $reqKey) {
            if (!isset($snapshot[$reqKey]) || !is_array($snapshot[$reqKey])) {
                sendJsonResponse(['ok' => false, 'error' => sprintf('Snapshot incompleto: chiave "%s" mancante o non valida.', $reqKey)], 400);
            }
        }

        foreach ($snapshot['documenti'] as $docItem) {
            if (!is_array($docItem)) {
                continue;
            }
            $scanTarget = (string)($docItem['titolo'] ?? '') . "\n" . (string)($docItem['contenuto'] ?? '');
            $scan = Security::scanMaliciousPayload($scanTarget);
            if ($scan['malicious']) {
                logAudit($repo, $user, $ruolo, 'UPLOAD_PAYLOAD_BLOCCATO', 'system', sprintf('Ripristino snapshot bloccato: payload sospetto (%s) nei documenti.', implode(', ', $scan['matches'])), 'critical');
                sendJsonResponse([
                    'ok'    => false,
                    'error' => 'Ripristino snapshot bloccato: rilevato payload potenzialmente pericoloso (' . implode(', ', $scan['matches']) . ').',
                ], 422);
            }
            $indirect = Security::scanIndirectPromptInjection($scanTarget);
            if ($indirect['blocked']) {
                logAudit($repo, $user, $ruolo, 'INDIRECT_PROMPT_INJECTION_BLOCKED', 'system', sprintf('Ripristino snapshot bloccato: Indirect Prompt Injection (%s).', implode(', ', $indirect['matched_rules'])), 'critical');
                sendJsonResponse([
                    'ok'    => false,
                    'error' => 'Ripristino snapshot bloccato da LLM Firewall v2: rilevata Indirect Prompt Injection (' . implode(', ', $indirect['matched_rules']) . ').',
                ], 422);
            }
        }

        $counts = $repo->restoreDataSnapshot($snapshot);
        logAudit(
            $repo,
            $user,
            $ruolo,
            'SNAPSHOT_RESTORE',
            'system',
            sprintf('Ripristinato snapshot JSON (sedi: %d, team: %d, progetti: %d, partner: %d, documenti: %d).', $counts['sedi'], $counts['team'], $counts['progetti'], $counts['partner'], $counts['documenti']),
            'warning'
        );
        logUserActivity($repo, $user, $ruolo, 'GOVERNANCE', 'system', 'Ripristinato snapshot dati JSON', 'restore_snapshot', $counts);

        sendJsonResponse([
            'ok'         => true,
            'restored'   => $counts,
            'csrf_token' => Security::getCsrfToken(),
        ]);
    }

    sendJsonResponse(['ok' => false, 'error' => 'Azione sistema non riconosciuta.'], 400);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database nelle impostazioni di sistema.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
