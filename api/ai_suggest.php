<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJsonResponse([
        'ok'    => false,
        'error' => 'Metodo HTTP non consentito. Usa POST.',
    ], 405);
}

$payload = readRequestPayload();

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = !isSessionLoggedOut() ? resolveActiveUser($repo) : null;
    $ruolo = $user !== null ? (string)$user['ruolo'] : getCurrentRole();

    enforceCsrfOrFail($repo, $user, $ruolo, is_string($payload['csrf_token'] ?? null) ? $payload['csrf_token'] : null);

    if (isSessionLoggedOut() || $user === null) {
        logAudit($repo, null, 'ospite', 'ACCESSO_NEGATO', 'ai_suggest', 'Suggerimento AI negato: sessione non autenticata.', 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Effettua il login per usare il suggerimento AI.'], 401);
    }

    enforceMaintenanceModeForUser($repo, $user);

    $sysFlags = $repo->getAppSettings();
    if (($sysFlags['ai_kill_switch'] ?? false) === true && $ruolo !== 'admin') {
        sendJsonResponse([
            'ok'          => false,
            'ai_disabled' => true,
            'error'       => 'Funzionalità AI temporaneamente disattivata dall\'Amministratore (AI Kill-Switch attivo).',
        ], 503);
    }

    if (!in_array($ruolo, ['manager', 'admin'], true)) {
        logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'ai_suggest', 'Suggerimento AI riservato a Manager/Admin.', 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Funzione riservata ai ruoli Manager e Admin.'], 403);
    }

    $rawText  = is_string($payload['text'] ?? null) ? trim($payload['text']) : '';
    $filename = is_string($payload['filename'] ?? null) ? trim($payload['filename']) : '';

    if ($rawText === '') {
        sendJsonResponse(['ok' => false, 'error' => 'Nessun contenuto testuale da analizzare.'], 400);
    }

    $excerpt = mb_substr($rawText, 0, 1500);
    if (Security::detectPromptInjection($excerpt)['blocked']) {
        logAudit($repo, $user, $ruolo, 'PROMPT_INJECTION', 'ai_suggest', 'Prompt Injection rilevata nel contenuto inviato a ai_suggest.', 'critical');
        sendJsonResponse(['ok' => false, 'error' => 'Contenuto bloccato dallo Scudo Anti-Prompt Injection.'], 403);
    }

    $dlp = Security::maskSensitiveData($excerpt);
    if ($dlp['masked_count'] > 0) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'DLP_MASKING',
            'ai_suggest',
            sprintf('DLP su auto-compilazione AI: %d dato/i oscurato/i (%s).', $dlp['masked_count'], implode(', ', $dlp['types'])),
            'warning'
        );
    }

    $env    = loadEnvConfig();
    $apiKey = trim($env['AI_API_KEY'] ?? '');
    $model  = trim($env['AI_MODEL'] ?? 'gemini-2.5-flash');
    if ($model === '') {
        $model = 'gemini-2.5-flash';
    }

    if ($apiKey === '' || $apiKey === 'INSERISCI_LA_TUA_GEMINI_API_KEY') {
        sendJsonResponse(['ok' => false, 'error' => 'AI_API_KEY non configurata in config/.env.'], 503);
    }

    $systemPrompt = 'Sei un classificatore documentale enterprise per VaultMind AI. Analizza l\'estratto fornito e restituisci ESCLUSIVAMENTE un oggetto JSON valido con le chiavi: "titolo" (massimo 80 caratteri, chiaro e descrittivo), "categoria" (una tra: Procedure, Tecnico, Riservato, Governance, Generale), "livello_accesso" (una tra: dipendente, manager, admin). Scegli "admin" se contiene dati salariali, budget riservati, credenziali o policy critiche; "manager" se contiene architetture cloud o roadmap strategiche; "dipendente" per guide operative generali.';

    $userPrompt = sprintf(
        "Nome file: %s\nEstratto testo (primi 1500 caratteri):\n%s",
        $filename !== '' ? $filename : 'documento',
        $dlp['masked_text']
    );

    $rawJson = callGeminiApi([
        'systemInstruction' => ['parts' => [['text' => $systemPrompt]]],
        'contents'          => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
        'generationConfig'  => [
            'temperature'      => 0.1,
            'maxOutputTokens'  => 256,
            'responseMimeType' => 'application/json',
        ],
    ], $model, $apiKey);

    $guard = Security::guardAiOutput($rawJson, $env);
    $decoded = json_decode($guard['safe_text'], true);
    if (!is_array($decoded)) {
        if (preg_match('/\{.*\}/s', $guard['safe_text'], $m)) {
            $decoded = json_decode($m[0], true);
        }
    }

    $titolo = is_string($decoded['titolo'] ?? null) && trim($decoded['titolo']) !== ''
        ? mb_substr(trim($decoded['titolo']), 0, 150)
        : 'Documento Aziendale VaultMind';
    $categoria = is_string($decoded['categoria'] ?? null) && trim($decoded['categoria']) !== ''
        ? mb_substr(trim($decoded['categoria']), 0, 50)
        : 'Generale';
    $livello = is_string($decoded['livello_accesso'] ?? null) ? strtolower(trim($decoded['livello_accesso'])) : 'dipendente';
    if (!in_array($livello, VALID_ROLES, true)) {
        $livello = 'dipendente';
    }
    if ($ruolo === 'manager' && $livello === 'admin') {
        $livello = 'manager';
    }

    logAudit($repo, $user, $ruolo, 'AI_SUGGEST', 'ai_suggest', sprintf('Suggeriti metadati AI: "%s" (%s / %s).', $titolo, $categoria, $livello), 'info');

    sendJsonResponse([
        'ok'         => true,
        'suggestion' => [
            'titolo'          => $titolo,
            'categoria'       => $categoria,
            'livello_accesso' => $livello,
        ],
        'dlp' => [
            'masked_count' => $dlp['masked_count'],
            'types'        => $dlp['types'],
        ],
    ]);
} catch (Throwable $e) {
    $code = $e->getCode() >= 400 && $e->getCode() < 600 ? (int)$e->getCode() : 500;
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], $code);
}
