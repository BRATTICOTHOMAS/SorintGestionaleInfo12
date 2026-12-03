<?php
declare(strict_types=1);

/**
 * Layer Repository: incapsula tutte le query PDO con Prepared Statements nativi.
 */
final class Repository
{
    public function __construct(
        private PDO $pdo,
        private string $driver = 'mysql'
    ) {
    }

    private function getLastInsertId(string $table): int
    {
        if ($this->driver === 'pgsql') {
            return (int)$this->pdo->lastInsertId($table . '_id_seq');
        }
        return (int)$this->pdo->lastInsertId();
    }

    /* ========================== UTENTI & AUTH ========================== */

    /**
     * @return array<string, mixed>|null
     */
    public function findUserByEmail(string $email): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.password_hash, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, u.totp_secret, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE LOWER(u.email) = LOWER(:email)
             LIMIT 1'
        );
        $stmt->execute([':email' => trim($email)]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserByUsername(string $username): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.password_hash, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, u.totp_secret, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE LOWER(u.username) = LOWER(:username)
             LIMIT 1'
        );
        $stmt->execute([':username' => trim($username)]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * Cerca utente per username oppure email.
     *
     * @return array<string, mixed>|null
     */
    public function findUserByIdentifier(string $identifier): ?array
    {
        $clean = strtolower(trim($identifier));
        if ($clean === '') {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.password_hash, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, u.totp_secret, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE LOWER(u.email) = :id_email OR LOWER(u.username) = :id_user
             LIMIT 1'
        );
        $stmt->execute([':id_email' => $clean, ':id_user' => $clean]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserWithSecretById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.password_hash, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, u.totp_secret, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE u.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE u.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findUserByRole(string $role): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             WHERE u.ruolo = :ruolo
             ORDER BY u.id ASC
             LIMIT 1'
        );
        $stmt->execute([':ruolo' => $role]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUsersBasic(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nome, username, ruolo, reparto, sede_id, stato
             FROM utenti
             ORDER BY nome ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listUsersFullSafe(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nome, u.username, u.email, u.ruolo, u.reparto,
                    u.sede_id, u.stato, u.must_change_password, u.bio, u.telefono,
                    u.totp_enabled, s.nome AS sede_nome
             FROM utenti u
             LEFT JOIN sedi s ON u.sede_id = s.id
             ORDER BY u.id ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function countAdmins(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM utenti WHERE ruolo = 'admin'");
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    public function createUser(
        string $nome,
        string $email,
        string $passwordHash,
        string $ruolo,
        string $reparto,
        ?int $sedeId,
        string $stato = 'attivo',
        ?string $username = null,
        bool $mustChangePassword = false,
        ?string $bio = null,
        ?string $telefono = null
    ): int {
        $safeStato = $stato === 'sospeso' ? 'sospeso' : 'attivo';
        $cleanUsername = $username !== null && trim($username) !== ''
            ? strtolower(trim($username))
            : null;
        $stmt = $this->pdo->prepare(
            'INSERT INTO utenti (nome, username, email, password_hash, ruolo, reparto, sede_id, stato, must_change_password, bio, telefono, totp_enabled, totp_secret)
             VALUES (:nome, :username, :email, :password_hash, :ruolo, :reparto, :sede_id, :stato, :must_change, :bio, :telefono, 0, NULL)'
        );
        $stmt->execute([
            ':nome'          => $nome,
            ':username'      => $cleanUsername,
            ':email'         => strtolower(trim($email)),
            ':password_hash' => $passwordHash,
            ':ruolo'         => $ruolo,
            ':reparto'       => $reparto !== '' ? $reparto : null,
            ':sede_id'       => $sedeId,
            ':stato'         => $safeStato,
            ':must_change'   => $mustChangePassword ? 1 : 0,
            ':bio'           => ($bio !== null && trim($bio) !== '') ? mb_substr(trim($bio), 0, 255) : null,
            ':telefono'      => ($telefono !== null && trim($telefono) !== '') ? mb_substr(trim($telefono), 0, 40) : null,
        ]);
        return $this->getLastInsertId('utenti');
    }

    public function updateUser(
        int $id,
        string $nome,
        string $email,
        ?string $passwordHash,
        string $ruolo,
        string $reparto,
        ?int $sedeId,
        ?string $stato = null,
        ?string $username = null,
        ?bool $mustChangePassword = null,
        ?string $bio = null,
        ?string $telefono = null
    ): bool {
        $existing = $this->findUserById($id);
        if ($existing === null) {
            return false;
        }
        $finalStato = $stato !== null
            ? ($stato === 'sospeso' ? 'sospeso' : 'attivo')
            : (string)($existing['stato'] ?? 'attivo');
        $finalUsername = $username !== null
            ? (trim($username) !== '' ? strtolower(trim($username)) : null)
            : ($existing['username'] ?? null);
        $finalMustChange = $mustChangePassword !== null
            ? ($mustChangePassword ? 1 : 0)
            : (int)($existing['must_change_password'] ?? 0);
        $finalBio = $bio !== null
            ? (trim($bio) !== '' ? mb_substr(trim($bio), 0, 255) : null)
            : ($existing['bio'] ?? null);
        $finalTelefono = $telefono !== null
            ? (trim($telefono) !== '' ? mb_substr(trim($telefono), 0, 40) : null)
            : ($existing['telefono'] ?? null);

        if ($passwordHash !== null && $passwordHash !== '') {
            $stmt = $this->pdo->prepare(
                'UPDATE utenti
                 SET nome = :nome, username = :username, email = :email, password_hash = :password_hash,
                     ruolo = :ruolo, reparto = :reparto, sede_id = :sede_id, stato = :stato,
                     must_change_password = :must_change, bio = :bio, telefono = :telefono
                 WHERE id = :id'
            );
            $stmt->execute([
                ':id'            => $id,
                ':nome'          => $nome,
                ':username'      => $finalUsername,
                ':email'         => strtolower(trim($email)),
                ':password_hash' => $passwordHash,
                ':ruolo'         => $ruolo,
                ':reparto'       => $reparto !== '' ? $reparto : null,
                ':sede_id'       => $sedeId,
                ':stato'         => $finalStato,
                ':must_change'   => $finalMustChange,
                ':bio'           => $finalBio,
                ':telefono'      => $finalTelefono,
            ]);
        } else {
            $stmt = $this->pdo->prepare(
                'UPDATE utenti
                 SET nome = :nome, username = :username, email = :email, ruolo = :ruolo,
                     reparto = :reparto, sede_id = :sede_id, stato = :stato,
                     must_change_password = :must_change, bio = :bio, telefono = :telefono
                 WHERE id = :id'
            );
            $stmt->execute([
                ':id'          => $id,
                ':nome'        => $nome,
                ':username'    => $finalUsername,
                ':email'       => strtolower(trim($email)),
                ':ruolo'       => $ruolo,
                ':reparto'     => $reparto !== '' ? $reparto : null,
                ':sede_id'     => $sedeId,
                ':stato'       => $finalStato,
                ':must_change' => $finalMustChange,
                ':bio'         => $finalBio,
                ':telefono'    => $finalTelefono,
            ]);
        }
        return $this->findUserById($id) !== null;
    }

    public function updateOwnProfile(
        int $id,
        string $nome,
        string $username,
        string $email,
        string $reparto,
        ?string $telefono,
        ?string $bio
    ): bool {
        $stmt = $this->pdo->prepare(
            'UPDATE utenti
             SET nome = :nome, username = :username, email = :email, reparto = :reparto, telefono = :telefono, bio = :bio
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'       => $id,
            ':nome'     => $nome,
            ':username' => strtolower(trim($username)),
            ':email'    => strtolower(trim($email)),
            ':reparto'  => $reparto !== '' ? $reparto : null,
            ':telefono' => ($telefono !== null && trim($telefono) !== '') ? mb_substr(trim($telefono), 0, 40) : null,
            ':bio'      => ($bio !== null && trim($bio) !== '') ? mb_substr(trim($bio), 0, 255) : null,
        ]);
        return $this->findUserById($id) !== null;
    }

    public function changeUserPassword(int $id, string $passwordHash, bool $clearMustChange = true): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE utenti SET password_hash = :hash, must_change_password = :must WHERE id = :id'
        );
        $stmt->execute([
            ':hash' => $passwordHash,
            ':must' => $clearMustChange ? 0 : 1,
            ':id'   => $id,
        ]);
        return $this->findUserById($id) !== null;
    }

    public function setUserTotp(int $id, bool $enabled, ?string $secret): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE utenti SET totp_enabled = :en, totp_secret = :sec WHERE id = :id'
        );
        $stmt->execute([
            ':en'  => $enabled ? 1 : 0,
            ':sec' => $enabled ? $secret : null,
            ':id'  => $id,
        ]);
        return $this->findUserById($id) !== null;
    }

    public function setUserStatus(int $id, string $stato): bool
    {
        $safeStato = $stato === 'sospeso' ? 'sospeso' : 'attivo';
        $stmt = $this->pdo->prepare('UPDATE utenti SET stato = :stato WHERE id = :id');
        $stmt->execute([':stato' => $safeStato, ':id' => $id]);
        return $this->findUserById($id) !== null;
    }

    public function resetUserPassword(int $id, string $passwordHash, bool $requireChangeNext = false): bool
    {
        $stmt = $this->pdo->prepare('UPDATE utenti SET password_hash = :hash, must_change_password = :must WHERE id = :id');
        $stmt->execute([':hash' => $passwordHash, ':must' => $requireChangeNext ? 1 : 0, ':id' => $id]);
        return $this->findUserById($id) !== null;
    }

    public function rehashUserPasswordSilently(int $id, string $newHash): void
    {
        $stmt = $this->pdo->prepare('UPDATE utenti SET password_hash = :hash WHERE id = :id');
        $stmt->execute([':hash' => $newHash, ':id' => $id]);
    }

    public function recordPasswordHistory(int $userId, string $passwordHash): void
    {
        if ($userId <= 0 || $passwordHash === '') {
            return;
        }
        $ins = $this->pdo->prepare('INSERT INTO password_history (utente_id, password_hash) VALUES (:uid, :hash)');
        $ins->execute([':uid' => $userId, ':hash' => $passwordHash]);

        // Mantiene al massimo le ultime 10 voci storiche per utente
        $keep = $this->pdo->prepare('SELECT id FROM password_history WHERE utente_id = :uid ORDER BY id DESC LIMIT 10');
        $keep->execute([':uid' => $userId]);
        $keepIds = array_map('intval', $keep->fetchAll(PDO::FETCH_COLUMN));
        if ($keepIds !== []) {
            $minKeepId = min($keepIds);
            $del = $this->pdo->prepare('DELETE FROM password_history WHERE utente_id = :uid AND id < :min_id');
            $del->execute([':uid' => $userId, ':min_id' => $minKeepId]);
        }
    }

    public function isPasswordInRecentHistory(int $userId, string $plainPassword, ?string $currentHash = null, int $limit = 3): bool
    {
        if ($currentHash !== null && $currentHash !== '' && password_verify($plainPassword, $currentHash)) {
            return true;
        }
        $safeLimit = max(1, min(10, $limit));
        $stmt = $this->pdo->prepare("SELECT password_hash FROM password_history WHERE utente_id = :uid ORDER BY id DESC LIMIT $safeLimit");
        $stmt->execute([':uid' => $userId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $histHash) {
            if (is_string($histHash) && $histHash !== '' && password_verify($plainPassword, $histHash)) {
                return true;
            }
        }
        return false;
    }

    public function deleteUser(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM utenti WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== SEDI ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getSedi(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.nome, s.citta, s.paese,
                    COUNT(DISTINCT u.id) AS utenti_count,
                    COUNT(DISTINCT t.id) AS team_count
             FROM sedi s
             LEFT JOIN utenti u ON u.sede_id = s.id
             LEFT JOIN team t ON t.sede_id = s.id
             GROUP BY s.id, s.nome, s.citta, s.paese
             ORDER BY s.id ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSedeById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, nome, citta, paese FROM sedi WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public function createSede(string $nome, string $citta, string $paese): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sedi (nome, citta, paese) VALUES (:nome, :citta, :paese)'
        );
        $stmt->execute([':nome' => $nome, ':citta' => $citta, ':paese' => $paese]);
        return $this->getLastInsertId('sedi');
    }

    public function updateSede(int $id, string $nome, string $citta, string $paese): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sedi SET nome = :nome, citta = :citta, paese = :paese WHERE id = :id'
        );
        $stmt->execute([':id' => $id, ':nome' => $nome, ':citta' => $citta, ':paese' => $paese]);
        return $stmt->rowCount() > 0 || $this->getSedeById($id) !== null;
    }

    public function deleteSede(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM sedi WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== TEAM ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getTeam(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.nome, t.divisione, t.sede_id, t.responsabile_id, t.descrizione,
                    s.nome AS sede_nome, u.nome AS responsabile_nome
             FROM team t
             LEFT JOIN sedi s ON t.sede_id = s.id
             LEFT JOIN utenti u ON t.responsabile_id = u.id
             ORDER BY t.id ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTeamById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.nome, t.divisione, t.sede_id, t.responsabile_id, t.descrizione,
                    s.nome AS sede_nome, u.nome AS responsabile_nome
             FROM team t
             LEFT JOIN sedi s ON t.sede_id = s.id
             LEFT JOIN utenti u ON t.responsabile_id = u.id
             WHERE t.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public function createTeam(string $nome, string $divisione, ?int $sedeId, ?int $responsabileId, string $descrizione): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO team (nome, divisione, sede_id, responsabile_id, descrizione)
             VALUES (:nome, :divisione, :sede_id, :responsabile_id, :descrizione)'
        );
        $stmt->execute([
            ':nome'            => $nome,
            ':divisione'       => $divisione,
            ':sede_id'         => $sedeId,
            ':responsabile_id' => $responsabileId,
            ':descrizione'     => $descrizione,
        ]);
        return $this->getLastInsertId('team');
    }

    public function updateTeam(int $id, string $nome, string $divisione, ?int $sedeId, ?int $responsabileId, string $descrizione): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE team
             SET nome = :nome, divisione = :divisione, sede_id = :sede_id,
                 responsabile_id = :responsabile_id, descrizione = :descrizione
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'              => $id,
            ':nome'            => $nome,
            ':divisione'       => $divisione,
            ':sede_id'         => $sedeId,
            ':responsabile_id' => $responsabileId,
            ':descrizione'     => $descrizione,
        ]);
        return $stmt->rowCount() > 0 || $this->getTeamById($id) !== null;
    }

    public function deleteTeam(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM team WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== PROGETTI ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getProgetti(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.nome, p.divisione, p.stato, p.descrizione, p.responsabile_id,
                    u.nome AS responsabile_nome, u.reparto AS responsabile_reparto
             FROM progetti p
             LEFT JOIN utenti u ON p.responsabile_id = u.id
             ORDER BY p.id ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getProgettoById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id, p.nome, p.divisione, p.stato, p.descrizione, p.responsabile_id,
                    u.nome AS responsabile_nome, u.reparto AS responsabile_reparto
             FROM progetti p
             LEFT JOIN utenti u ON p.responsabile_id = u.id
             WHERE p.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public function createProgetto(string $nome, string $divisione, string $stato, string $descrizione, ?int $responsabileId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO progetti (nome, divisione, stato, descrizione, responsabile_id)
             VALUES (:nome, :divisione, :stato, :descrizione, :responsabile_id)'
        );
        $stmt->execute([
            ':nome'            => $nome,
            ':divisione'       => $divisione,
            ':stato'           => $stato,
            ':descrizione'     => $descrizione,
            ':responsabile_id' => $responsabileId,
        ]);
        return $this->getLastInsertId('progetti');
    }

    public function updateProgetto(int $id, string $nome, string $divisione, string $stato, string $descrizione, ?int $responsabileId): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE progetti
             SET nome = :nome, divisione = :divisione, stato = :stato,
                 descrizione = :descrizione, responsabile_id = :responsabile_id
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'              => $id,
            ':nome'            => $nome,
            ':divisione'       => $divisione,
            ':stato'           => $stato,
            ':descrizione'     => $descrizione,
            ':responsabile_id' => $responsabileId,
        ]);
        return $stmt->rowCount() > 0 || $this->getProgettoById($id) !== null;
    }

    public function deleteProgetto(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM progetti WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== PARTNER ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getPartner(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nome, settore, paese, referente, stato
             FROM partner
             ORDER BY id ASC'
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getPartnerById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, nome, settore, paese, referente, stato
             FROM partner
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $row : null;
    }

    public function createPartner(string $nome, string $settore, string $paese, string $referente, string $stato): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO partner (nome, settore, paese, referente, stato)
             VALUES (:nome, :settore, :paese, :referente, :stato)'
        );
        $stmt->execute([
            ':nome'      => $nome,
            ':settore'   => $settore,
            ':paese'     => $paese,
            ':referente' => $referente,
            ':stato'     => $stato,
        ]);
        return $this->getLastInsertId('partner');
    }

    public function updatePartner(int $id, string $nome, string $settore, string $paese, string $referente, string $stato): bool
    {
        $stmt = $this->pdo->prepare(
            'UPDATE partner
             SET nome = :nome, settore = :settore, paese = :paese, referente = :referente, stato = :stato
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'        => $id,
            ':nome'      => $nome,
            ':settore'   => $settore,
            ':paese'     => $paese,
            ':referente' => $referente,
            ':stato'     => $stato,
        ]);
        return $stmt->rowCount() > 0 || $this->getPartnerById($id) !== null;
    }

    public function deletePartner(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM partner WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== DOCUMENTI ========================== */

    private function encryptDocContentForStorage(string $content, string $livelloAccesso): string
    {
        if ($livelloAccesso === 'admin') {
            return Security::encryptAtRest($content);
        }
        return $content;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrateDocRow(array $row): array
    {
        $rawContent = (string)($row['contenuto'] ?? '');
        $wasEncrypted = Security::isEncryptedAtRest($rawContent);
        if ($wasEncrypted) {
            try {
                $row['contenuto'] = Security::decryptAtRest($rawContent);
            } catch (Throwable) {
                $row['contenuto'] = '[CONTENUTO CIFRATO NON DECIFRABILE]';
            }
        }
        $row['is_encrypted_at_rest'] = $wasEncrypted;
        $row['is_canary'] = ((int)($row['is_canary'] ?? 0)) === 1;
        return $row;
    }

    /**
     * @param string[] $allowedLevels
     * @return array<int, array<string, mixed>>
     */
    public function getDocumenti(array $allowedLevels): array
    {
        $placeholders = implode(',', array_fill(0, count($allowedLevels), '?'));
        $canaryClause = in_array('admin', $allowedLevels, true) ? '' : ' AND d.is_canary = 0';
        $stmt = $this->pdo->prepare(
            "SELECT d.id, d.titolo, d.contenuto, d.categoria, d.livello_accesso,
                    d.progetto_id, d.tipo_file, d.autore, d.is_canary, d.aggiornato_il, p.nome AS progetto_nome
             FROM documenti d
             LEFT JOIN progetti p ON d.progetto_id = p.id
             WHERE d.livello_accesso IN ($placeholders)$canaryClause
             ORDER BY d.aggiornato_il DESC, d.id DESC"
        );
        $stmt->execute($allowedLevels);
        return array_map(fn (array $r): array => $this->hydrateDocRow($r), $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDocumentoById(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.id, d.titolo, d.contenuto, d.categoria, d.livello_accesso,
                    d.progetto_id, d.tipo_file, d.autore, d.is_canary, d.aggiornato_il, p.nome AS progetto_nome
             FROM documenti d
             LEFT JOIN progetti p ON d.progetto_id = p.id
             WHERE d.id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row !== false ? $this->hydrateDocRow($row) : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getCanaryDocuments(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.id, d.titolo, d.contenuto, d.categoria, d.livello_accesso,
                    d.progetto_id, d.tipo_file, d.autore, d.is_canary, d.aggiornato_il
             FROM documenti d
             WHERE d.is_canary = 1'
        );
        $stmt->execute();
        return array_map(fn (array $r): array => $this->hydrateDocRow($r), $stmt->fetchAll());
    }

    public function createDocumento(
        string $titolo,
        string $contenuto,
        string $categoria,
        string $livelloAccesso,
        ?int $progettoId,
        string $tipoFile = 'TXT',
        string $autore = 'Team CODIX',
        bool $isCanary = false
    ): int {
        $effectiveLevel = $isCanary ? 'admin' : $livelloAccesso;
        $storedContent = $this->encryptDocContentForStorage($contenuto, $effectiveLevel);

        $stmt = $this->pdo->prepare(
            'INSERT INTO documenti (titolo, contenuto, categoria, livello_accesso, progetto_id, tipo_file, autore, is_canary)
             VALUES (:titolo, :contenuto, :categoria, :livello_accesso, :progetto_id, :tipo_file, :autore, :is_canary)'
        );
        $stmt->execute([
            ':titolo'          => $titolo,
            ':contenuto'       => $storedContent,
            ':categoria'       => $categoria,
            ':livello_accesso' => $effectiveLevel,
            ':progetto_id'     => $progettoId,
            ':tipo_file'       => strtoupper($tipoFile),
            ':autore'          => $autore,
            ':is_canary'       => $isCanary ? 1 : 0,
        ]);
        return $this->getLastInsertId('documenti');
    }

    public function updateDocumento(
        int $id,
        string $titolo,
        string $contenuto,
        string $categoria,
        string $livelloAccesso,
        ?int $progettoId,
        ?string $tipoFile = null,
        ?string $autore = null,
        ?bool $isCanary = null
    ): bool {
        $existing = $this->getDocumentoById($id);
        if ($existing === null) {
            return false;
        }

        $effectiveCanary = $isCanary !== null ? $isCanary : (bool)($existing['is_canary'] ?? false);
        $effectiveLevel = $effectiveCanary ? 'admin' : $livelloAccesso;
        $storedContent = $this->encryptDocContentForStorage($contenuto, $effectiveLevel);

        $stmt = $this->pdo->prepare(
            'UPDATE documenti
             SET titolo = :titolo, contenuto = :contenuto, categoria = :categoria,
                 livello_accesso = :livello_accesso, progetto_id = :progetto_id,
                 tipo_file = :tipo_file, autore = :autore, is_canary = :is_canary
             WHERE id = :id'
        );
        $stmt->execute([
            ':id'              => $id,
            ':titolo'          => $titolo,
            ':contenuto'       => $storedContent,
            ':categoria'       => $categoria,
            ':livello_accesso' => $effectiveLevel,
            ':progetto_id'     => $progettoId,
            ':tipo_file'       => strtoupper($tipoFile ?? (string)$existing['tipo_file']),
            ':autore'          => $autore ?? (string)$existing['autore'],
            ':is_canary'       => $effectiveCanary ? 1 : 0,
        ]);
        return true;
    }

    public function encryptPlaintextAdminDocuments(): int
    {
        $stmt = $this->pdo->prepare("SELECT id, contenuto FROM documenti WHERE livello_accesso = 'admin'");
        $stmt->execute();
        $updated = 0;
        $upd = $this->pdo->prepare('UPDATE documenti SET contenuto = :cont WHERE id = :id');
        foreach ($stmt->fetchAll() as $row) {
            $raw = (string)($row['contenuto'] ?? '');
            if ($raw !== '' && !Security::isEncryptedAtRest($raw)) {
                $enc = Security::encryptAtRest($raw);
                $upd->execute([':cont' => $enc, ':id' => (int)$row['id']]);
                $updated++;
            }
        }
        return $updated;
    }

    public function deleteDocumento(int $id): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM documenti WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /* ========================== AI LOGS & RATE LIMIT ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAiLogs(int $limit = 10, ?int $onlyUserId = null): array
    {
        $safeLimit = max(1, min(100, $limit));
        if ($onlyUserId !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT l.id, l.utente_id, l.domanda, l.risposta, l.fonti_usate, l.creato_il,
                        u.nome AS utente_nome, u.ruolo AS utente_ruolo
                 FROM ai_logs l
                 LEFT JOIN utenti u ON l.utente_id = u.id
                 WHERE l.utente_id = :uid
                 ORDER BY l.creato_il DESC, l.id DESC
                 LIMIT $safeLimit"
            );
            $stmt->execute([':uid' => $onlyUserId]);
            return $stmt->fetchAll();
        }
        $stmt = $this->pdo->prepare(
            "SELECT l.id, l.utente_id, l.domanda, l.risposta, l.fonti_usate, l.creato_il,
                    u.nome AS utente_nome, u.ruolo AS utente_ruolo
             FROM ai_logs l
             LEFT JOIN utenti u ON l.utente_id = u.id
             ORDER BY l.creato_il DESC, l.id DESC
             LIMIT $safeLimit"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function getTotalAiLogsCount(?int $onlyUserId = null): int
    {
        if ($onlyUserId !== null) {
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ai_logs WHERE utente_id = :uid');
            $stmt->execute([':uid' => $onlyUserId]);
            return (int)$stmt->fetchColumn();
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ai_logs');
        $stmt->execute();
        return (int)$stmt->fetchColumn();
    }

    /**
     * Calcola la quota oraria di chiamate AI dell'utente da ai_logs.
     *
     * @return array<string, int>
     */
    public function getRateLimitStatus(?int $utenteId, int $limitPerHour): array
    {
        $since = (new DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s');

        if ($utenteId !== null) {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) AS cnt, MIN(creato_il) AS oldest
                 FROM ai_logs
                 WHERE utente_id = :uid AND creato_il >= :since'
            );
            $stmt->execute([':uid' => $utenteId, ':since' => $since]);
        } else {
            $stmt = $this->pdo->prepare(
                'SELECT COUNT(*) AS cnt, MIN(creato_il) AS oldest
                 FROM ai_logs
                 WHERE utente_id IS NULL AND creato_il >= :since'
            );
            $stmt->execute([':since' => $since]);
        }

        $row = $stmt->fetch() ?: ['cnt' => 0, 'oldest' => null];
        $used = (int)($row['cnt'] ?? 0);
        $remaining = max(0, $limitPerHour - $used);

        $resetMinuti = 60;
        if (!empty($row['oldest'])) {
            $oldestTs = strtotime((string)$row['oldest']);
            if ($oldestTs !== false) {
                $secondsLeft = max(60, ($oldestTs + 3600) - time());
                $resetMinuti = (int)ceil($secondsLeft / 60);
            }
        }

        return [
            'usate_ora'       => $used,
            'quota_massima'   => $limitPerHour,
            'quota_rimanente' => $remaining,
            'reset_minuti'    => $resetMinuti,
        ];
    }

    public function insertAiLog(?int $utenteId, string $domanda, string $risposta, string $fontiUsate): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ai_logs (utente_id, domanda, risposta, fonti_usate)
             VALUES (:utente_id, :domanda, :risposta, :fonti_usate)'
        );
        $stmt->execute([
            ':utente_id'   => $utenteId,
            ':domanda'     => $domanda,
            ':risposta'    => $risposta,
            ':fonti_usate' => $fontiUsate,
        ]);
        return $this->getLastInsertId('ai_logs');
    }

    /* ========================== AUDIT LOGS (SHA-256 HASH CHAIN) ========================== */

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAuditLogs(int $limit = 50, ?int $onlyUserId = null): array
    {
        $safeLimit = max(1, min(200, $limit));
        if ($onlyUserId !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT id, utente_id, utente_nome, ruolo, azione, entita, dettagli,
                        severity, ip_address, prev_hash, entry_hash, creato_il
                 FROM audit_logs
                 WHERE utente_id = :uid
                 ORDER BY id DESC
                 LIMIT $safeLimit"
            );
            $stmt->execute([':uid' => $onlyUserId]);
            return $stmt->fetchAll();
        }
        $stmt = $this->pdo->prepare(
            "SELECT id, utente_id, utente_nome, ruolo, azione, entita, dettagli,
                    severity, ip_address, prev_hash, entry_hash, creato_il
             FROM audit_logs
             ORDER BY id DESC
             LIMIT $safeLimit"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /* ========================== ACCESS LOGS (LOGIN AUDIT) ========================== */

    public function insertAccessLog(
        ?int $utenteId,
        string $emailTentata,
        ?string $utenteNome,
        ?string $ruolo,
        string $esito,
        string $ipAddress,
        string $userAgent,
        string $dettagli
    ): int {
        $safeEsito = in_array($esito, ['successo', 'password_errata', 'bloccato', 'logout'], true)
            ? $esito
            : 'password_errata';

        $stmt = $this->pdo->prepare(
            'INSERT INTO access_logs (utente_id, email_tentata, utente_nome, ruolo, esito, ip_address, user_agent, dettagli)
             VALUES (:utente_id, :email_tentata, :utente_nome, :ruolo, :esito, :ip_address, :user_agent, :dettagli)'
        );
        $stmt->execute([
            ':utente_id'     => $utenteId,
            ':email_tentata' => strtolower(trim($emailTentata)),
            ':utente_nome'   => $utenteNome,
            ':ruolo'         => $ruolo,
            ':esito'         => $safeEsito,
            ':ip_address'    => $ipAddress,
            ':user_agent'    => mb_substr($userAgent, 0, 255),
            ':dettagli'      => $dettagli,
        ]);
        return $this->getLastInsertId('access_logs');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAccessLogs(int $limit = 100): array
    {
        $safeLimit = max(1, min(300, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, utente_id, email_tentata, utente_nome, ruolo, esito, ip_address, user_agent, dettagli, creato_il
             FROM access_logs
             ORDER BY creato_il DESC, id DESC
             LIMIT $safeLimit"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getAccessLogsForUser(int $utenteId, string $email, int $limit = 100): array
    {
        $safeLimit = max(1, min(300, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT id, utente_id, email_tentata, utente_nome, ruolo, esito, ip_address, user_agent, dettagli, creato_il
             FROM access_logs
             WHERE utente_id = :uid OR LOWER(email_tentata) = LOWER(:email)
             ORDER BY creato_il DESC, id DESC
             LIMIT $safeLimit"
        );
        $stmt->execute([':uid' => $utenteId, ':email' => $email]);
        return $stmt->fetchAll();
    }

    public function insertAuditLog(
        ?int $utenteId,
        string $utenteNome,
        string $ruolo,
        string $azione,
        string $entita,
        string $dettagli,
        string $severity = 'info',
        string $ipAddress = '127.0.0.1'
    ): int {
        $safeSeverity = in_array($severity, ['info', 'warning', 'critical'], true) ? $severity : 'info';
        $timestamp = (new DateTimeImmutable())->format('Y-m-d H:i:s');

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }

        try {
            $prevStmt = $this->pdo->prepare('SELECT entry_hash FROM audit_logs ORDER BY id DESC LIMIT 1');
            $prevStmt->execute();
            $lastRow = $prevStmt->fetch();
            $prevHash = ($lastRow !== false && !empty($lastRow['entry_hash']))
                ? (string)$lastRow['entry_hash']
                : 'GENESIS';

            $entryHash = Security::computeAuditEntryHash(
                $prevHash,
                $utenteNome,
                $ruolo,
                $azione,
                $entita,
                $dettagli,
                $timestamp
            );

            $stmt = $this->pdo->prepare(
                'INSERT INTO audit_logs (utente_id, utente_nome, ruolo, azione, entita, dettagli, severity, ip_address, prev_hash, entry_hash, creato_il)
                 VALUES (:utente_id, :utente_nome, :ruolo, :azione, :entita, :dettagli, :severity, :ip_address, :prev_hash, :entry_hash, :creato_il)'
            );
            $stmt->execute([
                ':utente_id'   => $utenteId,
                ':utente_nome' => $utenteNome,
                ':ruolo'       => $ruolo,
                ':azione'      => $azione,
                ':entita'      => $entita,
                ':dettagli'    => $dettagli,
                ':severity'    => $safeSeverity,
                ':ip_address'  => $ipAddress,
                ':prev_hash'   => $prevHash,
                ':entry_hash'  => $entryHash,
                ':creato_il'   => $timestamp,
            ]);

            $newId = $this->getLastInsertId('audit_logs');
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return $newId;
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Verifica riga per riga l'integrità della catena SHA-256 in audit_logs.
     *
     * @return array{intact: bool, checked_rows: int, tampered_id: ?int}
     */
    public function verifyAuditHashChain(): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, utente_nome, ruolo, azione, entita, dettagli, prev_hash, entry_hash, creato_il
             FROM audit_logs
             ORDER BY id ASC'
        );
        $stmt->execute();
        $rows = $stmt->fetchAll();

        $expectedPrev = 'GENESIS';
        $checked = 0;

        foreach ($rows as $row) {
            $checked++;
            $id = (int)$row['id'];
            $actualPrev = (string)($row['prev_hash'] ?? '');
            $actualHash = (string)($row['entry_hash'] ?? '');

            if ($actualPrev === '' || $actualHash === '' || !hash_equals($expectedPrev, $actualPrev)) {
                return [
                    'intact'       => false,
                    'checked_rows' => $checked,
                    'tampered_id'  => $id,
                ];
            }

            $expectedHash = Security::computeAuditEntryHash(
                $actualPrev,
                (string)($row['utente_nome'] ?? ''),
                (string)($row['ruolo'] ?? ''),
                (string)($row['azione'] ?? ''),
                (string)($row['entita'] ?? ''),
                (string)($row['dettagli'] ?? ''),
                (string)($row['creato_il'] ?? '')
            );

            if (!hash_equals($expectedHash, $actualHash)) {
                return [
                    'intact'       => false,
                    'checked_rows' => $checked,
                    'tampered_id'  => $id,
                ];
            }

            $expectedPrev = $actualHash;
        }

        return [
            'intact'       => true,
            'checked_rows' => $checked,
            'tampered_id'  => null,
        ];
    }

    /* ========================== ANTI BRUTE-FORCE LOGIN ========================== */

    /**
     * @return array{blocked: bool, attempts: int, retry_minutes: int}
     */
    public function isLoginBlocked(string $email, string $ip, int $maxAttempts, int $lockoutMinutes): array
    {
        $since = (new DateTimeImmutable(sprintf('-%d minutes', max(1, $lockoutMinutes))))->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS cnt, MAX(attempted_at) AS latest
             FROM login_attempts
             WHERE (LOWER(email) = LOWER(:email) OR ip_address = :ip)
               AND attempted_at >= :since'
        );
        $stmt->execute([
            ':email' => $email,
            ':ip'    => $ip,
            ':since' => $since,
        ]);
        $row = $stmt->fetch() ?: ['cnt' => 0, 'latest' => null];
        $attempts = (int)($row['cnt'] ?? 0);

        $retryMin = $lockoutMinutes;
        if (!empty($row['latest'])) {
            $latestTs = strtotime((string)$row['latest']);
            if ($latestTs !== false) {
                $secsLeft = max(60, ($latestTs + $lockoutMinutes * 60) - time());
                $retryMin = (int)ceil($secsLeft / 60);
            }
        }

        return [
            'blocked'       => $attempts >= $maxAttempts,
            'attempts'      => $attempts,
            'retry_minutes' => $retryMin,
        ];
    }

    public function recordFailedLoginAttempt(string $email, string $ip): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_attempts (email, ip_address) VALUES (:email, :ip)'
        );
        $stmt->execute([':email' => strtolower(trim($email)), ':ip' => $ip]);
    }

    public function clearLoginAttempts(string $email, string $ip): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE LOWER(email) = LOWER(:email) OR ip_address = :ip'
        );
        $stmt->execute([':email' => strtolower(trim($email)), ':ip' => $ip]);
    }

    /* ========================== ACTIVE SESSIONS ========================== */

    public function upsertActiveSession(
        string $sessionId,
        int $utenteId,
        string $email,
        string $ruolo,
        string $ipAddress,
        string $userAgent
    ): void {
        if ($sessionId === '') {
            return;
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $ua = mb_substr($userAgent, 0, 255);

        $check = $this->pdo->prepare('SELECT session_id FROM active_sessions WHERE session_id = :sid LIMIT 1');
        $check->execute([':sid' => $sessionId]);
        if ($check->fetch() !== false) {
            $upd = $this->pdo->prepare(
                'UPDATE active_sessions
                 SET utente_id = :uid, email = :email, ruolo = :ruolo, ip_address = :ip,
                     user_agent = :ua, ultima_attivita = :now, revocata = 0
                 WHERE session_id = :sid'
            );
            $upd->execute([
                ':sid'   => $sessionId,
                ':uid'   => $utenteId,
                ':email' => strtolower(trim($email)),
                ':ruolo' => $ruolo,
                ':ip'    => $ipAddress,
                ':ua'    => $ua,
                ':now'   => $now,
            ]);
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO active_sessions (session_id, utente_id, email, ruolo, ip_address, user_agent, creato_il, ultima_attivita, revocata)
             VALUES (:sid, :uid, :email, :ruolo, :ip, :ua, :now, :act, 0)'
        );
        $ins->execute([
            ':sid'   => $sessionId,
            ':uid'   => $utenteId,
            ':email' => strtolower(trim($email)),
            ':ruolo' => $ruolo,
            ':ip'    => $ipAddress,
            ':ua'    => $ua,
            ':now'   => $now,
            ':act'   => $now,
        ]);
    }

    public function touchActiveSession(string $sessionId): void
    {
        if ($sessionId === '') {
            return;
        }
        $now = (new DateTimeImmutable())->format('Y-m-d H:i:s');
        $stmt = $this->pdo->prepare(
            'UPDATE active_sessions SET ultima_attivita = :now WHERE session_id = :sid AND revocata = 0'
        );
        $stmt->execute([':now' => $now, ':sid' => $sessionId]);
    }

    public function isSessionRevoked(string $sessionId): bool
    {
        if ($sessionId === '') {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'SELECT revocata FROM active_sessions WHERE session_id = :sid LIMIT 1'
        );
        $stmt->execute([':sid' => $sessionId]);
        $val = $stmt->fetchColumn();
        return $val !== false && (int)$val === 1;
    }

    public function revokeSession(string $sessionId): bool
    {
        if ($sessionId === '') {
            return false;
        }
        $stmt = $this->pdo->prepare(
            'UPDATE active_sessions SET revocata = 1 WHERE session_id = :sid'
        );
        $stmt->execute([':sid' => $sessionId]);
        return $stmt->rowCount() > 0;
    }

    public function revokeAllSessionsForUser(int $utenteId): int
    {
        if ($utenteId <= 0) {
            return 0;
        }
        $stmt = $this->pdo->prepare('UPDATE active_sessions SET revocata = 1 WHERE utente_id = :uid');
        $stmt->execute([':uid' => $utenteId]);
        return $stmt->rowCount();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listActiveSessions(int $limit = 100): array
    {
        $safeLimit = max(1, min(200, $limit));
        $stmt = $this->pdo->prepare(
            "SELECT session_id, utente_id, email, ruolo, ip_address, user_agent, creato_il, ultima_attivita, revocata
             FROM active_sessions
             ORDER BY revocata ASC, ultima_attivita DESC
             LIMIT $safeLimit"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /* ========================== USER ACTIVITY LOGS (CONTROL ROOM) ========================== */

    public function insertUserActivity(
        ?int $utenteId,
        string $username,
        string $ruolo,
        string $tipoEvento,
        string $sezione,
        string $azione,
        ?string $risorsa,
        ?string $metadataJson,
        string $ipAddress,
        string $userAgent
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_activity_logs (utente_id, username, ruolo, tipo_evento, sezione, azione, risorsa, metadata_json, ip_address, user_agent)
             VALUES (:utente_id, :username, :ruolo, :tipo_evento, :sezione, :azione, :risorsa, :metadata_json, :ip_address, :user_agent)'
        );
        $stmt->execute([
            ':utente_id'     => $utenteId,
            ':username'      => mb_substr($username !== '' ? $username : 'ospite', 0, 80),
            ':ruolo'         => mb_substr($ruolo !== '' ? $ruolo : 'ospite', 0, 30),
            ':tipo_evento'   => mb_substr(strtoupper($tipoEvento), 0, 40),
            ':sezione'       => mb_substr($sezione, 0, 60),
            ':azione'        => mb_substr($azione, 0, 120),
            ':risorsa'       => ($risorsa !== null && $risorsa !== '') ? mb_substr($risorsa, 0, 180) : null,
            ':metadata_json' => $metadataJson,
            ':ip_address'    => $ipAddress,
            ':user_agent'    => mb_substr($userAgent, 0, 255),
        ]);
        return $this->getLastInsertId('user_activity_logs');
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function getUserActivities(array $filters = [], int $limit = 200): array
    {
        $safeLimit = max(1, min(500, $limit));
        $where = [];
        $params = [];

        if (!empty($filters['utente_id']) && is_numeric($filters['utente_id'])) {
            $where[] = 'a.utente_id = :utente_id';
            $params[':utente_id'] = (int)$filters['utente_id'];
        }
        if (!empty($filters['tipo_evento']) && $filters['tipo_evento'] !== 'all') {
            $where[] = 'a.tipo_evento = :tipo_evento';
            $params[':tipo_evento'] = strtoupper(trim((string)$filters['tipo_evento']));
        }
        if (!empty($filters['sezione']) && $filters['sezione'] !== 'all') {
            $where[] = 'a.sezione = :sezione';
            $params[':sezione'] = trim((string)$filters['sezione']);
        }
        if (!empty($filters['range']) && $filters['range'] !== 'all') {
            $offset = match ($filters['range']) {
                '1h'  => '-1 hour',
                '24h' => '-24 hours',
                '7d'  => '-7 days',
                '30d' => '-30 days',
                default => null,
            };
            if ($offset !== null) {
                $where[] = 'a.creato_il >= :since';
                $params[':since'] = (new DateTimeImmutable($offset))->format('Y-m-d H:i:s');
            }
        }
        if (!empty($filters['q'])) {
            $where[] = '(LOWER(a.username) LIKE :q OR LOWER(a.azione) LIKE :q OR LOWER(COALESCE(a.risorsa, \'\')) LIKE :q OR LOWER(a.sezione) LIKE :q)';
            $params[':q'] = '%' . strtolower(trim((string)$filters['q'])) . '%';
        }

        $sql = 'SELECT a.id, a.utente_id, a.username, a.ruolo, a.tipo_evento, a.sezione,
                       a.azione, a.risorsa, a.metadata_json, a.ip_address, a.user_agent, a.creato_il,
                       u.nome AS utente_nome, u.email AS utente_email
                FROM user_activity_logs a
                LEFT JOIN utenti u ON a.utente_id = u.id';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY a.creato_il DESC, a.id DESC LIMIT $safeLimit";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getUserActivitySummaries(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT u.id AS utente_id, u.nome, u.username, u.email, u.ruolo, u.stato,
                    COUNT(a.id) AS total_actions,
                    SUM(CASE WHEN a.tipo_evento IN ('DOCUMENT_VIEW', 'AI_CITATION') THEN 1 ELSE 0 END) AS docs_viewed,
                    SUM(CASE WHEN a.tipo_evento = 'AI_CHAT' THEN 1 ELSE 0 END) AS ai_queries,
                    SUM(CASE WHEN a.tipo_evento = 'UNAUTHORIZED' THEN 1 ELSE 0 END) AS alerts,
                    MAX(COALESCE(a.creato_il, (SELECT MAX(creato_il) FROM access_logs al WHERE al.utente_id = u.id AND al.esito = 'successo'))) AS last_activity
             FROM utenti u
             LEFT JOIN user_activity_logs a ON a.utente_id = u.id
             GROUP BY u.id, u.nome, u.username, u.email, u.ruolo, u.stato
             ORDER BY u.id ASC"
        );
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /* ========================== DOCUMENT VERSIONS ========================== */

    /**
     * @param array<string, mixed> $docRow
     */
    public function saveDocumentVersion(array $docRow, string $modificatoDa): int
    {
        $docId = (int)($docRow['id'] ?? 0);
        if ($docId <= 0) {
            return 0;
        }
        $maxStmt = $this->pdo->prepare('SELECT COALESCE(MAX(version_number), 0) FROM document_versions WHERE documento_id = :doc_id');
        $maxStmt->execute([':doc_id' => $docId]);
        $nextVer = (int)$maxStmt->fetchColumn() + 1;

        $livello = (string)($docRow['livello_accesso'] ?? 'dipendente');
        $storedContent = $this->encryptDocContentForStorage((string)($docRow['contenuto'] ?? ''), $livello);

        $ins = $this->pdo->prepare(
            'INSERT INTO document_versions (documento_id, version_number, titolo, contenuto, categoria, livello_accesso, modificato_da)
             VALUES (:doc_id, :ver, :titolo, :contenuto, :categoria, :livello, :mod)'
        );
        $ins->execute([
            ':doc_id'   => $docId,
            ':ver'      => $nextVer,
            ':titolo'   => (string)($docRow['titolo'] ?? ''),
            ':contenuto'=> $storedContent,
            ':categoria'=> $docRow['categoria'] ?? null,
            ':livello'  => $livello,
            ':mod'      => mb_substr($modificatoDa !== '' ? $modificatoDa : 'Team CODIX', 0, 100),
        ]);
        return $nextVer;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getDocumentVersions(int $documentoId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, documento_id, version_number, titolo, contenuto, categoria, livello_accesso, modificato_da, creato_il
             FROM document_versions
             WHERE documento_id = :doc_id
             ORDER BY version_number DESC, id DESC'
        );
        $stmt->execute([':doc_id' => $documentoId]);
        return array_map(fn (array $r): array => $this->hydrateDocRow($r), $stmt->fetchAll());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getDocumentVersionById(int $versionId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, documento_id, version_number, titolo, contenuto, categoria, livello_accesso, modificato_da, creato_il
             FROM document_versions
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute([':id' => $versionId]);
        $row = $stmt->fetch();
        return $row !== false ? $this->hydrateDocRow($row) : null;
    }

    /* ========================== SYSTEM SETTINGS & SNAPSHOT ========================== */

    /**
     * @return array{ai_kill_switch: bool, maintenance_mode: bool}
     */
    public function getAppSettings(): array
    {
        $defaults = ['ai_kill_switch' => false, 'maintenance_mode' => false];
        try {
            $stmt = $this->pdo->prepare('SELECT setting_key, setting_value FROM app_settings');
            $stmt->execute();
            foreach ($stmt->fetchAll() as $row) {
                $k = (string)($row['setting_key'] ?? '');
                $v = (string)($row['setting_value'] ?? '0');
                if ($k === 'ai_kill_switch') {
                    $defaults['ai_kill_switch'] = ($v === '1' || strtolower($v) === 'true');
                } elseif ($k === 'maintenance_mode') {
                    $defaults['maintenance_mode'] = ($v === '1' || strtolower($v) === 'true');
                }
            }
        } catch (Throwable) {
            // fallback sicuro
        }
        return $defaults;
    }

    public function setAppSetting(string $key, string $value, ?int $updatedBy): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO app_settings (setting_key, setting_value, updated_by)
             VALUES (:k, :v, :u)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)'
        );
        $stmt->execute([
            ':k' => $key,
            ':v' => $value,
            ':u' => $updatedBy,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function exportDataSnapshot(): array
    {
        $rawDocs = $this->pdo->query('SELECT id, titolo, contenuto, categoria, livello_accesso, progetto_id, tipo_file, autore, is_canary FROM documenti ORDER BY id ASC')->fetchAll();
        $docs = array_map(fn (array $r): array => $this->hydrateDocRow($r), $rawDocs);
        return [
            'platform'    => 'VaultMind AI',
            'exported_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'sedi'        => $this->pdo->query('SELECT id, nome, citta, paese FROM sedi ORDER BY id ASC')->fetchAll(),
            'team'        => $this->pdo->query('SELECT id, nome, divisione, sede_id, responsabile_id, descrizione FROM team ORDER BY id ASC')->fetchAll(),
            'progetti'    => $this->pdo->query('SELECT id, nome, divisione, stato, descrizione, responsabile_id FROM progetti ORDER BY id ASC')->fetchAll(),
            'partner'     => $this->pdo->query('SELECT id, nome, settore, paese, referente, stato FROM partner ORDER BY id ASC')->fetchAll(),
            'documenti'   => $docs,
        ];
    }

    /**
     * @param array<string, mixed> $snapshot
     * @return array<string, int>
     */
    public function restoreDataSnapshot(array $snapshot): array
    {
        $sedi      = is_array($snapshot['sedi'] ?? null) ? $snapshot['sedi'] : [];
        $team      = is_array($snapshot['team'] ?? null) ? $snapshot['team'] : [];
        $progetti  = is_array($snapshot['progetti'] ?? null) ? $snapshot['progetti'] : [];
        $partner   = is_array($snapshot['partner'] ?? null) ? $snapshot['partner'] : [];
        $documenti = is_array($snapshot['documenti'] ?? null) ? $snapshot['documenti'] : [];

        $existingUids = $this->pdo->query('SELECT id FROM utenti')->fetchAll(PDO::FETCH_COLUMN);
        $validUidSet = array_flip(array_map('intval', $existingUids));

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->exec('DELETE FROM document_versions');
            $this->pdo->exec('DELETE FROM documenti');
            $this->pdo->exec('DELETE FROM partner');
            $this->pdo->exec('DELETE FROM team');
            $this->pdo->exec('DELETE FROM progetti');
            $this->pdo->exec('DELETE FROM sedi');

            $sedeMap = [];
            $insSede = $this->pdo->prepare('INSERT INTO sedi (id, nome, citta, paese) VALUES (:id, :nome, :citta, :paese)');
            foreach ($sedi as $idx => $s) {
                if (!is_array($s)) {
                    continue;
                }
                $sid = isset($s['id']) && is_numeric($s['id']) && (int)$s['id'] > 0 ? (int)$s['id'] : ($idx + 1);
                $insSede->execute([
                    ':id'    => $sid,
                    ':nome'  => mb_substr(trim((string)($s['nome'] ?? 'Sede')), 0, 100),
                    ':citta' => mb_substr(trim((string)($s['citta'] ?? 'N/D')), 0, 80),
                    ':paese' => mb_substr(trim((string)($s['paese'] ?? 'Italia')), 0, 80),
                ]);
                $sedeMap[$sid] = true;
            }

            $projMap = [];
            $insProj = $this->pdo->prepare('INSERT INTO progetti (id, nome, divisione, stato, descrizione, responsabile_id) VALUES (:id, :nome, :div, :stato, :desc, :resp)');
            foreach ($progetti as $idx => $p) {
                if (!is_array($p)) {
                    continue;
                }
                $pid = isset($p['id']) && is_numeric($p['id']) && (int)$p['id'] > 0 ? (int)$p['id'] : ($idx + 1);
                $rawResp = isset($p['responsabile_id']) && is_numeric($p['responsabile_id']) ? (int)$p['responsabile_id'] : null;
                $safeResp = ($rawResp !== null && isset($validUidSet[$rawResp])) ? $rawResp : null;
                $insProj->execute([
                    ':id'    => $pid,
                    ':nome'  => mb_substr(trim((string)($p['nome'] ?? 'Progetto')), 0, 120),
                    ':div'   => mb_substr(trim((string)($p['divisione'] ?? 'General')), 0, 80),
                    ':stato' => mb_substr(trim((string)($p['stato'] ?? 'attivo')), 0, 30),
                    ':desc'  => (string)($p['descrizione'] ?? ''),
                    ':resp'  => $safeResp,
                ]);
                $projMap[$pid] = true;
            }

            $insTeam = $this->pdo->prepare('INSERT INTO team (id, nome, divisione, sede_id, responsabile_id, descrizione) VALUES (:id, :nome, :div, :sede, :resp, :desc)');
            foreach ($team as $idx => $t) {
                if (!is_array($t)) {
                    continue;
                }
                $tid = isset($t['id']) && is_numeric($t['id']) && (int)$t['id'] > 0 ? (int)$t['id'] : ($idx + 1);
                $rawSede = isset($t['sede_id']) && is_numeric($t['sede_id']) ? (int)$t['sede_id'] : null;
                $safeSede = ($rawSede !== null && isset($sedeMap[$rawSede])) ? $rawSede : null;
                $rawResp = isset($t['responsabile_id']) && is_numeric($t['responsabile_id']) ? (int)$t['responsabile_id'] : null;
                $safeResp = ($rawResp !== null && isset($validUidSet[$rawResp])) ? $rawResp : null;
                $insTeam->execute([
                    ':id'   => $tid,
                    ':nome' => mb_substr(trim((string)($t['nome'] ?? 'Team')), 0, 100),
                    ':div'  => mb_substr(trim((string)($t['divisione'] ?? 'Engineering')), 0, 80),
                    ':sede' => $safeSede,
                    ':resp' => $safeResp,
                    ':desc' => (string)($t['descrizione'] ?? ''),
                ]);
            }

            $insPartner = $this->pdo->prepare('INSERT INTO partner (id, nome, settore, paese, referente, stato) VALUES (:id, :nome, :sett, :paese, :ref, :stato)');
            foreach ($partner as $idx => $pt) {
                if (!is_array($pt)) {
                    continue;
                }
                $ptid = isset($pt['id']) && is_numeric($pt['id']) && (int)$pt['id'] > 0 ? (int)$pt['id'] : ($idx + 1);
                $insPartner->execute([
                    ':id'    => $ptid,
                    ':nome'  => mb_substr(trim((string)($pt['nome'] ?? 'Partner')), 0, 120),
                    ':sett'  => mb_substr(trim((string)($pt['settore'] ?? 'Tech')), 0, 80),
                    ':paese' => mb_substr(trim((string)($pt['paese'] ?? 'Italia')), 0, 80),
                    ':ref'   => mb_substr(trim((string)($pt['referente'] ?? '')), 0, 100),
                    ':stato' => mb_substr(trim((string)($pt['stato'] ?? 'attivo')), 0, 30),
                ]);
            }

            $insDoc = $this->pdo->prepare('INSERT INTO documenti (id, titolo, contenuto, categoria, livello_accesso, progetto_id, tipo_file, autore, is_canary) VALUES (:id, :titolo, :cont, :cat, :liv, :proj, :tipo, :aut, :canary)');
            foreach ($documenti as $idx => $d) {
                if (!is_array($d)) {
                    continue;
                }
                $did = isset($d['id']) && is_numeric($d['id']) && (int)$d['id'] > 0 ? (int)$d['id'] : ($idx + 1);
                $rawProj = isset($d['progetto_id']) && is_numeric($d['progetto_id']) ? (int)$d['progetto_id'] : null;
                $safeProj = ($rawProj !== null && isset($projMap[$rawProj])) ? $rawProj : null;
                $isCanary = !empty($d['is_canary']);
                $lvl = $isCanary ? 'admin' : (string)($d['livello_accesso'] ?? 'dipendente');
                if (!in_array($lvl, ['dipendente', 'manager', 'admin'], true)) {
                    $lvl = 'dipendente';
                }
                $storedCont = $this->encryptDocContentForStorage((string)($d['contenuto'] ?? ''), $lvl);
                $insDoc->execute([
                    ':id'     => $did,
                    ':titolo' => mb_substr(trim((string)($d['titolo'] ?? 'Documento')), 0, 150),
                    ':cont'   => $storedCont,
                    ':cat'    => mb_substr(trim((string)($d['categoria'] ?? 'Generale')), 0, 50),
                    ':liv'    => $lvl,
                    ':proj'   => $safeProj,
                    ':tipo'   => mb_substr(strtoupper((string)($d['tipo_file'] ?? 'TXT')), 0, 10),
                    ':aut'    => mb_substr(trim((string)($d['autore'] ?? 'VaultMind AI')), 0, 100),
                    ':canary' => $isCanary ? 1 : 0,
                ]);
            }

            if ($ownsTx) {
                $this->pdo->commit();
            }
            return [
                'sedi'      => count($sedi),
                'team'      => count($team),
                'progetti'  => count($progetti),
                'partner'   => count($partner),
                'documenti' => count($documenti),
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /* ========================== IP BLOCKLIST & GLOBAL RATE LIMIT ========================== */

    /**
     * @return array<string, mixed>|null
     */
    public function isIpBlocked(string $ip): ?array
    {
        try {
            $stmt = $this->pdo->prepare('SELECT id, ip_address, reason, creato_il FROM blocked_ips WHERE ip_address = :ip LIMIT 1');
            $stmt->execute([':ip' => $ip]);
            $row = $stmt->fetch();
            return $row !== false ? $row : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listBlockedIps(): array
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT b.id, b.ip_address, b.reason, b.creato_il, u.nome AS blocked_by_nome
                 FROM blocked_ips b
                 LEFT JOIN utenti u ON b.blocked_by = u.id
                 ORDER BY b.creato_il DESC, b.id DESC'
            );
            $stmt->execute();
            return $stmt->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    public function blockIp(string $ip, string $reason, ?int $blockedBy): int
    {
        $safeReason = mb_substr(trim($reason) !== '' ? trim($reason) : 'Blocco amministrativo', 0, 255);
        $stmt = $this->pdo->prepare(
            'INSERT INTO blocked_ips (ip_address, reason, blocked_by)
             VALUES (:ip, :reason, :by)
             ON DUPLICATE KEY UPDATE reason = VALUES(reason), blocked_by = VALUES(blocked_by), creato_il = CURRENT_TIMESTAMP()'
        );
        $stmt->execute([':ip' => $ip, ':reason' => $safeReason, ':by' => $blockedBy]);
        return $this->getLastInsertId('blocked_ips');
    }

    public function unblockIp(string $ip): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM blocked_ips WHERE ip_address = :ip');
        $stmt->execute([':ip' => $ip]);
        return $stmt->rowCount() > 0;
    }

    /**
     * @return array{allowed: bool, count: int, limit: int, retry_after: int}
     */
    public function checkAndRecordApiRateLimit(string $ip, string $endpoint, int $maxPerMinute): array
    {
        $limit = max(5, $maxPerMinute);
        try {
            $since = (new DateTimeImmutable('-60 seconds'))->format('Y-m-d H:i:s');
            // Pulizia periodica record oltre 2 ore
            $cleanCutoff = (new DateTimeImmutable('-2 hours'))->format('Y-m-d H:i:s');
            $cleanup = $this->pdo->prepare('DELETE FROM api_rate_limits WHERE requested_at < :cutoff');
            $cleanup->execute([':cutoff' => $cleanCutoff]);

            $cntStmt = $this->pdo->prepare(
                'SELECT COUNT(*) AS cnt, MIN(requested_at) AS oldest
                 FROM api_rate_limits
                 WHERE ip_address = :ip AND endpoint = :ep AND requested_at >= :since'
            );
            $cntStmt->execute([':ip' => $ip, ':ep' => $endpoint, ':since' => $since]);
            $row = $cntStmt->fetch() ?: ['cnt' => 0, 'oldest' => null];
            $count = (int)($row['cnt'] ?? 0);

            if ($count >= $limit) {
                $retryAfter = 60;
                if (!empty($row['oldest'])) {
                    $oldestTs = strtotime((string)$row['oldest']);
                    if ($oldestTs !== false) {
                        $retryAfter = max(1, ($oldestTs + 60) - time());
                    }
                }
                return [
                    'allowed'     => false,
                    'count'       => $count,
                    'limit'       => $limit,
                    'retry_after' => $retryAfter,
                ];
            }

            $ins = $this->pdo->prepare('INSERT INTO api_rate_limits (ip_address, endpoint) VALUES (:ip, :ep)');
            $ins->execute([':ip' => $ip, ':ep' => $endpoint]);

            return [
                'allowed'     => true,
                'count'       => $count + 1,
                'limit'       => $limit,
                'retry_after' => 0,
            ];
        } catch (Throwable) {
            return ['allowed' => true, 'count' => 0, 'limit' => $limit, 'retry_after' => 0];
        }
    }

    /* ========================== DIAGNOSTICA DB PLUG & PLAY ========================== */

    /**
     * @return array<string, mixed>
     */
    public function getDatabaseDiagnostics(): array
    {
        $start = microtime(true);
        $verStmt = $this->pdo->prepare('SELECT VERSION() AS ver');
        $verStmt->execute();
        $version = (string)($verStmt->fetchColumn() ?: 'Sconosciuta');
        $latencyMs = round((microtime(true) - $start) * 1000, 2);

        $tables = [
            'sedi', 'utenti', 'team', 'progetti', 'partner', 'documenti',
            'document_versions', 'ai_logs', 'audit_logs', 'access_logs',
            'user_activity_logs', 'login_attempts', 'active_sessions', 'app_settings',
            'password_history', 'blocked_ips', 'api_rate_limits',
        ];
        $tableStats = [];
        foreach ($tables as $tbl) {
            try {
                $cntStmt = $this->pdo->prepare("SELECT COUNT(*) FROM $tbl");
                $cntStmt->execute();
                $tableStats[] = ['table' => $tbl, 'rows' => (int)$cntStmt->fetchColumn()];
            } catch (Throwable) {
                $tableStats[] = ['table' => $tbl, 'rows' => null];
            }
        }

        return [
            'version'    => $version,
            'latency_ms' => $latencyMs,
            'tables'     => $tableStats,
        ];
    }
}
