<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/UploadSecurity.php';
require_once __DIR__ . '/Tenant.php';

/** Registro unico rendicontazione multitenant: ordinario Area Emergenza e Soccorsi ed eventi, isolato per comitato. */
class Rendicontazione {
    public const CATEGORIE = ['Carburante','Vitto','Alloggio','Materiali di consumo','Attrezzature','Manutenzione mezzi','Manutenzione attrezzature','Trasporti','Formazione','Telecomunicazioni','Utenze e sede','Servizi','Rimborsi volontari','Contributi e rimborsi ricevuti','Donazioni','Altro'];
    public const METODI_PAGAMENTO = ['Contanti','Carta di credito Comitato','Carta di debito Comitato','Carta prepagata Comitato','Bonifico bancario','Addebito SEPA/RID','Assegno','Anticipo volontario','Rimborso a volontario','Buono carburante','Buono pasto','PayPal','Satispay','Pagamento online','Compensazione','Nessun pagamento / donazione in natura','Altro'];
    public const FONTI_COPERTURA = ['Budget Area Emergenza e Soccorsi','Comitato','Protezione Civile comunale','Protezione Civile provinciale','Protezione Civile regionale','Dipartimento Protezione Civile','Comune','Regione','Ente sanitario / 118','Convenzione','Progetto/bando','Donazione','Raccolta fondi','Sponsor','Rimborso atteso','Altro ente','Da definire','Altro'];
    public const TIPI_DOCUMENTO = ['Scontrino fiscale','Fattura','Fattura elettronica','Ricevuta','Ricevuta fiscale','Nota spese','Rimborso spese','DDT','Preventivo','Contratto/convenzione','Verbale','Donazione in natura','Nessun documento','Altro'];
    public const STATI = ['bozza'=>'Bozza','da_approvare'=>'Da approvare','approvata'=>'Approvata','respinta'=>'Respinta','pagata'=>'Pagata','rimborsata'=>'Rimborsata'];
    public const MACROAREE = ['Salute','Inclusione Sociale','Emergenze','Principi e Valori','Cooperazione','Volontari','Organizzazione'];
    public const DONAZIONE_TIPI = ['denaro'=>'Denaro','beni'=>'Beni','servizi'=>'Servizi'];
    public const DONAZIONE_STATI = ['promessa'=>'Promessa','in_attesa'=>'In attesa','consegnata'=>'Consegnata','ricevuta'=>'Ricevuta','rifiutata'=>'Rifiutata','annullata'=>'Annullata'];
    public const DONATORE_TIPI = ['privato'=>'Privato','azienda'=>'Azienda','ente'=>'Ente','fondazione'=>'Fondazione','anonimo'=>'Anonimo','altro'=>'Altro'];
    public const AUTORIZZAZIONI_PUBBLICITA = ['non_richiesta'=>'Non richiesta','autorizzata'=>'Autorizzata','negata'=>'Negata','anonimo'=>'Anonimo'];
    public const MAX_ALLEGATO = 10485760; // 10 MB
    public const MAX_ALLEGATI_ATTIVI = 10;
    public const MAX_ALLEGATI_RECORD = 52428800; // 50 MB attivi per record
    public const BUDGET_DEFAULT = 2000.00;

