<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/UploadSecurity.php';

/**
 * Benefici di legge artt. 39/40 D.Lgs 1/2018: attivazioni, presenze,
 * pratiche di rimborso (datore, autonomo, organizzazione), spese e allegati.
 *
 * Modulo identico nelle due app: in Hub (presenza di classes/Tenant.php)
 * ogni query e' filtrata per comitato_id e il tenant e' obbligatorio;
 * in GEEM single comitato_id resta NULL. La classe non include
 * config/database.php: la pagina carica Security, User, Tenant (solo Hub)
 * e poi questa classe.
 *
 * Il modulo registra attivazioni e prepara documenti: non dichiara che il
 * beneficio spetti. Servono atto di attivazione dell'autorita' competente
 * e attestato nominativo.
 */
class BeneficiLegge {
    public const TIPI_ATTIVITA = [
        'soccorso_assistenza' => 'Soccorso e assistenza',
        'pianificazione' => 'Pianificazione',
        'addestramento' => 'Addestramento',
        'formazione' => 'Formazione',
        'diffusione_cultura' => 'Diffusione della cultura di protezione civile',
    ];
    /** Tipi attivita' del gruppo formazione (limiti 10 continuativi / 30 annui). */
    public const TIPI_FORMAZIONE = ['pianificazione', 'addestramento', 'formazione', 'diffusione_cultura'];
    public const AUTORITA = [
        'dipartimento' => 'Dipartimento della Protezione Civile',
        'regione' => 'Regione',
        'provincia_autonoma' => 'Provincia autonoma',
        'comune' => 'Comune',
        'altra' => 'Altra autorità',
    ];
    public const TIPI_LAVORATORE = [
        'dipendente_pubblico' => 'Dipendente pubblico',
        'dipendente_privato' => 'Dipendente privato',
        'autonomo' => 'Lavoratore autonomo',
        'non_lavoratore' => 'Non lavoratore',
    ];
    public const TIPI_PRATICA = [
        'datore' => 'Rimborso al datore di lavoro',
        'autonomo' => 'Rimborso al lavoratore autonomo',
        'organizzazione' => 'Rimborso spese organizzazione',
    ];
    public const STATI_PRATICA = [
        'bozza' => 'Bozza',
        'da_attestare' => 'Da attestare',
        'attestata' => 'Attestata',
        'presentata' => 'Presentata',
        'in_istruttoria' => 'In istruttoria',
        'integrazione_richiesta' => 'Integrazione richiesta',
        'approvata' => 'Approvata',
        'respinta' => 'Respinta',
        'rimborsata' => 'Rimborsata',
        'archiviata' => 'Archiviata',
    ];
    /** Stati in cui la pratica e' chiusa ai fini di KPI e scadenze. */
    public const STATI_CHIUSI = ['rimborsata', 'respinta', 'archiviata'];
    /**
     * Categorie spesa organizzazione: codice => [label, richiede
     * autorizzazione preventiva, nota]. Le categorie con autorizzazione
     * preventiva obbligatoria vanno documentate prima della spesa.
     */
    public const CATEGORIE_SPESA = [
        'ORG_CARBURANTE_MEZZI' => ['Carburante automezzi associativi', false, ''],
        'ORG_CARBURANTE_MEZZI_SPECIALI' => ['Carburante mezzi speciali (torri faro, generatori)', false, ''],
        'ORG_PEDAGGI' => ['Pedaggi autostradali', false, ''],
        'ORG_TRASPORTO_TRENO' => ['Biglietti ferroviari (max 2ª classe)', false, 'Ammesso al massimo in 2ª classe.'],
        'ORG_TRASPORTO_AUTOLINEE_NAVE' => ['Autolinee e nave (tariffa più economica)', false, 'Ammessa la tariffa più economica.'],
        'ORG_TRASPORTO_URBANO' => ['Mezzi urbani nel territorio dell\'evento', false, 'Solo nel territorio dell\'evento.'],
        'ORG_MEZZO_PRIVATO' => ['Mezzo privato autorizzato (solo carburante e pedaggi)', true, 'Solo carburante e pedaggi, con autorizzazione preventiva.'],
        'ORG_VOLO' => ['Biglietto aereo', true, 'Richiede autorizzazione preventiva.'],
        'ORG_RIPARAZIONE_REINTEGRO' => ['Riparazione/reintegro attrezzature e mezzi danneggiati o perduti', true, 'Richiede autorizzazione preventiva.'],
        'ORG_RICAMBI_CONSUMO' => ['Ricambi e materiale di consumo mezzi', true, 'Richiede autorizzazione preventiva.'],
        'ORG_NOLEGGIO_MEZZI' => ['Noleggio mezzi di trasporto collettivi', true, 'Richiede autorizzazione preventiva.'],
        'ORG_NOLEGGIO_ATTREZZATURE' => ['Noleggio attrezzature particolari', true, 'Richiede autorizzazione preventiva.'],
        'ORG_VITTO_VIAGGIO' => ['Pasto viaggio oltre 300 km (max €15)', true, 'Solo oltre 300 km, massimo €15, con autorizzazione preventiva.'],
        'ORG_VITTO_ATTIVITA' => ['Pranzo/cena durante attività (max €15 pasto, €30 giorno)', true, 'Massimo €15 a pasto e €30 al giorno, con autorizzazione preventiva.'],
        'ORG_DERRATE_CUCINA' => ['Derrate e monouso cucina da campo', true, 'Richiede autorizzazione preventiva.'],
        'ORG_PERNOTTAMENTO' => ['Pernottamento (max 3 stelle)', true, 'Massimo 3 stelle, con autorizzazione preventiva.'],
        'ALTRO_AUTORIZZATO' => ['Altra spesa espressamente autorizzata', true, 'Solo se espressamente autorizzata in via preventiva.'],
    ];
    /**
     * Transizioni di stato consentite per le pratiche. L'archiviazione e'
     * possibile da qualsiasi stato (con motivo); da archiviata si puo' solo
     * riaprire in bozza (con motivo di riapertura); respinta torna in bozza;
     * rimborsata puo' solo essere archiviata.
     */
    public const TRANSIZIONI = [
        'bozza' => ['da_attestare', 'attestata', 'presentata', 'archiviata'],
        'da_attestare' => ['bozza', 'attestata', 'archiviata'],
        'attestata' => ['da_attestare', 'presentata', 'archiviata'],
        'presentata' => ['in_istruttoria', 'integrazione_richiesta', 'approvata', 'respinta', 'archiviata'],
        'in_istruttoria' => ['integrazione_richiesta', 'approvata', 'respinta', 'archiviata'],
        'integrazione_richiesta' => ['presentata', 'in_istruttoria', 'approvata', 'respinta', 'archiviata'],
        'approvata' => ['rimborsata', 'in_istruttoria', 'archiviata'],
        'respinta' => ['bozza', 'archiviata'],
        'rimborsata' => ['archiviata'],
        'archiviata' => ['bozza'],
    ];
    public const MAX_ALLEGATO = 10485760; // 10 MB
    public const MAX_ALLEGATI_ATTIVI = 10;
    public const MAX_ALLEGATI_RECORD = 52428800; // 50 MB attivi per entita'

