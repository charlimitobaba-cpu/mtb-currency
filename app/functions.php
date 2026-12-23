<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Fonctions utilitaires communes
 * Sécurité, formatage, réponses JSON, validation.
 */

// ============================================================
// RÉPONSES JSON
// ============================================================

/**
 * Envoie une réponse JSON et termine l'exécution.
 * @param array<string, mixed> $data
 */
function jsonResponse(array $data, int $status = 200): never
{
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store, max-age=0');
    }
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Envoie une réponse d'erreur JSON normalisée.
 */
function jsonError(string $message, int $status = 400, ?string $code = null): never
{
    $payload = ['ok' => false, 'error' => $message];
    if ($code !== null) {
        $payload['code'] = $code;
    }
    jsonResponse($payload, $status);
}

/**
 * Envoie une réponse de succès JSON normalisée.
 * @param array<string, mixed> $data
 */
function jsonSuccess(array $data = [], int $status = 200): never
{
    jsonResponse(['ok' => true] + $data, $status);
}

// ============================================================
// VALIDATION
// ============================================================

/**
 * Valide un code ISO de devise (3 lettres majuscules).
 */
function isValidCurrencyCode(mixed $code): bool
{
    return is_string($code) && preg_match('/^[A-Z]{3}$/', $code) === 1;
}

/**
 * Valide un montant décimal positif ou nul.
 * Refuse les notations scientifiques, NaN, Infinity, chaînes vides.
 */
function isValidAmount(mixed $amount): bool
{
    if (!is_string($amount) && !is_int($amount) && !is_float($amount)) {
        return false;
    }
    $s = is_string($amount) ? trim($amount) : (string)$amount;
    if ($s === '' || strlen($s) > 32) {
        return false;
    }
    // Format strict : chiffres, éventuellement un point et des décimales
    if (preg_match('/^\d{1,15}(\.\d{1,8})?$/', $s) !== 1) {
        return false;
    }
    return true;
}

/**
 * Valide un code de devise reçu du client et le normalise, ou renvoie une erreur 400.
 */
function requireCurrencyCode(mixed $code): string
{
    $code = is_string($code) ? strtoupper(trim($code)) : null;
    if (!isValidCurrencyCode($code)) {
        jsonError('Code ISO de devise invalide.', 400, 'invalid_currency');
    }
    return $code;
}

// ============================================================
// NOMBRES DÉCIMAUX EXACTS
// ============================================================

/**
 * Convertit une écriture numérique positive (y compris « 1.5e-7 ») en décimal
 * simple utilisable par BCMath. Retourne null si la valeur est invalide.
 */
function normalizeDecimal(string $value): ?string
{
    if (preg_match('/^(\d{1,30})(?:\.(\d{1,40}))?(?:[eE]([+-]?\d{1,2}))?$/', $value, $m) !== 1) {
        return null;
    }
    $integer = $m[1];
    $fraction = $m[2] ?? '';
    $exponent = (int)($m[3] ?? 0);

    if ($exponent > 0) {
        $fraction = str_pad($fraction, $exponent, '0');
        $integer .= substr($fraction, 0, $exponent);
        $fraction = substr($fraction, $exponent);
    } elseif ($exponent < 0) {
        $integer = str_pad($integer, -$exponent, '0', STR_PAD_LEFT);
        $fraction = substr($integer, $exponent) . $fraction;
        $integer = substr($integer, 0, $exponent);
    }

    $integer = ltrim($integer, '0');
    $fraction = rtrim($fraction, '0');
    return ($integer === '' ? '0' : $integer) . ($fraction === '' ? '' : '.' . $fraction);
}

/**
 * Arrondit un décimal au plus proche (demi vers l'extérieur).
 */
function roundDecimal(string $value, int $decimals): string
{
    $half = '0.' . str_repeat('0', $decimals) . '5';
    return str_starts_with($value, '-')
        ? bcsub($value, $half, $decimals)
        : bcadd($value, $half, $decimals);
}

/**
 * Date locale « Y-m-d H:i:s » vers ISO 8601 avec décalage horaire.
 */
function toIsoDate(?string $date): ?string
{
    $ts = $date === null ? false : strtotime($date);
    return $ts === false ? null : date('c', $ts);
}

/**
 * Nettoie une chaîne pour affichage (échappement HTML).
 */
