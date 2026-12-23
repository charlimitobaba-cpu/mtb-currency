# MTB CURRENCY

Convertisseur de devises pour le **franc CFA BCEAO (XOF)** et toutes les devises proposées par le fournisseur de taux (161 à ce jour).

PHP 8.1+, MySQL 8+ ou MariaDB 10.6+, JavaScript et CSS natifs, sans framework.

## 1. Prérequis

- XAMPP avec **PHP 8.1 ou plus récent**
- Extensions PHP : `pdo_mysql`, `bcmath`, `curl`, `mbstring`, `openssl` (toutes actives par défaut sous XAMPP)
- Modules Apache : `mod_rewrite` et `mod_headers`
- Un accès Internet depuis le serveur, pour récupérer les taux

## 2. Installation sous XAMPP

### 2.1 Placer le projet

Copiez le dossier dans `C:\xampp\htdocs\mtb-currency\` (Windows), `/Applications/XAMPP/htdocs/` (macOS) ou `/opt/lampp/htdocs/` (Linux). Un autre nom de dossier fonctionne aussi.

### 2.2 Créer la base de données

1. Démarrez **Apache** et **MySQL** dans le panneau XAMPP.
2. Ouvrez [phpMyAdmin](http://localhost/phpmyadmin).
3. Créez d'abord une base `mtb_currency` (interclassement `utf8mb4_unicode_ci`), sélectionnez-la, puis importez `database/database.sql`.

Les 7 tables, les 6 devises prioritaires et les 2 sources de taux sont créées. Aucun taux n'est inséré : ils viennent tous du fournisseur.

### 2.3 Configurer l'application

1. Copiez `.env.example` vers `.env`.
2. Renseignez `DB_USER` et `DB_PASS` (sous XAMPP : `root`, sans mot de passe).
3. Générez la clé secrète et collez-la dans `CLIENT_TOKEN_SECRET` :

```
C:\xampp\php\php.exe -r "echo bin2hex(random_bytes(32));"
```

| Variable | Rôle |
|---|---|
| `APP_TIMEZONE` | Fuseau horaire (`Africa/Porto-Novo`) |
| `CACHE_DURATION_SECONDS` | Durée du cache des taux (900 s) |
| `RATE_REFRESH_MIN_SECONDS` | Délai minimal entre deux appels au fournisseur demandés depuis la page (3600 s) |
| `RATE_LIMIT_CONVERT_PER_MINUTE` | Conversions par minute et par visiteur |
| `SESSION_SECURE` | `true` en ligne : impose HTTPS et sécurise le cookie |
| `TRUST_PROXY` | `true` seulement derrière un proxy (Cloudflare…) |
| `HISTORY_RETENTION_DAYS` | Conservation des conversions des visiteurs (90 jours) |
| `SITE_PUBLISHER`, `SITE_CONTACT`, `SITE_HOST` | Éditeur, contact et hébergeur, affichés dans les mentions légales |

### 2.4 Récupérer les premiers taux

```
C:\xampp\php\php.exe C:\xampp\htdocs\mtb-currency\bin\update-rates.php
```

Le premier lancement enregistre les taux du jour, ajoute les devises du fournisseur et télécharge 90 jours d'historique (10 à 20 secondes).

### 2.5 Ouvrir l'application

<http://localhost/mtb-currency/>

## 3. Configuration d'Apache

Seul le dossier `public/` doit être visible. Les fichiers `.htaccess` fournis s'en chargent si `AllowOverride All` est actif pour `htdocs`, ce qui est le cas par défaut sous XAMPP. Vérification : <http://localhost/mtb-currency/.env> doit répondre **403**.

En production, faites pointer directement le site vers `public/` :

```apache
<VirtualHost *:80>
    ServerName mtb-currency.local
    DocumentRoot "C:/xampp/htdocs/mtb-currency/public"
    <Directory "C:/xampp/htdocs/mtb-currency/public">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Créez aussi un utilisateur MySQL dédié avec mot de passe, au lieu de `root`.

## 4. Fournisseurs de taux