    /** True in Hub (classes/Tenant.php presente), false in GEEM single. */
    public static function isHub(): bool {
        return is_file(__DIR__ . '/Tenant.php');
    }

    /** Comitato attivo in Hub, null in GEEM single o senza tenant selezionato. */
    public static function tenantId(): ?int {
        if (!self::isHub()) return null;
        if (!class_exists('Tenant', false)) require_once __DIR__ . '/Tenant.php';
        $id = Tenant::getCurrentId();
        return $id !== null && $id > 0 ? $id : null;
    }

    /** In Hub senza tenant selezionato blocca: nessuno scope implicito. */
    public static function requireTenant(): void {
        if (self::isHub() && self::tenantId() === null) {
            throw new RuntimeException('Seleziona un comitato per accedere ai benefici di legge.');
        }
    }

    public static function requireTenantId(): int {
        self::requireTenant();
        $id = self::tenantId();
        if ($id === null) throw new RuntimeException('Seleziona un comitato per accedere ai benefici di legge.');
        return $id;
    }

    /**
     * Frammento SQL di scope tenant per una tabella benefici_*.
     * Hub: "alias.comitato_id = ?" con parametro; GEEM: "1=1" senza parametri.
     * Ritorna [sql, params]. L'alias e' validato: mai input utente libero.
     */
    public static function scopeSql(string $alias = ''): array {
        if ($alias !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $alias)) {
            throw new InvalidArgumentException('Alias tabella non valido.');
        }
        if (!self::isHub()) return ['1=1', []];
        $prefix = $alias === '' ? '' : $alias . '.';
        return [$prefix . 'comitato_id = ?', [self::requireTenantId()]];
    }

    public static function userId(): int { return (int)($_SESSION['user_id'] ?? 0); }
    public static function isAdmin(): bool { return User::isAdmin(); }
    public static function isManager(): bool { return User::isManager(); }
    public static function isOperator(): bool { return User::isOperator(); }
    public static function isReadOnly(): bool { return User::isReadOnly(); }

    /** Aggregati panoramica: utente loggato e, in Hub, tenant selezionato. */
    public static function canViewAggregates(): bool {
        return self::userId() > 0 && (!self::isHub() || self::tenantId() !== null);
    }

    public static function uuid(): string {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private static function tableExists(PDO $pdo, string $table): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $st->execute([$table]);
        return (int)$st->fetchColumn() > 0;
    }

    private static function columnExists(PDO $pdo, string $table, string $column): bool {
        $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
        $st->execute([$table, $column]);
        return (int)$st->fetchColumn() > 0;
    }

    /**
     * Crea tabelle benefici_* e colonne volunteers se assenti, e semina i
     * parametri del tetto autonomo per il tenant corrente. Idempotente.
     * In Hub senza tenant crea solo lo schema: il seed avviene alla prima
     * chiamata con tenant selezionato.
     */
    public static function ensureTables(PDO $pdo): void {
        if (self::tableExists($pdo, 'volunteers')) {
            $columns = [
                'tipo_lavoratore' => 'VARCHAR(30) NULL',
                'datore_denominazione' => 'VARCHAR(255) NULL',
                'datore_recapito' => 'VARCHAR(255) NULL',
                'datore_pec' => 'VARCHAR(255) NULL',
                'partita_iva' => 'VARCHAR(20) NULL',
            ];
            foreach ($columns as $name => $definition) {
                if (!self::columnExists($pdo, 'volunteers', $name)) {
                    $pdo->exec("ALTER TABLE volunteers ADD COLUMN $name $definition");
                }
            }
        }
        // Colonna presenze benefici su event_vol_meals (import da evento):
        // normalmente gia' creata da gestione_forze.php, qui solo garanzia.
        if (self::tableExists($pdo, 'event_vol_meals') && !self::columnExists($pdo, 'event_vol_meals', 'benefici_legge')) {
            $pdo->exec('ALTER TABLE event_vol_meals ADD COLUMN benefici_legge TINYINT NOT NULL DEFAULT 0');
        }

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_attivazioni (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            event_id INT NULL,
            titolo VARCHAR(255) NOT NULL,
            tipo_attivita VARCHAR(40) NOT NULL,
            autorita_tipo VARCHAR(40) NOT NULL,
            autorita_nome VARCHAR(255) NULL,
            data_comunicazione DATE NULL,
            protocollo VARCHAR(120) NULL,
            data_inizio DATE NULL,
            data_fine DATE NULL,
            emergenza_nazionale TINYINT NOT NULL DEFAULT 0,
            estensione_autorizzata TINYINT NOT NULL DEFAULT 0,
            estensione_riferimento VARCHAR(255) NULL,
            note TEXT NULL,
            created_by INT NULL,
            updated_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_attivazioni_sync_uuid (sync_uuid),
            INDEX idx_benefici_attivazioni_tenant (comitato_id, archived_at),
            INDEX idx_benefici_attivazioni_evento (event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_presenze (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            attivazione_id BIGINT NOT NULL,
            volunteer_id INT NOT NULL,
            data DATE NOT NULL,
            fonte VARCHAR(20) NOT NULL DEFAULT 'manuale',
            note VARCHAR(255) NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_presenza (attivazione_id, volunteer_id, data),
            UNIQUE KEY uq_benefici_presenze_sync_uuid (sync_uuid),
            INDEX idx_benefici_presenze_tenant_data (comitato_id, data),
            INDEX idx_benefici_presenze_volontario_data (volunteer_id, data)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_pratiche (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            attivazione_id BIGINT NOT NULL,
            tipo VARCHAR(30) NOT NULL,
            volunteer_id INT NULL,
            stato VARCHAR(30) NOT NULL DEFAULT 'bozza',
            importo_richiesto DECIMAL(12,2) NULL,
            importo_approvato DECIMAL(12,2) NULL,
            importo_rimborsato DECIMAL(12,2) NULL,
            anticipazione_importo DECIMAL(12,2) NULL,
            anticipazione_data DATE NULL,
            modalita_rimborso VARCHAR(30) NULL,
            data_presentazione DATE NULL,
            protocollo_presentazione VARCHAR(120) NULL,
            data_scadenza DATE NULL,
            datore_denominazione VARCHAR(255) NULL,
            datore_pec VARCHAR(255) NULL,
            note TEXT NULL,
            created_by INT NULL,
            updated_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_pratiche_sync_uuid (sync_uuid),
            INDEX idx_benefici_pratiche_tenant_stato (comitato_id, stato),
            INDEX idx_benefici_pratiche_attivazione (attivazione_id),
            INDEX idx_benefici_pratiche_scadenza (data_scadenza)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_spese (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            pratica_id BIGINT NOT NULL,
            categoria VARCHAR(60) NOT NULL,
            descrizione VARCHAR(500) NOT NULL,
            data_spesa DATE NULL,
            importo DECIMAL(12,2) NOT NULL,
            importo_ammesso DECIMAL(12,2) NULL,
            autorizzazione_preventiva TINYINT NOT NULL DEFAULT 0,
            autorizzazione_riferimento VARCHAR(255) NULL,
            movimento_id BIGINT NULL,
            movimento_rimborso_id BIGINT NULL,
            fornitore VARCHAR(255) NULL,
            documento_riferimento VARCHAR(160) NULL,
            note TEXT NULL,
            created_by INT NULL,
            updated_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_spese_sync_uuid (sync_uuid),
            INDEX idx_benefici_spese_tenant_pratica (comitato_id, pratica_id, archived_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_allegati (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            attivazione_id BIGINT NULL,
            pratica_id BIGINT NULL,
            spesa_id BIGINT NULL,
            nome_originale VARCHAR(255) NOT NULL,
            nome_archivio VARCHAR(120) NOT NULL UNIQUE,
            mime_type VARCHAR(100) NOT NULL,
            dimensione BIGINT NOT NULL,
            sha256 CHAR(64) NOT NULL,
            uploaded_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_allegati_sync_uuid (sync_uuid),
            INDEX idx_benefici_allegati_tenant_attivazione (comitato_id, attivazione_id),
            INDEX idx_benefici_allegati_tenant_pratica (comitato_id, pratica_id),
            INDEX idx_benefici_allegati_tenant_spesa (comitato_id, spesa_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_parametri (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            chiave VARCHAR(60) NOT NULL,
            valore DECIMAL(12,2) NOT NULL,
            data_validita DATE NOT NULL,
            riferimento VARCHAR(255) NULL,
            created_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_parametri_sync_uuid (sync_uuid),
            INDEX idx_benefici_parametri_tenant_chiave (comitato_id, chiave, data_validita)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $pdo->exec("CREATE TABLE IF NOT EXISTS benefici_stati_storico (
            id BIGINT AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NULL,
            pratica_id BIGINT NOT NULL,
            stato_da VARCHAR(30) NULL,
            stato_a VARCHAR(30) NOT NULL,
            motivo VARCHAR(500) NULL,
            user_id INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            sync_uuid CHAR(36) NULL,
            UNIQUE KEY uq_benefici_stati_storico_sync_uuid (sync_uuid),
            INDEX idx_benefici_stati_storico_tenant_pratica (comitato_id, pratica_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        self::seedParametri($pdo);
    }

    /** Seed tetto autonomo giornaliero, solo se assente per il tenant. */
    private static function seedParametri(PDO $pdo): void {
        if (self::isHub() && self::tenantId() === null) return;
        $tenantId = self::tenantId();
        $seed = [
            ['103.30', '2018-02-06', 'D.Lgs 1/2018 art.39 c.5'],
            ['120.55', '2024-02-17', 'Decreto Capo Dipartimento 22/09/2023, GU 40 del 17/02/2024'],
        ];
        foreach ($seed as [$valore, $dataValidita, $riferimento]) {
            if ($tenantId === null) {
                $st = $pdo->prepare("SELECT id FROM benefici_parametri WHERE comitato_id IS NULL AND chiave = 'tetto_autonomo_giornaliero' AND data_validita = ? LIMIT 1");
                $st->execute([$dataValidita]);
            } else {
                $st = $pdo->prepare("SELECT id FROM benefici_parametri WHERE comitato_id = ? AND chiave = 'tetto_autonomo_giornaliero' AND data_validita = ? LIMIT 1");
                $st->execute([$tenantId, $dataValidita]);
            }
            if ($st->fetchColumn()) continue;
            $pdo->prepare('INSERT INTO benefici_parametri (comitato_id, chiave, valore, data_validita, riferimento, created_by, sync_uuid) VALUES (?, ?, ?, ?, ?, NULL, ?)')
                ->execute([$tenantId, 'tetto_autonomo_giornaliero', $valore, $dataValidita, $riferimento, self::uuid()]);
        }
    }

    /**
     * Limiti giornate per un'attivazione.
     * Gruppo formazione (pianificazione, addestramento, formazione,
     * diffusione cultura): 10 continuativi / 30 annui.
     * Soccorso e assistenza: 30/90, estesi a 60/180 con emergenza nazionale
     * dichiarata o estensione autorizzata. Un tipo attivita' sconosciuto
     * viene trattato come soccorso.
     */
    public static function limitiPer(array $attivazione): array {
        $tipo = (string)($attivazione['tipo_attivita'] ?? '');
        if (in_array($tipo, self::TIPI_FORMAZIONE, true)) {
            return ['continuativi' => 10, 'annuali' => 30, 'gruppo' => 'formazione'];
        }
        $esteso = !empty($attivazione['emergenza_nazionale']) || !empty($attivazione['estensione_autorizzata']);
        return $esteso
            ? ['continuativi' => 60, 'annuali' => 180, 'gruppo' => 'soccorso']
            : ['continuativi' => 30, 'annuali' => 90, 'gruppo' => 'soccorso'];
    }

    /**
     * Contatori giornate del volontario nell'anno, per gruppo soccorso e
     * formazione, da presenze attive di attivazioni attive.
     *
     * Le giornate sono date distinte (lo stesso giorno in due attivazioni
     * dello stesso gruppo conta una volta) e i continuativi sono la serie
     * piu' lunga di giorni consecutivi dentro l'anno: una serie a cavallo
     * di fine anno risulta troncata. Il limite mostrato e' il massimo tra
     * le attivazioni del gruppo in cui il volontario ha presenze (con
     * emergenza nazionale presente, 180 annui): e' un indicatore, non una
     * verifica puntuale per singola attivazione, e la UI deve dichiararlo.
     * Livello: 'superato' oltre un limite, 'attenzione' da 80% di un limite.
     */
    public static function contatoriVolontario(PDO $pdo, int $volunteerId, int $anno): array {
        if ($volunteerId <= 0) throw new InvalidArgumentException('Volontario non valido.');
        if ($anno < 2000 || $anno > 2100) throw new InvalidArgumentException('Anno non valido.');
        [$scopeP, $paramsP] = self::scopeSql('p');
        [$scopeA, $paramsA] = self::scopeSql('a');
        $st = $pdo->prepare("SELECT p.data, a.tipo_attivita, a.emergenza_nazionale, a.estensione_autorizzata
            FROM benefici_presenze p
            JOIN benefici_attivazioni a ON a.id = p.attivazione_id
            WHERE p.volunteer_id = ? AND YEAR(p.data) = ?
              AND p.archived_at IS NULL AND a.archived_at IS NULL
              AND $scopeP AND $scopeA
            ORDER BY p.data ASC");
        $st->execute(array_merge([$volunteerId, $anno], $paramsP, $paramsA));

        $gruppi = [
            'soccorso' => ['date' => [], 'limite_annuale' => 90, 'limite_continuativi' => 30],
            'formazione' => ['date' => [], 'limite_annuale' => 30, 'limite_continuativi' => 10],
        ];
        $visti = ['soccorso' => false, 'formazione' => false];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $limiti = self::limitiPer($row);
            $gruppo = $limiti['gruppo'];
            $gruppi[$gruppo]['date'][(string)$row['data']] = true;
            if (!$visti[$gruppo]) {
                $gruppi[$gruppo]['limite_annuale'] = $limiti['annuali'];
                $gruppi[$gruppo]['limite_continuativi'] = $limiti['continuativi'];
                $visti[$gruppo] = true;
            } else {
                $gruppi[$gruppo]['limite_annuale'] = max($gruppi[$gruppo]['limite_annuale'], $limiti['annuali']);
                $gruppi[$gruppo]['limite_continuativi'] = max($gruppi[$gruppo]['limite_continuativi'], $limiti['continuativi']);
            }
        }

        $out = [];
        foreach ($gruppi as $gruppo => $dati) {
            $date = array_keys($dati['date']);
            sort($date);
            $giornate = count($date);
            $maxContinuativi = 0;
            $serie = 0;
            $precedente = null;
            foreach ($date as $giorno) {
                $corrente = DateTimeImmutable::createFromFormat('!Y-m-d', $giorno);
                if ($corrente === false) continue;
                if ($precedente !== null && $precedente->modify('+1 day')->format('Y-m-d') === $giorno) {
                    $serie++;
                } else {
                    $serie = 1;
                }
                $maxContinuativi = max($maxContinuativi, $serie);
                $precedente = $corrente;
            }
            $limiteAnnuale = $dati['limite_annuale'];
            $limiteContinuativi = $dati['limite_continuativi'];
            if ($giornate > $limiteAnnuale || $maxContinuativi > $limiteContinuativi) {
                $livello = 'superato';
            } elseif ($giornate * 100 >= 80 * $limiteAnnuale || $maxContinuativi * 100 >= 80 * $limiteContinuativi) {
                $livello = 'attenzione';
            } else {
                $livello = 'ok';
            }
            $out[$gruppo] = [
                'giornate' => $giornate,
                'max_continuativi' => $maxContinuativi,
                'limite_annuale' => $limiteAnnuale,
                'limite_continuativi' => $limiteContinuativi,
                'livello' => $livello,
            ];
        }
        return $out;
    }

    /**
     * Importa nell'attivazione le giornate marcate benefici di legge
     * nell'evento collegato (event_vol_meals.benefici_legge = 1).
     * Presenze gia' attive restano; presenze archiviate vengono riattivate.
     * Ritorna ['inserite' => nuove + riattivate, 'gia_presenti' => n,
     * 'riattivate' => n]. In Hub evento e volontari devono appartenere al
     * tenant corrente.
     */
    public static function importaPresenzeEvento(PDO $pdo, int $attivazioneId): array {
        if ($attivazioneId <= 0) throw new InvalidArgumentException('Attivazione non valida.');
        [$scope, $params] = self::scopeSql();
        $st = $pdo->prepare("SELECT id, event_id FROM benefici_attivazioni WHERE id = ? AND archived_at IS NULL AND $scope");
        $st->execute(array_merge([$attivazioneId], $params));
        $attivazione = $st->fetch(PDO::FETCH_ASSOC);
        if (!$attivazione) throw new RuntimeException('Attivazione non trovata.');
        $eventId = (int)($attivazione['event_id'] ?? 0);
        if ($eventId <= 0) throw new RuntimeException('Attivazione senza evento collegato: import non possibile.');

        if (self::isHub()) {
            $st = $pdo->prepare('SELECT id FROM events WHERE id = ? AND comitato_id = ?');
            $st->execute([$eventId, self::requireTenantId()]);
        } else {
            $st = $pdo->prepare('SELECT id FROM events WHERE id = ?');
            $st->execute([$eventId]);
        }
        if (!$st->fetchColumn()) throw new RuntimeException('Evento collegato non trovato.');

        $tenantId = self::tenantId();
        if (self::isHub()) {
            $st = $pdo->prepare('SELECT m.volunteer_id, m.day_date
                FROM event_vol_meals m
                JOIN volunteers v ON v.id = m.volunteer_id AND v.comitato_id = ?
                WHERE m.event_id = ? AND m.benefici_legge = 1
                ORDER BY m.day_date ASC, m.volunteer_id ASC');
            $st->execute([$tenantId, $eventId]);
        } else {
            $st = $pdo->prepare('SELECT m.volunteer_id, m.day_date
                FROM event_vol_meals m
                JOIN volunteers v ON v.id = m.volunteer_id
                WHERE m.event_id = ? AND m.benefici_legge = 1
                ORDER BY m.day_date ASC, m.volunteer_id ASC');
            $st->execute([$eventId]);
        }
        $righe = $st->fetchAll(PDO::FETCH_ASSOC);

        $inserite = 0;
        $giaPresenti = 0;
        $riattivate = 0;
        $ownTransaction = !$pdo->inTransaction();
        try {
            if ($ownTransaction) $pdo->beginTransaction();
            $cerca = $pdo->prepare('SELECT id, archived_at FROM benefici_presenze WHERE attivazione_id = ? AND volunteer_id = ? AND data = ?');
            $inserisci = $pdo->prepare("INSERT INTO benefici_presenze (comitato_id, attivazione_id, volunteer_id, data, fonte, created_by, sync_uuid) VALUES (?, ?, ?, ?, 'evento', ?, ?)");
            $riattiva = $pdo->prepare("UPDATE benefici_presenze SET archived_at = NULL, archived_by = NULL, archive_reason = NULL, fonte = 'evento', comitato_id = ?, updated_at = NOW() WHERE id = ?");
            $userId = self::userId() > 0 ? self::userId() : null;
            foreach ($righe as $riga) {
                $volunteerId = (int)$riga['volunteer_id'];
                $data = (string)$riga['day_date'];
                if ($volunteerId <= 0 || !self::isValidDate($data)) continue;
                $cerca->execute([$attivazioneId, $volunteerId, $data]);
                $esistente = $cerca->fetch(PDO::FETCH_ASSOC);
                if ($esistente && $esistente['archived_at'] === null) {
                    $giaPresenti++;
                } elseif ($esistente) {
                    $riattiva->execute([$tenantId, (int)$esistente['id']]);
                    $riattivate++;
                    $inserite++;
                } else {
                    $inserisci->execute([$tenantId, $attivazioneId, $volunteerId, $data, $userId, self::uuid()]);
                    $inserite++;
                }
            }
            if ($ownTransaction) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        User::audit('benefici_presenze_importate', 'benefici_attivazioni', $attivazioneId,
            'Import da evento ' . $eventId . ': inserite ' . $inserite . ' (riattivate ' . $riattivate . '), gia presenti ' . $giaPresenti . '.');
        return ['inserite' => $inserite, 'gia_presenti' => $giaPresenti, 'riattivate' => $riattivate];
    }

    /**
     * Tetto giornaliero rimborso autonomo vigente alla data (default oggi),
     * dai parametri del tenant. Se nessun parametro e' vigente alla data
     * (seed non ancora avvenuto o data anteriore al 2018-02-06) ricade sui
     * valori di seed noti.
     */
    public static function tettoAutonomo(PDO $pdo, ?string $data = null): float {
        $data = $data === null || trim($data) === '' ? date('Y-m-d') : trim($data);
        if (!self::isValidDate($data)) throw new InvalidArgumentException('Data non valida.');
        [$scope, $params] = self::scopeSql();
        $st = $pdo->prepare("SELECT valore FROM benefici_parametri
            WHERE chiave = 'tetto_autonomo_giornaliero' AND data_validita <= ? AND $scope
            ORDER BY data_validita DESC, id DESC LIMIT 1");
        $st->execute(array_merge([$data], $params));
        $valore = $st->fetchColumn();
        if ($valore !== false && $valore !== null) return (float)$valore;
        return $data >= '2024-02-17' ? 120.55 : 103.30;
    }

    /** Scadenza pratica: data_fine attivazione + 2 anni (o data_inizio). */
    public static function scadenzaPratica(array $attivazione): ?string {
        $base = trim((string)($attivazione['data_fine'] ?? ''));
        if ($base === '') $base = trim((string)($attivazione['data_inizio'] ?? ''));
        if (!self::isValidDate($base)) return null;
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $base);
        if ($dt === false) return null;
        $anno = (int)$dt->format('Y') + 2;
        $mese = (int)$dt->format('m');
        $giorno = (int)$dt->format('d');
        // 29 febbraio: due anni dopo non e' bisestile, scadenza 28 febbraio.
        if ($mese === 2 && $giorno === 29 && !checkdate(2, 29, $anno)) $giorno = 28;
        return sprintf('%04d-%02d-%02d', $anno, $mese, $giorno);
    }

    private static function normalizedPath(string $path): string {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') return '';
        $real = realpath($path);
        if ($real !== false) {
            $path = str_replace('\\', '/', $real);
        } else {
            $parent = dirname($path);
            $realParent = realpath($parent);
            if ($realParent !== false) $path = rtrim(str_replace('\\', '/', $realParent), '/') . '/' . basename($path);
        }
        $absolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') continue;
            if ($part === '..') { array_pop($parts); continue; }
            $parts[] = $part;
        }
        return ($absolute ? '/' : '') . implode('/', $parts);
    }

    /**
     * Cartella privata allegati fuori dalla webroot, come Rendicontazione:
     * GEEM geem-benefici-allegati, Hub geemt-benefici-allegati/comitato-N.
     */
    public static function storageDir(): string {
        $dir = self::isHub()
            ? dirname(__DIR__, 3) . '/geemt-benefici-allegati/comitato-' . self::requireTenantId()
            : dirname(__DIR__, 3) . '/geem-benefici-allegati';
        $documentRoot = self::normalizedPath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $normalizedDir = self::normalizedPath($dir);
        if ($documentRoot !== '' && ($normalizedDir === $documentRoot || str_starts_with($normalizedDir . '/', $documentRoot . '/'))) {
            error_log('Benefici di legge: cartella allegati non sicura rispetto a DOCUMENT_ROOT.');
            throw new RuntimeException('Cartella allegati non disponibile.');
        }
        return $dir;
    }

    /**
     * Salva un allegato su una sola entita' padre: $parent con esattamente
     * una chiave tra attivazione_id, pratica_id, spesa_id. Validazione
     * UploadSecurity (PDF/JPG/PNG, max 10 MB), limiti 10 attivi e 50 MB
     * attivi per entita', nome archivio casuale, sha256, audit.
     * Ritorna l'id dell'allegato creato.
     */
    public static function storeAllegato(PDO $pdo, array $parent, array $file): int {
        $parents = [
            'attivazione_id' => 'benefici_attivazioni',
            'pratica_id' => 'benefici_pratiche',
            'spesa_id' => 'benefici_spese',
        ];
        $foreignKey = null;
        $parentId = 0;
        foreach ($parents as $key => $table) {
            $value = (int)($parent[$key] ?? 0);
            if ($value > 0) {
                if ($foreignKey !== null) throw new InvalidArgumentException('Allegato collegabile a una sola entità.');
                $foreignKey = $key;
                $parentId = $value;
            }
        }
        if ($foreignKey === null) throw new InvalidArgumentException('Entità di destinazione allegato mancante.');
        $parentTable = $parents[$foreignKey];
        $tenantId = self::isHub() ? self::requireTenantId() : null;

        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new RuntimeException('Nessun file selezionato.');
        }
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new RuntimeException('Caricamento allegato non riuscito.');
        }

        $dir = self::storageDir();
        $quarantine = null;
        $validated = null;
        try {
            $quarantine = UploadSecurity::quarantine($file, $dir . '/.quarantine', self::MAX_ALLEGATO, ['pdf', 'jpg', 'jpeg', 'png']);
            $validated = UploadSecurity::validate($quarantine, ['pdf', 'jpg', 'png']);
        } catch (Throwable $e) {
            if ($quarantine !== null) UploadSecurity::cleanup([$quarantine]);
            User::audit('upload_rifiutato', 'benefici_allegati', $parentId, 'Allegato benefici ' . $foreignKey . ': ' . $e->getMessage());
            throw new RuntimeException($e->getMessage() . ' Sono ammessi solo PDF, JPG o PNG validi fino a 10 MB.');
        }
        $mime = (string)$validated['mime'];
        $ext = (string)$validated['ext'];
        $size = (int)$validated['size'];
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            UploadSecurity::cleanup([$quarantine, $validated]);
            throw new RuntimeException('Cartella allegati non disponibile.');
        }
        @chmod($dir, 0700);

        $ownTransaction = !$pdo->inTransaction();
        $dest = null;
        try {
            if ($ownTransaction) $pdo->beginTransaction();
            // Lock sul record padre nello scope tenant: limiti coerenti
            // anche con upload concorrenti, nessun leak tra tenant.
            if ($tenantId === null) {
                $lock = $pdo->prepare("SELECT id FROM $parentTable WHERE id = ? AND archived_at IS NULL FOR UPDATE");
                $lock->execute([$parentId]);
            } else {
                $lock = $pdo->prepare("SELECT id FROM $parentTable WHERE id = ? AND comitato_id = ? AND archived_at IS NULL FOR UPDATE");
                $lock->execute([$parentId, $tenantId]);
            }
            if (!$lock->fetchColumn()) throw new RuntimeException('Entità di destinazione allegato non trovata.');
            if ($tenantId === null) {
                $st = $pdo->prepare("SELECT COUNT(*) attivi, COALESCE(SUM(dimensione), 0) totale FROM benefici_allegati WHERE $foreignKey = ? AND archived_at IS NULL");
                $st->execute([$parentId]);
            } else {
                $st = $pdo->prepare("SELECT COUNT(*) attivi, COALESCE(SUM(dimensione), 0) totale FROM benefici_allegati WHERE comitato_id = ? AND $foreignKey = ? AND archived_at IS NULL");
                $st->execute([$tenantId, $parentId]);
            }
            $usage = $st->fetch(PDO::FETCH_ASSOC) ?: ['attivi' => 0, 'totale' => 0];
            if ((int)$usage['attivi'] >= self::MAX_ALLEGATI_ATTIVI) {
                throw new RuntimeException('Limite raggiunto: massimo ' . self::MAX_ALLEGATI_ATTIVI . ' allegati attivi per entità. Archivia un allegato prima di aggiungerne un altro.');
            }
            if ((int)$usage['totale'] + $size > self::MAX_ALLEGATI_RECORD) {
                throw new RuntimeException('Limite raggiunto: massimo 50 MB di allegati attivi per entità. Archivia un allegato prima di aggiungerne un altro.');
            }
            $stored = bin2hex(random_bytes(24)) . '.' . $ext;
            $dest = $dir . '/' . $stored;
            if (!rename((string)$validated['path'], $dest)) throw new RuntimeException('Salvataggio allegato non riuscito.');
            @chmod($dest, 0600);
            $sha256 = hash_file('sha256', $dest);
            if ($sha256 === false) throw new RuntimeException('Salvataggio allegato non riuscito.');
            $pdo->prepare("INSERT INTO benefici_allegati (comitato_id, $foreignKey, nome_originale, nome_archivio, mime_type, dimensione, sha256, uploaded_by, sync_uuid) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([$tenantId, $parentId, (string)$validated['original'], $stored, $mime, $size, $sha256,
                    self::userId() > 0 ? self::userId() : null, self::uuid()]);
            $allegatoId = (int)$pdo->lastInsertId();
            if ($ownTransaction) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            if ($dest !== null && is_file($dest)) @unlink($dest);
            UploadSecurity::cleanup([$quarantine, $validated]);
            User::audit('upload_rifiutato', 'benefici_allegati', $parentId, 'Allegato benefici ' . $foreignKey . ': ' . $e->getMessage());
            throw $e;
        }
        UploadSecurity::cleanup([$quarantine]);
        User::audit('benefici_allegato_caricato', 'benefici_allegati', $allegatoId,
            'Allegato ' . strtoupper($ext) . ' su ' . $foreignKey . '=' . $parentId . ' validato sha256=' . $sha256);
        return $allegatoId;
    }

    /**
     * Percorso su disco di un allegato. In Hub la riga deve appartenere al
     * tenant corrente; il nome archivio e' ridotto a basename.
     */
    public static function allegatoPath(array $row): string {
        $nome = basename((string)($row['nome_archivio'] ?? ''));
        if ($nome === '' || $nome === '.' || $nome === '..') {
            throw new RuntimeException('Allegato non valido.');
        }
        if (self::isHub()) {
            $tenantId = self::requireTenantId();
            if (!isset($row['comitato_id']) || (int)$row['comitato_id'] !== $tenantId) {
                throw new RuntimeException('Allegato non trovato.');
            }
        }
        return self::storageDir() . '/' . $nome;
    }

    /**
     * KPI panoramica nello scope tenant. Volontari e giornate: presenze
     * attive di attivazioni attive nell'anno corrente (giornate = righe
     * presenza, cioe' giornate-volontario). Importi: somma su pratiche non
     * archiviate. Scadenze su pratiche aperte: 'scadute' prima di oggi,
     * scadenze_7/30/90 cumulative da oggi entro 7/30/90 giorni.
     * Gli importi vanno mostrati solo ai manager (decisione UI/dashboard).
     */
    public static function kpi(PDO $pdo): array {
        [$scopeP, $paramsP] = self::scopeSql('p');
        [$scopeA, $paramsA] = self::scopeSql('a');
        $st = $pdo->prepare("SELECT COUNT(DISTINCT p.volunteer_id) volontari, COUNT(*) giornate
            FROM benefici_presenze p
            JOIN benefici_attivazioni a ON a.id = p.attivazione_id
            WHERE YEAR(p.data) = ? AND p.archived_at IS NULL AND a.archived_at IS NULL
              AND $scopeP AND $scopeA");
        $st->execute(array_merge([(int)date('Y')], $paramsP, $paramsA));
        $presenze = $st->fetch(PDO::FETCH_ASSOC) ?: ['volontari' => 0, 'giornate' => 0];

        [$scope, $params] = self::scopeSql();
        $oggi = new DateTimeImmutable('today');
        $d0 = $oggi->format('Y-m-d');
        $d7 = $oggi->modify('+7 days')->format('Y-m-d');
        $d30 = $oggi->modify('+30 days')->format('Y-m-d');
        $d90 = $oggi->modify('+90 days')->format('Y-m-d');
        $aperte = "stato NOT IN ('rimborsata', 'respinta', 'archiviata')";
        $st = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN $aperte THEN 1 ELSE 0 END), 0) pratiche_aperte,
            COALESCE(SUM(COALESCE(importo_richiesto, 0)), 0) importo_richiesto,
            COALESCE(SUM(COALESCE(importo_rimborsato, 0)), 0) importo_rimborsato,
            COALESCE(SUM(CASE WHEN $aperte AND data_scadenza IS NOT NULL AND data_scadenza < ? THEN 1 ELSE 0 END), 0) scadute,
            COALESCE(SUM(CASE WHEN $aperte AND data_scadenza BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) scadenze_7,
            COALESCE(SUM(CASE WHEN $aperte AND data_scadenza BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) scadenze_30,
            COALESCE(SUM(CASE WHEN $aperte AND data_scadenza BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) scadenze_90
            FROM benefici_pratiche
            WHERE archived_at IS NULL AND $scope");
        $st->execute(array_merge([$d0, $d0, $d7, $d0, $d30, $d0, $d90], $params));
        $pratiche = $st->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'volontari' => (int)($presenze['volontari'] ?? 0),
            'giornate' => (int)($presenze['giornate'] ?? 0),
            'pratiche_aperte' => (int)($pratiche['pratiche_aperte'] ?? 0),
            'importo_richiesto' => (float)($pratiche['importo_richiesto'] ?? 0),
            'importo_rimborsato' => (float)($pratiche['importo_rimborsato'] ?? 0),
            'scadenze_90' => (int)($pratiche['scadenze_90'] ?? 0),
            'scadenze_30' => (int)($pratiche['scadenze_30'] ?? 0),
            'scadenze_7' => (int)($pratiche['scadenze_7'] ?? 0),
            'scadute' => (int)($pratiche['scadute'] ?? 0),
        ];
    }

    /** Stati successivi consentiti dallo stato dato (lista codici). */
    public static function transizioniConsentite(string $stato): array {
        return self::TRANSIZIONI[$stato] ?? [];
    }

    public static function transizioneConsentita(string $da, string $a): bool {
        return in_array($a, self::transizioniConsentite($da), true);
    }

    /** Motivo obbligatorio per archiviazione e riapertura da archiviata. */
    public static function richiedeMotivoTransizione(string $da, string $a): bool {
        return $a === 'archiviata' || $da === 'archiviata';
    }

    /**
     * Errori bloccanti per l'attestato nominativo: codice fiscale mancante,
     * datore non indicato per i dipendenti, nessuna giornata registrata
     * nell'attivazione, volontario non in rubrica (o di altro tenant).
     * I dati del volontario vengono riletti da rubrica nello scope tenant
     * quando l'id e' presente. Avvisi non bloccanti: avvisiAttestato().
     */
    public static function completezzaAttestato(PDO $pdo, array $attivazione, array $volunteer): array {
        $errori = [];
        $volunteerId = (int)($volunteer['id'] ?? $volunteer['volunteer_id'] ?? 0);
        if ($volunteerId > 0) {
            if (self::isHub()) {
                $st = $pdo->prepare('SELECT codice_fiscale, tipo_lavoratore, datore_denominazione, partita_iva FROM volunteers WHERE id = ? AND comitato_id = ?');
                $st->execute([$volunteerId, self::requireTenantId()]);
            } else {
                $st = $pdo->prepare('SELECT codice_fiscale, tipo_lavoratore, datore_denominazione, partita_iva FROM volunteers WHERE id = ?');
                $st->execute([$volunteerId]);
            }
            $rubrica = $st->fetch(PDO::FETCH_ASSOC);
            if (!$rubrica) {
                $errori[] = 'Volontario non trovato in rubrica.';
            } else {
                $volunteer = array_merge($volunteer, $rubrica);
            }
        }
        if (trim((string)($volunteer['codice_fiscale'] ?? '')) === '') {
            $errori[] = 'Codice fiscale del volontario mancante in rubrica.';
        }
        $tipoLavoratore = (string)($volunteer['tipo_lavoratore'] ?? '');
        if (in_array($tipoLavoratore, ['dipendente_pubblico', 'dipendente_privato'], true)
            && trim((string)($volunteer['datore_denominazione'] ?? '')) === '') {
            $errori[] = 'Datore di lavoro non indicato in rubrica per il volontario dipendente.';
        }
        $attivazioneId = (int)($attivazione['id'] ?? 0);
        if ($attivazioneId > 0 && $volunteerId > 0) {
            [$scope, $params] = self::scopeSql();
            $st = $pdo->prepare("SELECT COUNT(*) FROM benefici_presenze
                WHERE attivazione_id = ? AND volunteer_id = ? AND archived_at IS NULL AND $scope");
            $st->execute(array_merge([$attivazioneId, $volunteerId], $params));
            if ((int)$st->fetchColumn() === 0) {
                $errori[] = 'Nessuna giornata registrata per il volontario in questa attivazione.';
            }
        }
        return $errori;
    }

    /** Avvisi non bloccanti per l'attestato (dati rubrica da completare). */
    public static function avvisiAttestato(array $volunteer): array {
        $avvisi = [];
        $tipoLavoratore = (string)($volunteer['tipo_lavoratore'] ?? '');
        if ($tipoLavoratore === '' || !isset(self::TIPI_LAVORATORE[$tipoLavoratore])) {
            $avvisi[] = 'Tipo lavoratore non indicato in rubrica.';
        }
        if ($tipoLavoratore === 'autonomo' && trim((string)($volunteer['partita_iva'] ?? '')) === '') {
            $avvisi[] = 'Partita IVA non indicata in rubrica per il volontario autonomo.';
        }
        if (in_array($tipoLavoratore, ['dipendente_pubblico', 'dipendente_privato'], true)
            && trim((string)($volunteer['datore_pec'] ?? '')) === '') {
            $avvisi[] = 'PEC del datore di lavoro non indicata in rubrica.';
        }
        return $avvisi;
    }

    public static function money($value): string {
        return '€ ' . number_format((float)($value ?? 0), 2, ',', '.');
    }

    public static function h($value): string {
        return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
    }

    /** Data ISO (o datetime) in formato d/m/Y; '—' se assente o non valida. */
    public static function dataIt(?string $data): string {
        $data = trim((string)($data ?? ''));
        if ($data === '') return '—';
        $giorno = substr($data, 0, 10);
        if (!self::isValidDate($giorno)) return '—';
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $giorno);
        return $dt === false ? '—' : $dt->format('d/m/Y');
    }

    private static function isValidDate(string $data): bool {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        return $dt !== false && $dt->format('Y-m-d') === $data;
    }
}
