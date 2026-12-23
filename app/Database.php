<?php
declare(strict_types=1);

/**
 * MTB CURRENCY — Connexion PDO sécurisée
 * Singleton de connexion à la base MySQL en UTF-8.
 */
final class Database
{
    private static ?PDO $instance = null;

    private function __construct() {}

    /**
     * Retourne l'instance PDO unique.
     */
    public static function pdo(): PDO
    {
        if (self::$instance === null) {
            self::$instance = self::createConnection();
        }
        return self::$instance;
    }

    /**
     * Crée une nouvelle connexion PDO avec les paramètres de configuration.
     */
    private static function createConnection(): PDO
    {
        $host = Config::require('DB_HOST');
        $port = Config::getInt('DB_PORT', 3306);
        $name = Config::require('DB_NAME');
        $user = Config::require('DB_USER');
        $pass = Config::get('DB_PASS', '') ?? '';
        $charset = Config::get('DB_CHARSET', 'utf8mb4') ?? 'utf8mb4';

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=%s',
            $host,
            $port,
            $name,
            $charset
        );

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => true,
        ];

        try {
            $pdo = new PDO($dsn, $user, $pass, $options);
            // Même fuseau horaire pour PHP et MySQL
            $pdo->exec('SET time_zone = ' . $pdo->quote(date('P')));
            return $pdo;
        } catch (PDOException $e) {
            appLog('database', 'error', 'Erreur de connexion à la base de données : ' . $e->getMessage());
            throw new RuntimeException('Connexion à la base de données impossible.');
        }
    }

    /**
     * Empêche le clonage.
     */
    private function __clone() {}
}