<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Fase 0 PMA: isolamento, permessi minimi, integrita' e storia append-only.
require_once __DIR__ . '/User.php';
if (is_file(__DIR__ . '/Tenant.php')) require_once __DIR__ . '/Tenant.php';

class PmaFase0
{
    public static function isHub(): bool { return class_exists('Tenant', false); }
    public static function tenantId(): ?int { return self::isHub() ? Tenant::getCurrentId() : null; }
    public static function isManager(): bool { return User::isManager(); }
    public static function isOperator(): bool { return User::isOperator(); }
    public static function canAggregate(): bool { return User::canRead(); }
    public static function canClinicalRead(): bool { return self::isManager() || self::isOperator(); }
    public static function canGate(): bool { return self::canClinicalRead(); }
    public static function canClinicalWrite(): bool { return self::canClinicalRead(); }
    public static function canPrescribe(): bool { return self::canClinicalRead(); }
    public static function canAdminister(): bool { return self::canClinicalRead(); }
    public static function canClose(): bool { return self::isManager(); }
    public static function canReopen(): bool { return self::isManager(); }
    public static function canCorrectIdentity(): bool { return self::canClinicalRead(); }
    public static function canExport(): bool { return self::canClinicalRead(); }
    public static function canSeeNamesOnMonitor(): bool { return self::isManager(); }
    // Su scheda chiusa identita/addendum sono correzioni storiche: solo responsabile/admin.
    public static function canModifyClosedRecord(): bool { return self::isManager(); }

