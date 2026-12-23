<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Chargement de la configuration
 * Charge les variables d'environnement depuis .env et expose
 * une configuration typée via la classe Config.
 */

final class Config
{
    /** @var array<string, string> */
    private static array $env = [];

    private static bool $loaded = false;

    /**
     * Charge le fichier .env (une seule fois).
     */
    public static function load(string $rootDir): void
    {
        if (self::$loaded) {
            return;
        }

        $envFile = $rootDir . '/.env';
        if (!is_file($envFile)) {
            throw new RuntimeException(
                'Fichier .env manquant. Copiez .env.example vers .env et configurez-le.'
            );
        }

        $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Impossible de lire le fichier .env.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));

            // Retirer les guillemets englobants
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            self::$env[$key] = $value;

            // Exposer aussi dans $_ENV pour compatibilité
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        self::$loaded = true;
    }

    /**
     * Récupère une variable d'environnement.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        return self::$env[$key] ?? $default;
    }

    /**
     * Récupère une variable d'environnement obligatoire.
     */
    public static function require(string $key): string
    {
        $value = self::$env[$key] ?? null;
        if ($value === null || $value === '') {
            throw new RuntimeException("Variable d'environnement obligatoire manquante : {$key}");
        }
        return $value;
    }

    /**
     * Récupère une variable d'environnement en entier.
     */
    public static function getInt(string $key, int $default): int
    {
        $value = self::$env[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        if (!is_numeric($value)) {
            return $default;
        }
        return (int)$value;
    }

    /**
     * Récupère une variable d'environnement en booléen.
     */
    public static function getBool(string $key, bool $default): bool
    {
        $value = self::$env[$key] ?? null;
        if ($value === null || $value === '') {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }
}

// Erreurs : jamais affichées au visiteur, y compris si .env est absent ou incomplet
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
ini_set('log_errors', '1');
set_exception_handler(static function (Throwable $e): void {
    error_log('MTB CURRENCY : ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, '[ERREUR] ' . $e->getMessage() . "\n");
        exit(1);
    }
    if (!headers_sent()) {
        http_response_code(503);
        header('Content-Type: text/plain; charset=utf-8');
        header('Retry-After: 300');
    }
    echo defined('MTB_DEBUG') && MTB_DEBUG
        ? $e->getMessage()
        : 'Service momentanément indisponible. Réessayez dans quelques instants.';
});

// Chargement initial
$rootDir = dirname(__DIR__);
Config::load($rootDir);

// Fuseau horaire
$tz = Config::get('APP_TIMEZONE', 'UTC');
if ($tz !== null && $tz !== '') {
    date_default_timezone_set($tz);
}

// Chemins privés
define('MTB_ROOT', $rootDir);
define('MTB_APP', $rootDir . '/app');
define('MTB_CONFIG', $rootDir . '/config');
define('MTB_STORAGE', $rootDir . '/storage');
define('MTB_CACHE_DIR', $rootDir . '/' . (Config::get('CACHE_DIR', 'storage/cache') ?? 'storage/cache'));
define('MTB_LOG_DIR', $rootDir . '/storage/logs');
define('MTB_PUBLIC', $rootDir . '/public');

// Mode debug (utilisé pour la verbosité des erreurs)
define('MTB_DEBUG', Config::getBool('APP_DEBUG', false));