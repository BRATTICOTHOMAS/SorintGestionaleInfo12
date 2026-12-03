<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';

startAppSession();

if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    sendJsonResponse([
        'ok'    => false,
        'error' => 'Metodo HTTP non consentito. Usa POST multipart/form-data.',
    ], 405);
}

const MAX_UPLOAD_BYTES = 5242880; // 5 MB

try {
    $repo = getRepository();
    enforceIpBlocklist($repo);
    $user = !isSessionLoggedOut() ? resolveActiveUser($repo) : null;
    $ruolo = $user !== null ? (string)$user['ruolo'] : getCurrentRole();

    enforceCsrfOrFail($repo, $user, $ruolo, is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null);
    enforceGlobalApiRateLimit($repo, 'upload');

    if (isSessionLoggedOut() || $user === null) {
        logAudit($repo, null, 'ospite', 'ACCESSO_NEGATO', 'upload', 'Tentativo upload senza login.', 'critical');
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Devi effettuare il login prima di caricare documenti.',
        ], 401);
    }

    enforceMaintenanceModeForUser($repo, $user);

    $allowedLevels = getAllowedAccessLevels($ruolo);
    $livelloAccesso = is_string($_POST['livello_accesso'] ?? null) ? trim($_POST['livello_accesso']) : 'dipendente';
    if (!in_array($livelloAccesso, VALID_ROLES, true)) {
        sendJsonResponse(['ok' => false, 'error' => 'Livello di accesso RBAC non valido.'], 400);
    }

    if (!canPerformAction($ruolo, 'POST', 'documenti', $livelloAccesso)) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'ACCESSO_NEGATO',
            'upload',
            sprintf('Upload documento (%s) negato al ruolo %s.', $livelloAccesso, $ruolo),
            'critical'
        );
        sendJsonResponse([
            'ok'    => false,
            'error' => sprintf('Permessi RBAC insufficienti: il ruolo %s non può caricare documenti di livello %s.', $ruolo, $livelloAccesso),
        ], 403);
    }

    if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
        sendJsonResponse(['ok' => false, 'error' => 'Nessun file ricevuto. Seleziona un file PDF, TXT o CSV.'], 400);
    }

    $file = $_FILES['file'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        sendJsonResponse(['ok' => false, 'error' => 'Errore caricamento file (codice ' . (int)($file['error'] ?? -1) . ').'], 400);
    }

    $size = (int)($file['size'] ?? 0);
    if ($size <= 0 || $size > MAX_UPLOAD_BYTES) {
        sendJsonResponse(['ok' => false, 'error' => 'Dimensione file non valida. Limite massimo: 5 MB.'], 400);
    }

    $rawBaseName = basename((string)($file['name'] ?? 'documento.txt'));
    $sanitizedFilename = preg_replace('/[^A-Za-z0-9._-]/', '_', $rawBaseName) ?? 'documento.txt';
    $sanitizedFilename = ltrim($sanitizedFilename, '.');
    $ext = strtolower(pathinfo($sanitizedFilename, PATHINFO_EXTENSION));

    if (!in_array($ext, ['pdf', 'txt', 'csv'], true)) {
        logAudit($repo, $user, $ruolo, 'UPLOAD_BLOCCATO', 'upload', 'Estensione non consentita: ' . $sanitizedFilename, 'warning');
        sendJsonResponse(['ok' => false, 'error' => 'Formato non supportato. Estensioni ammesse: PDF, TXT, CSV.'], 400);
    }

    $tmpPath = (string)($file['tmp_name'] ?? '');
    if ($tmpPath === '' || !is_uploaded_file($tmpPath)) {
        sendJsonResponse(['ok' => false, 'error' => 'File temporaneo di upload non valido.'], 400);
    }

    $finfo = finfo_open(FILEINFO_MIME_TYPE);
    $mimeType = $finfo !== false ? (string)finfo_file($finfo, $tmpPath) : '';

    $allowedMimes = [
        'pdf' => ['application/pdf', 'application/x-pdf'],
        'txt' => ['text/plain', 'text/x-log', 'application/octet-stream'],
        'csv' => ['text/csv', 'text/plain', 'application/csv', 'application/vnd.ms-excel', 'application/octet-stream'],
    ];

    if (!in_array($mimeType, $allowedMimes[$ext], true)) {
        logAudit($repo, $user, $ruolo, 'UPLOAD_BLOCCATO', 'upload', sprintf('MIME reale non coerente (%s) per %s.', $mimeType, $sanitizedFilename), 'warning');
        sendJsonResponse(['ok' => false, 'error' => 'MIME type reale non coerente con l\'estensione (' . $mimeType . ').'], 400);
    }

    $rawBytes = file_get_contents($tmpPath);
    if ($rawBytes === false) {
        sendJsonResponse(['ok' => false, 'error' => 'Impossibile leggere il file caricato.'], 500);
    }

    // Verifica magic bytes binari reali
    $forbiddenBinarySignatures = ["\x4D\x5A", "\x7FELF", "PK\x03\x04"];
    if ($ext === 'pdf') {
        if (!str_starts_with($rawBytes, '%PDF-')) {
            logAudit($repo, $user, $ruolo, 'UPLOAD_BLOCCATO', 'upload', 'Magic bytes PDF invalidi su ' . $sanitizedFilename, 'critical');
            sendJsonResponse(['ok' => false, 'error' => 'Il file non possiede magic bytes PDF validi (%PDF-).'], 400);
        }
    } else {
        foreach ($forbiddenBinarySignatures as $sig) {
            if (str_contains(substr($rawBytes, 0, 512), $sig)) {
                logAudit($repo, $user, $ruolo, 'UPLOAD_BLOCCATO', 'upload', 'Contenuto binario eseguibile/archivio rilevato in ' . $sanitizedFilename, 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Contenuto binario bloccato per motivi di sicurezza.'], 400);
            }
        }
    }

    $extractedText = is_string($_POST['extracted_text'] ?? null) ? trim($_POST['extracted_text']) : '';

    if ($ext === 'pdf') {
        if ($extractedText === '' && preg_match_all('/\(([^()]{3,})\)/', $rawBytes, $matches)) {
            $extractedText = trim(preg_replace('/\s+/', ' ', implode(' ', $matches[1])) ?? '');
        }
        if ($extractedText === '') {
            sendJsonResponse(['ok' => false, 'error' => 'Impossibile estrarre testo leggibile dal PDF.'], 422);
        }
    } elseif ($ext === 'csv') {
        $utf8 = mb_convert_encoding($rawBytes, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
        $utf8 = preg_replace('/^\xEF\xBB\xBF/', '', $utf8) ?? $utf8;
        $lines = preg_split("/\r\n|\n|\r/", trim($utf8)) ?: [];
        $parsedLines = [];
        $headers = null;
        foreach ($lines as $idx => $line) {
            if (trim($line) === '') {
                continue;
            }
            $delimiter = str_contains($line, ';') && !str_contains($line, ',') ? ';' : ',';
            $cols = str_getcsv($line, $delimiter);
            if ($idx === 0) {
                $headers = $cols;
                $parsedLines[] = 'Colonne CSV: ' . implode(' | ', array_map('trim', $cols));
                continue;
            }
            $pairs = [];
            foreach ($cols as $cIdx => $val) {
                $label = $headers[$cIdx] ?? ('Col' . ($cIdx + 1));
                $pairs[] = trim((string)$label) . ': ' . trim((string)$val);
            }
            $parsedLines[] = implode(' | ', $pairs);
        }
        $extractedText = trim(implode("\n", $parsedLines));
    } else {
        $utf8 = mb_convert_encoding($rawBytes, 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252');
        $utf8 = preg_replace('/^\xEF\xBB\xBF/', '', $utf8) ?? $utf8;
        $extractedText = trim($utf8);
    }

    if ($extractedText === '') {
        sendJsonResponse(['ok' => false, 'error' => 'Il file caricato è vuoto o privo di testo.'], 400);
    }

    $scanTarget = $ext === 'pdf'
        ? ($extractedText . "\n" . substr($rawBytes, 0, 8192))
        : ($rawBytes . "\n" . $extractedText);
    $payloadScan = Security::scanMaliciousPayload($scanTarget);
    if ($payloadScan['malicious']) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'UPLOAD_PAYLOAD_BLOCCATO',
            'upload',
            sprintf('Payload pericoloso (%s) bloccato su file "%s".', implode(', ', $payloadScan['matches']), $sanitizedFilename),
            'critical'
        );
        sendJsonResponse([
            'ok'      => false,
            'matches' => $payloadScan['matches'],
            'error'   => 'Upload rifiutato dallo scanner contenuti: rilevato pattern potenzialmente malevolo (' . implode(', ', $payloadScan['matches']) . ').',
        ], 422);
    }

    $titoloDraft = is_string($_POST['titolo'] ?? null) ? trim($_POST['titolo']) : '';
    $indirectScan = Security::scanIndirectPromptInjection($titoloDraft . "\n" . $extractedText);
    if ($indirectScan['blocked']) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'INDIRECT_PROMPT_INJECTION_BLOCKED',
            'upload',
            sprintf('Indirect Prompt Injection bloccata (%s) su upload "%s".', implode(', ', $indirectScan['matched_rules']), $sanitizedFilename),
            'critical'
        );
        logUserActivity(
            $repo,
            $user,
            $ruolo,
            'SECURITY',
            'upload',
            'Upload bloccato per Indirect Prompt Injection',
            $sanitizedFilename,
            ['matched_rules' => $indirectScan['matched_rules']]
        );
        sendJsonResponse([
            'ok'                 => false,
            'indirect_injection' => true,
            'matched_rules'      => $indirectScan['matched_rules'],
            'error'              => 'Upload bloccato da LLM Firewall v2: rilevate istruzioni nascoste di Indirect Prompt Injection (' . implode(', ', $indirectScan['matched_rules']) . ').',
        ], 422);
    }

    if (mb_strlen($extractedText) > 60000) {
        $extractedText = mb_substr($extractedText, 0, 60000) . "\n[...contenuto troncato...]";
    }

    $titoloBase = pathinfo($sanitizedFilename, PATHINFO_FILENAME);
    $titolo = is_string($_POST['titolo'] ?? null) && trim($_POST['titolo']) !== ''
        ? trim($_POST['titolo'])
        : ($titoloBase !== '' ? $titoloBase : 'Documento Caricato');
    $titolo = mb_substr($titolo, 0, 150);

    $categoria = is_string($_POST['categoria'] ?? null) && trim($_POST['categoria']) !== ''
        ? mb_substr(trim($_POST['categoria']), 0, 50)
        : 'Upload';

    $progettoId = null;
    if (isset($_POST['progetto_id']) && is_numeric($_POST['progetto_id']) && (int)$_POST['progetto_id'] > 0) {
        if ($repo->getProgettoById((int)$_POST['progetto_id']) !== null) {
            $progettoId = (int)$_POST['progetto_id'];
        }
    }

    $autore = (string)$user['nome'];
    $tipoFile = strtoupper($ext);

    $newId = $repo->createDocumento($titolo, $extractedText, $categoria, $livelloAccesso, $progettoId, $tipoFile, $autore);
    $createdDoc = $repo->getDocumentoById($newId);

    logAudit(
        $repo,
        $user,
        $ruolo,
        'UPLOAD',
        'documenti',
        sprintf('Caricato file %s "%s" (%s, %d bytes, MIME %s).', $tipoFile, $titolo, $livelloAccesso, $size, $mimeType),
        'info'
    );
    logUserActivity($repo, $user, $ruolo, 'UPLOAD', 'documenti', 'Upload documento completato', $titolo, ['tipo_file' => $tipoFile, 'bytes' => $size]);

    sendJsonResponse([
        'ok'                       => true,
        'id'                       => $newId,
        'visible_for_current_role' => in_array($livelloAccesso, $allowedLevels, true),
        'documento'                => $createdDoc,
    ], 201);
} catch (PDOException) {
    sendJsonResponse(['ok' => false, 'error' => 'Errore database durante il salvataggio del file.'], 500);
} catch (Throwable $e) {
    sendJsonResponse(['ok' => false, 'error' => $e->getMessage()], 500);
}
