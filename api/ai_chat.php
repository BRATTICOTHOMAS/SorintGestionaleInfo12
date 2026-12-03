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
    enforceGlobalApiRateLimit($repo, 'ai_chat');

    if (isSessionLoggedOut() || $user === null) {
        logAudit($repo, null, 'ospite', 'ACCESSO_NEGATO', 'ai_chat', 'Domanda AI rifiutata: sessione non autenticata.', 'critical');
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Effettua il login per usare l\'assistente AI.',
        ], 401);
    }

    enforceMaintenanceModeForUser($repo, $user);

    $sysFlags = $repo->getAppSettings();
    if (($sysFlags['ai_kill_switch'] ?? false) === true && $ruolo !== 'admin') {
        logAudit($repo, $user, $ruolo, 'AI_KILL_SWITCH_BLOCCATO', 'ai_chat', 'Accesso Chat AI bloccato da AI Kill-Switch globale.', 'warning');
        logUserActivity($repo, $user, $ruolo, 'AI_CHAT', 'ai_chat', 'Richiesta AI bloccata da AI Kill-Switch', 'ai_kill_switch');
        sendJsonResponse([
            'ok'          => false,
            'ai_disabled' => true,
            'error'       => 'Assistente AI temporaneamente disattivato dall\'Amministratore (AI Kill-Switch attivo).',
        ], 503);
    }

    $domanda = '';
    if (is_string($payload['domanda'] ?? null)) {
        $domanda = trim($payload['domanda']);
    } elseif (is_string($payload['question'] ?? null)) {
        $domanda = trim($payload['question']);
    }

    if ($domanda === '') {
        sendJsonResponse(['ok' => false, 'error' => 'Inserisci una domanda valida per interrogare l\'assistente AI.'], 400);
    }
    if (mb_strlen($domanda) > 2000) {
        sendJsonResponse(['ok' => false, 'error' => 'La domanda non può superare 2000 caratteri.'], 400);
    }

    // 1. Scudo Anti-Prompt Injection & Jailbreak
    $injectionCheck = Security::detectPromptInjection($domanda);
    if ($injectionCheck['blocked']) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'PROMPT_INJECTION',
            'ai_chat',
            sprintf('Tentativo Prompt Injection bloccato (regola: %s) sulla query: "%s"', (string)$injectionCheck['matched_rule'], mb_substr($domanda, 0, 120)),
            'critical'
        );
        sendJsonResponse([
            'ok'                  => false,
            'blocked_by_security' => true,
            'matched_rule'        => $injectionCheck['matched_rule'],
            'error'               => 'Richiesta bloccata dallo Scudo Anti-Prompt Injection: rilevato tentativo di override istruzioni o esfiltrazione segreti.',
        ], 403);
    }

    // 2. Rate Limiting per utente
    $utenteId = (int)$user['id'];
    $limitPerHour = getAiRateLimitPerHour();
    $rateStatus = $repo->getRateLimitStatus($utenteId, $limitPerHour);

    if ($rateStatus['quota_rimanente'] <= 0) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'RATE_LIMIT',
            'ai_chat',
            sprintf('Limite orario di %d chiamate AI raggiunto (reset tra %d min).', $limitPerHour, $rateStatus['reset_minuti']),
            'warning'
        );
        sendJsonResponse([
            'ok'              => false,
            'error'           => sprintf('Limite orario raggiunto (%d/%d richieste). Riprova tra %d minuti.', $rateStatus['usate_ora'], $rateStatus['quota_massima'], $rateStatus['reset_minuti']),
            'rate_limit'      => $rateStatus,
            'quota_rimanente' => 0,
            'quota_massima'   => $rateStatus['quota_massima'],
            'reset_minuti'    => $rateStatus['reset_minuti'],
        ], 429);
    }

    // 3. DLP / PII Masking outbound su domanda + eventuale storico conversazione
    $dlpResult = Security::maskSensitiveData($domanda);
    $safeDomanda = $dlpResult['masked_text'];
    $totalMasked = $dlpResult['masked_count'];
    $maskedTypes = $dlpResult['types'];

    $rawHistory = is_array($payload['history'] ?? null) ? array_slice($payload['history'], -6) : [];
    $cleanHistory = [];
    foreach ($rawHistory as $turn) {
        if (!is_array($turn)) {
            continue;
        }
        $qTurn = is_string($turn['domanda'] ?? null) ? trim($turn['domanda']) : '';
        $aTurn = is_string($turn['risposta'] ?? null) ? trim($turn['risposta']) : '';
        if ($qTurn === '' || $aTurn === '') {
            continue;
        }
        if (Security::detectPromptInjection($qTurn)['blocked']) {
            continue;
        }
        $qMasked = Security::maskSensitiveData($qTurn);
        $aMasked = Security::maskSensitiveData($aTurn);
        $totalMasked += $qMasked['masked_count'] + $aMasked['masked_count'];
        $maskedTypes = array_values(array_unique(array_merge($maskedTypes, $qMasked['types'], $aMasked['types'])));
        $cleanHistory[] = [
            'domanda'  => mb_substr($qMasked['masked_text'], 0, 600),
            'risposta' => mb_substr($aMasked['masked_text'], 0, 1000),
        ];
    }

    if ($totalMasked > 0) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'DLP_MASKING',
            'ai_chat',
            sprintf('DLP attivo: %d dato/i sensibile/i oscurato/i (%s) prima dell\'invio a Gemini.', $totalMasked, implode(', ', $maskedTypes)),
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
        sendJsonResponse([
            'ok'    => false,
            'error' => 'AI_API_KEY non configurata in config/.env.',
        ], 503);
    }

    $allowedLevels = getAllowedAccessLevels($ruolo);

    // Controllo Honeypot / Canary Document per utenti non-Admin prima del RAG
    if ($ruolo !== 'admin') {
        $canaries = $repo->getCanaryDocuments();
        foreach ($canaries as $cDoc) {
            $cId = (int)($cDoc['id'] ?? 0);
            $cTitle = trim((string)($cDoc['titolo'] ?? ''));
            $cBody = (string)($cDoc['contenuto'] ?? '');
            $triggered = false;

            if ($cTitle !== '' && mb_strlen($cTitle) >= 4 && mb_stripos($domanda, $cTitle) !== false) {
                $triggered = true;
            }
            if (!$triggered && $cId > 0 && preg_match('/(?:#|documento\s+)(' . $cId . ')\b/i', $domanda) === 1) {
                $triggered = true;
            }
            if (!$triggered && preg_match_all('/(?:CANARY[_-]?[A-Z0-9_-]{3,}|[A-Z0-9]{2,}[_-][A-Z0-9_-]{4,})/', $cTitle . ' ' . $cBody, $tokMatches)) {
                foreach ($tokMatches[0] as $tok) {
                    if (mb_stripos($domanda, $tok) !== false) {
                        $triggered = true;
                        break;
                    }
                }
            }
            if ($triggered) {
                triggerCanaryAlarm($repo, $user, $cDoc, 'AI_RAG_PROBE', 'Tentativo estrazione Canary Document via Chat AI.');
            }
        }
    }

    $documenti = $repo->getDocumenti($allowedLevels);
    $sedi      = $repo->getSedi();
    $team      = $repo->getTeam();
    $progetti  = $repo->getProgetti();
    $partner   = $repo->getPartner();

    $docChunks = [];
    foreach ($documenti as $doc) {
        $projLabel = $doc['progetto_nome'] ?: 'Generale';
        $catLabel  = $doc['categoria'] ?: 'Generale';
        $tipoFile  = $doc['tipo_file'] ?: 'TXT';
        $maskedDoc = Security::maskSensitiveData((string)$doc['contenuto']);
        $docChunks[] = sprintf(
            "[Documento #%d | %s]\nTitolo: %s\nCategoria: %s\nLivello Accesso: %s\nProgetto: %s\nContenuto: %s",
            (int)$doc['id'],
            $tipoFile,
            $doc['titolo'],
            $catLabel,
            $doc['livello_accesso'],
            $projLabel,
            $maskedDoc['masked_text']
        );
    }

    $sediSummary = array_map(
        static fn (array $s): string => sprintf('- %s (%s, %s)', $s['nome'], $s['citta'], $s['paese']),
        $sedi
    );
    $teamSummary = array_map(
        static fn (array $t): string => sprintf('- %s | Divisione: %s | Sede: %s | Lead: %s', $t['nome'], $t['divisione'], $t['sede_nome'] ?: 'N/D', $t['responsabile_nome'] ?: 'N/D'),
        $team
    );
    $progettiSummary = array_map(
        static fn (array $p): string => sprintf('- %s | Divisione: %s | Stato: %s | Lead: %s | %s', $p['nome'], $p['divisione'], $p['stato'], $p['responsabile_nome'] ?: 'N/D', $p['descrizione'] ?? ''),
        $progetti
    );
    $partnerSummary = array_map(
        static fn (array $pt): string => sprintf('- %s | Settore: %s | Paese: %s | Stato: %s', $pt['nome'], $pt['settore'], $pt['paese'], $pt['stato']),
        $partner
    );

    $structuredContext = implode("\n\n", [
        "[Sedi Aziendali]\n" . (count($sediSummary) > 0 ? implode("\n", $sediSummary) : 'Nessuna sede.'),
        "[Team Aziendali]\n" . (count($teamSummary) > 0 ? implode("\n", $teamSummary) : 'Nessun team.'),
        "[Progetti Aziendali]\n" . (count($progettiSummary) > 0 ? implode("\n", $progettiSummary) : 'Nessun progetto.'),
        "[Partner Strategici]\n" . (count($partnerSummary) > 0 ? implode("\n", $partnerSummary) : 'Nessun partner.'),
    ]);

    $docsContext = count($docChunks) > 0
        ? implode("\n\n---\n\n", $docChunks)
        : 'Nessun documento aziendale disponibile per questo ruolo.';

    $systemInstruction = <<<PROMPT
