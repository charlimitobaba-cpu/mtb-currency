<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Interface principale
 * Page unique contenant toutes les sections.
 */

require_once __DIR__ . '/../config/config.php';
require_once MTB_APP . '/functions.php';

$nonce = base64_encode(random_bytes(16));
sendSecurityHeaders($nonce);

// Initialise aussi l'identifiant client (cookie HttpOnly) avant tout rendu
$csrfToken = getCsrfToken();

// La page s'affiche même si la base est arrêtée : app.js signale l'indisponibilité
$defaultCurrency = 'XOF';
$defaultTheme = 'dark';
try {
    $settings = new CurrencyService(Database::pdo());
    $defaultCurrency = $settings->setting('default_currency', $defaultCurrency);
    $defaultTheme = $settings->setting('default_theme', $defaultTheme) === 'light' ? 'light' : 'dark';
} catch (Throwable $e) {
    appLog('app', 'error', 'index: ' . $e->getMessage());
}

/** URL d'un fichier statique, renouvelée à chaque modification du fichier. */
$asset = static fn(string $path): string => $path . '?v=' . (int)@filemtime(__DIR__ . '/' . $path);

$appName = Config::get('APP_NAME', 'MTB CURRENCY') ?? 'MTB CURRENCY';
$currentYear = date('Y');
$retentionDays = max(1, Config::getInt('HISTORY_RETENTION_DAYS', 90));
$publisher = array_filter([
    'Éditeur' => Config::get('SITE_PUBLISHER'),
    'Contact' => Config::get('SITE_CONTACT'),
    'Hébergeur' => Config::get('SITE_HOST'),
]);
?>
<!DOCTYPE html>
<html lang="fr" data-theme="<?= e($defaultTheme) ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="description" content="MTB CURRENCY — Convertisseur de devises professionnel pour le Franc CFA BCEAO (XOF) et les principales devises internationales.">
    <meta name="color-scheme" content="dark light">
    <meta name="theme-color" content="#090D12">
    <meta name="csrf-token" content="<?= e($csrfToken) ?>">
    <title><?= e($appName) ?> — Convertisseur de devises</title>

    <link rel="icon" href="favicon.ico" sizes="32x32">
    <link rel="icon" href="assets/images/favicon/favicon.svg" type="image/svg+xml">
    <link rel="manifest" href="manifest.webmanifest" crossorigin="use-credentials">
    <link rel="apple-touch-icon" href="assets/images/favicon/apple-touch-icon.png">
    <link rel="stylesheet" href="<?= e($asset('assets/css/style.css')) ?>">
    <link rel="stylesheet" href="<?= e($asset('assets/motion/motion.css')) ?>">

    <script nonce="<?= e($nonce) ?>">
        // Anti-flash : appliquer le thème mémorisé avant le premier paint
        (function () {
            try {
                var saved = localStorage.getItem('mtb_theme');
                if (saved === 'light' || saved === 'dark') {
                    document.documentElement.setAttribute('data-theme', saved);
                    if (saved === 'light') {
                        document.querySelector('meta[name="theme-color"]').content = '#F4F7F5';
                    }
                }
            } catch (e) { /* silencieux */ }
        })();
    </script>
</head>
<body data-default-currency="<?= e($defaultCurrency) ?>">

<noscript>
    <p class="noscript">Activez JavaScript dans votre navigateur pour utiliser le convertisseur.</p>
</noscript>

<a class="skip-link" href="#main">Aller au contenu principal</a>

<!-- ============================================================
     BARRE DE NAVIGATION
     ============================================================ -->
