-- Schema Database VaultMind AI — Enterprise Knowledge Vault & Secure AI (Team CODIX)
-- Compatibile con MariaDB / MySQL (XAMPP)

CREATE DATABASE IF NOT EXISTS `prova1`
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;

USE `prova1`;

CREATE TABLE IF NOT EXISTS `sedi` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nome` varchar(100) NOT NULL,
  `citta` varchar(80) NOT NULL,
  `paese` varchar(80) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `utenti` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nome` varchar(100) NOT NULL,
  `username` varchar(60) DEFAULT NULL,
  `email` varchar(120) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `ruolo` enum('dipendente','manager','admin') NOT NULL DEFAULT 'dipendente',
  `reparto` varchar(80) DEFAULT NULL,
  `sede_id` int(11) DEFAULT NULL,
  `stato` enum('attivo','sospeso') NOT NULL DEFAULT 'attivo',
  `must_change_password` tinyint(1) NOT NULL DEFAULT 0,
  `bio` varchar(255) DEFAULT NULL,
  `telefono` varchar(40) DEFAULT NULL,
  `totp_enabled` tinyint(1) NOT NULL DEFAULT 0,
  `totp_secret` varchar(128) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `uq_utenti_username` (`username`),
  KEY `sede_id` (`sede_id`),
  CONSTRAINT `utenti_ibfk_1` FOREIGN KEY (`sede_id`) REFERENCES `sedi` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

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

CREATE TABLE IF NOT EXISTS `progetti` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nome` varchar(120) NOT NULL,
  `divisione` varchar(80) NOT NULL,
  `stato` varchar(30) DEFAULT 'attivo',
  `descrizione` text DEFAULT NULL,
  `responsabile_id` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `responsabile_id` (`responsabile_id`),
  CONSTRAINT `progetti_ibfk_1` FOREIGN KEY (`responsabile_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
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

CREATE TABLE IF NOT EXISTS `documenti` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `titolo` varchar(150) NOT NULL,
  `contenuto` mediumtext NOT NULL,
  `categoria` varchar(50) DEFAULT NULL,
  `livello_accesso` enum('dipendente','manager','admin') NOT NULL DEFAULT 'dipendente',
  `progetto_id` int(11) DEFAULT NULL,
  `tipo_file` varchar(10) NOT NULL DEFAULT 'TXT',
  `autore` varchar(100) NOT NULL DEFAULT 'Team CODIX',
  `is_canary` tinyint(1) NOT NULL DEFAULT 0,
  `aggiornato_il` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `progetto_id` (`progetto_id`),
  CONSTRAINT `documenti_ibfk_1` FOREIGN KEY (`progetto_id`) REFERENCES `progetti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `document_versions` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `documento_id` int(11) NOT NULL,
  `version_number` int(11) NOT NULL,
  `titolo` varchar(150) NOT NULL,
  `contenuto` mediumtext NOT NULL,
  `categoria` varchar(50) DEFAULT NULL,
  `livello_accesso` enum('dipendente','manager','admin') NOT NULL DEFAULT 'dipendente',
  `modificato_da` varchar(100) NOT NULL DEFAULT 'Team CODIX',
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_doc_versions_doc` (`documento_id`, `version_number`),
  CONSTRAINT `document_versions_ibfk_1` FOREIGN KEY (`documento_id`) REFERENCES `documenti` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE IF NOT EXISTS `ai_logs` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `utente_id` int(11) DEFAULT NULL,
  `domanda` text NOT NULL,
  `risposta` text NOT NULL,
  `fonti_usate` text DEFAULT NULL,
  `creato_il` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `utente_id` (`utente_id`),
  CONSTRAINT `ai_logs_ibfk_1` FOREIGN KEY (`utente_id`) REFERENCES `utenti` (`id`) ON DELETE SET NULL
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
