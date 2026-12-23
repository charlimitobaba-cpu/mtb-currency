<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Service des devises
 * Liste et synchronisation des devises, calculs de conversion exacts (BCMath),
 * historique des conversions, favoris et paramètres.
 */
final class CurrencyService
{
    public const MAX_FAVORITES = 20;

    /** Délai (s) pendant lequel une saisie en cours remplace la conversion précédente. */
    private const HISTORY_MERGE_SECONDS = 15;

    /** Devises sans subdivision décimale, puis à trois décimales (ISO 4217). */
    private const ZERO_DECIMALS = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG',
        'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    private const THREE_DECIMALS = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Devises retirées de la circulation, mais encore listées par le fournisseur. */
    private const WITHDRAWN = ['ANG', 'BGN', 'HRK', 'SLL', 'ZWL'];

    /** Pays du drapeau lorsque ce ne sont pas les deux premières lettres du code. */
    private const FLAG_COUNTRIES = ['XOF' => 'BJ', 'XAF' => 'CM', 'XCD' => 'AG', 'XCG' => 'CW',
        'ANG' => 'CW', 'XPF' => 'PF', 'XDR' => null];

    private const SYMBOLS = ['XOF' => 'FCFA', 'XAF' => 'FCFA', 'XPF' => '₣', 'EUR' => '€', 'USD' => '$',
        'CAD' => 'C$', 'NGN' => '₦', 'GHS' => 'GH₵', 'GBP' => '£', 'JPY' => '¥', 'CNY' => 'CN¥',
        'CNH' => 'CN¥', 'INR' => '₹', 'KRW' => '₩', 'RUB' => '₽', 'TRY' => '₺', 'UAH' => '₴',
        'VND' => '₫', 'ILS' => '₪', 'PHP' => '₱', 'THB' => '฿', 'BRL' => 'R$', 'ZAR' => 'R',
        'AUD' => 'A$', 'NZD' => 'NZ$', 'HKD' => 'HK$', 'SGD' => 'S$', 'TWD' => 'NT$', 'MXN' => 'MX$',
        'PLN' => 'zł', 'CZK' => 'Kč', 'HUF' => 'Ft', 'SEK' => 'kr', 'NOK' => 'kr', 'DKK' => 'kr',
        'ISK' => 'kr', 'KZT' => '₸', 'GEL' => '₾', 'AZN' => '₼', 'AMD' => '֏', 'KES' => 'KSh',
        'MAD' => 'DH', 'GNF' => 'FG', 'CRC' => '₡', 'PYG' => '₲', 'MNT' => '₮', 'KHR' => '៛', 'LAK' => '₭'];