function e(?string $value): string
{
    return htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Limite la taille d'une chaîne après normalisation.
 */
function truncate(string $value, int $max): string
{
    if (mb_strlen($value) <= $max) {
        return $value;
    }
    return mb_substr($value, 0, $max);
}

// ============================================================
// IDENTIFIANT CLIENT ANONYME
// ============================================================

/**
 * Récupère ou génère l'identifiant client anonyme stocké en cookie.
 * Retourne le jeton en clair (jamais stocké en base) — le hash SHA-256
 * est seul persisté côté serveur.
 */
function getClientToken(): string
{
    $cookieName = Config::get('CLIENT_COOKIE_NAME', 'mtb_client') ?? 'mtb_client';

    if (!empty($_COOKIE[$cookieName]) && is_string($_COOKIE[$cookieName])) {
        $existing = $_COOKIE[$cookieName];
        if (preg_match('/^[a-f0-9]{64}$/', $existing) === 1) {
            return $existing;
        }
    }

    // Génération cryptographique : 32 octets aléatoires → 64 hex
    $token = bin2hex(random_bytes(32));

    // Cookie HttpOnly, SameSite=Lax, durée longue (2 ans)
    $params = [
        'expires' => time() + 63072000,
        'path' => '/',
        'secure' => Config::getBool('SESSION_SECURE', false),
        'httponly' => true,
        'samesite' => Config::get('SESSION_SAMESITE', 'Lax') ?? 'Lax',
    ];
    setcookie($cookieName, $token, $params);

    // Rendre disponible immédiatement dans $_COOKIE
    $_COOKIE[$cookieName] = $token;

    return $token;
}

/**
 * Retourne l'empreinte SHA-256 du jeton client (stockée en base).
 */
function getClientTokenHash(): string
{
    $token = getClientToken();
    $secret = Config::require('CLIENT_TOKEN_SECRET');
    return hash_hmac('sha256', $token, $secret);
}

// ============================================================
// PROTECTION CSRF
// ============================================================

/**
 * Jeton CSRF lié à l'identifiant client. Il est fourni dans la page et doit
 * revenir dans l'en-tête X-CSRF-Token, qu'un site tiers ne peut pas envoyer.
 */
function getCsrfToken(): string
{
    return hash_hmac('sha256', 'csrf:' . getClientToken(), Config::require('CLIENT_TOKEN_SECRET'));
}

function requireCsrfToken(): void
{
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!is_string($sent) || !hash_equals(getCsrfToken(), $sent)) {
        jsonError('Session expirée. Rechargez la page.', 403, 'invalid_csrf');
    }
}

// ============================================================
// EN-TÊTES DE SÉCURITÉ
// ============================================================

/**
 * Indique si le visiteur est en HTTPS, y compris derrière un proxy qui déchiffre.
 */
function isHttps(): bool
{
    $https = strtolower((string)($_SERVER['HTTPS'] ?? ''));
    return ($https !== '' && $https !== 'off')
        || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/**
 * Avec SESSION_SECURE=true, redirige HTTP vers HTTPS et l'impose au navigateur.
 */
function enforceHttps(): void
{
    if (!Config::getBool('SESSION_SECURE', false)) {
        return;
    }
    if (isHttps()) {
        header('Strict-Transport-Security: max-age=15552000');
        return;
    }
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host) !== 1) {
        http_response_code(400);
        exit;
    }
    // 308 : conserve la méthode et le corps des requêtes POST
    $host = preg_replace('/:\d+$/', '', $host);
    header('Location: https://' . $host . ($_SERVER['REQUEST_URI'] ?? '/'), true, 308);
    exit;
}

/**
 * Adresse IP du visiteur. Derrière un proxy (Cloudflare…), TRUST_PROXY=true
 * utilise la dernière adresse de X-Forwarded-For, ajoutée par ce proxy.
 */
function clientIp(): string
{
    if (Config::getBool('TRUST_PROXY', false)) {
        $chain = explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''));
        $ip = trim((string)end($chain));
        if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
    }
    return (string)($_SERVER['REMOTE_ADDR'] ?? '');
}

/**
 * Envoie les en-têtes de sécurité recommandés.
 * $nonce autorise le script intégré à la page qui porte le même attribut.
 */
function sendSecurityHeaders(?string $nonce = null): void
{
    if (headers_sent()) {
        return;
    }
    enforceHttps();
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: geolocation=(), microphone=(), camera=()');
    $scripts = "'self'" . ($nonce === null ? '' : " 'nonce-{$nonce}'");
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src {$scripts}; connect-src 'self'; font-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'self'");
}

// ============================================================
// LIMITATION DE DÉBIT (fichiers, par client et par adresse IP)
// ============================================================

/**
 * Applique la limite par client, et une limite quatre fois plus large par
 * adresse IP : effacer ses cookies ne suffit donc pas à la contourner.
 */
function requireRateLimit(string $bucket, int $maxPerMinute): void
{
    $secret = Config::require('CLIENT_TOKEN_SECRET');
    $ip = hash_hmac('sha256', clientIp(), $secret);

    if (!rateLimit($bucket . ':ip:' . $ip, $maxPerMinute * 4, 60)
        || !rateLimit($bucket . ':client:' . getClientTokenHash(), $maxPerMinute, 60)
    ) {
        header('Retry-After: 60');
        jsonError('Trop de requêtes. Veuillez patienter une minute.', 429, 'rate_limited');
    }
}

/**
 * Limitation de débit basique basée sur des fichiers dans storage/cache/rate-limit.
 * Retourne true si la requête est autorisée, false sinon.
 */
