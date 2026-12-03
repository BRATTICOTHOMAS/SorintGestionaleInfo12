-- Migrazione idempotente per database prova1 esistente su MariaDB / MySQL (VaultMind AI)
USE `prova1`;

CREATE TABLE IF NOT EXISTS `team` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nome` varchar(100) NOT NULL,
  `divisione` varchar(80) NOT NULL,
  `sede_id` int(11) DEFAULT NULL,
  `responsabile_id` int(11) DEFAULT NULL,
  `descrizione` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `sede_id` (`sede_id`),
  KEY `responsabile_id` (`responsabile_id`),
  CONSTRAINT `team_ibfk_1` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL,
  CONSTRAINT `team_ibfk_2` FOREIGN KEY (`responsabile_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `partner` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nome` varchar(120) NOT NULL,
  `settore` varchar(80) NOT NULL,
  `paese` varchar(80) NOT NULL,
  `referente` varchar(100) DEFAULT NULL,
  `stato` varchar(30) DEFAULT 'attivo',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `document_versions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `documento_id` int(11) NOT NULL,
  `version_number` int(11) NOT NULL,
  `titolo` varchar(150) NOT NULL,
  `contenuto` text NOT NULL,
  `categoria` varchar(50) DEFAULT NULL,
  `livello_accesso` enum('dipendente','manager','admin') NOT NULL DEFAULT 'dipendente',
  `modificato_da` varchar(100) NOT NULL DEFAULT 'Team CODIX',
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_doc_versions_doc` (`documento_id`, `version_number`),
  CONSTRAINT `document_versions_ibfk_1` FOREIGN KEY (`documento_id`) REFERENCES `documenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `audit_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `utente_id` int(11) DEFAULT NULL,
  `utente_nome` varchar(100) DEFAULT NULL,
  `ruolo` varchar(30) DEFAULT NULL,
  `azione` varchar(60) NOT NULL,
  `entita` varchar(60) NOT NULL,
  `dettagli` text DEFAULT NULL,
  `severity` varchar(20) NOT NULL DEFAULT 'info',
  `ip_address` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `prev_hash` varchar(64) NOT NULL DEFAULT '',
  `entry_hash` varchar(64) NOT NULL DEFAULT '',
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `utente_id` (`utente_id`),
  KEY `creato_il` (`creato_il`),
  KEY `severity` (`severity`),
  CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `access_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `utente_id` int(11) DEFAULT NULL,
  `email_tentata` varchar(120) NOT NULL,
  `utente_nome` varchar(100) DEFAULT NULL,
  `ruolo` varchar(30) DEFAULT NULL,
  `esito` enum('successo','password_errata','bloccato','logout') NOT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `dettagli` text DEFAULT NULL,
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `utente_id` (`utente_id`),
  KEY `esito` (`esito`),
  KEY `creato_il` (`creato_il`),
  CONSTRAINT `access_logs_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `user_activity_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `utente_id` int(11) DEFAULT NULL,
  `username` varchar(80) NOT NULL DEFAULT 'ospite',
  `ruolo` varchar(30) NOT NULL DEFAULT 'ospite',
  `tipo_evento` varchar(40) NOT NULL,
  `sezione` varchar(60) NOT NULL,
  `azione` varchar(120) NOT NULL,
  `risorsa` varchar(180) DEFAULT NULL,
  `metadata_json` text DEFAULT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_activity_user` (`utente_id`),
  KEY `idx_activity_type` (`tipo_evento`),
  KEY `idx_activity_section` (`sezione`),
  KEY `idx_activity_created` (`creato_il`),
  CONSTRAINT `user_activity_logs_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `login_attempts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(120) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `attempted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_login_attempts_lookup` (`email`, `ip_address`, `attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `active_sessions` (
  `session_id` varchar(128) NOT NULL,
  `utente_id` int(11) NOT NULL,
  `email` varchar(120) NOT NULL,
  `ruolo` varchar(30) NOT NULL,
  `ip_address` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  `user_agent` varchar(255) NOT NULL DEFAULT '',
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  `ultima_attivita` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `revocata` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`session_id`),
  KEY `idx_active_sessions_user` (`utente_id`),
  KEY `idx_active_sessions_revoked` (`revocata`),
  CONSTRAINT `active_sessions_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `app_settings` (
  `setting_key` varchar(64) NOT NULL,
  `setting_value` text NOT NULL,
  `updated_by` int(11) DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`setting_key`),
  CONSTRAINT `app_settings_ibfk_1` FOREIGN KEY (`updated_by`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `password_history` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `utente_id` int(11) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_pwd_hist_user` (`utente_id`, `id`),
  CONSTRAINT `password_history_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `blocked_ips` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `reason` varchar(255) NOT NULL DEFAULT 'Blocco amministrativo',
  `blocked_by` int(11) DEFAULT NULL,
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_blocked_ips_ip` (`ip_address`),
  CONSTRAINT `blocked_ips_ibfk_1` FOREIGN KEY (`blocked_by`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `api_rate_limits` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `ip_address` varchar(45) NOT NULL,
  `endpoint` varchar(40) NOT NULL,
  `requested_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_api_rl_lookup` (`ip_address`, `endpoint`, `requested_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

ALTER TABLE `utenti`
  ADD COLUMN IF NOT EXISTS `username` varchar(60) DEFAULT NULL AFTER `nome`,
  ADD COLUMN IF NOT EXISTS `stato` enum('attivo','sospeso') NOT NULL DEFAULT 'attivo' AFTER `sede_id`,
  ADD COLUMN IF NOT EXISTS `must_change_password` tinyint(1) NOT NULL DEFAULT 0 AFTER `stato`,
  ADD COLUMN IF NOT EXISTS `bio` varchar(255) DEFAULT NULL AFTER `must_change_password`,
  ADD COLUMN IF NOT EXISTS `telefono` varchar(40) DEFAULT NULL AFTER `bio`,
  ADD COLUMN IF NOT EXISTS `totp_enabled` tinyint(1) NOT NULL DEFAULT 0 AFTER `telefono`,
  ADD COLUMN IF NOT EXISTS `totp_secret` varchar(128) DEFAULT NULL AFTER `totp_enabled`;

ALTER TABLE `utenti`
  ADD UNIQUE INDEX IF NOT EXISTS `uq_utenti_username` (`username`);

ALTER TABLE `documenti`
  ADD COLUMN IF NOT EXISTS `tipo_file` varchar(10) NOT NULL DEFAULT 'TXT',
  ADD COLUMN IF NOT EXISTS `autore` varchar(100) NOT NULL DEFAULT 'Team CODIX',
  ADD COLUMN IF NOT EXISTS `is_canary` tinyint(1) NOT NULL DEFAULT 0 AFTER `autore`;

ALTER TABLE `documenti`
  MODIFY COLUMN `contenuto` mediumtext NOT NULL;

ALTER TABLE `document_versions`
  MODIFY COLUMN `contenuto` mediumtext NOT NULL;

ALTER TABLE `audit_logs`
  ADD COLUMN IF NOT EXISTS `severity` varchar(20) NOT NULL DEFAULT 'info',
  ADD COLUMN IF NOT EXISTS `ip_address` varchar(45) NOT NULL DEFAULT '127.0.0.1',
  ADD COLUMN IF NOT EXISTS `prev_hash` varchar(64) NOT NULL DEFAULT '',
  ADD COLUMN IF NOT EXISTS `entry_hash` varchar(64) NOT NULL DEFAULT '';

-- Riassegna riferimenti all'unico amministratore iniziale (id=1) e rimuove utenti extra/legacy
UPDATE `team` SET `responsabile_id` = 1;
UPDATE `progetti` SET `responsabile_id` = 1;
UPDATE `ai_logs` SET `utente_id` = 1 WHERE `utente_id` IS NOT NULL;
DELETE FROM `active_sessions`;
DELETE FROM `login_attempts`;
DELETE FROM `api_rate_limits`;
DELETE FROM `user_activity_logs`;
DELETE FROM `utenti` WHERE `id` <> 1;

INSERT INTO `utenti` (`id`, `nome`, `username`, `email`, `password_hash`, `ruolo`, `reparto`, `sede_id`, `stato`, `must_change_password`, `bio`, `telefono`, `totp_enabled`, `totp_secret`) VALUES
  (1, 'Amministratore VaultMind', 'admin', 'admin@vaultmind.local', '$2y$12$lPZ8RRsyLEdiRU652BvLXOcFYvAGEWPJ1qdimg///u0lxOcrjVG56', 'admin', 'Governance & Security', 1, 'attivo', 1, 'Amministratore principale della piattaforma VaultMind AI.', NULL, 0, NULL)
ON DUPLICATE KEY UPDATE
  `password_hash` = IF(LOWER(`email`) <> 'admin@vaultmind.local', VALUES(`password_hash`), `password_hash`),
  `must_change_password` = IF(LOWER(`email`) <> 'admin@vaultmind.local', 1, `must_change_password`),
  `totp_enabled` = IF(LOWER(`email`) <> 'admin@vaultmind.local', 0, `totp_enabled`),
  `totp_secret` = IF(LOWER(`email`) <> 'admin@vaultmind.local', NULL, `totp_secret`),
  `nome` = IF(LOWER(`email`) <> 'admin@vaultmind.local', VALUES(`nome`), `nome`),
  `username` = COALESCE(NULLIF(`username`, ''), 'admin'),
  `email` = IF(LOWER(`email`) LIKE '%@sorint.%' OR LOWER(`email`) LIKE '%@%-mock.%' OR `email` = '', 'admin@vaultmind.local', `email`),
  `ruolo` = 'admin',
  `stato` = 'attivo';

-- Aggiorna sedi, team, progetti e partner fittizi/dimostrativi
UPDATE `utenti` SET `sede_id` = 1;
DELETE FROM `team` WHERE `id` > 3;
UPDATE `documenti` SET `progetto_id` = 1 WHERE `progetto_id` IS NOT NULL AND `progetto_id` > 5;
DELETE FROM `progetti` WHERE `id` > 5;
DELETE FROM `sedi` WHERE `id` > 3;
DELETE FROM `partner` WHERE `id` > 4;

INSERT INTO `sedi` (`id`, `nome`, `citta`, `paese`) VALUES
  (1, 'Sede Nord - Novaterra', 'Via delle Nuove Idee 12, Novaterra', 'Italia'),
  (2, 'Sede Centro - Valchiara', 'Corso Esempio 45, Valchiara', 'Italia'),
  (3, 'Sede Sud - Portoblu', 'Viale Fittizio 88, Portoblu', 'Italia')
ON DUPLICATE KEY UPDATE
  `nome` = VALUES(`nome`),
  `citta` = VALUES(`citta`),
  `paese` = VALUES(`paese`);

INSERT INTO `team` (`id`, `nome`, `divisione`, `sede_id`, `responsabile_id`, `descrizione`) VALUES
  (1, 'Team Alfa', 'Area Operativa Nord', 1, 1, 'Team dimostrativo assegnato alla Sede Nord - Novaterra per test operativi e piattaforma.'),
  (2, 'Team Beta', 'Area Sviluppo Centro', 2, 1, 'Team dimostrativo assegnato alla Sede Centro - Valchiara per attività di laboratorio.'),
  (3, 'Team Gamma', 'Area Sicurezza Sud', 3, 1, 'Team dimostrativo assegnato alla Sede Sud - Portoblu per verifiche RBAC e governance.')
ON DUPLICATE KEY UPDATE
  `nome` = VALUES(`nome`),
  `divisione` = VALUES(`divisione`),
  `sede_id` = VALUES(`sede_id`),
  `responsabile_id` = VALUES(`responsabile_id`),
  `descrizione` = VALUES(`descrizione`);

INSERT INTO `progetti` (`id`, `nome`, `divisione`, `stato`, `descrizione`, `responsabile_id`) VALUES
  (1, 'Progetto Placeholder-01', 'Area Demo', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (2, 'Progetto Demo-02', 'Area Sandbox', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (3, 'Progetto Sandbox-03', 'Area Test', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (4, 'Progetto Archivio-A', 'Area Storico', 'completato', 'Progetto dimostrativo completato a scopo di test KPI e grafici, nessuna attività reale collegata.', 1),
  (5, 'Progetto Test-B', 'Area QA', 'completato', 'Progetto dimostrativo completato a scopo di test archiviazione, nessuna attività reale collegata.', 1)
ON DUPLICATE KEY UPDATE
  `nome` = VALUES(`nome`),
  `divisione` = VALUES(`divisione`),
  `stato` = VALUES(`stato`),
  `descrizione` = VALUES(`descrizione`),
  `responsabile_id` = VALUES(`responsabile_id`);

INSERT INTO `partner` (`id`, `nome`, `settore`, `paese`, `referente`, `stato`) VALUES
  (1, 'NexaMock S.r.l.', 'Servizi Simulati', 'Italia', 'Giulia Esempio', 'attivo'),
  (2, 'KronoSample Group', 'Piattaforme Demo', 'Svizzera', 'Matteo Fittizio', 'attivo'),
  (3, 'OrbitalDemo Corp', 'Laboratorio Cloud Test', 'Germania', 'Elena Campione', 'attivo'),
  (4, 'AetherPlaceholder Lab', 'Ricerca & Prototipi', 'Francia', 'Davide Prova', 'in_valutazione')
ON DUPLICATE KEY UPDATE
  `nome` = VALUES(`nome`),
  `settore` = VALUES(`settore`),
  `paese` = VALUES(`paese`),
  `referente` = VALUES(`referente`),
  `stato` = VALUES(`stato`);

-- Aggiorna copy documenti non-admin di base (evita sovrascrivere i contenuti admin già cifrati ENC:v1:)
UPDATE `documenti` SET
  `titolo` = 'Guida Onboarding Tecnico',
  `contenuto` = 'Per accedere ai repository interni e agli ambienti sandbox è obbligatorio attivare l\'autenticazione sicura con verifica a due fattori dal proprio profilo.',
  `progetto_id` = 2,
  `autore` = 'Amministratore VaultMind'
WHERE `id` = 1;
UPDATE `documenti` SET
  `titolo` = 'Architettura Ambienti Sandbox',
  `contenuto` = 'Gli ambienti dimostrativi utilizzano database isolati con repliche di test e container containerizzati per separare i dati di prova.',
  `progetto_id` = 1,
  `autore` = 'Amministratore VaultMind'
WHERE `id` = 2;
UPDATE `documenti` SET
  `titolo` = 'Checklist Accesso e MFA',
  `contenuto` = 'Ogni nuovo collaboratore configurato dall\'Admin deve completare il primo accesso, aggiornare la password e attivare la verifica TOTP dal Profilo.',
  `progetto_id` = 4,
  `autore` = 'Amministratore VaultMind'
WHERE `id` = 5;
UPDATE `documenti` SET
  `titolo` = 'Roadmap Dimostrativa Q3-Q4',
  `contenuto` = 'Piano trimestrale di esempio tra Sede Nord - Novaterra e Sede Centro - Valchiara per esercitazioni di continuità operativa.',
  `progetto_id` = 1,
  `autore` = 'Amministratore VaultMind'
WHERE `id` = 6;
UPDATE `documenti` SET `autore` = 'Amministratore VaultMind' WHERE `id` IN (3, 4);

INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES
  ('ai_kill_switch', '0'),
  ('maintenance_mode', '0');

DELETE FROM `audit_logs` WHERE `id` > 1;
DELETE FROM `access_logs` WHERE `id` > 1;

INSERT INTO `audit_logs` (`id`, `utente_id`, `utente_nome`, `ruolo`, `azione`, `entita`, `dettagli`, `severity`, `ip_address`, `prev_hash`, `entry_hash`, `creato_il`) VALUES
  (1, 1, 'Amministratore VaultMind', 'admin', 'SEED_SISTEMA', 'database', 'Inizializzazione schema VaultMind AI e policy RBAC.', 'info', '127.0.0.1', 'GENESIS', '026e074600d55ad949e87f6cab30b9a184784465969a6dfde6a3d523bf51a79b', '2026-12-03 09:00:00')
ON DUPLICATE KEY UPDATE
  `utente_id` = VALUES(`utente_id`),
  `utente_nome` = VALUES(`utente_nome`),
  `ruolo` = VALUES(`ruolo`),
  `azione` = VALUES(`azione`),
  `entita` = VALUES(`entita`),
  `dettagli` = VALUES(`dettagli`),
  `severity` = VALUES(`severity`),
  `prev_hash` = VALUES(`prev_hash`),
  `entry_hash` = VALUES(`entry_hash`),
  `creato_il` = VALUES(`creato_il`);

INSERT INTO `access_logs` (`id`, `utente_id`, `email_tentata`, `utente_nome`, `ruolo`, `esito`, `ip_address`, `user_agent`, `dettagli`, `creato_il`) VALUES
  (1, 1, 'admin@vaultmind.local', 'Amministratore VaultMind', 'admin', 'successo', '127.0.0.1', 'VaultMind-System-Init/1.0', 'Inizializzazione accesso amministratore unico.', '2026-12-03 09:00:00')
ON DUPLICATE KEY UPDATE
  `utente_id` = VALUES(`utente_id`),
  `email_tentata` = VALUES(`email_tentata`),
  `utente_nome` = VALUES(`utente_nome`),
  `ruolo` = VALUES(`ruolo`),
  `esito` = VALUES(`esito`),
  `user_agent` = VALUES(`user_agent`),
  `dettagli` = VALUES(`dettagli`),
  `creato_il` = VALUES(`creato_il`);