    private const NAMES = [
        'AED' => 'Dirham des Émirats arabes unis', 'AFN' => 'Afghani afghan', 'ALL' => 'Lek albanais',
        'AMD' => 'Dram arménien', 'ANG' => 'Florin antillais', 'AOA' => 'Kwanza angolais',
        'ARS' => 'Peso argentin', 'AUD' => 'Dollar australien', 'AWG' => 'Florin arubais',
        'AZN' => 'Manat azerbaïdjanais', 'BAM' => 'Mark convertible bosniaque', 'BBD' => 'Dollar barbadien',
        'BDT' => 'Taka bangladais', 'BGN' => 'Lev bulgare', 'BHD' => 'Dinar bahreïni',
        'BIF' => 'Franc burundais', 'BMD' => 'Dollar bermudien', 'BND' => 'Dollar de Brunei',
        'BOB' => 'Boliviano bolivien', 'BRL' => 'Réal brésilien', 'BSD' => 'Dollar bahaméen',
        'BTN' => 'Ngultrum bhoutanais', 'BWP' => 'Pula botswanais', 'BYN' => 'Rouble biélorusse',
        'BZD' => 'Dollar bélizien', 'CAD' => 'Dollar canadien', 'CDF' => 'Franc congolais',
        'CHF' => 'Franc suisse', 'CLF' => 'Unité d\'investissement chilienne', 'CLP' => 'Peso chilien',
        'CNH' => 'Yuan chinois (offshore)', 'CNY' => 'Yuan chinois', 'COP' => 'Peso colombien',
        'CRC' => 'Colón costaricien', 'CUP' => 'Peso cubain', 'CVE' => 'Escudo cap-verdien',
        'CZK' => 'Couronne tchèque', 'DJF' => 'Franc djiboutien', 'DKK' => 'Couronne danoise',
        'DOP' => 'Peso dominicain', 'DZD' => 'Dinar algérien', 'EGP' => 'Livre égyptienne',
        'ERN' => 'Nakfa érythréen', 'ETB' => 'Birr éthiopien', 'EUR' => 'Euro',
        'FJD' => 'Dollar fidjien', 'FKP' => 'Livre des Îles Malouines', 'FOK' => 'Couronne féroïenne',
        'GBP' => 'Livre sterling', 'GEL' => 'Lari géorgien', 'GGP' => 'Livre de Guernesey',
        'GHS' => 'Cedi ghanéen', 'GIP' => 'Livre de Gibraltar', 'GMD' => 'Dalasi gambien',
        'GNF' => 'Franc guinéen', 'GTQ' => 'Quetzal guatémaltèque', 'GYD' => 'Dollar guyanien',
        'HKD' => 'Dollar de Hong Kong', 'HNL' => 'Lempira hondurien', 'HRK' => 'Kuna croate',
        'HTG' => 'Gourde haïtienne', 'HUF' => 'Forint hongrois', 'IDR' => 'Roupie indonésienne',
        'ILS' => 'Nouveau shekel israélien', 'IMP' => 'Livre mannoise', 'INR' => 'Roupie indienne',
        'IQD' => 'Dinar irakien', 'IRR' => 'Rial iranien', 'ISK' => 'Couronne islandaise',
        'JEP' => 'Livre de Jersey', 'JMD' => 'Dollar jamaïcain', 'JOD' => 'Dinar jordanien',
        'JPY' => 'Yen japonais', 'KES' => 'Shilling kényan', 'KGS' => 'Som kirghize',
        'KHR' => 'Riel cambodgien', 'KID' => 'Dollar de Kiribati', 'KMF' => 'Franc comorien',
        'KRW' => 'Won sud-coréen', 'KWD' => 'Dinar koweïtien', 'KYD' => 'Dollar des Îles Caïmans',
        'KZT' => 'Tenge kazakh', 'LAK' => 'Kip laotien', 'LBP' => 'Livre libanaise',
        'LKR' => 'Roupie srilankaise', 'LRD' => 'Dollar libérien', 'LSL' => 'Loti lésothien',
        'LYD' => 'Dinar libyen', 'MAD' => 'Dirham marocain', 'MDL' => 'Leu moldave',
        'MGA' => 'Ariary malgache', 'MKD' => 'Denar macédonien', 'MMK' => 'Kyat birman',
        'MNT' => 'Tugrik mongol', 'MOP' => 'Pataca macanaise', 'MRU' => 'Ouguiya mauritanien',
        'MUR' => 'Roupie mauricienne', 'MVR' => 'Rufiyaa maldivienne', 'MWK' => 'Kwacha malawien',
        'MXN' => 'Peso mexicain', 'MYR' => 'Ringgit malaisien', 'MZN' => 'Metical mozambicain',
        'NAD' => 'Dollar namibien', 'NGN' => 'Naira nigérian', 'NIO' => 'Córdoba nicaraguayen',
        'NOK' => 'Couronne norvégienne', 'NPR' => 'Roupie népalaise', 'NZD' => 'Dollar néo-zélandais',
        'OMR' => 'Rial omanais', 'PAB' => 'Balboa panaméen', 'PEN' => 'Sol péruvien',
        'PGK' => 'Kina papouan', 'PHP' => 'Peso philippin', 'PKR' => 'Roupie pakistanaise',
        'PLN' => 'Zloty polonais', 'PYG' => 'Guarani paraguayen', 'QAR' => 'Riyal qatari',
        'RON' => 'Leu roumain', 'RSD' => 'Dinar serbe', 'RUB' => 'Rouble russe',
        'RWF' => 'Franc rwandais', 'SAR' => 'Riyal saoudien', 'SBD' => 'Dollar des Îles Salomon',
        'SCR' => 'Roupie seychelloise', 'SDG' => 'Livre soudanaise', 'SEK' => 'Couronne suédoise',
        'SGD' => 'Dollar de Singapour', 'SHP' => 'Livre de Sainte-Hélène', 'SLE' => 'Leone sierra-léonais',
        'SLL' => 'Leone sierra-léonais (ancien)', 'SOS' => 'Shilling somalien', 'SRD' => 'Dollar surinamais',
        'SSP' => 'Livre sud-soudanaise', 'STN' => 'Dobra santoméen', 'SYP' => 'Livre syrienne',
        'SZL' => 'Lilangeni swazi', 'THB' => 'Baht thaïlandais', 'TJS' => 'Somoni tadjik',
        'TMT' => 'Manat turkmène', 'TND' => 'Dinar tunisien', 'TOP' => 'Paʻanga tongien',
        'TRY' => 'Livre turque', 'TTD' => 'Dollar de Trinité-et-Tobago', 'TVD' => 'Dollar de Tuvalu',
        'TWD' => 'Nouveau dollar de Taïwan', 'TZS' => 'Shilling tanzanien', 'UAH' => 'Hryvnia ukrainienne',
        'UGX' => 'Shilling ougandais', 'USD' => 'Dollar américain', 'UYU' => 'Peso uruguayen',
        'UZS' => 'Sum ouzbek', 'VES' => 'Bolivar vénézuélien', 'VND' => 'Dong vietnamien',
        'VUV' => 'Vatu vanuatais', 'WST' => 'Tala samoan', 'XAF' => 'Franc CFA BEAC',
        'XCD' => 'Dollar des Caraïbes orientales', 'XCG' => 'Florin caribéen',
        'XDR' => 'Droits de tirage spéciaux (FMI)', 'XOF' => 'Franc CFA BCEAO', 'XPF' => 'Franc Pacifique',
        'YER' => 'Rial yéménite', 'ZAR' => 'Rand sud-africain', 'ZMW' => 'Kwacha zambien',
        'ZWG' => 'Zimbabwe Gold', 'ZWL' => 'Dollar zimbabwéen',
    ];

