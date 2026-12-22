<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Fase 3 PMA: evacuazioni, handover SBAR, logistica operativa, comunicazioni,
// moduli cartacei e trascrizioni. Solo backend: nessuna UI, nessuna
// pubblicazione, nessun invio esterno da qui (le comunicazioni sono solo
// registrate, mai trasmesse).
//
// Principi, coerenti con Fase 0/1/2:
//  - stesso file per GEEM e GEEM Hub: tenant detection via PmaFase0
//    (classe Tenant presente = Hub); comitato_id su ogni tabella e join su
//    events in ogni lettura/scrittura (isolamento tenant);
//  - Protezione Civile e' bloccata a monte (is_pma_active in pma.php) e qui
//    ogni metodo riverifica evento/PMA con PmaFase0::event(): un evento non
//    PMA, archiviato o di altro tenant non e' mai raggiungibile;
//  - schema expand-only idempotente con marker 'pma_fase3_v1', tabelle con
//    prefisso pma_, nessuna ALTER distruttiva, nessun backfill inventato;
//  - registri append-only: evacuazioni, handover, item logistici, moduli e
//    trascrizioni sono snapshot per *_uuid (ogni transizione/aggiornamento e'
//    una nuova riga con supersedes_uuid = sync_uuid della riga sostituita);
//    movimenti logistici e comunicazioni sono ledger append-only. Nessuna
//    riga Fase 3 viene mai aggiornata o cancellata da questo backend;
//  - ogni riga ha sync_uuid (identita' stabile per sync GEEM<->Hub),
//    client_request_id unico (idempotenza dei POST), comitato_id, event_id,
//    operatore user+nome+ruolo, recorded_at (ora dichiarata dell'evento
//    operativo) e created_at (ora di inserimento);
//  - ruoli: viewer (sola lettura) vede solo aggregati e liste minimizzate
//    (dashboard con $viewer=true, mai nomi/note/contatti); operator scrive
//    l'operativo; manager (responsabile/admin) fa configurazione (codice/
//    categoria/soglia item esistenti), override transizioni, annullamenti
//    critici, correzioni di giacenza e verifica trascrizioni;
//  - paziente CHIUSO (scelta sicura, documentata): niente nuove evacuazioni
//    salvo manager con motivo; su evacuazione gia' esistente l'operatore puo'
//    solo completare PARTITO/ARRIVATO/CONSEGNATO e registrare/confermare
//    handover; ogni altra transizione su chiuso e' manager con motivo.
//    Trascrizione cartacea su chiuso: solo manager, senza riga diario.
require_once __DIR__ . '/PmaFase2.php';

class PmaFase3
{
    public const STATI_EVACUAZIONE = ['RICHIESTA','IN_ATTESA_ACCETTAZIONE','ACCETTATA','RIFIUTATA',
        'MEZZO_ASSEGNATO','MEZZO_IN_ARRIVO','PRONTO_CARICO','PARTITO','ARRIVATO','CONSEGNATO','ANNULLATA'];
    public const PRIORITA_EVACUAZIONE = ['P1','P2','P3','ALTRA'];
    public const TIPI_DESTINAZIONE = ['OSPEDALE','ALTRO_PMA','STRUTTURA_SANITARIA','DOMICILIO','ALTRO'];
    public const STATI_ACCETTAZIONE = ['NON_RICHIESTA','IN_ATTESA','ACCETTATA','RIFIUTATA'];
    // Transizioni ragionevoli; fuori mappa serve override manager con motivo.
    public const TRANSIZIONI_EVACUAZIONE = [
        'RICHIESTA' => ['IN_ATTESA_ACCETTAZIONE','ACCETTATA','RIFIUTATA','MEZZO_ASSEGNATO','PRONTO_CARICO','ANNULLATA'],
        'IN_ATTESA_ACCETTAZIONE' => ['ACCETTATA','RIFIUTATA','MEZZO_ASSEGNATO','PRONTO_CARICO','ANNULLATA'],
        'ACCETTATA' => ['MEZZO_ASSEGNATO','MEZZO_IN_ARRIVO','PRONTO_CARICO','RIFIUTATA','ANNULLATA'],
        'RIFIUTATA' => ['RICHIESTA','IN_ATTESA_ACCETTAZIONE','ANNULLATA'],
        'MEZZO_ASSEGNATO' => ['MEZZO_IN_ARRIVO','PRONTO_CARICO','ACCETTATA','ANNULLATA'],
        'MEZZO_IN_ARRIVO' => ['PRONTO_CARICO','MEZZO_ASSEGNATO','ANNULLATA'],
        'PRONTO_CARICO' => ['PARTITO','MEZZO_IN_ARRIVO','MEZZO_ASSEGNATO','ANNULLATA'],
        'PARTITO' => ['ARRIVATO','CONSEGNATO'],
        'ARRIVATO' => ['CONSEGNATO'],
        'CONSEGNATO' => [],
        'ANNULLATA' => ['RICHIESTA'],
    ];
    public const CANALI_HANDOVER = ['DIRETTA','TELEFONO','RADIO','SCRITTA','ALTRO'];
    public const STATI_CONFERMA = ['IN_ATTESA','CONFERMATA','RIFIUTATA','NON_RICHIESTA'];
    public const CATEGORIE_LOGISTICA = ['MATERIALE_CRITICO','OSSIGENO_BOMBOLA','FARMACO_RIFERIMENTO',
        'DISPOSITIVO','CONSUMABILE','ALTRO'];
    public const STATI_ITEM = ['DISPONIBILE','ASSEGNATO','GUASTO','FUORI_SERVIZIO','ESAURITO'];
    public const FONTI_LOGISTICA = ['DOTAZIONE_PMA','MAGAZZINO_COMITATO','ALTRO_PMA','FORNITURA_EVENTO','ALTRO'];
    public const TIPI_MOVIMENTO = ['CARICO','CONSUMO','SCARICO','TRASFERIMENTO','RICHIESTA_RIFORNIMENTO',
        'RIFORNIMENTO_RICEVUTO','GUASTO','RIPARAZIONE','ASSEGNAZIONE','RESTITUZIONE','CORREZIONE'];
    public const CANALI_COMUNICAZIONE = ['RADIO','TELEFONO','DIRETTA','ALTRO'];
    public const DIREZIONI_COMUNICAZIONE = ['IN_USCITA','IN_ENTRATA'];
    public const OGGETTI_COMUNICAZIONE = ['SATURAZIONE','RICHIESTA_EVACUAZIONE','ACCETTAZIONE',
        'RIFORNIMENTO','LOGISTICA','ALTRO'];
    public const STATI_RICHIAMATA = ['NON_NECESSARIA','DA_RICHIAMARE','RICHIAMATA','ANNULLATA'];
    public const TIPI_MODULO = ['SCHEDA_PAZIENTE','TRIAGE','ABCDE','FARMACI','EVACUAZIONE','LOGISTICA','GENERICO'];
    public const STATI_MODULO = ['PREPARATO','EMESSO','IN_USO','RIENTRATO','TRASCRITTO','VERIFICATO','ANNULLATO','SMARRITO'];
    public const TRANSIZIONI_MODULO = [
        'PREPARATO' => ['EMESSO','ANNULLATO'],
        'EMESSO' => ['IN_USO','RIENTRATO','ANNULLATO','SMARRITO'],
        'IN_USO' => ['RIENTRATO','SMARRITO','ANNULLATO'],
        'RIENTRATO' => ['TRASCRITTO','IN_USO','SMARRITO','ANNULLATO'],
        'TRASCRITTO' => ['VERIFICATO','RIENTRATO'],
        'VERIFICATO' => [],
        'ANNULLATO' => ['PREPARATO'],
        'SMARRITO' => ['RIENTRATO','ANNULLATO'],
    ];
    public const TIPI_DATO_TRASCRIZIONE = ['VITALI','ABCDE','TRIAGE','FARMACO','PROCEDURA','EVACUAZIONE','NOTA','ALTRO'];
    public const STATI_TRASCRIZIONE = ['DA_VERIFICARE','VERIFICATA','CONFLITTO','DUPLICATO'];
    public const TABELLE = ['pma_evacuazioni','pma_handover','pma_logistica_items','pma_logistica_movimenti',
        'pma_comunicazioni','pma_moduli_cartacei','pma_trascrizioni_cartacee'];

    private static bool $schemaChecked = false;

    // ------------------------------------------------------------------ schema
    private static function tableExists(PDO $pdo, string $t): bool {
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $s->execute([$t]); return (int)$s->fetchColumn() > 0;
    }
    private static function columnExists(PDO $pdo, string $t, string $c): bool {
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");
        $s->execute([$t, $c]); return (int)$s->fetchColumn() > 0;
    }
    private static function addColumn(PDO $pdo, string $t, string $c, string $d): void {
        if (self::tableExists($pdo, $t) && !self::columnExists($pdo, $t, $c)) {
            $pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $d");
        }
    }
    private static function markerApplied(PDO $pdo): bool {
        if (!self::tableExists($pdo, 'pma_schema_migrations')) return false;
        $s = $pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase3_v1'");
        $s->execute(); return (int)$s->fetchColumn() === 1;
    }