<header class="site-header">
    <div class="container header-inner">

        <a class="brand" href="#top" aria-label="MTB Currency — Accueil">
            <svg class="brand-logo" width="32" height="32" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
                <!-- Logo géométrique : M stylisé en deux chevrons croisés -->
                <path d="M4 26 L4 6 L10 6 L16 16 L22 6 L28 6 L28 26 L23 26 L23 14 L16 24 L9 14 L9 26 Z"
                      fill="currentColor"/>
                <circle cx="16" cy="27" r="1.6" fill="var(--color-accent)"/>
            </svg>
            <span class="brand-text">
                <span class="brand-mtb">MTB</span><span class="brand-dot">.</span><span class="brand-currency">CURRENCY</span>
            </span>
        </a>

        <nav class="nav-primary" aria-label="Navigation principale">
            <ul class="nav-list">
                <li><a class="nav-link" href="#converter" data-nav="converter">Convertisseur</a></li>
                <li><a class="nav-link" href="#activity" data-nav="activity">Historique</a></li>
                <li><a class="nav-link" href="#markets" data-nav="markets">Marchés</a></li>
            </ul>
        </nav>

        <div class="header-actions">
            <!-- Indicateur de disponibilité des données -->
            <span class="data-status" id="dataStatus" data-state="loading" role="status" aria-live="polite">
                <span class="data-status-dot" aria-hidden="true"></span>
                <span class="data-status-label" id="dataStatusLabel">Chargement…</span>
            </span>

            <!-- Bouton de thème -->
            <button type="button" class="icon-btn theme-toggle" id="themeToggle"
                    aria-label="Basculer le thème clair/sombre" title="Thème clair/sombre">
                <svg class="icon icon-sun" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <circle cx="12" cy="12" r="4" fill="none" stroke="currentColor" stroke-width="1.8"/>
                    <path d="M12 2v3M12 19v3M2 12h3M19 12h3M4.9 4.9l2.1 2.1M17 17l2.1 2.1M4.9 19.1L7 17M17 7l2.1-2.1"
                          stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
                </svg>
                <svg class="icon icon-moon" width="18" height="18" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M20 15.5A8 8 0 0 1 8.5 4 8 8 0 1 0 20 15.5Z"
                          fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"/>
                </svg>
            </button>
        </div>

    </div>
</header>

<!-- Navigation compacte (mobile) -->
<nav class="nav-mobile" aria-label="Navigation mobile">
    <a class="nav-mobile-link" href="#converter" data-nav="converter">
        <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M7 10L3 6l4-4M3 6h14M17 14l4 4-4 4M21 18H7"/></svg>
        <span>Convertisseur</span>
    </a>
    <a class="nav-mobile-link" href="#activity" data-nav="activity">
        <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 3-6.7L3 8M3 3v5h5M12 7v5l3 2"/></svg>
        <span>Historique</span>
    </a>
    <a class="nav-mobile-link" href="#markets" data-nav="markets">
        <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true"><path d="M3 17l6-6 4 4 8-9M15 6h6v6"/></svg>
        <span>Marchés</span>
    </a>
</nav>

<main id="main">

<!-- ============================================================
     SECTION ACCUEIL
     ============================================================ -->
<div class="stage">
<section class="hero" id="top" aria-labelledby="hero-title">
    <div class="container hero-inner">

        <div class="hero-content">
            <p class="hero-eyebrow">FINANCE INTERNATIONALE, SIMPLIFIÉE</p>
            <h1 class="hero-title" id="hero-title">
                <span class="hero-line"><span>Le monde, à</span></span>
                <span class="hero-line accent"><span>votre taux.</span></span>
            </h1>
            <p class="hero-description">
                Convertissez vos devises en toute simplicité, avec des taux transparents
                et des données fiables.
            </p>
        </div>

        <div class="hero-visual" aria-hidden="true">
            <div class="orb">
                <div class="orb-halo"></div>
                <div class="orb-sphere">
                    <svg viewBox="0 0 400 400" class="orb-svg" focusable="false">
                        <defs>
                            <radialGradient id="orbCore" cx="38%" cy="30%" r="75%">
                                <stop class="orb-stop-1" offset="0%"/>
                                <stop class="orb-stop-2" offset="50%"/>
                                <stop class="orb-stop-3" offset="100%"/>
                            </radialGradient>
                            <radialGradient id="orbGlow" cx="50%" cy="50%" r="50%">
                                <stop offset="70%" stop-color="#C8FF55" stop-opacity="0.38"/>
                                <stop offset="84%" stop-color="#C8FF55" stop-opacity="0.10"/>
                                <stop offset="100%" stop-color="#C8FF55" stop-opacity="0"/>
                            </radialGradient>
                        </defs>

                        <circle cx="200" cy="200" r="190" fill="url(#orbGlow)"/>
                        <circle class="orb-core" cx="200" cy="200" r="140" fill="url(#orbCore)"/>

                        <!-- Globe : tracés calculés par app.js -->
                        <path class="globe-land" id="globeLand"/>
                        <path class="globe-routes" id="globeRoutes"/>
                        <path class="globe-arc" id="globeArc"/>
                        <circle class="globe-packet" id="globePacket" r="3.5" hidden/>
                        <g class="globe-city" id="globeFrom" hidden><circle r="9"/><circle r="3.5"/><text y="-14"></text></g>
                        <g class="globe-city" id="globeTo" hidden><circle r="9"/><circle r="3.5"/><text y="-14"></text></g>

                        <!-- Orbites -->
                        <g class="orb-orbit"><ellipse cx="200" cy="200" rx="170" ry="60"
                                 fill="none" stroke="rgba(200,255,85,0.35)" stroke-width="1"
                                 transform="rotate(-18 200 200)"/></g>
                        <g class="orb-orbit orb-orbit--slow"><ellipse cx="200" cy="200" rx="150" ry="48"
                                 fill="none" stroke="rgba(200,255,85,0.25)" stroke-width="1"
                                 transform="rotate(24 200 200)"/></g>

                        <!-- Particules -->
                        <circle cx="70" cy="180" r="2.5" fill="#C8FF55" opacity="0.9"/>
                        <circle cx="330" cy="220" r="2" fill="#C8FF55" opacity="0.8"/>
                        <circle cx="140" cy="80" r="1.8" fill="#E8FF9A" opacity="0.85"/>
                        <circle cx="290" cy="340" r="2.2" fill="#E8FF9A" opacity="0.7"/>
                    </svg>
                </div>
            </div>
        </div>

    </div>