    private static function columnExists(PDO $pdo, string $table, string $column): bool {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
        $st->execute([$table, $column]);
        return (int)$st->fetchColumn() > 0;
    }
    private static function tableExists(PDO $pdo, string $table): bool {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    }
    private static function addColumn(PDO $pdo, string $table, string $column, string $definition): void {
        if (self::tableExists($pdo, $table) && !self::columnExists($pdo, $table, $column)) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        }
    }
    private static function indexExists(PDO $pdo, string $table, string $index): bool {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?");
        $st->execute([$table, $index]);
        return (int)$st->fetchColumn() > 0;
    }
    private static function addIndex(PDO $pdo, string $table, string $index, string $definition): void {
        if (self::tableExists($pdo, $table) && !self::indexExists($pdo, $table, $index)) {
            try { $pdo->exec("ALTER TABLE `$table` ADD $definition"); } catch (Throwable $e) { error_log('PMA Fase0 indice non creato '.$table.'.'.$index.': '.$e->getMessage()); }
        }
    }

    private static bool $schemaChecked = false;

    public static function ensureSchema(PDO $pdo): void
    {
        // Fast path: migrazione v2 gia' applicata, nessuna DDL ne' backfill a ogni lettura.
        if (self::$schemaChecked) return;
        if (self::tableExists($pdo, 'pma_schema_migrations')) {
            $st = $pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase0_v2'");
            $st->execute();
            if ((int)$st->fetchColumn() === 1) { self::$schemaChecked = true; return; }
        }
        $lock = $pdo->query("SELECT GET_LOCK('pma_fase0_schema', 10)")->fetchColumn();
        if ((int)$lock !== 1) throw new RuntimeException('Migrazione PMA in corso su altra richiesta.');
        try {
            if (self::tableExists($pdo, 'pma_schema_migrations')) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase0_v2'");
                $st->execute();
                if ((int)$st->fetchColumn() === 1) { self::$schemaChecked = true; return; }
            }
            self::ensureSchemaLocked($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS pma_schema_migrations (
                migration_key VARCHAR(60) PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO pma_schema_migrations (migration_key) VALUES ('pma_fase0_v2')");
            self::$schemaChecked = true;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('pma_fase0_schema')");
        }
    }

    private static function ensureSchemaLocked(PDO $pdo): void
    {
        // Tabelle base: stessa definizione storica, poi espansione idempotente.
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_pazienti (
            id INT AUTO_INCREMENT PRIMARY KEY, event_id INT NOT NULL, codice_pma VARCHAR(30) NULL,
            cognome VARCHAR(100) NOT NULL DEFAULT 'Ignoto', nome VARCHAR(100) NOT NULL DEFAULT 'Ignoto',
            codice_fiscale VARCHAR(16) NULL, data_nascita DATE NULL, sesso ENUM('M','F','N.D.') DEFAULT 'N.D.',
            eta_presunta INT NULL, segni_particolari TEXT NULL, is_contaminato TINYINT(1) DEFAULT 0,
            is_decontaminato TINYINT(1) DEFAULT 1,
            codice_triage_ingresso ENUM('P1','P2','P3','P0') NOT NULL DEFAULT 'P3',
            codice_triage_attuale ENUM('P1','P2','P3','P0') NOT NULL DEFAULT 'P3',
            stato_coscienza_avpu ENUM('Alert','Verbal','Pain','Unresponsive') DEFAULT 'Alert',
            mezzo_arrivo VARCHAR(100) NULL, stato_paziente VARCHAR(50) DEFAULT 'IN_ATTESA',
            esito_uscita VARCHAR(50) NULL, ospedale_destinazione VARCHAR(150) NULL,
            vettore_evacuazione VARCHAR(100) NULL, codice_assegnazione VARCHAR(50) NULL,
            codice_scheda_areu VARCHAR(50) NULL, codice_colore_missione VARCHAR(20) NULL,
            codice_colore_uscita VARCHAR(20) NULL, note_chiusura TEXT NULL,
            ora_ingresso DATETIME DEFAULT CURRENT_TIMESTAMP, ora_evacuazione DATETIME NULL,
            medico_responsabile_id INT NULL, peso DECIMAL(5,2) NULL, altezza INT NULL,
            allergie TEXT NULL, patologie_croniche TEXT NULL, terapie_corso TEXT NULL,
            sintomi TEXT NULL, diagnosi TEXT NULL, trattamenti TEXT NULL,
            INDEX idx_pma_event (event_id, stato_paziente)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_diario_clinico (
            id INT AUTO_INCREMENT PRIMARY KEY, paziente_id INT NOT NULL,
            codice_triage_momento ENUM('P1','P2','P3','P0') NOT NULL,
            pa_sistolica INT NULL, pa_diastolica INT NULL, frequenza_cardiaca INT NULL,
            frequenza_respiratoria INT NULL, spo2_aria INT NULL, spo2_o2 INT NULL, gcs INT NULL,
            temperatura DECIMAL(4,1) NULL, etco2 DECIMAL(4,1) NULL, glicemia INT NULL, dolore INT NULL,
            note_evoluzione TEXT NULL, operatore_id INT NOT NULL, operatore_nome VARCHAR(150) NOT NULL,
            operatore_ruolo VARCHAR(50) NOT NULL, created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pma_diario_paziente (paziente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_prescrizioni (
            id INT AUTO_INCREMENT PRIMARY KEY, paziente_id INT NOT NULL, farmaco VARCHAR(150) NOT NULL,
            dose_prescritta VARCHAR(100) NULL, via_somministrazione VARCHAR(50) NULL,
            medico_id INT NULL, medico_nome VARCHAR(150) NULL, stato VARCHAR(50) DEFAULT 'da_somministrare',
            somministrata_da_id INT NULL, somministrata_da_nome VARCHAR(150) NULL,
            registrato_da_id INT NULL, registrato_da_nome VARCHAR(150) NULL,
            data_ora_prescrizione DATETIME DEFAULT CURRENT_TIMESTAMP, data_ora_somministrazione DATETIME NULL,
            INDEX idx_pma_prescrizioni_paziente (paziente_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        foreach ([
            'comitato_id' => 'INT NULL',
            'identita_stato' => "VARCHAR(20) NOT NULL DEFAULT 'IGNOTA'",
            'operatore_gate_id' => 'INT NULL',
            'operatore_gate_nome' => 'VARCHAR(150) NULL',
            'medico_responsabile_volunteer_id' => 'INT NULL',
            'chiuso_at' => 'DATETIME NULL',
            'chiuso_da_user_id' => 'INT NULL',
            'riaperta_at' => 'DATETIME NULL',
            'riaperta_da_user_id' => 'INT NULL',
            'riapertura_motivo' => 'TEXT NULL',
            'client_request_id' => 'CHAR(36) NULL',
            'version' => 'INT NOT NULL DEFAULT 1',
            'created_at' => 'DATETIME NULL',
            'updated_at' => 'DATETIME NULL',
        ] as $col => $def) self::addColumn($pdo, 'pma_pazienti', $col, $def);
        foreach ([
            'client_request_id' => 'CHAR(36) NULL',
            'recorded_at' => 'DATETIME NULL',
        ] as $col => $def) self::addColumn($pdo, 'pma_diario_clinico', $col, $def);
        foreach ([
            'medico_volunteer_id' => 'INT NULL',
            'somministrata_da_volunteer_id' => 'INT NULL',
            'client_request_id' => 'CHAR(36) NULL',
            'annullata_at' => 'DATETIME NULL',
            'annullata_da_user_id' => 'INT NULL',
            'annullamento_motivo' => 'TEXT NULL',
            'created_at' => 'DATETIME NULL',
            'updated_at' => 'DATETIME NULL',
        ] as $col => $def) self::addColumn($pdo, 'pma_prescrizioni', $col, $def);

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_addenda (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL,
            tipo VARCHAR(30) NOT NULL,
            motivo TEXT NULL,
            payload_json LONGTEXT NULL,
            autore_user_id INT NULL,
            autore_nome VARCHAR(150) NULL,
            autore_ruolo VARCHAR(50) NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_addenda_sync_uuid (sync_uuid),
            UNIQUE KEY uq_pma_addenda_client_request (client_request_id),
            INDEX idx_pma_addenda_paziente (paziente_id, recorded_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_somministrazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL,
            prescrizione_id BIGINT UNSIGNED NULL,
            paziente_id INT NOT NULL,
            tipo VARCHAR(20) NOT NULL DEFAULT 'SOMMINISTRAZIONE',
            stato VARCHAR(20) NOT NULL DEFAULT 'VALIDA',
            somministrata_da_volunteer_id INT NULL,
            somministrata_da_nome VARCHAR(150) NULL,
            registrato_da_user_id INT NULL,
            registrato_da_nome VARCHAR(150) NULL,
            dose_snapshot VARCHAR(100) NULL,
            via_snapshot VARCHAR(50) NULL,
            data_ora_somministrazione DATETIME NULL,
            correzione_di_uuid CHAR(36) NULL,
            motivo_correzione TEXT NULL,
            legacy_prescrizione_id BIGINT UNSIGNED NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_somm_sync_uuid (sync_uuid),
            UNIQUE KEY uq_pma_somm_legacy (legacy_prescrizione_id),
            UNIQUE KEY uq_pma_somm_client_request (client_request_id),
            INDEX idx_pma_somm_prescrizione (prescrizione_id, recorded_at),
            INDEX idx_pma_somm_paziente (paziente_id, recorded_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Backfill non distruttivi.
        if (self::isHub() && self::columnExists($pdo, 'events', 'comitato_id')) {
            // L'evento e' autoritativo per il tenant del paziente.
            $pdo->exec("UPDATE pma_pazienti p JOIN events e ON e.id=p.event_id SET p.comitato_id=e.comitato_id WHERE p.comitato_id IS NULL OR p.comitato_id<>e.comitato_id");
        }
        // Legacy: il default 'IGNOTA' marcava anche pazienti noti. Correzione una tantum
        // (marker v2), senza sovrascrivere correzioni identita' gia' tracciate in addendum.
        $pdo->exec("UPDATE pma_pazienti p SET identita_stato='NOTA'
            WHERE (identita_stato IS NULL OR identita_stato='' OR identita_stato='IGNOTA')
              AND NOT (LOWER(TRIM(COALESCE(cognome,''))) IN ('','ignoto') AND LOWER(TRIM(COALESCE(nome,''))) IN ('','ignoto'))
              AND NOT EXISTS (SELECT 1 FROM pma_addenda a WHERE a.paziente_id=p.id AND a.tipo='IDENTITA')");
        $pdo->exec("UPDATE pma_pazienti SET identita_stato='IGNOTA'
            WHERE (identita_stato IS NULL OR identita_stato='')
              AND LOWER(TRIM(COALESCE(cognome,''))) IN ('','ignoto') AND LOWER(TRIM(COALESCE(nome,''))) IN ('','ignoto')");
        // Ora diario legacy/sincronizzata: recorded_at allineato a created_at se assente.
        $pdo->exec("UPDATE pma_diario_clinico SET recorded_at=created_at WHERE recorded_at IS NULL AND created_at IS NOT NULL");
        // Attivazione PMA autoritativa da is_pma_active. Backfill legacy sicuro, una tantum:
        // solo eventi con pazienti PMA reali o flag legacy pma_attivo=1; mai Protezione Civile.
        // Un evento emergenza senza pazienti e senza flag NON viene attivato dal tipo.
        if (self::columnExists($pdo, 'events', 'is_pma_active')) {
            $legacyFlag = self::columnExists($pdo, 'events', 'pma_attivo') ? " OR COALESCE(e.pma_attivo,0)=1" : "";
            if (self::isHub() && self::columnExists($pdo, 'comitati', 'tipo_organizzazione')) {
                $pdo->exec("UPDATE events e JOIN comitati c ON c.id=e.comitato_id SET e.is_pma_active=1
                    WHERE COALESCE(e.is_pma_active,0)=0
                      AND COALESCE(c.tipo_organizzazione,'CROCE_ROSSA')<>'PROTEZIONE_CIVILE'
                      AND (EXISTS (SELECT 1 FROM pma_pazienti p WHERE p.event_id=e.id)$legacyFlag)");
            } else {
                $pdo->exec("UPDATE events e SET e.is_pma_active=1
                    WHERE COALESCE(e.is_pma_active,0)=0
                      AND (EXISTS (SELECT 1 FROM pma_pazienti p WHERE p.event_id=e.id)$legacyFlag)");
            }
        }
        $pdo->exec("UPDATE pma_pazienti SET chiuso_at=ora_evacuazione WHERE stato_paziente='CHIUSO' AND chiuso_at IS NULL");
        $pdo->exec("UPDATE pma_pazienti SET created_at=ora_ingresso WHERE created_at IS NULL");
        if (self::tableExists($pdo, 'volunteers')) {
            $pdo->exec("UPDATE pma_prescrizioni pr JOIN volunteers v ON v.id=pr.medico_id SET pr.medico_volunteer_id=pr.medico_id WHERE pr.medico_volunteer_id IS NULL AND pr.medico_id IS NOT NULL");
            $pdo->exec("UPDATE pma_prescrizioni pr JOIN volunteers v ON v.id=pr.somministrata_da_id SET pr.somministrata_da_volunteer_id=pr.somministrata_da_id WHERE pr.somministrata_da_volunteer_id IS NULL AND pr.somministrata_da_id IS NOT NULL");
            $pdo->exec("UPDATE pma_pazienti p JOIN volunteers v ON v.id=p.medico_responsabile_id SET p.medico_responsabile_volunteer_id=p.medico_responsabile_id WHERE p.medico_responsabile_volunteer_id IS NULL AND p.medico_responsabile_id IS NOT NULL");
        }
        $pdo->exec("INSERT IGNORE INTO pma_somministrazioni
            (prescrizione_id,paziente_id,tipo,stato,somministrata_da_volunteer_id,somministrata_da_nome,registrato_da_user_id,registrato_da_nome,dose_snapshot,via_snapshot,data_ora_somministrazione,legacy_prescrizione_id,recorded_at,created_at)
            SELECT id,paziente_id,'SOMMINISTRAZIONE','VALIDA',somministrata_da_volunteer_id,somministrata_da_nome,registrato_da_id,registrato_da_nome,dose_prescritta,via_somministrazione,data_ora_somministrazione,id,COALESCE(data_ora_somministrazione,NOW()),COALESCE(data_ora_somministrazione,NOW())
            FROM pma_prescrizioni pr WHERE pr.stato='somministrato' AND NOT EXISTS (SELECT 1 FROM pma_somministrazioni sx WHERE sx.prescrizione_id=pr.id)");

        self::addIndex($pdo, 'pma_pazienti', 'idx_pma_event_triage', 'INDEX idx_pma_event_triage (event_id, stato_paziente, codice_triage_attuale)');
        self::addIndex($pdo, 'pma_pazienti', 'uq_pma_client_request', 'UNIQUE INDEX uq_pma_client_request (client_request_id)');
        self::addIndex($pdo, 'pma_diario_clinico', 'uq_pma_diario_client_request', 'UNIQUE INDEX uq_pma_diario_client_request (client_request_id)');
        self::addIndex($pdo, 'pma_prescrizioni', 'uq_pma_presc_client_request', 'UNIQUE INDEX uq_pma_presc_client_request (client_request_id)');
        // Unicita' codice per evento solo se i legacy non la impediscono.
        $dup = $pdo->query("SELECT COUNT(*) FROM (SELECT event_id,codice_pma FROM pma_pazienti WHERE codice_pma IS NOT NULL AND codice_pma<>'' GROUP BY event_id,codice_pma HAVING COUNT(*)>1) d")->fetchColumn();
        if ((int)$dup === 0) {
            self::addIndex($pdo, 'pma_pazienti', 'uq_pma_codice_evento', 'UNIQUE INDEX uq_pma_codice_evento (event_id, codice_pma)');
        } else {
            error_log('PMA Fase0: indice unico codice/evento non creato per duplicati legacy: '.$dup);
        }
    }

    public static function event(PDO $pdo, int $eventId, bool $forWrite = false): ?array
    {
        if ($eventId <= 0) return null;
        $sql = "SELECT * FROM events WHERE id=?";
        $params = [$eventId];
        if (self::isHub()) {
            $tenantId = self::tenantId();
            if ($tenantId === null) return null;
            $sql .= " AND comitato_id=?";
            $params[] = $tenantId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $event = $st->fetch(PDO::FETCH_ASSOC);
        if (!$event) return null;
        if (!empty($event['archived_at'])) return null;
        // Autoritativo: solo is_pma_active (il tipo evento non attiva il PMA).
        // pma_attivo e' solo fallback se la colonna moderna non esiste nello schema.
        $pmaActive = array_key_exists('is_pma_active', $event)
            ? !empty($event['is_pma_active'])
            : !empty($event['pma_attivo']);
        if (!$pmaActive) return null;
        if ($forWrite && strcasecmp((string)($event['stato'] ?? ''), 'Terminato') === 0) return null;
        return $event;
    }

    public static function patient(PDO $pdo, int $patientId, int $eventId, bool $forUpdate = false): ?array
    {
        $sql = "SELECT p.* FROM pma_pazienti p JOIN events e ON e.id=p.event_id WHERE p.id=? AND p.event_id=?";
        $params = [$patientId, $eventId];
        if (self::isHub()) { $sql .= " AND e.comitato_id=? AND (p.comitato_id IS NULL OR p.comitato_id=?)"; $params[] = self::tenantId(); $params[] = self::tenantId(); }
        if ($forUpdate) $sql .= " FOR UPDATE";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function prescription(PDO $pdo, int $prescriptionId, int $eventId, bool $forUpdate = false): ?array
    {
        $sql = "SELECT pr.*, p.event_id, p.stato_paziente AS paziente_stato, p.codice_pma
                FROM pma_prescrizioni pr JOIN pma_pazienti p ON p.id=pr.paziente_id
                JOIN events e ON e.id=p.event_id WHERE pr.id=? AND p.event_id=?";
        $params = [$prescriptionId, $eventId];
        if (self::isHub()) { $sql .= " AND e.comitato_id=? AND (p.comitato_id IS NULL OR p.comitato_id=?)"; $params[] = self::tenantId(); $params[] = self::tenantId(); }
        if ($forUpdate) $sql .= " FOR UPDATE";
        $st = $pdo->prepare($sql);
        $st->execute($params);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function clinicians(PDO $pdo, int $eventId): array
    {
        $tenantSql = '';
        $params = [$eventId];
        if (self::isHub() && self::columnExists($pdo, 'volunteers', 'comitato_id')) {
            $tenantSql = ' AND v.comitato_id=?';
            $params[] = self::tenantId();
        }
        $archivedSql = self::columnExists($pdo, 'volunteers', 'archived_at') ? ' AND v.archived_at IS NULL' : '';
        $st = $pdo->prepare("SELECT DISTINCT v.id,v.cognome,v.nome,v.specializzazione
            FROM volunteers v JOIN event_volunteers ev ON ev.volunteer_id=v.id
            WHERE ev.event_id=? $tenantSql $archivedSql
              AND (LOWER(TRIM(v.specializzazione)) LIKE '%medico%'
                OR LOWER(TRIM(v.specializzazione)) LIKE '%infermier%'
                OR LOWER(TRIM(v.specializzazione)) LIKE '%soccorritor%'
                OR LOWER(TRIM(v.specializzazione)) LIKE '%sanitar%')
            ORDER BY v.cognome,v.nome");
        $st->execute($params);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function clinicianById(array $clinicians, int $id, string $kind = 'any'): ?array
    {
        foreach ($clinicians as $v) {
            if ((int)$v['id'] !== $id) continue;
            $spec = strtolower((string)($v['specializzazione'] ?? ''));
            if ($kind === 'medico' && strpos($spec, 'medico') === false) return null;
            if ($kind === 'somministratore' && strpos($spec, 'medico') === false && strpos($spec, 'infermier') === false) return null;
            return $v;
        }
        return null;
    }

    public static function auditRead(string $action, $entityId, string $details = ''): void
    {
        $key = 'pma_audit_' . $action . '_' . (string)$entityId;
        $now = time();
        if (!empty($_SESSION[$key]) && ($now - (int)$_SESSION[$key]) < 60) return;
        $_SESSION[$key] = $now;
        User::audit($action, 'pma', $entityId, $details);
    }

    public static function requestId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
    public static function validRequestId($value): ?string
    {
        $value = trim((string)$value);
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) ? strtolower($value) : null;
    }

    public static function addendum(PDO $pdo, int $patientId, string $tipo, ?string $motivo, array $payload, ?string $requestId = null): void
    {
        $pdo->prepare("INSERT INTO pma_addenda
            (paziente_id,tipo,motivo,payload_json,autore_user_id,autore_nome,autore_ruolo,client_request_id,recorded_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,NOW(),NOW())")
            ->execute([$patientId,$tipo,$motivo,json_encode($payload, JSON_UNESCAPED_UNICODE),
                isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
                $_SESSION['nome'] ?? null, $_SESSION['role'] ?? null, $requestId]);
    }

    public static function validateDateTime($value, bool $allowFuture = false): ?string
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        $dt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $value)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $value)
            ?: DateTimeImmutable::createFromFormat('Y-m-d H:i', $value);
        if (!$dt) return false;
        if (!$allowFuture && $dt > new DateTimeImmutable('+5 minutes')) return false;
        return $dt->format('Y-m-d H:i:s');
    }

    public static function intInRange($value, int $min, int $max, string $label, ?string &$error): ?int
    {
        if ($value === null || $value === '') return null;
        if (!is_numeric($value) || (string)(int)$value !== (string)trim((string)$value)) { $error = "$label non valido."; return null; }
        $n = (int)$value;
        if ($n < $min || $n > $max) { $error = "$label fuori intervallo ($min-$max)."; return null; }
        return $n;
    }
    public static function floatInRange($value, float $min, float $max, string $label, ?string &$error): ?float
    {
        if ($value === null || $value === '') return null;
        $value = str_replace(',', '.', trim((string)$value));
        if (!is_numeric($value)) { $error = "$label non valido."; return null; }
        $n = (float)$value;
        if ($n < $min || $n > $max) { $error = "$label fuori intervallo ($min-$max)."; return null; }
        return $n;
    }
}