| Priorité | Source | Rôle | Publication | Clé |
|---|---|---|---|---|
| 1 | [ExchangeRate-API](https://www.exchangerate-api.com/docs/free) (accès ouvert) | Taux courants, liste des devises | 1 fois par jour | Non |
| 2 | [Currency API](https://github.com/fawazahmed0/exchange-api) (fawazahmed0) | Secours et historique du graphique | 1 fois par jour | Non |

- Les deux sources utilisent l'USD comme base. Les autres paires sont calculées : `taux(A → B) = taux(USD → B) / taux(USD → A)`.
- ExchangeRate-API **exige un lien d'attribution** (présent en pied de page), limite les appels et interdit de redistribuer ses données.
- Le graphique n'utilise que la source 2, pour ne pas mélanger deux fournisseurs dans une même courbe.
- Avec un relevé par jour, la période « 24 h » n'a pas assez de points : elle reste masquée.
- Les sources et leur priorité se modifient dans la table `api_sources`.

### État des données

| Affichage | Signification |
|---|---|
| Données actualisées | Récupérées il y a moins de 15 minutes |
| Données en cache | Plus anciennes, mais publiées il y a moins de 36 heures |
| Données obsolètes | Publiées il y a plus de 36 heures |
| Service indisponible | Aucun taux utilisable |

## 5. Tâche planifiée (facultatif)

Deux passages par jour suffisent. Sans tâche planifiée, l'ouverture de la page actualise les taux s'ils sont obsolètes, et le bouton « Actualiser la conversion » permet de le faire à la demande.

Windows, dans une invite de commandes :

```
schtasks /Create /TN "MTB Currency" /SC HOURLY /MO 12 /TR "C:\xampp\php\php.exe C:\xampp\htdocs\mtb-currency\bin\update-rates.php"
```

Linux ou macOS (`crontab -e`) :

```
15 1,13 * * * php /chemin/vers/mtb-currency/bin/update-rates.php
```

## 6. Mise en ligne

1. **Hébergement :** PHP 8.1+, MySQL 8+ ou MariaDB 10.6+, `bcmath`, `curl`, cron, HTTPS et connexions sortantes autorisées.
2. **Fichiers :** envoyez le projet sans votre `.env` local, sans `mtb-currency.txt` ni le contenu de `storage/`. Le dossier `storage/` doit être accessible en écriture.
3. **Racine du site :** dirigez le domaine vers `public/`. Sous **Nginx**, c'est obligatoire : les `.htaccess` y sont ignorés.
4. **Base :** créez une base et un utilisateur dédié avec mot de passe, puis importez `database/database.sql`.
5. **`.env` :** partez de `.env.example`, avec une nouvelle `CLIENT_TOKEN_SECRET`, `SESSION_SECURE=true` et les trois lignes `SITE_*`.
6. **Taux :** lancez `bin/update-rates.php` une fois, puis programmez-le deux fois par jour.
7. **Contrôles :** `https://votre-domaine/.env` ne doit pas s'afficher, `http://` doit rediriger vers `https://`, et une conversion doit fonctionner depuis un téléphone.
8. **Sauvegardes :** activez la sauvegarde automatique de la base.

N'activez `SESSION_SECURE=true` qu'une fois le certificat HTTPS en place.

## 7. Navigateurs et appareils

Versions visées : Chrome, Edge et Opera 87+, Firefox 78+, Safari 14.1+ (iPhone et iPad compris), Samsung Internet 14+. La mise en page s'adapte de 320 px aux grands écrans.

Sur Android, une fois le site en HTTPS : menu de Chrome, puis **Ajouter à l'écran d'accueil**. L'application s'ouvre alors en plein écran. Une connexion reste nécessaire pour convertir.

## 8. En cas de problème

Les journaux sont dans `storage/logs/` : `api.log` (endpoints), `update-rates.log` (fournisseurs), `database.log` (connexion MySQL). La table `rate_update_logs` garde la trace de chaque actualisation.

## 9. Crédits

Drapeaux : [flag-icons](https://github.com/lipis/flag-icons), licence MIT (`public/assets/images/flags/LICENSE.txt`).

Globe : contours et positions des pays issus de [Natural Earth](https://www.naturalearthdata.com/), domaine public.
