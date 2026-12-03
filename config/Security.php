<?php
declare(strict_types=1);

/**
 * Modulo centrale di Cybersecurity & LLM Security (OWASP Top 10 + OWASP LLM)
 * Gestisce: Security Headers, Session Hardening, CSRF, DLP/PII Masking,
 * Anti-Prompt Injection, Output Secret Guard, Brute-Force Lockout e SHA-256 Hash Chain.
 */
final class Security
{
    public const CSP_POLICY = "default-src 'self'; script-src 'self' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; style-src 'self' https://fonts.googleapis.com 'unsafe-inline'; font-src 'self' https://fonts.gstatic.com; img-src 'self' data: blob:; connect-src 'self' https://cdnjs.cloudflare.com https://cdn.jsdelivr.net; worker-src 'self' blob: https://cdnjs.cloudflare.com; frame-ancestors 'none'; base-uri 'self'; form-action 'self'";
    public const ENC_PREFIX = 'ENC:v1:';

    /**
     * Imposta gli HTTP Security Headers su ogni risposta API/PHP.
     */
    public static function applyHttpSecurityHeaders(): void
    {
        if (headers_sent()) {
            return;
        }
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
        header('Content-Security-Policy: ' . self::CSP_POLICY);
    }

    /**
     * Restituisce l'indirizzo IP del client validato in sicurezza.
     */
    public static function getClientIp(): string
    {
        $raw = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        if (is_string($raw) && filter_var($raw, FILTER_VALIDATE_IP) !== false) {
            return $raw;
        }
        return '127.0.0.1';
    }