</section>

<!-- ============================================================
     SECTION CONVERTISSEUR
     ============================================================ -->
<section class="converter-section" id="converter" aria-labelledby="converter-title">
    <div class="container">

        <article class="card converter-card" aria-labelledby="converter-title">

            <header class="card-header">
                <div>
                    <h2 class="card-title" id="converter-title">Convertisseur de devises</h2>
                    <p class="card-subtitle">Des conversions simples, des taux transparents.</p>
                </div>
                <p class="last-update" id="lastUpdate" aria-live="polite">
                    Dernière actualisation : <span id="lastUpdateValue">—</span>
                </p>
            </header>

            <!-- Bloc : Vous envoyez -->
            <div class="converter-block" id="sendBlock">
                <label class="converter-label" for="sendAmount">VOUS ENVOYEZ</label>
                <div class="converter-row">
                    <div class="amount-field">
                        <input
                            type="text"
                            id="sendAmount"
                            class="amount-input"
                            inputmode="decimal"
                            autocomplete="off"
                            spellcheck="false"
                            value="10000"
                            maxlength="32">
                    </div>
                    <button type="button"
                            class="currency-selector"
                            id="sendCurrencyBtn"
                            aria-haspopup="dialog"
                            aria-expanded="false"
                            aria-controls="currencyMenu">
                        <span class="currency-flag" id="sendFlag" aria-hidden="true">—</span>
                        <span class="currency-code" id="sendCode">XOF</span>
                        <svg class="currency-chevron" width="14" height="14" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                            <path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Bouton d'inversion -->
            <div class="converter-swap">
                <button type="button"
                        class="swap-btn"
                        id="swapBtn"
                        aria-label="Inverser les devises source et cible">
                    <svg width="20" height="20" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M7 10l-4-4 4-4M3 6h14M17 14l4 4-4 4M21 18H7"
                              fill="none" stroke="currentColor" stroke-width="1.8"
                              stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </button>
            </div>

            <!-- Bloc : Vous recevez -->
            <div class="converter-block" id="receiveBlock">
                <span class="converter-label">VOUS RECEVEZ</span>
                <div class="converter-row">
                    <div class="amount-field">
                        <output
                            id="receiveAmount"
                            class="amount-input amount-output"
                            for="sendAmount"
                            aria-live="off"
                            aria-label="Montant reçu">—</output>
                    </div>
                    <button type="button"
                            class="currency-selector"
                            id="receiveCurrencyBtn"
                            aria-haspopup="dialog"
                            aria-expanded="false"
                            aria-controls="currencyMenu">
                        <span class="currency-flag" id="receiveFlag" aria-hidden="true">—</span>
                        <span class="currency-code" id="receiveCode">EUR</span>
                        <svg class="currency-chevron" width="14" height="14" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                            <path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2"
                                  stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </button>
                </div>
            </div>

            <!-- Carte de résultat -->
            <div class="result-panel" id="resultPanel" aria-live="polite">
                <div class="result-main">
                    <span class="result-amount" id="resultAmount">—</span>
                    <span class="result-currency" id="resultCurrency"></span>
                </div>
                <p class="result-detail" id="resultDetail">Saisissez un montant pour lancer la conversion.</p>
                <p class="result-source" id="resultSource"></p>
            </div>

            <!-- Actions -->
            <div class="converter-actions">
                <button type="button" class="btn btn-primary" id="refreshBtn">
                    <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <path d="M21 12a9 9 0 1 1-3-6.7L21 8M21 3v5h-5"
                              fill="none" stroke="currentColor" stroke-width="1.8"
                              stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <span>Actualiser la conversion</span>
                </button>

                <button type="button" class="btn btn-secondary" id="copyBtn">
                    <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                        <rect x="9" y="9" width="12" height="12" rx="2"
                              fill="none" stroke="currentColor" stroke-width="1.8"/>
                        <path d="M5 15V5a2 2 0 0 1 2-2h10"
                              fill="none" stroke="currentColor" stroke-width="1.8"
                              stroke-linecap="round"/>
                    </svg>
                    <span>Copier le résultat</span>
                </button>
            </div>

            <!-- Informations sur le taux -->
            <div class="rate-info" id="rateInfo" hidden>
                <p class="rate-info-line" id="rateInfoLine"></p>
                <p class="rate-info-meta" id="rateInfoMeta"></p>
            </div>

        </article>

    </div>
