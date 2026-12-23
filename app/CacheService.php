<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Service de cache fichier
 * Cache atomique des taux et données dérivées.
 * Protection contre les accès concurrents via verrouillage.
 */
final class CacheService
{
    private string $cacheDir;
    private int $defaultTtl;

    public function __construct(?string $cacheDir = null, ?int $defaultTtl = null)
    {
        $this->cacheDir = $cacheDir ?? MTB_CACHE_DIR;
        $this->defaultTtl = $defaultTtl ?? Config::getInt('CACHE_DURATION_SECONDS', 900);

        if (!is_dir($this->cacheDir)) {
            @mkdir($this->cacheDir, 0750, true);
        }
    }

    /**
     * Lit une entrée du cache.
     * Retourne null si absent, expiré ou corrompu.
     *
     * @return array{value: mixed, created_at: int, expires_at: int}|null
     */
    public function get(string $key): ?array
    {
        $file = $this->fileFor($key);
        if (!is_file($file)) {
            return null;
        }

        $fp = @fopen($file, 'r');
        if ($fp === false) {
            return null;
        }

        if (!flock($fp, LOCK_SH)) {
            fclose($fp);
            return null;
        }

        $content = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        if ($content === false || $content === '') {
            return null;
        }

        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            return null;
        }
        if (!isset($decoded['value'], $decoded['created_at'], $decoded['expires_at'])) {
            return null;
        }

        if ((int)$decoded['expires_at'] <= time()) {
            return null;
        }

        return [
            'value' => $decoded['value'],
            'created_at' => (int)$decoded['created_at'],
            'expires_at' => (int)$decoded['expires_at'],
        ];
    }

    /**
     * Écrit une entrée dans le cache de manière atomique.
     */
    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $ttl = $ttl ?? $this->defaultTtl;
        $file = $this->fileFor($key);
        $now = time();

        $payload = json_encode([
            'value' => $value,
            'created_at' => $now,
            'expires_at' => $now + $ttl,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($payload === false) {
            return false;
        }

        // Écriture atomique : fichier temporaire + rename
        $tmp = $file . '.tmp.' . bin2hex(random_bytes(6));
        $fp = @fopen($tmp, 'wb');
        if ($fp === false) {
            return false;
        }

        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            @unlink($tmp);
            return false;
        }

        $written = fwrite($fp, $payload);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        if ($written === false) {
            @unlink($tmp);
            return false;
        }

        if (!@rename($tmp, $file)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    /**
     * Supprime une entrée.
     */
    public function delete(string $key): bool
    {
        $file = $this->fileFor($key);
        if (is_file($file)) {
            return @unlink($file);
        }
        return true;
    }

    /**
     * Retourne l'âge (en secondes) de l'entrée la plus récente du cache,
     * ou null si le cache est vide.
     */
    public function age(string $key): ?int
    {
        $file = $this->fileFor($key);
        if (!is_file($file)) {
            return null;
        }
        $mtime = @filemtime($file);
        if ($mtime === false) {
            return null;
        }
        return max(0, time() - $mtime);
    }

    /**
     * Calcule le chemin de fichier pour une clé.
     */
    private function fileFor(string $key): string
    {
        $hash = hash('sha256', $key);
        return $this->cacheDir . '/' . $hash . '.json';
    }
}