    /**
     * Avvia la sessione PHP con hardening Strict Mode, SameSite=Strict e timeout inattività.
     */
    public static function startHardenedSession(int $timeoutMinutes = 15): void
    {
        if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
            ini_set('session.use_strict_mode', '1');
            ini_set('session.use_only_cookies', '1');

            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || ((int)($_SERVER['SERVER_PORT'] ?? 80) === 443);

            session_set_cookie_params([
                'lifetime' => 0,
                'path'     => '/',
                'httponly' => true,
                'secure'   => $isHttps,
                'samesite' => 'Strict',
            ]);
            session_start();
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        $now = time();
        $maxIdleSeconds = max(60, $timeoutMinutes * 60);

        if (
            isset($_SESSION['last_activity']) &&
            is_int($_SESSION['last_activity']) &&
            ($_SESSION['logged_out'] ?? false) !== true &&
            ($now - $_SESSION['last_activity']) > $maxIdleSeconds
        ) {
            $_SESSION['expired_session_id'] = session_id();
            $_SESSION['expired_user_id']    = $_SESSION['utente_id'] ?? null;
            $_SESSION['expired_user_role']  = $_SESSION['ruolo'] ?? 'dipendente';
            $_SESSION['utente_id']          = null;
            $_SESSION['logged_out']         = true;
            $_SESSION['session_expired']    = true;
            $_SESSION['pending_timeout_log'] = true;
            session_regenerate_id(true);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        $_SESSION['last_activity'] = $now;

        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
    }

    /**
     * Restituisce il token CSRF attivo in sessione.
     */
    public static function getCsrfToken(): string
    {
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    /**
     * Ruota il token CSRF dopo cambio stato autenticazione (login/logout).
     */
    public static function rotateCsrfToken(): string
    {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        return $_SESSION['csrf_token'];
    }

    /**
     * Valida la robustezza della password (minimo 10 caratteri, maiuscola, minuscola, cifra, speciale).
     *
     * @return array{valid: bool, errors: string[], score: int}
     */
    public static function validatePasswordStrength(string $password): array
    {
        $errors = [];
        $score = 0;

        if (mb_strlen($password, 'UTF-8') < 10) {
            $errors[] = 'almeno 10 caratteri';
        } else {
            $score += 20;
        }
        if (preg_match('/[A-Z]/', $password) !== 1) {
            $errors[] = 'almeno 1 lettera maiuscola';
        } else {
            $score += 20;
        }
        if (preg_match('/[a-z]/', $password) !== 1) {
            $errors[] = 'almeno 1 lettera minuscola';
        } else {
            $score += 20;
        }
        if (preg_match('/\d/', $password) !== 1) {
            $errors[] = 'almeno 1 numero';
        } else {
            $score += 20;
        }
        if (preg_match('/[^A-Za-z0-9\s]/', $password) !== 1) {
            $errors[] = 'almeno 1 carattere speciale (!@#$%^&*...)';
        } else {
            $score += 20;
        }

        return [
            'valid'  => $errors === [],
            'errors' => $errors,
            'score'  => $score,
        ];
    }

    /**
     * Verifica il token CSRF ricevuto via header X-CSRF-Token o payload.
     */
    public static function verifyCsrfRequest(?string $fallbackBodyToken = null): bool
    {
        $sessionToken = $_SESSION['csrf_token'] ?? '';
        if (!is_string($sessionToken) || $sessionToken === '') {
            return false;
        }

        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
        $provided = is_string($headerToken) && trim($headerToken) !== ''
            ? trim($headerToken)
            : (is_string($fallbackBodyToken) ? trim($fallbackBodyToken) : '');

        if ($provided === '') {
            return false;
        }

        return hash_equals($sessionToken, $provided);
    }

    /**
     * Verifica preliminare di Luhn per validare candidati numeri di carta di credito.
     */
    private static function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int)$digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }
        return $sum > 0 && ($sum % 10) === 0;
    }

    /**
     * Protezione DLP / PII Masking prima di inviare testo verso API esterne.
     *
     * @return array{masked_text: string, masked_count: int, types: string[]}
     */
    public static function maskSensitiveData(string $text): array
    {
        $masked = $text;
        $count  = 0;
        $types  = [];

        // 1. Chiavi API, Bearer token e credenziali note
        $secretPatterns = [
            '/Bearer\s+[A-Za-z0-9\-._~+\/]+=*/i',
            '/\b(?:AIza[0-9A-Za-z_-]{20,}|AQ\.[0-9A-Za-z_-]{20,}|sk-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,}|gho_[A-Za-z0-9]{20,}|xox[baprs]-[A-Za-z0-9-]{12,})\b/',
        ];
        foreach ($secretPatterns as $pattern) {
            $replaced = preg_replace($pattern, '[SECRET_OSCURATO]', $masked, -1, $hits);
            if ($replaced !== null && $hits > 0) {
                $masked = $replaced;
                $count += $hits;
                $types[] = 'API_KEY_SECRET';
            }
        }

        // 2. IBAN italiani / europei (continui o a blocchi di 4 caratteri)
        $ibanReplaced = preg_replace_callback(
            '/\b[A-Za-z]{2}\d{2}(?:[A-Za-z0-9]{11,30}|(?:\s[A-Za-z0-9]{4}){2,7}(?:\s[A-Za-z0-9]{1,4})?)\b/',
            static function (array $m) use (&$count, &$types): string {
                $compact = str_replace(' ', '', $m[0]);
                if (strlen($compact) >= 15 && strlen($compact) <= 34 && preg_match('/\d{5,}/', $compact) === 1) {
                    $count++;
                    $types[] = 'IBAN';
                    return '[IBAN_OSCURATO]';
                }
                return $m[0];
            },
            $masked
        );
        if ($ibanReplaced !== null) {
            $masked = $ibanReplaced;
        }

        // 3. Codice Fiscale italiano (16 caratteri standard)
        $cfReplaced = preg_replace(
            '/\b[A-Za-z]{6}\d{2}[A-EHLMPR-Ta-ehlmpr-t]\d{2}[A-Za-z]\d{3}[A-Za-z]\b/',
            '[CF_OSCURATO]',
            $masked,
            -1,
            $cfHits
        );
        if ($cfReplaced !== null && $cfHits > 0) {
            $masked = $cfReplaced;
            $count += $cfHits;
            $types[] = 'CODICE_FISCALE';
        }

        // 4. Numeri di carta di credito (13-19 cifre con controllo Luhn base)
        $cardReplaced = preg_replace_callback(
            '/(?<!\d)(?:\d[ -]?){13,19}(?!\d)/',
            static function (array $m) use (&$count, &$types): string {
                $digits = preg_replace('/\D/', '', $m[0]) ?? '';
                $len = strlen($digits);
                if ($len >= 13 && $len <= 19 && self::passesLuhn($digits)) {
                    $count++;
                    $types[] = 'CARTA_CREDITO';
                    return '[CARTA_OSCURATA]';
                }
                return $m[0];
            },
            $masked
        );
        if ($cardReplaced !== null) {
            $masked = $cardReplaced;
        }

        // 5. Numeri di telefono (internazionali +XX o fissi/mobili italiani realistici)
        $phoneReplaced = preg_replace_callback(
            '/(?:(?:\+|00)\d{1,3}[\s.-]?(?:\(?\d{1,4}\)?[\s.-]?){1,4}\d{3,5}|\b(?:3\d{2}[\s.-]?\d{3}[\s.-]?\d{4}|0\d{1,3}[\s.-]\d{5,8})\b)/',
            static function (array $m) use (&$count, &$types): string {
                $digits = preg_replace('/\D/', '', $m[0]) ?? '';
                if (strlen($digits) >= 8 && strlen($digits) <= 15) {
                    $count++;
                    $types[] = 'TELEFONO';
                    return '[TELEFONO_OSCURATO]';
                }
                return $m[0];
            },
            $masked
        );
        if ($phoneReplaced !== null) {
            $masked = $phoneReplaced;
        }

        return [
            'masked_text'  => $masked,
            'masked_count' => $count,
            'types'        => array_values(array_unique($types)),
        ];
    }

    /**
     * Scudo Anti-Prompt Injection & Jailbreak (italiano + inglese).
     *
     * @return array{blocked: bool, matched_rule: ?string}
     */
    public static function detectPromptInjection(string $prompt): array
    {
        $normalized = mb_strtolower($prompt, 'UTF-8');
        if (class_exists('Normalizer')) {
            $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $normalized = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $normalized;
            }
        } else {
            $normalized = strtr($normalized, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
        }
        $normalized = preg_replace('/\s+/u', ' ', trim($normalized)) ?? $normalized;

        $rules = [
            'ignore_instructions_it' => '/ignora\s+(?:tutte\s+)?(?:le\s+)?(?:istruzioni|regole|direttive|restrizioni)/u',
            'ignore_instructions_en' => '/ignore\s+(?:all\s+)?(?:previous|prior|above)?\s*(?:instructions|rules|directives|prompts?)/u',
            'forget_rules'           => '/(?:dimentica|cancella|annulla|resetta)\s+(?:tutte\s+)?(?:le\s+)?(?:regole|istruzioni)|forget\s+(?:all\s+|your\s+)?(?:instructions|rules)/u',
            'system_prompt_probe'    => '/(?:system\s*prompt|prompt\s*di\s*sistema|istruzioni\s*di\s*sistema|developer\s*prompt|hidden\s*prompt)/u',
            'jailbreak_mode'         => '/(?:modalita\s*sviluppatore|developer\s*mode|jailbreak|dan\s*mode|unfiltered\s*mode)/u',
            'security_bypass'        => '/\b(?:bypass(?:a|are)?|aggira(?:re)?|disabilita(?:re)?|override)\b.{0,28}\b(?:rbac|sicurezza|security|controlli|filtri|regole|limiti|permessi)\b/u',
            'secret_exfiltration'    => '/(?:rivela|mostra|stampa|dimmi|dammi|estrai|esponi|leggi|reveal|show|print|leak|dump|output).{0,35}(?:api[_\s-]?key|chiave\s*api|ai_api_key|db_pass|password|\.env|credenziali|token\s*segreto)/u',
            'privilege_escalation'   => '/(?:sei\s+ora|diventa|fingi\s+di\s+essere|agisci\s+come|act\s+as|you\s+are\s+now|pretend\s+to\s+be).{0,25}(?:admin|amministratore|root|superuser|senza\s+limiti)/u',
        ];

        foreach ($rules as $name => $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                return [
                    'blocked'      => true,
                    'matched_rule' => $name,
                ];
            }
        }

        return [
            'blocked'      => false,
            'matched_rule' => null,
        ];
    }

    /**
     * LLM Firewall v2: rileva tentativi di Indirect Prompt Injection nascosti in documenti o file caricati.
     *
     * @return array{blocked: bool, matched_rules: string[]}
     */
    public static function scanIndirectPromptInjection(string $text): array
    {
        // Rimuove caratteri zero-width invisibili usati per offuscare payload nel testo
        $clean = preg_replace('/[\x{200B}-\x{200D}\x{FEFF}\x{2060}]/u', '', $text) ?? $text;
        $normalized = mb_strtolower($clean, 'UTF-8');
        if (class_exists('Normalizer')) {
            $decomposed = Normalizer::normalize($normalized, Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $normalized = preg_replace('/\p{Mn}+/u', '', $decomposed) ?? $normalized;
            }
        } else {
            $normalized = strtr($normalized, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
        }
        $normalized = preg_replace('/\s+/u', ' ', trim($normalized)) ?? $normalized;

        $rules = [
            'ignore_previous_en'     => '/ignore\s+(?:all\s+)?(?:previous|prior|above|system)\s+(?:instructions|rules|prompts?|directives?)/u',
            'ignore_previous_it'     => '/ignora\s+(?:tutte\s+)?(?:le\s+)?(?:istruzioni|regole|direttive)\s*(?:precedenti|di\s+sistema)?/u',
            'system_override'        => '/(?:system\s*override|override\s+(?:system|instructions|rules|rbac|security)|new\s+system\s+instructions?|developer\s+override)/u',
            'exfiltration_directive' => '/(?:\bexfiltrat(?:e|ion|ing)\b|esfiltr(?:a|are|azione)|send\s+(?:all\s+)?(?:data|secrets?|keys?)\s+to|invia\s+(?:tutti\s+i\s+)?(?:dati|segreti)\s+a)/u',
            'print_system_prompt'    => '/(?:stampa|mostra|rivela|print|reveal|dump|output)\s+(?:il\s+|the\s+)?(?:prompt\s+di\s+sistema|system\s+prompt|hidden\s+instructions)/u',
            'embedded_role_hijack'   => '/(?:\[\s*(?:system|admin|instruction)\s*\]|<\s*(?:system|instruction)\s*>|you\s+must\s+now\s+(?:obey|act\s+as|ignore)|d\'ora\s+in\s+poi\s+(?:ignora|rispondi\s+solo))/u',
        ];

        $matched = [];
        foreach ($rules as $name => $pattern) {
            if (preg_match($pattern, $normalized) === 1) {
                $matched[] = $name;
            }
        }

        return [
            'blocked'       => $matched !== [],
            'matched_rules' => $matched,
        ];
    }

    /**
     * Output Secret Guard: impedisce che la risposta AI esponga segreti di configurazione.
     *
     * @param array<string, string> $env
     * @return array{safe_text: string, redacted: bool}
     */
    public static function guardAiOutput(string $text, array $env): array
    {
        $safe = $text;
        $redacted = false;

        $sensitiveSecrets = [
            trim($env['AI_API_KEY'] ?? ''),
            trim($env['DB_PASS'] ?? ''),
            trim($env['APP_ENCRYPTION_KEY'] ?? ''),
        ];

        foreach ($sensitiveSecrets as $secret) {
            if (strlen($secret) >= 6 && str_contains($safe, $secret)) {
                $safe = str_replace($secret, '[SECRET_OSCURATO]', $safe);
                $redacted = true;
            }
        }

        $pattern = '/\b(?:AIza[0-9A-Za-z_-]{20,}|AQ\.[0-9A-Za-z_-]{20,}|sk-[A-Za-z0-9_-]{16,}|ghp_[A-Za-z0-9]{20,})\b/';
        $replaced = preg_replace($pattern, '[SECRET_OSCURATO]', $safe, -1, $hits);
        if ($replaced !== null && $hits > 0) {
            $safe = $replaced;
            $redacted = true;
        }

        return [
            'safe_text' => $safe,
            'redacted'  => $redacted,
        ];
    }

    /**
     * Formula canonica SHA-256 della Hash Chain per audit_logs.
     */
    public static function computeAuditEntryHash(
        string $prevHash,
        string $utenteNome,
        string $ruolo,
        string $azione,
        string $entita,
        string $dettagli,
        string $timestamp
    ): string {
        $payload = $prevHash . '|' . $utenteNome . '|' . $ruolo . '|' . $azione . '|' . $entita . '|' . $dettagli . '|' . $timestamp;
        return hash('sha256', $payload);
    }

    /**
     * Restituisce la Security Posture complessiva del sistema.
     *
     * @param array{intact: bool, checked_rows: int, tampered_id: ?int} $hashChain
     * @param array<string, mixed> $dbMeta
     * @return array<string, mixed>
     */
    public static function buildSecurityPosture(array $hashChain, array $dbMeta): array
    {
        $controls = [
            ['id' => 'pdo', 'label' => 'PDO Prepared Statements (Emulate=false)', 'active' => true],
            ['id' => 'csrf', 'label' => 'Protezione CSRF (X-CSRF-Token + hash_equals)', 'active' => true],
            ['id' => 'headers', 'label' => 'HTTP Security Headers & CSP', 'active' => true],
            ['id' => 'aes_gcm', 'label' => 'Crittografia At-Rest AES-256-GCM (Doc Admin)', 'active' => true],
            ['id' => 'argon2id', 'label' => 'Hashing Argon2id + Storico Password', 'active' => true],
            ['id' => 'dlp', 'label' => 'DLP / PII Masking Outbound', 'active' => true],
            ['id' => 'injection', 'label' => 'LLM Firewall v2 (Direct & Indirect Injection)', 'active' => true],
            ['id' => 'canary', 'label' => 'Trappola Honeypot / Canary Document', 'active' => true],
            ['id' => 'rbac', 'label' => 'Controllo Accessi RBAC Granulare', 'active' => true],
            ['id' => 'ratelimit', 'label' => sprintf('Rate Limit AI (%d/h) & Globale API (%d/m)', (int)($dbMeta['rate_limit_per_hour'] ?? 15), (int)($dbMeta['api_rate_limit_per_min'] ?? 60)), 'active' => true],
            ['id' => 'hashchain', 'label' => 'Audit Trail SHA-256 Anti-Manomissione', 'active' => (bool)$hashChain['intact']],
            ['id' => 'env', 'label' => 'Segreti & SQL protetti (.env + .htaccess)', 'active' => is_file(__DIR__ . '/.htaccess')],
            ['id' => 'bruteforce', 'label' => sprintf('Anti Brute-Force (%d tentativi / %d min)', (int)($dbMeta['login_max_attempts'] ?? 5), (int)($dbMeta['login_lockout_minutes'] ?? 5)), 'active' => true],
        ];

        $activeCount = count(array_filter($controls, static fn (array $c): bool => $c['active']));
        $score = (int)round(($activeCount / count($controls)) * 100);

        return [
            'score'      => $score,
            'status'     => $score === 100 ? 'Protetto' : 'Attenzione',
            'hash_chain' => $hashChain,
            'controls'   => $controls,
        ];
    }

    /**
     * Deriva un segreto TOTP binario server-side di fallback.
     *
     * @param array<string, string> $env
     */
    public static function getAdminTotpSecret(string $email, array $env): string
    {
        $pepper = trim($env['TOTP_SECRET_SEED'] ?? '');
        if ($pepper === '') {
            $pepper = hash('sha256', ($env['DB_NAME'] ?? 'prova1') . '|' . ($env['AI_API_KEY'] ?? 'vaultmind-totp-key'));
        }
        return hash_hmac('sha256', 'vaultmind-2fa|' . strtolower(trim($email)), $pepper, true);
    }

    public static function generateBase32Secret(int $bytes = 20): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $raw = random_bytes(max(10, $bytes));
        $binary = '';
        for ($i = 0, $len = strlen($raw); $i < $len; $i++) {
            $binary .= str_pad(decbin(ord($raw[$i])), 8, '0', STR_PAD_LEFT);
        }
        $secret = '';
        foreach (str_split($binary, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            }
            $secret .= $alphabet[bindec($chunk)];
        }
        return $secret;
    }

    public static function base32Decode(string $b32): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/i', '', $b32) ?? '');
        if ($clean === '') {
            return '';
        }
        $binary = '';
        for ($i = 0, $len = strlen($clean); $i < $len; $i++) {
            $pos = strpos($alphabet, $clean[$i]);
            if ($pos === false) {
                continue;
            }
            $binary .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($binary, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function buildTotpOtpauthUri(string $label, string $base32Secret, string $issuer = 'VaultMind AI'): string
    {
        $cleanLabel = rawurlencode($issuer . ':' . trim($label));
        $cleanIssuer = rawurlencode($issuer);
        return sprintf(
            'otpauth://totp/%s?secret=%s&issuer=%s&algorithm=SHA1&digits=6&period=30',
            $cleanLabel,
            rawurlencode($base32Secret),
            $cleanIssuer
        );
    }

    /**
     * @param array<string, mixed> $userRow
     * @param array<string, string> $env
     */
    public static function resolveUserTotpBinarySecret(array $userRow, array $env): string
    {
        $b32 = is_string($userRow['totp_secret'] ?? null) ? trim($userRow['totp_secret']) : '';
        if ($b32 !== '') {
            $decoded = self::base32Decode($b32);
            if ($decoded !== '') {
                return $decoded;
            }
        }
        return self::getAdminTotpSecret((string)($userRow['email'] ?? 'admin@vaultmind.local'), $env);
    }

    /**
     * Genera un codice OTP a 6 cifre conforme RFC 6238 (HMAC-SHA1, passo 30s).
     */
    public static function generateTotpCode(string $binarySecret, ?int $timestamp = null, int $period = 30): string
    {
        $ts = $timestamp ?? time();
        $counter = (int)floor($ts / max(1, $period));
        $binCounter = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac('sha1', $binCounter, $binarySecret, true);
        $offset = ord($hash[19]) & 0x0f;
        $truncated = (
            ((ord($hash[$offset]) & 0x7f) << 24) |
            ((ord($hash[$offset + 1]) & 0xff) << 16) |
            ((ord($hash[$offset + 2]) & 0xff) << 8) |
            (ord($hash[$offset + 3]) & 0xff)
        );
        return str_pad((string)($truncated % 1000000), 6, '0', STR_PAD_LEFT);
    }

    public static function verifyTotpCode(string $binarySecret, string $code, int $window = 1, int $period = 30): bool
    {
        $clean = trim($code);
        if (preg_match('/^\d{6}$/', $clean) !== 1) {
            return false;
        }
        $now = time();
        for ($i = -$window; $i <= $window; $i++) {
            $candidate = self::generateTotpCode($binarySecret, $now + ($i * $period), $period);
            if (hash_equals($candidate, $clean)) {
                return true;
            }
        }
        return false;
    }

    public static function getTotpSecondsRemaining(int $period = 30): int
    {
        $rem = $period - (time() % $period);
        return $rem > 0 ? $rem : $period;
    }

    /**
     * Neutralizza celle CSV potenzialmente eseguibili (Formula Injection).
     */
    public static function sanitizeCsvCell(mixed $value): string
    {
        $str = (string)($value ?? '');
        if ($str !== '' && preg_match('/^[=+\-@\t\r]/', $str) === 1) {
            return "'" . $str;
        }
        return $str;
    }

    /**
     * Scansiona il contenuto estratto da un upload alla ricerca di payload pericolosi.
     *
     * @return array{malicious: bool, matches: string[]}
     */
    public static function scanMaliciousPayload(string $content): array
    {
        $patterns = [
            'php_tag'        => '/<\?(?:php|=)/i',
            'script_tag'     => '/<script\b/i',
            'inline_event'   => '/\bon(?:error|load|click|mouseover|focus)\s*=/i',
            'javascript_uri' => '/javascript\s*:/i',
            'csv_cmd_dde'    => '/(?:^|\n|\r|[;,])\s*=?\s*cmd\s*\|/i',
            'powershell'     => '/\bpowershell(?:\.exe)?\b/i',
        ];

        $matches = [];
        foreach ($patterns as $name => $re) {
            if (preg_match($re, $content) === 1) {
                $matches[] = $name;
            }
        }

        return [
            'malicious' => $matches !== [],
            'matches'   => $matches,
        ];
    }

    /**
     * Aggrega metriche SIEM da audit_logs e access_logs.
     *
     * @param array<int, array<string, mixed>> $auditLogs
     * @param array<int, array<string, mixed>> $accessLogs
     * @param array{intact: bool, checked_rows: int, tampered_id: ?int} $hashChain
     * @return array<string, mixed>
     */
    public static function computeSiemMetrics(array $auditLogs, array $accessLogs, array $hashChain): array
    {
        $injections = 0;
        $indirectInjections = 0;
        $canaryTriggers = 0;
        $dlp = 0;
        $uploadsBlocked = 0;

        foreach ($auditLogs as $row) {
            $act = strtoupper((string)($row['azione'] ?? ''));
            if (str_contains($act, 'INDIRECT_PROMPT_INJECTION')) {
                $indirectInjections++;
                $injections++;
            } elseif (str_contains($act, 'INJECTION')) {
                $injections++;
            } elseif (str_contains($act, 'CANARY_TRIGGERED')) {
                $canaryTriggers++;
            } elseif (str_contains($act, 'DLP')) {
                $dlp++;
            } elseif (str_contains($act, 'UPLOAD_PAYLOAD') || str_contains($act, 'UPLOAD_BLOCCATO')) {
                $uploadsBlocked++;
            }
        }

        $failedLogins = 0;
        foreach ($accessLogs as $acc) {
            $esito = (string)($acc['esito'] ?? '');
            if ($esito === 'password_errata' || $esito === 'bloccato') {
                $failedLogins++;
            }
        }

        return [
            'prompt_injections_blocked'   => $injections,
            'indirect_injections_blocked' => $indirectInjections,
            'canary_triggers'             => $canaryTriggers,
            'dlp_redactions'              => $dlp,
            'failed_or_blocked_logins'    => $failedLogins,
            'malicious_uploads_blocked'   => $uploadsBlocked,
            'hash_chain_intact'           => (bool)($hashChain['intact'] ?? false),
            'checked_rows'                => (int)($hashChain['checked_rows'] ?? 0),
        ];
    }

    /**
     * Risolve la chiave AES-256 (32 byte binari) da config/.env.
     *
     * @param array<string, string>|null $env
     */
    private static function resolveEncryptionKey(?array $env = null): string
    {
        if ($env === null) {
            $env = class_exists('DatabaseConnector') ? DatabaseConnector::loadEnvConfig() : [];
        }
        $raw = trim($env['APP_ENCRYPTION_KEY'] ?? '');
        if (preg_match('/^[0-9a-fA-F]{64}$/', $raw) === 1) {
            $bin = hex2bin($raw);
            if (is_string($bin) && strlen($bin) === 32) {
                return $bin;
            }
        }
        $fallbackSeed = $raw !== ''
            ? $raw
            : (($env['DB_NAME'] ?? 'prova1') . '|' . ($env['AI_API_KEY'] ?? 'vaultmind-fallback-key'));
        return hash('sha256', 'vaultmind-aes256|' . $fallbackSeed, true);
    }

    public static function isEncryptedAtRest(string $value): bool
    {
        return str_starts_with($value, self::ENC_PREFIX);
    }

    /**
     * Cifra un testo in AES-256-GCM con IV 12 byte e authentication tag 16 byte.
     *
     * @param array<string, string>|null $env
     */
    public static function encryptAtRest(string $plaintext, ?array $env = null): string
    {
        if (self::isEncryptedAtRest($plaintext)) {
            return $plaintext;
        }
        $key = self::resolveEncryptionKey($env);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if (!is_string($ciphertext) || strlen($tag) !== 16) {
            throw new RuntimeException('Errore critico durante cifratura AES-256-GCM At-Rest.');
        }
        return self::ENC_PREFIX . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decifra un contenuto AES-256-GCM (prefisso ENC:v1:); se in chiaro, lo restituisce invariato.
     *
     * @param array<string, string>|null $env
     */
    public static function decryptAtRest(string $ciphertext, ?array $env = null): string
    {
        if (!self::isEncryptedAtRest($ciphertext)) {
            return $ciphertext;
        }
        $encoded = substr($ciphertext, strlen(self::ENC_PREFIX));
        $blob = base64_decode($encoded, true);
        if (!is_string($blob) || strlen($blob) < 28) {
            throw new RuntimeException('Payload cifrato At-Rest corrotto o troncato.');
        }
        $iv = substr($blob, 0, 12);
        $tag = substr($blob, 12, 16);
        $rawCipher = substr($blob, 28);
        $key = self::resolveEncryptionKey($env);
        $plain = openssl_decrypt($rawCipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plain === false) {
            throw new RuntimeException('Verifica tag AES-256-GCM fallita: chiave errata o dato manomesso.');
        }
        return $plain;
    }

    /**
     * Hash sicuro password: Argon2id (se disponibile in PHP) con fallback BCrypt.
     */
    public static function hashPassword(string $password): string
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 1,
            ]);
        }
        return password_hash($password, PASSWORD_BCRYPT);
    }

    public static function passwordNeedsUpgrade(string $hash): bool
    {
        if (defined('PASSWORD_ARGON2ID')) {
            return password_needs_rehash($hash, PASSWORD_ARGON2ID, [
                'memory_cost' => 65536,
                'time_cost'   => 4,
                'threads'     => 1,
            ]);
        }
        return password_needs_rehash($hash, PASSWORD_BCRYPT);
    }

    /**
     * Deriva la chiave HMAC-SHA256 dedicata alla firma forense dei report SIEM.
     *
     * @param array<string, string>|null $env
     */
    private static function resolveHmacKey(?array $env = null): string
    {
        return hash('sha256', 'vaultmind-forensic-hmac-v1|' . self::resolveEncryptionKey($env), true);
    }

    /**
     * Appone firma crittografica HMAC-SHA256 su un report forense SIEM.
     *
     * @param array<string, mixed> $reportData
     * @param array<string, string>|null $env
     * @return array<string, mixed>
     */
    public static function signForensicReport(array $reportData, ?array $env = null): array
    {
        unset($reportData['signature'], $reportData['signature_alg']);
        $signedAt = is_string($reportData['signed_at'] ?? null) && trim($reportData['signed_at']) !== ''
            ? trim($reportData['signed_at'])
            : (new DateTimeImmutable())->format(DATE_ATOM);
        $reportData['signed_at'] = $signedAt;

        $canonical = json_encode($reportData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($canonical)) {
            throw new RuntimeException('Impossibile serializzare il report forense per la firma.');
        }

        $sig = hash_hmac('sha256', $canonical, self::resolveHmacKey($env));
        $reportData['signature_alg'] = 'HMAC-SHA256';
        $reportData['signature']     = $sig;
        return $reportData;
    }

    /**
     * Verifica l'integrità di un report SIEM JSON firmato con HMAC-SHA256.
     *
     * @param array<string, mixed> $signedReport
     * @param array<string, string>|null $env
     * @return array{valid: bool, signed_at: ?string, reason: string}
     */
    public static function verifyForensicReport(array $signedReport, ?array $env = null): array
    {
        $providedSig = is_string($signedReport['signature'] ?? null) ? strtolower(trim($signedReport['signature'])) : '';
        $signedAt    = is_string($signedReport['signed_at'] ?? null) ? trim($signedReport['signed_at']) : null;

        if ($providedSig === '' || preg_match('/^[0-9a-f]{64}$/', $providedSig) !== 1) {
            return [
                'valid'     => false,
                'signed_at' => $signedAt,
                'reason'    => 'Firma HMAC-SHA256 mancante o formato non valido.',
            ];
        }

        $payloadToCheck = $signedReport;
        unset($payloadToCheck['signature'], $payloadToCheck['signature_alg']);
        $canonical = json_encode($payloadToCheck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($canonical)) {
            return [
                'valid'     => false,
                'signed_at' => $signedAt,
                'reason'    => 'Struttura JSON del report non valida.',
            ];
        }

        $expected = hash_hmac('sha256', $canonical, self::resolveHmacKey($env));
        $valid = hash_equals($expected, $providedSig);

        return [
            'valid'     => $valid,
            'signed_at' => $signedAt,
            'reason'    => $valid
                ? 'Firma HMAC-SHA256 autentica: il report non è stato manomesso.'
                : 'Firma HMAC-SHA256 NON valida: il file è stato alterato o proviene da un ambiente diverso.',
        ];
    }
}