</section>

</div>

<!-- ============================================================
     SECTION MARCHÉS
     ============================================================ -->
<div class="board">
<section class="markets-section" id="markets" aria-labelledby="markets-title">
    <div class="container">

        <article class="card markets-card" aria-labelledby="markets-title">

            <header class="card-header">
                <div>
                    <h2 class="card-title" id="markets-title">Marchés des devises</h2>
                    <p class="card-subtitle">Suivez l'évolution des principales devises.</p>
                </div>

                <div class="markets-controls">
                    <label class="select-label" for="marketPairSelect">Paire</label>
                    <select id="marketPairSelect" class="select">
                        <option value="">Chargement…</option>
                    </select>
                    <div class="period-tabs" role="group" aria-label="Période">
                        <button type="button" class="period-tab" data-period="24h" aria-pressed="false" hidden>24 h</button>
                        <button type="button" class="period-tab" data-period="7d" aria-pressed="false" hidden>7 j</button>
                        <button type="button" class="period-tab" data-period="30d" aria-pressed="false" hidden>30 j</button>
                        <button type="button" class="period-tab" data-period="90d" aria-pressed="false" hidden>90 j</button>
                    </div>
                </div>
            </header>

            <div class="market-summary" id="marketSummary" hidden>
                <p class="market-figures">
                    <span class="market-value" id="marketValue"></span>
                    <span class="market-change" id="marketChange"></span>
                </p>
                <p class="market-meta" id="marketMeta"></p>
            </div>

            <div class="market-chart-wrap" id="marketChartWrap">
                <svg id="marketChart" class="market-chart" role="img"
                     aria-label="Graphique des taux de change"></svg>
                <p class="market-empty" id="marketEmpty" hidden></p>
            </div>

            <p class="market-note">
                Le graphique et le convertisseur n'utilisent pas le même fournisseur de taux :
                un léger écart entre les deux est normal.
            </p>

        </article>

    </div>
</section>

<!-- ============================================================
     SECTION DEVISES SUIVIES
     ============================================================ -->
<section class="watchlist-section" id="watchlist" aria-labelledby="watchlist-title">
    <div class="container">

        <header class="section-header">
            <div>
                <h2 class="section-title" id="watchlist-title">Devises suivies</h2>
                <p class="section-subtitle">Taux réels par rapport au Franc CFA BCEAO.</p>
            </div>
            <button type="button" class="btn btn-secondary" id="watchlistAdd"
                    aria-haspopup="dialog" aria-expanded="false" aria-controls="currencyMenu">
                <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                </svg>
                <span>Suivre une devise</span>
            </button>
        </header>

        <div class="watchlist-grid" id="watchlistGrid">
            <!-- Les cartes sont injectées dynamiquement par app.js -->
        </div>

        <p class="watchlist-empty" id="watchlistEmpty" hidden>
            Aucune devise suivie pour le moment.
        </p>

    </div>
</section>

<!-- ============================================================
     SECTION ACTIVITÉ RÉCENTE
     ============================================================ -->
