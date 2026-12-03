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
    enforceGlobalApiRateLimit($repo, 'crud');

    if ($user === null) {
        logAudit($repo, null, 'ospite', 'ACCESSO_NEGATO', 'crud', 'Operazione CRUD tentata senza autenticazione.', 'critical');
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Sessione non autenticata. Effettua il login per continuare.',
        ], 401);
    }

    $allowedLevels = getAllowedAccessLevels($ruolo);
    enforceMaintenanceModeForUser($repo, $user);
    $entityRaw = $_GET['entity'] ?? ($payload['entity'] ?? '');
    $entity = is_string($entityRaw) ? strtolower(trim($entityRaw)) : '';

    if (!in_array($entity, VALID_ENTITIES, true)) {
        sendJsonResponse([
            'ok'    => false,
            'error' => 'Entità non valida. Valori ammessi: sedi, team, progetti, partner, documenti, utenti.',
        ], 400);
    }

    $idRaw = $_GET['id'] ?? ($payload['id'] ?? null);
    $id = ($idRaw !== null && $idRaw !== '' && is_numeric($idRaw)) ? (int)$idRaw : null;

    if ($method === 'GET') {
        if (!canPerformAction($ruolo, 'GET', $entity)) {
            logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', $entity, sprintf('Lettura %s negata al ruolo %s.', $entity, $ruolo), 'critical');
            sendJsonResponse(['ok' => false, 'error' => 'Permessi insufficienti.'], 403);
        }

        if ($entity === 'documenti' && $id !== null && $id > 0) {
            $singleDoc = $repo->getDocumentoById($id);
            if ($singleDoc === null) {
                sendJsonResponse(['ok' => false, 'error' => 'Documento non trovato.'], 404);
            }
            if ((bool)($singleDoc['is_canary'] ?? false) === true && $ruolo !== 'admin') {
                triggerCanaryAlarm($repo, $user, $singleDoc, 'API_DIRECT_GET', 'Tentativo accesso diretto (IDOR) al documento Canary.');
            }
            if (!in_array((string)$singleDoc['livello_accesso'], $allowedLevels, true)) {
                logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'documenti', sprintf('Accesso diretto al documento #%d negato al ruolo %s.', $id, $ruolo), 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Permessi RBAC insufficienti per visualizzare questo documento.'], 403);
            }
            sendJsonResponse(['ok' => true, 'entity' => 'documenti', 'item' => $singleDoc]);
        }

        $items = match ($entity) {
            'sedi'      => $repo->getSedi(),
            'team'      => $repo->getTeam(),
            'progetti'  => $repo->getProgetti(),
            'partner'   => $repo->getPartner(),
            'documenti' => $repo->getDocumenti($allowedLevels),
            'utenti'    => $repo->listUsersFullSafe(),
        };
        sendJsonResponse([
            'ok'     => true,
            'entity' => $entity,
            'items'  => $items,
        ]);
    }

    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        sendJsonResponse(['ok' => false, 'error' => 'Metodo HTTP non consentito.'], 405);
    }

    if (($method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') && ($id === null || $id <= 0)) {
        sendJsonResponse(['ok' => false, 'error' => 'Parametro id obbligatorio per modifica o eliminazione.'], 400);
    }

    $targetLevel = null;
    $existingLevel = null;

    if ($entity === 'documenti') {
        $targetLevel = is_string($payload['livello_accesso'] ?? null)
            ? trim($payload['livello_accesso'])
            : 'dipendente';

        if (($method === 'PUT' || $method === 'PATCH' || $method === 'DELETE') && $id !== null) {
            $existingDoc = $repo->getDocumentoById($id);
            if ($existingDoc === null) {
                sendJsonResponse(['ok' => false, 'error' => 'Documento non trovato.'], 404);
            }
            if ((bool)($existingDoc['is_canary'] ?? false) === true && $ruolo !== 'admin') {
                triggerCanaryAlarm($repo, $user, $existingDoc, 'API_' . $method, sprintf('Tentativo %s non autorizzato su documento Canary #%d.', $method, $id));
            }
            $existingLevel = (string)$existingDoc['livello_accesso'];
        }
    }

    if (!canPerformAction($ruolo, $method, $entity, $targetLevel, $existingLevel)) {
        logAudit(
            $repo,
            $user,
            $ruolo,
            'ACCESSO_NEGATO',
            $entity,
            sprintf('Tentativo %s su %s negato per ruolo %s.', $method, $entity, $ruolo),
            'critical'
        );
        sendJsonResponse([
            'ok'    => false,
            'error' => sprintf('Permessi RBAC insufficienti per eseguire %s su %s con il ruolo %s.', $method, $entity, $ruolo),
        ], 403);
    }

    $nullableInt = static function (mixed $raw): ?int {
        if ($raw === null || $raw === '') {
            return null;
        }
        return is_numeric($raw) && (int)$raw > 0 ? (int)$raw : null;
    };

    $str = static fn (string $key, string $default = ''): string =>
        is_string($payload[$key] ?? null) ? trim($payload[$key]) : $default;

    if ($method === 'DELETE') {
        if ($entity === 'utenti') {
            $targetUser = $repo->findUserById($id);
            if ($targetUser === null) {
                sendJsonResponse(['ok' => false, 'error' => 'Utente non trovato.'], 404);
            }
            if ((string)$targetUser['ruolo'] === 'admin') {
                logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'utenti', 'Tentativo eliminazione account Admin unico bloccato.', 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Non è consentito eliminare l\'unico account Admin.'], 403);
            }
        }

        $deleted = match ($entity) {
            'sedi'      => $repo->deleteSede($id),
            'team'      => $repo->deleteTeam($id),
            'progetti'  => $repo->deleteProgetto($id),
            'partner'   => $repo->deletePartner($id),
            'documenti' => $repo->deleteDocumento($id),
            'utenti'    => $repo->deleteUser($id),
        };

        if (!$deleted) {
            sendJsonResponse(['ok' => false, 'error' => 'Elemento non trovato.'], 404);
        }

        logAudit($repo, $user, $ruolo, 'ELIMINAZIONE', $entity, sprintf('Eliminato record #%d da %s.', $id, $entity), 'warning');
        logUserActivity($repo, $user, $ruolo, 'CRUD_DELETE', $entity, sprintf('Eliminato record #%d', $id), (string)$id);
        sendJsonResponse(['ok' => true, 'deleted_id' => $id]);
    }

    switch ($entity) {
        case 'sedi':
            $nome  = $str('nome');
            $citta = $str('citta');
            $paese = $str('paese');
            if ($nome === '' || $citta === '' || $paese === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Nome, città e paese sono obbligatori per la sede.'], 400);
            }
            if ($method === 'POST') {
                $newId = $repo->createSede($nome, $citta, $paese);
                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'sedi', 'Creata sede: ' . $nome, 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'sedi', 'Creata sede', $nome);
                sendJsonResponse(['ok' => true, 'id' => $newId, 'item' => $repo->getSedeById($newId)], 201);
            }
            if (!$repo->updateSede($id, $nome, $citta, $paese)) {
                sendJsonResponse(['ok' => false, 'error' => 'Sede non trovata.'], 404);
            }
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'sedi', 'Aggiornata sede #' . $id . ': ' . $nome, 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'sedi', 'Modificata sede', $nome);
            sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->getSedeById($id)]);

        case 'team':
            $nome           = $str('nome');
            $divisione      = $str('divisione');
            $descrizione    = $str('descrizione');
            $sedeId         = $nullableInt($payload['sede_id'] ?? null);
            $responsabileId = $nullableInt($payload['responsabile_id'] ?? null);
            if ($nome === '' || $divisione === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Nome e divisione sono obbligatori per il team.'], 400);
            }
            if ($method === 'POST') {
                $newId = $repo->createTeam($nome, $divisione, $sedeId, $responsabileId, $descrizione);
                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'team', 'Creato team: ' . $nome, 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'team', 'Creato team', $nome);
                sendJsonResponse(['ok' => true, 'id' => $newId, 'item' => $repo->getTeamById($newId)], 201);
            }
            if (!$repo->updateTeam($id, $nome, $divisione, $sedeId, $responsabileId, $descrizione)) {
                sendJsonResponse(['ok' => false, 'error' => 'Team non trovato.'], 404);
            }
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'team', 'Aggiornato team #' . $id . ': ' . $nome, 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'team', 'Modificato team', $nome);
            sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->getTeamById($id)]);

        case 'progetti':
            $nome           = $str('nome');
            $divisione      = $str('divisione');
            $stato          = $str('stato', 'attivo');
            $descrizione    = $str('descrizione');
            $responsabileId = $nullableInt($payload['responsabile_id'] ?? null);
            if ($nome === '' || $divisione === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Nome e divisione sono obbligatori per il progetto.'], 400);
            }
            if (!in_array($stato, ['attivo', 'completato', 'in_pausa', 'pianificato'], true)) {
                $stato = 'attivo';
            }
            if ($method === 'POST') {
                $newId = $repo->createProgetto($nome, $divisione, $stato, $descrizione, $responsabileId);
                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'progetti', 'Creato progetto: ' . $nome, 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'progetti', 'Creato progetto', $nome);
                sendJsonResponse(['ok' => true, 'id' => $newId, 'item' => $repo->getProgettoById($newId)], 201);
            }
            if (!$repo->updateProgetto($id, $nome, $divisione, $stato, $descrizione, $responsabileId)) {
                sendJsonResponse(['ok' => false, 'error' => 'Progetto non trovato.'], 404);
            }
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'progetti', 'Aggiornato progetto #' . $id . ': ' . $nome, 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'progetti', 'Modificato progetto', $nome);
            sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->getProgettoById($id)]);

        case 'partner':
            $nome      = $str('nome');
            $settore   = $str('settore');
            $paese     = $str('paese');
            $referente = $str('referente');
            $stato     = $str('stato', 'attivo');
            if ($nome === '' || $settore === '' || $paese === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Nome, settore e paese sono obbligatori per il partner.'], 400);
            }
            if ($method === 'POST') {
                $newId = $repo->createPartner($nome, $settore, $paese, $referente, $stato);
                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'partner', 'Creato partner: ' . $nome, 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'partner', 'Creato partner', $nome);
                sendJsonResponse(['ok' => true, 'id' => $newId, 'item' => $repo->getPartnerById($newId)], 201);
            }
            if (!$repo->updatePartner($id, $nome, $settore, $paese, $referente, $stato)) {
                sendJsonResponse(['ok' => false, 'error' => 'Partner non trovato.'], 404);
            }
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'partner', 'Aggiornato partner #' . $id . ': ' . $nome, 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'partner', 'Modificato partner', $nome);
            sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->getPartnerById($id)]);

        case 'documenti':
            $titolo         = $str('titolo');
            $contenuto      = $str('contenuto');
            $categoria      = $str('categoria', 'Generale');
            $livelloAccesso = $str('livello_accesso', 'dipendente');
            $progettoId     = $nullableInt($payload['progetto_id'] ?? null);
            $tipoFile       = $str('tipo_file', 'TXT');
            $autore         = $str('autore', (string)$user['nome']);
            $isCanary       = ($ruolo === 'admin') && !empty($payload['is_canary']);

            if ($titolo === '' || $contenuto === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Titolo e contenuto del documento sono obbligatori.'], 400);
            }
            if (mb_strlen($titolo) > 150) {
                sendJsonResponse(['ok' => false, 'error' => 'Il titolo non può superare 150 caratteri.'], 400);
            }
            if (!in_array($livelloAccesso, VALID_ROLES, true)) {
                sendJsonResponse(['ok' => false, 'error' => 'Livello di accesso non valido.'], 400);
            }
            if ($isCanary) {
                $livelloAccesso = 'admin';
            }
            if (!in_array(strtoupper($tipoFile), ['PDF', 'CSV', 'TXT'], true)) {
                $tipoFile = 'TXT';
            }

            $payloadScan = Security::scanMaliciousPayload($titolo . "\n" . $contenuto);
            if ($payloadScan['malicious']) {
                logAudit($repo, $user, $ruolo, 'UPLOAD_PAYLOAD_BLOCCATO', 'documenti', sprintf('Payload malevolo (%s) bloccato nel documento "%s".', implode(', ', $payloadScan['matches']), $titolo), 'critical');
                sendJsonResponse([
                    'ok'      => false,
                    'matches' => $payloadScan['matches'],
                    'error'   => 'Salvataggio rifiutato: rilevato payload potenzialmente pericoloso (' . implode(', ', $payloadScan['matches']) . ').',
                ], 422);
            }

            $indirectScan = Security::scanIndirectPromptInjection($titolo . "\n" . $contenuto);
            if ($indirectScan['blocked']) {
                logAudit($repo, $user, $ruolo, 'INDIRECT_PROMPT_INJECTION_BLOCKED', 'documenti', sprintf('Indirect Prompt Injection bloccata (%s) su documento "%s".', implode(', ', $indirectScan['matched_rules']), $titolo), 'critical');
                logUserActivity($repo, $user, $ruolo, 'SECURITY', 'documenti', 'Documento bloccato per Indirect Prompt Injection', $titolo, ['matched_rules' => $indirectScan['matched_rules']]);
                sendJsonResponse([
                    'ok'                 => false,
                    'indirect_injection' => true,
                    'matched_rules'      => $indirectScan['matched_rules'],
                    'error'              => 'Documento bloccato da LLM Firewall v2: rilevate istruzioni di Indirect Prompt Injection (' . implode(', ', $indirectScan['matched_rules']) . ').',
                ], 422);
            }

            if ($method === 'POST') {
                $newId = $repo->createDocumento($titolo, $contenuto, $categoria, $livelloAccesso, $progettoId, $tipoFile, $autore, $isCanary);
                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'documenti', sprintf('Creato documento "%s" (%s%s).', $titolo, $livelloAccesso, $isCanary ? ', CANARY' : ''), 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'documenti', 'Creato documento', $titolo);
                $item = $repo->getDocumentoById($newId);
                sendJsonResponse([
                    'ok'                       => true,
                    'id'                       => $newId,
                    'visible_for_current_role' => in_array($livelloAccesso, $allowedLevels, true),
                    'item'                     => $item,
                    'documento'                => $item,
                ], 201);
            }

            $prevDoc = $repo->getDocumentoById($id);
            if ($prevDoc !== null) {
                $repo->saveDocumentVersion($prevDoc, (string)$user['nome']);
            }
            $canaryToSave = $ruolo === 'admin' && array_key_exists('is_canary', $payload) ? $isCanary : null;
            if (!$repo->updateDocumento($id, $titolo, $contenuto, $categoria, $livelloAccesso, $progettoId, $tipoFile, $autore, $canaryToSave)) {
                sendJsonResponse(['ok' => false, 'error' => 'Documento non trovato.'], 404);
            }
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'documenti', sprintf('Modificato documento #%d "%s" (%s).', $id, $titolo, $livelloAccesso), 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'documenti', 'Modificato documento (salvata versione)', $titolo);
            $item = $repo->getDocumentoById($id);
            sendJsonResponse([
                'ok'                       => true,
                'id'                       => $id,
                'visible_for_current_role' => in_array($livelloAccesso, $allowedLevels, true),
                'item'                     => $item,
                'documento'                => $item,
            ]);

        case 'utenti':
            $action = $str('action');

            if ($action === 'set_status') {
                if ($id === null || $id <= 0) {
                    sendJsonResponse(['ok' => false, 'error' => 'ID utente obbligatorio.'], 400);
                }
                $existingUser = $repo->findUserById($id);
                if ($existingUser === null) {
                    sendJsonResponse(['ok' => false, 'error' => 'Utente non trovato.'], 404);
                }
                $newStato = strtolower($str('stato', 'attivo'));
                if (!in_array($newStato, ['attivo', 'sospeso'], true)) {
                    sendJsonResponse(['ok' => false, 'error' => 'Stato account non valido (valori ammessi: attivo, sospeso).'], 400);
                }
                if ((string)$existingUser['ruolo'] === 'admin' && $newStato === 'sospeso') {
                    logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'utenti', 'Tentativo sospensione account Admin unico bloccato.', 'critical');
                    sendJsonResponse(['ok' => false, 'error' => 'Regola sicurezza: non è consentito sospendere l\'unico account Admin.'], 403);
                }
                $repo->setUserStatus($id, $newStato);
                $auditAct = $newStato === 'sospeso' ? 'SOSPENSIONE_UTENTE' : 'RIATTIVAZIONE_UTENTE';
                $auditSev = $newStato === 'sospeso' ? 'warning' : 'info';
                logAudit($repo, $user, $ruolo, $auditAct, 'utenti', sprintf('Account #%d (%s) impostato su %s.', $id, (string)$existingUser['email'], $newStato), $auditSev);
                sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->findUserById($id)]);
            }

            if ($action === 'reset_password') {
                if ($id === null || $id <= 0) {
                    sendJsonResponse(['ok' => false, 'error' => 'ID utente obbligatorio.'], 400);
                }
                $existingUser = $repo->findUserById($id);
                if ($existingUser === null) {
                    sendJsonResponse(['ok' => false, 'error' => 'Utente non trovato.'], 404);
                }
                $rawPass = is_string($payload['password'] ?? null) ? $payload['password'] : '';
                $pwCheck = Security::validatePasswordStrength($rawPass);
                if (!$pwCheck['valid']) {
                    sendJsonResponse([
                        'ok'    => false,
                        'error' => 'Password troppo debole: deve contenere ' . implode(', ', $pwCheck['errors']) . '.',
                    ], 400);
                }
                $existingFull = $repo->findUserWithSecretById($id);
                if ($existingFull !== null && !empty($existingFull['password_hash'])) {
                    $repo->recordPasswordHistory($id, (string)$existingFull['password_hash']);
                }
                $hash = Security::hashPassword($rawPass);
                $reqChange = !empty($payload['must_change_password']);
                $repo->resetUserPassword($id, $hash, $reqChange);
                logAudit($repo, $user, $ruolo, 'RESET_PASSWORD', 'utenti', sprintf('Password resettata dall\'Admin per utente #%d (%s).', $id, (string)$existingUser['email']), 'warning');
                logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'utenti', 'Reset password utente', (string)$existingUser['email']);
                sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->findUserById($id)]);
            }

            $nome      = $str('nome');
            $email     = strtolower($str('email'));
            $username  = strtolower($str('username'));
            $newRole   = $str('ruolo', 'dipendente');
            $reparto   = $str('reparto');
            $sedeId    = $nullableInt($payload['sede_id'] ?? null);
            $newStato  = strtolower($str('stato', 'attivo'));
            $telefono  = $str('telefono');
            $bio       = $str('bio');
            $mustChg   = !empty($payload['must_change_password']);
            $rawPass   = is_string($payload['password'] ?? null) ? $payload['password'] : '';

            if ($nome === '' || $email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                sendJsonResponse(['ok' => false, 'error' => 'Nome ed email aziendale validi sono obbligatori.'], 400);
            }
            if ($method === 'POST' && $username === '') {
                sendJsonResponse(['ok' => false, 'error' => 'Username obbligatorio (3-60 caratteri: lettere minuscole, numeri, ".", "_" o "-").'], 400);
            }
            if ($username === '') {
                $localPart = explode('@', $email)[0] ?? 'utente';
                $username = preg_replace('/[^a-z0-9._-]/', '.', strtolower($localPart)) ?: 'utente';
                $username = trim($username, '.');
                if (strlen($username) < 3) {
                    $username = str_pad($username, 3, '0');
                }
            }
            if (preg_match('/^[a-z0-9._-]{3,60}$/', $username) !== 1) {
                sendJsonResponse(['ok' => false, 'error' => 'Username non valido (3-60 caratteri: lettere minuscole, numeri, ".", "_" o "-").'], 400);
            }
            if (!in_array($newRole, VALID_ROLES, true)) {
                sendJsonResponse(['ok' => false, 'error' => 'Ruolo non valido.'], 400);
            }
            if (!in_array($newStato, ['attivo', 'sospeso'], true)) {
                $newStato = 'attivo';
            }

            if ($method === 'POST') {
                if ($newRole === 'admin') {
                    logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'utenti', 'Tentativo creazione secondo account Admin bloccato.', 'critical');
                    sendJsonResponse(['ok' => false, 'error' => 'Regola sicurezza: può esistere un solo account Admin nel sistema.'], 403);
                }
                $pwCheck = Security::validatePasswordStrength($rawPass);
                if (!$pwCheck['valid']) {
                    sendJsonResponse([
                        'ok'    => false,
                        'error' => 'Password non conforme alla policy: deve avere ' . implode(', ', $pwCheck['errors']) . '.',
                    ], 400);
                }
                if ($repo->findUserByEmail($email) !== null) {
                    sendJsonResponse(['ok' => false, 'error' => 'Email già registrata.'], 409);
                }
                if ($repo->findUserByUsername($username) !== null) {
                    sendJsonResponse(['ok' => false, 'error' => 'Username già registrato.'], 409);
                }
                $hash = Security::hashPassword($rawPass);
                $newId = $repo->createUser($nome, $email, $hash, $newRole, $reparto, $sedeId, $newStato, $username, $mustChg, $bio, $telefono);

                $sedeNome = 'Non assegnata';
                if ($sedeId !== null) {
                    $sedeRow = $repo->getSedeById($sedeId);
                    if ($sedeRow !== null && !empty($sedeRow['nome'])) {
                        $sedeNome = (string)$sedeRow['nome'];
                    }
                }
                $welcomeTitle = mb_substr(sprintf('Scheda Benvenuto - %s (@%s)', $nome, $username), 0, 150);
                $welcomeContent = sprintf(
                    "Benvenuto/a in VaultMind AI, %s!\n\nProfilo account:\n- Nome completo: %s\n- Username per il login: @%s\n- Email aziendale: %s\n- Ruolo RBAC: %s\n- Reparto: %s\n- Sede assegnata: %s\n\nNota di sicurezza: utilizza le credenziali ricevute dall'amministratore e gestisci password e 2FA TOTP dalla sezione 'Il mio Profilo & Account'.",
                    $nome,
                    $nome,
                    $username,
                    $email,
                    strtoupper($newRole),
                    $reparto !== '' ? $reparto : 'Generale',
                    $sedeNome
                );
                $welcomeDocId = $repo->createDocumento(
                    $welcomeTitle,
                    $welcomeContent,
                    'Schede Utenti',
                    $newRole,
                    null,
                    'TXT',
                    (string)$user['nome'],
                    false
                );
                $welcomeDoc = $repo->getDocumentoById($welcomeDocId);

                logAudit($repo, $user, $ruolo, 'CREAZIONE', 'utenti', sprintf('Creato utente %s (@%s · %s - %s, stato: %s) e scheda documento #%d.', $nome, $username, $email, $newRole, $newStato, $welcomeDocId), 'info');
                logUserActivity($repo, $user, $ruolo, 'CRUD_CREATE', 'utenti', 'Creato account utente con documento personale', $username, ['welcome_document_id' => $welcomeDocId]);
                sendJsonResponse([
                    'ok'               => true,
                    'id'               => $newId,
                    'item'             => $repo->findUserById($newId),
                    'welcome_document' => $welcomeDoc,
                ], 201);
            }

            $existingUser = $repo->findUserById($id);
            if ($existingUser === null) {
                sendJsonResponse(['ok' => false, 'error' => 'Utente non trovato.'], 404);
            }
            if ((string)$existingUser['ruolo'] !== 'admin' && $newRole === 'admin') {
                logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'utenti', 'Tentativo promozione secondo account Admin bloccato.', 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Regola sicurezza: può esistere un solo account Admin.'], 403);
            }
            if ((string)$existingUser['ruolo'] === 'admin' && $newRole !== 'admin') {
                sendJsonResponse(['ok' => false, 'error' => 'Non è consentito declassare l\'unico account Admin.'], 403);
            }
            if ((string)$existingUser['ruolo'] === 'admin' && $newStato === 'sospeso') {
                logAudit($repo, $user, $ruolo, 'ACCESSO_NEGATO', 'utenti', 'Tentativo sospensione account Admin unico bloccato.', 'critical');
                sendJsonResponse(['ok' => false, 'error' => 'Non è consentito sospendere l\'unico account Admin.'], 403);
            }
            $byEmail = $repo->findUserByEmail($email);
            if ($byEmail !== null && (int)$byEmail['id'] !== $id) {
                sendJsonResponse(['ok' => false, 'error' => 'Email già associata ad un altro utente.'], 409);
            }
            $byUsername = $repo->findUserByUsername($username);
            if ($byUsername !== null && (int)$byUsername['id'] !== $id) {
                sendJsonResponse(['ok' => false, 'error' => 'Username già associato ad un altro utente.'], 409);
            }

            $pwdHash = null;
            if ($rawPass !== '') {
                $pwCheck = Security::validatePasswordStrength($rawPass);
                if (!$pwCheck['valid']) {
                    sendJsonResponse([
                        'ok'    => false,
                        'error' => 'Password non conforme alla policy: deve avere ' . implode(', ', $pwCheck['errors']) . '.',
                    ], 400);
                }
                $existingFull = $repo->findUserWithSecretById($id);
                if ($existingFull !== null && !empty($existingFull['password_hash'])) {
                    $repo->recordPasswordHistory($id, (string)$existingFull['password_hash']);
                }
                $pwdHash = Security::hashPassword($rawPass);
            }

            $repo->updateUser($id, $nome, $email, $pwdHash, $newRole, $reparto, $sedeId, $newStato, $username, $mustChg, $bio, $telefono);
            logAudit($repo, $user, $ruolo, 'MODIFICA', 'utenti', sprintf('Aggiornato utente #%d %s (@%s · %s, stato: %s).', $id, $nome, $username, $newRole, $newStato), 'info');
            logUserActivity($repo, $user, $ruolo, 'CRUD_UPDATE', 'utenti', 'Aggiornato utente', $username);
            sendJsonResponse(['ok' => true, 'id' => $id, 'item' => $repo->findUserById($id)]);
    }
} catch (PDOException) {
    sendJsonResponse([
        'ok'    => false,
        'error' => 'Errore database durante l\'operazione CRUD.',
    ], 500);
} catch (Throwable $e) {
    sendJsonResponse([
        'ok'    => false,
        'error' => $e->getMessage(),
    ], 500);
}