    public static function ensureSchema(PDO $pdo): void
    {
        PmaFase2::ensureSchema($pdo); // include Fase 1 e Fase 0
        if (self::$schemaChecked) return;
        if (self::markerApplied($pdo)) { self::$schemaChecked = true; return; }
        $lock = $pdo->query("SELECT GET_LOCK('pma_fase3_schema', 15)")->fetchColumn();
        if ((int)$lock !== 1) throw new RuntimeException('Migrazione PMA Fase 3 in corso su altra richiesta.');
        try {
            if (self::markerApplied($pdo)) { self::$schemaChecked = true; return; }
            self::ensureSchemaLocked($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS pma_schema_migrations (
                migration_key VARCHAR(60) PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO pma_schema_migrations (migration_key) VALUES ('pma_fase3_v1')");
            self::$schemaChecked = true;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('pma_fase3_schema')");
        }
    }

    private static function ensureSchemaLocked(PDO $pdo): void
    {
        // Colonne comuni di ogni registro Fase 3 (append-only, niente updated_at).
        $common = "sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP";
        $keys = static function (string $p, string $extra = ''): string {
            return "UNIQUE KEY uq_{$p}_uuid (sync_uuid), UNIQUE KEY uq_{$p}_request (client_request_id),
                INDEX idx_{$p}_evento (event_id, recorded_at),
                INDEX idx_{$p}_tenant (comitato_id, event_id)" . ($extra !== '' ? ", $extra" : '');
        };

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_evacuazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            evacuazione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL,
            stato VARCHAR(30) NOT NULL DEFAULT 'RICHIESTA',
            priorita VARCHAR(10) NOT NULL DEFAULT 'ALTRA',
            destinazione_richiesta VARCHAR(255) NULL, destinazione_assegnata VARCHAR(255) NULL,
            destinazione_tipo VARCHAR(30) NULL, destinazione_contatto VARCHAR(180) NULL,
            accettazione_stato VARCHAR(20) NOT NULL DEFAULT 'NON_RICHIESTA',
            accettazione_by VARCHAR(180) NULL, accettazione_at DATETIME NULL, accettazione_note TEXT NULL,
            mezzo_id INT NULL, mezzo_testo VARCHAR(180) NULL, mezzo_targa VARCHAR(30) NULL,
            equipaggio_testo VARCHAR(500) NULL,
            responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL,
            accompagnatore_presente TINYINT(1) NOT NULL DEFAULT 0, accompagnatore_testo VARCHAR(255) NULL,
            documenti_presenti TINYINT(1) NULL, documenti_note TEXT NULL,
            effetti_presenti TINYINT(1) NULL, effetti_note TEXT NULL,
            ossigeno_necessario TINYINT(1) NOT NULL DEFAULT 0, ossigeno_dettagli VARCHAR(500) NULL,
            monitor_necessario TINYINT(1) NOT NULL DEFAULT 0, monitor_dettagli VARCHAR(500) NULL,
            richiesta_at DATETIME NULL, pronto_at DATETIME NULL, mezzo_arrivo_at DATETIME NULL,
            carico_at DATETIME NULL, partenza_at DATETIME NULL, arrivo_at DATETIME NULL,
            consegna_at DATETIME NULL,
            ritardo_motivo TEXT NULL, note TEXT NULL, motivo_transizione TEXT NULL,
            " . $keys('pma_evac', "INDEX idx_pma_evac_uuid (evacuazione_uuid, id),
                INDEX idx_pma_evac_paziente (paziente_id, id),
                INDEX idx_pma_evac_stato (event_id, stato)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_handover (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            handover_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, evacuazione_uuid CHAR(36) NULL,
            sbar_s TEXT NULL, sbar_b TEXT NULL, sbar_a TEXT NULL, sbar_r TEXT NULL,
            rischi TEXT NULL,
            ricevente_nome VARCHAR(180) NULL, ricevente_ruolo VARCHAR(100) NULL, ricevente_ente VARCHAR(255) NULL,
            canale VARCHAR(20) NOT NULL DEFAULT 'DIRETTA',
            handover_at DATETIME NULL,
            conferma_stato VARCHAR(20) NOT NULL DEFAULT 'IN_ATTESA',
            conferma_by VARCHAR(180) NULL, conferma_at DATETIME NULL,
            copia_breve TEXT NULL, note TEXT NULL,
            " . $keys('pma_hand', "INDEX idx_pma_hand_uuid (handover_uuid, id),
                INDEX idx_pma_hand_paziente (paziente_id, id),
                INDEX idx_pma_hand_evac (evacuazione_uuid)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_logistica_items (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            item_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            categoria VARCHAR(30) NOT NULL, codice VARCHAR(60) NOT NULL, nome VARCHAR(255) NOT NULL,
            unita VARCHAR(30) NOT NULL DEFAULT 'unita',
            soglia_minima DECIMAL(12,3) NULL,
            lotto VARCHAR(80) NULL, scadenza DATE NULL, numero_seriale VARCHAR(120) NULL,
            fonte VARCHAR(40) NOT NULL DEFAULT 'DOTAZIONE_PMA', fonte_dettaglio VARCHAR(500) NULL,
            area_id BIGINT UNSIGNED NULL, postazione_id BIGINT UNSIGNED NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'DISPONIBILE',
            note TEXT NULL,
            " . $keys('pma_log_item', "INDEX idx_pma_log_item_uuid (item_uuid, id),
                INDEX idx_pma_log_item_codice (event_id, codice),
                INDEX idx_pma_log_item_stato (event_id, stato)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Ledger: la giacenza corrente e' SUM(delta) per item_uuid, mai un
        // contatore aggiornato. saldo_prima/saldo_dopo sono snapshot dichiarati
        // al momento del movimento, calcolati sotto lock dell'item.
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_logistica_movimenti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            item_uuid CHAR(36) NOT NULL, item_id BIGINT UNSIGNED NULL,
            tipo VARCHAR(30) NOT NULL,
            quantita DECIMAL(12,3) NOT NULL, delta DECIMAL(12,3) NOT NULL,
            saldo_prima DECIMAL(12,3) NOT NULL, saldo_dopo DECIMAL(12,3) NOT NULL,
            area_id BIGINT UNSIGNED NULL, postazione_id BIGINT UNSIGNED NULL,
            lotto VARCHAR(80) NULL, scadenza DATE NULL,
            documento_ref VARCHAR(180) NULL, motivo TEXT NULL, note TEXT NULL,
            " . $keys('pma_log_mov', "INDEX idx_pma_log_mov_item (item_uuid, id),
                INDEX idx_pma_log_mov_tipo (event_id, tipo)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_comunicazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            comunicazione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NULL, evacuazione_uuid CHAR(36) NULL,
            canale VARCHAR(20) NOT NULL, direzione VARCHAR(20) NOT NULL DEFAULT 'IN_USCITA',
            mittente VARCHAR(255) NULL, destinatario VARCHAR(255) NULL,
            oggetto_tipo VARCHAR(30) NOT NULL DEFAULT 'ALTRO',
            messaggio TEXT NULL, esito VARCHAR(255) NULL,
            richiamata_at DATETIME NULL, richiamata_stato VARCHAR(20) NOT NULL DEFAULT 'NON_NECESSARIA',
            template_key VARCHAR(60) NULL, note TEXT NULL,
            " . $keys('pma_com', "INDEX idx_pma_com_uuid (comunicazione_uuid, id),
                INDEX idx_pma_com_paziente (paziente_id, id),
                INDEX idx_pma_com_richiamata (event_id, richiamata_stato, richiamata_at)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // codice univoco per evento: imposto in codice sotto lock della riga
        // evento (la tabella e' snapshot, un UNIQUE su codice impedirebbe le
        // transizioni append-only dello stesso modulo).
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_moduli_cartacei (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            modulo_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            codice VARCHAR(60) NOT NULL, tipo VARCHAR(30) NOT NULL,
            paziente_id INT NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'PREPARATO',
            issued_to_testo VARCHAR(255) NULL, issued_to_volunteer_id INT NULL, issued_at DATETIME NULL,
            returned_at DATETIME NULL,
            transcribed_by_user_id INT NULL, transcribed_by_nome VARCHAR(150) NULL, transcribed_at DATETIME NULL,
            verified_by_user_id INT NULL, verified_by_nome VARCHAR(150) NULL, verified_at DATETIME NULL,
            clinical_at DATETIME NULL,
            source VARCHAR(60) NOT NULL DEFAULT 'CARTACEO',
            duplicate_note TEXT NULL, conflict_note TEXT NULL, note TEXT NULL,
            " . $keys('pma_mod', "INDEX idx_pma_mod_uuid (modulo_uuid, id),
                INDEX idx_pma_mod_codice (event_id, codice),
                INDEX idx_pma_mod_paziente (paziente_id, id),
                INDEX idx_pma_mod_stato (event_id, stato)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_trascrizioni_cartacee (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            trascrizione_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            modulo_uuid CHAR(36) NULL, codice_modulo VARCHAR(60) NULL,
            paziente_id INT NOT NULL, tipo_dato VARCHAR(30) NOT NULL,
            clinical_at DATETIME NOT NULL, inserted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            contenuto TEXT NOT NULL, contenuto_hash CHAR(64) NOT NULL,
            trascrittore_user_id INT NULL, trascrittore_nome VARCHAR(150) NULL, trascrittore_username VARCHAR(120) NULL,
            verificatore_user_id INT NULL, verificatore_nome VARCHAR(150) NULL, verificatore_username VARCHAR(120) NULL,
            stato VARCHAR(20) NOT NULL DEFAULT 'DA_VERIFICARE',
            duplicato_di_uuid CHAR(36) NULL, conflitto_note TEXT NULL, verifica_note TEXT NULL,
            diario_id BIGINT UNSIGNED NULL,
            " . $keys('pma_trascr', "INDEX idx_pma_trascr_uuid (trascrizione_uuid, id),
                INDEX idx_pma_trascr_paziente (paziente_id, clinical_at),
                INDEX idx_pma_trascr_modulo (modulo_uuid, tipo_dato, clinical_at),
                INDEX idx_pma_trascr_hash (contenuto_hash),
                INDEX idx_pma_trascr_stato (event_id, stato)") . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        if (PmaFase0::isHub()) {
            foreach (self::TABELLE as $t) {
                $pdo->exec("UPDATE `$t` x JOIN events e ON e.id=x.event_id
                    SET x.comitato_id=e.comitato_id
                    WHERE x.comitato_id IS NULL OR x.comitato_id<>e.comitato_id");
            }
        }
    }

    // ------------------------------------------------------------------ ruoli
    public static function uuid(): string { return PmaFase0::requestId(); }
    /** Lettura clinica/operativa completa: operator o manager. */
    public static function canRead(): bool { return PmaFase0::canClinicalRead(); }
    /** Aggregati e liste minimizzate: anche viewer/sola lettura. */
    public static function canAggregate(): bool { return PmaFase0::canAggregate(); }
    /** Scrittura operativa: operator o manager. */
    public static function canWrite(): bool { return PmaFase0::canClinicalWrite(); }
    /** Configurazione, override, annullamenti critici, verifica: manager. */
    public static function canManage(): bool { return PmaFase0::isManager(); }
    public static function canConfigure(): bool { return self::canManage(); }

    private static function assertWrite(): void {
        if (!self::canWrite()) throw new RuntimeException('Scrittura operativa PMA negata per il tuo profilo.');
    }
    private static function assertManage(string $what): void {
        if (!self::canManage()) throw new RuntimeException($what . ': solo responsabile/admin.');
    }
    private static function assertRead(): void {
        if (!self::canRead()) throw new RuntimeException('Lettura operativa PMA negata per il tuo profilo.');
    }

    /**
     * Evento PMA valido nel tenant corrente (Protezione Civile/non PMA/
     * archiviato/altro tenant = null in PmaFase0::event). In scrittura un
     * evento Terminato non e' scrivibile.
     */
    public static function assertEvent(PDO $pdo, int $eventId, bool $forWrite = false): array {
        $event = PmaFase0::event($pdo, $eventId, $forWrite);
        if (!$event) throw new RuntimeException('Evento PMA non attivo o non accessibile in questo tenant.');
        return $event;
    }

    // ------------------------------------------------------------------ helper
    private static function insertRow(PDO $pdo, string $table, array $row): int {
        if (!in_array($table, self::TABELLE, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        $cols = array_keys($row);
        $sql = "INSERT INTO `$table` (" . implode(',', $cols) . ") VALUES (" .
               implode(',', array_fill(0, count($cols), '?')) . ")";
        $pdo->prepare($sql)->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    }
    private static function operatorFields(): array {
        return [
            'operatore_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'operatore_nome' => $_SESSION['nome'] ?? null,
            'operatore_ruolo' => $_SESSION['role'] ?? null,
        ];
    }
    private static function baseRow(int $eventId, ?string $requestId, ?string $recordedAt = null): array {
        return array_merge([
            'sync_uuid' => self::uuid(),
            'comitato_id' => PmaFase0::tenantId(),
            'event_id' => $eventId,
            'client_request_id' => $requestId,
            'recorded_at' => $recordedAt ?: date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ], self::operatorFields());
    }
    private static function tenantFilter(string $alias): array {
        return PmaFase0::isHub() ? ["$alias.comitato_id=?", [PmaFase0::tenantId()]] : ['1=1', []];
    }
    private static function text($v, int $max, string $label, bool $required = false): ?string {
        $v = trim((string)($v ?? ''));
        if ($v === '') {
            if ($required) throw new RuntimeException($label . ' obbligatorio.');
            return null;
        }
        if (mb_strlen($v) > $max) throw new RuntimeException($label . ' troppo lungo (max ' . $max . ' caratteri).');
        return $v;
    }
    private static function enumVal($v, array $allowed, string $label, bool $required = false): ?string {
        $v = trim((string)($v ?? ''));
        if ($v === '') {
            if ($required) throw new RuntimeException($label . ' obbligatorio.');
            return null;
        }
        if (!in_array($v, $allowed, true)) throw new RuntimeException($label . ' non valido.');
        return $v;
    }
    private static function boolVal($v): int {
        return ($v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'si') ? 1 : 0;
    }
    /** Flag a tre stati: null = non dichiarato, 0/1 dichiarato. */
    private static function flagVal($v): ?int {
        if ($v === null || $v === '') return null;
        return self::boolVal($v);
    }
    private static function dateTimeVal($v, string $label, bool $future = false, bool $required = false): ?string {
        $x = PmaFase0::validateDateTime($v, $future);
        if ($x === false) throw new RuntimeException($label . ' non valida' . ($future ? '.' : ' o nel futuro.'));
        if ($x === null && $required) throw new RuntimeException($label . ' obbligatoria.');
        return $x;
    }
    private static function dateVal($v, string $label, bool $required = false): ?string {
        $v = trim((string)($v ?? ''));
        if ($v === '') {
            if ($required) throw new RuntimeException($label . ' obbligatoria.');
            return null;
        }
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $v);
        if (!$dt || $dt->format('Y-m-d') !== $v) throw new RuntimeException($label . ' non valida (AAAA-MM-GG).');
        return $v;
    }
    private static function qtyVal($v, string $label, bool $required = false, bool $allowZero = false): ?float {
        $err = null;
        $n = PmaFase0::floatInRange($v, $allowZero ? 0 : 0.001, 1000000, $label, $err);
        if ($err) throw new RuntimeException($err);
        if ($n === null && $required) throw new RuntimeException($label . ' obbligatoria.');
        if ($n !== null && abs($n - round($n, 3)) > 0.0000001) {
            throw new RuntimeException($label . ': massimo 3 decimali.');
        }
        return $n === null ? null : round($n, 3);
    }
    private static function uuidVal($v, string $label, bool $required = false): ?string {
        $v = trim((string)($v ?? ''));
        if ($v === '') {
            if ($required) throw new RuntimeException($label . ' obbligatorio.');
            return null;
        }
        $u = PmaFase0::validRequestId($v);
        if (!$u) throw new RuntimeException($label . ' non valido.');
        return $u;
    }
    private static function sessionUsername(): ?string {
        $u = trim((string)($_SESSION['username'] ?? ''));
        return $u !== '' ? $u : null;
    }
    /** Volontario assegnato all'evento (qualsiasi qualifica), per snapshot nome. */
    private static function eventVolunteer(PDO $pdo, int $eventId, int $volunteerId, string $label): ?array {
        if ($volunteerId <= 0) return null;
        $v = PmaFase1::volunteerById(PmaFase1::eventVolunteers($pdo, $eventId), $volunteerId);
        if (!$v) throw new RuntimeException($label . ' non assegnato a questo evento/tenant.');
        return $v;
    }
    private static function volunteerName(?array $v): ?string {
        return $v ? trim(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? '')) : null;
    }
    /** Area/postazione Fase 1 valide nell'evento/tenant; la postazione deve stare nell'area. */
    private static function areaPosition(PDO $pdo, int $eventId, $areaId, $postazioneId): array {
        $areaId = (int)($areaId ?? 0) ?: null;
        $postazioneId = (int)($postazioneId ?? 0) ?: null;
        if ($postazioneId) {
            $pos = PmaFase1::position($pdo, $postazioneId, $eventId, false);
            if (!$pos) throw new RuntimeException('Postazione non trovata in questo evento/tenant.');
            if ($areaId && (int)$pos['area_id'] !== $areaId) {
                throw new RuntimeException('La postazione non appartiene all\'area indicata.');
            }
            $areaId = (int)$pos['area_id'];
        } elseif ($areaId) {
            if (!PmaFase1::area($pdo, $areaId, $eventId, false)) {
                throw new RuntimeException('Area non trovata in questo evento/tenant.');
            }
        }
        return [$areaId, $postazioneId];
    }
    /** Paziente dell'evento/tenant bloccato in scrittura (anche se chiuso). */
    private static function lockedPatient(PDO $pdo, int $patientId, int $eventId): array {
        $p = PmaFase0::patient($pdo, $patientId, $eventId, true);
        if (!$p) throw new RuntimeException('Paziente non trovato in questo evento/tenant.');
        return $p;
    }
    private static function patientClosed(array $patient): bool {
        return ($patient['stato_paziente'] ?? '') === 'CHIUSO';
    }

    /** Idempotenza: riga gia' registrata con lo stesso client_request_id. */
    public static function findByRequestId(PDO $pdo, string $table, ?string $requestId): ?array {
        if (!$requestId) return null;
        if (!in_array($table, self::TABELLE, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        $s = $pdo->prepare("SELECT * FROM `$table` WHERE client_request_id=? LIMIT 1");
        $s->execute([$requestId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }

    /**
     * Ultima riga snapshot per *_uuid nell'evento/tenant (con join events).
     * $uuidColumn e' sempre un nome interno, mai input utente.
     */
    private static function latestSnapshot(PDO $pdo, string $table, string $uuidColumn, string $uuid,
                                           int $eventId, bool $forUpdate = false): ?array {
        if (!in_array($table, self::TABELLE, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.* FROM `$table` x JOIN events e ON e.id=x.event_id
                WHERE x.$uuidColumn=? AND x.event_id=? AND $w";
        $params = array_merge([$uuid, $eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        $sql .= " ORDER BY x.id DESC LIMIT 1";
        if ($forUpdate) $sql .= " FOR UPDATE";
        $s = $pdo->prepare($sql); $s->execute($params);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    /** Tutte le righe snapshot correnti di una tabella (max id per *_uuid). */
    private static function currentSnapshots(PDO $pdo, string $table, string $uuidColumn, int $eventId,
                                             ?int $patientId = null, int $limit = 500): array {
        if (!in_array($table, self::TABELLE, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.* FROM `$table` x JOIN events e ON e.id=x.event_id
                WHERE x.event_id=? AND $w
                  AND x.id = (SELECT MAX(y.id) FROM `$table` y
                              WHERE y.$uuidColumn=x.$uuidColumn AND y.event_id=x.event_id)";
        $params = array_merge([$eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        if ($patientId) { $sql .= " AND x.paziente_id=?"; $params[] = $patientId; }
        $sql .= " ORDER BY x.recorded_at DESC, x.id DESC LIMIT " . max(1, min(2000, $limit));
        $s = $pdo->prepare($sql); $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Storico completo (tutte le righe) di una tabella snapshot per evento/paziente. */
    private static function snapshotHistory(PDO $pdo, string $table, int $eventId,
                                            ?int $patientId = null, int $limit = 500): array {
        if (!in_array($table, self::TABELLE, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.* FROM `$table` x JOIN events e ON e.id=x.event_id
                WHERE x.event_id=? AND $w";
        $params = array_merge([$eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        if ($patientId) { $sql .= " AND x.paziente_id=?"; $params[] = $patientId; }
        $sql .= " ORDER BY x.id DESC LIMIT " . max(1, min(2000, $limit));
        $s = $pdo->prepare($sql); $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Unisci input sopra snapshot precedente solo per le chiavi presenti in input. */
    private static function mergeInput(?array $old, array $in, array $fields): array {
        $out = [];
        foreach ($fields as $f) {
            $out[$f] = array_key_exists($f, $in) ? $in[$f] : ($old[$f] ?? null);
        }
        return $out;
    }

    // ------------------------------------------------------------- evacuazioni
    private const EVAC_FIELDS = ['priorita','destinazione_richiesta','destinazione_assegnata','destinazione_tipo',
        'destinazione_contatto','accettazione_stato','accettazione_by','accettazione_at','accettazione_note',
        'mezzo_id','mezzo_testo','mezzo_targa','equipaggio_testo','responsabile_volunteer_id',
        'accompagnatore_presente','accompagnatore_testo','documenti_presenti','documenti_note',
        'effetti_presenti','effetti_note','ossigeno_necessario','ossigeno_dettagli',
        'monitor_necessario','monitor_dettagli','richiesta_at','pronto_at','mezzo_arrivo_at','carico_at',
        'partenza_at','arrivo_at','consegna_at','ritardo_motivo','note'];

    /** Mezzo dal parco mezzi se esiste; snapshot testo/targa, mai inventati. */
    private static function vehicleSnapshot(PDO $pdo, int $mezzoId, ?string $testo, ?string $targa): array {
        if ($mezzoId <= 0) return [null, $testo, $targa];
        if (!self::tableExists($pdo, 'mezzi')) return [$mezzoId, $testo, $targa];
        $sql = "SELECT * FROM mezzi WHERE id=?";
        $params = [$mezzoId];
        if (PmaFase0::isHub() && self::columnExists($pdo, 'mezzi', 'comitato_id')) {
            $sql .= " AND comitato_id=?";
            $params[] = PmaFase0::tenantId();
        }
        if (self::columnExists($pdo, 'mezzi', 'archived_at')) $sql .= " AND archived_at IS NULL";
        $s = $pdo->prepare($sql); $s->execute($params);
        $m = $s->fetch(PDO::FETCH_ASSOC);
        if (!$m) throw new RuntimeException('Mezzo non trovato nel parco mezzi di questo tenant.');
        if ($targa === null && !empty($m['targa'])) $targa = (string)$m['targa'];
        if ($testo === null) {
            foreach (['sigla_radio','nome','modello','tipo'] as $c) {
                if (!empty($m[$c])) { $testo = (string)$m[$c]; break; }
            }
        }
        return [$mezzoId, $testo, $targa];
    }

    private static function validateEvacTimes(array $t): void {
        // Ordine ragionevole dei tempi dichiarati; pronto puo' precedere la
        // richiesta (paziente pronto prima della chiamata), ma non carico/partenza.
        $pairs = [
            ['richiesta_at','accettazione_at'], ['richiesta_at','mezzo_arrivo_at'],
            ['richiesta_at','partenza_at'], ['accettazione_at','partenza_at'],
            ['pronto_at','carico_at'], ['pronto_at','partenza_at'],
            ['mezzo_arrivo_at','carico_at'], ['mezzo_arrivo_at','partenza_at'],
            ['carico_at','partenza_at'], ['partenza_at','arrivo_at'],
            ['arrivo_at','consegna_at'], ['partenza_at','consegna_at'],
        ];
        foreach ($pairs as [$a, $b]) {
            if (!empty($t[$a]) && !empty($t[$b]) && strtotime($t[$b]) < strtotime($t[$a])) {
                throw new RuntimeException("Tempi evacuazione incoerenti: $b precede $a.");
            }
        }
    }

    /**
     * Crea o aggiorna (snapshot) un'evacuazione. Senza evacuazione_uuid crea
     * una nuova evacuazione (una sola attiva per paziente, salvo override
     * manager con motivo); con uuid aggiorna lo snapshot corrente senza
     * cambiare stato (per le transizioni usare transitionEvacuation).
     * Presuppone transazione aperta dal chiamante.
     */
    public static function saveEvacuation(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $patientId = (int)($in['paziente_id'] ?? 0);
        $patient = self::lockedPatient($pdo, $patientId, $eventId);
        $uuid = self::uuidVal($in['evacuazione_uuid'] ?? '', 'Evacuazione');
        $override = self::boolVal($in['override'] ?? 0) === 1;
        $motivo = self::text($in['motivo_transizione'] ?? '', 2000, 'Motivo');
        $old = null;
        if ($uuid) {
            $old = self::latestSnapshot($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $uuid, $eventId, true);
            if (!$old || (int)$old['paziente_id'] !== $patientId) {
                throw new RuntimeException('Evacuazione non trovata per questo paziente/evento/tenant.');
            }
            if (in_array($old['stato'], ['CONSEGNATO','ANNULLATA'], true) && !self::canManage()) {
                throw new RuntimeException('Evacuazione ' . $old['stato'] . ': correzione solo responsabile/admin con motivo.');
            }
            if (in_array($old['stato'], ['CONSEGNATO','ANNULLATA'], true) && $motivo === null) {
                throw new RuntimeException('Motivo obbligatorio per correggere un\'evacuazione chiusa.');
            }
        } else {
            $uuid = self::uuid();
            if (self::patientClosed($patient)) {
                // Scelta sicura: nuova evacuazione su scheda chiusa solo manager con motivo.
                self::assertManage('Nuova evacuazione su paziente chiuso');
                if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per nuova evacuazione su paziente chiuso.');
            }
            $active = self::currentSnapshots($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $eventId, $patientId, 50);
            foreach ($active as $a) {
                if (!in_array($a['stato'], ['CONSEGNATO','ANNULLATA','RIFIUTATA'], true)) {
                    if (!($override && self::canManage() && $motivo !== null)) {
                        throw new RuntimeException('Esiste gia un\'evacuazione attiva per il paziente (' . $a['stato'] .
                            '): aggiorna quella, annullala, oppure override responsabile con motivo.');
                    }
                }
            }
        }
        $statoIn = self::enumVal($in['stato'] ?? '', self::STATI_EVACUAZIONE, 'Stato evacuazione');
        if ($old && $statoIn !== null && $statoIn !== $old['stato']) {
            throw new RuntimeException('Cambio stato evacuazione solo con transizione dedicata.');
        }
        if ($old && self::patientClosed($patient) && !self::canManage()
            && !in_array($old['stato'], ['PARTITO','ARRIVATO','CONSEGNATO'], true)) {
            throw new RuntimeException('Paziente chiuso: operatore puo solo completare PARTITO/ARRIVATO/CONSEGNATO; altre modifiche responsabile con motivo.');
        }
        $statoIniziale = $old['stato'] ?? ($statoIn ?: 'RICHIESTA');
        if (!$old && !in_array($statoIniziale, ['RICHIESTA','IN_ATTESA_ACCETTAZIONE','ACCETTATA','PRONTO_CARICO'], true)) {
            throw new RuntimeException('Stato iniziale evacuazione non ammesso: ' . $statoIniziale . '.');
        }
        $row = self::buildEvacuationRow($pdo, $eventId, $patient, $old, $in, $statoIniziale, $motivo);
        $row['evacuazione_uuid'] = $uuid;
        $row['supersedes_uuid'] = $old['sync_uuid'] ?? null;
        $id = self::insertRow($pdo, 'pma_evacuazioni',
            array_merge(self::baseRow($eventId, $requestId, $in['recorded_at'] ?? null
                ? self::dateTimeVal($in['recorded_at'], 'Ora registrazione') : null), $row));
        return ['id' => $id, 'evacuazione_uuid' => $uuid, 'stato' => $row['stato'], 'paziente_id' => $patientId];
    }

    /**
     * Transizione di stato evacuazione (nuovo snapshot). Annullamento da
     * PRONTO_CARICO in poi, riattivazione da ANNULLATA e transizioni fuori
     * mappa sono critici: manager, con motivo. Su paziente chiuso l'operatore
     * puo' solo completare PARTITO/ARRIVATO/CONSEGNATO.
     */
    public static function transitionEvacuation(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $uuid = self::uuidVal($in['evacuazione_uuid'] ?? '', 'Evacuazione', true);
        $old = self::latestSnapshot($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $uuid, $eventId, true);
        if (!$old) throw new RuntimeException('Evacuazione non trovata in questo evento/tenant.');
        $patientId = (int)($in['paziente_id'] ?? $old['paziente_id']);
        if ($patientId !== (int)$old['paziente_id']) throw new RuntimeException('Evacuazione di altro paziente.');
        $patient = self::lockedPatient($pdo, $patientId, $eventId);
        // Rileggi sotto lock paziente per non transire su snapshot superato.
        $old = self::latestSnapshot($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $uuid, $eventId, true);
        $to = self::enumVal($in['stato'] ?? ($in['nuovo_stato'] ?? ''), self::STATI_EVACUAZIONE, 'Stato evacuazione', true);
        $from = (string)$old['stato'];
        $override = self::boolVal($in['override'] ?? 0) === 1;
        $motivo = self::text($in['motivo_transizione'] ?? ($in['motivo'] ?? ''), 2000, 'Motivo transizione');
        if ($to === $from) {
            // Aggiornamento snapshot senza cambio stato: delega a save.
            $in['evacuazione_uuid'] = $uuid;
            $in['paziente_id'] = $patientId;
            return self::saveEvacuation($pdo, $eventId, $in, $requestId);
        }
        $allowed = self::TRANSIZIONI_EVACUAZIONE[$from] ?? [];
        if (!in_array($to, $allowed, true)) {
            if (!($override && self::canManage())) {
                throw new RuntimeException("Transizione evacuazione $from -> $to non consentita: serve override responsabile con motivo.");
            }
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per override transizione.');
        }
        $critical = ($to === 'ANNULLATA' && in_array($from, ['PRONTO_CARICO','PARTITO','ARRIVATO'], true))
            || ($from === 'ANNULLATA' && $to === 'RICHIESTA')
            || $from === 'CONSEGNATO';
        if ($critical) {
            self::assertManage("Transizione critica $from -> $to");
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per annullamento/riattivazione critica.');
        }
        if ($to === 'ANNULLATA' && $motivo === null) {
            throw new RuntimeException('Motivo obbligatorio per annullare un\'evacuazione.');
        }
        if ($to === 'RIFIUTATA' && $motivo === null && trim((string)($in['accettazione_note'] ?? '')) === '') {
            throw new RuntimeException('Motivo/note obbligatori per evacuazione rifiutata.');
        }
        if (self::patientClosed($patient) && !in_array($to, ['PARTITO','ARRIVATO','CONSEGNATO'], true)) {
            self::assertManage('Transizione su paziente chiuso (oltre il completamento consegna)');
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per transizione su paziente chiuso.');
        }
        // Riassegnazione mezzo/destinazione: storico con motivo se cambia dopo accettazione.
        $mezzoChanged = array_key_exists('mezzo_id', $in) && (int)($in['mezzo_id'] ?? 0) !== (int)($old['mezzo_id'] ?? 0)
            || array_key_exists('mezzo_testo', $in) && trim((string)$in['mezzo_testo']) !== (string)($old['mezzo_testo'] ?? '');
        $destChanged = array_key_exists('destinazione_assegnata', $in)
            && trim((string)$in['destinazione_assegnata']) !== (string)($old['destinazione_assegnata'] ?? '');
        if (($mezzoChanged || $destChanged) && in_array($from, ['MEZZO_ASSEGNATO','MEZZO_IN_ARRIVO','PRONTO_CARICO'], true)
            && $motivo === null) {
            throw new RuntimeException('Motivo obbligatorio per riassegnazione mezzo/destinazione.');
        }
        $row = self::buildEvacuationRow($pdo, $eventId, $patient, $old, $in, $to, $motivo);
        $row['evacuazione_uuid'] = $uuid;
        $row['supersedes_uuid'] = $old['sync_uuid'];
        $id = self::insertRow($pdo, 'pma_evacuazioni',
            array_merge(self::baseRow($eventId, $requestId, $in['recorded_at'] ?? null
                ? self::dateTimeVal($in['recorded_at'], 'Ora registrazione') : null), $row));
        return ['id' => $id, 'evacuazione_uuid' => $uuid, 'stato' => $to, 'stato_precedente' => $from,
                'paziente_id' => $patientId];
    }

    private static function buildEvacuationRow(PDO $pdo, int $eventId, array $patient, ?array $old,
                                               array $in, string $stato, ?string $motivo): array {
        $v = self::mergeInput($old, $in, self::EVAC_FIELDS);
        $now = date('Y-m-d H:i:s');
        $row = ['paziente_id' => (int)$patient['id'], 'stato' => $stato, 'motivo_transizione' => $motivo];
        $defaultPriorita = in_array($patient['codice_triage_attuale'] ?? '', ['P1','P2','P3'], true)
            ? $patient['codice_triage_attuale'] : 'ALTRA';
        $row['priorita'] = self::enumVal($v['priorita'] ?: $defaultPriorita,
            self::PRIORITA_EVACUAZIONE, 'Priorita evacuazione', true);
        $row['destinazione_richiesta'] = self::text($v['destinazione_richiesta'], 255, 'Destinazione richiesta');
        $row['destinazione_assegnata'] = self::text($v['destinazione_assegnata'], 255, 'Destinazione assegnata');
        $row['destinazione_tipo'] = self::enumVal($v['destinazione_tipo'], self::TIPI_DESTINAZIONE, 'Tipo destinazione');
        $row['destinazione_contatto'] = self::text($v['destinazione_contatto'], 180, 'Contatto destinazione');
        $accStato = self::enumVal($v['accettazione_stato'], self::STATI_ACCETTAZIONE, 'Stato accettazione')
            ?: 'NON_RICHIESTA';
        if ($stato === 'IN_ATTESA_ACCETTAZIONE' && $accStato === 'NON_RICHIESTA') $accStato = 'IN_ATTESA';
        if ($stato === 'ACCETTATA') $accStato = 'ACCETTATA';
        if ($stato === 'RIFIUTATA') $accStato = 'RIFIUTATA';
        $row['accettazione_stato'] = $accStato;
        $row['accettazione_by'] = self::text($v['accettazione_by'], 180, 'Accettazione da');
        $row['accettazione_at'] = self::dateTimeVal($v['accettazione_at'], 'Ora accettazione');
        if ($accStato === 'ACCETTATA' && $row['accettazione_at'] === null) $row['accettazione_at'] = $now;
        $row['accettazione_note'] = self::text($v['accettazione_note'], 4000, 'Note accettazione');
        [$mezzoId, $mezzoTesto, $mezzoTarga] = self::vehicleSnapshot($pdo, (int)($v['mezzo_id'] ?? 0),
            self::text($v['mezzo_testo'], 180, 'Mezzo'), self::text($v['mezzo_targa'], 30, 'Targa mezzo'));
        $row['mezzo_id'] = $mezzoId;
        $row['mezzo_testo'] = $mezzoTesto;
        $row['mezzo_targa'] = $mezzoTarga;
        $row['equipaggio_testo'] = self::text($v['equipaggio_testo'], 500, 'Equipaggio');
        $resp = self::eventVolunteer($pdo, $eventId, (int)($v['responsabile_volunteer_id'] ?? 0), 'Responsabile evacuazione');
        $row['responsabile_volunteer_id'] = $resp ? (int)$resp['id'] : null;
        $row['responsabile_nome'] = $resp ? self::volunteerName($resp)
            : self::text($in['responsabile_nome']
                ?? (array_key_exists('responsabile_volunteer_id', $in) ? '' : ($old['responsabile_nome'] ?? '')),
                150, 'Responsabile evacuazione');
        $row['accompagnatore_presente'] = self::boolVal($v['accompagnatore_presente'] ?? 0);
        $row['accompagnatore_testo'] = self::text($v['accompagnatore_testo'], 255, 'Accompagnatore');
        $row['documenti_presenti'] = self::flagVal($v['documenti_presenti']);
        $row['documenti_note'] = self::text($v['documenti_note'], 2000, 'Note documenti');
        $row['effetti_presenti'] = self::flagVal($v['effetti_presenti']);
        $row['effetti_note'] = self::text($v['effetti_note'], 2000, 'Note effetti personali');
        $row['ossigeno_necessario'] = self::boolVal($v['ossigeno_necessario'] ?? 0);
        $row['ossigeno_dettagli'] = self::text($v['ossigeno_dettagli'], 500, 'Dettagli ossigeno');
        $row['monitor_necessario'] = self::boolVal($v['monitor_necessario'] ?? 0);
        $row['monitor_dettagli'] = self::text($v['monitor_dettagli'], 500, 'Dettagli monitor');
        foreach (['richiesta_at','pronto_at','mezzo_arrivo_at','carico_at','partenza_at','arrivo_at','consegna_at'] as $f) {
            $row[$f] = self::dateTimeVal($v[$f], 'Ora ' . $f);
        }
        // Tempi di default solo alla transizione che li dichiara, mai inventati a ritroso.
        if ($old === null && $row['richiesta_at'] === null) $row['richiesta_at'] = $now;
        if ($stato === 'PRONTO_CARICO' && $row['pronto_at'] === null) $row['pronto_at'] = $now;
        if ($stato === 'MEZZO_IN_ARRIVO' && $row['mezzo_arrivo_at'] === null
            && ($old['stato'] ?? '') !== 'MEZZO_IN_ARRIVO') $row['mezzo_arrivo_at'] = $now;
        if ($stato === 'PARTITO') {
            if ($row['partenza_at'] === null) $row['partenza_at'] = $now;
            if ($row['carico_at'] === null && !empty($in['carico_at'])) { /* gia validato sopra */ }
        }
        if ($stato === 'ARRIVATO' && $row['arrivo_at'] === null) $row['arrivo_at'] = $now;
        if ($stato === 'CONSEGNATO') {
            if ($row['consegna_at'] === null) $row['consegna_at'] = $now;
            if ($row['arrivo_at'] === null && ($old['stato'] ?? '') === 'PARTITO') $row['arrivo_at'] = $row['consegna_at'];
        }
        self::validateEvacTimes($row);
        if (in_array($stato, ['ACCETTATA','MEZZO_ASSEGNATO','MEZZO_IN_ARRIVO','PRONTO_CARICO','PARTITO','ARRIVATO','CONSEGNATO'], true)
            && $row['destinazione_assegnata'] === null && $row['destinazione_richiesta'] === null) {
            throw new RuntimeException('Destinazione obbligatoria da ACCETTATA in poi.');
        }
        if (in_array($stato, ['MEZZO_ASSEGNATO','MEZZO_IN_ARRIVO','PARTITO','ARRIVATO','CONSEGNATO'], true)
            && $row['mezzo_id'] === null && $row['mezzo_testo'] === null) {
            throw new RuntimeException('Mezzo (id o testo) obbligatorio da MEZZO_ASSEGNATO in poi.');
        }
        $row['ritardo_motivo'] = self::text($v['ritardo_motivo'], 2000, 'Motivo ritardo');
        $row['note'] = self::text($v['note'], 4000, 'Note evacuazione');
        return $row;
    }

    /** Evacuazioni correnti + storico; viewer riceve solo righe minimizzate. */
    public static function evacuations(PDO $pdo, int $eventId, ?int $patientId = null, bool $viewer = false): array {
        self::assertEvent($pdo, $eventId, false);
        if ($viewer || !self::canRead()) {
            if (!self::canAggregate()) throw new RuntimeException('Lettura negata.');
            $rows = self::currentSnapshots($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $eventId, $patientId, 500);
            $labels = self::patientLabels($pdo, $eventId, array_column($rows, 'paziente_id'));
            $min = [];
            foreach ($rows as $r) {
                $m = self::minimizeEvacuation($r);
                $m['codice_pma'] = $labels[(int)$r['paziente_id']]['codice_pma'] ?? null;
                $min[] = $m;
            }
            return ['current' => $min, 'history' => []];
        }
        $current = self::currentSnapshots($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $eventId, $patientId, 500);
        $names = self::patientLabels($pdo, $eventId, array_column($current, 'paziente_id'));
        foreach ($current as &$r) {
            $r['codice_pma'] = $names[(int)$r['paziente_id']]['codice_pma'] ?? null;
            $r['paziente_nome'] = $names[(int)$r['paziente_id']]['nome_completo'] ?? null;
            $r['attesa_min'] = self::minutesSince($r['richiesta_at'] ?? null,
                in_array($r['stato'], ['CONSEGNATO','ANNULLATA','RIFIUTATA'], true) ? ($r['consegna_at'] ?? $r['recorded_at']) : null);
        }
        unset($r);
        return ['current' => $current,
                'history' => self::snapshotHistory($pdo, 'pma_evacuazioni', $eventId, $patientId, 500)];
    }
    private static function minimizeEvacuation(array $r): array {
        return ['evacuazione_uuid' => $r['evacuazione_uuid'], 'paziente_id' => (int)$r['paziente_id'],
            'stato' => $r['stato'], 'priorita' => $r['priorita'],
            'destinazione_tipo' => $r['destinazione_tipo'] ?? null,
            'richiesta_at' => $r['richiesta_at'] ?? null, 'partenza_at' => $r['partenza_at'] ?? null,
            'consegna_at' => $r['consegna_at'] ?? null, 'recorded_at' => $r['recorded_at'] ?? null];
    }
    private static function minutesSince(?string $from, ?string $to = null): ?int {
        if (!$from) return null;
        $end = $to ? strtotime($to) : time();
        return max(0, (int)floor(($end - strtotime($from)) / 60));
    }
    private static function patientLabels(PDO $pdo, int $eventId, array $patientIds): array {
        $ids = array_values(array_unique(array_filter(array_map('intval', $patientIds))));
        if (!$ids) return [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $s = $pdo->prepare("SELECT id,codice_pma,cognome,nome,codice_triage_attuale,stato_paziente,sesso,eta_presunta,data_nascita
            FROM pma_pazienti WHERE event_id=? AND id IN ($in)");
        $s->execute(array_merge([$eventId], $ids));
        $out = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $r['nome_completo'] = trim(($r['cognome'] ?? '') . ' ' . ($r['nome'] ?? ''));
            $out[(int)$r['id']] = $r;
        }
        return $out;
    }

    // ---------------------------------------------------------------- handover
    private const HANDOVER_FIELDS = ['evacuazione_uuid','sbar_s','sbar_b','sbar_a','sbar_r','rischi',
        'ricevente_nome','ricevente_ruolo','ricevente_ente','canale','handover_at',
        'conferma_stato','conferma_by','conferma_at','copia_breve','note'];

    /**
     * Registra handover (snapshot). Se sbar_* non forniti e genera_sbar=1,
     * compila da generateSbar() con soli dati registrati. Consentito anche su
     * paziente chiuso (completamento consegna).
     */
    public static function saveHandover(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $patientId = (int)($in['paziente_id'] ?? 0);
        self::lockedPatient($pdo, $patientId, $eventId);
        $uuid = self::uuidVal($in['handover_uuid'] ?? '', 'Handover');
        $old = null;
        if ($uuid) {
            $old = self::latestSnapshot($pdo, 'pma_handover', 'handover_uuid', $uuid, $eventId, true);
            if (!$old || (int)$old['paziente_id'] !== $patientId) {
                throw new RuntimeException('Handover non trovato per questo paziente/evento/tenant.');
            }
        } else {
            $uuid = self::uuid();
        }
        if (self::boolVal($in['genera_sbar'] ?? 0) === 1
            && trim((string)($in['sbar_s'] ?? '')) === '' && trim((string)($in['sbar_a'] ?? '')) === '') {
            $sbar = self::generateSbar($pdo, $eventId, $patientId, self::boolVal($in['mostra_nomi'] ?? 0) === 1);
            $in['sbar_s'] = $sbar['s']; $in['sbar_b'] = $sbar['b'];
            $in['sbar_a'] = $sbar['a']; $in['sbar_r'] = $sbar['r'];
            if (trim((string)($in['rischi'] ?? '')) === '') $in['rischi'] = $sbar['rischi'];
            if (trim((string)($in['copia_breve'] ?? '')) === '') $in['copia_breve'] = $sbar['copia_breve'];
        }
        $v = self::mergeInput($old, $in, self::HANDOVER_FIELDS);
        $evacUuid = self::uuidVal($v['evacuazione_uuid'], 'Evacuazione handover');
        if ($evacUuid) {
            $evac = self::latestSnapshot($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $evacUuid, $eventId, false);
            if (!$evac || (int)$evac['paziente_id'] !== $patientId) {
                throw new RuntimeException('Evacuazione handover non trovata per questo paziente.');
            }
        }
        $conferma = self::enumVal($v['conferma_stato'], self::STATI_CONFERMA, 'Stato conferma') ?: 'IN_ATTESA';
        $confermaAt = self::dateTimeVal($v['conferma_at'], 'Ora conferma');
        if ($conferma === 'CONFERMATA' && $confermaAt === null) $confermaAt = date('Y-m-d H:i:s');
        $row = [
            'handover_uuid' => $uuid,
            'supersedes_uuid' => $old['sync_uuid'] ?? null,
            'paziente_id' => $patientId,
            'evacuazione_uuid' => $evacUuid,
            'sbar_s' => self::text($v['sbar_s'], 8000, 'SBAR S'),
            'sbar_b' => self::text($v['sbar_b'], 8000, 'SBAR B'),
            'sbar_a' => self::text($v['sbar_a'], 8000, 'SBAR A'),
            'sbar_r' => self::text($v['sbar_r'], 8000, 'SBAR R'),
            'rischi' => self::text($v['rischi'], 4000, 'Rischi'),
            'ricevente_nome' => self::text($v['ricevente_nome'], 180, 'Ricevente'),
            'ricevente_ruolo' => self::text($v['ricevente_ruolo'], 100, 'Ruolo ricevente'),
            'ricevente_ente' => self::text($v['ricevente_ente'], 255, 'Ente ricevente'),
            'canale' => self::enumVal($v['canale'], self::CANALI_HANDOVER, 'Canale handover') ?: 'DIRETTA',
            'handover_at' => self::dateTimeVal($v['handover_at'], 'Ora handover') ?: date('Y-m-d H:i:s'),
            'conferma_stato' => $conferma,
            'conferma_by' => self::text($v['conferma_by'], 180, 'Conferma da'),
            'conferma_at' => $confermaAt,
            'copia_breve' => self::text($v['copia_breve'], 4000, 'Copia breve'),
            'note' => self::text($v['note'], 4000, 'Note handover'),
        ];
        if ($row['sbar_s'] === null && $row['sbar_a'] === null && $row['copia_breve'] === null) {
            throw new RuntimeException('Handover senza contenuto: compila SBAR o copia breve (o genera_sbar=1).');
        }
        $id = self::insertRow($pdo, 'pma_handover',
            array_merge(self::baseRow($eventId, $requestId, $row['handover_at']), $row));
        return ['id' => $id, 'handover_uuid' => $uuid, 'paziente_id' => $patientId, 'conferma_stato' => $conferma];
    }

    /** Conferma/rifiuto handover: nuovo snapshot, mai update. */
    public static function confirmHandover(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $uuid = self::uuidVal($in['handover_uuid'] ?? '', 'Handover', true);
        $old = self::latestSnapshot($pdo, 'pma_handover', 'handover_uuid', $uuid, $eventId, true);
        if (!$old) throw new RuntimeException('Handover non trovato in questo evento/tenant.');
        $stato = self::enumVal($in['conferma_stato'] ?? 'CONFERMATA',
            ['CONFERMATA','RIFIUTATA','IN_ATTESA','NON_RICHIESTA'], 'Stato conferma', true);
        $in['paziente_id'] = (int)$old['paziente_id'];
        $in['handover_uuid'] = $uuid;
        $in['conferma_stato'] = $stato;
        $in['conferma_at'] = $in['conferma_at'] ?? date('Y-m-d H:i:s');
        if (trim((string)($in['conferma_by'] ?? '')) === '' && $stato === 'CONFERMATA') {
            $in['conferma_by'] = $old['ricevente_nome'] ?? null;
        }
        return self::saveHandover($pdo, $eventId, $in, $requestId);
    }

    public static function handovers(PDO $pdo, int $eventId, ?int $patientId = null): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        return ['current' => self::currentSnapshots($pdo, 'pma_handover', 'handover_uuid', $eventId, $patientId, 200),
                'history' => self::snapshotHistory($pdo, 'pma_handover', $eventId, $patientId, 200)];
    }

    /**
     * SBAR da soli dati registrati (scheda paziente + bundle Fase 2 +
     * evacuazione corrente). Nessuna diagnosi/dose/score inventati: le
     * assenze sono dichiarate "non registrato". Nome solo se $showNames e
     * lettura clinica; mai CF/telefono.
     */
    public static function generateSbar(PDO $pdo, int $eventId, int $patientId, bool $showNames = false): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        $bundle = PmaFase2::patientBundle($pdo, $patientId, $eventId);
        $p = $bundle['paziente'];
        $eta = $bundle['eta'];
        $who = 'Paziente ' . ($p['codice_pma'] ?: ('#' . $patientId));
        if ($showNames) {
            $nome = trim(($p['cognome'] ?? '') . ' ' . ($p['nome'] ?? ''));
            if ($nome !== '' && stripos($nome, 'ignoto') === false) $who .= ' (' . $nome . ')';
        }
        $demo = [];
        if ($eta !== null) $demo[] = $eta . ' anni';
        if (!empty($p['sesso']) && $p['sesso'] !== 'N.D.') $demo[] = 'sesso ' . $p['sesso'];
        $s = [$who . ', triage ' . ($p['codice_triage_attuale'] ?? 'n.d.') .
              ($demo ? ', ' . implode(', ', $demo) : '') . '.'];
        if (!empty($p['ora_ingresso'])) $s[] = 'Ingresso PMA ' . $p['ora_ingresso'] . '.';
        if (trim((string)($p['sintomi'] ?? '')) !== '') $s[] = 'Sintomi registrati: ' . trim($p['sintomi']) . '.';
        if (trim((string)($p['diagnosi'] ?? '')) !== '') $s[] = 'Diagnosi registrata: ' . trim($p['diagnosi']) . '.';
        $b = [];
        $b[] = 'Allergie: ' . ($bundle['allergie_registrate'] ?: 'non registrate (da verificare)');
        if (trim((string)($p['patologie_croniche'] ?? '')) !== '') $b[] = 'Patologie: ' . trim($p['patologie_croniche']);
        if (trim((string)($p['terapie_corso'] ?? '')) !== '') $b[] = 'Terapie in corso: ' . trim($p['terapie_corso']);
        $vuln = $bundle['vulnerabilita_corrente'] ?? null;
        if ($vuln) {
            $flags = [];
            foreach (['minore'=>'minore','minore_non_accompagnato'=>'minore non accompagnato',
                      'anziano_fragile'=>'anziano fragile','gravidanza'=>'gravidanza',
                      'mobilita_ridotta'=>'mobilita ridotta','barriera_linguistica'=>'barriera linguistica',
                      'necessita_interprete'=>'interprete necessario','isolamento_infettivo'=>'isolamento infettivo',
                      'dipendenza_ossigeno'=>'dipendenza ossigeno','accompagnatore_necessario'=>'accompagnatore necessario']
                     as $k => $label) {
                if (!empty($vuln[$k])) $flags[] = $label;
            }
            if ($flags) $b[] = 'Vulnerabilita: ' . implode(', ', $flags);
        }
        $a = [];
        $abcde = $bundle['latest']['abcde'] ?? null;
        if ($abcde) {
            $vit = [];
            if (($abcde['frequenza_respiratoria'] ?? null) !== null) $vit[] = 'FR ' . $abcde['frequenza_respiratoria'];
            if (($abcde['spo2'] ?? null) !== null) $vit[] = 'SpO2 ' . $abcde['spo2'] . '% (' . ($abcde['spo2_contesto'] ?? 'ARIA') . ')';
            if (($abcde['frequenza_cardiaca'] ?? null) !== null) $vit[] = 'FC ' . $abcde['frequenza_cardiaca'];
            if (($abcde['pa_sistolica'] ?? null) !== null) $vit[] = 'PA ' . $abcde['pa_sistolica'] . '/' . ($abcde['pa_diastolica'] ?? '?');
            if (($abcde['gcs'] ?? null) !== null) $vit[] = 'GCS ' . $abcde['gcs'];
            if (!empty($abcde['avpu'])) $vit[] = 'AVPU ' . $abcde['avpu'];
            if (($abcde['temperatura'] ?? null) !== null) $vit[] = 'T ' . $abcde['temperatura'];
            if (($abcde['glicemia'] ?? null) !== null) $vit[] = 'glicemia ' . $abcde['glicemia'];
            $a[] = 'Ultimo ABCDE ' . ($abcde['recorded_at'] ?? '') . ': ' . ($vit ? implode(', ', $vit) : 'parametri non registrati');
            $news2 = $bundle['latest']['news2'] ?? null;
            if (!empty($news2['calcolabile'])) $a[] = 'NEWS2 ' . $news2['totale'] . ' (fascia ' . $news2['fascia'] . ')';
            $qsofa = $bundle['latest']['qsofa'] ?? null;
            if (!empty($qsofa['calcolabile'])) $a[] = 'qSOFA ' . $qsofa['totale'];
            if (!empty($abcde['vie_aeree']) && $abcde['vie_aeree'] !== 'PERVIE') $a[] = 'Vie aeree: ' . $abcde['vie_aeree'];
            if (($abcde['emorragia'] ?? '') === 'IN_ATTO') $a[] = 'Emorragia in atto registrata';
        } else {
            $a[] = 'Valutazione ABCDE non registrata';
        }
        $proc = array_slice($bundle['procedures'] ?? [], 0, 5);
        if ($proc) {
            $a[] = 'Procedure: ' . implode('; ', array_map(static function ($r) {
                return $r['tipo'] . ' (' . ($r['esito'] ?? '') . ')';
            }, $proc));
        }
        $drugs = array_filter($bundle['drugs'] ?? [], static function ($r) {
            return ($r['stato'] ?? '') === 'SOMMINISTRATO';
        });
        if ($drugs) {
            $a[] = 'Farmaci somministrati: ' . implode('; ', array_map(static function ($r) {
                return trim($r['farmaco'] . ' ' . ($r['dose_somministrata'] ?? $r['dose_prescritta'] ?? '') . ' ' . ($r['via'] ?? ''));
            }, array_slice($drugs, 0, 8)));
        }
        $o2 = $bundle['oxygen'][0] ?? null;
        if ($o2 && ($o2['tipo_registrazione'] ?? '') === 'TERAPIA_PAZIENTE' && empty($o2['fine_at'])) {
            $a[] = 'Ossigeno in corso: ' . ($o2['dispositivo'] ?? 'dispositivo non registrato') .
                   (!empty($o2['flusso_l_min']) ? ' ' . $o2['flusso_l_min'] . ' l/min' : '');
        }
        $risks = $bundle['risks'] ?? [];
        $evac = self::currentSnapshots($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $eventId, $patientId, 10);
        $evac = $evac[0] ?? null;
        $r = [];
        if ($evac) {
            $dest = $evac['destinazione_assegnata'] ?: $evac['destinazione_richiesta'];
            $r[] = 'Evacuazione ' . $evac['stato'] . ', priorita ' . $evac['priorita'] .
                   ($dest ? ', destinazione ' . $dest : ', destinazione non registrata');
            if (!empty($evac['ossigeno_necessario'])) $r[] = 'Ossigeno necessario in trasporto' .
                (!empty($evac['ossigeno_dettagli']) ? ': ' . $evac['ossigeno_dettagli'] : '');
            if (!empty($evac['monitor_necessario'])) $r[] = 'Monitor necessario in trasporto' .
                (!empty($evac['monitor_dettagli']) ? ': ' . $evac['monitor_dettagli'] : '');
            if (!empty($evac['accompagnatore_presente'])) $r[] = 'Accompagnatore presente';
        } else {
            $r[] = 'Nessuna evacuazione registrata: destinazione da definire con il responsabile PMA';
        }
        if ($risks) $r[] = 'Rischi: ' . implode('; ', $risks);
        $out = [
            's' => implode(' ', $s),
            'b' => implode('. ', $b) . '.',
            'a' => implode('. ', $a) . '.',
            'r' => implode('. ', $r) . '.',
            'rischi' => $risks ? implode('; ', $risks) : null,
        ];
        $out['copia_breve'] = $out['s'] . ' ' . $out['a'] . ' ' . $out['r'];
        $out['testo'] = "S: {$out['s']}\nB: {$out['b']}\nA: {$out['a']}\nR: {$out['r']}";
        return $out;
    }

    /**
     * Sintesi radio minimizzata: codice, triage, eta, sesso, rischi essenziali
     * (flag, senza dettaglio allergie), destinazione/mezzo operativi.
     * Mai nome, CF, telefono o note cliniche libere.
     */
    public static function radioSummary(PDO $pdo, int $eventId, int $patientId): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        $bundle = PmaFase2::patientBundle($pdo, $patientId, $eventId);
        $p = $bundle['paziente'];
        $risks = [];
        if ($bundle['allergie_registrate']) $risks[] = 'allergie registrate';
        $vuln = $bundle['vulnerabilita_corrente'] ?? null;
        if ($vuln) {
            foreach (['minore'=>'minore','gravidanza'=>'gravidanza','isolamento_infettivo'=>'isolamento',
                      'dipendenza_ossigeno'=>'ossigeno','barriera_linguistica'=>'barriera linguistica'] as $k => $label) {
                if (!empty($vuln[$k])) $risks[] = $label;
            }
        }
        $abcde = $bundle['latest']['abcde'] ?? null;
        if ($abcde && !empty($abcde['vie_aeree']) && $abcde['vie_aeree'] !== 'PERVIE') $risks[] = 'via aerea non pervia';
        if ($abcde && ($abcde['emorragia'] ?? '') === 'IN_ATTO') $risks[] = 'emorragia in atto';
        $evac = self::currentSnapshots($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $eventId, $patientId, 10);
        $evac = $evac[0] ?? null;
        $dest = $evac ? ($evac['destinazione_assegnata'] ?: $evac['destinazione_richiesta']) : null;
        $parts = ['Codice ' . ($p['codice_pma'] ?: $patientId),
                  'triage ' . ($p['codice_triage_attuale'] ?? 'n.d.')];
        if ($bundle['eta'] !== null) $parts[] = $bundle['eta'] . ' anni';
        if (!empty($p['sesso']) && $p['sesso'] !== 'N.D.') $parts[] = $p['sesso'];
        if ($risks) $parts[] = 'rischi: ' . implode(', ', $risks);
        if ($evac) $parts[] = 'evacuazione ' . $evac['stato'] . ' priorita ' . $evac['priorita'];
        if ($dest) $parts[] = 'destinazione ' . $dest;
        if ($evac && !empty($evac['mezzo_testo'])) $parts[] = 'mezzo ' . $evac['mezzo_testo'];
        return [
            'codice_pma' => $p['codice_pma'] ?? null,
            'triage' => $p['codice_triage_attuale'] ?? null,
            'eta' => $bundle['eta'],
            'sesso' => $p['sesso'] ?? null,
            'rischi_essenziali' => $risks,
            'evacuazione_stato' => $evac['stato'] ?? null,
            'destinazione' => $dest,
            'testo' => implode(', ', $parts) . '.',
        ];
    }

    // --------------------------------------------------------------- logistica
    private const ITEM_FIELDS = ['categoria','codice','nome','unita','soglia_minima','lotto','scadenza',
        'numero_seriale','fonte','fonte_dettaglio','area_id','postazione_id','stato','note'];

    /**
     * Item logistico snapshot. Creazione e aggiornamenti operativi (stato,
     * area/postazione, note, lotto/scadenze) da operator; modificare codice,
     * categoria o soglia di un item esistente e' configurazione: manager.
     * La quantita' non sta qui: nasce solo dai movimenti (ledger).
     */
    public static function saveLogisticsItem(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $uuid = self::uuidVal($in['item_uuid'] ?? '', 'Item logistico');
        $old = null;
        if ($uuid) {
            $old = self::latestSnapshot($pdo, 'pma_logistica_items', 'item_uuid', $uuid, $eventId, true);
            if (!$old) throw new RuntimeException('Item logistico non trovato in questo evento/tenant.');
        } else {
            $uuid = self::uuid();
        }
        $v = self::mergeInput($old, $in, self::ITEM_FIELDS);
        $codice = self::text($v['codice'], 60, 'Codice item', true);
        $categoria = self::enumVal($v['categoria'], self::CATEGORIE_LOGISTICA, 'Categoria item', true);
        $soglia = self::qtyVal($v['soglia_minima'], 'Soglia minima', false, true);
        if ($old && !self::canManage()) {
            $configChanged = $codice !== (string)$old['codice'] || $categoria !== (string)$old['categoria']
                || ($soglia === null) !== ($old['soglia_minima'] === null)
                || ($soglia !== null && $old['soglia_minima'] !== null
                    && abs($soglia - (float)$old['soglia_minima']) > 0.0005);
            if ($configChanged) {
                throw new RuntimeException('Codice/categoria/soglia item esistente: configurazione solo responsabile/admin.');
            }
        }
        // Codice univoco tra item correnti dell'evento (sotto lock evento).
        $s = $pdo->prepare("SELECT id FROM events WHERE id=? FOR UPDATE");
        $s->execute([$eventId]);
        foreach (self::currentSnapshots($pdo, 'pma_logistica_items', 'item_uuid', $eventId, null, 2000) as $other) {
            if ($other['item_uuid'] !== $uuid && strcasecmp((string)$other['codice'], $codice) === 0) {
                throw new RuntimeException('Codice item gia usato in questo evento: ' . $codice);
            }
        }
        [$areaId, $postazioneId] = self::areaPosition($pdo, $eventId, $v['area_id'], $v['postazione_id']);
        $row = [
            'item_uuid' => $uuid,
            'supersedes_uuid' => $old['sync_uuid'] ?? null,
            'categoria' => $categoria,
            'codice' => $codice,
            'nome' => self::text($v['nome'], 255, 'Nome item', true),
            'unita' => self::text($v['unita'], 30, 'Unita item') ?: 'unita',
            'soglia_minima' => $soglia,
            'lotto' => self::text($v['lotto'], 80, 'Lotto'),
            'scadenza' => self::dateVal($v['scadenza'], 'Scadenza'),
            'numero_seriale' => self::text($v['numero_seriale'], 120, 'Numero seriale'),
            'fonte' => self::enumVal($v['fonte'], self::FONTI_LOGISTICA, 'Fonte dichiarativa') ?: 'DOTAZIONE_PMA',
            'fonte_dettaglio' => self::text($v['fonte_dettaglio'], 500, 'Dettaglio fonte'),
            'area_id' => $areaId,
            'postazione_id' => $postazioneId,
            'stato' => self::enumVal($v['stato'], self::STATI_ITEM, 'Stato item') ?: 'DISPONIBILE',
            'note' => self::text($v['note'], 4000, 'Note item'),
        ];
        $id = self::insertRow($pdo, 'pma_logistica_items',
            array_merge(self::baseRow($eventId, $requestId), $row));
        $saldo = null;
        if (!$old && isset($in['quantita_iniziale']) && $in['quantita_iniziale'] !== '') {
            $qtyIniziale = self::qtyVal($in['quantita_iniziale'], 'Quantita iniziale item', false, true);
            if ($qtyIniziale !== null && $qtyIniziale > 0) {
                $mov = self::logisticsMovement($pdo, $eventId, [
                    'item_uuid' => $uuid, 'tipo' => 'CARICO', 'quantita' => $qtyIniziale,
                    'area_id' => $areaId, 'postazione_id' => $postazioneId,
                    'lotto' => $row['lotto'], 'scadenza' => $row['scadenza'],
                    'motivo' => 'Carico iniziale alla creazione item',
                ], null);
                $saldo = $mov['saldo_dopo'];
            } else {
                $saldo = 0.0;
            }
        }
        return ['id' => $id, 'item_uuid' => $uuid, 'codice' => $codice, 'stato' => $row['stato'],
                'saldo_dopo' => $saldo];
    }

    /** Giacenza corrente da ledger (SUM delta) per item_uuid nell'evento. */
    public static function logisticsBalance(PDO $pdo, int $eventId, string $itemUuid): float {
        [$w, $p] = self::tenantFilter('m');
        $s = $pdo->prepare("SELECT COALESCE(SUM(m.delta),0) FROM pma_logistica_movimenti m
            JOIN events e ON e.id=m.event_id WHERE m.item_uuid=? AND m.event_id=? AND $w");
        $s->execute(array_merge([$itemUuid, $eventId], $p));
        return round((float)$s->fetchColumn(), 3);
    }

    /**
     * Movimento logistico append-only. Delta calcolato dal tipo:
     * + CARICO/RIFORNIMENTO_RICEVUTO/RESTITUZIONE, - CONSUMO/SCARICO,
     * 0 TRASFERIMENTO/RICHIESTA_RIFORNIMENTO/GUASTO/RIPARAZIONE/ASSEGNAZIONE
     * (quantita' dichiarata registrata, giacenza fisica invariata; lo stato
     * item si aggiorna con saveLogisticsItem). CORREZIONE: delta firmato
     * esplicito, solo manager con motivo, unico caso con saldo negativo
     * ammesso. Ogni altro movimento con saldo_dopo < 0 e' rifiutato.
     */
    public static function logisticsMovement(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $itemUuid = self::uuidVal($in['item_uuid'] ?? '', 'Item logistico', true);
        $item = self::latestSnapshot($pdo, 'pma_logistica_items', 'item_uuid', $itemUuid, $eventId, true);
        if (!$item) throw new RuntimeException('Item logistico non trovato in questo evento/tenant.');
        $tipo = self::enumVal($in['tipo'] ?? '', self::TIPI_MOVIMENTO, 'Tipo movimento', true);
        $motivo = self::text($in['motivo'] ?? '', 2000, 'Motivo movimento');
        $saldoPrima = self::logisticsBalance($pdo, $eventId, $itemUuid);
        if ($tipo === 'CORREZIONE') {
            self::assertManage('Correzione giacenza logistica');
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per correzione giacenza.');
            $err = null;
            $delta = PmaFase0::floatInRange($in['delta'] ?? '', -1000000, 1000000, 'Delta correzione', $err);
            if ($err || $delta === null || abs($delta) < 0.0005) {
                throw new RuntimeException('Delta correzione obbligatorio e diverso da zero.');
            }
            $delta = round($delta, 3);
            $quantita = abs($delta);
        } else {
            $quantita = self::qtyVal($in['quantita'] ?? '', 'Quantita movimento', true);
            $sign = ['CARICO'=>1,'RIFORNIMENTO_RICEVUTO'=>1,'RESTITUZIONE'=>1,'CONSUMO'=>-1,'SCARICO'=>-1][$tipo] ?? 0;
            $delta = round($sign * $quantita, 3);
        }
        $saldoDopo = round($saldoPrima + $delta, 3);
        if ($saldoDopo < 0 && $tipo !== 'CORREZIONE') {
            throw new RuntimeException('Giacenza insufficiente: saldo ' . $saldoPrima . ' ' . $item['unita'] .
                ', movimento ' . $delta . '. Registra prima un carico o una correzione responsabile.');
        }
        [$areaId, $postazioneId] = self::areaPosition($pdo, $eventId,
            $in['area_id'] ?? $item['area_id'],
            $in['postazione_id'] ?? (isset($in['area_id']) ? null : $item['postazione_id']));
        $row = [
            'item_uuid' => $itemUuid,
            'item_id' => (int)$item['id'],
            'tipo' => $tipo,
            'quantita' => $quantita,
            'delta' => $delta,
            'saldo_prima' => $saldoPrima,
            'saldo_dopo' => $saldoDopo,
            'area_id' => $areaId,
            'postazione_id' => $postazioneId,
            'lotto' => self::text($in['lotto'] ?? $item['lotto'], 80, 'Lotto movimento'),
            'scadenza' => self::dateVal($in['scadenza'] ?? $item['scadenza'], 'Scadenza movimento'),
            'documento_ref' => self::text($in['documento_ref'] ?? '', 180, 'Documento movimento'),
            'motivo' => $motivo,
            'note' => self::text($in['note'] ?? '', 4000, 'Note movimento'),
        ];
        $recordedAt = !empty($in['recorded_at']) ? self::dateTimeVal($in['recorded_at'], 'Ora movimento') : null;
        $id = self::insertRow($pdo, 'pma_logistica_movimenti',
            array_merge(self::baseRow($eventId, $requestId, $recordedAt), $row));
        return ['id' => $id, 'item_uuid' => $itemUuid, 'tipo' => $tipo,
                'delta' => $delta, 'saldo_prima' => $saldoPrima, 'saldo_dopo' => $saldoDopo];
    }

    /** Item correnti con giacenza da ledger, movimenti recenti e critici. */
    public static function logistics(PDO $pdo, int $eventId, bool $viewer = false, int $movementLimit = 200): array {
        self::assertEvent($pdo, $eventId, false);
        if ($viewer || !self::canRead()) {
            if (!self::canAggregate()) throw new RuntimeException('Lettura negata.');
            $items = self::logisticsCurrent($pdo, $eventId);
            $min = array_map(static function ($r) {
                return ['item_uuid' => $r['item_uuid'], 'categoria' => $r['categoria'],
                    'codice' => $r['codice'], 'nome' => $r['nome'], 'unita' => $r['unita'],
                    'stato' => $r['stato'], 'quantita' => $r['quantita'],
                    'critico' => $r['critico'], 'motivi_critici' => $r['motivi_critici']];
            }, $items);
            return ['current' => $min, 'movements' => [],
                    'critical' => array_values(array_filter($min, static function ($r) { return $r['critico']; }))];
        }
        $items = self::logisticsCurrent($pdo, $eventId);
        [$w, $p] = self::tenantFilter('m');
        $sql = "SELECT m.* FROM pma_logistica_movimenti m JOIN events e ON e.id=m.event_id
                WHERE m.event_id=? AND $w";
        $params = array_merge([$eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        $sql .= " ORDER BY m.id DESC LIMIT " . max(1, min(1000, $movementLimit));
        $s = $pdo->prepare($sql); $s->execute($params);
        return ['current' => $items, 'movements' => $s->fetchAll(PDO::FETCH_ASSOC),
                'critical' => array_values(array_filter($items, static function ($r) { return $r['critico']; }))];
    }
    private static function logisticsCurrent(PDO $pdo, int $eventId): array {
        $items = self::currentSnapshots($pdo, 'pma_logistica_items', 'item_uuid', $eventId, null, 2000);
        [$w, $p] = self::tenantFilter('m');
        $s = $pdo->prepare("SELECT m.item_uuid, COALESCE(SUM(m.delta),0) qty,
                SUM(CASE WHEN m.tipo='RICHIESTA_RIFORNIMENTO' THEN 1 ELSE 0 END) richieste,
                MAX(m.recorded_at) ultimo_movimento_at
            FROM pma_logistica_movimenti m JOIN events e ON e.id=m.event_id
            WHERE m.event_id=? AND $w GROUP BY m.item_uuid");
        $s->execute(array_merge([$eventId], $p));
        $balances = [];
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) $balances[$r['item_uuid']] = $r;
        $today = new DateTimeImmutable('today');
        foreach ($items as &$r) {
            $bal = $balances[$r['item_uuid']] ?? null;
            $r['quantita'] = $bal ? round((float)$bal['qty'], 3) : 0.0;
            $r['richieste_rifornimento'] = $bal ? (int)$bal['richieste'] : 0;
            $r['ultimo_movimento_at'] = $bal['ultimo_movimento_at'] ?? null;
            $motivi = [];
            if ($r['soglia_minima'] !== null && $r['quantita'] <= (float)$r['soglia_minima']) $motivi[] = 'SOTTO_SOGLIA';
            if (in_array($r['categoria'], ['MATERIALE_CRITICO','OSSIGENO_BOMBOLA'], true) && $r['quantita'] <= 0) $motivi[] = 'ESAURITO_CRITICO';
            if (in_array($r['stato'], ['GUASTO','FUORI_SERVIZIO','ESAURITO'], true)) $motivi[] = 'STATO_' . $r['stato'];
            if (!empty($r['scadenza'])) {
                $exp = DateTimeImmutable::createFromFormat('Y-m-d', (string)$r['scadenza']);
                if ($exp && $exp < $today) $motivi[] = 'SCADUTO';
                elseif ($exp && $exp <= $today->modify('+30 days')) $motivi[] = 'IN_SCADENZA_30GG';
            }
            $r['motivi_critici'] = $motivi;
            $r['critico'] = $motivi !== [];
            $r['sotto_soglia'] = in_array('SOTTO_SOGLIA', $motivi, true);
        }
        unset($r);
        return $items;
    }

    // ------------------------------------------------------------ comunicazioni
    private const COM_FIELDS = ['paziente_id','evacuazione_uuid','canale','direzione','mittente','destinatario',
        'oggetto_tipo','messaggio','esito','richiamata_at','richiamata_stato','template_key','note'];

    /**
     * Registra una comunicazione avvenuta o da richiamare. Nessun invio
     * esterno: il backend non trasmette nulla. Con comunicazione_uuid
     * aggiorna esito/richiamata con nuovo snapshot.
     */
    public static function saveCommunication(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $uuid = self::uuidVal($in['comunicazione_uuid'] ?? '', 'Comunicazione');
        $old = null;
        if ($uuid) {
            $old = self::latestSnapshot($pdo, 'pma_comunicazioni', 'comunicazione_uuid', $uuid, $eventId, true);
            if (!$old) throw new RuntimeException('Comunicazione non trovata in questo evento/tenant.');
        } else {
            $uuid = self::uuid();
        }
        $v = self::mergeInput($old, $in, self::COM_FIELDS);
        $patientId = (int)($v['paziente_id'] ?? 0) ?: null;
        if ($patientId && !PmaFase0::patient($pdo, $patientId, $eventId, false)) {
            throw new RuntimeException('Paziente comunicazione non trovato in questo evento/tenant.');
        }
        $evacUuid = self::uuidVal($v['evacuazione_uuid'], 'Evacuazione comunicazione');
        if ($evacUuid) {
            $evac = self::latestSnapshot($pdo, 'pma_evacuazioni', 'evacuazione_uuid', $evacUuid, $eventId, false);
            if (!$evac) throw new RuntimeException('Evacuazione comunicazione non trovata in questo evento/tenant.');
            if ($patientId && (int)$evac['paziente_id'] !== $patientId) {
                throw new RuntimeException('Evacuazione comunicazione di altro paziente.');
            }
            $patientId = $patientId ?: (int)$evac['paziente_id'];
        }
        $richiamataStato = self::enumVal($v['richiamata_stato'], self::STATI_RICHIAMATA, 'Stato richiamata')
            ?: 'NON_NECESSARIA';
        $richiamataAt = self::dateTimeVal($v['richiamata_at'], 'Ora richiamata', true);
        if ($richiamataStato === 'DA_RICHIAMARE' && $richiamataAt === null) {
            throw new RuntimeException('Ora richiamata obbligatoria se DA_RICHIAMARE.');
        }
        $row = [
            'comunicazione_uuid' => $uuid,
            'supersedes_uuid' => $old['sync_uuid'] ?? null,
            'paziente_id' => $patientId,
            'evacuazione_uuid' => $evacUuid,
            'canale' => self::enumVal($v['canale'], self::CANALI_COMUNICAZIONE, 'Canale comunicazione', true),
            'direzione' => self::enumVal($v['direzione'], self::DIREZIONI_COMUNICAZIONE, 'Direzione comunicazione') ?: 'IN_USCITA',
            'mittente' => self::text($v['mittente'], 255, 'Mittente'),
            'destinatario' => self::text($v['destinatario'], 255, 'Destinatario'),
            'oggetto_tipo' => self::enumVal($v['oggetto_tipo'], self::OGGETTI_COMUNICAZIONE, 'Oggetto comunicazione') ?: 'ALTRO',
            'messaggio' => self::text($v['messaggio'], 8000, 'Messaggio'),
            'esito' => self::text($v['esito'], 255, 'Esito comunicazione'),
            'richiamata_at' => $richiamataAt,
            'richiamata_stato' => $richiamataStato,
            'template_key' => self::text($v['template_key'], 60, 'Template comunicazione'),
            'note' => self::text($v['note'], 4000, 'Note comunicazione'),
        ];
        if ($row['messaggio'] === null && $row['esito'] === null && $richiamataStato !== 'DA_RICHIAMARE') {
            throw new RuntimeException('Comunicazione senza messaggio ne esito.');
        }
        $recordedAt = !empty($in['recorded_at']) ? self::dateTimeVal($in['recorded_at'], 'Ora comunicazione') : null;
        $id = self::insertRow($pdo, 'pma_comunicazioni',
            array_merge(self::baseRow($eventId, $requestId, $recordedAt), $row));
        return ['id' => $id, 'comunicazione_uuid' => $uuid, 'oggetto_tipo' => $row['oggetto_tipo'],
                'richiamata_stato' => $richiamataStato];
    }

    public static function communications(PDO $pdo, int $eventId, ?int $patientId = null, int $limit = 200): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        $current = self::currentSnapshots($pdo, 'pma_comunicazioni', 'comunicazione_uuid', $eventId, $patientId, $limit);
        $pending = array_values(array_filter($current, static function ($r) {
            return ($r['richiamata_stato'] ?? '') === 'DA_RICHIAMARE';
        }));
        return ['current' => $current, 'pending_callbacks' => $pending,
                'history' => self::snapshotHistory($pdo, 'pma_comunicazioni', $eventId, $patientId, $limit)];
    }

    /**
     * Testi pronti da leggere/trasmettere manualmente (nessun invio).
     * $context: chiavi opzionali da dashboard/contesto UI (conteggi, codice
     * paziente, destinazione, item...). Valori assenti = segnaposto [..],
     * mai dati inventati; mai nomi paziente nei template.
     */
    public static function templates(array $context = []): array {
        $g = static function (string $k, string $placeholder) use ($context): string {
            $v = $context[$k] ?? null;
            return ($v === null || $v === '') ? $placeholder : (string)$v;
        };
        $pma = $g('pma_nome', '[PMA]');
        $codice = $g('codice_pma', '[codice paziente]');
        $triage = $g('triage', '[triage]');
        $dest = $g('destinazione', '[destinazione]');
        $item = $g('item_nome', '[materiale]');
        $qty = $g('quantita', '[quantita]');
        return [
            ['key' => 'saturazione', 'oggetto_tipo' => 'SATURAZIONE', 'canale' => 'RADIO',
             'titolo' => 'Segnalazione saturazione PMA',
             'testo' => "Qui $pma. Segnaliamo saturazione: pazienti presenti " . $g('pazienti_presenti', '[n]') .
                        ', capacita ' . $g('capacita', '[n]') . ', in attesa evacuazione ' .
                        $g('in_attesa_evacuazione', '[n]') . '. Richiediamo indicazioni e supporto evacuazioni.'],
            ['key' => 'richiesta_evacuazione', 'oggetto_tipo' => 'RICHIESTA_EVACUAZIONE', 'canale' => 'TELEFONO',
             'titolo' => 'Richiesta evacuazione paziente',
             'testo' => "Qui $pma. Richiesta evacuazione paziente codice $codice, triage $triage, " .
                        'priorita ' . $g('priorita', '[priorita]') . ", destinazione richiesta $dest. " .
                        'Esigenze trasporto: ' . $g('esigenze_trasporto', '[ossigeno/monitor/accompagnatore]') . '.'],
            ['key' => 'sollecito_accettazione', 'oggetto_tipo' => 'ACCETTAZIONE', 'canale' => 'TELEFONO',
             'titolo' => 'Sollecito accettazione destinazione',
             'testo' => "Qui $pma. Sollecitiamo accettazione per paziente codice $codice, triage $triage, " .
                        "destinazione $dest, in attesa da " . $g('attesa_min', '[minuti]') . ' minuti.'],
            ['key' => 'mezzo_in_arrivo', 'oggetto_tipo' => 'LOGISTICA', 'canale' => 'RADIO',
             'titolo' => 'Conferma mezzo in arrivo al PMA',
             'testo' => "Qui $pma. Confermiamo mezzo " . $g('mezzo', '[mezzo]') .
                        " in arrivo per paziente codice $codice. Accesso evacuazione libero, paziente pronto al carico."],
            ['key' => 'rifornimento', 'oggetto_tipo' => 'RIFORNIMENTO', 'canale' => 'RADIO',
             'titolo' => 'Richiesta rifornimento',
             'testo' => "Qui $pma. Richiediamo rifornimento: $item, quantita $qty " . $g('unita', '') .
                        '. Giacenza attuale ' . $g('giacenza', '[giacenza]') . '.'],
            ['key' => 'logistica_guasto', 'oggetto_tipo' => 'LOGISTICA', 'canale' => 'RADIO',
             'titolo' => 'Segnalazione guasto materiale',
             'testo' => "Qui $pma. Segnaliamo guasto/fuori servizio: $item (" . $g('item_codice', '[codice]') .
                        '). Richiediamo sostituzione o indicazioni.'],
            ['key' => 'chiusura_pma', 'oggetto_tipo' => 'ALTRO', 'canale' => 'RADIO',
             'titolo' => 'Chiusura operativa PMA',
             'testo' => "Qui $pma. Comunichiamo chiusura operativa: pazienti evacuati " .
                        $g('pazienti_evacuati', '[n]') . ', moduli cartacei rientrati ' .
                        $g('moduli_rientrati', '[n]') . ' su ' . $g('moduli_emessi', '[n]') . '.'],
        ];
    }

    // ----------------------------------------------------------- moduli cartacei
    /**
     * Payload QR del modulo: solo il codice non sensibile, nessun dato
     * paziente/clinico. Formato stabile GEEM-PMA-MODULO:{codice}.
     */
    public static function qrPayload(string $codice): string {
        $codice = trim($codice);
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_]{2,59}$/', $codice)) {
            throw new RuntimeException('Codice modulo non valido per payload QR.');
        }
        return 'GEEM-PMA-MODULO:' . $codice;
    }

    /**
     * Emissione batch numerata di moduli cartacei. Codice = prefisso +
     * sequenza a 4 cifre, univoco per evento; prefisso di default
     * PMA{eventId}-{AAAAMMGG}- (o prefisso dichiarato in input).
     * Stato PREPARATO, oppure EMESSO se issued_to dichiarato.
     * Serializzato dal lock sulla riga evento dentro la transazione.
     */
    public static function issuePaperForms(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $tipo = self::enumVal($in['tipo'] ?? '', self::TIPI_MODULO, 'Tipo modulo', true);
        $qtyErr = null;
        $quantita = PmaFase0::intInRange($in['quantita'] ?? 1, 1, 200, 'Quantita moduli', $qtyErr);
        if ($qtyErr || $quantita === null) throw new RuntimeException($qtyErr ?: 'Quantita moduli obbligatoria.');
        $prefisso = self::text($in['prefisso'] ?? '', 40, 'Prefisso modulo')
            ?: ('PMA' . $eventId . '-' . date('Ymd') . '-');
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9\-_]*$/', $prefisso)) {
            throw new RuntimeException('Prefisso modulo non valido (lettere, numeri, trattino, underscore).');
        }
        $patientId = (int)($in['paziente_id'] ?? 0) ?: null;
        if ($patientId && !PmaFase0::patient($pdo, $patientId, $eventId, false)) {
            throw new RuntimeException('Paziente modulo non trovato in questo evento/tenant.');
        }
        $issuedToVol = self::eventVolunteer($pdo, $eventId, (int)($in['issued_to_volunteer_id'] ?? 0), 'Assegnatario modulo');
        $issuedTo = self::text($in['issued_to_testo'] ?? '', 255, 'Assegnatario modulo')
            ?: self::volunteerName($issuedToVol);
        $stato = $issuedTo !== null ? 'EMESSO' : 'PREPARATO';
        $issuedAt = $stato === 'EMESSO'
            ? (self::dateTimeVal($in['issued_at'] ?? '', 'Ora emissione') ?: date('Y-m-d H:i:s')) : null;
        // Lock evento: sequenza e unicita' codice coerenti fino al commit.
        $s = $pdo->prepare("SELECT id FROM events WHERE id=? FOR UPDATE");
        $s->execute([$eventId]);
        [$w, $p] = self::tenantFilter('x');
        $s = $pdo->prepare("SELECT DISTINCT x.codice FROM pma_moduli_cartacei x
            JOIN events e ON e.id=x.event_id WHERE x.event_id=? AND $w AND x.codice LIKE ?");
        $s->execute(array_merge([$eventId], $p, [$prefisso . '%']));
        $maxSeq = 0;
        $existing = [];
        foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $codice) {
            $existing[strtoupper((string)$codice)] = true;
            $suffix = substr((string)$codice, strlen($prefisso));
            if (preg_match('/^(\d+)$/', $suffix, $m)) $maxSeq = max($maxSeq, (int)$m[1]);
        }
        $created = [];
        for ($i = 1; $i <= $quantita; $i++) {
            do {
                $maxSeq++;
                $codice = $prefisso . str_pad((string)$maxSeq, 4, '0', STR_PAD_LEFT);
            } while (isset($existing[strtoupper($codice)]));
            if (mb_strlen($codice) > 60) throw new RuntimeException('Codice modulo troppo lungo: accorcia il prefisso.');
            $existing[strtoupper($codice)] = true;
            $moduloUuid = self::uuid();
            $row = [
                'modulo_uuid' => $moduloUuid, 'supersedes_uuid' => null,
                'codice' => $codice, 'tipo' => $tipo, 'paziente_id' => $patientId,
                'stato' => $stato,
                'issued_to_testo' => $issuedTo,
                'issued_to_volunteer_id' => $issuedToVol ? (int)$issuedToVol['id'] : null,
                'issued_at' => $issuedAt,
                'source' => self::text($in['source'] ?? '', 60, 'Fonte modulo') ?: 'CARTACEO',
                'note' => self::text($in['note'] ?? '', 2000, 'Note modulo'),
            ];
            // client_request_id solo sulla prima riga del batch (idempotenza POST).
            $id = self::insertRow($pdo, 'pma_moduli_cartacei',
                array_merge(self::baseRow($eventId, $i === 1 ? $requestId : null), $row));
            $created[] = ['id' => $id, 'modulo_uuid' => $moduloUuid, 'codice' => $codice,
                          'tipo' => $tipo, 'stato' => $stato, 'qr_payload' => self::qrPayload($codice)];
        }
        return ['moduli' => $created, 'quantita' => count($created), 'prefisso' => $prefisso];
    }

    private const MODULO_FIELDS = ['paziente_id','issued_to_testo','issued_to_volunteer_id','issued_at',
        'returned_at','clinical_at','source','duplicate_note','conflict_note','note'];

    /**
     * Transizione modulo cartaceo (snapshot). VERIFICATO e riattivazione da
     * ANNULLATO/SMARRITO: manager. ANNULLATO da IN_USO: manager con motivo.
     * Identificazione per modulo_uuid oppure codice (univoco per evento).
     */
    public static function transitionPaperForm(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $old = self::resolvePaperForm($pdo, $eventId, $in, true);
        $to = self::enumVal($in['stato'] ?? ($in['nuovo_stato'] ?? ''), self::STATI_MODULO, 'Stato modulo', true);
        $from = (string)$old['stato'];
        $motivo = self::text($in['motivo'] ?? '', 2000, 'Motivo transizione modulo');
        $override = self::boolVal($in['override'] ?? 0) === 1;
        if ($to !== $from && !in_array($to, self::TRANSIZIONI_MODULO[$from] ?? [], true)) {
            if (!($override && self::canManage() && $motivo !== null)) {
                throw new RuntimeException("Transizione modulo $from -> $to non consentita: serve override responsabile con motivo.");
            }
        }
        if ($to === 'VERIFICATO') {
            self::assertManage('Verifica modulo cartaceo');
            if (!empty($old['transcribed_by_user_id'])
                && (int)$old['transcribed_by_user_id'] === (int)($_SESSION['user_id'] ?? 0)
                && !$override) {
                throw new RuntimeException('Verifica modulo: verificatore diverso dal trascrittore, oppure override responsabile con motivo.');
            }
            if ($override && $motivo === null) throw new RuntimeException('Motivo obbligatorio per override verifica modulo.');
        }
        if (($from === 'ANNULLATO' || $from === 'SMARRITO') && $to !== $from) {
            self::assertManage('Riattivazione modulo annullato/smarrito');
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per riattivazione modulo.');
        }
        if ($to === 'ANNULLATO' && $from === 'IN_USO') {
            self::assertManage('Annullamento modulo in uso');
            if ($motivo === null) throw new RuntimeException('Motivo obbligatorio per annullare un modulo in uso.');
        }
        if (in_array($to, ['ANNULLATO','SMARRITO'], true) && $to !== $from && $motivo === null) {
            throw new RuntimeException('Motivo obbligatorio per modulo annullato/smarrito.');
        }
        $v = self::mergeInput($old, $in, self::MODULO_FIELDS);
        $patientId = (int)($v['paziente_id'] ?? 0) ?: null;
        if ($patientId && !PmaFase0::patient($pdo, $patientId, $eventId, false)) {
            throw new RuntimeException('Paziente modulo non trovato in questo evento/tenant.');
        }
        $issuedToVol = self::eventVolunteer($pdo, $eventId, (int)($v['issued_to_volunteer_id'] ?? 0), 'Assegnatario modulo');
        $now = date('Y-m-d H:i:s');
        $row = [
            'modulo_uuid' => $old['modulo_uuid'],
            'supersedes_uuid' => $old['sync_uuid'],
            'codice' => $old['codice'],
            'tipo' => $old['tipo'],
            'paziente_id' => $patientId,
            'stato' => $to,
            'issued_to_testo' => self::text($v['issued_to_testo'], 255, 'Assegnatario modulo')
                ?: self::volunteerName($issuedToVol),
            'issued_to_volunteer_id' => $issuedToVol ? (int)$issuedToVol['id'] : null,
            'issued_at' => self::dateTimeVal($v['issued_at'], 'Ora emissione')
                ?: ($to === 'EMESSO' && $from !== 'EMESSO' ? $now : null),
            'returned_at' => self::dateTimeVal($v['returned_at'], 'Ora rientro')
                ?: ($to === 'RIENTRATO' && $from !== 'RIENTRATO' ? $now : null),
            'transcribed_by_user_id' => $old['transcribed_by_user_id'],
            'transcribed_by_nome' => $old['transcribed_by_nome'],
            'transcribed_at' => $old['transcribed_at'],
            'verified_by_user_id' => $old['verified_by_user_id'],
            'verified_by_nome' => $old['verified_by_nome'],
            'verified_at' => $old['verified_at'],
            'clinical_at' => self::dateTimeVal($v['clinical_at'], 'Ora clinica modulo'),
            'source' => self::text($v['source'], 60, 'Fonte modulo') ?: 'CARTACEO',
            'duplicate_note' => self::text($v['duplicate_note'], 2000, 'Note duplicato modulo'),
            'conflict_note' => self::text($v['conflict_note'], 2000, 'Note conflitto modulo'),
            'note' => self::text($v['note'], 2000, 'Note modulo'),
        ];
        if ($to === 'TRASCRITTO' && $from !== 'TRASCRITTO') {
            $row['transcribed_by_user_id'] = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            $row['transcribed_by_nome'] = $_SESSION['nome'] ?? null;
            $row['transcribed_at'] = $now;
        }
        if ($to === 'VERIFICATO' && $from !== 'VERIFICATO') {
            $row['verified_by_user_id'] = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
            $row['verified_by_nome'] = $_SESSION['nome'] ?? null;
            $row['verified_at'] = $now;
        }
        if ($motivo !== null) {
            $row['note'] = trim(($row['note'] ? $row['note'] . ' | ' : '') . 'Motivo: ' . $motivo);
        }
        $id = self::insertRow($pdo, 'pma_moduli_cartacei',
            array_merge(self::baseRow($eventId, $requestId), $row));
        return ['id' => $id, 'modulo_uuid' => $old['modulo_uuid'], 'codice' => $old['codice'],
                'stato' => $to, 'stato_precedente' => $from, 'qr_payload' => self::qrPayload($old['codice'])];
    }

    /** Modulo corrente per modulo_uuid o codice, con lock opzionale. */
    private static function resolvePaperForm(PDO $pdo, int $eventId, array $in, bool $forUpdate = false): array {
        $uuid = self::uuidVal($in['modulo_uuid'] ?? '', 'Modulo');
        if ($uuid) {
            $row = self::latestSnapshot($pdo, 'pma_moduli_cartacei', 'modulo_uuid', $uuid, $eventId, $forUpdate);
            if ($row) return $row;
            throw new RuntimeException('Modulo cartaceo non trovato in questo evento/tenant.');
        }
        $codice = self::text($in['codice_modulo'] ?? ($in['codice'] ?? ''), 60, 'Codice modulo', true);
        // Accetta anche il payload QR completo incollato/scansionato.
        if (strpos($codice, 'GEEM-PMA-MODULO:') === 0) $codice = substr($codice, strlen('GEEM-PMA-MODULO:'));
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.* FROM pma_moduli_cartacei x JOIN events e ON e.id=x.event_id
                WHERE x.event_id=? AND $w AND x.codice=?";
        $params = array_merge([$eventId], $p, [$codice]);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        $sql .= " ORDER BY x.id DESC LIMIT 1";
        if ($forUpdate) $sql .= " FOR UPDATE";
        $s = $pdo->prepare($sql); $s->execute($params);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Modulo cartaceo ' . $codice . ' non trovato in questo evento/tenant.');
        return $row;
    }

    public static function paperForms(PDO $pdo, int $eventId, ?int $patientId = null, bool $viewer = false): array {
        self::assertEvent($pdo, $eventId, false);
        if ($viewer || !self::canRead()) {
            if (!self::canAggregate()) throw new RuntimeException('Lettura negata.');
            $rows = self::currentSnapshots($pdo, 'pma_moduli_cartacei', 'modulo_uuid', $eventId, $patientId, 1000);
            $min = array_map(static function ($r) {
                return ['codice' => $r['codice'], 'tipo' => $r['tipo'], 'stato' => $r['stato'],
                        'issued_at' => $r['issued_at'] ?? null, 'returned_at' => $r['returned_at'] ?? null];
            }, $rows);
            return ['current' => $min, 'history' => []];
        }
        $current = self::currentSnapshots($pdo, 'pma_moduli_cartacei', 'modulo_uuid', $eventId, $patientId, 1000);
        foreach ($current as &$r) $r['qr_payload'] = self::qrPayload($r['codice']);
        unset($r);
        return ['current' => $current,
                'history' => self::snapshotHistory($pdo, 'pma_moduli_cartacei', $eventId, $patientId, 1000)];
    }

    // ------------------------------------------------------------- trascrizioni
    private static function contentHash(string $contenuto): string {
        $norm = preg_replace('/\s+/u', ' ', mb_strtolower(trim($contenuto)));
        return hash('sha256', (string)$norm);
    }

    /**
     * Trascrizione di un dato da modulo cartaceo. Riconciliazione:
     * stesso modulo+tipo_dato+clinical_at+hash contenuto = DUPLICATO
     * (duplicato_di_uuid, nessuna riga diario); stesso modulo+tipo+ora con
     * contenuto diverso = CONFLITTO (nessuna riga diario finche' non
     * verificata). Altrimenti DA_VERIFICARE + riga pma_diario_clinico con
     * recorded_at = ora clinica, created_at = inserimento, nota marcata
     * fonte cartacea, solo se paziente aperto. Su paziente chiuso: solo
     * manager, nessuna riga diario.
     */
    public static function saveTranscription(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        self::assertEvent($pdo, $eventId, true);
        $modulo = self::resolvePaperForm($pdo, $eventId, $in, true);
        if ($modulo['stato'] === 'PREPARATO') {
            throw new RuntimeException('Modulo non ancora emesso (PREPARATO): emettilo prima di trascrivere.');
        }
        if (in_array($modulo['stato'], ['ANNULLATO','SMARRITO'], true)) {
            self::assertManage('Trascrizione da modulo ' . $modulo['stato']);
            if (trim((string)($in['motivo'] ?? '')) === '') {
                throw new RuntimeException('Motivo obbligatorio per trascrivere da modulo annullato/smarrito.');
            }
        }
        $patientId = (int)($in['paziente_id'] ?? 0) ?: (int)($modulo['paziente_id'] ?? 0);
        if ($patientId <= 0) throw new RuntimeException('Paziente trascrizione obbligatorio (modulo senza paziente assegnato).');
        if (!empty($modulo['paziente_id']) && (int)$modulo['paziente_id'] !== $patientId) {
            throw new RuntimeException('Modulo assegnato ad altro paziente: trascrizione bloccata.');
        }
        $patient = self::lockedPatient($pdo, $patientId, $eventId);
        $closed = self::patientClosed($patient);
        if ($closed) self::assertManage('Trascrizione su paziente chiuso');
        $tipoDato = self::enumVal($in['tipo_dato'] ?? '', self::TIPI_DATO_TRASCRIZIONE, 'Tipo dato trascrizione', true);
        $clinicalAt = self::dateTimeVal($in['clinical_at'] ?? '', 'Ora clinica trascrizione', false, true);
        $contenuto = self::text($in['contenuto'] ?? '', 8000, 'Contenuto trascrizione', true);
        $hash = self::contentHash($contenuto);
        // Riconciliazione su trascrizioni correnti dello stesso modulo.
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.* FROM pma_trascrizioni_cartacee x JOIN events e ON e.id=x.event_id
                WHERE x.event_id=? AND $w AND x.modulo_uuid=? AND x.tipo_dato=? AND x.clinical_at=?
                  AND x.id = (SELECT MAX(y.id) FROM pma_trascrizioni_cartacee y
                              WHERE y.trascrizione_uuid=x.trascrizione_uuid AND y.event_id=x.event_id)" . (PmaFase0::isHub() ? " AND e.comitato_id=?" : "") . " ORDER BY x.id DESC";
        $params = array_merge([$eventId], $p, [$modulo['modulo_uuid'], $tipoDato, $clinicalAt]);
        if (PmaFase0::isHub()) { $params[] = PmaFase0::tenantId(); }
        $s = $pdo->prepare($sql); $s->execute($params);
        $sameSlot = $s->fetchAll(PDO::FETCH_ASSOC);
        $stato = 'DA_VERIFICARE';
        $duplicatoDi = null;
        $conflittoNote = self::text($in['conflitto_note'] ?? '', 2000, 'Note conflitto');
        foreach ($sameSlot as $other) {
            if (($other['stato'] ?? '') === 'DUPLICATO') continue;
            if (hash_equals((string)$other['contenuto_hash'], $hash)) {
                $stato = 'DUPLICATO';
                $duplicatoDi = $other['trascrizione_uuid'];
                break;
            }
            $stato = 'CONFLITTO';
            $conflittoNote = trim(($conflittoNote ? $conflittoNote . ' | ' : '') .
                'Contenuto diverso da trascrizione esistente stesso modulo/tipo/ora clinica (' .
                substr((string)$other['trascrizione_uuid'], 0, 8) . ').');
        }
        $now = date('Y-m-d H:i:s');
        $diarioId = null;
        if ($stato === 'DA_VERIFICARE' && !$closed) {
            $diarioId = self::insertDiaryTranscription($pdo, $patient, $modulo, $tipoDato,
                $clinicalAt, $contenuto, $requestId);
        }
        $uuid = self::uuid();
        $row = [
            'trascrizione_uuid' => $uuid, 'supersedes_uuid' => null,
            'modulo_uuid' => $modulo['modulo_uuid'], 'codice_modulo' => $modulo['codice'],
            'paziente_id' => $patientId, 'tipo_dato' => $tipoDato,
            'clinical_at' => $clinicalAt, 'inserted_at' => $now,
            'contenuto' => $contenuto, 'contenuto_hash' => $hash,
            'trascrittore_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'trascrittore_nome' => $_SESSION['nome'] ?? null,
            'trascrittore_username' => self::sessionUsername(),
            'stato' => $stato, 'duplicato_di_uuid' => $duplicatoDi,
            'conflitto_note' => $conflittoNote, 'diario_id' => $diarioId,
        ];
        $id = self::insertRow($pdo, 'pma_trascrizioni_cartacee',
            array_merge(self::baseRow($eventId, $requestId, $clinicalAt), $row));
        // Avanza il modulo a TRASCRITTO se era rientrato/in uso/emesso.
        if ($stato !== 'DUPLICATO' && in_array($modulo['stato'], ['EMESSO','IN_USO','RIENTRATO'], true)) {
            self::appendPaperFormState($pdo, $eventId, $modulo, 'TRASCRITTO', $patientId);
        }
        return ['id' => $id, 'trascrizione_uuid' => $uuid, 'stato' => $stato,
                'paziente_id' => $patientId, 'codice_modulo' => $modulo['codice'],
                'diario_id' => $diarioId, 'duplicato_di_uuid' => $duplicatoDi];
    }

    /**
     * Riga diario clinico da trascrizione: colonne reali Fase 0
     * (paziente_id, codice_triage_momento, note_evoluzione, operatore_id/
     * nome/ruolo, client_request_id, recorded_at, created_at). Ora clinica
     * in recorded_at, inserimento in created_at.
     */
    private static function insertDiaryTranscription(PDO $pdo, array $patient, array $modulo, string $tipoDato,
                                                     string $clinicalAt, string $contenuto, ?string $requestId): int {
        $userId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : 0;
        if ($userId <= 0) throw new RuntimeException('Utente sessione mancante: impossibile registrare nel diario.');
        $nota = '[Trascrizione cartacea modulo ' . $modulo['codice'] . ' - ' . $tipoDato .
                ' - ora clinica ' . $clinicalAt . ' - inserito ' . date('Y-m-d H:i:s') .
                ' - da verificare] ' . $contenuto;
        $triage = in_array($patient['codice_triage_attuale'] ?? '', ['P1','P2','P3','P0'], true)
            ? $patient['codice_triage_attuale'] : 'P3';
        $pdo->prepare("INSERT INTO pma_diario_clinico
            (paziente_id,codice_triage_momento,note_evoluzione,operatore_id,operatore_nome,operatore_ruolo,
             client_request_id,recorded_at,created_at)
            VALUES (?,?,?,?,?,?,?,?,NOW())")
            ->execute([(int)$patient['id'], $triage, $nota, $userId,
                       $_SESSION['nome'] ?? 'Operatore PMA', $_SESSION['role'] ?? 'operator',
                       $requestId ?: self::uuid(), $clinicalAt]);
        return (int)$pdo->lastInsertId();
    }

    /** Snapshot modulo interno (senza controlli ruolo: gia' fatti dal chiamante). */
    private static function appendPaperFormState(PDO $pdo, int $eventId, array $modulo, string $stato,
                                                 ?int $patientId = null): void {
        $now = date('Y-m-d H:i:s');
        $row = [
            'modulo_uuid' => $modulo['modulo_uuid'], 'supersedes_uuid' => $modulo['sync_uuid'],
            'codice' => $modulo['codice'], 'tipo' => $modulo['tipo'],
            'paziente_id' => $patientId ?: ($modulo['paziente_id'] ?? null),
            'stato' => $stato,
            'issued_to_testo' => $modulo['issued_to_testo'] ?? null,
            'issued_to_volunteer_id' => $modulo['issued_to_volunteer_id'] ?? null,
            'issued_at' => $modulo['issued_at'] ?? null,
            'returned_at' => $modulo['returned_at'] ?? ($stato === 'TRASCRITTO' ? $now : null),
            'transcribed_by_user_id' => $stato === 'TRASCRITTO'
                ? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null)
                : ($modulo['transcribed_by_user_id'] ?? null),
            'transcribed_by_nome' => $stato === 'TRASCRITTO'
                ? ($_SESSION['nome'] ?? null) : ($modulo['transcribed_by_nome'] ?? null),
            'transcribed_at' => $stato === 'TRASCRITTO' ? $now : ($modulo['transcribed_at'] ?? null),
            'verified_by_user_id' => $stato === 'VERIFICATO'
                ? (isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null)
                : ($modulo['verified_by_user_id'] ?? null),
            'verified_by_nome' => $stato === 'VERIFICATO'
                ? ($_SESSION['nome'] ?? null) : ($modulo['verified_by_nome'] ?? null),
            'verified_at' => $stato === 'VERIFICATO' ? $now : ($modulo['verified_at'] ?? null),
            'clinical_at' => $modulo['clinical_at'] ?? null,
            'source' => $modulo['source'] ?? 'CARTACEO',
            'duplicate_note' => $modulo['duplicate_note'] ?? null,
            'conflict_note' => $modulo['conflict_note'] ?? null,
            'note' => $modulo['note'] ?? null,
        ];
        self::insertRow($pdo, 'pma_moduli_cartacei', array_merge(self::baseRow($eventId, null), $row));
    }

    /**
     * Verifica trascrizione: solo manager, verificatore diverso dal
     * trascrittore (user_id/username) salvo override con motivo quando sul
     * campo non c'e' una seconda persona. Esiti VERIFICATA/CONFLITTO/
     * DUPLICATO. Se VERIFICATA e manca la riga diario (conflitto risolto o
     * paziente riaperto) e il paziente e' aperto, la crea ora.
     */
    public static function verifyTranscription(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertManage('Verifica trascrizione cartacea');
        self::assertEvent($pdo, $eventId, true);
        $uuid = self::uuidVal($in['trascrizione_uuid'] ?? '', 'Trascrizione', true);
        $old = self::latestSnapshot($pdo, 'pma_trascrizioni_cartacee', 'trascrizione_uuid', $uuid, $eventId, true);
        if (!$old) throw new RuntimeException('Trascrizione non trovata in questo evento/tenant.');
        $esito = self::enumVal($in['esito'] ?? ($in['stato'] ?? 'VERIFICATA'),
            ['VERIFICATA','CONFLITTO','DUPLICATO'], 'Esito verifica', true);
        $override = self::boolVal($in['override'] ?? 0) === 1;
        $note = self::text($in['verifica_note'] ?? ($in['note'] ?? ''), 2000, 'Note verifica');
        $myId = isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
        $samePerson = ($old['trascrittore_user_id'] !== null && $myId !== null
                && (int)$old['trascrittore_user_id'] === $myId)
            || (!empty($old['trascrittore_username']) && self::sessionUsername() !== null
                && strcasecmp((string)$old['trascrittore_username'], (string)self::sessionUsername()) === 0);
        if ($samePerson && !$override) {
            throw new RuntimeException('Verifica trascrizione: serve una persona diversa dal trascrittore, oppure override responsabile con motivo.');
        }
        if ($samePerson && $override && $note === null) {
            throw new RuntimeException('Motivo obbligatorio per verifica con stessa persona (override).');
        }
        if ($esito === 'DUPLICATO' && empty($in['duplicato_di_uuid']) && empty($old['duplicato_di_uuid'])
            && $note === null) {
            throw new RuntimeException('Per esito DUPLICATO indica duplicato_di_uuid o nota di verifica.');
        }
        $patient = self::lockedPatient($pdo, (int)$old['paziente_id'], $eventId);
        $diarioId = $old['diario_id'] !== null ? (int)$old['diario_id'] : null;
        if ($esito === 'VERIFICATA' && $diarioId === null && !self::patientClosed($patient)) {
            $modulo = ['codice' => $old['codice_modulo'] ?: 'n.d.'];
            $diarioId = self::insertDiaryTranscription($pdo, $patient, $modulo, (string)$old['tipo_dato'],
                (string)$old['clinical_at'], (string)$old['contenuto'], $requestId);
        }
        $row = [
            'trascrizione_uuid' => $uuid, 'supersedes_uuid' => $old['sync_uuid'],
            'modulo_uuid' => $old['modulo_uuid'], 'codice_modulo' => $old['codice_modulo'],
            'paziente_id' => (int)$old['paziente_id'], 'tipo_dato' => $old['tipo_dato'],
            'clinical_at' => $old['clinical_at'], 'inserted_at' => $old['inserted_at'],
            'contenuto' => $old['contenuto'], 'contenuto_hash' => $old['contenuto_hash'],
            'trascrittore_user_id' => $old['trascrittore_user_id'],
            'trascrittore_nome' => $old['trascrittore_nome'],
            'trascrittore_username' => $old['trascrittore_username'],
            'verificatore_user_id' => $myId,
            'verificatore_nome' => $_SESSION['nome'] ?? null,
            'verificatore_username' => self::sessionUsername(),
            'stato' => $esito,
            'duplicato_di_uuid' => self::uuidVal($in['duplicato_di_uuid'] ?? '', 'Duplicato di')
                ?: $old['duplicato_di_uuid'],
            'conflitto_note' => self::text($in['conflitto_note'] ?? '', 2000, 'Note conflitto')
                ?: $old['conflitto_note'],
            'verifica_note' => $note,
            'diario_id' => $diarioId,
        ];
        $id = self::insertRow($pdo, 'pma_trascrizioni_cartacee',
            array_merge(self::baseRow($eventId, $requestId, (string)$old['clinical_at']), $row));
        // Modulo VERIFICATO solo se nessuna trascrizione resta da verificare/in conflitto.
        if ($esito === 'VERIFICATA' && !empty($old['modulo_uuid'])) {
            $pending = 0;
            foreach (self::currentSnapshots($pdo, 'pma_trascrizioni_cartacee', 'trascrizione_uuid', $eventId, null, 2000) as $t) {
                if ($t['modulo_uuid'] === $old['modulo_uuid']
                    && in_array($t['stato'], ['DA_VERIFICARE','CONFLITTO'], true)) $pending++;
            }
            if ($pending === 0) {
                $modulo = self::latestSnapshot($pdo, 'pma_moduli_cartacei', 'modulo_uuid',
                    (string)$old['modulo_uuid'], $eventId, true);
                if ($modulo && $modulo['stato'] === 'TRASCRITTO') {
                    self::appendPaperFormState($pdo, $eventId, $modulo, 'VERIFICATO', (int)$old['paziente_id']);
                }
            }
        }
        return ['id' => $id, 'trascrizione_uuid' => $uuid, 'stato' => $esito,
                'paziente_id' => (int)$old['paziente_id'], 'diario_id' => $diarioId];
    }

    public static function transcriptions(PDO $pdo, int $eventId, ?int $patientId = null): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        $current = self::currentSnapshots($pdo, 'pma_trascrizioni_cartacee', 'trascrizione_uuid', $eventId, $patientId, 500);
        $pending = array_values(array_filter($current, static function ($r) {
            return in_array($r['stato'], ['DA_VERIFICARE','CONFLITTO'], true);
        }));
        return ['current' => $current, 'pending' => $pending,
                'history' => self::snapshotHistory($pdo, 'pma_trascrizioni_cartacee', $eventId, $patientId, 500)];
    }

    // -------------------------------------------------------- dashboard/bundle
    private static function countBy(array $rows, string $field, array $keys): array {
        $out = array_fill_keys($keys, 0);
        foreach ($rows as $r) {
            $k = (string)($r[$field] ?? '');
            if (isset($out[$k])) $out[$k]++;
        }
        return $out;
    }

    /**
     * Dashboard Fase 3. $viewer=true (o profilo senza lettura clinica):
     * solo aggregati + liste minimizzate (codici/stati/quantita', mai nomi,
     * note, contatti, messaggi, lotti/seriali). Altrimenti liste operative
     * complete recenti. In entrambi i casi evento/PMA riverificato.
     */
    public static function dashboard(PDO $pdo, int $eventId, bool $viewer = false): array {
        $event = self::assertEvent($pdo, $eventId, false);
        $viewer = $viewer || !self::canRead();
        if ($viewer && !self::canAggregate()) throw new RuntimeException('Lettura negata.');
        if (!$viewer) self::assertRead();

        $evac = self::evacuations($pdo, $eventId, null, $viewer);
        $log = self::logistics($pdo, $eventId, $viewer, 50);
        $moduli = self::paperForms($pdo, $eventId, null, $viewer);
        $evacCurrent = $evac['current'];
        $activeEvac = array_values(array_filter($evacCurrent, static function ($r) {
            return !in_array($r['stato'], ['CONSEGNATO','ANNULLATA','RIFIUTATA'], true);
        }));
        $aggregates = [
            'evacuazioni_per_stato' => self::countBy($evacCurrent, 'stato', self::STATI_EVACUAZIONE),
            'evacuazioni_attive' => count($activeEvac),
            'evacuazioni_per_priorita' => self::countBy($activeEvac, 'priorita', self::PRIORITA_EVACUAZIONE),
            'logistica_item' => count($log['current']),
            'logistica_critici' => count($log['critical']),
            'logistica_per_stato' => self::countBy($log['current'], 'stato', self::STATI_ITEM),
            'moduli_per_stato' => self::countBy($moduli['current'], 'stato', self::STATI_MODULO),
            'moduli_da_rientrare' => count(array_filter($moduli['current'], static function ($r) {
                return in_array($r['stato'], ['EMESSO','IN_USO'], true);
            })),
        ];
        // Aggregati comunicazioni/handover/trascrizioni senza contenuti.
        foreach ([
            ['pma_comunicazioni','comunicazione_uuid','richiamata_stato',self::STATI_RICHIAMATA,'comunicazioni_richiamata'],
            ['pma_handover','handover_uuid','conferma_stato',self::STATI_CONFERMA,'handover_conferma'],
            ['pma_trascrizioni_cartacee','trascrizione_uuid','stato',self::STATI_TRASCRIZIONE,'trascrizioni_per_stato'],
        ] as [$table, $uuidCol, $field, $keys, $aggKey]) {
            $rows = self::currentSnapshots($pdo, $table, $uuidCol, $eventId, null, 2000);
            $aggregates[$aggKey] = self::countBy($rows, $field, $keys);
            if (!$viewer && $table === 'pma_comunicazioni') {
                $comCurrent = $rows;
            }
            if (!$viewer && $table === 'pma_handover') {
                $handCurrent = $rows;
            }
            if (!$viewer && $table === 'pma_trascrizioni_cartacee') {
                $trascrCurrent = $rows;
            }
        }
        $aggregates['richiamate_da_fare'] = $aggregates['comunicazioni_richiamata']['DA_RICHIAMARE'] ?? 0;
        $aggregates['trascrizioni_da_verificare'] =
            ($aggregates['trascrizioni_per_stato']['DA_VERIFICARE'] ?? 0) +
            ($aggregates['trascrizioni_per_stato']['CONFLITTO'] ?? 0);

        $out = [
            'event_id' => $eventId,
            'viewer' => $viewer,
            'can_write' => self::canWrite(),
            'can_manage' => self::canManage(),
            'aggregates' => $aggregates,
            'evacuations' => $evacCurrent,
            'evacuations_active' => $activeEvac,
            'logistics' => $log['current'],
            'logistics_critical' => $log['critical'],
            'paper_forms' => $moduli['current'],
            'logistics_items' => $log['current'],
            'logistics_movements' => $viewer ? [] : $log['movements'],
            'communications' => [], 'handovers' => [], 'transcriptions' => [],
            'counts' => ['evacuazioni_pronte' => ($aggregates['evacuazioni_per_stato']['PRONTO_CARICO'] ?? 0) + ($aggregates['evacuazioni_per_stato']['MEZZO_ASSEGNATO'] ?? 0) + ($aggregates['evacuazioni_per_stato']['MEZZO_IN_ARRIVO'] ?? 0), 'evacuazioni_in_transito' => ($aggregates['evacuazioni_per_stato']['PARTITO'] ?? 0) + ($aggregates['evacuazioni_per_stato']['ARRIVATO'] ?? 0), 'logistica_critica' => $aggregates['logistica_critici'], 'moduli_fuori' => $aggregates['moduli_da_rientrare'], 'richiamate' => $aggregates['richiamate_da_fare'], 'trascrizioni_da_verificare' => $aggregates['trascrizioni_da_verificare']],
            'templates' => self::templates([
                'pma_nome' => $event['nome'] ?? null,
                'in_attesa_evacuazione' => count($activeEvac),
            ]),
        ];
        if (!$viewer) {
            $out['logistics_movements'] = $log['movements'];
            $out['communications'] = array_slice($comCurrent ?? [], 0, 50);
            $out['pending_callbacks'] = array_values(array_filter($comCurrent ?? [], static function ($r) {
                return ($r['richiamata_stato'] ?? '') === 'DA_RICHIAMARE';
            }));
            $out['handovers'] = array_slice($handCurrent ?? [], 0, 50);
            $out['transcriptions'] = array_slice($trascrCurrent ?? [], 0, 100);
            $out['transcriptions_pending'] = array_values(array_filter($trascrCurrent ?? [], static function ($r) {
                return in_array($r['stato'], ['DA_VERIFICARE','CONFLITTO'], true);
            }));
        }
        return $out;
    }

    /**
     * Bundle Fase 3 del paziente: evacuazioni (correnti+storico), handover,
     * comunicazioni, moduli, trascrizioni, SBAR generata e sintesi radio.
     * Solo lettura clinica; audit a carico del chiamante.
     */
    public static function patientBundle(PDO $pdo, int $patientId, int $eventId): array {
        self::assertEvent($pdo, $eventId, false);
        self::assertRead();
        $patient = PmaFase0::patient($pdo, $patientId, $eventId, false);
        if (!$patient) throw new RuntimeException('Paziente non trovato in questo evento/tenant.');
        $ev=self::evacuations($pdo,$eventId,$patientId,false); $ho=self::handovers($pdo,$eventId,$patientId);
        $co=self::communications($pdo,$eventId,$patientId,100); $pf=self::paperForms($pdo,$eventId,$patientId,false);
        $tr=self::transcriptions($pdo,$eventId,$patientId); $sbar=self::generateSbar($pdo,$eventId,$patientId,true);
        $sbar['situazione']=$sbar['s']??''; $sbar['background']=$sbar['b']??'';
        $sbar['valutazione']=$sbar['a']??''; $sbar['raccomandazione']=$sbar['r']??'';
        $radio=self::radioSummary($pdo,$eventId,$patientId);
        return ['paziente'=>$patient,'evacuations'=>$ev['current'],'evacuations_history'=>$ev['history'],
            'handovers'=>$ho['current'],'handovers_history'=>$ho['history'],
            'communications'=>$co['current'],'communications_history'=>$co['history'],
            'paper_forms'=>$pf['current'],'paper_forms_history'=>$pf['history'],
            'transcriptions'=>$tr['current'],'transcriptions_history'=>$tr['history'],
            'sbar'=>$sbar,'radio'=>$radio,'radio_summary'=>$radio['testo']??''];
    }
}
