<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Service des taux de change
 * Récupération auprès des fournisseurs, synchronisation des devises,
 * historisation des observations et lecture des taux les plus récents.
 *
 * Convention : tous les taux sont stockés en base USD (1 USD = rate × devise).
 */
final class ExchangeRateService
{
    /** Devise de base commune à tous les fournisseurs pris en charge. */
    public const PIVOT = 'USD';

    /** Périodes de graphique, en jours. */
    public const PERIODS = ['24h' => 1, '7d' => 7, '30d' => 30, '90d' => 90];

    /** Une courbe n'est proposée qu'à partir de ce nombre d'observations. */
    private const MIN_CHART_POINTS = 3;

    private const HISTORY_PROVIDER = 'currency_api';
    private const SNAPSHOT_KEY = 'rates:latest';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CacheService $cache,
        private readonly CurrencyService $currencies
    ) {}

    // ============================================================
    // ACTUALISATION
    // ============================================================

    /**
     * Actualise les taux en essayant chaque source active par ordre de priorité.
     *
     * @param int $minInterval    Délai minimal (s) depuis la dernière récupération réussie
     * @param int $maxHistoryDays Nombre maximal de journées historiques à compléter
     * @return array{status: string, updated: int, source: ?string, history_days: int}
     *         status : updated | skipped | busy | failed
     */
    public function refresh(int $minInterval, int $maxHistoryDays): array
    {
        $result = ['status' => 'failed', 'updated' => 0, 'source' => null, 'history_days' => 0];

        $lock = @fopen(MTB_CACHE_DIR . '/update-rates.lock', 'c+');
        if ($lock === false) {
            throw new RuntimeException("Impossible d'ouvrir le fichier de verrou.");
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);
            $result['status'] = 'busy';
            return $result;
        }

        try {
            if ($this->secondsSinceLastSuccess() < $minInterval) {
                $result['status'] = 'skipped';
            } else {
                foreach ($this->activeSources() as $source) {
                    $updated = $this->refreshFromSource($source);
                    if ($updated > 0) {
                        $result['status'] = 'updated';
                        $result['updated'] = $updated;
                        $result['source'] = $source['name'];
                        break;
                    }
                }
                $this->cache->delete(self::SNAPSHOT_KEY);
            }

            // Inutile de rechercher des journées manquantes si rien n'a été publié depuis
            if ($result['status'] !== 'skipped') {
                $result['history_days'] = $this->completeHistory($maxHistoryDays);
                $this->currencies->purgeConversions(max(1, Config::getInt('HISTORY_RETENTION_DAYS', 90)));
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $result;
    }

    /**
     * Interroge une source et enregistre ses taux.
     * Retourne le nombre de taux enregistrés, 0 en cas d'échec (journalisé).
     *
     * @param array<string, string> $source
     */
    private function refreshFromSource(array $source): int
    {
        $startedAt = date('Y-m-d H:i:s');

        try {
            $data = $this->fetchLatest($source);
            if (count($data['rates']) < 2 || !isset($data['rates']['XOF'])) {
                throw new RuntimeException('Réponse incomplète : XOF absent.');
            }

            $this->pdo->beginTransaction();
            // Seule la source principale décide des devises proposées : la source de
            // secours contient aussi des cryptomonnaies et des codes hors ISO 4217.
            if ($source['provider_code'] === 'open_er_api') {
                $this->currencies->synchronize(array_keys($data['rates']));
            }
            $updated = $this->storeRates(
                (int)$source['id'],
                $data['rates'],
                $data['published_at'],
                'latest'
            );
            if ($updated === 0) {
                throw new RuntimeException('Aucun taux exploitable dans la réponse.');
            }
            $this->logUpdate((int)$source['id'], 'success', $updated, null, $startedAt);
            $this->pdo->prepare('UPDATE api_sources SET last_success_at = :now WHERE id = :id')
                ->execute([':now' => date('Y-m-d H:i:s'), ':id' => $source['id']]);
            $this->pdo->commit();

            return $updated;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->logUpdate((int)$source['id'], 'failed', 0, truncate($e->getMessage(), 500), $startedAt);
            $this->pdo->prepare('UPDATE api_sources SET last_error_at = :now WHERE id = :id')
                ->execute([':now' => date('Y-m-d H:i:s'), ':id' => $source['id']]);
            appLog('update-rates', 'error', $e->getMessage(), ['source' => $source['provider_code']]);

            return 0;
        }
    }

    /**
     * Complète les journées manquantes de l'historique (90 derniers jours),
     * de la plus récente à la plus ancienne. Retourne le nombre de jours ajoutés.
     */
    private function completeHistory(int $maxDays): int
    {
        $source = null;
        foreach ($this->activeSources() as $candidate) {
            if ($candidate['provider_code'] === self::HISTORY_PROVIDER) {
                $source = $candidate;
            }
        }
        if ($source === null || $maxDays < 1) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT provider_published_at FROM exchange_rates
             WHERE source_id = :source AND observation_type = 'historical'"
        );
        $stmt->execute([':source' => $source['id']]);
        $known = array_flip($stmt->fetchAll(PDO::FETCH_COLUMN));

        $missing = [];
        $utc = new DateTimeZone('UTC');
        for ($i = 0; $i <= self::PERIODS['90d'] && count($missing) < $maxDays; $i++) {
            $day = (new DateTimeImmutable('today', $utc))->modify("-{$i} days")->format('Y-m-d');
            if (!isset($known[$this->utcDayToLocal($day)])) {
                $missing[] = $day;
            }
        }

        $added = 0;
        foreach (array_chunk($missing, 10) as $days) {
            $urls = [];
            foreach ($days as $day) {
                $urls[$day] = $this->datedUrl($source['base_url'], $day);
            }
            $bodies = $this->download($urls);

            // Miroir officiel pour les journées que le CDN n'a pas renvoyées
            $retry = [];
            foreach ($days as $day) {
                if ($bodies[$day] === null) {
                    $retry[$day] = $this->mirrorUrl($day);
                }
            }
            $bodies = array_replace($bodies, $this->download($retry));

            foreach ($bodies as $day => $body) {
                if ($body === null) {
                    continue;
                }
                try {
                    $data = $this->parseCurrencyApi($body);
                    // Une journée n'est enregistrée que si le fournisseur confirme sa date
                    if ($data['published_at'] !== $this->utcDayToLocal((string)$day)) {
                        continue;
                    }
                    $this->pdo->beginTransaction();
                    $this->storeRates((int)$source['id'], $data['rates'], $data['published_at'], 'historical');
                    $this->pdo->commit();
                    $added++;
                } catch (Throwable $e) {
                    if ($this->pdo->inTransaction()) {
                        $this->pdo->rollBack();
                    }
                    appLog('update-rates', 'warn', 'Historique ' . $day . ' : ' . $e->getMessage());
                }
            }
        }

        return $added;
    }

    /**
     * @param array<string, string> $rates Taux USD → devise
     */
    private function storeRates(int $sourceId, array $rates, ?string $publishedAt, string $type): int
    {
        $ids = $this->pdo->query('SELECT code, id FROM currencies WHERE is_active = 1')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!isset($ids[self::PIVOT])) {
            throw new RuntimeException('La devise USD est absente de la table currencies.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO exchange_rates
                (source_id, base_currency_id, quote_currency_id, rate,
                 observation_type, provider_published_at, fetched_at)
             VALUES (:source, :base, :quote, :rate, :type, :published, :fetched)'
        );
        $fetchedAt = date('Y-m-d H:i:s');
        $count = 0;

        foreach ($rates as $code => $rate) {
            // Un taux qui deviendrait nul à 14 décimales n'est pas exploitable
            if ($code === self::PIVOT || !isset($ids[$code]) || bccomp($rate, '0', 14) !== 1) {
                continue;
            }
            $stmt->execute([
                ':source' => $sourceId,
                ':base' => $ids[self::PIVOT],
                ':quote' => $ids[$code],
                ':rate' => $rate,
                ':type' => $type,
                ':published' => $publishedAt,
                ':fetched' => $fetchedAt,
            ]);
            $count++;
        }

        return $count;
    }

    private function logUpdate(int $sourceId, string $status, int $updated, ?string $error, string $startedAt): void
    {
        $this->pdo->prepare(
            'INSERT INTO rate_update_logs
                (source_id, status, currencies_updated, error_message, started_at, completed_at)
             VALUES (:source, :status, :updated, :error, :started, :completed)'
        )->execute([
            ':source' => $sourceId,
            ':status' => $status,
            ':updated' => $updated,
            ':error' => $error,
            ':started' => $startedAt,
            ':completed' => date('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<array<string, string>> */
    private function activeSources(): array
    {
        return $this->pdo->query(
            'SELECT id, name, provider_code, base_url FROM api_sources
             WHERE is_active = 1 ORDER BY priority ASC, id ASC'
        )->fetchAll();
    }

    private function secondsSinceLastSuccess(): int
    {
        $last = $this->pdo->query(
            'SELECT MAX(last_success_at) FROM api_sources WHERE is_active = 1'
        )->fetchColumn();

        return is_string($last) ? max(0, time() - (int)strtotime($last)) : PHP_INT_MAX;
    }

    // ============================================================
    // FOURNISSEURS
    // ============================================================

    /**
     * @param array<string, string> $source
     * @return array{rates: array<string, string>, published_at: ?string}
     */
    private function fetchLatest(array $source): array
    {
        $base = rtrim($source['base_url'], '/');

        switch ($source['provider_code']) {
            case 'open_er_api':
                $body = $this->download(['r' => $base . '/v6/latest/' . self::PIVOT])['r'];
                return $this->parseOpenErApi($body ?? throw new RuntimeException('Fournisseur injoignable.'));

            case 'currency_api':
                $body = $this->download(['r' => $this->datedUrl($base, 'latest')])['r']
                    ?? $this->download(['r' => $this->mirrorUrl('latest')])['r'];
                return $this->parseCurrencyApi($body ?? throw new RuntimeException('Fournisseur injoignable.'));

            default:
                throw new RuntimeException('Fournisseur non pris en charge : ' . $source['provider_code']);
        }
    }

    /** @return array{rates: array<string, string>, published_at: ?string} */
    private function parseOpenErApi(string $body): array
    {
        $data = $this->decodeExact($body);
        if (($data['result'] ?? '') !== 'success' || ($data['base_code'] ?? '') !== self::PIVOT) {
            throw new RuntimeException('Le fournisseur a renvoyé une réponse invalide.');
        }
        $published = $data['time_last_update_unix'] ?? null;

        return [
            'rates' => $this->cleanRates($data['rates'] ?? null),
            'published_at' => is_numeric($published) ? date('Y-m-d H:i:s', (int)$published) : null,
        ];
    }

    /** @return array{rates: array<string, string>, published_at: ?string} */
    private function parseCurrencyApi(string $body): array
    {
        $data = $this->decodeExact($body);
        $day = $data['date'] ?? null;
        if (!is_string($day) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            throw new RuntimeException('Date de publication absente ou invalide.');
        }

        return [
            'rates' => $this->cleanRates($data['usd'] ?? null),
            'published_at' => $this->utcDayToLocal($day),
        ];
    }

    /**
     * Décode le JSON en conservant les nombres sous forme de chaînes,
     * pour ne jamais faire transiter un taux par un flottant binaire.
     *
     * @return array<string, mixed>
     */
    private function decodeExact(string $body): array
    {
        $quoted = preg_replace('/:\s*(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)(?=\s*[,}])/', ':"$1"', $body);
        $data = json_decode($quoted ?? '', true);
        if (!is_array($data)) {
            throw new RuntimeException('Réponse JSON invalide.');
        }
        return $data;
    }

    /** @return array<string, string> */
    private function cleanRates(mixed $rates): array
    {
        if (!is_array($rates)) {
            throw new RuntimeException('Liste des taux absente ou invalide.');
        }
        $clean = [];
        foreach ($rates as $code => $value) {
            $code = strtoupper((string)$code);
            $decimal = is_string($value) ? normalizeDecimal($value) : null;
            if ($decimal !== null && isValidCurrencyCode($code)) {
                $clean[$code] = $decimal;
            }
        }
        return $clean;
    }

    private function datedUrl(string $baseUrl, string $day): string
    {
        return rtrim($baseUrl, '/') . '@' . $day . '/v1/currencies/usd.min.json';
    }

    private function mirrorUrl(string $day): string
    {
        return "https://{$day}.currency-api.pages.dev/v1/currencies/usd.min.json";
    }

    /** Minuit UTC du jour donné, exprimé dans le fuseau de l'application. */
    private function utcDayToLocal(string $day): string
    {
        return date('Y-m-d H:i:s', (int)strtotime($day . ' 00:00:00 UTC'));
    }

    /**
     * Télécharge plusieurs URL en parallèle, ou l'une après l'autre chez les
     * hébergeurs mutualisés qui désactivent curl_multi_exec.
     *
     * @param array<string, string> $urls
     * @return array<string, ?string> Corps de réponse, ou null si l'appel a échoué
     */
    private function download(array $urls): array
    {
        if ($urls === []) {
            return [];
        }
        $parallel = function_exists('curl_multi_init') && function_exists('curl_multi_exec');
        $multi = $parallel ? curl_multi_init() : null;
        $handles = [];
        foreach ($urls as $key => $url) {
            $handle = curl_init($url);
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'MTB-Currency/1.0',
            ]);
            if ($multi !== null) {
                curl_multi_add_handle($multi, $handle);
            }
            $handles[$key] = $handle;
        }

        if ($multi === null) {
            $bodies = [];
            foreach ($handles as $key => $handle) {
                $body = curl_exec($handle);
                $ok = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
                $bodies[$key] = $ok && is_string($body) && $body !== '' ? $body : null;
            }
            return $bodies;
        }

        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);

        $bodies = [];
        foreach ($handles as $key => $handle) {
            $ok = curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200;
            $body = curl_multi_getcontent($handle);
            $bodies[$key] = $ok && is_string($body) && $body !== '' ? $body : null;
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);

        return $bodies;
    }

    // ============================================================
    // LECTURE
    // ============================================================

    /**
     * Dernier relevé complet, issu d'une seule source et d'un seul appel,
     * afin que les taux croisés soient cohérents entre eux.
     *
     * @return array{source_id: int, source_name: string, source_code: string,
     *               fetched_at: string, published_at: ?string, rates: array<string, string>}|null
     */
    public function latestSnapshot(): ?array
    {
        $cached = $this->cache->get(self::SNAPSHOT_KEY);
        if ($cached !== null && is_array($cached['value'])) {
            return $cached['value'];
        }

        $head = $this->pdo->query(
            "SELECT er.source_id, er.fetched_at, er.provider_published_at, s.name, s.provider_code
             FROM exchange_rates er
             JOIN api_sources s ON s.id = er.source_id
             WHERE er.observation_type = 'latest' AND s.is_active = 1
             ORDER BY er.fetched_at DESC, er.id DESC
             LIMIT 1"
        )->fetch();
        if (!$head) {
            return null;
        }

        $stmt = $this->pdo->prepare(
            "SELECT cq.code, er.rate
             FROM exchange_rates er
             JOIN currencies cb ON cb.id = er.base_currency_id AND cb.code = 'USD'
             JOIN currencies cq ON cq.id = er.quote_currency_id AND cq.is_active = 1
             WHERE er.observation_type = 'latest'
               AND er.source_id = :source AND er.fetched_at = :fetched"
        );
        $stmt->execute([':source' => $head['source_id'], ':fetched' => $head['fetched_at']]);

        $snapshot = [
            'source_id' => (int)$head['source_id'],
            'source_name' => $head['name'],
            'source_code' => $head['provider_code'],
            'fetched_at' => $head['fetched_at'],
            'published_at' => $head['provider_published_at'],
            'rates' => [self::PIVOT => '1'] + $stmt->fetchAll(PDO::FETCH_KEY_PAIR),
        ];
        $this->cache->set(self::SNAPSHOT_KEY, $snapshot);

        return $snapshot;
    }

    /**
     * Évolution réelle d'une paire. Les points proviennent d'une source unique :
     * mélanger deux fournisseurs créerait des variations artificielles.
     *
     * @return array{points: list<array{date: string, rate: string}>, periods: list<string>,
     *               period: ?string, change_percent: ?string, source: ?string}
     */
    public function pairHistory(string $from, string $to, string $period): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT er.provider_published_at AS day, cq.code, er.rate, s.name
             FROM exchange_rates er
             JOIN api_sources s ON s.id = er.source_id AND s.provider_code = :provider AND s.is_active = 1
             JOIN currencies cb ON cb.id = er.base_currency_id AND cb.code = 'USD'
             JOIN currencies cq ON cq.id = er.quote_currency_id
             WHERE er.observation_type = 'historical'
               AND cq.code IN (:from, :to)
               AND er.provider_published_at >= :since
             ORDER BY er.provider_published_at ASC, er.id ASC"
        );
        $stmt->execute([
            ':provider' => self::HISTORY_PROVIDER,
            ':from' => $from,
            ':to' => $to,
            ':since' => date('Y-m-d H:i:s', time() - (self::PERIODS['90d'] + 1) * 86400),
        ]);

        $days = [];
        $sourceName = null;
        foreach ($stmt as $row) {
            $days[$row['day']][$row['code']] = $row['rate'];
            $sourceName = $row['name'];
        }

        $all = [];
        foreach ($days as $day => $rates) {
            $rates[self::PIVOT] = '1';
            if (isset($rates[$from], $rates[$to])) {
                $all[] = [
                    'ts' => (int)strtotime((string)$day),
                    'date' => toIsoDate((string)$day),
                    'rate' => $this->currencies->crossRate($rates[$from], $rates[$to]),
                ];
            }
        }

        $byPeriod = [];
        $end = $all === [] ? 0 : $all[count($all) - 1]['ts'];
        foreach (self::PERIODS as $name => $length) {
            $slice = array_values(array_filter($all, static fn(array $p): bool => $p['ts'] >= $end - $length * 86400));
            // La période doit être réellement couverte, à un quart de sa durée près
            $covered = $slice !== [] && $end - $slice[0]['ts'] >= $length * 86400 * 0.75;
            if ($covered && count($slice) >= self::MIN_CHART_POINTS) {
                $byPeriod[$name] = $slice;
            }
        }

        $selected = isset($byPeriod[$period]) ? $period : array_key_first($byPeriod);
        $points = $selected === null ? [] : $byPeriod[$selected];
        $change = null;
        if ($points !== []) {
            $first = $points[0]['rate'];
            $last = $points[count($points) - 1]['rate'];
            if (bccomp($first, '0', 14) === 1) {
                $change = roundDecimal(bcmul(bcdiv(bcsub($last, $first, 14), $first, 12), '100', 12), 2);
            }
        }

        return [
            'points' => array_map(static fn(array $p): array => ['date' => $p['date'], 'rate' => $p['rate']], $points),
            'periods' => array_keys($byPeriod),
            'period' => $selected,
            'change_percent' => $change,
            'source' => $sourceName,
        ];
    }
}
