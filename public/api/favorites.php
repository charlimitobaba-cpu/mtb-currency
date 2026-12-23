<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Endpoint : devises favorites de l'identifiant client courant
 *
 * GET    /api/favorites.php                     liste
 * POST   /api/favorites.php  {"currency_code"}  ajout
 * DELETE /api/favorites.php?currency_code=USD   retrait
 */

require_once __DIR__ . '/../../config/config.php';
require_once MTB_APP . '/functions.php';

runEndpoint('favorites', static function (): never {
    $method = requireMethod('GET', 'POST', 'DELETE');

    $currencies = new CurrencyService(Database::pdo());
    $enabled = $currencies->setting('favorites_enabled', '1') === '1';
    $client = getClientTokenHash();

    if ($method === 'GET') {
        requireRateLimit('favorites', Config::getInt('RATE_LIMIT_GLOBAL_PER_MINUTE', 120));
        jsonSuccess(['favorites' => $enabled ? $currencies->favorites($client) : [], 'enabled' => $enabled]);
    }

    requireCsrfToken();
    requireRateLimit('favorites_write', 30);
    if (!$enabled) {
        jsonError('Les favoris sont désactivés.', 403, 'favorites_disabled');
    }

    if ($method === 'DELETE') {
        $code = requireCurrencyCode($_GET['currency_code'] ?? null);
        jsonSuccess(['removed' => $code, 'was_present' => $currencies->removeFavorite($client, $code)]);
    }

    $code = requireCurrencyCode(readJsonBody()['currency_code'] ?? null);
    if ($currencies->find($code) === null) {
        jsonError('Devise inconnue ou inactive.', 404, 'unknown_currency');
    }
    $codes = array_column($currencies->favorites($client), 'code');
    if (!in_array($code, $codes, true) && count($codes) >= CurrencyService::MAX_FAVORITES) {
        jsonError('Limite de ' . CurrencyService::MAX_FAVORITES . ' devises suivies atteinte.', 400, 'favorites_limit');
    }

    $added = $currencies->addFavorite($client, $code);
    jsonSuccess(['added' => $code, 'already_exists' => !$added], $added ? 201 : 200);
});
