<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Endpoint : conversion de devises
 * POST /api/convert.php
 *
 * Corps JSON : { "amount": "10000", "from": "XOF", "to": "EUR", "record": true }
 * « record » (facultatif, vrai par défaut) : enregistrer dans l'activité récente.
 */

require_once __DIR__ . '/../../config/config.php';
require_once MTB_APP . '/functions.php';

runEndpoint('convert', static function (): never {
    requireMethod('POST');
    requireCsrfToken();
    requireRateLimit('convert', Config::getInt('RATE_LIMIT_CONVERT_PER_MINUTE', 30));

    $body = readJsonBody();
    $from = requireCurrencyCode($body['from'] ?? null);
    $to = requireCurrencyCode($body['to'] ?? null);

    $amount = $body['amount'] ?? null;
    if (!is_string($amount) || !isValidAmount($amount)) {
        jsonError('Montant invalide.', 400, 'invalid_amount');
    }
    $amount = normalizeDecimal(trim($amount)) ?? '0';

    $pdo = Database::pdo();
    $currencies = new CurrencyService($pdo);
    $fromCurrency = $currencies->find($from);
    $toCurrency = $currencies->find($to);
    if ($fromCurrency === null || $toCurrency === null) {
        jsonError('Devise inconnue ou inactive.', 404, 'unknown_currency');
    }

    $snapshot = (new ExchangeRateService($pdo, new CacheService(), $currencies))->latestSnapshot();
    $rates = $snapshot['rates'] ?? [];
    if ($snapshot === null || !isset($rates[$from], $rates[$to])) {
        jsonError("Taux indisponible pour la paire {$from} → {$to}.", 503, 'rate_unavailable');
    }

    $rate = $currencies->crossRate($rates[$from], $rates[$to]);
    $converted = $currencies->convert($amount, $rates[$from], $rates[$to], $toCurrency['decimal_places']);

    // Un échec d'enregistrement ne doit pas empêcher d'afficher la conversion
    if (($body['record'] ?? true) !== false && $currencies->setting('history_enabled', '1') === '1') {
        try {
            $currencies->recordConversion(
                getClientTokenHash(), $from, $to, $amount, $rate, $converted, $snapshot['source_id']
            );
        } catch (Throwable $e) {
            appLog('api', 'warn', 'convert history: ' . $e->getMessage());
        }
    }

    jsonSuccess([
        'conversion' => [
            'from' => $from,
            'to' => $to,
            'amount' => $amount,
            'converted' => $converted,
            'rate' => $rate,
            'crossed_rate' => $from !== $to && $from !== 'USD' && $to !== 'USD',
            'currency' => ['from' => $fromCurrency, 'to' => $toCurrency],
        ] + snapshotInfo($snapshot),
    ]);
});