function rateLimit(string $key, int $maxPerWindow, int $windowSeconds): bool
{
    $dir = MTB_CACHE_DIR . '/rate-limit';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }

    // Nettoyage occasionnel des compteurs périmés
    if (random_int(1, 200) === 1) {
        foreach (glob($dir . '/*.json') ?: [] as $old) {
            if ((int)@filemtime($old) < time() - 3600) {
                @unlink($old);
            }
        }
    }

    $file = $dir . '/' . hash('sha256', $key) . '.json';
    $now = time();

    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return true; // En cas d'échec d'ouverture, ne pas bloquer
    }

    if (!flock($fp, LOCK_EX)) {
        fclose($fp);
        return true;
    }

    $content = stream_get_contents($fp);
    $data = [];
    if ($content !== false && $content !== '') {
        $decoded = json_decode($content, true);
        if (is_array($decoded) && isset($decoded['count'], $decoded['reset'])) {
            $data = $decoded;
        }
    }

    if (empty($data) || $data['reset'] <= $now) {
        $data = ['count' => 0, 'reset' => $now + $windowSeconds];
    }

    $data['count']++;

    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($data));
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);

    return $data['count'] <= $maxPerWindow;
}

// ============================================================
// JOURNALISATION PRIVÉE
// ============================================================

/**
 * Écrit une ligne dans storage/logs/<channel>.log.
 * Ne journalise jamais de secrets, tokens ou données personnelles.
 */
function appLog(string $channel, string $level, string $message, array $context = []): void
{
    if (!is_dir(MTB_LOG_DIR)) {
        @mkdir(MTB_LOG_DIR, 0750, true);
    }
    $channel = preg_replace('/[^a-z0-9_-]/i', '_', $channel) ?? 'app';
    $file = MTB_LOG_DIR . '/' . $channel . '.log';

    // Au-delà de 1 Mo, le journal est archivé (une seule archive conservée)
    if ((int)@filesize($file) > 1048576) {
        @rename($file, $file . '.1');
    }

    $line = sprintf(
        "[%s] %s %s%s\n",
        date('Y-m-d H:i:s'),
        strtoupper($level),
        $message,
        $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE) : ''
    );
    @file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

// ============================================================
// MÉTHODE HTTP
// ============================================================

/**
 * Retourne la méthode HTTP si elle est autorisée, sinon renvoie une erreur 405.
 */
function requireMethod(string ...$allowed): string
{
    $actual = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($actual, $allowed, true)) {
        header('Allow: ' . implode(', ', $allowed));
        jsonError('Méthode non autorisée.', 405, 'method_not_allowed');
    }
    return $actual;
}

/**
 * Exécute un endpoint : en-têtes de sécurité et erreurs sans détail sensible.
 * @param callable(): never $handler
 */
function runEndpoint(string $name, callable $handler): void
{
    ini_set('display_errors', '0');
    sendSecurityHeaders();
    try {
        $handler();
    } catch (Throwable $e) {
        appLog('api', 'error', $name . ': ' . $e->getMessage());
        jsonError('Service momentanément indisponible. Réessayez dans quelques instants.', 500, 'server_error');
    }
}

// ============================================================
// LECTURE DU CORPS JSON
// ============================================================

/**
 * Lit et décode le corps JSON de la requête.
 * Retourne un tableau, ou [] si le corps est vide.
 */
function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        jsonError('Corps de requête invalide.', 400, 'invalid_body');
    }
    return $decoded;
}

// ============================================================
// DÉTECTION DE FRAÎCHEUR DES DONNÉES
// ============================================================

/**
 * Classe la fraîcheur d'un relevé de taux :
 * - 'live'   : récupéré depuis moins longtemps que la durée du cache
 * - 'cached' : récupéré plus tôt, mais publié il y a moins de 36 h
 * - 'stale'  : publié il y a plus de 36 h
 *
 * Les fournisseurs publient une fois par jour : 36 h signifient qu'au moins
 * une publication a été manquée.
 */
function classifyFreshness(string $fetchedAt, ?string $publishedAt): string
{
    if (time() - (int)strtotime($publishedAt ?? $fetchedAt) > 36 * 3600) {
        return 'stale';
    }
    $age = time() - (int)strtotime($fetchedAt);
    return $age <= Config::getInt('CACHE_DURATION_SECONDS', 900) ? 'live' : 'cached';
}

/**
 * Source, dates et fraîcheur d'un relevé, pour les réponses JSON.
 * @param array<string, mixed> $snapshot
 * @return array<string, mixed>
 */
function snapshotInfo(array $snapshot): array
{
    return [
        'fetched_at' => toIsoDate($snapshot['fetched_at']),
        'provider_published_at' => toIsoDate($snapshot['published_at']),
        'freshness' => classifyFreshness($snapshot['fetched_at'], $snapshot['published_at']),
        'source' => ['name' => $snapshot['source_name'], 'code' => $snapshot['source_code']],
    ];
}

// ============================================================
// CHARGEMENT DES CLASSES
// ============================================================

/**
 * Autoload minimaliste des classes app/.
 */
spl_autoload_register(static function (string $class): void {
    $file = MTB_APP . '/' . $class . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});