    /** @var array<string, ?string>|null */
    private ?array $settings = null;

    public function __construct(private readonly PDO $pdo) {}

    // ============================================================
    // DEVISES
    // ============================================================

    /**
     * Devises actives, les six devises prioritaires en tête.
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $rows = $this->pdo->query(
            "SELECT code, name, symbol, flag, decimal_places
             FROM currencies
             WHERE is_active = 1
             ORDER BY FIELD(code, 'GHS', 'NGN', 'CAD', 'USD', 'EUR', 'XOF') DESC, code ASC"
        )->fetchAll();

        return array_map([$this, 'present'], $rows);
    }

    /** @return array<string, mixed>|null */
    public function find(string $code): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT code, name, symbol, flag, decimal_places
             FROM currencies WHERE code = :code AND is_active = 1'
        );
        $stmt->execute([':code' => $code]);
        $row = $stmt->fetch();

        return $row ? $this->present($row) : null;
    }

    /**
     * Ajoute les devises proposées par le fournisseur et encore inconnues.
     * Les devises existantes ne sont jamais modifiées.
     *
     * @param list<string> $codes
     */
    public function synchronize(array $codes): void
    {
        $known = array_flip($this->pdo->query('SELECT code FROM currencies')->fetchAll(PDO::FETCH_COLUMN));
        $stmt = $this->pdo->prepare(
            'INSERT INTO currencies (code, name, symbol, flag, decimal_places)
             VALUES (:code, :name, :symbol, :flag, :decimals)'
        );

        foreach ($codes as $code) {
            if (isset($known[$code]) || !isValidCurrencyCode($code) || in_array($code, self::WITHDRAWN, true)) {
                continue;
            }
            $stmt->execute([
                ':code' => $code,
                ':name' => self::NAMES[$code] ?? $code,
                ':symbol' => self::SYMBOLS[$code] ?? $code,
                ':flag' => $this->flagFor($code),
                ':decimals' => match (true) {
                    in_array($code, self::ZERO_DECIMALS, true) => 0,
                    in_array($code, self::THREE_DECIMALS, true) => 3,
                    default => 2,
                },
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        return [
            'code' => $row['code'],
            'name' => $row['name'],
            'symbol' => $row['symbol'],
            'flag' => $row['flag'],
            'decimal_places' => (int)$row['decimal_places'],
        ];
    }

    private function flagFor(string $code): ?string
    {
        $country = array_key_exists($code, self::FLAG_COUNTRIES)
            ? self::FLAG_COUNTRIES[$code]
            : substr($code, 0, 2);
        if ($country === null) {
            return null;
        }
        // Deux « indicateurs régionaux » Unicode forment un drapeau
        return mb_chr(0x1F1E6 + ord($country[0]) - 65, 'UTF-8')
            . mb_chr(0x1F1E6 + ord($country[1]) - 65, 'UTF-8');
    }

    // ============================================================
    // CALCULS
    // ============================================================

    /** Taux source → cible à partir des taux exprimés dans la même devise de base. */
    public function crossRate(string $baseToFrom, string $baseToTo): string
    {
        return roundDecimal(bcdiv($baseToTo, $baseToFrom, 30), 14);
    }

    /**
     * Montant converti, arrondi une seule fois, aux décimales de la devise cible.
     * La multiplication précède la division pour ne pas perdre de précision.
     */
    public function convert(string $amount, string $baseToFrom, string $baseToTo, int $decimals): string
    {
        return roundDecimal(bcdiv(bcmul($amount, $baseToTo, 30), $baseToFrom, 30), $decimals);
    }

    // ============================================================
    // HISTORIQUE DES CONVERSIONS
    // ============================================================

    /**
     * Enregistre une conversion. Une saisie progressive (10, 100, 1000…)
     * met à jour la dernière ligne au lieu d'en créer une par frappe.
     */
    public function recordConversion(
        string $clientHash,
        string $from,
        string $to,
        string $amount,
        string $rate,
        string $converted,
        ?int $sourceId
    ): void {
        $stmt = $this->pdo->prepare(
            'SELECT id, base_currency_code, quote_currency_code, converted_at
             FROM conversion_history WHERE client_token_hash = :client
             ORDER BY converted_at DESC, id DESC LIMIT 1'
        );
        $stmt->execute([':client' => $clientHash]);
        $last = $stmt->fetch();

        $values = [
            ':amount' => $amount,
            ':rate' => $rate,
            ':converted' => $converted,
            ':source' => $sourceId,
            ':now' => date('Y-m-d H:i:s'),
        ];

        if ($last && $last['base_currency_code'] === $from && $last['quote_currency_code'] === $to
            && time() - (int)strtotime($last['converted_at']) < self::HISTORY_MERGE_SECONDS
        ) {
            $this->pdo->prepare(
                'UPDATE conversion_history
                 SET amount = :amount, exchange_rate = :rate, converted_amount = :converted,
                     source_id = :source, converted_at = :now
                 WHERE id = :id'
            )->execute($values + [':id' => $last['id']]);
            return;
        }

        $this->pdo->prepare(
            'INSERT INTO conversion_history
                (client_token_hash, base_currency_code, quote_currency_code,
                 amount, exchange_rate, converted_amount, source_id, converted_at)
             VALUES (:client, :base, :quote, :amount, :rate, :converted, :source, :now)'
        )->execute($values + [':client' => $clientHash, ':base' => $from, ':quote' => $to]);
    }

    /** Supprime les conversions plus anciennes que la durée de conservation. */
    public function purgeConversions(int $days): int
    {
        $stmt = $this->pdo->prepare('DELETE FROM conversion_history WHERE converted_at < :limit');
        $stmt->execute([':limit' => date('Y-m-d H:i:s', time() - $days * 86400)]);
        return $stmt->rowCount();
    }

    /** @return list<array<string, mixed>> */
    public function conversionHistory(string $clientHash, int $limit): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ch.id, ch.amount, ch.exchange_rate, ch.converted_amount, ch.converted_at,
                    cb.code AS from_code, cb.flag AS from_flag, cb.decimal_places AS from_decimals,
                    cq.code AS to_code, cq.flag AS to_flag, cq.decimal_places AS to_decimals
             FROM conversion_history ch
             JOIN currencies cb ON cb.code = ch.base_currency_code
             JOIN currencies cq ON cq.code = ch.quote_currency_code
             WHERE ch.client_token_hash = :client
             ORDER BY ch.converted_at DESC, ch.id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':client', $clientHash);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn(array $r): array => [
            'id' => (int)$r['id'],
            'from' => ['code' => $r['from_code'], 'flag' => $r['from_flag'], 'decimal_places' => (int)$r['from_decimals']],
            'to' => ['code' => $r['to_code'], 'flag' => $r['to_flag'], 'decimal_places' => (int)$r['to_decimals']],
            'amount' => $r['amount'],
            'rate' => $r['exchange_rate'],
            'converted' => $r['converted_amount'],
            'converted_at' => toIsoDate($r['converted_at']),
        ], $stmt->fetchAll());
    }

    // ============================================================
    // FAVORIS
    // ============================================================

    /** @return list<array<string, mixed>> */
    public function favorites(string $clientHash): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.code, c.name, c.symbol, c.flag, c.decimal_places
             FROM favorites f
             JOIN currencies c ON c.code = f.currency_code
             WHERE f.client_token_hash = :client AND c.is_active = 1
             ORDER BY f.created_at ASC, f.id ASC'
        );
        $stmt->execute([':client' => $clientHash]);

        return array_map([$this, 'present'], $stmt->fetchAll());
    }

    /** Ajoute un favori. Retourne false si la devise y figurait déjà. */
    public function addFavorite(string $clientHash, string $code): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT IGNORE INTO favorites (client_token_hash, currency_code) VALUES (:client, :code)'
        );
        $stmt->execute([':client' => $clientHash, ':code' => $code]);
        return $stmt->rowCount() > 0;
    }

    /** Retire un favori. Retourne false s'il n'existait pas. */
    public function removeFavorite(string $clientHash, string $code): bool
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM favorites WHERE client_token_hash = :client AND currency_code = :code'
        );
        $stmt->execute([':client' => $clientHash, ':code' => $code]);
        return $stmt->rowCount() > 0;
    }

    // ============================================================
    // PARAMÈTRES
    // ============================================================

    public function setting(string $key, string $default): string
    {
        $this->settings ??= $this->pdo->query('SELECT setting_key, setting_value FROM app_settings')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        return $this->settings[$key] ?? $default;
    }
}
