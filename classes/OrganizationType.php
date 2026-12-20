<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/../config/database.php';

class OrganizationType {
    public const CROCE_ROSSA = 'CROCE_ROSSA';
    public const PROTEZIONE_CIVILE = 'PROTEZIONE_CIVILE';
    public const ANPAS = 'ANPAS';
    public const MISERICORDIE = 'MISERICORDIE';
    public const TERMS_VERSION = '2026-12-20';

    public static function all(): array {
        return [
            self::CROCE_ROSSA => ['label'=>'Croce Rossa','singular'=>'Comitato','plural'=>'Comitati','pma'=>true,'primary'=>'#E30613','dark'=>'#b2040f','accent'=>'#fee2e2','on_primary'=>'#ffffff'],
            self::PROTEZIONE_CIVILE => ['label'=>'Protezione Civile','singular'=>'Organizzazione','plural'=>'Organizzazioni','pma'=>false,'primary'=>'#0057a8','dark'=>'#003d75','accent'=>'#ffcc00','on_primary'=>'#ffffff'],
            self::ANPAS => ['label'=>'ANPAS','singular'=>'Associazione','plural'=>'Associazioni','pma'=>true,'primary'=>'#007a3d','dark'=>'#005c2e','accent'=>'#e6f4ec','on_primary'=>'#ffffff'],
            self::MISERICORDIE => ['label'=>'Misericordie','singular'=>'Misericordia','plural'=>'Misericordie','pma'=>true,'primary'=>'#6d28d9','dark'=>'#4c1d95','accent'=>'#ede9fe','on_primary'=>'#ffffff'],
        ];
    }
    public static function normalize(?string $type): string {
        $type = strtoupper(trim((string)$type));
        return isset(self::all()[$type]) ? $type : self::CROCE_ROSSA;
    }
    public static function isValid(?string $type): bool { return isset(self::all()[strtoupper(trim((string)$type))]); }
    public static function meta(?string $type): array { return self::all()[self::normalize($type)]; }
    public static function label(?string $type): string { return self::meta($type)['label']; }
    public static function singular(?string $type): string { return self::meta($type)['singular']; }
    public static function plural(?string $type): string { return self::meta($type)['plural']; }
    public static function pmaAllowed(?string $type): bool { return (bool)self::meta($type)['pma']; }
    public static function cssClass(?string $type): string { return 'org-' . strtolower(str_replace('_','-',self::normalize($type))); }

    public static function ensureSchema(): void {
        static $done=false; if($done) return; $done=true;
        $pdo=DB::pdo();
        $col=$pdo->query("SHOW COLUMNS FROM comitati LIKE 'tipo_organizzazione'");
        if(!$col || !$col->fetch()) {
            $pdo->exec("ALTER TABLE comitati ADD COLUMN tipo_organizzazione VARCHAR(32) NOT NULL DEFAULT 'CROCE_ROSSA', ADD INDEX idx_comitati_tipo_attivo (tipo_organizzazione, attivo, nome)");
        }
        $pdo->exec("UPDATE comitati SET tipo_organizzazione='CROCE_ROSSA' WHERE tipo_organizzazione IS NULL OR tipo_organizzazione='' OR tipo_organizzazione NOT IN ('CROCE_ROSSA','PROTEZIONE_CIVILE','ANPAS','MISERICORDIE')");
        $pdo->exec("CREATE TABLE IF NOT EXISTS richieste_attivazione (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            tipo_organizzazione VARCHAR(32) NOT NULL,
            denominazione VARCHAR(255) NOT NULL,
            codice_fiscale VARCHAR(32) NULL,
            partita_iva VARCHAR(32) NULL,
            indirizzo VARCHAR(255) NOT NULL,
            cap VARCHAR(10) NULL,
            comune VARCHAR(120) NOT NULL,
            provincia VARCHAR(10) NOT NULL,
            regione VARCHAR(80) NOT NULL,
            elenco_ufficiale VARCHAR(255) NOT NULL,
            riferimento_elenco VARCHAR(255) NOT NULL,
            presidente VARCHAR(190) NOT NULL,
            referente VARCHAR(190) NOT NULL,
            email VARCHAR(190) NOT NULL,
            telefono VARCHAR(60) NOT NULL,
            sito_web VARCHAR(255) NULL,
            volontari INT NULL,
            mezzi INT NULL,
            radio INT NULL,
            dichiarazione_autorizzazione TINYINT(1) NOT NULL DEFAULT 0,
            accettazione_termini TINYINT(1) NOT NULL DEFAULT 0,
            termini_versione VARCHAR(20) NOT NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'nuova',
            note_admin TEXT NULL,
            tenant_id INT NULL,
            admin_user_id INT NULL,
            reviewed_by INT NULL,
            reviewed_at DATETIME NULL,
            ip_hash CHAR(64) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_richieste_stato (stato, created_at),
            INDEX idx_richieste_tipo (tipo_organizzazione, stato),
            INDEX idx_richieste_cf (codice_fiscale),
            INDEX idx_richieste_piva (partita_iva),
            INDEX idx_richieste_email (email)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS richieste_attivazione_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            ip_hash CHAR(64) NOT NULL,
            email_hash CHAR(64) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_richieste_attempt_ip (ip_hash, created_at),
            INDEX idx_richieste_attempt_email (email_hash, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
}
