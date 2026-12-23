<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Endpoint : liste des devises disponibles
 * GET /api/currencies.php
 */

require_once __DIR__ . '/../../config/config.php';
require_once MTB_APP . '/functions.php';

runEndpoint('currencies', static function (): never {
    requireMethod('GET');
    requireRateLimit('currencies', Config::getInt('RATE_LIMIT_GLOBAL_PER_MINUTE', 120));

    jsonSuccess(['currencies' => (new CurrencyService(Database::pdo()))->all()]);
});