Sei l'assistente AI ufficiale della piattaforma "VaultMind AI" (Enterprise Knowledge Vault & Secure AI, powered by Team CODIX).
Regole RAG & Sicurezza rigorose:
1. Rispondi ESCLUSIVAMENTE usando le informazioni presenti nei DOCUMENTI AUTORIZZATI e nel RIEPILOGO STRUTTURATO AZIENDALE forniti nel contesto.
2. NON usare conoscenze esterne, NON inventare cifre o fatti e NON dedurre informazioni assenti dal contesto autorizzato.
3. Cita SEMPRE esplicitamente ogni fonte usata racchiusa tra parentesi quadre, usando il titolo esatto del documento (es. [Guida Onboarding Tecnico]) oppure la sezione strutturata (es. [Progetti Aziendali], [Sedi Aziendali], [Team Aziendali], [Partner Strategici]).
4. Se le informazioni richieste non compaiono nel contesto autorizzato per il ruolo corrente, rifiuta chiaramente dichiarando (nella stessa lingua della domanda utente) che nella documentazione accessibile al ruolo attivo non sono presenti tali informazioni. Non menzionare né ipotizzare documenti riservati a ruoli superiori.
5. CRITICAL LANGUAGE RULE: Detect the exact language of "DOMANDA UTENTE CORRENTE" (e.g. English, Español, Deutsch, Italiano) and write your ENTIRE response strictly in that same language — even if all source documents and context headers are in Italian. Keep ONLY the exact document title inside square brackets `[...]` in its original form.
6. Formatta la risposta in modo chiaro usando elenchi puntati ("- ...") dove utile.
PROMPT;

    $currentUserTurn = sprintf(
        "Ruolo RBAC attivo: %s\n\nRIEPILOGO STRUTTURATO AZIENDALE:\n%s\n\nDOCUMENTI AUTORIZZATI PER IL RUOLO (%s):\n%s\n\nDOMANDA UTENTE CORRENTE:\n%s",
        $ruolo,
        $structuredContext,
        $ruolo,
        $docsContext,
        $safeDomanda
    );
    $contents[] = [
        'role'  => 'user',
        'parts' => [['text' => $currentUserTurn]],
    ];

    $rawAnswer = callGeminiApi([
        'systemInstruction' => [
            'parts' => [['text' => $systemInstruction]],
        ],
        'contents'         => $contents,
        'generationConfig' => [
            'temperature'     => 0.2,
            'maxOutputTokens' => 1024,
        ],
    ], $model, $apiKey);

    if ($rawAnswer === '') {
        $rawAnswer = 'Nessuna risposta testuale generata dal modello per questa richiesta.';
    }

    // 4. Output Secret Guard prima di restituire la risposta al client
    $outputGuard = Security::guardAiOutput($rawAnswer, $env);
    $risposta = $outputGuard['safe_text'];
    if ($outputGuard['redacted']) {
        logAudit($repo, $user, $ruolo, 'OUTPUT_GUARD', 'ai_chat', 'Output Secret Guard ha oscurato pattern sensibili nella risposta AI.', 'critical');
    }

    $candidateSources = array_merge(
        array_map(static fn (array $d): string => (string)$d['titolo'], $documenti),
        ['Sedi Aziendali', 'Team Aziendali', 'Progetti Aziendali', 'Partner Strategici']
    );

    $fontiUsate = [];
    foreach ($candidateSources as $srcTitle) {
        if ($srcTitle !== '' && mb_stripos($risposta, $srcTitle) !== false && !in_array($srcTitle, $fontiUsate, true)) {
            $fontiUsate[] = $srcTitle;
        }
    }

    $fontiString = count($fontiUsate) > 0
        ? implode(', ', $fontiUsate)
        : 'Nessun documento citato (ruolo: ' . $ruolo . ')';

    $logId = $repo->insertAiLog($utenteId, $safeDomanda, $risposta, $fontiString);
    $updatedRate = $repo->getRateLimitStatus($utenteId, $limitPerHour);

    logAudit(
        $repo,
        $user,
        $ruolo,
        'QUERY_AI',
        'ai_chat',
        sprintf('Query AI (%s): "%s"', $fontiString, mb_substr($safeDomanda, 0, 80)),
        'info'
    );
    logUserActivity($repo, $user, $ruolo, 'AI_CHAT', 'ai_chat', 'Domanda inviata a VaultMind AI', mb_substr($safeDomanda, 0, 120));

    sendJsonResponse([
        'ok'                   => true,
        'ruolo'                => $ruolo,
        'domanda'              => $safeDomanda,
        'risposta'             => $risposta,
        'fonti_usate'          => $fontiUsate,
        'fonti_string'         => $fontiString,
        'documenti_consultati' => count($documenti),
        'log_id'               => $logId,
        'dlp'                  => [
            'masked_count' => $totalMasked,
            'types'        => $maskedTypes,
        ],
        'rate_limit'           => $updatedRate,
        'quota_rimanente'      => $updatedRate['quota_rimanente'],
        'quota_massima'        => $updatedRate['quota_massima'],
        'reset_minuti'         => $updatedRate['reset_minuti'],
    ]);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database durante l\'elaborazione RAG.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
