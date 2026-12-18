<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors

/**
 * Connessione database GEEM Hub.
 *
 * Le credenziali NON vanno scritte in questo file. Usare variabili
 * d'ambiente (GEEM_DB_HOST, GEEM_DB_PORT, GEEM_DB_NAME, GEEM_DB_USER,
 * GEEM_DB_PASSWORD) oppure copiare config/local.example.php in
 * config/local.php (escluso da Git) e compilarlo sul server.
 */
class DB
{
    private static ?PDO $pdo = null;

    public static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $local = [];
        $localFile = __DIR__ . '/local.php';
        if (is_file($localFile)) {
            $loaded = require $localFile;
            if (is_array($loaded)) {
                $local = $loaded;
            }
        }

        $get = static function (string $env, string $key, string $default = '') use ($local): string {
            $value = getenv($env);
            if ($value !== false && $value !== '') {
                return $value;
            }
            return isset($local[$key]) ? (string)$local[$key] : $default;
        };

        $host = $get('GEEM_DB_HOST', 'host', 'localhost');
        $port = $get('GEEM_DB_PORT', 'port', '3306');
        $name = $get('GEEM_DB_NAME', 'name');
        $user = $get('GEEM_DB_USER', 'user');
        $password = $get('GEEM_DB_PASSWORD', 'password');

        if ($name === '' || $user === '') {
            throw new RuntimeException(
                'Configurazione database mancante: imposta le variabili GEEM_DB_* oppure crea config/local.php da config/local.example.php.'
            );
        }

        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $name);
        self::$pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);

        return self::$pdo;
    }
}
