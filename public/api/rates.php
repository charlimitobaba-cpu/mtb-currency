<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Endpoint : taux de change réels
 *
 * GET  /api/rates.php?base=XOF[&quotes=USD,EUR]
 *      Derniers taux enregistrés, dans les deux sens.
 * GET  /api/rates.php?history=XOF-EUR&period=30d
 *      Évolution réelle d'une paire (24h, 7d, 30d, 90d).
 * POST /api/rates.php
 *      Demande une actualisation auprès du fournisseur (espacée côté serveur).
 */

require_once __DIR__ . '/../../config/config.php';
require_once MTB_APP . '/functions.php';

runEndpoint('rates', static function (): never {
    $method = requireMethod('GET', 'POST');
    $pdo = Database::pdo();
    $currencies = new CurrencyService($pdo);
    $service = new ExchangeRateService($pdo, new CacheService(), $currencies);

    // --- Actualisation ---
    if ($method === 'POST') {
        requireCsrfToken();
        requireRateLimit('refresh', 10);
        // Désactivée chez certains hébergeurs mutualisés
        if (function_exists('set_time_limit')) {
            set_time_limit(90);
        }

        $result = $service->refresh(max(60, Config::getInt('RATE_REFRESH_MIN_SECONDS', 3600)), 5);
        $snapshot = $service->latestSnapshot();
        if ($snapshot === null) {
            jsonError('Le fournisseur de taux est injoignable.', 503, 'provider_unavailable');
        }
        jsonSuccess(['refresh' => $result['status']] + snapshotInfo($snapshot));
    }

    requireRateLimit('rates', Config::getInt('RATE_LIMIT_GLOBAL_PER_MINUTE', 120));

    // --- Historique d'une paire ---
    if (isset($_GET['history'])) {
        $pair = is_string($_GET['history']) ? explode('-', $_GET['history']) : [];
        $from = requireCurrencyCode($pair[0] ?? null);
        $to = requireCurrencyCode($pair[1] ?? null);
        $period = $_GET['period'] ?? '30d';
        if (!is_string($period) || !isset(ExchangeRateService::PERIODS[$period])) {
            jsonError('Période invalide.', 400, 'invalid_period');
        }
        jsonSuccess(['from' => $from, 'to' => $to] + $service->pairHistory($from, $to, $period));
    }

    // --- Derniers taux ---
    $base = requireCurrencyCode($_GET['base'] ?? 'XOF');
    $snapshot = $service->latestSnapshot();
    if ($snapshot === null || !isset($snapshot['rates'][$base])) {
        jsonError('Taux indisponibles pour cette devise.', 503, 'rate_unavailable');
    }

    $quotes = array_keys($snapshot['rates']);
    if (isset($_GET['quotes']) && is_string($_GET['quotes'])) {
        $quotes = array_filter(
            array_unique(array_map(static fn(string $c): string => strtoupper(trim($c)), explode(',', $_GET['quotes']))),
            'isValidCurrencyCode'
        );
    }

    $rates = [];
    foreach ($quotes as $quote) {
        if ($quote === $base) {
            continue;
        }
        $value = $snapshot['rates'][$quote] ?? null;
        $rates[$quote] = $value === null ? ['available' => false] : [
            'available' => true,
            'rate' => $currencies->crossRate($snapshot['rates'][$base], $value),
            'inverse_rate' => $currencies->crossRate($value, $snapshot['rates'][$base]),
        ];
    }

    jsonSuccess(['base' => $base, 'rates' => $rates] + snapshotInfo($snapshot));
});
