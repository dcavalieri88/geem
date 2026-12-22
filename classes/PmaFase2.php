<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Fase 2 PMA: valutazione clinica (triage storico, ABCDE, procedure, ossigeno,
// vulnerabilita') e farmaci (catalogo, stock dichiarato del PMA, movimenti,
// doppio controllo). Solo backend: nessuna UI, nessuna pubblicazione da qui.
//
// Principi, coerenti con Fase 0/1:
//  - schema expand-only idempotente con marker 'pma_fase2_v1';
//  - tenant Hub via PmaFase0::isHub()/tenantId() (comitato_id su ogni tabella,
//    evento sempre verificato con join su events); Protezione Civile e' bloccata
//    a monte da pma.php (is_pma_active) e non viene riaperta qui;
//  - ruoli: scrittura clinica PmaFase0::canClinicalWrite(), configurazione
//    catalogo/stock dichiarato PmaFase0::isManager();
//  - registri clinici append-only: una correzione e' una nuova riga con
//    correzione_di_uuid + motivo, la riga originale non viene mai aggiornata;
//  - ogni riga ha sync_uuid (sync GEEM<->Hub) e client_request_id unico
//    (idempotenza dei POST); le quantita' di stock cambiano solo dentro
//    transazione con lock sulla riga di stock e movimento append-only;
//  - nessuno score, dosaggio o diagnosi inventati: NEWS2/qSOFA solo con dati
//    completi e componenti esposti; dose sempre testo libero del medico.
require_once __DIR__ . '/PmaFase1.php';

class PmaFase2
{
    public const TRIAGE = ['P1','P2','P3','P0'];
    public const AVPU = ['Alert','Verbal','Pain','Unresponsive'];
    // Coscienza per NEWS2: 'Confusione nuova' va dichiarata, non dedotta da AVPU.
    public const COSCIENZA_NEWS2 = ['ALERT','CONFUSIONE_NUOVA','VOCE','DOLORE','NON_RESPONSIVO'];
    public const VIE_AEREE = ['PERVIE','OSTRUZIONE_PARZIALE','OSTRUZIONE_TOTALE','PRESIDIO_IN_SEDE','NON_VALUTATE','PARZIALMENTE_OSTRUITE','OSTRUITE','PROTETTE'];
    public const RESPIRO = ['EUPNOICO','DISPNOICO','TACHIPNOICO','BRADIPNOICO','APNEICO','NON_VALUTATO'];
    public const CUTE = ['NORMALE','PALLIDA','CIANOTICA','SUDATA','MARMOREA','NON_VALUTATA'];
    public const EMORRAGIA = ['ASSENTE','CONTROLLATA','IN_ATTO','NON_VALUTATA'];
    public const PUPILLE = ['ISOCORICHE_REATTIVE','ANISOCORICHE','MIDRIATICHE','MIOTICHE','NON_REATTIVE','NON_VALUTATE'];
    public const PROCEDURE = ['ACCESSO_VENOSO','ACCESSO_INTRAOSSEO','VENTILAZIONE_MANUALE','ASPIRAZIONE_VIE_AEREE',
        'PRESIDIO_VIA_AEREA','TOURNIQUET','ACCESSO_IO','ECG_12','RCP','VIA_AEREA_SOVRAGLOTTICA','INTUBAZIONE','CATETERE','SONDINO','ECOGRAFIA','IMMOBILIZZAZIONE','MEDICAZIONE','EMOSTASI','DEFIBRILLAZIONE','CARDIOVERSIONE',
        'MONITORAGGIO_ECG','ECG_12_DERIVAZIONI','CATETERE_VESCICALE','SONDINO_NASOGASTRICO','DRENAGGIO',
        'RIDUZIONE_FRATTURA','SUTURA','ALTRO'];
    public const ESITI_PROCEDURA = ['RIUSCITA','PARZIALE','FALLITA','SOSPESA','IN_CORSO','INTERROTTA','NON_PIU_INDICATA'];
    public const DISPOSITIVI_O2 = ['ARIA_AMBIENTE','CANNULA_NASALE','MASCHERA_SEMPLICE','MASCHERA_RESERVOIR',
        'MASCHERA_VENTURI','CPAP','NIV','CPAP_NIV','PALLONE_AUTOESPANDIBILE','BVM','VENTILATORE','TRACHEOSTOMIA','ALTRO'];
    public const TIPI_OSSIGENO = ['TERAPIA_PAZIENTE','FINE_TERAPIA','BOMBOLA_DICHIARATA','CONTROLLO_BOMBOLA'];
    public const ALLERGIA_CHECK = ['VERIFICATA_NESSUNA_NOTA','VERIFICATA_CON_ALLERGIE','NON_VERIFICABILE'];
    public const VIE_SOMMINISTRAZIONE = ['EV','IM','SC','IO','OS','SL','IN','INALATORIA','TOPICA','RETTALE','ALTRA'];
    public const MOVIMENTI = ['CARICO','SCARICO_MANUALE','SOMMINISTRAZIONE','SPRECO','RESIDUO','CORREZIONE_INVENTARIO'];
    public const FONTI_STOCK = ['DOTAZIONE_PMA','MAGAZZINO_COMITATO','ALTRO_PMA','FORNITURA_EVENTO','ALTRO'];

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
    private static function indexExists(PDO $pdo, string $t, string $i): bool {
        $s = $pdo->prepare("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND INDEX_NAME=?");
        $s->execute([$t, $i]); return (int)$s->fetchColumn() > 0;
    }
    private static function addIndex(PDO $pdo, string $t, string $i, string $d): void {
        if (self::tableExists($pdo, $t) && !self::indexExists($pdo, $t, $i)) {
            try { $pdo->exec("ALTER TABLE `$t` ADD $d"); }
            catch (Throwable $e) { error_log('PMA Fase2 indice non creato '.$t.'.'.$i.': '.$e->getMessage()); }
        }
    }
    private static function markerApplied(PDO $pdo): bool {
        if (!self::tableExists($pdo, 'pma_schema_migrations')) return false;
        $s = $pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase2_v1'");
        $s->execute(); return (int)$s->fetchColumn() === 1;
    }

    public static function ensureSchema(PDO $pdo): void
    {
        PmaFase1::ensureSchema($pdo); // include Fase 0
        if (self::$schemaChecked) return;
        if (self::markerApplied($pdo)) { self::$schemaChecked = true; return; }
        $lock = $pdo->query("SELECT GET_LOCK('pma_fase2_schema', 15)")->fetchColumn();
        if ((int)$lock !== 1) throw new RuntimeException('Migrazione PMA Fase 2 in corso su altra richiesta.');
        try {
            if (self::markerApplied($pdo)) { self::$schemaChecked = true; return; }
            self::ensureSchemaLocked($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS pma_schema_migrations (
                migration_key VARCHAR(60) PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO pma_schema_migrations (migration_key) VALUES ('pma_fase2_v1')");
            self::$schemaChecked = true;
        } finally {
            $pdo->query("SELECT RELEASE_LOCK('pma_fase2_schema')");
        }
    }

    private static function ensureSchemaLocked(PDO $pdo): void
    {
        // Colonne comuni dei registri append-only. Niente updated_at: non si aggiornano.
        $reg = "sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            paziente_id INT NOT NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL,
            sanitario_volunteer_id INT NULL, sanitario_nome VARCHAR(150) NULL,
            correzione_di_uuid CHAR(36) NULL, motivo_correzione TEXT NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP";
        $regKeys = static function (string $p): string {
            return "UNIQUE KEY uq_{$p}_uuid (sync_uuid), UNIQUE KEY uq_{$p}_request (client_request_id),
                INDEX idx_{$p}_paziente (paziente_id, recorded_at),
                INDEX idx_{$p}_evento (event_id, recorded_at),
                INDEX idx_{$p}_correzione (correzione_di_uuid)";
        };

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_triage_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            triage_precedente VARCHAR(4) NULL, triage_nuovo VARCHAR(4) NOT NULL,
            stato_precedente VARCHAR(50) NULL, stato_nuovo VARCHAR(50) NULL,
            motivo TEXT NULL, criteri TEXT NULL, fonte VARCHAR(30) NOT NULL DEFAULT 'MANUALE',
            rivalutazione_at DATETIME NULL, prossima_rivalutazione_at DATETIME NULL,
            " . $regKeys('pma_tri_hist') . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_abcde (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            valutazione_at DATETIME NOT NULL, triage_momento VARCHAR(4) NULL,
            a_vie_aeree VARCHAR(30) NULL, a_note TEXT NULL,
            b_respiro VARCHAR(30) NULL, b_frequenza_respiratoria INT NULL,
            b_spo2 INT NULL, b_spo2_scala TINYINT NULL, b_su_ossigeno TINYINT(1) NULL,
            b_dispositivo_o2 VARCHAR(40) NULL, b_flusso_o2_l_min DECIMAL(6,2) NULL,
            b_etco2 DECIMAL(5,1) NULL, b_note TEXT NULL,
            c_frequenza_cardiaca INT NULL, c_pa_sistolica INT NULL, c_pa_diastolica INT NULL,
            c_refill_secondi DECIMAL(4,1) NULL, c_cute VARCHAR(30) NULL,
            c_emorragia VARCHAR(30) NULL, c_note TEXT NULL,
            d_avpu VARCHAR(20) NULL, d_coscienza_news2 VARCHAR(30) NULL,
            d_gcs_occhi TINYINT NULL, d_gcs_verbale TINYINT NULL, d_gcs_motorio TINYINT NULL,
            d_gcs_totale TINYINT NULL, d_pupille VARCHAR(40) NULL,
            d_glicemia INT NULL, d_dolore TINYINT NULL, d_note TEXT NULL,
            e_temperatura DECIMAL(4,1) NULL, e_note TEXT NULL,
            news2_totale TINYINT NULL, news2_json TEXT NULL,
            qsofa_totale TINYINT NULL, qsofa_json TEXT NULL,
            note TEXT NULL,
            " . $regKeys('pma_abcde') . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_procedure (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            tipo VARCHAR(40) NOT NULL, descrizione VARCHAR(255) NULL, indicazione TEXT NULL,
            sede VARCHAR(100) NULL, esito VARCHAR(20) NOT NULL DEFAULT 'RIUSCITA',
            inizio_at DATETIME NULL, fine_at DATETIME NULL,
            assistente_volunteer_id INT NULL, assistente_nome VARCHAR(150) NULL,
            complicanze TEXT NULL, note TEXT NULL,
            " . $regKeys('pma_proc') . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // paziente_id qui e' nullable (bombole del PMA senza paziente): tabella a parte.
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_ossigeno (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            paziente_id INT NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL,
            sanitario_volunteer_id INT NULL, sanitario_nome VARCHAR(150) NULL,
            correzione_di_uuid CHAR(36) NULL, motivo_correzione TEXT NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            tipo_registrazione VARCHAR(30) NOT NULL,
            dispositivo VARCHAR(40) NULL, flusso_l_min DECIMAL(6,2) NULL, fio2_percent INT NULL,
            spo2_pre INT NULL, spo2_post INT NULL,
            inizio_at DATETIME NULL, fine_at DATETIME NULL,
            bombola_codice VARCHAR(60) NULL,
            litri_residui_dichiarati DECIMAL(10,2) NULL,
            pressione_bar DECIMAL(8,2) NULL,
            fattore_litri_per_bar DECIMAL(8,3) NULL,
            litri_residui_stimati DECIMAL(10,2) NULL,
            autonomia_stimata_min INT NULL,
            consumo_stimato_litri DECIMAL(10,2) NULL,
            stima_formula VARCHAR(255) NULL,
            note TEXT NULL,
            UNIQUE KEY uq_pma_o2_uuid (sync_uuid), UNIQUE KEY uq_pma_o2_request (client_request_id),
            INDEX idx_pma_o2_paziente (paziente_id, recorded_at),
            INDEX idx_pma_o2_evento (event_id, recorded_at),
            INDEX idx_pma_o2_correzione (correzione_di_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_vulnerabilita (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            versione INT NOT NULL DEFAULT 1,
            minore TINYINT(1) NOT NULL DEFAULT 0,
            minore_non_accompagnato TINYINT(1) NOT NULL DEFAULT 0,
            anziano_fragile TINYINT(1) NOT NULL DEFAULT 0,
            gravidanza TINYINT(1) NOT NULL DEFAULT 0,
            mobilita_ridotta TINYINT(1) NOT NULL DEFAULT 0,
            disabilita_sensoriale TINYINT(1) NOT NULL DEFAULT 0,
            disabilita_cognitiva TINYINT(1) NOT NULL DEFAULT 0,
            barriera_linguistica TINYINT(1) NOT NULL DEFAULT 0,
            necessita_interprete TINYINT(1) NOT NULL DEFAULT 0,
            lingua VARCHAR(60) NULL,
            accompagnatore_necessario TINYINT(1) NOT NULL DEFAULT 0,
            necessita_protezione TINYINT(1) NOT NULL DEFAULT 0,
            isolamento_infettivo TINYINT(1) NOT NULL DEFAULT 0,
            dipendenza_ossigeno TINYINT(1) NOT NULL DEFAULT 0,
            ausili TEXT NULL, note_riservate TEXT NULL, fonte_informazione VARCHAR(100) NULL,
            " . $regKeys('pma_vuln') . ",
            INDEX idx_pma_vuln_versione (paziente_id, versione)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Catalogo farmaci configurabile dal responsabile. event_id NULL = catalogo
        // del comitato (riusabile tra eventi); event_id valorizzato = voce specifica
        // dell'evento/PMA. Nessun farmaco e nessuna dose sono precaricati.
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_farmaci_catalogo (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NULL,
            codice VARCHAR(60) NOT NULL, nome VARCHAR(180) NOT NULL,
            principio_attivo VARCHAR(180) NULL, forma VARCHAR(80) NULL,
            concentrazione_testo VARCHAR(120) NULL, unita VARCHAR(30) NOT NULL DEFAULT 'unita',
            vie_ammesse VARCHAR(255) NULL,
            is_critico TINYINT(1) NOT NULL DEFAULT 0,
            is_stupefacente TINYINT(1) NOT NULL DEFAULT 0,
            richiede_doppio_controllo TINYINT(1) NOT NULL DEFAULT 0,
            richiede_stock TINYINT(1) NOT NULL DEFAULT 0,
            allergeni_testo VARCHAR(255) NULL,
            note VARCHAR(500) NULL,
            attiva TINYINT(1) NOT NULL DEFAULT 1,
            version INT NOT NULL DEFAULT 1,
            created_by_user_id INT NULL, updated_by_user_id INT NULL,
            client_request_id CHAR(36) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            scope_tenant INT GENERATED ALWAYS AS (COALESCE(comitato_id,0)) STORED,
            scope_event INT GENERATED ALWAYS AS (COALESCE(event_id,0)) STORED,
            UNIQUE KEY uq_pma_cat_uuid (sync_uuid), UNIQUE KEY uq_pma_cat_request (client_request_id),
            UNIQUE KEY uq_pma_cat_codice (scope_tenant, scope_event, codice),
            INDEX idx_pma_cat_scope (comitato_id, event_id, attiva)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_farmaci_catalogo_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NULL,
            catalogo_id BIGINT UNSIGNED NOT NULL, tipo VARCHAR(30) NOT NULL,
            payload_json LONGTEXT NULL,
            autore_user_id INT NULL, autore_nome VARCHAR(150) NULL, autore_ruolo VARCHAR(50) NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_cat_hist_uuid (sync_uuid), UNIQUE KEY uq_pma_cat_hist_request (client_request_id),
            INDEX idx_pma_cat_hist (catalogo_id, recorded_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Stock dichiarato del singolo PMA/evento, separato da magazzino generale:
        // la giacenza nasce da una dichiarazione esplicita e cambia solo con movimenti.
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_farmaci_stock (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            catalogo_id BIGINT UNSIGNED NOT NULL,
            lotto VARCHAR(80) NULL, scadenza DATE NULL,
            fonte VARCHAR(40) NOT NULL DEFAULT 'DOTAZIONE_PMA', fonte_dettaglio VARCHAR(255) NULL,
            quantita_dichiarata DECIMAL(12,3) NOT NULL DEFAULT 0,
            quantita_attuale DECIMAL(12,3) NOT NULL DEFAULT 0,
            soglia_minima DECIMAL(12,3) NULL,
            dichiarato_da_user_id INT NULL, dichiarato_da_nome VARCHAR(150) NULL,
            dichiarato_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            attiva TINYINT(1) NOT NULL DEFAULT 1,
            version INT NOT NULL DEFAULT 1,
            client_request_id CHAR(36) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            lotto_norm VARCHAR(80) GENERATED ALWAYS AS (COALESCE(lotto,'')) STORED,
            scadenza_norm DATE GENERATED ALWAYS AS (COALESCE(scadenza, DATE '1970-01-01')) STORED,
            UNIQUE KEY uq_pma_stock_uuid (sync_uuid), UNIQUE KEY uq_pma_stock_request (client_request_id),
            UNIQUE KEY uq_pma_stock_lotto (event_id, catalogo_id, lotto_norm, scadenza_norm),
            INDEX idx_pma_stock_evento (event_id, attiva),
            INDEX idx_pma_stock_tenant (comitato_id, event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_farmaci_movimenti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            stock_id BIGINT UNSIGNED NOT NULL, catalogo_id BIGINT UNSIGNED NOT NULL,
            paziente_id INT NULL, prescrizione_id BIGINT UNSIGNED NULL,
            somministrazione_id BIGINT UNSIGNED NULL,
            tipo VARCHAR(30) NOT NULL,
            quantita DECIMAL(12,3) NOT NULL,
            delta DECIMAL(12,3) NOT NULL,
            saldo_prima DECIMAL(12,3) NOT NULL, saldo_dopo DECIMAL(12,3) NOT NULL,
            unita VARCHAR(30) NULL, lotto VARCHAR(80) NULL, scadenza DATE NULL,
            is_stupefacente TINYINT(1) NOT NULL DEFAULT 0,
            registro_stupefacenti_ref VARCHAR(120) NULL,
            testimone_volunteer_id INT NULL, testimone_nome VARCHAR(150) NULL,
            motivo TEXT NULL, documento_ref VARCHAR(180) NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL,
            sanitario_volunteer_id INT NULL, sanitario_nome VARCHAR(150) NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_mov_uuid (sync_uuid), UNIQUE KEY uq_pma_mov_request (client_request_id),
            INDEX idx_pma_mov_stock (stock_id, recorded_at),
            INDEX idx_pma_mov_evento (event_id, recorded_at),
            INDEX idx_pma_mov_paziente (paziente_id, recorded_at),
            INDEX idx_pma_mov_somm (somministrazione_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Espansione prescrizioni/somministrazioni esistenti (expand-only).
        foreach ([
            'catalogo_id' => 'BIGINT UNSIGNED NULL',
            'indicazione' => 'TEXT NULL',
            'dose_quantita' => 'DECIMAL(12,3) NULL',
            'dose_unita' => 'VARCHAR(30) NULL',
            'frequenza_testo' => 'VARCHAR(120) NULL',
            'allergia_check_stato' => 'VARCHAR(40) NULL',
            'allergia_check_at' => 'DATETIME NULL',
            'allergia_check_by_user_id' => 'INT NULL',
            'is_critico' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'is_stupefacente' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'richiede_doppio_controllo' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'lotto_previsto' => 'VARCHAR(80) NULL',
            'scadenza_prevista' => 'DATE NULL',
        ] as $c => $d) self::addColumn($pdo, 'pma_prescrizioni', $c, $d);
        foreach ([
            'catalogo_id' => 'BIGINT UNSIGNED NULL',
            'stock_id' => 'BIGINT UNSIGNED NULL',
            'lotto' => 'VARCHAR(80) NULL',
            'scadenza' => 'DATE NULL',
            'allergia_check_stato' => 'VARCHAR(40) NULL',
            'allergia_check_at' => 'DATETIME NULL',
            'allergia_override_motivo' => 'TEXT NULL',
            'allergia_override_medico_volunteer_id' => 'INT NULL',
            'is_critico_snapshot' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'is_stupefacente_snapshot' => 'TINYINT(1) NOT NULL DEFAULT 0',
            'doppio_controllo_volunteer_id' => 'INT NULL',
            'doppio_controllo_nome' => 'VARCHAR(150) NULL',
            'doppio_controllo_at' => 'DATETIME NULL',
            'quantita_somministrata' => 'DECIMAL(12,3) NULL',
            'quantita_spreco' => 'DECIMAL(12,3) NULL',
            'quantita_residuo' => 'DECIMAL(12,3) NULL',
            'unita_snapshot' => 'VARCHAR(30) NULL',
            'registro_stupefacenti_ref' => 'VARCHAR(120) NULL',
            'fase2_applicata_at' => 'DATETIME NULL',
        ] as $c => $d) self::addColumn($pdo, 'pma_somministrazioni', $c, $d);
        self::addIndex($pdo, 'pma_prescrizioni', 'idx_pma_presc_catalogo', 'INDEX idx_pma_presc_catalogo (catalogo_id)');
        self::addIndex($pdo, 'pma_somministrazioni', 'idx_pma_somm_stock', 'INDEX idx_pma_somm_stock (stock_id)');


        foreach (['metodo'=>'VARCHAR(30) NULL'] as $c=>$dd) self::addColumn($pdo,'pma_triage_history',$c,$dd);
        foreach (['a_manovre'=>'TEXT NULL','a_c_spine'=>'VARCHAR(30) NULL','b_fio2_percent'=>'INT NULL','b_valutazione'=>'TEXT NULL','c_valutazione'=>'TEXT NULL','c_accesso_vascolare'=>'VARCHAR(255) NULL','d_pupille_testo'=>'VARCHAR(255) NULL','d_deficit'=>'TEXT NULL','e_valutazione'=>'TEXT NULL','e_protezione_termica'=>'VARCHAR(40) NULL'] as $c=>$dd) self::addColumn($pdo,'pma_abcde',$c,$dd);
        foreach (['peep_cmh2o'=>'DECIMAL(5,1) NULL','target_spo2_testo'=>'VARCHAR(60) NULL'] as $c=>$dd) self::addColumn($pdo,'pma_ossigeno',$c,$dd);
        foreach (['disabilita'=>'TINYINT(1) NOT NULL DEFAULT 0','salute_mentale'=>'TINYINT(1) NOT NULL DEFAULT 0','senza_dimora'=>'TINYINT(1) NOT NULL DEFAULT 0','vittima_violenza'=>'TINYINT(1) NOT NULL DEFAULT 0','dipendenze'=>'TINYINT(1) NOT NULL DEFAULT 0','isolamento'=>'TINYINT(1) NOT NULL DEFAULT 0','altro'=>'TINYINT(1) NOT NULL DEFAULT 0','interprete'=>'VARCHAR(180) NULL','accompagnatore_presente'=>'TINYINT(1) NULL','segnalazione_a'=>'VARCHAR(255) NULL','peso_kg'=>'DECIMAL(6,2) NULL','eta_stimata_anni'=>'INT NULL','bisogni_essenziali'=>'TEXT NULL'] as $c=>$dd) self::addColumn($pdo,'pma_vulnerabilita',$c,$dd);
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_familiari (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            familiare_uuid CHAR(36) NULL, nome VARCHAR(180) NULL, relazione VARCHAR(100) NULL,
            telefono VARCHAR(60) NULL, presente TINYINT(1) NOT NULL DEFAULT 0,
            stato_informazione VARCHAR(30) NOT NULL DEFAULT 'DA_INFORMARE', informato_at DATETIME NULL, note TEXT NULL,
            " . $regKeys('pma_fam') . ", INDEX idx_pma_fam_uuid (familiare_uuid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_consensi (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $reg,
            tipo VARCHAR(40) NOT NULL, stato VARCHAR(40) NOT NULL, da_chi VARCHAR(180) NULL,
            medico_volunteer_id INT NULL, medico_nome VARCHAR(150) NULL,
            testimone_volunteer_id INT NULL, testimone_nome VARCHAR(150) NULL,
            capacita_valutata TINYINT(1) NOT NULL DEFAULT 0, informato_rischi TINYINT(1) NOT NULL DEFAULT 0, note TEXT NULL,
            " . $regKeys('pma_cons') . "
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        // Backfill non distruttivo: una riga storica di ingresso per pazienti gia'
        // esistenti senza storia triage. Ora = ora_ingresso, fonte dichiarata.
        $pdo->exec("INSERT INTO pma_triage_history
            (sync_uuid,comitato_id,event_id,paziente_id,triage_precedente,triage_nuovo,motivo,fonte,rivalutazione_at,recorded_at,created_at)
            SELECT UUID(),p.comitato_id,p.event_id,p.id,NULL,p.codice_triage_ingresso,
                   'Backfill Fase 2: triage di ingresso gia registrato in scheda.','BACKFILL_INGRESSO',
                   p.ora_ingresso,COALESCE(p.ora_ingresso,NOW()),COALESCE(p.ora_ingresso,NOW())
            FROM pma_pazienti p
            WHERE NOT EXISTS (SELECT 1 FROM pma_triage_history h WHERE h.paziente_id=p.id)");
        if (PmaFase0::isHub()) {
            foreach (['pma_triage_history','pma_abcde','pma_procedure','pma_ossigeno','pma_vulnerabilita',
                      'pma_farmaci_stock','pma_farmaci_movimenti'] as $t) {
                $pdo->exec("UPDATE `$t` x JOIN events e ON e.id=x.event_id
                    SET x.comitato_id=e.comitato_id
                    WHERE x.comitato_id IS NULL OR x.comitato_id<>e.comitato_id");
            }
        }
    }

    // ------------------------------------------------------------------ helper
    public static function uuid(): string { return PmaFase0::requestId(); }
    public static function canWrite(): bool { return PmaFase0::canClinicalWrite(); }
    public static function canConfigure(): bool { return PmaFase0::isManager(); }
    public static function canRead(): bool { return PmaFase0::canClinicalRead(); }

    /** Insert generico da mappa colonna=>valore (nomi colonna solo da codice interno). */
    private static function insertRow(PDO $pdo, string $table, array $row): int {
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
    private static function clinicianName(?array $v): ?string {
        return $v ? trim(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? '')) : null;
    }
    /** Sanitario assegnato all'evento; $kind: any|medico|somministratore. */
    public static function clinician(PDO $pdo, int $eventId, int $volunteerId, string $kind = 'any', bool $required = false): ?array {
        if ($volunteerId <= 0) {
            if ($required) throw new RuntimeException('Seleziona un sanitario assegnato a questo evento.');
            return null;
        }
        $v = PmaFase0::clinicianById(PmaFase0::clinicians($pdo, $eventId), $volunteerId, $kind);
        if (!$v) throw new RuntimeException('Sanitario non assegnato a questo evento/tenant o qualifica non idonea.');
        return $v;
    }
    /** Paziente bloccato in scrittura; scheda chiusa = immutabile anche in Fase 2. */
    public static function lockedOpenPatient(PDO $pdo, int $patientId, int $eventId): array {
        $p = PmaFase0::patient($pdo, $patientId, $eventId, true);
        if (!$p) throw new RuntimeException('Paziente non trovato in questo evento/tenant.');
        if (($p['stato_paziente'] ?? '') === 'CHIUSO') {
            throw new RuntimeException('Scheda chiusa immutabile: riapertura motivata da responsabile prima di registrare.');
        }
        return $p;
    }
    /** Idempotenza: riga gia' registrata con lo stesso client_request_id, se esiste. */
    public static function findByRequestId(PDO $pdo, string $table, ?string $requestId): ?array {
        if (!$requestId) return null;
        $allowed = ['pma_triage_history','pma_abcde','pma_procedure','pma_ossigeno','pma_vulnerabilita',
            'pma_farmaci_catalogo','pma_farmaci_stock','pma_farmaci_movimenti','pma_prescrizioni','pma_somministrazioni','pma_familiari','pma_consensi'];
        if (!in_array($table, $allowed, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        $s = $pdo->prepare("SELECT * FROM `$table` WHERE client_request_id=? LIMIT 1");
        $s->execute([$requestId]);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    /**
     * Verifica che la riga corretta esista, sia dello stesso paziente/evento/tenant
     * e non sia gia' stata sostituita da un'altra correzione.
     */
    private static function assertCorrectionTarget(PDO $pdo, string $table, ?string $uuid, int $patientId, int $eventId, ?string $motivo): void {
        if ($uuid === null || $uuid === '') return;
        if (!PmaFase0::validRequestId($uuid)) throw new RuntimeException('Riferimento correzione non valido.');
        if (trim((string)$motivo) === '') throw new RuntimeException('Motivo correzione obbligatorio.');
        $allowed = ['pma_abcde','pma_procedure','pma_ossigeno','pma_vulnerabilita'];
        if (!in_array($table, $allowed, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        $sql = "SELECT id FROM `$table` WHERE sync_uuid=? AND event_id=?";
        $params = [$uuid, $eventId];
        if ($patientId > 0) { $sql .= " AND paziente_id=?"; $params[] = $patientId; }
        if (PmaFase0::isHub()) { $sql .= " AND comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        $s = $pdo->prepare($sql . " FOR UPDATE"); $s->execute($params);
        if (!$s->fetch()) throw new RuntimeException('Registrazione da correggere non trovata in questo paziente/evento/tenant.');
        $s = $pdo->prepare("SELECT COUNT(*) FROM `$table` WHERE correzione_di_uuid=?");
        $s->execute([$uuid]);
        if ((int)$s->fetchColumn() > 0) throw new RuntimeException('Registrazione gia corretta: correggi la versione piu recente.');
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
    private static function intVal($v, int $min, int $max, string $label, bool $required = false): ?int {
        $err = null;
        $n = PmaFase0::intInRange($v, $min, $max, $label, $err);
        if ($err) throw new RuntimeException($err);
        if ($n === null && $required) throw new RuntimeException($label . ' obbligatorio.');
        return $n;
    }
    private static function floatVal($v, float $min, float $max, string $label, bool $required = false): ?float {
        $err = null;
        $n = PmaFase0::floatInRange($v, $min, $max, $label, $err);
        if ($err) throw new RuntimeException($err);
        if ($n === null && $required) throw new RuntimeException($label . ' obbligatorio.');
        return $n;
    }
    /** Quantita' di stock/dose: decimale positivo con max 3 decimali, mai suggerita. */
    private static function qtyVal($v, string $label, bool $required = false, bool $allowZero = false): ?float {
        $n = self::floatVal($v, $allowZero ? 0 : 0.001, 1000000, $label, $required);
        if ($n !== null && abs($n - round($n, 3)) > 0.0000001) {
            throw new RuntimeException($label . ': massimo 3 decimali.');
        }
        return $n === null ? null : round($n, 3);
    }
    private static function dateTimeVal($v, string $label, bool $future = false, bool $required = false): ?string {
        $x = PmaFase0::validateDateTime($v, $future);
        if ($x === false) throw new RuntimeException($label . ' non valida o nel futuro.');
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
    private static function boolVal($v): int {
        return ($v === true || $v === 1 || $v === '1' || $v === 'on' || $v === 'si') ? 1 : 0;
    }
    /** Eta' nota (data nascita o eta' presunta); null se ignota. */
    public static function patientAge(array $patient): ?int {
        if (!empty($patient['data_nascita'])) {
            $dob = DateTimeImmutable::createFromFormat('Y-m-d', (string)$patient['data_nascita']);
            if ($dob) return (int)$dob->diff(new DateTimeImmutable('today'))->y;
        }
        return isset($patient['eta_presunta']) && $patient['eta_presunta'] !== null && $patient['eta_presunta'] !== ''
            ? (int)$patient['eta_presunta'] : null;
    }

    // ------------------------------------------------------------------- score
    /**
     * NEWS2 adulto (RCP) trasparente: ritorna null con 'motivo' se manca anche un
     * solo parametro, se l'eta' e' ignota o <16 anni. Nessuna diagnosi, nessuna
     * raccomandazione terapeutica: solo totale, fascia e punteggio per parametro.
     * $v: frequenza_respiratoria, spo2, spo2_scala (1|2), su_ossigeno (bool),
     *     pa_sistolica, frequenza_cardiaca, coscienza_news2, temperatura.
     */
    public static function news2(array $v, ?int $age): array {
        $missing = [];
        foreach (['frequenza_respiratoria','spo2','pa_sistolica','frequenza_cardiaca','temperatura'] as $k) {
            if (!isset($v[$k]) || $v[$k] === null || $v[$k] === '') $missing[] = $k;
        }
        if (!isset($v['su_ossigeno']) || $v['su_ossigeno'] === null || $v['su_ossigeno'] === '') $missing[] = 'su_ossigeno';
        if (empty($v['coscienza_news2']) || !in_array($v['coscienza_news2'], self::COSCIENZA_NEWS2, true)) $missing[] = 'coscienza_news2';
        $scala = isset($v['spo2_scala']) && (int)$v['spo2_scala'] === 2 ? 2 : 1;
        if ($age === null) return ['calcolabile' => false, 'motivo' => 'Eta ignota: NEWS2 adulto non calcolato.', 'mancanti' => $missing];
        if ($age < 16) return ['calcolabile' => false, 'motivo' => 'Paziente sotto i 16 anni: NEWS2 adulto non applicabile.', 'mancanti' => $missing];
        if ($missing) return ['calcolabile' => false, 'motivo' => 'Parametri incompleti: NEWS2 non calcolato.', 'mancanti' => $missing];

        $rr = (int)$v['frequenza_respiratoria']; $spo2 = (int)$v['spo2'];
        $sbp = (int)$v['pa_sistolica']; $hr = (int)$v['frequenza_cardiaca'];
        $temp = (float)$v['temperatura']; $o2 = !empty($v['su_ossigeno']);
        $c = [];
        $c['frequenza_respiratoria'] = $rr <= 8 ? 3 : ($rr <= 11 ? 1 : ($rr <= 20 ? 0 : ($rr <= 24 ? 2 : 3)));
        if ($scala === 1) {
            $c['spo2'] = $spo2 <= 91 ? 3 : ($spo2 <= 93 ? 2 : ($spo2 <= 95 ? 1 : 0));
        } elseif ($o2) {
            $c['spo2'] = $spo2 <= 83 ? 3 : ($spo2 <= 85 ? 2 : ($spo2 <= 87 ? 1 : ($spo2 <= 92 ? 0 : ($spo2 <= 94 ? 1 : ($spo2 <= 96 ? 2 : 3)))));
        } else {
            $c['spo2'] = $spo2 <= 83 ? 3 : ($spo2 <= 85 ? 2 : ($spo2 <= 87 ? 1 : 0));
        }
        $c['ossigeno_supplementare'] = $o2 ? 2 : 0;
        $c['pa_sistolica'] = $sbp <= 90 ? 3 : ($sbp <= 100 ? 2 : ($sbp <= 110 ? 1 : ($sbp <= 219 ? 0 : 3)));
        $c['frequenza_cardiaca'] = $hr <= 40 ? 3 : ($hr <= 50 ? 1 : ($hr <= 90 ? 0 : ($hr <= 110 ? 1 : ($hr <= 130 ? 2 : 3))));
        $c['coscienza'] = $v['coscienza_news2'] === 'ALERT' ? 0 : 3;
        $c['temperatura'] = $temp <= 35.0 ? 3 : ($temp <= 36.0 ? 1 : ($temp <= 38.0 ? 0 : ($temp <= 39.0 ? 1 : 2)));
        $tot = array_sum($c);
        $red = in_array(3, $c, true);
        $fascia = $tot >= 7 ? 'ALTA' : ($tot >= 5 ? 'MEDIA' : ($red ? 'BASSA_CON_PARAMETRO_3' : 'BASSA'));
        return [
            'calcolabile' => true, 'totale' => $tot, 'fascia' => $fascia,
            'parametro_a_3' => $red, 'spo2_scala' => $scala, 'componenti' => $c,
            'nota' => 'NEWS2 adulto (16+ anni), scala SpO2 ' . $scala . '. Non validato in gravidanza: interpretazione clinica del sanitario.',
        ];
    }
    /**
     * qSOFA trasparente: 1 punto per FR>=22, PA sistolica<=100, GCS<15.
     * Solo con i tre dati presenti. E' uno strumento di screening, non una
     * diagnosi di sepsi, e qui non produce alcuna indicazione terapeutica.
     */
    public static function qsofa(array $v): array {
        $missing = [];
        foreach (['frequenza_respiratoria','pa_sistolica','gcs'] as $k) {
            if (!isset($v[$k]) || $v[$k] === null || $v[$k] === '') $missing[] = $k;
        }
        if ($missing) return ['calcolabile' => false, 'motivo' => 'Parametri incompleti: qSOFA non calcolato.', 'mancanti' => $missing];
        $c = [
            'frequenza_respiratoria_ge_22' => (int)$v['frequenza_respiratoria'] >= 22 ? 1 : 0,
            'pa_sistolica_le_100' => (int)$v['pa_sistolica'] <= 100 ? 1 : 0,
            'gcs_lt_15' => (int)$v['gcs'] < 15 ? 1 : 0,
        ];
        return [
            'calcolabile' => true, 'totale' => array_sum($c), 'componenti' => $c,
            'nota' => 'qSOFA: screening, non diagnosi. Interpretazione clinica del sanitario.',
        ];
    }
    /**
     * Stima ossigeno SOLO dai dati inseriti: nessun fattore bombola predefinito.
     * Litri residui: dichiarati, oppure pressione x fattore dichiarato.
     * Autonomia = litri residui / flusso. Consumo = flusso x durata dichiarata.
     */
    public static function oxygenEstimate(array $in): array {
        $litri = null; $formula = [];
        if (isset($in['litri_residui_dichiarati']) && $in['litri_residui_dichiarati'] !== null && $in['litri_residui_dichiarati'] !== '') {
            $litri = (float)$in['litri_residui_dichiarati'];
            $formula[] = 'litri residui dichiarati';
        } elseif (!empty($in['pressione_bar']) && !empty($in['fattore_litri_per_bar'])) {
            $litri = round((float)$in['pressione_bar'] * (float)$in['fattore_litri_per_bar'], 2);
            $formula[] = 'litri = pressione dichiarata x fattore litri/bar dichiarato';
        }
        $flusso = isset($in['flusso_l_min']) && $in['flusso_l_min'] !== null && $in['flusso_l_min'] !== ''
            ? (float)$in['flusso_l_min'] : null;
        $autonomia = ($litri !== null && $flusso !== null && $flusso > 0)
            ? (int)floor($litri / $flusso) : null;
        if ($autonomia !== null) $formula[] = 'autonomia min = litri residui / flusso l/min';
        $consumo = null;
        if ($flusso !== null && $flusso > 0 && !empty($in['inizio_at']) && !empty($in['fine_at'])) {
            $min = (strtotime((string)$in['fine_at']) - strtotime((string)$in['inizio_at'])) / 60;
            if ($min >= 0) { $consumo = round($flusso * $min, 2); $formula[] = 'consumo litri = flusso x durata dichiarata'; }
        }
        return [
            'litri_residui_stimati' => $litri,
            'autonomia_stimata_min' => $autonomia,
            'consumo_stimato_litri' => $consumo,
            'stima_formula' => $formula ? implode('; ', $formula) . ' (stima da dati inseriti)' : null,
        ];
    }

    // ------------------------------------------------------------------- reads
    private static function tenantFilter(string $alias): array {
        return PmaFase0::isHub() ? ["$alias.comitato_id=?", [PmaFase0::tenantId()]] : ['1=1', []];
    }
    /** Voce catalogo visibile nel contesto: del comitato o specifica dell'evento. */
    public static function catalogItem(PDO $pdo, int $id, int $eventId, bool $forUpdate = false): ?array {
        [$w, $p] = self::tenantFilter('c');
        $sql = "SELECT c.* FROM pma_farmaci_catalogo c WHERE c.id=? AND $w AND (c.event_id IS NULL OR c.event_id=?)";
        $params = array_merge([$id], $p, [$eventId]);
        if ($forUpdate) $sql .= " FOR UPDATE";
        $s = $pdo->prepare($sql); $s->execute($params);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    /** Catalogo utilizzabile nell'evento, con giacenza PMA aggregata per voce. */
    public static function catalog(PDO $pdo, int $eventId, bool $onlyActive = true): array {
        if (!self::canRead()) throw new RuntimeException('Lettura clinica negata.');
        [$w, $p] = self::tenantFilter('c');
        $sql = "SELECT c.*,
                (SELECT COALESCE(SUM(s.quantita_attuale),0) FROM pma_farmaci_stock s
                  WHERE s.catalogo_id=c.id AND s.event_id=? AND s.attiva=1) AS stock_evento,
                (SELECT COUNT(*) FROM pma_farmaci_stock s
                  WHERE s.catalogo_id=c.id AND s.event_id=? AND s.attiva=1) AS stock_righe
            FROM pma_farmaci_catalogo c
            WHERE $w AND (c.event_id IS NULL OR c.event_id=?)";
        if ($onlyActive) $sql .= " AND c.attiva=1";
        $sql .= " ORDER BY c.nome, c.codice";
        $s = $pdo->prepare($sql);
        $s->execute(array_merge([$eventId, $eventId], $p, [$eventId]));
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function stockRow(PDO $pdo, int $id, int $eventId, bool $forUpdate = false): ?array {
        [$w, $p] = self::tenantFilter('s');
        $sql = "SELECT s.*, c.codice AS catalogo_codice, c.nome AS catalogo_nome,
                c.unita AS catalogo_unita, c.is_critico, c.is_stupefacente,
                c.richiede_doppio_controllo, c.attiva AS catalogo_attiva
            FROM pma_farmaci_stock s JOIN pma_farmaci_catalogo c ON c.id=s.catalogo_id
            JOIN events e ON e.id=s.event_id
            WHERE s.id=? AND s.event_id=? AND $w";
        $params = array_merge([$id, $eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        if ($forUpdate) $sql .= " FOR UPDATE";
        $s = $pdo->prepare($sql); $s->execute($params);
        $r = $s->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    }
    /** Stock dichiarato del PMA per evento, con flag scadenza/soglia calcolati. */
    public static function stock(PDO $pdo, int $eventId, bool $onlyActive = true): array {
        if (!self::canRead()) throw new RuntimeException('Lettura clinica negata.');
        [$w, $p] = self::tenantFilter('s');
        $sql = "SELECT s.*, c.codice AS catalogo_codice, c.nome AS catalogo_nome,
                c.principio_attivo, c.forma, c.concentrazione_testo, c.unita AS catalogo_unita,
                c.is_critico, c.is_stupefacente, c.richiede_doppio_controllo
            FROM pma_farmaci_stock s JOIN pma_farmaci_catalogo c ON c.id=s.catalogo_id
            JOIN events e ON e.id=s.event_id
            WHERE s.event_id=? AND $w";
        $params = array_merge([$eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        if ($onlyActive) $sql .= " AND s.attiva=1";
        $sql .= " ORDER BY c.nome, s.scadenza IS NULL, s.scadenza, s.lotto";
        $s = $pdo->prepare($sql); $s->execute($params);
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        $today = new DateTimeImmutable('today');
        foreach ($rows as &$r) {
            $r['scaduto'] = false; $r['in_scadenza_30gg'] = false;
            if (!empty($r['scadenza'])) {
                $exp = DateTimeImmutable::createFromFormat('Y-m-d', (string)$r['scadenza']);
                if ($exp) {
                    $r['scaduto'] = $exp < $today;
                    $r['in_scadenza_30gg'] = !$r['scaduto'] && $exp <= $today->modify('+30 days');
                }
            }
            $r['sotto_soglia'] = $r['soglia_minima'] !== null
                && (float)$r['quantita_attuale'] <= (float)$r['soglia_minima'];
        }
        unset($r);
        return $rows;
    }
    public static function movements(PDO $pdo, int $eventId, ?int $stockId = null, int $limit = 200): array {
        if (!self::canRead()) throw new RuntimeException('Lettura clinica negata.');
        [$w, $p] = self::tenantFilter('m');
        $sql = "SELECT m.*, c.nome AS catalogo_nome, c.codice AS catalogo_codice
            FROM pma_farmaci_movimenti m JOIN pma_farmaci_catalogo c ON c.id=m.catalogo_id
            JOIN events e ON e.id=m.event_id WHERE m.event_id=? AND $w";
        $params = array_merge([$eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        if ($stockId) { $sql .= " AND m.stock_id=?"; $params[] = $stockId; }
        $sql .= " ORDER BY m.recorded_at DESC, m.id DESC LIMIT " . max(1, min(1000, $limit));
        $s = $pdo->prepare($sql); $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /** Registri append-only del paziente; 'sostituita' se una correzione la rimpiazza. */
    private static function patientRegister(PDO $pdo, string $table, int $patientId, int $eventId, int $limit = 100): array {
        $allowed = ['pma_triage_history','pma_abcde','pma_procedure','pma_ossigeno','pma_vulnerabilita','pma_familiari','pma_consensi'];
        if (!in_array($table, $allowed, true)) throw new InvalidArgumentException('Tabella non ammessa.');
        [$w, $p] = self::tenantFilter('x');
        $sql = "SELECT x.*,
                EXISTS (SELECT 1 FROM `$table` y WHERE y.correzione_di_uuid=x.sync_uuid AND x.sync_uuid IS NOT NULL) AS sostituita
            FROM `$table` x JOIN events e ON e.id=x.event_id
            WHERE x.paziente_id=? AND x.event_id=? AND $w";
        $params = array_merge([$patientId, $eventId], $p);
        if (PmaFase0::isHub()) { $sql .= " AND e.comitato_id=?"; $params[] = PmaFase0::tenantId(); }
        $sql .= " ORDER BY x.recorded_at DESC, x.id DESC LIMIT " . max(1, min(500, $limit));
        $s = $pdo->prepare($sql); $s->execute($params);
        return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    /**
     * Bundle clinico Fase 2 del paziente per la UI: scheda, storia triage, ABCDE
     * (con score salvati), procedure, ossigeno, vulnerabilita' corrente+storia,
     * prescrizioni con somministrazioni, movimenti farmaci del paziente.
     * Lettura riservata a chi ha lettura clinica; audit a carico del chiamante
     * (PmaFase0::auditRead), come per il dettaglio esistente.
     */
    public static function patientBundle(PDO $pdo, int $patientId, int $eventId): array {
        if (!self::canRead()) throw new RuntimeException('Lettura clinica negata.');
        $patient = PmaFase0::patient($pdo, $patientId, $eventId, false);
        if (!$patient) throw new RuntimeException('Paziente non trovato in questo evento/tenant.');
        $vuln = self::patientRegister($pdo, 'pma_vulnerabilita', $patientId, $eventId, 50);
        $vulnCurrent = null;
        foreach ($vuln as $row) { if (empty($row['sostituita'])) { $vulnCurrent = $row; break; } }
        $s = $pdo->prepare("SELECT * FROM pma_prescrizioni WHERE paziente_id=? ORDER BY id DESC");
        $s->execute([$patientId]); $prescrizioni = $s->fetchAll(PDO::FETCH_ASSOC);
        $s = $pdo->prepare("SELECT * FROM pma_somministrazioni WHERE paziente_id=? ORDER BY recorded_at DESC, id DESC");
        $s->execute([$patientId]); $somministrazioni = $s->fetchAll(PDO::FETCH_ASSOC);
        [$w, $p] = self::tenantFilter('m');
        $sql = "SELECT m.*, c.nome AS catalogo_nome FROM pma_farmaci_movimenti m
            JOIN pma_farmaci_catalogo c ON c.id=m.catalogo_id
            WHERE m.paziente_id=? AND m.event_id=? AND $w
            ORDER BY m.recorded_at DESC, m.id DESC LIMIT 100";
        $s = $pdo->prepare($sql); $s->execute(array_merge([$patientId, $eventId], $p));
        $abcde = self::patientRegister($pdo, 'pma_abcde', $patientId, $eventId, 50);
        foreach ($abcde as &$row) {
            $row['news2'] = !empty($row['news2_json']) ? json_decode((string)$row['news2_json'], true) : null;
            $row['qsofa'] = !empty($row['qsofa_json']) ? json_decode((string)$row['qsofa_json'], true) : null;
        }
        unset($row);
        $movimenti = $s->fetchAll(PDO::FETCH_ASSOC);
        foreach ($abcde as &$row) { $row['vie_aeree']=$row['a_vie_aeree']??null; $row['manovre_a']=$row['a_manovre']??null; $row['c_spine']=$row['a_c_spine']??null; $row['frequenza_respiratoria']=$row['b_frequenza_respiratoria']??null; $row['spo2']=$row['b_spo2']??null; $row['spo2_contesto']=!empty($row['b_su_ossigeno'])?'O2':'ARIA'; $row['fio2']=$row['b_fio2_percent']??null; $row['etco2']=$row['b_etco2']??null; $row['valutazione_b']=$row['b_valutazione']??$row['b_note']??null; $row['frequenza_cardiaca']=$row['c_frequenza_cardiaca']??null; $row['pa_sistolica']=$row['c_pa_sistolica']??null; $row['pa_diastolica']=$row['c_pa_diastolica']??null; $row['refill_sec']=$row['c_refill_secondi']??null; $row['valutazione_c']=$row['c_valutazione']??$row['c_note']??null; $row['emorragia']=$row['c_emorragia']??null; $row['accesso_vascolare']=$row['c_accesso_vascolare']??null; $row['avpu']=$row['d_avpu']??null; $row['gcs_e']=$row['d_gcs_occhi']??null; $row['gcs_v']=$row['d_gcs_verbale']??null; $row['gcs_m']=$row['d_gcs_motorio']??null; $row['gcs']=$row['d_gcs_totale']??null; $row['pupille']=$row['d_pupille_testo']??$row['d_pupille']??null; $row['glicemia']=$row['d_glicemia']??null; $row['dolore']=$row['d_dolore']??null; $row['deficit']=$row['d_deficit']??null; $row['temperatura']=$row['e_temperatura']??null; $row['valutazione_e']=$row['e_valutazione']??$row['e_note']??null; $row['protezione_termica']=$row['e_protezione_termica']??null; $row['operatore_nome']=$row['sanitario_nome']??$row['operatore_nome']??null; $row['recorded_at']=$row['valutazione_at']??$row['recorded_at']??null; } unset($row);
        $allergie = trim((string)($patient['allergie'] ?? ''));
        return [
            'paziente' => $patient,
            'eta' => self::patientAge($patient),
            'allergie_registrate' => $allergie !== '' ? $allergie : null,
            'allergie_da_verificare' => $allergie === '',
            'triage_history' => self::patientRegister($pdo, 'pma_triage_history', $patientId, $eventId, 100),
            'abcde' => $abcde,
            'procedure' => self::patientRegister($pdo, 'pma_procedure', $patientId, $eventId, 100),
            'ossigeno' => self::patientRegister($pdo, 'pma_ossigeno', $patientId, $eventId, 100),
            'vulnerabilita_corrente' => $vulnCurrent,
            'vulnerabilita_storia' => $vuln,
            'prescrizioni' => $prescrizioni,
            'somministrazioni' => $somministrazioni,
             'movimenti_farmaci' => $movimenti,
            'triage' => array_map(static function($r){ $r['codice_triage']=$r['triage_nuovo']??null; $r['recorded_at']=$r['rivalutazione_at']??$r['recorded_at']??null; $r['operatore_nome']=$r['sanitario_nome']??$r['operatore_nome']??null; return $r; }, self::patientRegister($pdo,'pma_triage_history',$patientId,$eventId,100)),
            'procedures' => array_map(static function($r){ $r['dettagli']=$r['descrizione']??$r['note']??null; $r['operatore_nome']=$r['sanitario_nome']??$r['operatore_nome']??null; $r['recorded_at']=$r['inizio_at']??$r['recorded_at']??null; return $r; }, self::patientRegister($pdo,'pma_procedure',$patientId,$eventId,100)),
            'oxygen' => array_map(static function($r){ $r['started_at']=$r['inizio_at']??$r['recorded_at']??null; $r['stopped_at']=$r['fine_at']??null; $r['fio2']=$r['fio2_percent']??null; $r['peep']=$r['peep_cmh2o']??null; $r['target_spo2']=$r['target_spo2_testo']??null; $r['operatore_nome']=$r['sanitario_nome']??$r['operatore_nome']??null; return $r; }, self::patientRegister($pdo,'pma_ossigeno',$patientId,$eventId,100)),
            'drugs' => self::canonicalDrugs($prescrizioni,$somministrazioni),
            'catalog' => array_map(static function($r){ $r['concentrazione']=$r['concentrazione_testo']??null; $r['stupefacente']=$r['is_stupefacente']??0; $r['critico']=$r['is_critico']??0; return $r; }, self::catalog($pdo,$eventId)),
            'stock' => array_map(static function($r){ $r['catalog_id']=$r['catalogo_id']??null; $r['nome']=$r['catalogo_nome']??$r['nome']??null; $r['quantita']=$r['quantita_attuale']??null; $r['quantita_minima']=$r['soglia_minima']??null; $r['stupefacente']=$r['is_stupefacente']??0; return $r; }, self::stock($pdo,$eventId)),
            'vulnerable' => $vulnCurrent ? array_merge($vulnCurrent,['note'=>$vulnCurrent['note_riservate']??null]) : [],
            'family' => self::canonicalFamily($pdo,$patientId,$eventId),
            'consent' => self::patientRegister($pdo,'pma_consensi',$patientId,$eventId,100),
            'latest' => ['abcde'=>$abcde[0]??null,'news2'=>$abcde[0]['news2']??null,'qsofa'=>$abcde[0]['qsofa']??null],
            'next_reassessment_at' => $patient['pma_next_reassessment_at']??null,
            'risks' => self::riskStrip($patient,$vulnCurrent,$abcde[0]??null),
        ];
    }


    private static function canonicalDrugs(array $presc,array $somm): array { $by=[]; foreach($somm as $x){ if(!isset($by[(int)$x['prescrizione_id']])) $by[(int)$x['prescrizione_id']]=$x; } $out=[]; foreach($presc as $r){ $x=$by[(int)$r['id']]??null; $r['prescribed_at']=$r['data_ora_prescrizione']??$r['created_at']??null; $r['farmaco']=$r['farmaco_nome']??$r['nome_farmaco']??$r['farmaco']??'-'; $r['dose_prescritta']=$r['dose_prescritta']??$r['dose']??null; $r['via']=$r['via_somministrazione']??$r['via']??null; $r['medico_nome']=$r['medico_nome']??$r['prescritta_da_nome']??null; $r['stato']=strtolower((string)($r['stato']??''))==='somministrato'?'SOMMINISTRATO':(strtolower((string)($r['stato']??''))==='annullato'?'ANNULLATA':'DA_SOMMINISTRARE'); $r['stupefacente']=$r['is_stupefacente']??0; $r['critico']=$r['is_critico']??0; if($x){ $r['administered_at']=$x['data_ora_somministrazione']??$x['recorded_at']??null; $r['dose_somministrata']=$x['dose_snapshot']??null; $r['somministratore_nome']=$x['somministrata_da_nome']??null; $r['lotto']=$x['lotto']??null; $r['doppio_controllo_nome']=$x['doppio_controllo_nome']??null; $r['quantita_scarto']=$x['quantita_spreco']??null; } $out[]=$r; } return $out; }
    private static function canonicalFamily(PDO $pdo,int $patientId,int $eventId): array { $rows=self::patientRegister($pdo,'pma_familiari',$patientId,$eventId,100); $seen=[];$out=[]; foreach($rows as $r){ $k=$r['familiare_uuid']?:('id'.$r['id']); if(isset($seen[$k])) continue; $seen[$k]=1; $out[]=$r; } return $out; }
    private static function riskStrip(array $p,?array $v,?array $a): array { $r=[]; if(trim((string)($p['allergie']??''))!=='')$r[]='Allergie: '.$p['allergie']; if(!empty($p['identita_ignota']))$r[]='Identita ignota'; if($v){ foreach(['minore'=>'Minore','gravidanza'=>'Gravidanza','vittima_violenza'=>'Protezione/violenza','salute_mentale'=>'Salute mentale','barriera_linguistica'=>'Barriera linguistica'] as $k=>$lab) if(!empty($v[$k]))$r[]=$lab; } if($a&&!empty($a['a_vie_aeree'])&&$a['a_vie_aeree']!=='PERVIE')$r[]='Via aerea: '.$a['a_vie_aeree']; if($a&&($a['c_emorragia']??'')==='IN_ATTO')$r[]='Emorragia in atto'; return $r; }
    public static function recalcStock(PDO $pdo,?int $tenantId=null): void { $w=$tenantId?'WHERE comitato_id='.(int)$tenantId:''; $pdo->exec("UPDATE pma_farmaci_stock s SET quantita_attuale=COALESCE((SELECT SUM(m.delta) FROM pma_farmaci_movimenti m WHERE m.stock_id=s.id),0) $w"); }
    public static function saveFamily(PDO $pdo,int $eventId,array $in,?string $requestId): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $san=self::clinician($pdo,$eventId,(int)($in['sanitario_volunteer_id']??0)); $uuid=self::text($in['familiare_uuid']??'',36,'Familiare')?:self::uuid(); $id=self::insertRow($pdo,'pma_familiari',array_merge(self::registerRow($eventId,$pid,$san,$requestId),['familiare_uuid'=>$uuid,'nome'=>self::text($in['nome']??'',180,'Nome familiare',true),'relazione'=>self::text($in['relazione']??'',100,'Relazione',true),'telefono'=>self::text($in['telefono']??'',60,'Telefono'),'presente'=>self::boolVal($in['presente']??0),'stato_informazione'=>self::enumVal($in['stato_informazione']??'DA_INFORMARE',['DA_INFORMARE','INFORMATO','NON_RAGGIUNGIBILE','IN_ARRIVO'],'Stato informazione',true),'informato_at'=>(($in['stato_informazione']??'')==='INFORMATO'?date('Y-m-d H:i:s'):null),'note'=>self::text($in['note']??'',2000,'Note')])); return ['id'=>$id,'familiare_uuid'=>$uuid]; }
    public static function updateFamily(PDO $pdo,int $eventId,array $in,?string $requestId): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $fid=(int)($in['family_id']??0); $s=$pdo->prepare("SELECT * FROM pma_familiari WHERE id=? AND paziente_id=? AND event_id=? ORDER BY id DESC LIMIT 1"); $s->execute([$fid,$pid,$eventId]); $old=$s->fetch(PDO::FETCH_ASSOC); if(!$old) throw new RuntimeException('Familiare non trovato.'); $in=array_merge($old,$in); $in['familiare_uuid']=$old['familiare_uuid']?:self::uuid(); return self::saveFamily($pdo,$eventId,$in,$requestId); }
    public static function saveConsent(PDO $pdo,int $eventId,array $in,?string $requestId): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $stato=self::enumVal($in['stato']??'',['OTTENUTO','RIFIUTATO','IMPOSSIBILE','PRESUNTO_EMERGENZA'],'Stato consenso',true); $med=self::clinician($pdo,$eventId,(int)($in['medico_volunteer_id']??0),'medico',$stato==='RIFIUTATO'); $wit=self::clinician($pdo,$eventId,(int)($in['testimone_volunteer_id']??0),'any',true); if($stato==='RIFIUTATO'&&empty($in['capacita_valutata'])) throw new RuntimeException('Per il rifiuto serve capacita decisionale valutata.'); $id=self::insertRow($pdo,'pma_consensi',array_merge(self::registerRow($eventId,$pid,$wit,$requestId),['tipo'=>self::enumVal($in['tipo']??'',['TRATTAMENTO','TRASPORTO','RIFIUTO','MINORE_TUTORE','DATI_FOTO','ALTRO'],'Tipo consenso',true),'stato'=>$stato,'da_chi'=>self::text($in['da_chi']??'',180,'Da chi'),'medico_volunteer_id'=>$med?(int)$med['id']:null,'medico_nome'=>self::clinicianName($med),'testimone_volunteer_id'=>(int)$wit['id'],'testimone_nome'=>self::clinicianName($wit),'capacita_valutata'=>self::boolVal($in['capacita_valutata']??0),'informato_rischi'=>self::boolVal($in['informato_rischi']??0),'note'=>self::text($in['note']??'',4000,'Note consenso'),'recorded_at'=>self::dateTimeVal($in['recorded_at']??'','Ora consenso')?:date('Y-m-d H:i:s')])); return ['id'=>$id]; }
    public static function nextReassessment(PDO $pdo,int $eventId,array $in): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $min=(int)($in['next_reassessment_min']??0); if(!in_array($min,[5,15,30,60,120],true)) throw new RuntimeException('Intervallo rivalutazione non valido.'); $next=date('Y-m-d H:i:s',time()+$min*60); $pdo->prepare("UPDATE pma_pazienti SET pma_next_reassessment_at=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=?")->execute([$next,$pid,$eventId]); return ['id'=>$pid,'next'=>$next]; }
    public static function closeProcedure(PDO $pdo,int $eventId,array $in,?string $requestId): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $s=$pdo->prepare("SELECT * FROM pma_procedure WHERE id=? AND paziente_id=? AND event_id=?"); $s->execute([(int)($in['procedure_id']??0),$pid,$eventId]); $old=$s->fetch(PDO::FETCH_ASSOC); if(!$old) throw new RuntimeException('Procedura non trovata.'); $in2=['paziente_id'=>$pid,'sanitario_volunteer_id'=>$old['sanitario_volunteer_id'],'tipo'=>$old['tipo'],'descrizione'=>$old['descrizione'],'sede'=>$old['sede'],'esito'=>$in['esito']??'RIUSCITA','inizio_at'=>$old['inizio_at'],'fine_at'=>date('Y-m-d H:i:s'),'note'=>$in['note']??'','correzione_di_uuid'=>$old['sync_uuid'],'motivo_correzione'=>'Chiusura procedura']; return self::saveProcedure($pdo,$eventId,$in2,$requestId); }
    public static function stopOxygen(PDO $pdo,int $eventId,array $in,?string $requestId): array { self::assertWrite(); $pid=(int)($in['paziente_id']??0); self::lockedOpenPatient($pdo,$pid,$eventId); $s=$pdo->prepare("SELECT * FROM pma_ossigeno WHERE id=? AND paziente_id=? AND event_id=?"); $s->execute([(int)($in['oxygen_id']??0),$pid,$eventId]); $old=$s->fetch(PDO::FETCH_ASSOC); if(!$old) throw new RuntimeException('Terapia ossigeno non trovata.'); return self::saveOxygen($pdo,$eventId,['paziente_id'=>$pid,'tipo_registrazione'=>'FINE_TERAPIA','sanitario_volunteer_id'=>$old['sanitario_volunteer_id'],'dispositivo'=>$old['dispositivo'],'flusso_l_min'=>$old['flusso_l_min'],'fio2_percent'=>$old['fio2_percent'],'inizio_at'=>$old['inizio_at'],'fine_at'=>date('Y-m-d H:i:s'),'note'=>self::text($in['motivo']??'',2000,'Motivo stop',true)],$requestId); }

    // ------------------------------------------------- scritture cliniche
    // Tutti i metodi di scrittura presuppongono una transazione gia' aperta dal
    // chiamante (pma_fase2_actions.php o pma.php): lock, insert append-only e
    // aggiornamento della scheda corrente avvengono nella stessa transazione.
    private static function registerRow(int $eventId, ?int $patientId, ?array $sanitario, ?string $requestId): array {
        return array_merge([
            'sync_uuid' => self::uuid(),
            'comitato_id' => PmaFase0::tenantId(),
            'event_id' => $eventId,
            'paziente_id' => $patientId,
            'sanitario_volunteer_id' => $sanitario ? (int)$sanitario['id'] : null,
            'sanitario_nome' => self::clinicianName($sanitario),
            'client_request_id' => $requestId,
        ], self::operatorFields());
    }
    private static function assertWrite(): void {
        if (!self::canWrite()) throw new RuntimeException('Scrittura clinica PMA negata per il tuo profilo.');
    }

    /** Cambio triage append-only + aggiornamento scheda/coda come in Fase 0/1. */
    public static function saveTriage(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        $patientId = (int)($in['paziente_id'] ?? 0);
        $patient = self::lockedOpenPatient($pdo, $patientId, $eventId);
        $nuovo = self::enumVal($in['triage_nuovo'] ?? '', self::TRIAGE, 'Codice triage', true);
        $motivo = self::text($in['motivo'] ?? '', 2000, 'Motivo cambio triage', true);
        $stato = self::enumVal($in['stato_paziente'] ?? '', ['IN_ATTESA','IN_VISITA','ACCERTAMENTI','OSSERVAZIONE','PRONTO_USCITA'], 'Stato paziente');
        if ($nuovo === 'P1') $stato = 'IN_VISITA';
        $stato = $stato ?: (string)$patient['stato_paziente'];
        if ($stato === 'CHIUSO') $stato = 'OSSERVAZIONE';
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0));
        $when = self::dateTimeVal($in['rivalutazione_at'] ?? '', 'Ora rivalutazione') ?: date('Y-m-d H:i:s');
        $next = self::dateTimeVal($in['prossima_rivalutazione_at'] ?? '', 'Prossima rivalutazione', true);
        if ($next === null) {
            $min = ['P1' => 15, 'P2' => 30, 'P3' => 60, 'P0' => 1440][$nuovo];
            $next = date('Y-m-d H:i:s', strtotime($when) + $min * 60);
        }
        $id = self::insertRow($pdo, 'pma_triage_history', array_merge(
            self::registerRow($eventId, $patientId, $sanitario, $requestId), [
                'triage_precedente' => $patient['codice_triage_attuale'] ?? null,
                'triage_nuovo' => $nuovo,
                'stato_precedente' => $patient['stato_paziente'] ?? null,
                'stato_nuovo' => $stato,
                'motivo' => $motivo,
                'criteri' => self::text($in['criteri'] ?? '', 2000, 'Criteri triage'), 'metodo' => self::text($in['metodo'] ?? '', 30, 'Metodo triage'),
                'fonte' => self::enumVal($in['fonte'] ?? 'MANUALE', ['MANUALE','ABCDE','DIARIO','GATE'], 'Fonte triage', true),
                'rivalutazione_at' => $when,
                'prossima_rivalutazione_at' => $next,
            ]));
        $pdo->prepare("UPDATE pma_pazienti SET codice_triage_attuale=?, stato_paziente=?,
                pma_next_reassessment_at=?, pma_queue_status=?, pma_queue_since=NOW(),
                pma_ready_evacuation_at=CASE WHEN ?='PRONTO_USCITA' THEN NOW() ELSE NULL END,
                version=version+1, updated_at=NOW()
            WHERE id=? AND event_id=?")
            ->execute([$nuovo, $stato, $next,
                $stato === 'PRONTO_USCITA' ? 'PRONTO_EVACUAZIONE' : ($stato === 'IN_ATTESA' ? 'ATTESA_VALUTAZIONE' : 'IN_TRATTAMENTO'),
                $stato, $patientId, $eventId]);
        return ['id' => $id, 'triage_precedente' => $patient['codice_triage_attuale'] ?? null, 'triage_nuovo' => $nuovo];
    }

    /** Valutazione ABCDE append-only con NEWS2/qSOFA calcolati solo se completi. */
    public static function saveAbcde(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        $patientId = (int)($in['paziente_id'] ?? 0);
        $patient = self::lockedOpenPatient($pdo, $patientId, $eventId);
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0));
        $when = self::dateTimeVal($in['valutazione_at'] ?? '', 'Ora valutazione') ?: date('Y-m-d H:i:s');
        $correzioneDi = self::text($in['correzione_di_uuid'] ?? '', 36, 'Riferimento correzione');
        $motivoCorrezione = self::text($in['motivo_correzione'] ?? '', 2000, 'Motivo correzione');
        self::assertCorrectionTarget($pdo, 'pma_abcde', $correzioneDi, $patientId, $eventId, $motivoCorrezione);

        $fr = self::intVal($in['b_frequenza_respiratoria'] ?? '', 0, 80, 'Frequenza respiratoria');
        $spo2 = self::intVal($in['b_spo2'] ?? '', 0, 100, 'SpO2');
        $scala = self::intVal($in['b_spo2_scala'] ?? '', 1, 2, 'Scala SpO2 NEWS2') ?: 1;
        $suO2 = isset($in['b_su_ossigeno']) && $in['b_su_ossigeno'] !== '' ? self::boolVal($in['b_su_ossigeno']) : null;
        $dispositivo = self::enumVal($in['b_dispositivo_o2'] ?? '', self::DISPOSITIVI_O2, 'Dispositivo ossigeno');
        if ($dispositivo === 'ARIA_AMBIENTE') $suO2 = 0;
        elseif ($dispositivo !== null && $suO2 === null) $suO2 = 1;
        $fc = self::intVal($in['c_frequenza_cardiaca'] ?? '', 0, 300, 'Frequenza cardiaca');
        $pas = self::intVal($in['c_pa_sistolica'] ?? '', 20, 300, 'PA sistolica');
        $pad = self::intVal($in['c_pa_diastolica'] ?? '', 10, 200, 'PA diastolica');
        if ($pas !== null && $pad !== null && $pad > $pas) throw new RuntimeException('PA diastolica superiore alla sistolica.');
        $gcsE = self::intVal($in['d_gcs_occhi'] ?? '', 1, 4, 'GCS occhi');
        $gcsV = self::intVal($in['d_gcs_verbale'] ?? '', 1, 5, 'GCS verbale');
        $gcsM = self::intVal($in['d_gcs_motorio'] ?? '', 1, 6, 'GCS motorio');
        $gcsParts = array_filter([$gcsE, $gcsV, $gcsM], static function ($x) { return $x !== null; });
        if (count($gcsParts) > 0 && count($gcsParts) < 3) {
            throw new RuntimeException('GCS incompleto: inserisci occhi, verbale e motorio, oppure nessuno.');
        }
        $gcs = count($gcsParts) === 3 ? $gcsE + $gcsV + $gcsM : null;
        $temp = self::floatVal($in['e_temperatura'] ?? '', 25, 45, 'Temperatura');
        $coscienza = self::enumVal($in['d_coscienza_news2'] ?? '', self::COSCIENZA_NEWS2, 'Coscienza NEWS2');
        $news2 = self::news2([
            'frequenza_respiratoria' => $fr, 'spo2' => $spo2, 'spo2_scala' => $scala,
            'su_ossigeno' => $suO2, 'pa_sistolica' => $pas, 'frequenza_cardiaca' => $fc,
            'coscienza_news2' => $coscienza, 'temperatura' => $temp,
        ], self::patientAge($patient));
        $qsofa = self::qsofa(['frequenza_respiratoria' => $fr, 'pa_sistolica' => $pas, 'gcs' => $gcs]);

        $id = self::insertRow($pdo, 'pma_abcde', array_merge(
            self::registerRow($eventId, $patientId, $sanitario, $requestId), [
                'correzione_di_uuid' => $correzioneDi,
                'motivo_correzione' => $motivoCorrezione,
                'valutazione_at' => $when,
                'triage_momento' => self::enumVal($in['triage_momento'] ?? '', self::TRIAGE, 'Triage al momento')
                    ?: ($patient['codice_triage_attuale'] ?? null),
                'a_vie_aeree' => self::enumVal($in['a_vie_aeree'] ?? '', self::VIE_AEREE, 'Vie aeree'),
                'a_note' => self::text($in['a_note'] ?? '', 2000, 'Note A'),
                'b_respiro' => self::enumVal($in['b_respiro'] ?? '', self::RESPIRO, 'Respiro'),
                'b_frequenza_respiratoria' => $fr, 'b_spo2' => $spo2, 'b_spo2_scala' => $scala,
                'b_su_ossigeno' => $suO2, 'b_dispositivo_o2' => $dispositivo,
                'b_flusso_o2_l_min' => self::floatVal($in['b_flusso_o2_l_min'] ?? '', 0, 100, 'Flusso O2'),
                'b_etco2' => self::floatVal($in['b_etco2'] ?? '', 0, 150, 'EtCO2'),
                'b_note' => self::text($in['b_note'] ?? '', 2000, 'Note B'),
                'c_frequenza_cardiaca' => $fc, 'c_pa_sistolica' => $pas, 'c_pa_diastolica' => $pad,
                'c_refill_secondi' => self::floatVal($in['c_refill_secondi'] ?? '', 0, 30, 'Refill capillare'),
                'c_cute' => self::enumVal($in['c_cute'] ?? '', self::CUTE, 'Cute'),
                'c_emorragia' => self::enumVal($in['c_emorragia'] ?? '', self::EMORRAGIA, 'Emorragia'),
                'c_note' => self::text($in['c_note'] ?? '', 2000, 'Note C'),
                'd_avpu' => self::enumVal($in['d_avpu'] ?? '', self::AVPU, 'AVPU'),
                'd_coscienza_news2' => $coscienza,
                'd_gcs_occhi' => $gcsE, 'd_gcs_verbale' => $gcsV, 'd_gcs_motorio' => $gcsM,
                'd_gcs_totale' => $gcs,
                'd_pupille' => self::enumVal($in['d_pupille'] ?? '', self::PUPILLE, 'Pupille'),
                'd_glicemia' => self::intVal($in['d_glicemia'] ?? '', 0, 1000, 'Glicemia'),
                'd_dolore' => self::intVal($in['d_dolore'] ?? '', 0, 10, 'Dolore'),
                'd_note' => self::text($in['d_note'] ?? '', 2000, 'Note D'),
                'e_temperatura' => $temp,
                'e_note' => self::text($in['e_note'] ?? '', 2000, 'Note E'),
                'news2_totale' => !empty($news2['calcolabile']) ? $news2['totale'] : null,
                'news2_json' => json_encode($news2, JSON_UNESCAPED_UNICODE),
                'qsofa_totale' => !empty($qsofa['calcolabile']) ? $qsofa['totale'] : null,
                'qsofa_json' => json_encode($qsofa, JSON_UNESCAPED_UNICODE),
                'a_manovre'=>self::text($in['a_manovre']??'',2000,'Manovre A'),'a_c_spine'=>self::text($in['a_c_spine']??'',30,'C-spine'),'b_fio2_percent'=>self::intVal($in['b_fio2_percent']??'',21,100,'FiO2'),'b_valutazione'=>self::text($in['b_valutazione']??'',2000,'Valutazione B'),'c_valutazione'=>self::text($in['c_valutazione']??'',2000,'Valutazione C'),'c_accesso_vascolare'=>self::text($in['c_accesso_vascolare']??'',255,'Accesso vascolare'),'d_pupille_testo'=>self::text($in['d_pupille_testo']??'',255,'Pupille'),'d_deficit'=>self::text($in['d_deficit']??'',2000,'Deficit'),'e_valutazione'=>self::text($in['e_valutazione']??'',2000,'Valutazione E'),'e_protezione_termica'=>self::text($in['e_protezione_termica']??'',40,'Protezione termica'),'note' => self::text($in['note'] ?? '', 4000, 'Note valutazione'),
            ]));
        return ['id' => $id, 'news2' => $news2, 'qsofa' => $qsofa, 'gcs_totale' => $gcs];
    }

    /** Procedura append-only; correzione = nuova riga che sostituisce la precedente. */
    public static function saveProcedure(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        $patientId = (int)($in['paziente_id'] ?? 0);
        self::lockedOpenPatient($pdo, $patientId, $eventId);
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0), 'any', true);
        $assistente = self::clinician($pdo, $eventId, (int)($in['assistente_volunteer_id'] ?? 0));
        if ($assistente && (int)$assistente['id'] === (int)$sanitario['id']) {
            throw new RuntimeException('Assistente e operatore devono essere persone diverse.');
        }
        $correzioneDi = self::text($in['correzione_di_uuid'] ?? '', 36, 'Riferimento correzione');
        $motivoCorrezione = self::text($in['motivo_correzione'] ?? '', 2000, 'Motivo correzione');
        self::assertCorrectionTarget($pdo, 'pma_procedure', $correzioneDi, $patientId, $eventId, $motivoCorrezione);
        $inizio = self::dateTimeVal($in['inizio_at'] ?? '', 'Inizio procedura') ?: date('Y-m-d H:i:s');
        $fine = self::dateTimeVal($in['fine_at'] ?? '', 'Fine procedura');
        if ($fine !== null && $fine < $inizio) throw new RuntimeException('Fine procedura precedente a inizio.');
        $tipo = self::enumVal($in['tipo'] ?? '', self::PROCEDURE, 'Tipo procedura', true);
        $descrizione = self::text($in['descrizione'] ?? '', 255, 'Descrizione procedura', $tipo === 'ALTRO');
        $id = self::insertRow($pdo, 'pma_procedure', array_merge(
            self::registerRow($eventId, $patientId, $sanitario, $requestId), [
                'correzione_di_uuid' => $correzioneDi,
                'motivo_correzione' => $motivoCorrezione,
                'tipo' => $tipo, 'descrizione' => $descrizione,
                'indicazione' => self::text($in['indicazione'] ?? '', 2000, 'Indicazione'),
                'sede' => self::text($in['sede'] ?? '', 100, 'Sede'),
                'esito' => self::enumVal($in['esito'] ?? 'RIUSCITA', self::ESITI_PROCEDURA, 'Esito procedura', true),
                'inizio_at' => $inizio, 'fine_at' => $fine,
                'assistente_volunteer_id' => $assistente ? (int)$assistente['id'] : null,
                'assistente_nome' => self::clinicianName($assistente),
                'complicanze' => self::text($in['complicanze'] ?? '', 2000, 'Complicanze'),
                'note' => self::text($in['note'] ?? '', 4000, 'Note procedura'),
            ]));
        return ['id' => $id, 'tipo' => $tipo];
    }

    /** Ossigeno paziente o bombola PMA; stime solo dai dati inseriti. */
    public static function saveOxygen(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        $tipo = self::enumVal($in['tipo_registrazione'] ?? '', self::TIPI_OSSIGENO, 'Tipo registrazione ossigeno', true);
        $patientId = (int)($in['paziente_id'] ?? 0);
        if (in_array($tipo, ['TERAPIA_PAZIENTE','FINE_TERAPIA'], true)) {
            if ($patientId <= 0) throw new RuntimeException('Paziente obbligatorio per la terapia ossigeno.');
            self::lockedOpenPatient($pdo, $patientId, $eventId);
        } elseif ($patientId > 0) {
            self::lockedOpenPatient($pdo, $patientId, $eventId);
        }
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0));
        $correzioneDi = self::text($in['correzione_di_uuid'] ?? '', 36, 'Riferimento correzione');
        $motivoCorrezione = self::text($in['motivo_correzione'] ?? '', 2000, 'Motivo correzione');
        self::assertCorrectionTarget($pdo, 'pma_ossigeno', $correzioneDi, $patientId, $eventId, $motivoCorrezione);
        $inizio = self::dateTimeVal($in['inizio_at'] ?? '', 'Inizio ossigeno');
        $fine = self::dateTimeVal($in['fine_at'] ?? '', 'Fine ossigeno');
        if ($tipo === 'TERAPIA_PAZIENTE' && $inizio === null) $inizio = date('Y-m-d H:i:s');
        if ($tipo === 'FINE_TERAPIA' && $fine === null) $fine = date('Y-m-d H:i:s');
        if ($inizio !== null && $fine !== null && $fine < $inizio) throw new RuntimeException('Fine ossigeno precedente a inizio.');
        $flusso = self::floatVal($in['flusso_l_min'] ?? '', 0, 100, 'Flusso ossigeno');
        if ($tipo === 'TERAPIA_PAZIENTE' && ($flusso === null || $flusso <= 0)) {
            throw new RuntimeException('Flusso ossigeno obbligatorio per la terapia.');
        }
        $dati = [
            'litri_residui_dichiarati' => self::floatVal($in['litri_residui_dichiarati'] ?? '', 0, 100000, 'Litri residui dichiarati'),
            'pressione_bar' => self::floatVal($in['pressione_bar'] ?? '', 0, 400, 'Pressione bombola'),
            'fattore_litri_per_bar' => self::floatVal($in['fattore_litri_per_bar'] ?? '', 0, 100, 'Fattore litri/bar dichiarato'),
            'flusso_l_min' => $flusso, 'inizio_at' => $inizio, 'fine_at' => $fine,
        ];
        $stima = self::oxygenEstimate($dati);
        $id = self::insertRow($pdo, 'pma_ossigeno', array_merge(
            self::registerRow($eventId, $patientId > 0 ? $patientId : null, $sanitario, $requestId), [
                'correzione_di_uuid' => $correzioneDi,
                'motivo_correzione' => $motivoCorrezione,
                'tipo_registrazione' => $tipo,
                'dispositivo' => self::enumVal($in['dispositivo'] ?? '', self::DISPOSITIVI_O2, 'Dispositivo ossigeno'),
                'flusso_l_min' => $flusso,
                'fio2_percent' => self::intVal($in['fio2_percent'] ?? '', 21, 100, 'FiO2'),
                'spo2_pre' => self::intVal($in['spo2_pre'] ?? '', 0, 100, 'SpO2 pre'),
                'spo2_post' => self::intVal($in['spo2_post'] ?? '', 0, 100, 'SpO2 post'),
                'inizio_at' => $inizio, 'fine_at' => $fine,
                'bombola_codice' => self::text($in['bombola_codice'] ?? '', 60, 'Codice bombola',
                    in_array($tipo, ['BOMBOLA_DICHIARATA','CONTROLLO_BOMBOLA'], true)),
                'litri_residui_dichiarati' => $dati['litri_residui_dichiarati'],
                'pressione_bar' => $dati['pressione_bar'],
                'fattore_litri_per_bar' => $dati['fattore_litri_per_bar'],
                'litri_residui_stimati' => $stima['litri_residui_stimati'],
                'autonomia_stimata_min' => $stima['autonomia_stimata_min'],
                'consumo_stimato_litri' => $stima['consumo_stimato_litri'],
                'stima_formula' => $stima['stima_formula'],
                'peep_cmh2o'=>self::floatVal($in['peep_cmh2o']??'',0,25,'PEEP'),'target_spo2_testo'=>self::text($in['target_spo2_testo']??'',60,'Target SpO2'),'note' => self::text($in['note'] ?? '', 4000, 'Note ossigeno'),
            ]));
        return array_merge(['id' => $id, 'tipo_registrazione' => $tipo], $stima);
    }

    /** Vulnerabilita' versionata append-only: ogni salvataggio e' una nuova versione. */
    public static function saveVulnerability(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        self::assertWrite();
        $patientId = (int)($in['paziente_id'] ?? 0);
        self::lockedOpenPatient($pdo, $patientId, $eventId);
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0));
        $correzioneDi = self::text($in['correzione_di_uuid'] ?? '', 36, 'Riferimento correzione');
        $motivoCorrezione = self::text($in['motivo_correzione'] ?? '', 2000, 'Motivo correzione');
        self::assertCorrectionTarget($pdo, 'pma_vulnerabilita', $correzioneDi, $patientId, $eventId, $motivoCorrezione);
        $s = $pdo->prepare("SELECT COALESCE(MAX(versione),0)+1 FROM pma_vulnerabilita WHERE paziente_id=? AND event_id=? FOR UPDATE");
        $s->execute([$patientId, $eventId]);
        $versione = (int)$s->fetchColumn();
        $flags = ['minore','minore_non_accompagnato','anziano_fragile','gravidanza','mobilita_ridotta',
            'disabilita_sensoriale','disabilita_cognitiva','barriera_linguistica','necessita_interprete',
            'accompagnatore_necessario','necessita_protezione','isolamento_infettivo','dipendenza_ossigeno'];
        $row = array_merge(self::registerRow($eventId, $patientId, $sanitario, $requestId), [
            'correzione_di_uuid' => $correzioneDi,
            'motivo_correzione' => $motivoCorrezione,
            'versione' => $versione,
            'lingua' => self::text($in['lingua'] ?? '', 60, 'Lingua'),
            'ausili' => self::text($in['ausili'] ?? '', 2000, 'Ausili'),
            'note_riservate' => self::text($in['note_riservate'] ?? '', 4000, 'Note riservate'),
            'disabilita'=>self::boolVal($in['disabilita']??0),'salute_mentale'=>self::boolVal($in['salute_mentale']??0),'senza_dimora'=>self::boolVal($in['senza_dimora']??0),'vittima_violenza'=>self::boolVal($in['vittima_violenza']??0),'dipendenze'=>self::boolVal($in['dipendenze']??0),'isolamento'=>self::boolVal($in['isolamento']??0),'altro'=>self::boolVal($in['altro']??0),'interprete'=>self::text($in['interprete']??'',180,'Interprete'),'accompagnatore_presente'=>isset($in['accompagnatore_presente'])&&$in['accompagnatore_presente']!==''?self::boolVal($in['accompagnatore_presente']):null,'segnalazione_a'=>self::text($in['segnalazione_a']??'',255,'Segnalazione'),'peso_kg'=>self::floatVal($in['peso_kg']??'',0,500,'Peso'),'eta_stimata_anni'=>self::intVal($in['eta_stimata_anni']??'',0,130,'Eta stimata'),'bisogni_essenziali'=>self::text($in['bisogni_essenziali']??'',2000,'Bisogni essenziali'),'fonte_informazione' => self::text($in['fonte_informazione'] ?? '', 100, 'Fonte informazione'),
        ]);
        foreach ($flags as $f) $row[$f] = self::boolVal($in[$f] ?? 0);
        if ($row['minore_non_accompagnato']) $row['minore'] = 1;
        if ($row['necessita_interprete']) $row['barriera_linguistica'] = 1;
        $id = self::insertRow($pdo, 'pma_vulnerabilita', $row);
        return ['id' => $id, 'versione' => $versione];
    }

    // ---------------------------------------------------------------- farmaci
    /** Catalogo: solo responsabile/admin. Scope EVENTO (default) o COMITATO. */
    public static function saveCatalogItem(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        if (!self::canConfigure()) throw new RuntimeException('Catalogo farmaci: solo responsabile/admin.');
        $id = (int)($in['catalogo_id'] ?? 0);
        $scope = self::enumVal($in['scope'] ?? 'EVENTO', ['EVENTO','COMITATO'], 'Ambito catalogo', true);
        $codice = strtoupper((string)preg_replace('/[^A-Za-z0-9._-]/', '', trim((string)($in['codice'] ?? ''))));
        if ($codice === '' || mb_strlen($codice) > 60) throw new RuntimeException('Codice catalogo obbligatorio (lettere, numeri, . _ -).');
        $vie = null;
        if (!empty($in['vie_ammesse'])) {
            $list = is_array($in['vie_ammesse']) ? $in['vie_ammesse'] : explode(',', (string)$in['vie_ammesse']);
            $list = array_values(array_filter(array_map(static function ($x) { return strtoupper(trim((string)$x)); }, $list)));
            foreach ($list as $via) {
                if (!in_array($via, self::VIE_SOMMINISTRAZIONE, true)) throw new RuntimeException('Via di somministrazione non valida: ' . $via);
            }
            $vie = $list ? implode(',', $list) : null;
        }
        $critico = self::boolVal($in['is_critico'] ?? 0);
        $stupefacente = self::boolVal($in['is_stupefacente'] ?? 0);
        $fields = [
            'codice' => $codice,
            'nome' => self::text($in['nome'] ?? '', 180, 'Nome farmaco', true),
            'principio_attivo' => self::text($in['principio_attivo'] ?? '', 180, 'Principio attivo'),
            'forma' => self::text($in['forma'] ?? '', 80, 'Forma farmaceutica'),
            'concentrazione_testo' => self::text($in['concentrazione_testo'] ?? '', 120, 'Concentrazione'),
            'unita' => self::text($in['unita'] ?? 'unita', 30, 'Unita di stock', true),
            'vie_ammesse' => $vie,
            'is_critico' => $critico,
            'is_stupefacente' => $stupefacente,
            // Critici e stupefacenti implicano sempre doppio controllo.
            'richiede_doppio_controllo' => ($critico || $stupefacente || self::boolVal($in['richiede_doppio_controllo'] ?? 0)) ? 1 : 0,
            'richiede_stock' => self::boolVal($in['richiede_stock'] ?? 0),
            'allergeni_testo' => self::text($in['allergeni_testo'] ?? '', 255, 'Allergeni dichiarati'),
            'note' => self::text($in['note'] ?? '', 500, 'Note catalogo'),
            'attiva' => isset($in['attiva']) ? self::boolVal($in['attiva']) : 1,
            'updated_by_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
        ];
        $rowEventId = $scope === 'EVENTO' ? $eventId : null;
        if ($id > 0) {
            $old = self::catalogItem($pdo, $id, $eventId, true);
            if (!$old) throw new RuntimeException('Voce catalogo non trovata in questo tenant/evento.');
            if ((int)($old['event_id'] ?? 0) !== (int)($rowEventId ?? 0)) {
                throw new RuntimeException('Ambito catalogo non modificabile: crea una nuova voce.');
            }
            $sets = implode(',', array_map(static function ($c) { return "$c=?"; }, array_keys($fields)));
            $pdo->prepare("UPDATE pma_farmaci_catalogo SET $sets, version=version+1, updated_at=NOW() WHERE id=?")
                ->execute(array_merge(array_values($fields), [$id]));
            $tipo = 'AGGIORNAMENTO';
        } else {
            $id = self::insertRow($pdo, 'pma_farmaci_catalogo', array_merge($fields, [
                'sync_uuid' => self::uuid(),
                'comitato_id' => PmaFase0::tenantId(),
                'event_id' => $rowEventId,
                'created_by_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
                'client_request_id' => $requestId,
            ]));
            $old = null; $tipo = 'CREAZIONE';
        }
        self::insertRow($pdo, 'pma_farmaci_catalogo_history', [
            'sync_uuid' => self::uuid(), 'comitato_id' => PmaFase0::tenantId(),
            'event_id' => $rowEventId, 'catalogo_id' => $id, 'tipo' => $tipo,
            'payload_json' => json_encode(['prima' => $old, 'dopo' => $fields], JSON_UNESCAPED_UNICODE),
            'autore_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'autore_nome' => $_SESSION['nome'] ?? null, 'autore_ruolo' => $_SESSION['role'] ?? null,
            'client_request_id' => $tipo === 'AGGIORNAMENTO' ? $requestId : null,
        ]);
        return ['id' => $id, 'codice' => $codice, 'scope' => $scope];
    }

    /** Movimento append-only + aggiornamento giacenza. Stock gia' bloccato FOR UPDATE. */
    private static function applyMovement(PDO $pdo, int $eventId, array $stock, string $tipo,
                                          float $quantita, float $delta, array $extra): array {
        $prima = round((float)$stock['quantita_attuale'], 3);
        $dopo = round($prima + $delta, 3);
        if ($dopo < 0) throw new RuntimeException('Giacenza PMA insufficiente: disponibili ' . $prima . ' ' . ($stock['catalogo_unita'] ?? '') . '.');
        $id = self::insertRow($pdo, 'pma_farmaci_movimenti', array_merge([
            'sync_uuid' => self::uuid(), 'comitato_id' => PmaFase0::tenantId(), 'event_id' => $eventId,
            'stock_id' => (int)$stock['id'], 'catalogo_id' => (int)$stock['catalogo_id'],
            'paziente_id' => null, 'prescrizione_id' => null, 'somministrazione_id' => null,
            'tipo' => $tipo, 'quantita' => $quantita, 'delta' => $delta,
            'saldo_prima' => $prima, 'saldo_dopo' => $dopo,
            'unita' => $stock['catalogo_unita'] ?? null,
            'lotto' => $stock['lotto'] ?? null, 'scadenza' => $stock['scadenza'] ?? null,
            'is_stupefacente' => !empty($stock['is_stupefacente']) ? 1 : 0,
            'registro_stupefacenti_ref' => null,
            'testimone_volunteer_id' => null, 'testimone_nome' => null,
            'motivo' => null, 'documento_ref' => null,
            'sanitario_volunteer_id' => null, 'sanitario_nome' => null,
            'client_request_id' => null,
        ], self::operatorFields(), $extra));
        $pdo->prepare("UPDATE pma_farmaci_stock SET quantita_attuale=?, version=version+1, updated_at=NOW() WHERE id=? AND event_id=?")
            ->execute([$dopo, (int)$stock['id'], $eventId]);
        return ['movimento_id' => $id, 'saldo_prima' => $prima, 'saldo_dopo' => $dopo];
    }
    /** Stupefacenti: testimone sanitario assegnato + riferimento registro obbligatori. */
    private static function stupefacentiGuard(PDO $pdo, int $eventId, array $stock, array $in): array {
        if (empty($stock['is_stupefacente'])) return ['testimone' => null, 'registro_ref' => null];
        $testimone = self::clinician($pdo, $eventId, (int)($in['testimone_volunteer_id'] ?? 0), 'somministratore', true);
        $ref = self::text($in['registro_stupefacenti_ref'] ?? '', 120, 'Riferimento registro stupefacenti', true);
        return ['testimone' => $testimone, 'registro_ref' => $ref];
    }

    /**
     * Dichiarazione iniziale stock del PMA (solo responsabile): crea la riga
     * lotto/scadenza e il movimento CARICO di apertura. Se la riga esiste gia'
     * non sovrascrive nulla: si usa un movimento CARICO.
     */
    public static function declareStock(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        if (!self::canConfigure()) throw new RuntimeException('Stock PMA dichiarato: solo responsabile/admin.');
        $catalogoId = (int)($in['catalogo_id'] ?? 0);
        $catalogo = self::catalogItem($pdo, $catalogoId, $eventId, true);
        if (!$catalogo || empty($catalogo['attiva'])) throw new RuntimeException('Voce catalogo non attiva o non trovata.');
        $lotto = self::text($in['lotto'] ?? '', 80, 'Lotto');
        $scadenza = self::dateVal($in['scadenza'] ?? '', 'Scadenza');
        if (!empty($catalogo['is_stupefacente']) && ($lotto === null || $scadenza === null)) {
            throw new RuntimeException('Stupefacente: lotto e scadenza obbligatori nello stock dichiarato.');
        }
        $qty = self::qtyVal($in['quantita_dichiarata'] ?? '', 'Quantita dichiarata', true, true);
        $s = $pdo->prepare("SELECT id FROM pma_farmaci_stock WHERE event_id=? AND catalogo_id=?
            AND COALESCE(lotto,'')=? AND COALESCE(scadenza, DATE '1970-01-01')=? FOR UPDATE");
        $s->execute([$eventId, $catalogoId, $lotto ?? '', $scadenza ?? '1970-01-01']);
        if ($s->fetch()) throw new RuntimeException('Riga stock gia dichiarata per questo lotto/scadenza: usa un movimento di carico.');
        $fonte = self::enumVal($in['fonte'] ?? 'DOTAZIONE_PMA', self::FONTI_STOCK, 'Fonte stock', true);
        $guardStock = ['is_stupefacente' => $catalogo['is_stupefacente']];
        $guard = self::stupefacentiGuard($pdo, $eventId, $guardStock, $in);
        $stockId = self::insertRow($pdo, 'pma_farmaci_stock', [
            'sync_uuid' => self::uuid(), 'comitato_id' => PmaFase0::tenantId(), 'event_id' => $eventId,
            'catalogo_id' => $catalogoId, 'lotto' => $lotto, 'scadenza' => $scadenza,
            'fonte' => $fonte,
            'fonte_dettaglio' => self::text($in['fonte_dettaglio'] ?? '', 255, 'Dettaglio fonte'),
            'quantita_dichiarata' => $qty, 'quantita_attuale' => 0,
            'soglia_minima' => self::qtyVal($in['soglia_minima'] ?? '', 'Soglia minima', false, true),
            'dichiarato_da_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'dichiarato_da_nome' => $_SESSION['nome'] ?? null,
            'client_request_id' => $requestId,
        ]);
        $stock = self::stockRow($pdo, $stockId, $eventId, true);
        $mov = self::applyMovement($pdo, $eventId, $stock, 'CARICO', $qty, $qty, [
            'motivo' => 'Dichiarazione iniziale stock PMA',
            'documento_ref' => self::text($in['documento_ref'] ?? '', 180, 'Documento di carico'),
            'registro_stupefacenti_ref' => $guard['registro_ref'],
            'testimone_volunteer_id' => $guard['testimone'] ? (int)$guard['testimone']['id'] : null,
            'testimone_nome' => self::clinicianName($guard['testimone']),
        ]);
        return ['id' => $stockId, 'saldo_dopo' => $mov['saldo_dopo']];
    }

    /** Movimento manuale di stock (carico/scarico/spreco/residuo/correzione). */
    public static function stockMovement(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        $tipo = self::enumVal($in['tipo'] ?? '', ['CARICO','SCARICO_MANUALE','SPRECO','RESIDUO','CORREZIONE_INVENTARIO'], 'Tipo movimento', true);
        if (in_array($tipo, ['CARICO','CORREZIONE_INVENTARIO'], true)) {
            if (!self::canConfigure()) throw new RuntimeException('Carico/correzione inventario: solo responsabile/admin.');
        } else {
            self::assertWrite();
        }
        $stock = self::stockRow($pdo, (int)($in['stock_id'] ?? 0), $eventId, true);
        if (!$stock || empty($stock['attiva'])) throw new RuntimeException('Riga stock non attiva o non trovata in questo evento/tenant.');
        $patientId = (int)($in['paziente_id'] ?? 0);
        if ($patientId > 0) self::lockedOpenPatient($pdo, $patientId, $eventId);
        $motivo = self::text($in['motivo'] ?? '', 2000, 'Motivo movimento', $tipo !== 'CARICO');
        $documento = self::text($in['documento_ref'] ?? '', 180, 'Documento');
        if ($tipo === 'CARICO' && $motivo === null && $documento === null) {
            throw new RuntimeException('Carico: motivo o documento obbligatorio.');
        }
        if ($tipo === 'CORREZIONE_INVENTARIO') {
            $delta = self::floatVal($in['delta'] ?? '', -1000000, 1000000, 'Delta correzione', true);
            if (abs($delta) < 0.001) throw new RuntimeException('Delta correzione diverso da zero obbligatorio.');
            $qty = abs(round($delta, 3)); $delta = round($delta, 3);
        } else {
            $qty = self::qtyVal($in['quantita'] ?? '', 'Quantita movimento', true);
            $delta = $tipo === 'CARICO' ? $qty : ($tipo === 'RESIDUO' ? 0.0 : -$qty);
        }
        $sanitario = self::clinician($pdo, $eventId, (int)($in['sanitario_volunteer_id'] ?? 0));
        $guard = self::stupefacentiGuard($pdo, $eventId, $stock, $in);
        if ($guard['testimone'] && $sanitario && (int)$guard['testimone']['id'] === (int)$sanitario['id']) {
            throw new RuntimeException('Testimone stupefacenti diverso dal sanitario operante.');
        }
        $mov = self::applyMovement($pdo, $eventId, $stock, $tipo, $qty, $delta, [
            'paziente_id' => $patientId > 0 ? $patientId : null,
            'motivo' => $motivo, 'documento_ref' => $documento,
            'registro_stupefacenti_ref' => $guard['registro_ref'],
            'testimone_volunteer_id' => $guard['testimone'] ? (int)$guard['testimone']['id'] : null,
            'testimone_nome' => self::clinicianName($guard['testimone']),
            'sanitario_volunteer_id' => $sanitario ? (int)$sanitario['id'] : null,
            'sanitario_nome' => self::clinicianName($sanitario),
            'client_request_id' => $requestId,
        ]);
        return array_merge(['id' => $mov['movimento_id'], 'tipo' => $tipo], $mov);
    }

    /**
     * Controllo allergie dichiarato dal sanitario. Coerenza obbligatoria:
     * allergie in scheda => stato VERIFICATA_CON_ALLERGIE; nessuna allergia in
     * scheda => non si puo' dichiarare VERIFICATA_CON_ALLERGIE.
     * Ritorna l'allergene eventualmente riscontrato per corrispondenza testuale
     * con allergeni/principio dichiarati in catalogo (controllo di supporto,
     * non sostituisce la valutazione del medico).
     */
    public static function allergyCheck(array $patient, ?array $catalogo, $stato): array {
        $stato = self::enumVal($stato ?? '', self::ALLERGIA_CHECK, 'Controllo allergie', true);
        $allergie = trim((string)($patient['allergie'] ?? ''));
        if ($allergie !== '' && $stato !== 'VERIFICATA_CON_ALLERGIE') {
            throw new RuntimeException('Allergie registrate in scheda: dichiara il controllo come verificato con allergie.');
        }
        if ($allergie === '' && $stato === 'VERIFICATA_CON_ALLERGIE') {
            throw new RuntimeException('Nessuna allergia in scheda: aggiorna prima la scheda o correggi il controllo allergie.');
        }
        $hit = null;
        if ($catalogo && $allergie !== '') {
            $hay = mb_strtolower($allergie);
            $tokens = [];
            foreach (preg_split('/[,;\/]+/', (string)($catalogo['allergeni_testo'] ?? '')) as $t) $tokens[] = trim($t);
            if (!empty($catalogo['principio_attivo'])) $tokens[] = trim((string)$catalogo['principio_attivo']);
            foreach ($tokens as $t) {
                if (mb_strlen($t) >= 3 && mb_strpos($hay, mb_strtolower($t)) !== false) { $hit = $t; break; }
            }
        }
        return ['stato' => $stato, 'allergie_registrate' => $allergie !== '' ? $allergie : null, 'allergene_riscontrato' => $hit];
    }

    /**
     * Prescrizione Fase 2: medico assegnato, indicazione e controllo allergie
     * obbligatori, catalogo opzionale (testo libero resta possibile come prima).
     * La dose e' sempre quella scritta dal medico: nessun valore proposto.
     */
    public static function prescribe(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        if (!PmaFase0::canPrescribe()) throw new RuntimeException('Accesso negato alla prescrizione.');
        $patientId = (int)($in['paziente_id'] ?? 0);
        $patient = self::lockedOpenPatient($pdo, $patientId, $eventId);
        $medico = self::clinician($pdo, $eventId, (int)($in['medico_volunteer_id'] ?? 0), 'medico', true);
        $catalogo = null;
        if (!empty($in['catalogo_id'])) {
            $catalogo = self::catalogItem($pdo, (int)$in['catalogo_id'], $eventId, true);
            if (!$catalogo || empty($catalogo['attiva'])) throw new RuntimeException('Voce catalogo non attiva o non trovata.');
        }
        $farmaco = self::text($in['farmaco'] ?? '', 150, 'Farmaco', $catalogo === null);
        if ($catalogo) {
            $farmaco = trim($catalogo['nome'] . (!empty($catalogo['concentrazione_testo']) ? ' ' . $catalogo['concentrazione_testo'] : ''));
        }
        $via = strtoupper((string)trim((string)($in['via_somministrazione'] ?? '')));
        if ($via === '') throw new RuntimeException('Via di somministrazione obbligatoria.');
        if ($catalogo && !empty($catalogo['vie_ammesse'])) {
            $ammesse = array_map('trim', explode(',', (string)$catalogo['vie_ammesse']));
            if (!in_array($via, $ammesse, true)) {
                throw new RuntimeException('Via non ammessa per questa voce di catalogo (' . $catalogo['vie_ammesse'] . ').');
            }
        } elseif (!in_array($via, self::VIE_SOMMINISTRAZIONE, true) && mb_strlen($via) > 50) {
            throw new RuntimeException('Via di somministrazione non valida.');
        }
        $allergia = self::allergyCheck($patient, $catalogo, $in['allergia_check_stato'] ?? '');
        if ($allergia['allergene_riscontrato'] !== null) {
            throw new RuntimeException('Possibile allergene in scheda per questa voce di catalogo: prescrizione bloccata, rivalutazione del medico necessaria.');
        }
        $doseQty = self::qtyVal($in['dose_quantita'] ?? '', 'Quantita dose');
        $doseUnita = self::text($in['dose_unita'] ?? '', 30, 'Unita dose', $doseQty !== null);
        $when = self::dateTimeVal($in['data_ora_prescrizione'] ?? '', 'Ora prescrizione') ?: date('Y-m-d H:i:s');
        $critico = ($catalogo && !empty($catalogo['is_critico'])) || self::boolVal($in['is_critico'] ?? 0) ? 1 : 0;
        $stupefacente = ($catalogo && !empty($catalogo['is_stupefacente'])) || self::boolVal($in['is_stupefacente'] ?? 0) ? 1 : 0;
        $id = self::insertRow($pdo, 'pma_prescrizioni', [
            'paziente_id' => $patientId, 'farmaco' => $farmaco,
            'dose_prescritta' => self::text($in['dose_prescritta'] ?? '', 100, 'Dose prescritta dal medico', true),
            'via_somministrazione' => $via,
            'medico_id' => (int)$medico['id'], 'medico_volunteer_id' => (int)$medico['id'],
            'medico_nome' => self::clinicianName($medico),
            'stato' => 'da_somministrare',
            'data_ora_prescrizione' => $when,
            'client_request_id' => $requestId,
            'catalogo_id' => $catalogo ? (int)$catalogo['id'] : null,
            'indicazione' => self::text($in['indicazione'] ?? '', 2000, 'Indicazione', true),
            'dose_quantita' => $doseQty, 'dose_unita' => $doseUnita,
            'frequenza_testo' => self::text($in['frequenza_testo'] ?? '', 120, 'Frequenza'),
            'allergia_check_stato' => $allergia['stato'],
            'allergia_check_at' => date('Y-m-d H:i:s'),
            'allergia_check_by_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'is_critico' => $critico, 'is_stupefacente' => $stupefacente,
            'richiede_doppio_controllo' => ($critico || $stupefacente
                || ($catalogo && !empty($catalogo['richiede_doppio_controllo']))
                || self::boolVal($in['richiede_doppio_controllo'] ?? 0)) ? 1 : 0,
            'lotto_previsto' => self::text($in['lotto_previsto'] ?? '', 80, 'Lotto previsto'),
            'scadenza_prevista' => self::dateVal($in['scadenza_prevista'] ?? '', 'Scadenza prevista'),
        ]);
        // created_at/updated_at esistono da Fase 0 ma possono mancare su schemi legacy.
        try { $pdo->prepare("UPDATE pma_prescrizioni SET created_at=NOW(), updated_at=NOW() WHERE id=?")->execute([$id]); }
        catch (Throwable $e) { /* colonne assenti: la prescrizione resta valida */ }
        return ['id' => $id, 'paziente_id' => $patientId, 'is_critico' => $critico, 'is_stupefacente' => $stupefacente];
    }

    /**
     * Validazione somministrazione integrabile nel flusso esistente di pma.php:
     * chiamare DENTRO la transazione, prima dell'insert in pma_somministrazioni.
     * Blocca scheda chiusa, prescrizione non somministrabile, allergene
     * riscontrato senza override medico motivato, stock scaduto/insufficiente,
     * doppio controllo assente per critici/stupefacenti. Ritorna il contesto
     * da passare ad afterAdministration() dopo l'insert.
     * Chiavi $in: prescrizione_id, somministratore_volunteer_id,
     *   data_ora_somministrazione, catalogo_id?, stock_id?, lotto?, scadenza?,
     *   allergia_check_stato, allergia_override_medico_volunteer_id?,
     *   allergia_override_motivo?, doppio_controllo_volunteer_id?,
     *   doppio_controllo_conferma?, quantita_somministrata?, quantita_spreco?,
     *   quantita_residuo?, registro_stupefacenti_ref?
     */
    public static function validateAdministration(PDO $pdo, int $eventId, array $in): array {
        if (!PmaFase0::canAdminister()) throw new RuntimeException('Accesso negato alla somministrazione.');
        $prescId = (int)($in['prescrizione_id'] ?? 0);
        $presc = PmaFase0::prescription($pdo, $prescId, $eventId, false);
        if (!$presc) throw new RuntimeException('Prescrizione non trovata in questo evento/tenant.');
        $patientId = (int)$presc['paziente_id'];
        // Ordine lock stabile: paziente, prescrizione, catalogo, stock.
        $patient = self::lockedOpenPatient($pdo, $patientId, $eventId);
        $presc = PmaFase0::prescription($pdo, $prescId, $eventId, true);
        if (!$presc || ($presc['stato'] ?? '') !== 'da_somministrare') {
            throw new RuntimeException('Prescrizione gia somministrata o annullata: usa correzione tracciata.');
        }
        $sanitario = self::clinician($pdo, $eventId, (int)($in['somministratore_volunteer_id'] ?? 0), 'somministratore', true);
        $when = self::dateTimeVal($in['data_ora_somministrazione'] ?? '', 'Ora somministrazione') ?: date('Y-m-d H:i:s');

        $catalogoId = !empty($in['catalogo_id']) ? (int)$in['catalogo_id'] : (int)($presc['catalogo_id'] ?? 0);
        $catalogo = null;
        if ($catalogoId > 0) {
            $catalogo = self::catalogItem($pdo, $catalogoId, $eventId, true);
            if (!$catalogo || empty($catalogo['attiva'])) throw new RuntimeException('Voce catalogo non attiva o non trovata.');
            if (!empty($presc['catalogo_id']) && (int)$presc['catalogo_id'] !== $catalogoId) {
                throw new RuntimeException('Catalogo diverso da quello prescritto.');
            }
        }
        $stock = null;
        if (!empty($in['stock_id'])) {
            $stock = self::stockRow($pdo, (int)$in['stock_id'], $eventId, true);
            if (!$stock || empty($stock['attiva'])) throw new RuntimeException('Riga stock non attiva o non trovata in questo evento/tenant.');
            if (empty($stock['catalogo_attiva'])) throw new RuntimeException('Voce catalogo disattivata: somministrazione da questo stock bloccata.');
            if ($catalogo && (int)$stock['catalogo_id'] !== (int)$catalogo['id']) {
                throw new RuntimeException('Stock di una voce catalogo diversa da quella prescritta.');
            }
            if (!$catalogo) $catalogo = self::catalogItem($pdo, (int)$stock['catalogo_id'], $eventId, true);
        } elseif ($catalogo && !empty($catalogo['richiede_stock'])) {
            throw new RuntimeException('Voce catalogo con stock obbligatorio: seleziona la riga stock/lotto del PMA.');
        }
        $critico = ($catalogo && !empty($catalogo['is_critico'])) || !empty($presc['is_critico']) ? 1 : 0;
        $stupefacente = ($catalogo && !empty($catalogo['is_stupefacente'])) || !empty($presc['is_stupefacente']) ? 1 : 0;
        $doppioRichiesto = ($critico || $stupefacente
            || ($catalogo && !empty($catalogo['richiede_doppio_controllo']))
            || !empty($presc['richiede_doppio_controllo'])) ? 1 : 0;

        $allergia = self::allergyCheck($patient, $catalogo, $in['allergia_check_stato'] ?? '');
        $overrideMedico = null; $overrideMotivo = null;
        if ($allergia['allergene_riscontrato'] !== null) {
            $overrideMedico = self::clinician($pdo, $eventId, (int)($in['allergia_override_medico_volunteer_id'] ?? 0), 'medico', true);
            $overrideMotivo = self::text($in['allergia_override_motivo'] ?? '', 2000, 'Motivo override allergia', true);
        }
        $doppio = null;
        if ($doppioRichiesto) {
            if (!self::boolVal($in['doppio_controllo_conferma'] ?? 0)) {
                throw new RuntimeException('Farmaco critico/stupefacente: conferma doppio controllo obbligatoria.');
            }
            $doppio = self::clinician($pdo, $eventId, (int)($in['doppio_controllo_volunteer_id'] ?? 0), 'somministratore', true);
            if ((int)$doppio['id'] === (int)$sanitario['id']) {
                throw new RuntimeException('Doppio controllo: secondo sanitario diverso dal somministratore.');
            }
        }
        $registroRef = null;
        if ($stupefacente) {
            $registroRef = self::text($in['registro_stupefacenti_ref'] ?? '', 120, 'Riferimento registro stupefacenti', true);
        }

        $qtySomm = self::qtyVal($in['quantita_somministrata'] ?? '', 'Quantita somministrata (unita stock)');
        $qtySpreco = self::qtyVal($in['quantita_spreco'] ?? '', 'Quantita spreco', false, true) ?: 0.0;
        $qtyResiduo = self::qtyVal($in['quantita_residuo'] ?? '', 'Quantita residuo', false, true) ?: 0.0;

        $lotto = self::text($in['lotto'] ?? '', 80, 'Lotto');
        $scadenza = self::dateVal($in['scadenza'] ?? '', 'Scadenza');
        if ($stock) {
            if ($qtySomm === null) throw new RuntimeException('Quantita somministrata in unita stock obbligatoria con stock collegato.');
            if ($lotto !== null && $lotto !== (string)($stock['lotto'] ?? '')) throw new RuntimeException('Lotto diverso dalla riga stock selezionata.');
            if ($scadenza !== null && $scadenza !== (string)($stock['scadenza'] ?? '')) throw new RuntimeException('Scadenza diversa dalla riga stock selezionata.');
            $lotto = $stock['lotto'] ?? null; $scadenza = $stock['scadenza'] ?? null;
            if ($scadenza !== null && $scadenza < substr($when, 0, 10)) {
                throw new RuntimeException('Lotto scaduto alla data di somministrazione: somministrazione bloccata.');
            }
            $scalata = round($qtySomm + $qtySpreco, 3);
            if ($scalata > round((float)$stock['quantita_attuale'], 3)) {
                throw new RuntimeException('Giacenza PMA insufficiente per somministrata+spreco: disponibili ' . $stock['quantita_attuale'] . '.');
            }
        } elseif ($stupefacente && $lotto === null) {
            throw new RuntimeException('Stupefacente senza stock collegato: lotto obbligatorio.');
        }
        return [
            'paziente' => $patient, 'paziente_id' => $patientId,
            'prescrizione' => $presc, 'prescrizione_id' => $prescId,
            'sanitario' => $sanitario, 'data_ora_somministrazione' => $when,
            'catalogo' => $catalogo, 'catalogo_id' => $catalogo ? (int)$catalogo['id'] : null,
            'stock' => $stock, 'stock_id' => $stock ? (int)$stock['id'] : null,
            'lotto' => $lotto, 'scadenza' => $scadenza,
            'is_critico' => $critico, 'is_stupefacente' => $stupefacente,
            'doppio_controllo_richiesto' => $doppioRichiesto, 'doppio_controllo' => $doppio,
            'allergia' => $allergia,
            'allergia_override_medico' => $overrideMedico,
            'allergia_override_motivo' => $overrideMotivo,
            'quantita_somministrata' => $qtySomm,
            'quantita_spreco' => $qtySpreco, 'quantita_residuo' => $qtyResiduo,
            'unita' => $catalogo['unita'] ?? null,
            'registro_stupefacenti_ref' => $registroRef,
        ];
    }

    /**
     * Dopo l'insert della somministrazione (stessa transazione): completa le
     * colonne Fase 2, scala lo stock con movimenti append-only
     * SOMMINISTRAZIONE/SPRECO/RESIDUO. Idempotente sul marker fase2_applicata_at:
     * una seconda chiamata non scala due volte.
     */
    public static function afterAdministration(PDO $pdo, int $eventId, int $somministrazioneId, array $ctx): array {
        $s = $pdo->prepare("SELECT * FROM pma_somministrazioni WHERE id=? AND paziente_id=? AND prescrizione_id=? FOR UPDATE");
        $s->execute([$somministrazioneId, (int)$ctx['paziente_id'], (int)$ctx['prescrizione_id']]);
        $somm = $s->fetch(PDO::FETCH_ASSOC);
        if (!$somm) throw new RuntimeException('Somministrazione non trovata per il completamento Fase 2.');
        if (!empty($somm['fase2_applicata_at'])) {
            return ['id' => $somministrazioneId, 'gia_applicata' => true, 'movimenti' => []];
        }
        $doppio = $ctx['doppio_controllo'] ?? null;
        $pdo->prepare("UPDATE pma_somministrazioni SET catalogo_id=?, stock_id=?, lotto=?, scadenza=?,
                allergia_check_stato=?, allergia_check_at=NOW(),
                allergia_override_motivo=?, allergia_override_medico_volunteer_id=?,
                is_critico_snapshot=?, is_stupefacente_snapshot=?,
                doppio_controllo_volunteer_id=?, doppio_controllo_nome=?,
                doppio_controllo_at=CASE WHEN ? IS NULL THEN NULL ELSE NOW() END,
                quantita_somministrata=?, quantita_spreco=?, quantita_residuo=?,
                unita_snapshot=?, registro_stupefacenti_ref=?, fase2_applicata_at=NOW()
            WHERE id=?")
            ->execute([
                $ctx['catalogo_id'] ?? null, $ctx['stock_id'] ?? null,
                $ctx['lotto'] ?? null, $ctx['scadenza'] ?? null,
                $ctx['allergia']['stato'] ?? null,
                $ctx['allergia_override_motivo'] ?? null,
                !empty($ctx['allergia_override_medico']) ? (int)$ctx['allergia_override_medico']['id'] : null,
                (int)($ctx['is_critico'] ?? 0), (int)($ctx['is_stupefacente'] ?? 0),
                $doppio ? (int)$doppio['id'] : null, self::clinicianName($doppio),
                $doppio ? (int)$doppio['id'] : null,
                $ctx['quantita_somministrata'] ?? null,
                $ctx['quantita_spreco'] ?? null, $ctx['quantita_residuo'] ?? null,
                $ctx['unita'] ?? null, $ctx['registro_stupefacenti_ref'] ?? null,
                $somministrazioneId,
            ]);
        $movimenti = [];
        if (!empty($ctx['stock_id'])) {
            // Ri-blocca e ri-verifica la giacenza: sicuro anche se chiamato fuori
            // dalla transazione di validateAdministration (sconsigliato).
            $stock = self::stockRow($pdo, (int)$ctx['stock_id'], $eventId, true);
            if (!$stock) throw new RuntimeException('Riga stock non trovata in questo evento/tenant.');
            $extra = [
                'paziente_id' => (int)$ctx['paziente_id'],
                'prescrizione_id' => (int)$ctx['prescrizione_id'],
                'somministrazione_id' => $somministrazioneId,
                'registro_stupefacenti_ref' => $ctx['registro_stupefacenti_ref'] ?? null,
                'testimone_volunteer_id' => $doppio ? (int)$doppio['id'] : null,
                'testimone_nome' => self::clinicianName($doppio),
                'sanitario_volunteer_id' => (int)$ctx['sanitario']['id'],
                'sanitario_nome' => self::clinicianName($ctx['sanitario']),
            ];
            $qtySomm = (float)$ctx['quantita_somministrata'];
            $mov = self::applyMovement($pdo, $eventId, $stock, 'SOMMINISTRAZIONE', $qtySomm, -$qtySomm,
                array_merge($extra, ['motivo' => 'Somministrazione registrata in scheda paziente']));
            $movimenti[] = $mov['movimento_id'];
            $stock['quantita_attuale'] = $mov['saldo_dopo'];
            if ((float)($ctx['quantita_spreco'] ?? 0) > 0) {
                $qty = (float)$ctx['quantita_spreco'];
                $mov = self::applyMovement($pdo, $eventId, $stock, 'SPRECO', $qty, -$qty,
                    array_merge($extra, ['motivo' => 'Spreco dichiarato in somministrazione']));
                $movimenti[] = $mov['movimento_id'];
                $stock['quantita_attuale'] = $mov['saldo_dopo'];
            }
            if ((float)($ctx['quantita_residuo'] ?? 0) > 0) {
                // Residuo dichiarato (es. fiala parzialmente usata): traccia nel
                // registro senza doppio scarico, delta 0.
                $mov = self::applyMovement($pdo, $eventId, $stock, 'RESIDUO', (float)$ctx['quantita_residuo'], 0.0,
                    array_merge($extra, ['motivo' => 'Residuo dichiarato in somministrazione, nessuno scarico aggiuntivo']));
                $movimenti[] = $mov['movimento_id'];
            }
        }
        return ['id' => $somministrazioneId, 'gia_applicata' => false, 'movimenti' => $movimenti];
    }

    /**
     * Somministrazione completa Fase 2 (alternativa al flusso esistente, che
     * resta in pma.php): validate + insert append-only + stato prescrizione +
     * afterAdministration, tutto nella transazione del chiamante.
     */
    public static function administer(PDO $pdo, int $eventId, array $in, ?string $requestId): array {
        $ctx = self::validateAdministration($pdo, $eventId, $in);
        $presc = $ctx['prescrizione']; $sanitario = $ctx['sanitario'];
        $sommId = self::insertRow($pdo, 'pma_somministrazioni', [
            'sync_uuid' => self::uuid(),
            'prescrizione_id' => (int)$presc['id'], 'paziente_id' => (int)$ctx['paziente_id'],
            'tipo' => 'SOMMINISTRAZIONE', 'stato' => 'VALIDA',
            'somministrata_da_volunteer_id' => (int)$sanitario['id'],
            'somministrata_da_nome' => self::clinicianName($sanitario),
            'registrato_da_user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
            'registrato_da_nome' => $_SESSION['nome'] ?? null,
            'dose_snapshot' => $presc['dose_prescritta'] ?? null,
            'via_snapshot' => $presc['via_somministrazione'] ?? null,
            'data_ora_somministrazione' => $ctx['data_ora_somministrazione'],
            'client_request_id' => $requestId,
        ]);
        $upd = $pdo->prepare("UPDATE pma_prescrizioni SET stato='somministrato',
                somministrata_da_id=?, somministrata_da_volunteer_id=?, somministrata_da_nome=?,
                registrato_da_id=?, registrato_da_nome=?, data_ora_somministrazione=?
            WHERE id=? AND stato='da_somministrare'");
        $upd->execute([(int)$sanitario['id'], (int)$sanitario['id'], self::clinicianName($sanitario),
            isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, $_SESSION['nome'] ?? null,
            $ctx['data_ora_somministrazione'], (int)$presc['id']]);
        if ($upd->rowCount() !== 1) throw new RuntimeException('Somministrazione concorrente rilevata.');
        try { $pdo->prepare("UPDATE pma_prescrizioni SET updated_at=NOW() WHERE id=?")->execute([(int)$presc['id']]); }
        catch (Throwable $e) { /* colonna assente su schemi legacy */ }
        $after = self::afterAdministration($pdo, $eventId, $sommId, $ctx);
        return [
            'id' => $sommId, 'paziente_id' => (int)$ctx['paziente_id'],
            'prescrizione_id' => (int)$presc['id'], 'movimenti' => $after['movimenti'],
            'is_critico' => $ctx['is_critico'], 'is_stupefacente' => $ctx['is_stupefacente'],
        ];
    }
}
