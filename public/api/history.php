<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Endpoint : conversions récentes de l'identifiant client courant
 * GET /api/history.php?limit=20
 */

require_once __DIR__ . '/../../config/config.php';
require_once MTB_APP . '/functions.php';

runEndpoint('history', static function (): never {
    requireMethod('GET');
    requireRateLimit('history', Config::getInt('RATE_LIMIT_GLOBAL_PER_MINUTE', 120));

    $currencies = new CurrencyService(Database::pdo());
    if ($currencies->setting('history_enabled', '1') !== '1') {
        jsonSuccess(['history' => [], 'enabled' => false]);
    }

    $limit = filter_var($_GET['limit'] ?? 20, FILTER_VALIDATE_INT, [
        'options' => ['default' => 20, 'min_range' => 1, 'max_range' => 100],
    ]);

    jsonSuccess([
        'history' => $currencies->conversionHistory(getClientTokenHash(), $limit),
        'enabled' => true,
    ]);
});
