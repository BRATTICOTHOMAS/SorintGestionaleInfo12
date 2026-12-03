-- Dati iniziali (Seed) VaultMind AI — Enterprise Knowledge Vault & Secure AI (Team CODIX)
-- Unico account iniziale: admin / admin (da aggiornare al primo accesso nel Profilo)
USE `prova1`;

INSERT IGNORE INTO `sedi` (`id`, `nome`, `citta`, `paese`) VALUES
  (1, 'Sede Nord - Novaterra', 'Via delle Nuove Idee 12, Novaterra', 'Italia'),
  (2, 'Sede Centro - Valchiara', 'Corso Esempio 45, Valchiara', 'Italia'),
  (3, 'Sede Sud - Portoblu', 'Viale Fittizio 88, Portoblu', 'Italia');

INSERT IGNORE INTO `utenti` (`id`, `nome`, `username`, `email`, `password_hash`, `ruolo`, `reparto`, `sede_id`, `stato`, `must_change_password`, `bio`, `telefono`, `totp_enabled`, `totp_secret`) VALUES
  (1, 'Amministratore VaultMind', 'admin', 'admin@vaultmind.local', '$2y$12$lPZ8RRsyLEdiRU652BvLXOcFYvAGEWPJ1qdimg///u0lxOcrjVG56', 'admin', 'Governance & Security', 1, 'attivo', 1, 'Amministratore principale della piattaforma VaultMind AI.', NULL, 0, NULL);

INSERT IGNORE INTO `team` (`id`, `nome`, `divisione`, `sede_id`, `responsabile_id`, `descrizione`) VALUES
  (1, 'Team Alfa', 'Area Operativa Nord', 1, 1, 'Team dimostrativo assegnato alla Sede Nord - Novaterra per test operativi e piattaforma.'),
  (2, 'Team Beta', 'Area Sviluppo Centro', 2, 1, 'Team dimostrativo assegnato alla Sede Centro - Valchiara per attività di laboratorio.'),
  (3, 'Team Gamma', 'Area Sicurezza Sud', 3, 1, 'Team dimostrativo assegnato alla Sede Sud - Portoblu per verifiche RBAC e governance.');

INSERT IGNORE INTO `progetti` (`id`, `nome`, `divisione`, `stato`, `descrizione`, `responsabile_id`) VALUES
  (1, 'Progetto Placeholder-01', 'Area Demo', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (2, 'Progetto Demo-02', 'Area Sandbox', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (3, 'Progetto Sandbox-03', 'Area Test', 'attivo', 'Progetto dimostrativo casuale a scopo di test gestionale, nessuna operazione reale collegata.', 1),
  (4, 'Progetto Archivio-A', 'Area Storico', 'completato', 'Progetto dimostrativo completato a scopo di test KPI e grafici, nessuna attività reale collegata.', 1),
  (5, 'Progetto Test-B', 'Area QA', 'completato', 'Progetto dimostrativo completato a scopo di test archiviazione, nessuna attività reale collegata.', 1);

INSERT IGNORE INTO `partner` (`id`, `nome`, `settore`, `paese`, `referente`, `stato`) VALUES
  (1, 'NexaMock S.r.l.', 'Servizi Simulati', 'Italia', 'Giulia Esempio', 'attivo'),
  (2, 'KronoSample Group', 'Piattaforme Demo', 'Svizzera', 'Matteo Fittizio', 'attivo'),
  (3, 'OrbitalDemo Corp', 'Laboratorio Cloud Test', 'Germania', 'Elena Campione', 'attivo'),
  (4, 'AetherPlaceholder Lab', 'Ricerca & Prototipi', 'Francia', 'Davide Prova', 'in_valutazione');

INSERT IGNORE INTO `documenti` (`id`, `titolo`, `contenuto`, `categoria`, `livello_accesso`, `progetto_id`, `tipo_file`, `autore`) VALUES
  (1, 'Guida Onboarding Tecnico', 'Per accedere ai repository interni e agli ambienti sandbox è obbligatorio attivare l\'autenticazione sicura con verifica a due fattori dal proprio profilo.', 'Procedure', 'dipendente', 2, 'TXT', 'Amministratore VaultMind'),
  (2, 'Architettura Ambienti Sandbox', 'Gli ambienti dimostrativi utilizzano database isolati con repliche di test e container containerizzati per separare i dati di prova.', 'Tecnico', 'manager', 1, 'PDF', 'Amministratore VaultMind'),
  (3, 'Policy Sicurezza e Budget API AI', 'Il budget mensile per le chiamate API AI è fissato a 500 euro con limite di 30 richieste/ora per utente. Vietato caricare dati sensibili non mascherati su servizi esterni.', 'Riservato', 'admin', 3, 'TXT', 'Amministratore VaultMind'),
  (4, 'Tabella Budget Dimostrativo 2026', 'Documento riservato direzione di esempio: fascia test A 95.000 - 135.000 euro, allocazione laboratorio R&D di prova pari a 240.000 euro.', 'Riservato', 'admin', 3, 'CSV', 'Amministratore VaultMind'),
  (5, 'Checklist Accesso e MFA', 'Ogni nuovo collaboratore configurato dall\'Admin deve completare il primo accesso, aggiornare la password e attivare la verifica TOTP dal Profilo.', 'Procedure', 'dipendente', 4, 'PDF', 'Amministratore VaultMind'),
  (6, 'Roadmap Dimostrativa Q3-Q4', 'Piano trimestrale di esempio tra Sede Nord - Novaterra e Sede Centro - Valchiara per esercitazioni di continuità operativa.', 'Tecnico', 'manager', 1, 'PDF', 'Amministratore VaultMind');

INSERT IGNORE INTO `app_settings` (`setting_key`, `setting_value`) VALUES
  ('ai_kill_switch', '0'),
  ('maintenance_mode', '0');

INSERT IGNORE INTO `audit_logs` (`id`, `utente_id`, `utente_nome`, `ruolo`, `azione`, `entita`, `dettagli`, `severity`, `ip_address`, `prev_hash`, `entry_hash`, `creato_il`) VALUES
  (1, 1, 'Amministratore VaultMind', 'admin', 'SEED_SISTEMA', 'database', 'Inizializzazione schema VaultMind AI e policy RBAC.', 'info', '127.0.0.1', 'GENESIS', '026e074600d55ad949e87f6cab30b9a184784465969a6dfde6a3d523bf51a79b', '2026-12-03 09:00:00');

INSERT IGNORE INTO `access_logs` (`id`, `utente_id`, `email_tentata`, `utente_nome`, `ruolo`, `esito`, `ip_address`, `user_agent`, `dettagli`, `creato_il`) VALUES
  (1, 1, 'admin@vaultmind.local', 'Amministratore VaultMind', 'admin', 'successo', '127.0.0.1', 'VaultMind-System-Init/1.0', 'Inizializzazione accesso amministratore unico.', '2026-12-03 09:00:00');
