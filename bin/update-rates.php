<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Actualisation des taux de change
 *
 * Usage : php bin/update-rates.php
 *
 * À lancer en ligne de commande ou par tâche planifiée. Récupère les taux
 * auprès de la première source disponible, puis complète l'historique des
 * 90 derniers jours. L'historique existant n'est jamais écrasé.
 *
 * Codes de sortie : 0 succès (ou taux déjà récents), 1 échec, 2 déjà en cours.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Ce script ne peut être exécuté qu'en ligne de commande.\n");
}

require_once __DIR__ . '/../config/config.php';
require_once MTB_APP . '/functions.php';

try {
    $pdo = Database::pdo();
    $service = new ExchangeRateService($pdo, new CacheService(), new CurrencyService($pdo));
    $result = $service->refresh(60, ExchangeRateService::PERIODS['90d'] + 1);
} catch (Throwable $e) {
    appLog('update-rates', 'error', $e->getMessage());
    fwrite(STDERR, '[ERREUR] ' . $e->getMessage() . "\n");
    exit(1);
}

echo '[' . date('Y-m-d H:i:s') . '] ' . match ($result['status']) {
    'updated' => "{$result['updated']} taux enregistrés depuis {$result['source']}.",
    'skipped' => 'Taux récupérés il y a moins de 60 secondes : aucun nouvel appel.',
    'busy' => 'Une autre actualisation est déjà en cours.',
    default => 'Aucune source disponible. Voir storage/logs/update-rates.log.',
} . "\n";
echo "Journées historiques ajoutées : {$result['history_days']}\n";

exit(match ($result['status']) {
    'updated', 'skipped' => 0,
    'busy' => 2,
    default => 1,
});