<section class="activity-section" id="activity" aria-labelledby="activity-title">
    <div class="container">

        <article class="card activity-card" aria-labelledby="activity-title">

            <header class="card-header">
                <div>
                    <h2 class="card-title" id="activity-title">Activité récente</h2>
                    <p class="card-subtitle">Vos dernières conversions.</p>
                </div>
            </header>

            <div class="activity-list-wrap" tabindex="0" role="region" aria-label="Liste des conversions récentes">
                <ul class="activity-list" id="activityList">
                    <!-- Entrées injectées par app.js -->
                </ul>
                <p class="activity-empty" id="activityEmpty" hidden>
                    Vos conversions récentes apparaîtront ici.
                </p>
            </div>

        </article>

    </div>
</section>

</div>

</main>

<!-- ============================================================
     PIED DE PAGE
     ============================================================ -->
<footer class="site-footer">
    <div class="container footer-inner">

        <div class="footer-brand">
            <svg class="brand-logo" width="24" height="24" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
                <path d="M4 26 L4 6 L10 6 L16 16 L22 6 L28 6 L28 26 L23 26 L23 14 L16 24 L9 14 L9 26 Z"
                      fill="currentColor"/>
                <circle cx="16" cy="27" r="1.6" fill="var(--color-accent)"/>
            </svg>
            <span class="footer-brand-text">
                <span class="brand-mtb">MTB</span><span class="brand-dot">.</span><span class="brand-currency">CURRENCY</span>
            </span>
        </div>

        <p class="footer-tagline">Convertissez en toute simplicité.</p>

        <p class="footer-meta">
            Taux : <a href="https://www.exchangerate-api.com" target="_blank" rel="noopener">Rates By Exchange Rate API</a>.
            Historique et source de secours : <a href="https://github.com/fawazahmed0/exchange-api" target="_blank" rel="noopener">Currency API</a>.
            Les taux sont publiés une fois par jour, à titre indicatif, et peuvent différer de ceux de votre banque.
            © <?= e($currentYear) ?> MTB CURRENCY.
        </p>

        <details class="footer-legal">
            <summary>Mentions légales et confidentialité</summary>
<?php foreach ($publisher as $label => $value): ?>
            <p><strong><?= e($label) ?> :</strong> <?= e($value) ?></p>
<?php endforeach; ?>
            <p><strong>Taux :</strong> donnés à titre indicatif, sans valeur contractuelle. Vérifiez le taux de votre banque avant toute opération.</p>
            <p><strong>Cookie :</strong> un seul cookie, nécessaire au service, contient un identifiant aléatoire. Il relie votre navigateur à ses conversions et à ses favoris, et expire au bout de deux ans. Il ne sert ni à la publicité ni à la mesure d'audience.</p>
            <p><strong>Données conservées :</strong> vos conversions, supprimées au bout d'environ <?= e((string)$retentionDays) ?> jours, et vos devises favorites, jusqu'à ce que vous les retiriez. Aucun nom, e-mail ou compte n'est demandé. Votre adresse IP sert uniquement, sous forme d'empreinte et pour une courte durée, à limiter les abus.</p>
            <p><strong>Votre choix de thème</strong> est enregistré dans votre navigateur. Effacer les données du site supprime ce choix et l'identifiant.</p>
        </details>

    </div>
</footer>

<!-- ============================================================
     MENU DE SÉLECTION DE DEVISE (partagé)
     ============================================================ -->
<div class="currency-menu-backdrop" id="currencyMenuBackdrop" hidden></div>

<div class="currency-menu" id="currencyMenu" role="dialog" aria-modal="true" aria-label="Sélection de devise" hidden>
    <div class="currency-menu-search">
        <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
            <circle cx="11" cy="11" r="7" fill="none" stroke="currentColor" stroke-width="1.8"/>
            <path d="M20 20l-3.5-3.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
        </svg>
        <input type="text" id="currencySearch" class="currency-search-input"
               placeholder="Rechercher une devise…"
               autocomplete="off" spellcheck="false"
               aria-label="Rechercher une devise">
        <button type="button" class="currency-menu-close" id="currencyMenuClose" aria-label="Fermer">
            <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M6 6l12 12M18 6L6 18" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
            </svg>
        </button>
    </div>
    <ul class="currency-menu-list" id="currencyMenuList" role="listbox" aria-label="Devises">
        <!-- Devises injectées par app.js -->
    </ul>
    <p class="currency-menu-empty" id="currencyMenuEmpty" hidden>Aucune devise trouvée.</p>
</div>

<!-- ============================================================
     NOTIFICATIONS
     ============================================================ -->
<div class="toast-stack" id="toastStack" aria-live="polite" aria-atomic="false"></div>

<script src="<?= e($asset('assets/js/app.js')) ?>" defer></script>

</body>
</html>