    public static function ensureTables(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS rendicontazione_movimenti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NOT NULL,
            ambito ENUM('ordinario','evento') NOT NULL DEFAULT 'ordinario',
            event_id INT NULL,
            tipo ENUM('entrata','uscita') NOT NULL,
            data_movimento DATE NOT NULL,
            categoria VARCHAR(80) NOT NULL,
            descrizione VARCHAR(500) NOT NULL,
            importo DECIMAL(12,2) NOT NULL,
            fornitore_beneficiario VARCHAR(255) NULL,
            volontario_anticipante_id INT NULL,
            volontario_anticipante_nome VARCHAR(255) NULL,
            metodo_pagamento VARCHAR(80) NULL,
            tipo_documento VARCHAR(80) NULL,
            riferimento_documento VARCHAR(160) NULL,
            fonte_copertura VARCHAR(160) NULL,
            stato ENUM('bozza','da_approvare','approvata','respinta','pagata','rimborsata') NOT NULL DEFAULT 'bozza',
            note TEXT NULL,
            created_by INT NOT NULL,
            updated_by INT NULL,
            approved_by INT NULL,
            approved_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            INDEX idx_rend_tenant_data (comitato_id, data_movimento),
            INDEX idx_rend_tenant_ambito_evento (comitato_id, ambito, event_id),
            INDEX idx_rend_tenant_stato (comitato_id, stato),
            INDEX idx_rend_tenant_created_by (comitato_id, created_by),
            INDEX idx_rend_tenant_archived (comitato_id, archived_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $col = $pdo->query("SHOW COLUMNS FROM rendicontazione_movimenti LIKE 'tipo_documento'")->fetch(PDO::FETCH_ASSOC);
        if (!$col) $pdo->exec("ALTER TABLE rendicontazione_movimenti ADD COLUMN tipo_documento VARCHAR(80) NULL AFTER metodo_pagamento");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rendicontazione_allegati (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NOT NULL,
            movimento_id BIGINT UNSIGNED NOT NULL,
            nome_originale VARCHAR(255) NOT NULL,
            nome_archivio VARCHAR(120) NOT NULL UNIQUE,
            mime_type VARCHAR(100) NOT NULL,
            dimensione BIGINT UNSIGNED NOT NULL,
            sha256 CHAR(64) NOT NULL,
            uploaded_by INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            INDEX idx_rend_all_tenant_movimento (comitato_id, movimento_id, archived_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rendicontazione_donazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NOT NULL,
            ambito ENUM('ordinario','evento') NOT NULL DEFAULT 'ordinario',
            event_id INT NULL,
            macroarea VARCHAR(80) NOT NULL DEFAULT 'Emergenze',
            tipo ENUM('denaro','beni','servizi') NOT NULL,
            stato ENUM('promessa','in_attesa','consegnata','ricevuta','rifiutata','annullata') NOT NULL DEFAULT 'promessa',
            data_promessa DATE NULL,
            data_ricezione DATE NULL,
            donatore_nome VARCHAR(255) NOT NULL,
            donatore_tipo ENUM('privato','azienda','ente','fondazione','anonimo','altro') NOT NULL DEFAULT 'privato',
            referente VARCHAR(255) NULL,
            email VARCHAR(255) NULL,
            telefono VARCHAR(80) NULL,
            descrizione VARCHAR(1000) NOT NULL,
            quantita DECIMAL(14,3) NULL,
            unita VARCHAR(40) NULL,
            valore_documentato DECIMAL(12,2) NULL,
            valore_stimato DECIMAL(12,2) NULL,
            metodo_pagamento VARCHAR(80) NULL,
            tipo_documento VARCHAR(80) NULL,
            riferimento_documento VARCHAR(160) NULL,
            destinazione_uso VARCHAR(500) NULL,
            ringraziamento_inviato TINYINT(1) NOT NULL DEFAULT 0,
            ringraziamento_data DATE NULL,
            autorizzazione_pubblicita ENUM('non_richiesta','autorizzata','negata','anonimo') NOT NULL DEFAULT 'non_richiesta',
            note TEXT NULL,
            movimento_id BIGINT UNSIGNED NULL UNIQUE,
            created_by INT NOT NULL,
            updated_by INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            INDEX idx_don_tenant_ambito_evento (comitato_id,ambito,event_id),
            INDEX idx_don_tenant_stato (comitato_id,stato),
            INDEX idx_don_tenant_macroarea (comitato_id,macroarea),
            INDEX idx_don_tenant_date (comitato_id,data_promessa,data_ricezione),
            INDEX idx_don_tenant_created_by (comitato_id,created_by),
            INDEX idx_don_tenant_archived (comitato_id,archived_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rendicontazione_donazioni_allegati (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            comitato_id INT NOT NULL,
            donazione_id BIGINT UNSIGNED NOT NULL,
            nome_originale VARCHAR(255) NOT NULL,
            nome_archivio VARCHAR(120) NOT NULL UNIQUE,
            mime_type VARCHAR(100) NOT NULL,
            dimensione BIGINT UNSIGNED NOT NULL,
            sha256 CHAR(64) NOT NULL,
            uploaded_by INT NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            archived_at DATETIME NULL,
            archived_by INT NULL,
            archive_reason VARCHAR(255) NULL,
            INDEX idx_don_all_tenant_donazione (comitato_id,donazione_id,archived_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS rendicontazione_budget (
            comitato_id INT NOT NULL,
            anno SMALLINT UNSIGNED NOT NULL,
            importo DECIMAL(12,2) NOT NULL,
            note VARCHAR(500) NULL,
            updated_by INT NOT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (comitato_id, anno)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        self::ensureTenantColumns($pdo);
    }

    /** Comitato attivo obbligatorio: nessun fallback, in particolare mai il comitato 1. */
    public static function tenantId(): ?int {
        $id = Tenant::getCurrentId();
        return $id !== null && $id > 0 ? $id : null;
    }

    public static function requireTenantId(): int {
        $id = self::tenantId();
        if ($id === null) throw new RuntimeException('Seleziona un comitato per accedere alla rendicontazione.');
        return $id;
    }

    /**
     * Migrazione prudente per eventuali tabelle preesistenti senza tenant:
     * aggiunge colonna/indici senza assegnare righe legacy a un comitato arbitrario.
     * Le query filtrano sempre comitato_id, quindi eventuali righe NULL restano invisibili.
     */
    private static function ensureTenantColumns(PDO $pdo): void {
        $tables = [
            'rendicontazione_movimenti' => 'idx_rend_tenant_data',
            'rendicontazione_allegati' => 'idx_rend_all_tenant_movimento',
            'rendicontazione_donazioni' => 'idx_don_tenant_date',
            'rendicontazione_donazioni_allegati' => 'idx_don_all_tenant_donazione',
            'rendicontazione_budget' => 'idx_rend_budget_tenant_anno',
        ];
        foreach ($tables as $table => $index) {
            $col = $pdo->query("SHOW COLUMNS FROM $table LIKE 'comitato_id'")->fetch(PDO::FETCH_ASSOC);
            if (!$col) {
                $after = $table === 'rendicontazione_budget' ? 'anno' : 'id';
                $pdo->exec("ALTER TABLE $table ADD COLUMN comitato_id INT NULL AFTER $after");
            }
            $idx = $pdo->query("SHOW INDEX FROM $table WHERE Key_name = '$index'")->fetch(PDO::FETCH_ASSOC);
            if (!$idx) {
                $columns = match ($table) {
                    'rendicontazione_movimenti' => 'comitato_id, data_movimento',
                    'rendicontazione_allegati' => 'comitato_id, movimento_id, archived_at',
                    'rendicontazione_donazioni' => 'comitato_id, data_promessa, data_ricezione',
                    'rendicontazione_donazioni_allegati' => 'comitato_id, donazione_id, archived_at',
                    default => 'comitato_id, anno',
                };
                $unique = $table === 'rendicontazione_budget' ? 'UNIQUE ' : '';
                try { $pdo->exec("ALTER TABLE $table ADD {$unique}INDEX $index ($columns)"); }
                catch (Throwable $e) { error_log('GEEM Hub rendicontazione indice tenant non creato su ' . $table . ': ' . $e->getMessage()); }
            }
        }
        // Budget legacy con PK solo anno: passa a PK (comitato_id, anno) solo se
        // tutte le righe hanno già un comitato certo. Nessuna assegnazione arbitraria.
        try {
            $pk = $pdo->query("SHOW INDEX FROM rendicontazione_budget WHERE Key_name='PRIMARY'")->fetchAll(PDO::FETCH_ASSOC);
            $pkCols = array_map(static fn($r) => $r['Column_name'], $pk);
            if ($pkCols === ['anno']) {
                $nulls = (int)$pdo->query('SELECT COUNT(*) FROM rendicontazione_budget WHERE comitato_id IS NULL')->fetchColumn();
                if ($nulls === 0) $pdo->exec('ALTER TABLE rendicontazione_budget DROP PRIMARY KEY, ADD PRIMARY KEY (comitato_id, anno)');
                else error_log('GEEM Hub rendicontazione: budget legacy con comitato_id NULL, PK non modificata.');
            }
        } catch (Throwable $e) {
            error_log('GEEM Hub rendicontazione: migrazione PK budget non riuscita: ' . $e->getMessage());
        }
    }

    public static function budgetForYear(PDO $pdo, int $anno): array {
        $st = $pdo->prepare('SELECT * FROM rendicontazione_budget WHERE comitato_id=? AND anno=?');
        $st->execute([self::requireTenantId(), $anno]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row) return ['anno'=>$anno,'importo'=>(float)$row['importo'],'note'=>$row['note'],'configurato'=>true,'updated_by'=>(int)$row['updated_by'],'updated_at'=>$row['updated_at']];
        $isCurrent = $anno === (int)date('Y');
        return ['anno'=>$anno,'importo'=>$isCurrent ? self::BUDGET_DEFAULT : 0.0,'note'=>$isCurrent ? 'Valore iniziale predefinito, non ancora configurato.' : 'Budget non configurato per questo anno.','configurato'=>false,'updated_by'=>null,'updated_at'=>null];
    }

    public static function budgetSummary(PDO $pdo, int $anno): array {
        $budget = self::budgetForYear($pdo, $anno);
        $st = $pdo->prepare("SELECT
            COALESCE(SUM(CASE WHEN tipo='uscita' AND stato IN ('approvata','pagata','rimborsata') THEN importo ELSE 0 END),0) impegnato,
            COALESCE(SUM(CASE WHEN tipo='uscita' AND stato IN ('pagata','rimborsata') THEN importo ELSE 0 END),0) pagato_rimborsato,
            COALESCE(SUM(CASE WHEN tipo='uscita' AND stato IN ('bozza','da_approvare') THEN importo ELSE 0 END),0) in_attesa,
            COALESCE(SUM(CASE WHEN tipo='entrata' AND stato IN ('approvata','pagata','rimborsata') THEN importo ELSE 0 END),0) entrate,
            COALESCE(SUM(CASE WHEN tipo='uscita' AND ambito='ordinario' AND stato IN ('approvata','pagata','rimborsata') THEN importo ELSE 0 END),0) ordinario_impegnato,
            COALESCE(SUM(CASE WHEN tipo='uscita' AND ambito='evento' AND stato IN ('approvata','pagata','rimborsata') THEN importo ELSE 0 END),0) eventi_impegnato
            FROM rendicontazione_movimenti
            WHERE comitato_id=? AND archived_at IS NULL AND YEAR(data_movimento)=?");
        $st->execute([self::requireTenantId(), $anno]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $disponibile = $budget['importo'] + (float)$row['entrate'];
        $residuo = $disponibile - (float)$row['impegnato'];
        $percentuale = $disponibile > 0 ? ((float)$row['impegnato'] / $disponibile * 100) : ((float)$row['impegnato'] > 0 ? 100.0 : 0.0);
        return $budget + [
            'impegnato'=>(float)$row['impegnato'],
            'pagato_rimborsato'=>(float)$row['pagato_rimborsato'],
            'in_attesa'=>(float)$row['in_attesa'],
            'entrate'=>(float)$row['entrate'],
            'ordinario_impegnato'=>(float)($row['ordinario_impegnato'] ?? 0),
            'eventi_impegnato'=>(float)($row['eventi_impegnato'] ?? 0),
            'disponibile'=>$disponibile,
            'residuo'=>$residuo,
            'percentuale'=>$percentuale,
            'avviso_80'=>$percentuale >= 80 && $percentuale <= 100,
            'superato'=>$percentuale > 100 || $residuo < 0,
        ];
    }

    public static function availableYears(PDO $pdo): array {
        $tenantId = self::requireTenantId();
        $years = [];
        $queries = [
            'SELECT anno FROM rendicontazione_budget WHERE comitato_id=?',
            'SELECT DISTINCT YEAR(data_movimento) anno FROM rendicontazione_movimenti WHERE comitato_id=? AND archived_at IS NULL',
            'SELECT DISTINCT YEAR(COALESCE(data_ricezione,data_promessa)) anno FROM rendicontazione_donazioni WHERE comitato_id=? AND archived_at IS NULL AND COALESCE(data_ricezione,data_promessa) IS NOT NULL',
        ];
        foreach ($queries as $sql) {
            $st = $pdo->prepare($sql); $st->execute([$tenantId]);
            foreach ($st as $row) $years[] = (int)$row['anno'];
        }
        $years = array_values(array_unique(array_filter($years, static fn($y) => $y >= 2000 && $y <= 2100)));
        sort($years);
        return $years;
    }

    public static function isManager(): bool { return User::isManager(); }
    /** Overview aggregata: tutti gli utenti autenticati. */
    public static function canOverview(): bool { return self::userId() > 0 && self::tenantId() !== null; }
    /** Dettagli, inserimenti e modifiche: solo Operatore, Disaster Manager e Amministratore. */
    public static function canAccessDetails(): bool { return User::isManager() || User::isOperator(); }
    /** Compatibilità: canAccess indica accesso ai dettagli/allegati, non la sola overview. */
    public static function canAccess(): bool { return self::canAccessDetails(); }
    /** Sola lettura e ruoli non operativi: overview aggregata senza dettagli né azioni. */
    public static function isOverviewOnly(): bool { return self::canOverview() && !self::canAccessDetails(); }
    /** Solo l'Operatore è limitato ai propri aggregati di dettaglio; overview e Manager vedono totali Area. */
    private static function ownScopeSql(): string {
        return User::isOperator() && !self::isManager() ? ' AND created_by=' . self::userId() : '';
    }
    public static function userId(): int { return (int)($_SESSION['user_id'] ?? 0); }
    public static function canSee(array $m): bool {
        return self::canAccess() && isset($m['comitato_id']) && (int)$m['comitato_id'] === self::tenantId()
            && (self::isManager() || (int)$m['created_by'] === self::userId());
    }
    public static function canEdit(array $m): bool {
        if (!self::canSee($m) || !empty($m['archived_at'])) return false;
        if (self::isManager()) return true;
        return in_array($m['stato'], ['bozza','da_approvare'], true);
    }
    public static function canArchive(array $m): bool { return self::canEdit($m); }
    public static function canSeeDonation(array $d): bool {
        return self::canAccess() && isset($d['comitato_id']) && (int)$d['comitato_id'] === self::tenantId()
            && (self::isManager() || (int)$d['created_by'] === self::userId());
    }
    public static function canEditDonation(array $d): bool {
        if (!self::canSeeDonation($d) || !empty($d['archived_at'])) return false;
        if (self::isManager()) return true;
        return in_array($d['stato'], ['promessa','in_attesa'], true);
    }
    public static function canArchiveDonation(array $d): bool { return self::canEditDonation($d); }
    public static function donationValue(array $d): float {
        if (isset($d['valore_usato']) && $d['valore_usato'] !== null && $d['valore_usato'] !== '') return (float)$d['valore_usato'];
        return (float)($d['valore_documentato'] ?? $d['valore_stimato'] ?? 0);
    }
    public static function donationSummary(PDO $pdo, int $anno): array {
        $own = self::ownScopeSql();
        $sql = "SELECT
          COALESCE(SUM(CASE WHEN tipo='denaro' AND stato='ricevuta' AND YEAR(data_ricezione)=? THEN COALESCE(valore_documentato,valore_stimato,0) ELSE 0 END),0) denaro_ricevuto,
          COALESCE(SUM(CASE WHEN tipo IN ('beni','servizi') AND stato IN ('consegnata','ricevuta') AND YEAR(COALESCE(data_ricezione,data_promessa))=? THEN COALESCE(valore_documentato,valore_stimato,0) ELSE 0 END),0) beni_servizi_ricevuti,
          COALESCE(SUM(CASE WHEN stato IN ('promessa','in_attesa') AND YEAR(COALESCE(data_promessa,data_ricezione))=? THEN COALESCE(valore_documentato,valore_stimato,0) ELSE 0 END),0) promesse_valore,
          SUM(CASE WHEN stato IN ('promessa','in_attesa') AND YEAR(COALESCE(data_promessa,data_ricezione))=? THEN 1 ELSE 0 END) promesse_numero,
          COUNT(DISTINCT CASE WHEN YEAR(COALESCE(data_ricezione,data_promessa))=? AND donatore_tipo<>'anonimo' THEN LOWER(TRIM(donatore_nome)) END) donatori,
          SUM(CASE WHEN YEAR(COALESCE(data_ricezione,data_promessa))=? AND stato NOT IN ('rifiutata','annullata') AND NOT EXISTS (SELECT 1 FROM rendicontazione_donazioni_allegati a WHERE a.comitato_id=rendicontazione_donazioni.comitato_id AND a.donazione_id=rendicontazione_donazioni.id AND a.archived_at IS NULL) THEN 1 ELSE 0 END) senza_giustificativo,
          SUM(CASE WHEN YEAR(COALESCE(data_ricezione,data_promessa))=? AND stato IN ('consegnata','ricevuta') AND ringraziamento_inviato=0 THEN 1 ELSE 0 END) ringraziamenti_da_inviare
          FROM rendicontazione_donazioni WHERE comitato_id=? AND archived_at IS NULL $own";
        $st=$pdo->prepare($sql); $st->execute(array_merge(array_fill(0,7,$anno), [self::requireTenantId()])); $r=$st->fetch(PDO::FETCH_ASSOC) ?: [];
        $denaroRicevuto=(float)($r['denaro_ricevuto']??0);
        $beniServiziRicevuti=(float)($r['beni_servizi_ricevuti']??0);
        $promesseValore=(float)($r['promesse_valore']??0);
        return [
          'denaro_ricevuto'=>$denaroRicevuto,
          'beni_servizi_ricevuti'=>$beniServiziRicevuti,
          'totale_ricevute'=>$denaroRicevuto + $beniServiziRicevuti,
          'promesse_valore'=>$promesseValore,
          'totale_promesse'=>$promesseValore,
          'promesse_numero'=>(int)($r['promesse_numero']??0),
          'donatori'=>(int)($r['donatori']??0),
          'senza_giustificativo'=>(int)($r['senza_giustificativo']??0),
          'ringraziamenti_da_inviare'=>(int)($r['ringraziamenti_da_inviare']??0),
        ];
    }

    /**
     * Dati aggregati per grafici UI/PDF, solo Area Emergenza e Soccorsi.
     * Movimenti: solo stati approvata/pagata/rimborsata. Per Operatore il
     * dettaglio mensile/categorie/ambito è limitato alle proprie registrazioni;
     * overview Sola lettura e Manager vedono aggregati globali Area senza dettagli.
     */
    public static function chartData(PDO $pdo, int $anno): array {
        $budget = self::budgetSummary($pdo, $anno);
        $own = self::ownScopeSql();
        $approved = "comitato_id=" . self::requireTenantId() . " AND archived_at IS NULL AND YEAR(data_movimento)=? AND stato IN ('approvata','pagata','rimborsata')$own";

        $monthly = [];
        for ($m = 1; $m <= 12; $m++) $monthly[$m] = ['mese'=>$m,'uscite'=>0.0,'entrate'=>0.0];
        $st = $pdo->prepare("SELECT MONTH(data_movimento) mese,
            COALESCE(SUM(CASE WHEN tipo='uscita' THEN importo ELSE 0 END),0) uscite,
            COALESCE(SUM(CASE WHEN tipo='entrata' THEN importo ELSE 0 END),0) entrate
            FROM rendicontazione_movimenti WHERE $approved GROUP BY MONTH(data_movimento)");
        $st->execute([$anno]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $m = (int)$row['mese'];
            if (isset($monthly[$m])) $monthly[$m] = ['mese'=>$m,'uscite'=>(float)$row['uscite'],'entrate'=>(float)$row['entrate']];
        }

        $st = $pdo->prepare("SELECT categoria, COALESCE(SUM(importo),0) totale
            FROM rendicontazione_movimenti WHERE $approved AND tipo='uscita'
            GROUP BY categoria ORDER BY totale DESC, categoria ASC");
        $st->execute([$anno]);
        $categoriesAll = array_map(static fn($r) => ['categoria'=>(string)$r['categoria'],'totale'=>(float)$r['totale']], $st->fetchAll(PDO::FETCH_ASSOC));
        $categories = array_slice($categoriesAll, 0, 8);
        if (count($categoriesAll) > 8) {
            $categories[] = ['categoria'=>'Altre categorie','totale'=>array_sum(array_column(array_slice($categoriesAll, 8), 'totale'))];
        }

        if (self::isManager()) {
            $ambito = ['ordinario'=>(float)$budget['ordinario_impegnato'],'evento'=>(float)$budget['eventi_impegnato']];
        } else {
            $st = $pdo->prepare("SELECT ambito, COALESCE(SUM(importo),0) totale
                FROM rendicontazione_movimenti WHERE $approved AND tipo='uscita' GROUP BY ambito");
            $st->execute([$anno]);
            $ambito = ['ordinario'=>0.0,'evento'=>0.0];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) if (isset($ambito[$row['ambito']])) $ambito[$row['ambito']] = (float)$row['totale'];
        }

        return [
            'anno'=>$anno,
            'budget'=>$budget,
            'mensile'=>array_values($monthly),
            'categorie'=>$categories,
            'categorie_totale'=>array_sum(array_column($categoriesAll, 'totale')),
            'ambito'=>$ambito,
            'donazioni'=>self::donationBreakdown($pdo, $anno),
        ];
    }

    /** Ripartizione donazioni per tipo/stato, coerente con donationSummary(). */
    public static function donationBreakdown(PDO $pdo, int $anno): array {
        $own = self::ownScopeSql();
        $value = 'COALESCE(valore_documentato,valore_stimato,0)';
        $sql = "SELECT
          COALESCE(SUM(CASE WHEN tipo='denaro' AND stato='ricevuta' AND YEAR(data_ricezione)=? THEN $value ELSE 0 END),0) denaro_ricevuto,
          COALESCE(SUM(CASE WHEN tipo='beni' AND stato IN ('consegnata','ricevuta') AND YEAR(COALESCE(data_ricezione,data_promessa))=? THEN $value ELSE 0 END),0) beni_ricevuti,
          COALESCE(SUM(CASE WHEN tipo='servizi' AND stato IN ('consegnata','ricevuta') AND YEAR(COALESCE(data_ricezione,data_promessa))=? THEN $value ELSE 0 END),0) servizi_ricevuti,
          COALESCE(SUM(CASE WHEN ((tipo='denaro' AND stato='ricevuta') OR (tipo IN ('beni','servizi') AND stato IN ('consegnata','ricevuta'))) AND YEAR(COALESCE(data_ricezione,data_promessa))=? THEN $value ELSE 0 END),0) ricevute_valore,
          COALESCE(SUM(CASE WHEN stato IN ('promessa','in_attesa') AND YEAR(COALESCE(data_promessa,data_ricezione))=? THEN $value ELSE 0 END),0) promesse_valore,
          SUM(CASE WHEN ((tipo='denaro' AND stato='ricevuta') OR (tipo IN ('beni','servizi') AND stato IN ('consegnata','ricevuta'))) AND YEAR(COALESCE(data_ricezione,data_promessa))=? THEN 1 ELSE 0 END) ricevute_numero,
          SUM(CASE WHEN stato IN ('promessa','in_attesa') AND YEAR(COALESCE(data_promessa,data_ricezione))=? THEN 1 ELSE 0 END) promesse_numero
          FROM rendicontazione_donazioni
          WHERE comitato_id=? AND archived_at IS NULL AND macroarea='Emergenze'$own";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge(array_fill(0, 7, $anno), [self::requireTenantId()]));
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $beni = (float)($r['beni_ricevuti'] ?? 0);
        $servizi = (float)($r['servizi_ricevuti'] ?? 0);
        return [
            'denaro_ricevuto'=>(float)($r['denaro_ricevuto'] ?? 0),
            'beni_ricevuti'=>$beni,
            'servizi_ricevuti'=>$servizi,
            'beni_servizi_ricevuti'=>$beni + $servizi,
            'ricevute_valore'=>(float)($r['ricevute_valore'] ?? 0),
            'totale_ricevute'=>(float)($r['ricevute_valore'] ?? 0),
            'promesse_valore'=>(float)($r['promesse_valore'] ?? 0),
            'totale_promesse'=>(float)($r['promesse_valore'] ?? 0),
            'ricevute_numero'=>(int)($r['ricevute_numero'] ?? 0),
            'promesse_numero'=>(int)($r['promesse_numero'] ?? 0),
        ];
    }

    public static function transitions(array $m): array {
        if (!self::canSee($m) || !empty($m['archived_at'])) return [];
        $manager = self::isManager();
        switch ($m['stato']) {
            case 'bozza': return ['da_approvare'=>'Invia per approvazione'];
            case 'da_approvare':
                $out = ['bozza'=>'Riporta in bozza'];
                if ($manager) $out += ['approvata'=>'Approva','respinta'=>'Respingi'];
                return $out;
            case 'respinta': return ['bozza'=>'Riporta in bozza','da_approvare'=>'Reinvia per approvazione'];
            case 'approvata': return $manager ? ['pagata'=>'Segna pagata','rimborsata'=>'Segna rimborsata','da_approvare'=>'Riporta da approvare'] : [];
            case 'pagata':
            case 'rimborsata': return $manager ? ['approvata'=>'Riapri come approvata'] : [];
        }
        return [];
    }

    public static function validate(PDO $pdo, array $in, bool $isNew, ?array $existing = null): array {
        $errors = [];
        $ambito = ($in['ambito'] ?? 'ordinario') === 'evento' ? 'evento' : 'ordinario';
        $eventId = (int)($in['event_id'] ?? 0);
        if ($ambito === 'evento') {
            if ($eventId <= 0) $errors[] = 'Seleziona l’evento.';
            else {
                $st = $pdo->prepare('SELECT id FROM events WHERE id = ? AND comitato_id = ? AND archived_at IS NULL');
                $st->execute([$eventId, self::requireTenantId()]);
                if (!$st->fetchColumn()) $errors[] = 'Evento non trovato o archiviato.';
            }
        } else $eventId = null;

        $tipo = ($in['tipo'] ?? '') === 'entrata' ? 'entrata' : 'uscita';
        $data = trim((string)($in['data_movimento'] ?? ''));
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        if (!$dt || $dt->format('Y-m-d') !== $data || (int)$dt->format('Y') < 2000 || (int)$dt->format('Y') > 2100) $errors[] = 'Data movimento non valida.';

        $categoria = trim((string)($in['categoria'] ?? ''));
        if (!in_array($categoria, self::CATEGORIE, true) && !($existing && $categoria === trim((string)($existing['categoria'] ?? '')))) $errors[] = 'Categoria non valida.';
        $descrizione = trim((string)($in['descrizione'] ?? ''));
        if ($descrizione === '' || mb_strlen($descrizione) > 500) $errors[] = 'Descrizione obbligatoria, massimo 500 caratteri.';

        $rawImporto = str_replace([' ', "\u{00A0}"], '', trim((string)($in['importo'] ?? '')));
        if (strpos($rawImporto, ',') !== false) $rawImporto = str_replace('.', '', $rawImporto);
        $rawImporto = str_replace(',', '.', $rawImporto);
        if (!is_numeric($rawImporto) || (float)$rawImporto <= 0 || (float)$rawImporto > 9999999999.99) $errors[] = 'Importo deve essere maggiore di zero.';
        $importo = number_format((float)$rawImporto, 2, '.', '');

        $volId = (int)($in['volontario_anticipante_id'] ?? 0);
        $volNome = trim((string)($in['volontario_anticipante_nome'] ?? ''));
        if ($volId > 0) {
            $st = $pdo->prepare('SELECT CONCAT(cognome, " ", nome) FROM volunteers WHERE id = ? AND comitato_id = ? AND archived_at IS NULL');
            $st->execute([$volId, self::requireTenantId()]);
            $found = $st->fetchColumn();
            if (!$found) { $errors[] = 'Volontario anticipante non trovato o archiviato.'; $volId = null; }
            else $volNome = (string)$found;
        } else $volId = null;

        $stato = (string)($in['stato'] ?? 'bozza');
        if (!isset(self::STATI[$stato]) && !($existing && $stato === (string)($existing['stato'] ?? ''))) $errors[] = 'Stato registrazione non valido.';
        if ($isNew && !self::isManager() && !in_array($stato, ['bozza','da_approvare'], true)) {
            $errors[] = 'Un Operatore può creare solo bozze o registrazioni da approvare.';
        }

        $metodoPagamento = trim((string)($in['metodo_pagamento'] ?? ''));
        // Whitelist stretta: un valore fuori elenco è ammesso solo se è
        // esattamente quello legacy già presente sulla registrazione in modifica.
        if ($metodoPagamento !== '' && !in_array($metodoPagamento, self::METODI_PAGAMENTO, true)
            && !($existing && $metodoPagamento === trim((string)($existing['metodo_pagamento'] ?? '')))) $errors[] = 'Metodo di pagamento non valido.';
        $fonteCopertura = trim((string)($in['fonte_copertura'] ?? ''));
        if ($fonteCopertura !== '' && !in_array($fonteCopertura, self::FONTI_COPERTURA, true)
            && !($existing && $fonteCopertura === trim((string)($existing['fonte_copertura'] ?? '')))) $errors[] = 'Fonte di copertura non valida.';
        $tipoDocumento = trim((string)($in['tipo_documento'] ?? ''));
        if ($tipoDocumento === '') $tipoDocumento = 'Nessun documento';
        elseif (!in_array($tipoDocumento, self::TIPI_DOCUMENTO, true)
            && !($existing && $tipoDocumento === trim((string)($existing['tipo_documento'] ?? '')))) $errors[] = 'Tipo documento non valido.';

        $clean = static fn($key, $max) => mb_substr(trim((string)($in[$key] ?? '')), 0, $max) ?: null;
        return [$errors, [
            'ambito'=>$ambito, 'event_id'=>$eventId, 'tipo'=>$tipo, 'data_movimento'=>$data,
            'categoria'=>$categoria, 'descrizione'=>$descrizione, 'importo'=>$importo,
            'fornitore_beneficiario'=>$clean('fornitore_beneficiario',255),
            'volontario_anticipante_id'=>$volId,
            'volontario_anticipante_nome'=>$volNome !== '' ? mb_substr($volNome,0,255) : null,
            'metodo_pagamento'=>$metodoPagamento !== '' ? $metodoPagamento : null,
            'tipo_documento'=>$tipoDocumento,
            'riferimento_documento'=>$clean('riferimento_documento',160),
            'fonte_copertura'=>$fonteCopertura !== '' ? $fonteCopertura : null,
            'stato'=>$stato, 'note'=>$clean('note',5000),
        ]];
    }

    private static function parseOptionalDecimal($raw, string $label, array &$errors, bool $allowZero = true): ?string {
        $raw = str_replace([' ', "\u{00A0}"], '', trim((string)($raw ?? '')));
        if ($raw === '') return null;
        if (strpos($raw, ',') !== false) $raw = str_replace('.', '', $raw);
        $raw = str_replace(',', '.', $raw);
        if (!is_numeric($raw) || (float)$raw < 0 || (!$allowZero && (float)$raw <= 0) || (float)$raw > 9999999999.99) {
            $errors[] = $label . ' non valido.'; return null;
        }
        return number_format((float)$raw, 2, '.', '');
    }
    private static function validDateOrNull($raw, string $label, array &$errors): ?string {
        $raw = trim((string)($raw ?? ''));
        if ($raw === '') return null;
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        if (!$dt || $dt->format('Y-m-d') !== $raw || (int)$dt->format('Y') < 2000 || (int)$dt->format('Y') > 2100) {
            $errors[] = $label . ' non valida.'; return null;
        }
        return $raw;
    }
    public static function validateDonation(PDO $pdo, array $in, bool $isNew, ?array $existing = null): array {
        $errors = [];
        $ambito = ($in['don_ambito'] ?? 'ordinario') === 'evento' ? 'evento' : 'ordinario';
        $eventId = (int)($in['don_event_id'] ?? 0);
        if ($ambito === 'evento') {
            if ($eventId <= 0) $errors[] = 'Seleziona l’evento della donazione.';
            else {
                $st=$pdo->prepare('SELECT id FROM events WHERE id=? AND comitato_id=? AND archived_at IS NULL'); $st->execute([$eventId, self::requireTenantId()]);
                if (!$st->fetchColumn()) $errors[] = 'Evento donazione non trovato o archiviato.';
            }
        } else $eventId = null;
        $macroarea = 'Emergenze'; // Area Emergenza e Soccorsi: valore fisso lato server.
        $tipo = (string)($in['don_tipo'] ?? 'beni');
        if (!isset(self::DONAZIONE_TIPI[$tipo]) && !($existing && $tipo === (string)($existing['tipo'] ?? ''))) $errors[] = 'Tipo donazione non valido.';
        $stato = (string)($in['don_stato'] ?? 'promessa');
        if (!isset(self::DONAZIONE_STATI[$stato]) && !($existing && $stato === (string)($existing['stato'] ?? ''))) $errors[] = 'Stato donazione non valido.';
        if (!self::isManager() && !in_array($stato, ['promessa','in_attesa'], true)) $errors[] = 'Un Operatore può inserire solo donazioni promesse o in attesa; la ricezione viene confermata da Disaster Manager o Amministratore.';
        if ($existing && !self::isManager() && $stato !== $existing['stato'] && !in_array($stato,['promessa','in_attesa'],true)) $errors[] = 'Stato donazione non modificabile con il tuo profilo.';
        $dataPromessa = self::validDateOrNull($in['don_data_promessa'] ?? '', 'Data promessa', $errors);
        $dataRicezione = self::validDateOrNull($in['don_data_ricezione'] ?? '', 'Data ricezione', $errors);
        if (!$dataPromessa && !$dataRicezione) $dataPromessa = date('Y-m-d');
        if (in_array($stato,['consegnata','ricevuta'],true) && !$dataRicezione) $dataRicezione = date('Y-m-d');
        $donatoreTipo = (string)($in['don_donatore_tipo'] ?? 'privato');
        if (!isset(self::DONATORE_TIPI[$donatoreTipo]) && !($existing && $donatoreTipo === (string)($existing['donatore_tipo'] ?? ''))) $errors[] = 'Tipo donatore non valido.';
        $donatoreNome = trim((string)($in['don_donatore_nome'] ?? ''));
        if ($donatoreTipo === 'anonimo' && $donatoreNome === '') $donatoreNome = 'Donatore anonimo';
        if ($donatoreNome === '' || mb_strlen($donatoreNome) > 255) $errors[] = 'Nome donatore obbligatorio, massimo 255 caratteri.';
        $email = trim((string)($in['don_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email referente non valida.';
        $descrizione = trim((string)($in['don_descrizione'] ?? ''));
        if ($descrizione === '' || mb_strlen($descrizione) > 1000) $errors[] = 'Descrizione donazione obbligatoria, massimo 1000 caratteri.';
        $quantita = self::parseOptionalDecimal($in['don_quantita'] ?? '', 'Quantità', $errors);
        if ($quantita !== null) $quantita = number_format((float)$quantita, 3, '.', '');
        $valoreDocumentato = self::parseOptionalDecimal($in['don_valore_documentato'] ?? '', 'Valore documentato', $errors);
        $valoreStimato = $tipo === 'denaro' ? null : self::parseOptionalDecimal($in['don_valore_stimato'] ?? '', 'Valore stimato', $errors);
        $metodo = trim((string)($in['don_metodo_pagamento'] ?? ''));
        if ($tipo !== 'denaro') $metodo = '';
        elseif ($metodo !== '' && !in_array($metodo, self::METODI_PAGAMENTO, true)
            && !($existing && $metodo === trim((string)($existing['metodo_pagamento'] ?? '')))) $errors[] = 'Metodo di pagamento donazione non valido.';
        $tipoDocumento = trim((string)($in['don_tipo_documento'] ?? ''));
        if ($tipoDocumento === '') $tipoDocumento = 'Nessun documento';
        elseif (!in_array($tipoDocumento, self::TIPI_DOCUMENTO, true)
            && !($existing && $tipoDocumento === trim((string)($existing['tipo_documento'] ?? '')))) $errors[] = 'Tipo documento donazione non valido.';
        $ringraziamento = !empty($in['don_ringraziamento_inviato']) ? 1 : 0;
        $ringraziamentoData = self::validDateOrNull($in['don_ringraziamento_data'] ?? '', 'Data ringraziamento', $errors);
        if ($ringraziamento && !$ringraziamentoData) $ringraziamentoData = date('Y-m-d');
        if (!$ringraziamento) $ringraziamentoData = null;
        $autorizzazione = (string)($in['don_autorizzazione_pubblicita'] ?? 'non_richiesta');
        if (!isset(self::AUTORIZZAZIONI_PUBBLICITA[$autorizzazione])
            && !($existing && $autorizzazione === (string)($existing['autorizzazione_pubblicita'] ?? ''))) $errors[] = 'Autorizzazione pubblicità non valida.';
        if ($donatoreTipo === 'anonimo') $autorizzazione = 'anonimo';
        $clean = static fn($key,$max) => mb_substr(trim((string)($in[$key] ?? '')),0,$max) ?: null;
        return [$errors, [
            'ambito'=>$ambito,'event_id'=>$eventId,'macroarea'=>$macroarea,'tipo'=>$tipo,'stato'=>$stato,
            'data_promessa'=>$dataPromessa,'data_ricezione'=>$dataRicezione,
            'donatore_nome'=>mb_substr($donatoreNome,0,255),'donatore_tipo'=>$donatoreTipo,
            'referente'=>$clean('don_referente',255),'email'=>$email !== '' ? mb_substr($email,0,255) : null,
            'telefono'=>$clean('don_telefono',80),'descrizione'=>mb_substr($descrizione,0,1000),
            'quantita'=>$quantita,'unita'=>$clean('don_unita',40),
            'valore_documentato'=>$valoreDocumentato,'valore_stimato'=>$valoreStimato,
            'metodo_pagamento'=>$metodo !== '' ? $metodo : null,'tipo_documento'=>$tipoDocumento,
            'riferimento_documento'=>$clean('don_riferimento_documento',160),
            'destinazione_uso'=>$clean('don_destinazione_uso',500),
            'ringraziamento_inviato'=>$ringraziamento,'ringraziamento_data'=>$ringraziamentoData,
            'autorizzazione_pubblicita'=>$autorizzazione,'note'=>$clean('don_note',5000),
        ]];
    }

    private static function normalizedPath(string $path): string {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '') return '';
        $real = realpath($path);
        if ($real !== false) $path = str_replace('\\', '/', $real);
        else {
            // Se la cartella non esiste ancora, risolvi il genitore reale
            // (inclusi eventuali symlink) e riaggiungi il nome finale.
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

    public static function storageDir(): string {
        // classes/ -> geemt/ -> httpdocs/ -> home abbonamento: fuori dalla webroot,
        // con una sottocartella privata separata per ciascun comitato.
        $dir = dirname(__DIR__, 3) . '/geemt-rendicontazione-allegati/comitato-' . self::requireTenantId();
        $documentRoot = self::normalizedPath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
        $normalizedDir = self::normalizedPath($dir);
        if ($documentRoot !== '' && ($normalizedDir === $documentRoot || str_starts_with($normalizedDir . '/', $documentRoot . '/'))) {
            error_log('GEEM Hub rendicontazione: cartella allegati non sicura rispetto a DOCUMENT_ROOT.');
            throw new RuntimeException('Cartella allegati non disponibile.');
        }
        return $dir;
    }

    private static function storeAttachmentInternal(PDO $pdo, string $parentTable, string $attachmentTable, string $foreignKey, int $parentId, array $file, string $auditAction, string $auditEntity, string $label): void {
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return;
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) throw new RuntimeException('Caricamento allegato non riuscito.');
        $dir = self::storageDir();
        try {
            $quarantine = UploadSecurity::quarantine($file, $dir . '/.quarantine', self::MAX_ALLEGATO, ['pdf','jpg','jpeg','png']);
            $validated = UploadSecurity::validate($quarantine, ['pdf','jpg','png']);
        } catch (Throwable $e) {
            if (isset($quarantine)) UploadSecurity::cleanup([$quarantine]);
            User::audit('upload_rifiutato', $auditEntity, $parentId, 'Allegato rendicontazione: ' . $e->getMessage());
            throw new RuntimeException($e->getMessage() . ' Sono ammessi solo PDF, JPG o PNG validi fino a 10 MB.');
        }
        $mime = $validated['mime']; $ext = $validated['ext']; $size = (int)$validated['size'];
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) throw new RuntimeException('Cartella allegati non disponibile.');
        @chmod(dirname($dir), 0700);
        @chmod($dir, 0700);

        $ownTransaction = !$pdo->inTransaction();
        $dest = null;
        try {
            if ($ownTransaction) $pdo->beginTransaction();
            // Lock sul record padre: limite conteggio/peso coerente anche con upload concorrenti.
            $tenantId = self::requireTenantId();
            $lock = $pdo->prepare("SELECT id FROM $parentTable WHERE id=? AND comitato_id=? FOR UPDATE");
            $lock->execute([$parentId, $tenantId]);
            if (!$lock->fetchColumn()) throw new RuntimeException($label . ' non trovata.');
            $st = $pdo->prepare("SELECT COUNT(*) attivi, COALESCE(SUM(dimensione),0) totale FROM $attachmentTable WHERE comitato_id=? AND $foreignKey=? AND archived_at IS NULL");
            $st->execute([$tenantId, $parentId]);
            $usage = $st->fetch(PDO::FETCH_ASSOC) ?: ['attivi'=>0,'totale'=>0];
            if ((int)$usage['attivi'] >= self::MAX_ALLEGATI_ATTIVI) {
                throw new RuntimeException('Limite raggiunto: massimo ' . self::MAX_ALLEGATI_ATTIVI . ' allegati attivi per record. Archivia un allegato prima di aggiungerne un altro.');
            }
            if ((int)$usage['totale'] + $size > self::MAX_ALLEGATI_RECORD) {
                throw new RuntimeException('Limite raggiunto: massimo 50 MB di allegati attivi per record. Archivia un allegato prima di aggiungerne un altro.');
            }
            $stored = bin2hex(random_bytes(24)) . '.' . $ext;
            $dest = $dir . '/' . $stored;
            if (!rename($validated['path'], $dest)) throw new RuntimeException('Salvataggio allegato non riuscito.');
            @chmod($dest, 0600);
            $original = $validated['original'];
            $pdo->prepare("INSERT INTO $attachmentTable (comitato_id,$foreignKey,nome_originale,nome_archivio,mime_type,dimensione,sha256,uploaded_by) VALUES (?,?,?,?,?,?,?,?)")
                ->execute([$tenantId,$parentId,$original,$stored,$mime,$size,hash_file('sha256',$dest),self::userId()]);
            if ($ownTransaction) $pdo->commit();
        } catch (Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            if ($dest !== null && is_file($dest)) @unlink($dest);
            UploadSecurity::cleanup([$quarantine, $validated]);
            User::audit('upload_rifiutato', $auditEntity, $parentId, 'Allegato rendicontazione: ' . $e->getMessage());
            throw $e;
        }
        UploadSecurity::cleanup([$quarantine]);
        User::audit($auditAction, $auditEntity, $parentId, 'Allegato ' . strtoupper($ext) . ' validato sha256=' . $validated['sha256']);
    }

    public static function storeAttachment(PDO $pdo, int $movimentoId, array $file): void {
        self::storeAttachmentInternal($pdo, 'rendicontazione_movimenti', 'rendicontazione_allegati', 'movimento_id', $movimentoId, $file,
            'rendicontazione_allegato_caricato', 'rendicontazione_movimenti', 'Registrazione');
    }

    public static function storeDonationAttachment(PDO $pdo, int $donazioneId, array $file): void {
        self::storeAttachmentInternal($pdo, 'rendicontazione_donazioni', 'rendicontazione_donazioni_allegati', 'donazione_id', $donazioneId, $file,
            'rendicontazione_donazione_allegato_caricato', 'rendicontazione_donazioni', 'Donazione');
    }

    public static function money($value): string { return '€ ' . number_format((float)$value, 2, ',', '.'); }
}
