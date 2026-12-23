/* ============================================================
   MTB CURRENCY — Application frontend
   JavaScript ES6+ natif, sans framework.
   Le serveur (PHP) reste l'unique autorité de calcul : les montants
   sont manipulés ici comme du texte, jamais recalculés.
   ============================================================ */

(() => {
    'use strict';

    // ============================================================
    // 1. ÉTAT GLOBAL
    // ============================================================

    const DEFAULT_WATCHLIST = ['USD', 'EUR', 'CAD'];
    const MARKET_CURRENCIES = ['USD', 'EUR', 'CAD', 'NGN', 'GHS'];
    const HOME_CURRENCY = 'XOF';

    const state = {
        currencies: [],
        currenciesByCode: {},
        sendCode: document.body.dataset.defaultCurrency || HOME_CURRENCY,
        receiveCode: 'EUR',
        lastConversion: null,
        conversionRequestId: 0,    // anti-course : seule la dernière réponse compte
        rates: {},
        ratesFetchedAt: null,
        favorites: [],
        menuTarget: null,          // 'send' | 'receive' | 'watch' | null
        menuTrigger: null,
        pair: `USD-${HOME_CURRENCY}`,
        period: '30d',
        chart: null,
        chartRequestId: 0,
        globe: null,
        sparks: {},                // évolution sur 30 jours, par devise suivie
    };

    // ============================================================
    // 2. RACCOURCIS DOM
    // ============================================================

    const $ = (sel) => document.querySelector(sel);
    const $$ = (sel) => Array.from(document.querySelectorAll(sel));
    const byId = (id) => document.getElementById(id);

    const dom = Object.fromEntries([
        'dataStatus', 'dataStatusLabel', 'themeToggle',
        'sendAmount', 'sendCurrencyBtn', 'sendFlag', 'sendCode',
        'receiveAmount', 'receiveCurrencyBtn', 'receiveFlag', 'receiveCode',
        'swapBtn', 'resultPanel', 'resultAmount', 'resultCurrency', 'resultDetail', 'resultSource',
        'refreshBtn', 'copyBtn', 'rateInfo', 'rateInfoLine', 'rateInfoMeta', 'lastUpdateValue',
        'marketPairSelect', 'marketChart', 'marketChartWrap', 'marketEmpty', 'marketSummary',
        'marketValue', 'marketChange', 'marketMeta',
        'watchlistGrid', 'watchlistEmpty', 'watchlistAdd', 'activityList', 'activityEmpty',
        'currencyMenu', 'currencyMenuBackdrop', 'currencyMenuList', 'currencyMenuEmpty',
        'currencySearch', 'currencyMenuClose', 'toastStack',
        'globeLand', 'globeRoutes', 'globeArc', 'globePacket', 'globeFrom', 'globeTo',
    ].map((id) => [id, byId(id)]));

    dom.navLinks = $$('[data-nav]');
    dom.periodTabs = $$('.period-tab');

    // ============================================================
    // 3. UTILITAIRES
    // ============================================================

    const csrfToken = $('meta[name="csrf-token"]').content;

    const apiFetch = async (path, { method = 'GET', body } = {}) => {
        const headers = { Accept: 'application/json' };
        if (method !== 'GET') headers['X-CSRF-Token'] = csrfToken;
        if (body) headers['Content-Type'] = 'application/json';

        let res;
        try {
            // Chemin relatif : fonctionne quel que soit le dossier d'installation
            res = await fetch(`api/${path}`, {
                method,
                headers,
                credentials: 'same-origin',
                body: body ? JSON.stringify(body) : undefined,
            });
        } catch {
            throw new Error('Connexion au serveur impossible.');
        }
        const data = await res.json().catch(() => null);
        if (!res.ok || !data || data.ok === false) {
            throw new Error(data?.error || 'Le service est momentanément indisponible.');
        }
        return data;
    };

    const debounce = (fn, delay) => {
        let timer = null;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn(...args), delay);
        };
    };

    const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));

    /** Met en forme un décimal reçu du serveur, sans passer par un flottant. */
    const formatAmount = (value, minDecimals = 0) => {
        const [integer, fraction = ''] = String(value).split('.');
        const decimals = fraction.replace(/0+$/, '').padEnd(minDecimals, '0');
        const grouped = integer.replace(/\B(?=(\d{3})+(?!\d))/g, '\u202F');
        return decimals ? `${grouped},${decimals}` : grouped;
    };

    /** Taux affiché avec six chiffres significatifs (présentation uniquement). */
    const formatRate = (value) => Number(value).toLocaleString('fr-FR', { maximumSignificantDigits: 6 });

    const formatDate = (iso, options) => {
        const date = new Date(iso ?? NaN);
        return Number.isNaN(date.getTime()) ? '—' : date.toLocaleString('fr-FR', options);
    };
    const formatDateTime = (iso) => formatDate(iso, {
        day: '2-digit', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit',
    });
    const formatDay = (iso) => formatDate(iso, { day: 'numeric', month: 'short' });

    /** « 10 000,50 » saisi à la française devient « 10000.50 ». */
    const readAmount = () => dom.sendAmount.value.replace(/\s/g, '').replace(',', '.').replace(/\.$/, '');

    const prefersReducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /** Code pays (« bj ») d'un drapeau emoji. */
    const countryOf = (flag) => Array.from(flag || '')
        .map((c) => String.fromCharCode(c.codePointAt(0) - 0x1F1E6 + 97))
        .join('');

    /** Windows n'affiche pas les drapeaux emoji : on utilise l'image du même pays. */
    const flagMarkup = (flag) => {
        const country = countryOf(flag);
        return /^[a-z]{2}$/.test(country)
            ? `<img class="flag" src="assets/images/flags/${country}.svg" width="28" height="21" alt="" loading="lazy">`
            : '<span class="flag flag--none">¤</span>';
    };

    // ============================================================
    // 4. NOTIFICATIONS
    // ============================================================

    const ICONS = {
        success: '<polyline points="20 6 9 17 4 12"/>',
        error: '<circle cx="12" cy="12" r="10"/><path d="M12 8v4M12 16h.01"/>',
        info: '<circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/>',
    };

    const showToast = (message, type = 'info', duration = 3200) => {
        const toast = document.createElement('div');
        toast.className = 'toast';
        toast.dataset.type = type;
        toast.innerHTML = `<svg class="toast-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[type]}</svg><span>${escapeHtml(message)}</span>`;
        dom.toastStack.appendChild(toast);
        setTimeout(() => {
            toast.classList.add('is-leaving');
            setTimeout(() => toast.remove(), 240);
        }, duration);
    };

    // ============================================================
    // 5. THÈME
    // ============================================================

    const toggleTheme = () => {
        const root = document.documentElement;
        const next = root.dataset.theme === 'light' ? 'dark' : 'light';
        // Couleur de la barre du navigateur sur Android
        $('meta[name="theme-color"]').content = next === 'light' ? '#F4F7F5' : '#090D12';

        if (document.startViewTransition && !prefersReducedMotion()) {
            // Le nouveau thème se propage en cercle depuis le bouton
            const box = dom.themeToggle.getBoundingClientRect();
            const x = box.left + box.width / 2;
            const y = box.top + box.height / 2;
            const radius = Math.hypot(Math.max(x, window.innerWidth - x), Math.max(y, window.innerHeight - y));
            root.classList.add('is-revealing-theme');
            const transition = document.startViewTransition(() => { root.dataset.theme = next; });
            transition.ready.then(() => root.animate(
                { clipPath: [`circle(0 at ${x}px ${y}px)`, `circle(${radius}px at ${x}px ${y}px)`] },
                { duration: 620, easing: 'cubic-bezier(0.4, 0, 0.2, 1)', pseudoElement: '::view-transition-new(root)' }
            )).catch(() => { /* transition interrompue : le thème est déjà appliqué */ });
            transition.finished.finally(() => root.classList.remove('is-revealing-theme'));
        } else {
            root.classList.add('is-switching-theme');
            setTimeout(() => root.classList.remove('is-switching-theme'), 300);
            root.dataset.theme = next;
        }
        try { localStorage.setItem('mtb_theme', next); } catch { /* stockage indisponible */ }
    };

    // ============================================================
    // 6. DISPONIBILITÉ DES DONNÉES
    // ============================================================

    const STATUS_LABELS = {
        loading: 'Chargement…',
        live: 'Données actualisées',
        cached: 'Données en cache',
        stale: 'Données obsolètes',
        unavailable: 'Service indisponible',
    };

    const setDataStatus = (status) => {
        dom.dataStatus.dataset.state = status;
        dom.dataStatus.title = STATUS_LABELS[status];
        dom.dataStatusLabel.textContent = STATUS_LABELS[status];
    };

    // ============================================================
    // 7. DEVISES
    // ============================================================

    const loadCurrencies = async () => {
        const { currencies } = await apiFetch('currencies.php');
        state.currencies = currencies;
        state.currenciesByCode = Object.fromEntries(currencies.map((c) => [c.code, c]));
        if (!state.currenciesByCode[state.sendCode]) state.sendCode = HOME_CURRENCY;
        if (state.receiveCode === state.sendCode) state.receiveCode = HOME_CURRENCY;
        renderSelectors();
        renderPairOptions();
    };

    const renderSelectors = () => {
        for (const side of ['send', 'receive']) {
            const currency = state.currenciesByCode[state[`${side}Code`]];
            dom[`${side}Flag`].innerHTML = flagMarkup(currency?.flag);
            dom[`${side}Code`].textContent = currency?.code ?? '—';
            dom[`${side}CurrencyBtn`].setAttribute(
                'aria-label',
                `${side === 'send' ? 'Devise envoyée' : 'Devise reçue'} : ${currency?.name ?? '—'}. Changer`
            );
        }
        state.globe?.showPair();
    };

    // ============================================================
    // 8. MENU DE SÉLECTION DE DEVISE
    // ============================================================

    const openMenu = (target, trigger) => {
        if (!state.currencies.length) return;
        state.menuTarget = target;
        state.menuTrigger = trigger;
        dom.currencySearch.value = '';
        renderMenu();
        dom.currencyMenu.hidden = false;
        dom.currencyMenuBackdrop.hidden = false;
        document.body.style.overflow = 'hidden';
        trigger.setAttribute('aria-expanded', 'true');
        dom.currencySearch.focus();
        dom.currencyMenuList.scrollTop = 0;
    };

    const closeMenu = () => {
        if (!state.menuTarget) return;
        state.menuTarget = null;
        dom.currencyMenu.hidden = true;
        dom.currencyMenuBackdrop.hidden = true;
        document.body.style.overflow = '';
        state.menuTrigger.setAttribute('aria-expanded', 'false');
        state.menuTrigger.focus();
    };

    /** Ignore la casse et les accents : « benin » trouve « Bénin ». */
    const searchable = (text) => text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

    const renderMenu = () => {
        const query = searchable(dom.currencySearch.value.trim());
        const items = state.currencies.filter((c) => searchable(`${c.code} ${c.name}`).includes(query));
        const target = state.menuTarget;
        const selected = target === 'watch' ? watchedCodes() : [state[`${target}Code`]];
        const blocked = target === 'watch'
            ? [HOME_CURRENCY]
            : [target === 'send' ? state.receiveCode : state.sendCode];

        dom.currencyMenuList.innerHTML = items.map((c) => {
            const isSelected = selected.includes(c.code);
            return `<li role="presentation">
                <button type="button" class="currency-menu-item" role="option" data-code="${escapeHtml(c.code)}"
                        aria-selected="${isSelected}" ${blocked.includes(c.code) ? 'disabled' : ''}>
                    ${flagMarkup(c.flag)}
                    <span class="currency-menu-item-info">
                        <span class="currency-menu-item-code">${escapeHtml(c.code)}</span>
                        <span class="currency-menu-item-name">${escapeHtml(c.name)}</span>
                    </span>
                    ${isSelected ? '<svg class="currency-menu-item-check" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polyline points="20 6 9 17 4 12"/></svg>' : ''}
                </button>
            </li>`;
        }).join('');
        dom.currencyMenuEmpty.hidden = items.length > 0;
    };

    const chooseCurrency = (code) => {
        const target = state.menuTarget;
        closeMenu();
        if (target === 'watch') {
            if (!state.favorites.includes(code)) toggleFavorite(code);
            return;
        }
        state[`${target}Code`] = code;
        renderSelectors();
        runConversion();
    };

    const onMenuKeydown = (ev) => {
        if (!state.menuTarget) return;
        if (ev.key === 'Escape') {
            closeMenu();
            return;
        }
        const options = $$('.currency-menu-item:not(:disabled)');
        const index = options.indexOf(document.activeElement);

        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
            ev.preventDefault();
            const next = index + (ev.key === 'ArrowDown' ? 1 : -1);
            (options[next] ?? (next < 0 ? dom.currencySearch : options[0]))?.focus();
        } else if (ev.key === 'Enter' && document.activeElement === dom.currencySearch) {
            ev.preventDefault();
            options[0]?.click();
        } else if (ev.key === 'Tab') {
            // Le focus reste dans la fenêtre tant qu'elle est ouverte
            ev.preventDefault();
            const stops = [dom.currencySearch, dom.currencyMenuClose, options[0]].filter(Boolean);
            const current = index >= 0 ? stops.length - 1 : stops.indexOf(document.activeElement);
            stops[(current + (ev.shiftKey ? stops.length - 1 : 1)) % stops.length].focus();
        }
    };

    // ============================================================
    // 9. CONVERSION
    // ============================================================

    /** Réduit la police jusqu'à ce que le montant tienne sur une ligne. */
    const shrinkToFit = (el, minSize) => {
        el.style.fontSize = '';
        let size = parseFloat(getComputedStyle(el).fontSize);
        while (el.scrollWidth > el.clientWidth && size > minSize) {
            size -= 1;
            el.style.fontSize = `${size}px`;
        }
        return el.scrollWidth <= el.clientWidth;
    };

    const fitAmounts = () => {
        for (const el of [dom.sendAmount, dom.receiveAmount]) {
            const row = el.closest('.converter-row');
            row.classList.remove('is-stacked');
            if (!shrinkToFit(el, 17)) {
                // Toujours trop long : le montant passe au-dessus du sélecteur
                row.classList.add('is-stacked');
                shrinkToFit(el, el === dom.sendAmount ? 16 : 11);
            }
        }
        shrinkToFit(dom.resultAmount, 11);
    };

    /**
     * Affiche un montant dont seuls les caractères modifiés glissent en place.
     * La valeur exacte est présente dès la première image : aucun chiffre
     * intermédiaire inventé.
     */
    const rollAmount = (el, text) => {
        const previous = (el.dataset.value ?? '').padStart(text.length).slice(-text.length);
        el.dataset.value = text;
        let order = 0;
        const chars = Array.from(text, (char, i) => (char === previous[i]
            ? `<span>${char}</span>`
            : `<span class="is-rolling" style="--i:${order++}">${char}</span>`));
        el.innerHTML = `<span class="sr-only">${escapeHtml(text)}</span><span class="digits" aria-hidden="true">${chars.join('')}</span>`;
    };

    const showNoResult = (message) => {
        state.lastConversion = null;
        for (const el of [dom.receiveAmount, dom.resultAmount]) {
            el.textContent = '—';
            delete el.dataset.value;
        }
        dom.resultCurrency.textContent = '';
        dom.resultDetail.textContent = message;
        dom.resultSource.textContent = '';
        dom.rateInfo.hidden = true;
        fitAmounts();
    };

    /** record = false : conversion automatique, à ne pas inscrire dans l'activité. */
    const runConversion = async ({ record = true } = {}) => {
        const requestId = ++state.conversionRequestId;
        const amount = readAmount();
        const isValid = /^\d{1,15}(\.\d{1,8})?$/.test(amount);
        dom.sendAmount.setAttribute('aria-invalid', String(!isValid));
        if (!isValid) {
            dom.resultPanel.removeAttribute('aria-busy');
            showNoResult(amount === '' ? 'Saisissez un montant pour lancer la conversion.' : 'Saisissez un montant valide.');
            return;
        }

        dom.resultPanel.setAttribute('aria-busy', 'true');
        try {
            const { conversion } = await apiFetch('convert.php', {
                method: 'POST',
                body: { amount, from: state.sendCode, to: state.receiveCode, record },
            });
            if (requestId !== state.conversionRequestId) return;
            state.lastConversion = conversion;
            renderConversion(conversion);
            if (record) loadHistory();
        } catch (err) {
            if (requestId !== state.conversionRequestId) return;
            showNoResult(err.message);
        } finally {
            if (requestId === state.conversionRequestId) dom.resultPanel.removeAttribute('aria-busy');
        }
    };

    const renderConversion = (conv) => {
        const target = conv.currency.to;
        const converted = formatAmount(conv.converted, target.decimal_places);
        const rateLine = `1 ${conv.from} = ${formatRate(conv.rate)} ${conv.to}`;

        rollAmount(dom.receiveAmount, converted);
        rollAmount(dom.resultAmount, converted);
        dom.resultCurrency.textContent = target.symbol && target.symbol !== conv.to
            ? `${conv.to} · ${target.symbol}`
            : conv.to;
        dom.resultDetail.textContent = `Taux utilisé : ${rateLine}`;
        dom.resultSource.textContent = `Source : ${conv.source.name}${conv.crossed_rate ? ', taux croisé via USD' : ''}`;

        fitAmounts();

        dom.resultPanel.classList.remove('is-updated');
        void dom.resultPanel.offsetWidth; // relance l'animation
        dom.resultPanel.classList.add('is-updated');

        dom.rateInfo.hidden = false;
        dom.rateInfoLine.textContent = rateLine;
        dom.rateInfoMeta.textContent = `Taux récupéré le ${formatDateTime(conv.fetched_at)}`
            + (conv.provider_published_at ? `, publié par le fournisseur le ${formatDateTime(conv.provider_published_at)}.` : '.');
        dom.lastUpdateValue.textContent = formatDateTime(conv.fetched_at);
        setDataStatus(conv.freshness);
    };

    const swapCurrencies = () => {
        const conv = state.lastConversion;
        const isCurrent = conv && conv.from === state.sendCode && conv.to === state.receiveCode;
        [state.sendCode, state.receiveCode] = [state.receiveCode, state.sendCode];
        // Le montant reçu devient le montant envoyé
        if (isCurrent && /[1-9]/.test(conv.converted) && conv.converted.split('.')[0].length <= 15) {
            dom.sendAmount.value = conv.converted.replace(/\.0+$/, '').replace('.', ',');
        }

        dom.swapBtn.classList.add('is-spinning');
        setTimeout(() => dom.swapBtn.classList.remove('is-spinning'), 450);
        renderSelectors();
        crossSelectors();
        runConversion();
    };

    /** Les deux devises échangent visuellement leur place. */
    const crossSelectors = () => {
        if (prefersReducedMotion()) return;
        const [send, receive] = [dom.sendCurrencyBtn, dom.receiveCurrencyBtn];
        const distance = receive.getBoundingClientRect().top - send.getBoundingClientRect().top;
        for (const [el, from, side] of [[send, distance, 14], [receive, -distance, -14]]) {
            el.animate(
                { transform: [`translateY(${from}px)`, `translate(${side}px, ${from / 2}px)`, 'none'] },
                { duration: 460, easing: 'cubic-bezier(0.4, 0, 0.2, 1)' }
            );
        }
    };

    const copyResult = async () => {
        const conv = state.lastConversion;
        if (!conv) {
            showToast('Aucun résultat à copier.');
            return;
        }
        const { from, to } = conv.currency;
        const text = `${formatAmount(conv.amount, from.decimal_places)} ${conv.from} = ${formatAmount(conv.converted, to.decimal_places)} ${conv.to}`;
        try {
            try {
                await navigator.clipboard.writeText(text);
            } catch {
                // API absente (HTTP depuis un autre appareil) ou refusée par le navigateur
                const area = document.createElement('textarea');
                area.value = text;
                area.style.cssText = 'position:fixed;opacity:0';
                document.body.appendChild(area);
                area.select();
                const copied = document.execCommand('copy');
                area.remove();
                if (!copied) throw new Error();
            }
            showToast('Résultat copié.', 'success', 2200);
        } catch {
            showToast('Impossible de copier le résultat.', 'error');
        }
    };

    // ============================================================
    // 10. ACTUALISATION DES TAUX
    // ============================================================

    const REFRESH_MESSAGES = {
        updated: ['Taux actualisés.', 'success'],
        skipped: ['Taux déjà à jour auprès du fournisseur.', 'info'],
        busy: ['Une actualisation est déjà en cours.', 'info'],
        failed: ['Fournisseur injoignable : derniers taux connus utilisés.', 'error'],
    };

    const refreshRates = async () => {
        dom.refreshBtn.classList.add('is-loading');
        dom.refreshBtn.disabled = true;
        try {
            // Reprise après une panne survenue au chargement de la page
            if (!state.currencies.length) await loadCurrencies();
            const { refresh } = await apiFetch('rates.php', { method: 'POST' });
            showToast(...REFRESH_MESSAGES[refresh]);
        } catch (err) {
            showToast(err.message, 'error');
        } finally {
            await Promise.all([runConversion({ record: false }), loadWatchlist(), loadHistory(), loadChart()]);
            dom.refreshBtn.classList.remove('is-loading');
            dom.refreshBtn.disabled = false;
        }
    };

    // ============================================================
    // 11. ACTIVITÉ RÉCENTE
    // ============================================================

    const loadHistory = async () => {
        try {
            const { history, enabled } = await apiFetch('history.php?limit=10');
            renderHistory(history);
            if (!enabled) dom.activityEmpty.textContent = "L'historique est désactivé.";
        } catch {
            if (!dom.activityList.children.length) {
                dom.activityEmpty.textContent = "Impossible de charger l'activité récente.";
                dom.activityEmpty.hidden = false;
            }
        }
    };

    const renderHistory = (history) => {
        const previousId = Number(dom.activityList.firstElementChild?.dataset.id ?? Infinity);
        dom.activityEmpty.hidden = history.length > 0;
        dom.activityList.innerHTML = history.map((h) => `
            <li class="activity-item ${h.id > previousId ? 'is-new' : ''}" data-id="${h.id}">
                <div class="activity-pair">
                    <span class="activity-side">${flagMarkup(h.from.flag)} ${formatAmount(h.amount, h.from.decimal_places)} ${escapeHtml(h.from.code)}</span>
                    <span class="activity-pair-arrow" aria-label="converti en">→</span>
                    <span class="activity-side activity-result-value">${flagMarkup(h.to.flag)} ${formatAmount(h.converted, h.to.decimal_places)} ${escapeHtml(h.to.code)}</span>
                </div>
                <time class="activity-result-date" datetime="${escapeHtml(h.converted_at)}">${formatDateTime(h.converted_at)}</time>
            </li>`).join('');
    };

    // ============================================================
    // 12. DEVISES SUIVIES
    // ============================================================

    /** Favoris de l'utilisateur, complétés par la sélection initiale jusqu'à trois cartes. */
    const watchedCodes = () => {
        const extra = DEFAULT_WATCHLIST.filter((c) => !state.favorites.includes(c));
        return [...state.favorites, ...extra.slice(0, Math.max(0, 3 - state.favorites.length))];
    };

    const loadWatchlist = async () => {
        const [favorites, rates] = await Promise.allSettled([
            apiFetch('favorites.php'),
            apiFetch(`rates.php?base=${HOME_CURRENCY}`),
        ]);
        if (favorites.status === 'fulfilled') {
            state.favorites = favorites.value.favorites.map((f) => f.code);
            dom.watchlistAdd.hidden = !favorites.value.enabled;
        }
        if (rates.status === 'fulfilled') {
            state.rates = rates.value.rates;
            state.ratesFetchedAt = rates.value.fetched_at;
        }
        renderWatchlist();
    };

    const renderWatchlist = () => {
        const cards = watchedCodes().map((code) => state.currenciesByCode[code]).filter(Boolean);
        if (!cards.length) return;
        dom.watchlistEmpty.hidden = cards.length > 0;
        dom.watchlistGrid.innerHTML = cards.map((c) => {
            const rate = state.rates[c.code];
            const isFavorite = state.favorites.includes(c.code);
            const label = `${isFavorite ? 'Retirer' : 'Ajouter'} ${c.code} ${isFavorite ? 'des' : 'aux'} favoris`;
            return `<article class="watchlist-card">
                <div class="watchlist-card-top">
                    ${flagMarkup(c.flag)}
                    <div class="watchlist-identity">
                        <h3 class="watchlist-code">${escapeHtml(c.code)}</h3>
                        <p class="watchlist-name">${escapeHtml(c.name)}</p>
                    </div>
                    <button type="button" class="favorite-btn ${isFavorite ? 'is-active' : ''}" data-code="${escapeHtml(c.code)}"
                            aria-label="${escapeHtml(label)}" title="${escapeHtml(label)}">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="${isFavorite ? 'currentColor' : 'none'}" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true">
                            <polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/>
                        </svg>
                    </button>
                </div>
                <div class="spark" data-spark="${escapeHtml(c.code)}"></div>
                <p class="watchlist-rate">${rate?.available ? `1 ${escapeHtml(c.code)} = ${formatRate(rate.inverse_rate)} ${HOME_CURRENCY}` : 'Taux indisponible'}</p>
                <p class="watchlist-rate-meta">${rate?.available ? `Récupéré le ${formatDateTime(state.ratesFetchedAt)}` : 'Aucune donnée du fournisseur'}</p>
            </article>`;
        }).join('');
        cards.forEach((c) => loadSpark(c.code));
    };

    /** Mini-courbe des 30 derniers jours, à partir des mêmes relevés que le graphique. */
    const loadSpark = async (code) => {
        try {
            state.sparks[code] = state.sparks[code]
                || apiFetch(`rates.php?history=${encodeURIComponent(code)}-${HOME_CURRENCY}&period=30d`);
            const { points, change_percent: change } = await state.sparks[code];
            const el = dom.watchlistGrid.querySelector(`[data-spark="${code}"]`);
            if (!el || points.length < 2) return;

            const values = points.map((p) => Number(p.rate));
            const middle = (Math.min(...values) + Math.max(...values)) / 2;
            const range = Math.max(Math.max(...values) - Math.min(...values), middle * 0.01);
            const line = values.map((v, i) => {
                const x = (i / (values.length - 1)) * 200;
                const y = 20 - ((v - middle) / range) * 32;
                return `${i ? 'L' : 'M'}${x.toFixed(1)} ${y.toFixed(1)}`;
            }).join('');
            const amount = Number(change);
            const label = `${amount > 0 ? '+' : ''}${amount.toLocaleString('fr-FR', { minimumFractionDigits: 2 })} %`;
            el.innerHTML = `
                <svg viewBox="0 0 200 40" preserveAspectRatio="none" aria-hidden="true">
                    <path class="spark-area" d="${line}L200 40L0 40Z"/>
                    <path class="spark-line" d="${line}"/>
                </svg>
                <span class="market-change" data-trend="${amount > 0 ? 'up' : amount < 0 ? 'down' : 'flat'}">${label}<span class="spark-period"> sur 30 j</span></span>`;
        } catch {
            delete state.sparks[code]; // nouvel essai au prochain affichage
        }
    };

    const toggleFavorite = async (code) => {
        const isFavorite = state.favorites.includes(code);
        try {
            if (isFavorite) {
                await apiFetch(`favorites.php?currency_code=${encodeURIComponent(code)}`, { method: 'DELETE' });
                state.favorites = state.favorites.filter((c) => c !== code);
            } else {
                await apiFetch('favorites.php', { method: 'POST', body: { currency_code: code } });
                state.favorites = [...state.favorites.filter((c) => c !== code), code];
            }
            renderWatchlist();
            dom.watchlistGrid.querySelector(`[data-code="${code}"]`)?.focus({ preventScroll: true });
            showToast(`${code} ${isFavorite ? 'retiré des' : 'ajouté aux'} favoris.`, isFavorite ? 'info' : 'success', 2000);
        } catch (err) {
            showToast(err.message, 'error');
        }
    };

    // ============================================================
    // 13. MARCHÉS ET GRAPHIQUE SVG
    // ============================================================

    const renderPairOptions = () => {
        dom.marketPairSelect.innerHTML = MARKET_CURRENCIES
            .filter((c) => state.currenciesByCode[c])
            .flatMap((c) => [[c, HOME_CURRENCY], [HOME_CURRENCY, c]])
            .map(([from, to]) => `<option value="${from}-${to}">${from} → ${to}</option>`)
            .join('');
        dom.marketPairSelect.value = state.pair;
    };

    const loadChart = async () => {
        const requestId = ++state.chartRequestId;
        dom.marketChartWrap.setAttribute('aria-busy', 'true');
        let chart = null;
        let message = 'Historique indisponible pour cette devise.';
        try {
            chart = await apiFetch(`rates.php?history=${state.pair}&period=${state.period}`);
        } catch (err) {
            message = err.message;
        }
        if (requestId !== state.chartRequestId) return;

        dom.marketChartWrap.removeAttribute('aria-busy');
        state.chart = chart?.points.length ? chart : null;
        if (state.chart) state.period = chart.period;

        // Seules les périodes réellement couvertes par les données sont proposées
        for (const tab of dom.periodTabs) {
            tab.hidden = !chart?.periods.includes(tab.dataset.period);
            tab.setAttribute('aria-pressed', String(tab.dataset.period === state.period));
        }
        dom.marketEmpty.textContent = message;
        dom.marketEmpty.hidden = state.chart !== null;
        dom.marketSummary.hidden = state.chart === null;
        renderChart(true);
    };

    const showChartSummary = (point) => {
        const { from, to, points, change_percent: change, source } = state.chart;
        const last = points[points.length - 1];
        dom.marketValue.textContent = `1 ${from} = ${formatRate((point ?? last).rate)} ${to}`;
        if (change !== null) {
            const value = Number(change);
            dom.marketChange.textContent = `${value > 0 ? '+' : ''}${value.toLocaleString('fr-FR', { minimumFractionDigits: 2 })} %`;
            dom.marketChange.dataset.trend = value > 0 ? 'up' : value < 0 ? 'down' : 'flat';
        } else {
            dom.marketChange.textContent = '';
        }
        dom.marketMeta.textContent = point
            ? `Taux du ${formatDay(point.date)}`
            : `Du ${formatDay(points[0].date)} au ${formatDay(last.date)} · un relevé par jour · ${source}`;
    };

    const renderChart = (animate) => {
        const svg = dom.marketChart;
        if (!state.chart) {
            svg.innerHTML = '';
            return;
        }
        showChartSummary(null);

        // Dessin à la taille réelle : textes nets et non déformés sur mobile
        const width = dom.marketChartWrap.clientWidth;
        const height = dom.marketChartWrap.clientHeight;
        const pad = { top: 14, right: 10, bottom: 28, left: 62 };
        const innerW = width - pad.left - pad.right;
        const innerH = height - pad.top - pad.bottom;
        const points = state.chart.points.map((p) => ({ ...p, t: Date.parse(p.date), v: Number(p.rate) }));

        let min = Math.min(...points.map((p) => p.v));
        let max = Math.max(...points.map((p) => p.v));
        // Amplitude minimale de 1 % : une parité fixe (XOF/EUR) doit paraître stable
        const floor = ((min + max) / 2) * 0.01;
        if (max - min < floor) {
            const middle = (min + max) / 2;
            min = middle - floor / 2;
            max = middle + floor / 2;
        }

        const t0 = points[0].t;
        const t1 = points[points.length - 1].t;
        for (const p of points) {
            p.x = pad.left + ((p.t - t0) / (t1 - t0)) * innerW;
            p.y = pad.top + (1 - (p.v - min) / (max - min)) * innerH;
        }

        const line = points.map((p, i) => `${i ? 'L' : 'M'}${p.x.toFixed(1)} ${p.y.toFixed(1)}`).join('');
        const base = pad.top + innerH;
        const length = points.reduce((sum, p, i) => (i ? sum + Math.hypot(p.x - points[i - 1].x, p.y - points[i - 1].y) : 0), 0);

        const grid = [0, 1, 2, 3, 4].map((i) => {
            const y = pad.top + (innerH / 4) * i;
            return `<line x1="${pad.left}" y1="${y}" x2="${width - pad.right}" y2="${y}"/>
                <text x="${pad.left - 10}" y="${y + 4}" text-anchor="end">${formatRate(max - ((max - min) / 4) * i)}</text>`;
        }).join('');
        const steps = width < 480 ? 2 : 4;
        const axis = Array.from({ length: steps + 1 }, (_, i) => {
            const anchor = i === 0 ? 'start' : i === steps ? 'end' : 'middle';
            return `<text x="${pad.left + (innerW / steps) * i}" y="${height - 6}" text-anchor="${anchor}">${formatDay(new Date(t0 + ((t1 - t0) / steps) * i).toISOString())}</text>`;
        }).join('');
        const last = points[points.length - 1];

        svg.setAttribute('viewBox', `0 0 ${width} ${height}`);
        svg.setAttribute('aria-label', `Évolution ${state.chart.from} vers ${state.chart.to}, de ${formatRate(points[0].v)} à ${formatRate(last.v)}`);
        svg.classList.toggle('is-drawing', animate);
        svg.innerHTML = `
            <defs>
                <linearGradient id="areaGradient" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="var(--color-accent)" stop-opacity="0.32"/>
                    <stop offset="100%" stop-color="var(--color-accent)" stop-opacity="0"/>
                </linearGradient>
            </defs>
            <g class="chart-grid">${grid}${axis}</g>
            <path class="chart-area" d="${line}L${last.x} ${base}L${points[0].x} ${base}Z" fill="url(#areaGradient)"/>
            <path class="chart-line" d="${line}" style="--line-length:${Math.ceil(length)}"/>
            <line class="chart-cursor" y1="${pad.top}" y2="${base}" hidden/>
            <circle class="chart-pulse" cx="${last.x}" cy="${last.y}" r="4"/>
            <circle class="chart-point" cx="${last.x}" cy="${last.y}" r="4"/>`;

        const cursor = svg.querySelector('.chart-cursor');
        const dot = svg.querySelector('.chart-point');
        const moveTo = (p) => {
            dot.setAttribute('cx', p.x);
            dot.setAttribute('cy', p.y);
            cursor.setAttribute('x1', p.x);
            cursor.setAttribute('x2', p.x);
        };
        svg.onpointermove = (ev) => {
            const x = ev.clientX - svg.getBoundingClientRect().left;
            const nearest = points.reduce((a, b) => (Math.abs(b.x - x) < Math.abs(a.x - x) ? b : a));
            moveTo(nearest);
            cursor.removeAttribute('hidden');
            svg.classList.add('is-inspecting');
            showChartSummary(nearest);
        };
        svg.onpointerleave = () => {
            moveTo(last);
            cursor.setAttribute('hidden', '');
            svg.classList.remove('is-inspecting');
            showChartSummary(null);
        };
    };

    // ============================================================
    // 14. GLOBE
    // Points des terres émergées et position des pays : Natural Earth
    // (domaine public). Le globe se tourne vers la paire choisie.
    // ============================================================

    /** Un bit par point d'une grille de Fibonacci : 1 = terre émergée. */
    const LAND_POINTS = 2800;
    const LAND_BITS = 'AAICUBAcAMBGZ0t61t3/3ra3fb2prc9sSndyU/Od3Lzs5idvOzl52crOznZys5OVmJjs5WcnOzFZyYjOVnIycxWQnKjEZWYr'
        + 'ITF5icpMVkIykxWUnKykZScpKTlZykpOUFKyk5SUDKSlJQUpKFhISkoGUlCggJWVDCQlZQEJKEhASsoCFFCQgIQEJCClAUEI'
        + 'CkhAQkqCEBSQoIQFBAApJUVACggQUAKCABRQoqAFBAioAUFACgARUQKKiBQEoKAVARgoCUFECgIxUAKCgBQEYKAFAQgogUFA'
        + 'CgIQUAKCiBRQoKIFEQAogURECioBUQKIiBRQoqIFEBCogUQECiAhEQKICBRAIgIFEBCIgUQECgARAQCACAAAIEIBAAgAAEAA'
        + 'AAAQIAAABAAAIAAAAAgAAAAAAAAYAAAABAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';
    const COUNTRY_POSITIONS = 'ae24,55 af34,67 ag17,-62 al41,20 am41,45 ao-12,18 ar-34,-64 au-24,134 aw13,-70 az40,47 ba44,18 '
        + 'bb13,-60 bd24,90 bh26,51 bi-3,30 bj10,2 bm32,-65 bn4,115 bo-17,-65 br-12,-50 bs26,-77 bt28,90 '
        + 'bw-22,24 by54,28 bz17,-89 ca60,-102 cd-2,24 ch47,8 cl-38,-72 cm5,13 cn33,106 co3,-73 cr10,-84 '
        + 'cu21,-78 cv15,-24 cw12,-69 cz50,15 dj12,43 dk56,9 do19,-71 dz27,3 eg26,29 er16,38 et8,39 eu50,9 '
        + 'fj-18,178 fk-52,-59 fo62,-7 gb54,-2 ge42,44 gg50,-3 gh8,-1 gi36,-5 gm14,-15 gn11,-10 gt15,-91 '
        + 'gy5,-59 hk22,114 hn15,-87 ht19,-72 hu47,19 id-1,102 il31,35 im54,-5 in23,79 iq33,43 ir32,55 '
        + 'is65,-19 je49,-2 jm18,-77 jo31,36 jp36,138 ke1,38 kg42,75 kh13,105 ki2,-157 km-12,43 kr36,128 '
        + 'kw29,47 ky19,-81 kz49,69 la19,103 lb34,36 lk8,81 lr6,-10 ls-30,28 ly27,18 ma32,-7 md47,29 '
        + 'mg-19,47 mk42,22 mm22,96 mn46,104 mo22,114 mr20,-10 mu-20,58 mv4,74 mw-13,34 mx24,-102 my3,114 '
        + 'mz-14,38 na-21,17 ng9,8 ni13,-85 no61,10 np28,84 nz-40,173 om22,57 pa9,-80 pe-13,-73 pf-18,-150 '
        + 'pg-6,144 ph11,123 pk29,69 pl52,20 py-22,-60 qa25,51 ro46,25 rs44,21 ru58,45 rw-2,30 sa24,45 '
        + 'sb-8,159 sc-5,56 sd16,29 se66,19 sg1,104 sh-16,-6 sl9,-12 so4,45 sr4,-56 ss7,30 st1,7 sy35,38 '
        + 'sz-27,32 th16,101 tj38,73 tm40,59 tn34,9 to-21,-175 tr39,35 tt11,-61 tv-9,179 tw24,121 tz-6,35 '
        + 'ua50,32 ug2,33 us40,-99 uy-33,-56 uz42,64 ve7,-65 vn22,105 vu-15,167 ws-14,-172 ye15,46 za-30,24 '
        + 'zm-15,26 zw-19,30 ';

    const createGlobe = () => {
        const RADIUS = 140;
        const CENTER = 200;
        const ARC_STEPS = 48;
        const rad = Math.PI / 180;
        const ease = (t) => 1 - (1 - t) ** 3;

        const toVector = (lat, lon) => [
            Math.cos(lat * rad) * Math.sin(lon * rad),
            Math.sin(lat * rad),
            Math.cos(lat * rad) * Math.cos(lon * rad),
        ];

        const bytes = Uint8Array.from(atob(LAND_BITS), (c) => c.charCodeAt(0));
        const land = [];
        for (let i = 0; i < LAND_POINTS; i += 1) {
            if (bytes[i >> 3] & (128 >> (i & 7))) {
                const lat = Math.asin(1 - (2 * (i + 0.5)) / LAND_POINTS) / rad;
                land.push(toVector(lat, ((i * 137.50776405) % 360) - 180));
            }
        }
        const positions = Object.fromEntries(COUNTRY_POSITIONS.trim().split(/\s+/).map((entry) => {
            const [lat, lon] = entry.slice(2).split(',').map(Number);
            return [entry.slice(0, 2), toVector(lat, lon)];
        }));
        const positionOf = (code) => positions[countryOf(state.currenciesByCode[code]?.flag)];

        /** Points d'un grand cercle, soulevés au-dessus de la surface. */
        const greatCircle = (a, b) => {
            const angle = Math.acos(Math.max(-1, Math.min(1, a[0] * b[0] + a[1] * b[1] + a[2] * b[2])));
            if (angle < 0.01 || angle > 3.1) return [];
            return Array.from({ length: ARC_STEPS + 1 }, (_, i) => {
                const t = i / ARC_STEPS;
                const lift = 1 + Math.sin(Math.PI * t) * Math.min(0.32, angle * 0.22);
                const wa = (Math.sin((1 - t) * angle) / Math.sin(angle)) * lift;
                const wb = (Math.sin(t * angle) / Math.sin(angle)) * lift;
                return [a[0] * wa + b[0] * wb, a[1] * wa + b[1] * wb, a[2] * wa + b[2] * wb];
            });
        };

        const view = { yaw: -40, pitch: 10, targetYaw: 0, targetPitch: 14, pointerX: 0, pointerY: 0 };
        let routes = [];
        let arc = [];
        let ends = null;
        let arcStart = null;
        let project = null;

        const updateProjection = (yaw, pitch) => {
            const [sy, cy, sp, cp] = [Math.sin(yaw * rad), Math.cos(yaw * rad), Math.sin(pitch * rad), Math.cos(pitch * rad)];
            project = ([x, y, z]) => {
                const x1 = x * cy - z * sy;
                const z1 = x * sy + z * cy;
                const y2 = y * cp - z1 * sp;
                const z2 = y * sp + z1 * cp;
                // Caché seulement derrière la sphère : un arc élevé dépasse du bord
                return { x: CENTER + x1 * RADIUS, y: CENTER - y2 * RADIUS, front: z2 > 0 || x1 * x1 + y2 * y2 > 1 };
            };
        };

        const pathOf = (points) => {
            let path = '';
            let drawing = false;
            for (const point of points) {
                const p = project(point);
                if (p.front) path += `${drawing ? 'L' : 'M'}${p.x.toFixed(1)} ${p.y.toFixed(1)}`;
                drawing = p.front;
            }
            return path;
        };

        const placeCity = (el, point, visible) => {
            const p = visible && point ? project(point) : null;
            el.toggleAttribute('hidden', !p?.front);
            if (p) el.setAttribute('transform', `translate(${p.x.toFixed(1)} ${p.y.toFixed(1)})`);
        };

        const draw = (now, isStatic) => {
            const sway = isStatic ? 0 : Math.sin(now / 5200) * 9;
            updateProjection(view.yaw + sway + view.pointerX * 10, view.pitch + view.pointerY * 6);

            let dots = '';
            for (const point of land) {
                const p = project(point);
                if (p.front) dots += `M${p.x.toFixed(1)} ${p.y.toFixed(1)}h.01`;
            }
            dom.globeLand.setAttribute('d', dots);
            dom.globeRoutes.setAttribute('d', routes.map(pathOf).join(''));

            if (arcStart === null) arcStart = now;
            const elapsed = now - arcStart - 500;
            const drawn = isStatic ? 1 : ease(Math.max(0, Math.min(1, elapsed / 1100)));
            dom.globeArc.setAttribute('d', pathOf(arc.slice(0, Math.ceil(drawn * ARC_STEPS) + 1)));
            placeCity(dom.globeFrom, ends?.[0], elapsed > 0 || isStatic);
            placeCity(dom.globeTo, ends?.[1], drawn > 0.95);

            // Impulsion qui voyage de la devise envoyée vers la devise reçue
            const travel = ((elapsed - 1100) % 2600) / 1700;
            const packet = !isStatic && arc.length && travel >= 0 && travel <= 1
                ? project(arc[Math.round(travel * ARC_STEPS)])
                : null;
            dom.globePacket.toggleAttribute('hidden', !packet?.front);
            if (packet) {
                dom.globePacket.setAttribute('cx', packet.x.toFixed(1));
                dom.globePacket.setAttribute('cy', packet.y.toFixed(1));
            }
        };

        const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
        let visible = true;
        let frame = null;
        let last = 0;

        const tick = (now) => {
            frame = requestAnimationFrame(tick);
            const delta = now - last;
            if (delta < 30) return; // une trentaine d'images par seconde suffit
            last = now;
            const step = 1 - Math.exp(-Math.min(delta, 100) / 420);
            view.yaw += (((view.targetYaw - view.yaw + 540) % 360 + 360) % 360 - 180) * step;
            view.pitch += (view.targetPitch - view.pitch) * step;
            draw(now, false);
        };

        /** L'animation ne tourne que si le globe est réellement à l'écran. */
        const sync = () => {
            const shouldRun = visible && !document.hidden && !reduced.matches;
            if (shouldRun && frame === null) {
                last = performance.now();
                frame = requestAnimationFrame(tick);
            } else if (!shouldRun && frame !== null) {
                cancelAnimationFrame(frame);
                frame = null;
            }
            if (reduced.matches) {
                view.yaw = view.targetYaw;
                view.pitch = view.targetPitch;
                draw(0, true);
            }
        };

        reduced.addEventListener?.('change', sync);
        document.addEventListener('visibilitychange', sync);
        if ('IntersectionObserver' in window) {
            new IntersectionObserver(([entry]) => {
                visible = entry.isIntersecting;
                sync();
            }).observe(dom.globeLand.ownerSVGElement);
        }
        window.addEventListener('pointermove', (ev) => {
            if (ev.pointerType !== 'mouse') return;
            view.pointerX = 0.5 - ev.clientX / window.innerWidth;
            view.pointerY = ev.clientY / window.innerHeight - 0.5;
        }, { passive: true });

        const showPair = () => {
            const from = positionOf(state.sendCode);
            const to = positionOf(state.receiveCode);
            const home = positionOf(HOME_CURRENCY);
            routes = home
                ? MARKET_CURRENCIES.map(positionOf).filter(Boolean).map((p) => greatCircle(home, p))
                : [];
            arc = from && to ? greatCircle(from, to) : [];
            ends = arc.length ? [from, to] : null;
            arcStart = null;

            const middle = ends ? [0, 1, 2].map((i) => from[i] + to[i]) : (from ?? to ?? home);
            if (middle) {
                const size = Math.hypot(...middle);
                view.targetYaw = Math.atan2(middle[0], middle[2]) / rad;
                view.targetPitch = Math.max(-30, Math.min(38, Math.asin(middle[1] / size) / rad));
            }
            dom.globeFrom.querySelector('text').textContent = state.sendCode;
            dom.globeTo.querySelector('text').textContent = state.receiveCode;
            sync();
        };

        sync();
        return { showPair };
    };

    // ============================================================
    // 15. NAVIGATION ET APPARITION AU DÉFILEMENT
    // ============================================================

    const initNavigation = () => {
        if (!('IntersectionObserver' in window)) return;
        const sections = ['converter', 'markets', 'activity'];
        const onScreen = new Set();
        let clicked = null;

        // Sur grand écran, deux sections sont côte à côte : la dernière choisie l'emporte
        const update = () => {
            const active = onScreen.has(clicked) ? clicked : sections.find((id) => onScreen.has(id));
            for (const link of dom.navLinks) {
                const isActive = link.dataset.nav === active;
                link.classList.toggle('is-active', isActive);
                if (isActive) link.setAttribute('aria-current', 'true');
                else link.removeAttribute('aria-current');
            }
        };
        const observer = new IntersectionObserver((entries) => {
            for (const { target, isIntersecting } of entries) {
                if (isIntersecting) onScreen.add(target.id);
                else onScreen.delete(target.id);
            }
            update();
        }, { rootMargin: '-40% 0px -55% 0px' });
        for (const id of sections) observer.observe(byId(id));
        for (const link of dom.navLinks) {
            link.addEventListener('click', () => {
                clicked = link.dataset.nav;
                update();
            });
        }
    };

    const initReveal = () => {
        if (!('IntersectionObserver' in window)) return;
        const observer = new IntersectionObserver((entries) => {
            for (const entry of entries) {
                if (!entry.isIntersecting) continue;
                entry.target.classList.add('is-visible');
                observer.unobserve(entry.target);
            }
        }, { threshold: 0.05 });
        for (const el of $$('.converter-card, .markets-card, .watchlist-section .section-header, .watchlist-grid, .activity-card')) {
            el.classList.add('reveal');
            observer.observe(el);
        }
    };

    // ============================================================
    // 16. INITIALISATION
    // ============================================================

    const bindEvents = () => {
        dom.themeToggle.addEventListener('click', toggleTheme);

        // Lueur qui suit le curseur sur les cartes
        document.addEventListener('pointermove', (ev) => {
            const card = ev.pointerType === 'mouse' && ev.target.closest?.('.card, .watchlist-card');
            if (!card) return;
            const box = card.getBoundingClientRect();
            card.style.setProperty('--glow-x', `${ev.clientX - box.left}px`);
            card.style.setProperty('--glow-y', `${ev.clientY - box.top}px`);
        }, { passive: true });

        dom.sendCurrencyBtn.addEventListener('click', () => openMenu('send', dom.sendCurrencyBtn));
        dom.receiveCurrencyBtn.addEventListener('click', () => openMenu('receive', dom.receiveCurrencyBtn));
        dom.watchlistAdd.addEventListener('click', () => openMenu('watch', dom.watchlistAdd));
        dom.currencyMenuBackdrop.addEventListener('click', closeMenu);
        dom.currencyMenuClose.addEventListener('click', closeMenu);
        dom.currencySearch.addEventListener('input', debounce(renderMenu, 80));
        dom.currencyMenuList.addEventListener('click', (ev) => {
            const item = ev.target.closest('[data-code]:not(:disabled)');
            if (item) chooseCurrency(item.dataset.code);
        });
        document.addEventListener('keydown', onMenuKeydown);

        dom.sendAmount.addEventListener('input', fitAmounts);
        window.addEventListener('resize', debounce(fitAmounts, 100));
        dom.sendAmount.addEventListener('input', debounce(() => runConversion(), 350));
        dom.swapBtn.addEventListener('click', swapCurrencies);
        dom.refreshBtn.addEventListener('click', refreshRates);
        dom.copyBtn.addEventListener('click', copyResult);

        dom.watchlistGrid.addEventListener('click', (ev) => {
            const button = ev.target.closest('.favorite-btn');
            if (button) toggleFavorite(button.dataset.code);
        });

        dom.marketPairSelect.addEventListener('change', () => {
            state.pair = dom.marketPairSelect.value;
            loadChart();
        });
        for (const tab of dom.periodTabs) {
            tab.addEventListener('click', () => {
                state.period = tab.dataset.period;
                loadChart();
            });
        }

        let chartWidth = 0;
        new ResizeObserver(() => {
            const width = dom.marketChartWrap.clientWidth;
            if (width !== chartWidth) {
                chartWidth = width;
                renderChart(false);
            }
        }).observe(dom.marketChartWrap);

        // Drapeau manquant : symbole neutre plutôt qu'une image cassée
        document.addEventListener('error', (ev) => {
            if (ev.target.matches?.('img.flag')) ev.target.outerHTML = flagMarkup(null);
        }, true);
    };

    const init = async () => {
        bindEvents();
        initNavigation();
        initReveal();
        setDataStatus('loading');
        state.globe = createGlobe();

        try {
            await loadCurrencies();
        } catch (err) {
            setDataStatus('unavailable');
            showNoResult(err.message);
            dom.watchlistEmpty.textContent = 'Les devises suivies sont momentanément indisponibles.';
            dom.watchlistEmpty.hidden = false;
            loadHistory();
            loadChart();
            return;
        }

        await Promise.all([runConversion({ record: false }), loadWatchlist(), loadHistory(), loadChart()]);

        if (!state.lastConversion) setDataStatus('unavailable');
        // Sans tâche planifiée, l'ouverture de la page rattrape des taux périmés
        if (!state.lastConversion || state.lastConversion.freshness === 'stale') refreshRates();
    };

    init();
})();
