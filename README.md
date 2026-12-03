# VaultMind AI

Piattaforma gestionale aziendale web e desktop per l'organizzazione sicura di informazioni interne, documenti, progetti e team, con assistente AI integrato e difese di cybersecurity di livello enterprise.

## Demo e Download

- Web App (Static Demo Mode): https://bratticothomas.github.io/SorintGestionaleInfo12/ (credenziali demo: `admin` / `admin`)
- Release Desktop Windows (x64): https://github.com/BRATTICOTHOMAS/SorintGestionaleInfo12/releases/latest
- Eseguibili disponibili nella Release `v1.0.0`: `VaultMind-AI-Setup.exe` (installer) e `VaultMind-AI-Portable.exe` (versione portatile senza installazione)

> Nota per Windows: al primo avvio dell'eseguibile, se compare l'avviso di Microsoft Defender SmartScreen (dovuto all'assenza di un certificato commerciale a pagamento), cliccare su Ulteriori informazioni -> Esegui comunque.

## Funzionalità Principali

- Gestione aziendale completa: amministrazione di sedi, team operativi, progetti e partner con dataset dimostrativo anonimizzato (3 sedi, 3 team, 5 progetti, 4 partner).
- Onboarding automatico: generazione automatica della Welcome Scheda personalizzata per ogni utente.
- Assistente AI integrato: interrogazione della knowledge base aziendale con filtri anti-injection e protezione dei dati sensibili.
- Doppia modalità operativa: Full-Stack (`PHP` + `MariaDB`) con persistenza reale su database oppure Static Demo Mode lato client senza server.
- Client Desktop Windows: applicazione nativa `Electron` con hardening dedicato del processo renderer.

## Sicurezza e Cybersecurity Hardening

| Livello | Tecnologia / Misura |
| :--- | :--- |
| Crittografia At-Rest | AES-256-GCM per la protezione dei dati salvati |
| Autenticazione | Hashing password con Argon2id e protezione Rate Limiting |
| Protezione AI | LLM Firewall v2 contro prompt injection e data exfiltration |
| Anti-Leak e Tracciamento | Canary Trap e Watermarking sui documenti riservati |
| Audit e Integrità | Logging SIEM con firme crittografiche HMAC |
| Desktop Security | Electron Hardening (isolamento contesto e restrizione API) |
| Gestione Segreti | Esclusione rigorosa dei file `.env` e delle API key dal repository |

## Stack Tecnologico e Avvio Locale

- Stack: `HTML5`, `CSS3`, `JavaScript`, `PHP`, `MariaDB`, `Electron`, `Docker`, `GitHub Actions`
- Avvio con XAMPP:
  1. Clona il repository dentro `htdocs` con `git clone https://github.com/BRATTICOTHOMAS/SorintGestionaleInfo12.git`
  2. Avvia Apache e MySQL dal pannello di XAMPP e importa gli script nella cartella `sql/`
  3. Crea il file `config/.env` con le credenziali del database locale e la tua API key AI
  4. Apri il browser su `http://localhost/SorintGestionaleInfo12/`
- Avvio con Docker: `docker compose up -d --build`

## Struttura del Repository

text
├── .github/workflows/   Pipeline CI/CD (GitHub Pages + Build Windows Electron)
├── api/                 Endpoint REST PHP e moduli di sicurezza
├── config/              Configurazione ambiente (file .env escluso da Git)
├── css/                 Fogli di stile dell'interfaccia
├── desktop/             Entrypoint e configurazione Electron
├── js/                  Logica frontend e modalità Static Demo
├── sql/                 Schema database MariaDB e seed dati dimostrativi
├── uploads/             Directory allegati e documenti caricati
├── Dockerfile           Immagine container applicazione
├── docker-compose.yml   Orchestrazione stack locale
└── package.json         Script npm e configurazione electron-builder
