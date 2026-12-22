<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Fase 4 PMA: braccialetti QR, allegati clinici privati, export/import
// controllati e API read-only predisposta. Nessuna connessione esterna:
// webhook sempre disattivati, nessuna credenziale ospedale/AREU/Gaia e
// nessun invio automatico. Il token braccialetto e il token API sono
// conservati solo come hash SHA-256; il valore in chiaro e' mostrato una
// sola volta alla generazione. La ristampa braccialetto e' sostitutiva:
// genera un nuovo token e revoca il precedente, cosi' un PDF o una foto
// del vecchio QR non resta valida.
require_once __DIR__ . '/PmaFase3.php';
require_once __DIR__ . '/UploadSecurity.php';

class PmaFase4
{
    public const STATI_BRACCIALE = ['ATTIVO','REVOCATO','SOSTITUITO','SMARRITO'];
    public const CATEGORIE_ALLEGATO = ['FOTO','ECG','REFERTO','DOCUMENTO','MODULO_CARTACEO','ALTRO'];
    public const SCOPES_API = ['pma:read:aggregate','pma:read:patients','pma:read:clinical','pma:read:fhir'];
    public const FORMATI_EXPORT = ['FHIR','CSV','XML','PDF'];
    public const BASI_EXPORT = ['CURA','HANDOVER','RICHIESTA_PAZIENTE','OBBLIGO','QUALITA_ANONIMA','ALTRO'];
    public const MAX_FILE_BYTES = 10485760;       // 10 MB
    public const MAX_PATIENT_FILES = 20;
    public const MAX_PATIENT_BYTES = 52428800;    // 50 MB attivi
    public const MAX_EVENT_BYTES = 524288000;     // 500 MB attivi
    public const API_RATE_PER_MINUTE = 60;
    private static bool $schemaChecked = false;

    private static function tableExists(PDO $pdo, string $t): bool {
        $s=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $s->execute([$t]); return (int)$s->fetchColumn()>0;
    }
    private static function markerApplied(PDO $pdo): bool {
        if (!self::tableExists($pdo,'pma_schema_migrations')) return false;
        $s=$pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase4_v2'");
        $s->execute(); return (int)$s->fetchColumn()===1;
    }
    public static function ensureSchema(PDO $pdo): void {
        PmaFase3::ensureSchema($pdo);
        if (self::$schemaChecked) return;
        if (self::markerApplied($pdo)) { self::$schemaChecked=true; return; }
        $lock=$pdo->query("SELECT GET_LOCK('pma_fase4_schema',15)")->fetchColumn();
        if ((int)$lock!==1) throw new RuntimeException('Migrazione PMA Fase 4 in corso su altra richiesta.');
        try {
            if (self::markerApplied($pdo)) { self::$schemaChecked=true; return; }
            self::ensureSchemaLocked($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS pma_schema_migrations (
                migration_key VARCHAR(60) PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO pma_schema_migrations (migration_key) VALUES ('pma_fase4_v1'),('pma_fase4_v2')");
            self::$schemaChecked=true;
        } finally { $pdo->query("SELECT RELEASE_LOCK('pma_fase4_schema')"); }
    }
    private static function ensureSchemaLocked(PDO $pdo): void {
        $common="sync_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NOT NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, operatore_ruolo VARCHAR(50) NULL,
            client_request_id CHAR(36) NULL,
            recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP";
        $keys=static function(string $p,string $extra=''):string{
            return "UNIQUE KEY uq_{$p}_uuid (sync_uuid), UNIQUE KEY uq_{$p}_request (client_request_id),
                INDEX idx_{$p}_evento (event_id, recorded_at), INDEX idx_{$p}_tenant (comitato_id,event_id)"
                .($extra!==''?", $extra":'');
        };
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_braccialetti (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            braccialetto_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, codice_pubblico VARCHAR(24) NOT NULL,
            token_hash CHAR(64) NOT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'ATTIVO',
            motivo TEXT NULL, sostituisce_uuid CHAR(36) NULL, stampa_formato VARCHAR(30) NULL,
            ".$keys('pma_brace',"INDEX idx_pma_brace_token (token_hash),
                INDEX idx_pma_brace_uuid (braccialetto_uuid,id),
                INDEX idx_pma_brace_paziente (paziente_id,id),
                INDEX idx_pma_brace_codice (event_id,codice_pubblico)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Append-only history repeats token_hash on state transitions: it
        // must be an index, not unique. Expand/fix migration for the first
        // deployed schema; no data is deleted.
        try {
            $idx=$pdo->query("SELECT INDEX_NAME,NON_UNIQUE FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pma_braccialetti' AND INDEX_NAME IN ('uq_pma_brace_token','idx_pma_brace_token')")->fetchAll(PDO::FETCH_ASSOC);
            $names=array_column($idx,'INDEX_NAME');
            if(in_array('uq_pma_brace_token',$names,true)) $pdo->exec("ALTER TABLE pma_braccialetti DROP INDEX uq_pma_brace_token");
            if(!in_array('idx_pma_brace_token',$names,true)) $pdo->exec("ALTER TABLE pma_braccialetti ADD INDEX idx_pma_brace_token (token_hash)");
        } catch(Throwable $e) { /* schema creation above is authoritative on fresh installs */ }
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_braccialetti_scansioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            braccialetto_uuid CHAR(36) NULL, paziente_id INT NULL,
            codice_pubblico VARCHAR(24) NULL, metodo VARCHAR(20) NOT NULL,
            esito VARCHAR(30) NOT NULL, conferma_triage VARCHAR(4) NULL,
            conferma_area VARCHAR(120) NULL, note TEXT NULL,
            ".$keys('pma_brace_scan',"INDEX idx_pma_brace_scan_paziente (paziente_id,id),
                INDEX idx_pma_brace_scan_brace (braccialetto_uuid,id)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_allegati (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            allegato_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            paziente_id INT NOT NULL, categoria VARCHAR(30) NOT NULL,
            nome_originale VARCHAR(255) NOT NULL, nome_archivio VARCHAR(255) NOT NULL,
            mime VARCHAR(100) NOT NULL, estensione VARCHAR(10) NOT NULL,
            dimensione BIGINT UNSIGNED NOT NULL, sha256 CHAR(64) NOT NULL,
            larghezza INT NULL, altezza INT NULL, clinical_at DATETIME NULL,
            descrizione TEXT NULL, stato VARCHAR(20) NOT NULL DEFAULT 'ATTIVO',
            motivo_archiviazione TEXT NULL,
            ".$keys('pma_all',"INDEX idx_pma_all_uuid (allegato_uuid,id),
                INDEX idx_pma_all_paziente (paziente_id,id),
                INDEX idx_pma_all_hash (sha256)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        // Token API: tabella locale all'app, mai sincronizzata (hash di
        // credenziali e revoche restano nel contesto che li ha emessi).
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_api_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            token_uuid CHAR(36) NOT NULL, comitato_id INT NULL, event_id INT NOT NULL,
            etichetta VARCHAR(120) NOT NULL, token_hash CHAR(64) NOT NULL,
            scopes_json TEXT NOT NULL, expires_at DATETIME NOT NULL,
            revoked_at DATETIME NULL, revoked_by_user_id INT NULL, revoca_motivo TEXT NULL,
            created_by_user_id INT NULL, created_by_nome VARCHAR(150) NULL,
            last_used_at DATETIME NULL, rate_window_start DATETIME NULL, rate_count INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_api_token_uuid (token_uuid), UNIQUE KEY uq_pma_api_token_hash (token_hash),
            INDEX idx_pma_api_token_evento (event_id,expires_at), INDEX idx_pma_api_token_tenant (comitato_id,event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_api_access_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            token_uuid CHAR(36) NULL, comitato_id INT NULL, event_id INT NULL,
            resource VARCHAR(60) NOT NULL, esito VARCHAR(30) NOT NULL,
            ip_hash CHAR(64) NULL, user_agent VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pma_api_log_evento (event_id,created_at), INDEX idx_pma_api_log_token (token_uuid,created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_integrazioni_config (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            config_uuid CHAR(36) NOT NULL, supersedes_uuid CHAR(36) NULL,
            webhook_enabled TINYINT(1) NOT NULL DEFAULT 0,
            export_minimizzato_default TINYINT(1) NOT NULL DEFAULT 1,
            api_enabled TINYINT(1) NOT NULL DEFAULT 1,
            note TEXT NULL,
            ".$keys('pma_int_cfg',"INDEX idx_pma_int_cfg_uuid (config_uuid,id)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_export_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            export_uuid CHAR(36) NOT NULL, paziente_id INT NULL,
            formato VARCHAR(20) NOT NULL, ambito VARCHAR(20) NOT NULL,
            minimizzato TINYINT(1) NOT NULL DEFAULT 1, base_giuridica VARCHAR(40) NOT NULL,
            finalita VARCHAR(500) NOT NULL, conteggi_json TEXT NULL, contenuto_sha256 CHAR(64) NULL,
            ".$keys('pma_exp_log',"INDEX idx_pma_exp_log_uuid (export_uuid,id),
                INDEX idx_pma_exp_log_paziente (paziente_id,id)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_import_log (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common,
            import_uuid CHAR(36) NOT NULL, formato VARCHAR(20) NOT NULL,
            nome_originale VARCHAR(255) NULL, contenuto_sha256 CHAR(64) NOT NULL,
            esito VARCHAR(30) NOT NULL, conteggi_json TEXT NULL, errori_json TEXT NULL,
            applicato TINYINT(1) NOT NULL DEFAULT 0, note TEXT NULL,
            ".$keys('pma_imp_log',"INDEX idx_pma_imp_log_uuid (import_uuid,id)")."
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public static function uuid(): string { return PmaFase0::requestId(); }
    public static function canRead(): bool { return PmaFase0::canClinicalRead(); }
    public static function canWrite(): bool { return PmaFase0::canClinicalWrite(); }
    public static function canManage(): bool { return PmaFase0::isManager(); }
    public static function canManageApiTokens(): bool { return User::isAdmin(); }
    private static function assertRead(): void { if(!self::canRead()) throw new RuntimeException('Accesso clinico PMA negato.'); }
    private static function assertWrite(): void { if(!self::canWrite()) throw new RuntimeException('Scrittura PMA negata per il tuo profilo.'); }
    private static function assertManage(string $what): void { if(!self::canManage()) throw new RuntimeException($what.' riservata a responsabile/admin.'); }
    private static function assertAdminApi(string $what): void { if(!self::canManageApiTokens()) throw new RuntimeException($what.' riservata esclusivamente ad amministratore.'); }
    public static function assertEvent(PDO $pdo,int $eventId,bool $write=false): array {
        self::ensureSchema($pdo);
        $e=PmaFase0::event($pdo,$eventId,$write);
        if(!$e) throw new RuntimeException('Evento PMA non disponibile nel contesto corrente.');
        if(PmaFase0::isHub()) {
            $q=$pdo->prepare("SELECT COALESCE(c.tipo_organizzazione,'CROCE_ROSSA') FROM events e JOIN comitati c ON c.id=e.comitato_id WHERE e.id=? AND e.comitato_id=?");
            $q->execute([$eventId,PmaFase0::tenantId()]);
            if(strtoupper((string)$q->fetchColumn())==='PROTEZIONE_CIVILE') throw new RuntimeException('Modulo PMA non disponibile per il profilo Protezione Civile.');
        }
        return $e;
    }
    private static function operator(): array {
        return ['operatore_user_id'=>isset($_SESSION['user_id'])?(int)$_SESSION['user_id']:null,
            'operatore_nome'=>mb_substr((string)($_SESSION['nome']??'Operatore'),0,150),
            'operatore_ruolo'=>mb_substr((string)($_SESSION['role']??''),0,50)];
    }
    private static function base(int $eventId,?string $requestId): array {
        return array_merge(['sync_uuid'=>self::uuid(),'comitato_id'=>PmaFase0::tenantId(),'event_id'=>$eventId,
            'client_request_id'=>$requestId],self::operator());
    }
    private static function insert(PDO $pdo,string $table,array $row): int {
        $cols=array_keys($row);
        $sql="INSERT INTO `$table` (`".implode('`,`',$cols)."`) VALUES (".implode(',',array_fill(0,count($cols),'?')).")";
        $pdo->prepare($sql)->execute(array_values($row));
        return (int)$pdo->lastInsertId();
    }
    private static function text($v,int $max,string $label,bool $required=false): ?string {
        $s=trim((string)($v??''));
        if($s===''&&$required) throw new RuntimeException($label.' obbligatorio.');
        if(mb_strlen($s)>$max) throw new RuntimeException($label.' troppo lungo.');
        return $s===''?null:$s;
    }
    private static function enum($v,array $allowed,string $label): string {
        $s=strtoupper(trim((string)($v??'')));
        if(!in_array($s,$allowed,true)) throw new RuntimeException($label.' non valido.');
        return $s;
    }
    private static function dateTime($v,string $label,bool $required=false): ?string {
        $s=trim((string)($v??''));
        if($s==='') { if($required) throw new RuntimeException($label.' obbligatoria.'); return null; }
        $s=str_replace('T',' ',$s); if(strlen($s)===16) $s.=':00';
        $d=DateTimeImmutable::createFromFormat('Y-m-d H:i:s',$s);
        if(!$d||$d->format('Y-m-d H:i:s')!==$s) throw new RuntimeException($label.' non valida.');
        return $s;
    }
    private static function patient(PDO $pdo,int $patientId,int $eventId,bool $lock=false): array {
        $p=PmaFase0::patient($pdo,$patientId,$eventId,$lock);
        if(!$p) throw new RuntimeException('Paziente non trovato in questo evento.');
        return $p;
    }
    private static function currentRows(PDO $pdo,string $table,string $uuidCol,int $eventId,?int $patientId=null): array {
        $where='b.event_id=?'; $params=[$eventId];
        if(PmaFase0::isHub()) { $where.=' AND b.comitato_id=?'; $params[]=PmaFase0::tenantId(); }
        if($patientId!==null) { $where.=' AND b.paziente_id=?'; $params[]=$patientId; }
        $sql="SELECT b.* FROM `$table` b JOIN events e ON e.id=b.event_id
            WHERE $where AND b.id=(SELECT MAX(b2.id) FROM `$table` b2 WHERE b2.$uuidCol=b.$uuidCol)
            ORDER BY b.id DESC";
        $s=$pdo->prepare($sql); $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function historyRows(PDO $pdo,string $table,int $eventId,?int $patientId=null,int $limit=200): array {
        $where='b.event_id=?'; $params=[$eventId];
        if(PmaFase0::isHub()) { $where.=' AND b.comitato_id=?'; $params[]=PmaFase0::tenantId(); }
        if($patientId!==null) { $where.=' AND b.paziente_id=?'; $params[]=$patientId; }
        $limit=max(1,min(500,$limit));
        $s=$pdo->prepare("SELECT b.* FROM `$table` b JOIN events e ON e.id=b.event_id WHERE $where ORDER BY b.id DESC LIMIT $limit");
        $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------ braccialetti
    private static function publicCode(): string {
        $alphabet='ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; $out='';
        foreach(str_split(random_bytes(8)) as $ch) $out.=$alphabet[ord($ch)%strlen($alphabet)];
        return 'PMA-B-'.substr($out,0,4).'-'.substr($out,4,4);
    }
    public static function activeBracelet(PDO $pdo,int $eventId,int $patientId): ?array {
        self::assertEvent($pdo,$eventId,false);
        foreach(self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId,$patientId) as $r) {
            if($r['stato']==='ATTIVO') return $r;
        }
        return null;
    }
    public static function bracelets(PDO $pdo,int $eventId,?int $patientId=null,bool $viewer=false): array {
        self::assertEvent($pdo,$eventId,false);
        if($viewer) {
            $rows=self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId,$patientId);
            return ['current'=>array_map(static fn($r)=>['stato'=>$r['stato'],'paziente_id'=>(int)$r['paziente_id']],$rows),'history'=>[]];
        }
        self::assertRead();
        return ['current'=>self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId,$patientId),
            'history'=>self::historyRows($pdo,'pma_braccialetti',$eventId,$patientId)];
    }
    /**
     * Genera un braccialetto nuovo. Se ne esiste uno attivo lo sostituisce
     * (vecchio token revocato). Ritorna token in chiaro UNA volta.
     */
    public static function issueBracelet(PDO $pdo,int $eventId,int $patientId,array $in,?string $requestId): array {
        self::assertWrite(); self::assertEvent($pdo,$eventId,true);
        $motivo=self::text($in['motivo']??null,1000,'Motivo');
        $formato=self::text($in['stampa_formato']??'A4_SINGOLO',30,'Formato stampa');
        $ownTx=!$pdo->inTransaction(); if($ownTx) $pdo->beginTransaction();
        try {
            $patient=self::patient($pdo,$patientId,$eventId,true);
            if(($patient['stato_paziente']??'')==='CHIUSO'&&(!self::canManage()||!$motivo)) {
                throw new RuntimeException('Scheda chiusa: braccialetto solo da responsabile con motivo.');
            }
            if($requestId) {
                $s=$pdo->prepare("SELECT * FROM pma_braccialetti WHERE client_request_id=?");
                $s->execute([$requestId]); $dup=$s->fetch(PDO::FETCH_ASSOC);
                if($dup) throw new RuntimeException('Richiesta braccialetto gia registrata: per sicurezza genera una ristampa sostitutiva.');
            }
            $old=self::activeBracelet($pdo,$eventId,$patientId);
            if($old) {
                $row=array_merge($old,self::base($eventId,null),[
                    'sync_uuid'=>self::uuid(),'supersedes_uuid'=>$old['sync_uuid'],'stato'=>'SOSTITUITO',
                    'motivo'=>$motivo?:'Sostituito da nuova emissione/ristampa','client_request_id'=>null]);
                unset($row['id'],$row['created_at'],$row['recorded_at']);
                self::insert($pdo,'pma_braccialetti',$row);
            }
            $token=rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
            $code=self::publicCode();
            $uuid=self::uuid();
            $row=array_merge(self::base($eventId,$requestId),[
                'braccialetto_uuid'=>$uuid,'supersedes_uuid'=>null,'paziente_id'=>$patientId,
                'codice_pubblico'=>$code,'token_hash'=>hash('sha256',$token),'stato'=>'ATTIVO',
                'motivo'=>$motivo,'sostituisce_uuid'=>$old['braccialetto_uuid']??null,'stampa_formato'=>$formato]);
            $id=self::insert($pdo,'pma_braccialetti',$row);
            if($ownTx) $pdo->commit();
            return ['id'=>$id,'braccialetto_uuid'=>$uuid,'codice_pubblico'=>$code,'token'=>$token,
                'paziente_id'=>$patientId,'codice_pma'=>$patient['codice_pma']??'',
                'triage'=>$patient['codice_triage_attuale']??'','stato_paziente'=>$patient['stato_paziente']??'',
                'sostituito'=>$old?true:false];
        } catch(Throwable $e) { if($ownTx&&$pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function transitionBracelet(PDO $pdo,int $eventId,array $in,?string $requestId): array {
        self::assertWrite(); self::assertEvent($pdo,$eventId,true);
        $uuid=self::text($in['braccialetto_uuid']??null,36,'Braccialetto',true);
        $stato=self::enum($in['stato']??'',['REVOCATO','SMARRITO'],'Stato braccialetto');
        $motivo=self::text($in['motivo']??null,1000,'Motivo',true);
        $ownTx=!$pdo->inTransaction(); if($ownTx) $pdo->beginTransaction();
        try {
            $current=null;
            foreach(self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId) as $r) {
                if($r['braccialetto_uuid']===$uuid) { $current=$r; break; }
            }
            if(!$current) throw new RuntimeException('Braccialetto non trovato in questo evento.');
            self::patient($pdo,(int)$current['paziente_id'],$eventId,true);
            $current=null;
            foreach(self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId) as $r) {
                if($r['braccialetto_uuid']===$uuid) { $current=$r; break; }
            }
            if(!$current) throw new RuntimeException('Braccialetto non trovato in questo evento.');
            if($current['stato']!=='ATTIVO') throw new RuntimeException('Braccialetto gia non attivo.');
            $row=array_merge($current,self::base($eventId,$requestId),[
                'sync_uuid'=>self::uuid(),'supersedes_uuid'=>$current['sync_uuid'],'stato'=>$stato,'motivo'=>$motivo]);
            unset($row['id'],$row['created_at'],$row['recorded_at']);
            $id=self::insert($pdo,'pma_braccialetti',$row);
            if($ownTx) $pdo->commit();
            return ['id'=>$id,'braccialetto_uuid'=>$uuid,'codice_pubblico'=>$current['codice_pubblico'],'stato'=>$stato,'paziente_id'=>(int)$current['paziente_id']];
        } catch(Throwable $e) { if($ownTx&&$pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    private static function braceletByTokenOrCode(PDO $pdo,int $eventId,string $token,string $code): ?array {
        $where='b.event_id=?'; $params=[$eventId];
        if(PmaFase0::isHub()) { $where.=' AND b.comitato_id=?'; $params[]=PmaFase0::tenantId(); }
        if($token!=='') { $where.=' AND b.token_hash=?'; $params[]=hash('sha256',$token); }
        else { $where.=' AND b.codice_pubblico=?'; $params[]=strtoupper($code); }
        $s=$pdo->prepare("SELECT b.* FROM pma_braccialetti b JOIN events e ON e.id=b.event_id
            WHERE $where ORDER BY b.id DESC LIMIT 1");
        $s->execute($params); $r=$s->fetch(PDO::FETCH_ASSOC); return $r?:null;
    }
    /**
     * Risolve scansione/manuale senza aprire automaticamente la scheda:
     * ritorna codice PMA, triage e area/postazione per conferma operatore.
     */
    public static function resolveBracelet(PDO $pdo,int $eventId,array $in,?string $requestId,bool $record=true): array {
        self::assertRead(); self::assertEvent($pdo,$eventId,false);
        $token=trim((string)($in['token']??''));
        $code=strtoupper(trim((string)($in['codice_pubblico']??'')));
        if($token===''&&$code==='') throw new RuntimeException('Token o codice braccialetto obbligatorio.');
        if($token!==''&&!preg_match('/^[A-Za-z0-9_-]{32,80}$/',$token)) throw new RuntimeException('Token braccialetto non valido.');
        if($code!==''&&!preg_match('/^PMA-B-[A-Z0-9]{4}-[A-Z0-9]{4}$/',$code)) throw new RuntimeException('Codice braccialetto non valido.');
        $brace=self::braceletByTokenOrCode($pdo,$eventId,$token,$code);
        $method=$token!==''?strtoupper((string)($in['metodo']??'QR')):'MANUALE';
        if(!in_array($method,['QR','MANUALE','CAMERA'],true)) $method='QR';
        if(!$brace) {
            if($record) self::recordScan($pdo,$eventId,null,null,$code?:null,$method,'NON_TROVATO',$in,$requestId);
            throw new RuntimeException('Braccialetto non trovato in questo evento/tenant.');
        }
        $patient=self::patient($pdo,(int)$brace['paziente_id'],$eventId,false);
        $area=null;$postazione=null;
        try {
            $q=$pdo->prepare("SELECT a.nome AS area_nome,po.codice AS postazione_codice
                FROM pma_pazienti p
                LEFT JOIN pma_aree a ON a.id=p.pma_area_id AND a.event_id=p.event_id
                LEFT JOIN pma_postazioni po ON po.id=p.pma_postazione_id AND po.event_id=p.event_id
                WHERE p.id=? AND p.event_id=?");
            $q->execute([(int)$patient['id'],$eventId]); $loc=$q->fetch(PDO::FETCH_ASSOC)?:[];
            $area=$loc['area_nome']??null; $postazione=$loc['postazione_codice']??null;
        } catch(Throwable $e) {}
        $esito=$brace['stato']==='ATTIVO'?'DA_CONFERMARE':'NON_ATTIVO';
        if($record) self::recordScan($pdo,$eventId,$brace['braccialetto_uuid'],(int)$patient['id'],$brace['codice_pubblico'],$method,$esito,$in,$requestId);
        return ['braccialetto_uuid'=>$brace['braccialetto_uuid'],'codice_pubblico'=>$brace['codice_pubblico'],
            'stato_braccialetto'=>$brace['stato'],'paziente_id'=>(int)$patient['id'],'codice_pma'=>$patient['codice_pma']??'',
            'triage'=>$patient['codice_triage_attuale']??'','stato_paziente'=>$patient['stato_paziente']??'',
            'area'=>$area,'postazione'=>$postazione,'conferma_richiesta'=>true];
    }
    public static function confirmBracelet(PDO $pdo,int $eventId,array $in,?string $requestId): array {
        $r=self::resolveBracelet($pdo,$eventId,$in,null,false);
        if($r['stato_braccialetto']!=='ATTIVO') throw new RuntimeException('Braccialetto non attivo: apertura negata.');
        $triage=strtoupper(trim((string)($in['conferma_triage']??'')));
        if($triage==='') throw new RuntimeException('Conferma triage obbligatoria prima di aprire la scheda.');
        if($triage!==$r['triage']) throw new RuntimeException('Triage di conferma diverso dalla scheda: verifica paziente/braccialetto.');
        $areaIn=trim((string)($in['conferma_area']??''));
        if($areaIn!==''&&strcasecmp($areaIn,(string)($r['area']??''))!==0) throw new RuntimeException('Area di conferma diversa dalla scheda: verifica paziente/braccialetto.');
        self::recordScan($pdo,$eventId,$r['braccialetto_uuid'],$r['paziente_id'],$r['codice_pubblico'],
            strtoupper((string)($in['metodo']??'QR')),'CONFERMATO',$in,$requestId);
        return $r;
    }
    private static function recordScan(PDO $pdo,int $eventId,?string $braceUuid,?int $patientId,?string $code,string $method,string $esito,array $in,?string $requestId): void {
        $row=array_merge(self::base($eventId,$requestId),[
            'braccialetto_uuid'=>$braceUuid,'paziente_id'=>$patientId,'codice_pubblico'=>$code,
            'metodo'=>$method,'esito'=>$esito,
            'conferma_triage'=>self::text($in['conferma_triage']??null,4,'Triage conferma'),
            'conferma_area'=>self::text($in['conferma_area']??null,120,'Area conferma'),
            'note'=>self::text($in['note']??null,1000,'Note')]);
        try { self::insert($pdo,'pma_braccialetti_scansioni',$row); }
        catch(PDOException $e) { if($e->getCode()!=='23000') throw $e; }
    }
    public static function scans(PDO $pdo,int $eventId,?int $patientId=null): array {
        self::assertRead(); self::assertEvent($pdo,$eventId,false);
        return self::historyRows($pdo,'pma_braccialetti_scansioni',$eventId,$patientId,100);
    }

    // ------------------------------------------------------------ allegati
    public static function attachmentDir(?int $tenantId=null): string {
        $home=dirname(__DIR__,3);
        if(PmaFase0::isHub()) {
            $tenant=$tenantId??PmaFase0::tenantId();
            if(!$tenant) throw new RuntimeException('Tenant non selezionato per allegati PMA.');
            return $home.'/geemt-pma-allegati/comitato-'.(int)$tenant;
        }
        return $home.'/geem-pma-allegati';
    }
    private static function quarantineDir(): string {
        $home=dirname(__DIR__,3);
        return $home.'/'.(PmaFase0::isHub()?'geemt':'geem').'-upload-quarantine/pma-fase4';
    }
    public static function attachments(PDO $pdo,int $eventId,?int $patientId=null,bool $viewer=false): array {
        self::assertEvent($pdo,$eventId,false);
        if($viewer) return ['current'=>[],'history'=>[],'quota'=>null];
        self::assertRead();
        $current=self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId,$patientId);
        return ['current'=>$current,'history'=>self::historyRows($pdo,'pma_allegati',$eventId,$patientId),
            'quota'=>self::attachmentQuota($pdo,$eventId,$patientId)];
    }
    public static function attachmentQuota(PDO $pdo,int $eventId,?int $patientId=null): array {
        $rows=self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId,null);
        $eventBytes=0;$patientBytes=0;$patientCount=0;
        foreach($rows as $r) if($r['stato']==='ATTIVO') {
            $eventBytes+=(int)$r['dimensione'];
            if($patientId!==null&&(int)$r['paziente_id']===$patientId) { $patientBytes+=(int)$r['dimensione']; $patientCount++; }
        }
        return ['event_bytes'=>$eventBytes,'event_max'=>self::MAX_EVENT_BYTES,
            'patient_bytes'=>$patientBytes,'patient_max'=>self::MAX_PATIENT_BYTES,
            'patient_count'=>$patientCount,'patient_count_max'=>self::MAX_PATIENT_FILES,
            'file_max'=>self::MAX_FILE_BYTES];
    }
    public static function uploadAttachment(PDO $pdo,int $eventId,array $in,array $file,?string $requestId): array {
        self::assertWrite(); self::assertEvent($pdo,$eventId,true);
        $patientId=(int)($in['paziente_id']??0);
        $categoria=self::enum($in['categoria']??'ALTRO',self::CATEGORIE_ALLEGATO,'Categoria allegato');
        $clinicalAt=self::dateTime($in['clinical_at']??null,'Ora clinica');
        $descrizione=self::text($in['descrizione']??null,2000,'Descrizione');
        $q=null;$validated=null;$finalPath=null;
        try {
            $q=UploadSecurity::quarantine($file,self::quarantineDir(),self::MAX_FILE_BYTES,['jpg','jpeg','png','webp','pdf']);
            $validated=UploadSecurity::validate($q,['jpg','png','webp','pdf'],[
                'min_width'=>20,'min_height'=>20,'max_width'=>12000,'max_height'=>12000,'max_pixels'=>50000000]);
            $ownTx=!$pdo->inTransaction(); if($ownTx) $pdo->beginTransaction();
            try {
                $lockSql='SELECT id FROM events WHERE id=?'; $lockParams=[$eventId];
                if(PmaFase0::isHub()) { $lockSql.=' AND comitato_id=?'; $lockParams[]=PmaFase0::tenantId(); }
                $lock=$pdo->prepare($lockSql.' FOR UPDATE'); $lock->execute($lockParams);
                if(!$lock->fetchColumn()) throw new RuntimeException('Evento PMA non disponibile nel contesto corrente.');
                $patient=self::patient($pdo,$patientId,$eventId,true);
                if(($patient['stato_paziente']??'')==='CHIUSO'&&!self::canManage()) {
                    throw new RuntimeException('Scheda chiusa: allegato solo da responsabile.');
                }
                if($requestId) {
                    $s=$pdo->prepare("SELECT * FROM pma_allegati WHERE client_request_id=?");
                    $s->execute([$requestId]); $dup=$s->fetch(PDO::FETCH_ASSOC);
                    if($dup) {
                        if((int)$dup['event_id']!==$eventId||(int)$dup['paziente_id']!==$patientId||!hash_equals((string)$dup['sha256'],(string)$validated['sha256'])) {
                            throw new RuntimeException('client_request_id gia usato per un altro allegato.');
                        }
                        if($ownTx) $pdo->commit(); return $dup+['duplicato'=>true];
                    }
                }
                $quota=self::attachmentQuota($pdo,$eventId,$patientId);
                if($quota['patient_count']>=self::MAX_PATIENT_FILES) throw new RuntimeException('Quota allegati paziente raggiunta (20 attivi).');
                if($quota['patient_bytes']+(int)$validated['size']>self::MAX_PATIENT_BYTES) throw new RuntimeException('Quota allegati paziente raggiunta (50 MB attivi).');
                if($quota['event_bytes']+(int)$validated['size']>self::MAX_EVENT_BYTES) throw new RuntimeException('Quota allegati evento raggiunta (500 MB attivi).');
                $dir=self::attachmentDir(); UploadSecurity::ensurePrivateDir($dir);
                $ext=$validated['ext'];
                $archiveName=bin2hex(random_bytes(24)).'.'.$ext;
                $finalPath=$dir.'/'.$archiveName;
                if(!rename($validated['path'],$finalPath)) {
                    if(!copy($validated['path'],$finalPath)) throw new RuntimeException('Salvataggio allegato privato non riuscito.');
                    @unlink($validated['path']);
                }
                @chmod($finalPath,0600);
                if(hash_file('sha256',$finalPath)!==$validated['sha256']) throw new RuntimeException('Hash allegato non coerente dopo salvataggio.');
                $uuid=self::uuid();
                $row=array_merge(self::base($eventId,$requestId),[
                    'allegato_uuid'=>$uuid,'supersedes_uuid'=>null,'paziente_id'=>$patientId,
                    'categoria'=>$categoria,'nome_originale'=>mb_substr((string)$validated['original'],0,255),
                    'nome_archivio'=>$archiveName,'mime'=>$validated['mime'],'estensione'=>$ext,
                    'dimensione'=>(int)$validated['size'],'sha256'=>$validated['sha256'],
                    'larghezza'=>$validated['width']??null,'altezza'=>$validated['height']??null,
                    'clinical_at'=>$clinicalAt,'descrizione'=>$descrizione,'stato'=>'ATTIVO','motivo_archiviazione'=>null]);
                $id=self::insert($pdo,'pma_allegati',$row);
                if($ownTx) $pdo->commit();
                return $row+['id'=>$id];
            } catch(Throwable $e) {
                if(isset($ownTx)&&$ownTx&&$pdo->inTransaction()) $pdo->rollBack();
                if($finalPath&&is_file($finalPath)) @unlink($finalPath);
                throw $e;
            }
        } finally {
            $cleanup=[];
            if($q) $cleanup[]=$q;
            if($validated) { $cleanup[]=$validated; if(!empty($validated['quarantine_path'])) $cleanup[]=['path'=>$validated['quarantine_path']]; }
            UploadSecurity::cleanup($cleanup);
        }
    }
    public static function archiveAttachment(PDO $pdo,int $eventId,array $in,?string $requestId): array {
        self::assertManage('Archiviazione allegato clinico'); self::assertWrite(); self::assertEvent($pdo,$eventId,true);
        $uuid=self::text($in['allegato_uuid']??null,36,'Allegato',true);
        $motivo=self::text($in['motivo']??null,1000,'Motivo archiviazione',true);
        $ownTx=!$pdo->inTransaction(); if($ownTx) $pdo->beginTransaction();
        try {
            $current=null;
            foreach(self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId) as $r) {
                if($r['allegato_uuid']===$uuid) { $current=$r; break; }
            }
            if(!$current) throw new RuntimeException('Allegato non trovato in questo evento.');
            self::patient($pdo,(int)$current['paziente_id'],$eventId,true);
            $current=null;
            foreach(self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId) as $r) {
                if($r['allegato_uuid']===$uuid) { $current=$r; break; }
            }
            if(!$current) throw new RuntimeException('Allegato non trovato in questo evento.');
            if($current['stato']!=='ATTIVO') throw new RuntimeException('Allegato gia archiviato.');
            $row=array_merge($current,self::base($eventId,$requestId),[
                'sync_uuid'=>self::uuid(),'supersedes_uuid'=>$current['sync_uuid'],
                'stato'=>'ARCHIVIATO','motivo_archiviazione'=>$motivo]);
            unset($row['id'],$row['created_at'],$row['recorded_at']);
            $id=self::insert($pdo,'pma_allegati',$row);
            if($ownTx) $pdo->commit();
            return ['id'=>$id,'allegato_uuid'=>$uuid,'stato'=>'ARCHIVIATO','paziente_id'=>(int)$current['paziente_id']];
        } catch(Throwable $e) { if($ownTx&&$pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function attachmentForDownload(PDO $pdo,int $eventId,string $uuid): array {
        self::assertRead(); self::assertEvent($pdo,$eventId,false);
        $current=null;
        foreach(self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId) as $r) {
            if($r['allegato_uuid']===$uuid) { $current=$r; break; }
        }
        if(!$current) throw new RuntimeException('Allegato non trovato in questo evento/tenant.');
        if($current['stato']!=='ATTIVO'&&!self::canManage()) throw new RuntimeException('Allegato archiviato: accesso solo responsabile.');
        self::patient($pdo,(int)$current['paziente_id'],$eventId,false);
        $path=self::attachmentDir().'/'.basename((string)$current['nome_archivio']);
        if(!is_file($path)) throw new RuntimeException('File allegato non presente nello storage privato.');
        if(hash_file('sha256',$path)!==$current['sha256']) throw new RuntimeException('Hash allegato non coerente: download bloccato.');
        return $current+['path'=>$path];
    }

    // ------------------------------------------------------------ integrazioni
    public static function integrationConfig(PDO $pdo,int $eventId): array {
        self::assertEvent($pdo,$eventId,false);
        $rows=self::currentRows($pdo,'pma_integrazioni_config','config_uuid',$eventId);
        if($rows) return $rows[0]+['webhook_enabled'=>0];
        return ['webhook_enabled'=>0,'export_minimizzato_default'=>1,'api_enabled'=>1,'note'=>null,'config_uuid'=>null];
    }
    public static function saveIntegrationConfig(PDO $pdo,int $eventId,array $in,?string $requestId): array {
        self::assertManage('Configurazione integrazioni'); self::assertEvent($pdo,$eventId,true);
        // Webhook volutamente non attivabile in Fase 4: nessuna destinazione
        // esterna, nessun SSRF, nessun invio senza accordi formali.
        $ownTx=!$pdo->inTransaction(); if($ownTx) $pdo->beginTransaction();
        try {
            $lockSql='SELECT id FROM events WHERE id=?'; $lockParams=[$eventId];
            if(PmaFase0::isHub()) { $lockSql.=' AND comitato_id=?'; $lockParams[]=PmaFase0::tenantId(); }
            $lock=$pdo->prepare($lockSql.' FOR UPDATE'); $lock->execute($lockParams);
            if(!$lock->fetchColumn()) throw new RuntimeException('Evento PMA non disponibile nel contesto corrente.');
            if($requestId) {
                $dup=$pdo->prepare("SELECT * FROM pma_integrazioni_config WHERE client_request_id=?");
                $dup->execute([$requestId]); $existing=$dup->fetch(PDO::FETCH_ASSOC);
                if($existing) { if($ownTx) $pdo->commit(); return $existing+['webhook_enabled'=>0,'duplicato'=>true]; }
            }
            $old=self::integrationConfig($pdo,$eventId);
            $row=array_merge(self::base($eventId,$requestId),[
                'config_uuid'=>$old['config_uuid']?:self::uuid(),'supersedes_uuid'=>$old['sync_uuid']??null,
                'webhook_enabled'=>0,
                'export_minimizzato_default'=>!empty($in['export_minimizzato_default'])?1:0,
                'api_enabled'=>!empty($in['api_enabled'])?1:0,
                'note'=>self::text($in['note']??null,2000,'Note')]);
            $id=self::insert($pdo,'pma_integrazioni_config',$row);
            if($ownTx) $pdo->commit();
            return $row+['id'=>$id];
        } catch(Throwable $e) { if($ownTx&&$pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function createApiToken(PDO $pdo,int $eventId,array $in): array {
        self::assertAdminApi('Creazione token API'); self::assertEvent($pdo,$eventId,true);
        $cfg=self::integrationConfig($pdo,$eventId);
        if(empty($cfg['api_enabled'])) throw new RuntimeException('API PMA disattivata per questo evento.');
        $label=self::text($in['etichetta']??null,120,'Etichetta token',true);
        $scopes=array_values(array_intersect(self::SCOPES_API,(array)($in['scopes']??[])));
        if(!$scopes) throw new RuntimeException('Seleziona almeno uno scope API.');
        $hours=(int)($in['validita_ore']??24);
        if($hours<1||$hours>720) throw new RuntimeException('Validita token API da 1 a 720 ore.');
        $token='geem_pma_'.rtrim(strtr(base64_encode(random_bytes(32)),'+/','-_'),'=');
        $uuid=self::uuid();
        $expires=(new DateTimeImmutable())->modify('+'.$hours.' hours')->format('Y-m-d H:i:s');
        $pdo->prepare("INSERT INTO pma_api_tokens
            (token_uuid,comitato_id,event_id,etichetta,token_hash,scopes_json,expires_at,created_by_user_id,created_by_nome)
            VALUES (?,?,?,?,?,?,?,?,?)")->execute([$uuid,PmaFase0::tenantId(),$eventId,$label,hash('sha256',$token),
            json_encode($scopes),$expires,isset($_SESSION['user_id'])?(int)$_SESSION['user_id']:null,
            mb_substr((string)($_SESSION['nome']??''),0,150)]);
        return ['token_uuid'=>$uuid,'etichetta'=>$label,'token'=>$token,'scopes'=>$scopes,'expires_at'=>$expires];
    }
    public static function apiTokens(PDO $pdo,int $eventId): array {
        self::assertAdminApi('Elenco token API'); self::assertEvent($pdo,$eventId,false);
        $where='event_id=?';$params=[$eventId];
        if(PmaFase0::isHub()){$where.=' AND comitato_id=?';$params[]=PmaFase0::tenantId();}
        $s=$pdo->prepare("SELECT token_uuid,etichetta,scopes_json,expires_at,revoked_at,last_used_at,created_by_nome,created_at
            FROM pma_api_tokens WHERE $where ORDER BY id DESC");
        $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function revokeApiToken(PDO $pdo,int $eventId,array $in): array {
        self::assertAdminApi('Revoca token API'); self::assertEvent($pdo,$eventId,true);
        $uuid=self::text($in['token_uuid']??null,36,'Token',true);
        $motivo=self::text($in['motivo']??null,1000,'Motivo revoca',true);
        $where='token_uuid=? AND event_id=? AND revoked_at IS NULL';$params=[$uuid,$eventId];
        if(PmaFase0::isHub()){$where.=' AND comitato_id=?';$params[]=PmaFase0::tenantId();}
        $params[] = isset($_SESSION['user_id'])?(int)$_SESSION['user_id']:null;
        // Riordina: i placeholder SET vengono prima del WHERE.
        $setParams=[date('Y-m-d H:i:s'),$motivo,array_pop($params)];
        $s=$pdo->prepare("UPDATE pma_api_tokens SET revoked_at=?,revoca_motivo=?,revoked_by_user_id=? WHERE $where");
        $s->execute(array_merge($setParams,$params));
        if($s->rowCount()!==1) throw new RuntimeException('Token API non trovato o gia revocato.');
        return ['token_uuid'=>$uuid,'revocato'=>true];
    }
    private static function apiLog(PDO $pdo,?array $token,string $resource,string $esito): void {
        try {
            $ip=(string)($_SERVER['REMOTE_ADDR']??'');
            $pdo->prepare("INSERT INTO pma_api_access_log (token_uuid,comitato_id,event_id,resource,esito,ip_hash,user_agent)
                VALUES (?,?,?,?,?,?,?)")->execute([$token['token_uuid']??null,$token['comitato_id']??null,
                isset($token['event_id'])?(int)$token['event_id']:null,mb_substr($resource,0,60),$esito,
                $ip!==''?hash('sha256',$ip):null,mb_substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,255)]);
        } catch(Throwable $e) { error_log('PMA API log: '.$e->getMessage()); }
    }
    public static function authenticateApi(PDO $pdo,string $bearer,string $resource,?string $requiredScope=null): array {
        self::ensureSchema($pdo);
        if(!preg_match('/^geem_pma_[A-Za-z0-9_-]{32,80}$/',$bearer)) {
            self::apiLog($pdo,null,$resource,'TOKEN_NON_VALIDO');
            throw new RuntimeException('Token API non valido.');
        }
        $s=$pdo->prepare("SELECT * FROM pma_api_tokens WHERE token_hash=? LIMIT 1");
        $s->execute([hash('sha256',$bearer)]); $token=$s->fetch(PDO::FETCH_ASSOC);
        if(!$token||$token['revoked_at']||strtotime($token['expires_at'])<time()) {
            self::apiLog($pdo,$token?:null,$resource,'TOKEN_SCADUTO_O_REVOCATO');
            throw new RuntimeException('Token API scaduto, revocato o non valido.');
        }
        $eventId=(int)$token['event_id'];
        // Riverifica evento/PMA/tenant: in Hub il tenant del token deve
        // coincidere con evento e profilo non Protezione Civile. Qui non c'e'
        // sessione tenant, quindi controllo diretto su events/comitati.
        if(PmaFase0::isHub()) {
            $q=$pdo->prepare("SELECT e.*,c.tipo_organizzazione FROM events e JOIN comitati c ON c.id=e.comitato_id
                WHERE e.id=? AND e.comitato_id=? AND COALESCE(e.is_pma_active,0)=1 AND e.archived_at IS NULL");
            $q->execute([$eventId,(int)$token['comitato_id']]); $event=$q->fetch(PDO::FETCH_ASSOC);
            if(!$event||strtoupper((string)($event['tipo_organizzazione']??''))==='PROTEZIONE_CIVILE') {
                self::apiLog($pdo,$token,$resource,'EVENTO_O_TENANT_NEGATO');
                throw new RuntimeException('Evento PMA non disponibile per questo token.');
            }
            // Contesto tenant derivato solo dal token validato, mai da input.
            $_SESSION['comitato_id']=(int)$token['comitato_id'];
            $_SESSION['tipo_organizzazione']=strtoupper((string)($event['tipo_organizzazione']??'CROCE_ROSSA'));
        } else {
            $q=$pdo->prepare("SELECT * FROM events WHERE id=? AND COALESCE(is_pma_active,0)=1 AND archived_at IS NULL");
            $q->execute([$eventId]); $event=$q->fetch(PDO::FETCH_ASSOC);
            if(!$event) { self::apiLog($pdo,$token,$resource,'EVENTO_NEGATO'); throw new RuntimeException('Evento PMA non disponibile per questo token.'); }
        }
        $token['scopes']=json_decode((string)$token['scopes_json'],true)?:[];
        if($requiredScope!==null&&!in_array($requiredScope,$token['scopes'],true)) {
            self::apiLog($pdo,$token,$resource,'SCOPE_NEGATO');
            throw new RuntimeException('Scope API insufficiente: '.$requiredScope);
        }
        $cfgRows=self::currentRows($pdo,'pma_integrazioni_config','config_uuid',$eventId);
        if($cfgRows&&empty($cfgRows[0]['api_enabled'])) {
            self::apiLog($pdo,$token,$resource,'API_DISATTIVATA');
            throw new RuntimeException('API PMA disattivata per questo evento.');
        }
        // Rate limit atomico per token/minuto.
        $pdo->beginTransaction();
        try {
            $s=$pdo->prepare("SELECT rate_window_start,rate_count FROM pma_api_tokens WHERE id=? FOR UPDATE");
            $s->execute([$token['id']]); $rate=$s->fetch(PDO::FETCH_ASSOC);
            $window=$rate['rate_window_start']?strtotime($rate['rate_window_start']):0;
            $nowSql=date('Y-m-d H:i:s');
            if(time()-$window>=60) {
                $pdo->prepare("UPDATE pma_api_tokens SET rate_window_start=?,rate_count=1,last_used_at=? WHERE id=?")->execute([$nowSql,$nowSql,$token['id']]);
            } elseif((int)$rate['rate_count']>=self::API_RATE_PER_MINUTE) {
                $pdo->commit(); self::apiLog($pdo,$token,$resource,'RATE_LIMIT');
                throw new RuntimeException('Rate limit API superato.');
            } else {
                $pdo->prepare("UPDATE pma_api_tokens SET rate_count=rate_count+1,last_used_at=? WHERE id=?")->execute([$nowSql,$token['id']]);
            }
            $pdo->commit();
        } catch(Throwable $e) { if($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        $token['event']=$event;
        self::apiLog($pdo,$token,$resource,'OK');
        return $token;
    }
    public static function requireScope(array $token,string $scope): void {
        if(!in_array($scope,$token['scopes']??[],true)) throw new RuntimeException('Scope API insufficiente: '.$scope);
    }
    private static function patientsForExport(PDO $pdo,int $eventId,?int $patientId): array {
        $where='p.event_id=?';$params=[$eventId];
        if(PmaFase0::isHub()){$where.=' AND e.comitato_id=? AND p.comitato_id=e.comitato_id';$params[]=PmaFase0::tenantId();}
        if($patientId){$where.=' AND p.id=?';$params[]=$patientId;}
        $s=$pdo->prepare("SELECT p.*,a.nome AS area_nome,po.codice AS postazione_codice
            FROM pma_pazienti p JOIN events e ON e.id=p.event_id
            LEFT JOIN pma_aree a ON a.id=p.pma_area_id AND a.event_id=p.event_id
            LEFT JOIN pma_postazioni po ON po.id=p.pma_postazione_id AND po.event_id=p.event_id
            WHERE $where ORDER BY FIELD(p.codice_triage_attuale,'P1','P2','P3','P0'),p.id");
        $s->execute($params); return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function aggregate(PDO $pdo,int $eventId): array {
        $patients=self::patientsForExport($pdo,$eventId,null);
        $byTriage=['P1'=>0,'P2'=>0,'P3'=>0,'P0'=>0];$open=0;$closed=0;
        foreach($patients as $p){ if(isset($byTriage[$p['codice_triage_attuale']])) $byTriage[$p['codice_triage_attuale']]++; if($p['stato_paziente']==='CHIUSO')$closed++;else$open++; }
        $brace=self::currentRows($pdo,'pma_braccialetti','braccialetto_uuid',$eventId);
        $all=self::currentRows($pdo,'pma_allegati','allegato_uuid',$eventId);
        return ['event_id'=>$eventId,'patients_total'=>count($patients),'patients_open'=>$open,'patients_closed'=>$closed,
            'by_triage'=>$byTriage,
            'bracelets_active'=>count(array_filter($brace,static fn($r)=>$r['stato']==='ATTIVO')),
            'attachments_active'=>count(array_filter($all,static fn($r)=>$r['stato']==='ATTIVO')),
            'webhook_enabled'=>false,'generated_at'=>date('c')];
    }
    public static function patientExportRows(PDO $pdo,int $eventId,?int $patientId,bool $clinical,bool $minimized): array {
        $out=[];
        foreach(self::patientsForExport($pdo,$eventId,$patientId) as $p) {
            $row=['codice_pma'=>$p['codice_pma'],'triage_ingresso'=>$p['codice_triage_ingresso'],
                'triage_attuale'=>$p['codice_triage_attuale'],'stato'=>$p['stato_paziente'],
                'ora_ingresso'=>$p['ora_ingresso'],'area'=>$p['area_nome']??null,'postazione'=>$p['postazione_codice']??null,
                'eta_presunta'=>$p['eta_presunta']!==null?(int)$p['eta_presunta']:null,'sesso'=>$p['sesso']];
            if(!$minimized) {
                $row+=['cognome'=>$p['cognome'],'nome'=>$p['nome'],'data_nascita'=>$p['data_nascita'],
                    'codice_fiscale'=>$p['codice_fiscale'],'identita_stato'=>$p['identita_stato']];
            }
            if($clinical) {
                $row+=['allergie'=>$p['allergie'],'patologie_croniche'=>$p['patologie_croniche'],
                    'terapie_corso'=>$p['terapie_corso'],'sintomi'=>$p['sintomi'],'diagnosi'=>$p['diagnosi'],
                    'trattamenti'=>$p['trattamenti'],'peso'=>$p['peso'],'altezza'=>$p['altezza'],
                    'contaminato'=>(bool)$p['is_contaminato'],'decontaminato'=>(bool)$p['is_decontaminato'],
                    'esito'=>$p['esito_uscita'],'destinazione'=>$p['ospedale_destinazione']];
            }
            $out[]=$row;
        }
        return $out;
    }
    private static function fhirId(string $prefix,$id): string { return $prefix.'-'.preg_replace('/[^A-Za-z0-9.-]/','-',(string)$id); }
    private static function isoDateTime($v): ?string {
        if(!$v) return null; $d=strtotime((string)$v); return $d?date('c',$d):null;
    }
    public static function fhirBundle(PDO $pdo,int $eventId,?int $patientId,bool $minimized,bool $includeClinical=true): array {
        $patients=self::patientsForExport($pdo,$eventId,$patientId);
        $entries=[];
        foreach($patients as $p) {
            $pid=self::fhirId('patient',$p['codice_pma']?:$p['id']);
            $patient=['resourceType'=>'Patient','id'=>$pid,'active'=>$p['stato_paziente']!=='CHIUSO',
                'identifier'=>[['system'=>'urn:geem:pma:codice','value'=>(string)$p['codice_pma']]],
                'gender'=>$p['sesso']==='M'?'male':($p['sesso']==='F'?'female':'unknown')];
            if(!$minimized) {
                $patient['name']=[['family'=>(string)$p['cognome'],'given'=>[(string)$p['nome']]]];
                if($p['data_nascita']) $patient['birthDate']=$p['data_nascita'];
                if($p['codice_fiscale']) $patient['identifier'][]=['system'=>'urn:it:codice-fiscale','value'=>$p['codice_fiscale']];
            }
            $entries[]=['fullUrl'=>'Patient/'.$pid,'resource'=>$patient];
            $eid=self::fhirId('encounter',$eventId.'-'.$p['id']);
            $entries[]=['fullUrl'=>'Encounter/'.$eid,'resource'=>[
                'resourceType'=>'Encounter','id'=>$eid,'status'=>$p['stato_paziente']==='CHIUSO'?'finished':'in-progress',
                'class'=>['system'=>'http://terminology.hl7.org/CodeSystem/v3-ActCode','code'=>'EMER','display'=>'emergency'],
                'subject'=>['reference'=>'Patient/'.$pid],
                'period'=>array_filter(['start'=>self::isoDateTime($p['ora_ingresso']),'end'=>self::isoDateTime($p['chiuso_at']??null)]),
                'reasonCode'=>[['text'=>'PMA triage '.($p['codice_triage_attuale']??'')]],
                'location'=>array_values(array_filter([($p['area_nome']??null)?['location'=>['display'=>$p['area_nome'].($p['postazione_codice']?' / '.$p['postazione_codice']:'')]]:null])),
            ]];
            if($includeClinical&&!empty($p['allergie'])) {
                $entries[]=['fullUrl'=>'AllergyIntolerance/'.self::fhirId('allergy',$p['id']),'resource'=>[
                    'resourceType'=>'AllergyIntolerance','id'=>self::fhirId('allergy',$p['id']),
                    'patient'=>['reference'=>'Patient/'.$pid],'code'=>['text'=>(string)$p['allergie']],
                    'clinicalStatus'=>['coding'=>[['system'=>'http://terminology.hl7.org/CodeSystem/allergyintolerance-clinical','code'=>'active']]]]];
            }
            // Observation da ABCDE (solo valori registrati).
            if($includeClinical) try {
                $s=$pdo->prepare("SELECT * FROM pma_abcde WHERE paziente_id=? AND event_id=? ORDER BY id DESC LIMIT 20");
                $s->execute([$p['id'],$eventId]);
                foreach($s->fetchAll(PDO::FETCH_ASSOC) as $a) {
                    $components=[];
                    $map=['b_frequenza_respiratoria'=>['Respiratory rate','/min'],'b_spo2'=>['Oxygen saturation','%'],
                        'c_frequenza_cardiaca'=>['Heart rate','/min'],'c_pa_sistolica'=>['Systolic BP','mmHg'],
                        'c_pa_diastolica'=>['Diastolic BP','mmHg'],'d_gcs_totale'=>['GCS total','{score}'],
                        'd_glicemia'=>['Glucose','mg/dL'],'e_temperatura'=>['Body temperature','Cel']];
                    foreach($map as $field=>$meta) if($a[$field]!==null&&$a[$field]!=='') {
                        $components[]=['code'=>['text'=>$meta[0]],'valueQuantity'=>['value'=>(float)$a[$field],'unit'=>$meta[1]]];
                    }
                    if($components) $entries[]=['fullUrl'=>'Observation/'.self::fhirId('abcde',$a['id']),'resource'=>[
                        'resourceType'=>'Observation','id'=>self::fhirId('abcde',$a['id']),'status'=>'final',
                        'code'=>['text'=>'PMA ABCDE assessment'],'subject'=>['reference'=>'Patient/'.$pid],
                        'encounter'=>['reference'=>'Encounter/'.$eid],
                        'effectiveDateTime'=>self::isoDateTime($a['valutazione_at']),'component'=>$components]];
                }
            } catch(Throwable $e) {}
            if($includeClinical) try {
                $s=$pdo->prepare("SELECT * FROM pma_procedure WHERE paziente_id=? AND event_id=? ORDER BY id DESC LIMIT 50");
                $s->execute([$p['id'],$eventId]);
                foreach($s->fetchAll(PDO::FETCH_ASSOC) as $pr) {
                    $entries[]=['fullUrl'=>'Procedure/'.self::fhirId('procedure',$pr['id']),'resource'=>array_filter([
                        'resourceType'=>'Procedure','id'=>self::fhirId('procedure',$pr['id']),
                        'status'=>strtoupper((string)$pr['esito'])==='ANNULLATA'?'not-done':'completed',
                        'code'=>['text'=>trim((string)$pr['tipo'].' '.(string)($pr['descrizione']??''))],
                        'subject'=>['reference'=>'Patient/'.$pid],'encounter'=>['reference'=>'Encounter/'.$eid],
                        'performedDateTime'=>self::isoDateTime($pr['inizio_at']??$pr['recorded_at']),
                        'note'=>!empty($pr['complicanze'])?[['text'=>'Complicanze: '.$pr['complicanze']]]:null])];
                }
            } catch(Throwable $e) {}
            if($includeClinical) try {
                $s=$pdo->prepare("SELECT sm.*,pr.farmaco,pr.dose_prescritta,pr.via_somministrazione
                    FROM pma_somministrazioni sm
                    JOIN pma_pazienti pp ON pp.id=sm.paziente_id AND pp.event_id=?
                    LEFT JOIN pma_prescrizioni pr ON pr.id=sm.prescrizione_id AND pr.paziente_id=sm.paziente_id
                    WHERE sm.paziente_id=? AND sm.stato='VALIDA' ORDER BY sm.id DESC LIMIT 50");
                $s->execute([$eventId,$p['id']]);
                foreach($s->fetchAll(PDO::FETCH_ASSOC) as $m) {
                    $entries[]=['fullUrl'=>'MedicationAdministration/'.self::fhirId('medadmin',$m['id']),'resource'=>array_filter([
                        'resourceType'=>'MedicationAdministration','id'=>self::fhirId('medadmin',$m['id']),'status'=>'completed',
                        'medicationCodeableConcept'=>['text'=>(string)($m['farmaco']??'Farmaco non specificato')],
                        'subject'=>['reference'=>'Patient/'.$pid],'context'=>['reference'=>'Encounter/'.$eid],
                        'effectiveDateTime'=>self::isoDateTime($m['data_ora_somministrazione']??$m['recorded_at']),
                        'dosage'=>array_filter(['text'=>trim((string)($m['dose_snapshot']??$m['dose_prescritta']??'')),
                            'route'=>!empty($m['via_snapshot']??$m['via_somministrazione'])?['text'=>(string)($m['via_snapshot']??$m['via_somministrazione'])]:null])])];
                }
            } catch(Throwable $e) {}
        }
        return ['resourceType'=>'Bundle','type'=>'collection','timestamp'=>date('c'),
            'meta'=>['tag'=>[['system'=>'urn:geem:pma','code'=>'fase4-export','display'=>'Export predisposto, nessuna trasmissione esterna']]],
            'entry'=>$entries];
    }
    public static function validateFhirBundle($data): array {
        $errors=[];$counts=[];
        if(!is_array($data)) return ['valid'=>false,'errors'=>['JSON non oggetto'],'counts'=>[]];
        if(($data['resourceType']??'')!=='Bundle') $errors[]='resourceType deve essere Bundle';
        if(!in_array($data['type']??'',['collection','document','message','transaction','batch','searchset'],true)) $errors[]='Bundle.type non valido';
        if(!isset($data['entry'])||!is_array($data['entry'])) $errors[]='Bundle.entry mancante';
        $allowed=['Patient','Encounter','Observation','Procedure','MedicationAdministration','AllergyIntolerance','Condition','Organization','Practitioner'];
        foreach((array)($data['entry']??[]) as $i=>$entry) {
            $r=$entry['resource']??null;
            if(!is_array($r)||empty($r['resourceType'])) { $errors[]='entry '.$i.' senza resourceType'; continue; }
            $counts[$r['resourceType']]=($counts[$r['resourceType']]??0)+1;
            if(!in_array($r['resourceType'],$allowed,true)) $errors[]='Risorsa non ammessa in import controllato: '.$r['resourceType'];
            if(empty($r['id'])) $errors[]=$r['resourceType'].' entry '.$i.' senza id';
            if($r['resourceType']==='Patient'&&empty($r['identifier'])&&empty($r['name'])) $errors[]='Patient senza identifier/name';
            if(in_array($r['resourceType'],['Encounter','Observation','Procedure','MedicationAdministration'],true)
                &&empty($r['subject']['reference'])&&empty($r['patient']['reference'])) {
                $errors[]=$r['resourceType'].' senza riferimento paziente';
            }
        }
        $known=[]; $seen=[];
        foreach((array)($data['entry']??[]) as $entry) {
            $r=$entry['resource']??null; if(!is_array($r)||empty($r['resourceType'])||empty($r['id'])) continue;
            $ref=$r['resourceType'].'/'.$r['id'];
            if(isset($seen[$ref])) $errors[]='Risorsa duplicata nel Bundle: '.$ref;
            $seen[$ref]=true; $known[$ref]=true;
            if(!empty($entry['fullUrl'])) $known[(string)$entry['fullUrl']]=true;
        }
        foreach((array)($data['entry']??[]) as $entry) {
            $r=$entry['resource']??null; if(!is_array($r)) continue;
            foreach(['subject','patient','encounter','context'] as $field) {
                $ref=(string)($r[$field]['reference']??'');
                if($ref!==''&&preg_match('#^[A-Za-z]+/[A-Za-z0-9.-]+$#',$ref)&&!isset($known[$ref])) {
                    $errors[]='Riferimento FHIR non presente nel Bundle: '.$ref;
                }
            }
        }
        return ['valid'=>!$errors,'errors'=>array_values(array_unique($errors)),'counts'=>$counts];
    }
    public static function exportData(PDO $pdo,int $eventId,?int $patientId,string $format,bool $minimized): string {
        if($format==='FHIR') return json_encode(self::fhirBundle($pdo,$eventId,$patientId,$minimized),JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
        $rows=self::patientExportRows($pdo,$eventId,$patientId,true,$minimized);
        if($format==='CSV') {
            $out=fopen('php://temp','r+');
            $headers=$rows?array_keys($rows[0]):['codice_pma','triage_attuale','stato'];
            fputcsv($out,$headers,';');
            foreach($rows as $row) {
                $vals=[];
                foreach($headers as $h) {
                    $v=$row[$h]??'';
                    if(is_bool($v)) $v=$v?'1':'0';
                    $v=(string)$v;
                    if($v!==''&&str_contains("=+-@\t\r",$v[0])) $v="'".$v; // anti formula injection
                    $vals[]=$v;
                }
                fputcsv($out,$vals,';');
            }
            rewind($out); return (string)stream_get_contents($out);
        }
        if($format==='XML') {
            $xml=new SimpleXMLElement('<?xml version="1.0" encoding="UTF-8"?><geemPmaExport/>');
            $xml->addAttribute('generatedAt',date('c')); $xml->addAttribute('minimized',$minimized?'1':'0');
            foreach($rows as $row) {
                $node=$xml->addChild('patient');
                foreach($row as $k=>$v) $node->addChild(preg_replace('/[^A-Za-z0-9_]/','_',$k),htmlspecialchars(is_bool($v)?($v?'1':'0'):(string)($v??''),ENT_XML1,'UTF-8'));
            }
            return (string)$xml->asXML();
        }
        throw new RuntimeException('Formato export non supportato da exportData.');
    }
    public static function logExport(PDO $pdo,int $eventId,?int $patientId,string $format,bool $minimized,array $in,string $content,array $counts): array {
        self::assertEvent($pdo,$eventId,false);
        $base=self::enum($in['base_giuridica']??'CURA',self::BASI_EXPORT,'Base giuridica/finalita');
        $finalita=self::text($in['finalita']??null,500,'Finalita export',true);
        $uuid=PmaFase0::validRequestId($in['_export_uuid']??'')?:self::uuid();
        $row=array_merge(self::base($eventId,null),['export_uuid'=>$uuid,'paziente_id'=>$patientId,
            'formato'=>$format,'ambito'=>$patientId?'PAZIENTE':'EVENTO','minimizzato'=>$minimized?1:0,
            'base_giuridica'=>$base,'finalita'=>$finalita,'conteggi_json'=>json_encode($counts),
            'contenuto_sha256'=>hash('sha256',$content)]);
        $id=self::insert($pdo,'pma_export_log',$row);
        return ['id'=>$id,'export_uuid'=>$uuid,'sha256'=>$row['contenuto_sha256']];
    }
    public static function validateImport(PDO $pdo,int $eventId,string $format,string $content,string $originalName,?string $requestId): array {
        self::assertManage('Validazione import'); self::assertEvent($pdo,$eventId,true);
        $format=self::enum($format,['FHIR','CSV','XML'],'Formato import');
        if(strlen($content)>5242880) throw new RuntimeException('Import oltre 5 MB.');
        $errors=[];$counts=[];
        if($format==='FHIR') {
            $data=json_decode($content,true,64);
            if(json_last_error()!==JSON_ERROR_NONE) { $errors[]='JSON non valido'; }
            else { $v=self::validateFhirBundle($data); $errors=$v['errors']; $counts=$v['counts']; }
        } elseif($format==='CSV') {
            $lines=preg_split('/\r\n|\r|\n/',trim($content));
            $counts=['rows'=>max(0,count($lines)-1)];
            if(!$lines||stripos($lines[0],'codice_pma')===false) $errors[]='CSV senza intestazione codice_pma';
            if(count($lines)>10001) $errors[]='CSV oltre 10000 righe';
        } else {
            if(preg_match('/<!DOCTYPE|<!ENTITY/i',$content)) $errors[]='XML con DOCTYPE/ENTITY non ammesso';
            else {
                libxml_use_internal_errors(true);
                $xml=simplexml_load_string($content,'SimpleXMLElement',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
                if($xml===false) $errors[]='XML non valido';
                else $counts=['patients'=>count($xml->patient??[])];
            }
        }
        $uuid=self::uuid(); $esito=$errors?'RESPINTO':'VALIDO_NON_APPLICATO';
        $row=array_merge(self::base($eventId,$requestId),['import_uuid'=>$uuid,'formato'=>$format,
            'nome_originale'=>mb_substr($originalName,0,255),'contenuto_sha256'=>hash('sha256',$content),
            'esito'=>$esito,'conteggi_json'=>json_encode($counts),'errori_json'=>json_encode($errors),
            'applicato'=>0,'note'=>'Validazione predisposta: nessuna scrittura clinica senza accordo formale e mapping approvato.']);
        $id=self::insert($pdo,'pma_import_log',$row);
        return ['id'=>$id,'import_uuid'=>$uuid,'valid'=>!$errors,'errors'=>$errors,'counts'=>$counts,'applied'=>false];
    }
    public static function dashboard(PDO $pdo,int $eventId,bool $viewer=false): array {
        self::assertEvent($pdo,$eventId,false);
        $agg=self::aggregate($pdo,$eventId);
        if($viewer) return ['aggregate'=>$agg,'viewer'=>true];
        self::assertRead();
        return ['aggregate'=>$agg,'viewer'=>false,'config'=>self::integrationConfig($pdo,$eventId),
            'bracelets'=>self::bracelets($pdo,$eventId,null,false),
            'attachments'=>self::attachments($pdo,$eventId,null,false),
            'scans'=>self::scans($pdo,$eventId,null),
            'patients'=>self::patientExportRows($pdo,$eventId,null,false,true),
            'patient_options'=>array_map(static fn($p)=>['id'=>(int)$p['id'],'codice_pma'=>$p['codice_pma'],'codice_triage_attuale'=>$p['codice_triage_attuale'],'stato_paziente'=>$p['stato_paziente']],self::patientsForExport($pdo,$eventId,null)),
            'api_tokens'=>self::canManageApiTokens()?self::apiTokens($pdo,$eventId):[],
            'export_logs'=>self::canManage()?self::historyRows($pdo,'pma_export_log',$eventId,null,50):[],
            'import_logs'=>self::canManage()?self::historyRows($pdo,'pma_import_log',$eventId,null,50):[]];
    }
    public static function patientBundle(PDO $pdo,int $eventId,int $patientId): array {
        self::assertRead(); self::assertEvent($pdo,$eventId,false);
        $p=self::patient($pdo,$patientId,$eventId,false);
        return ['patient'=>$p,'bracelets'=>self::bracelets($pdo,$eventId,$patientId,false),
            'active_bracelet'=>self::activeBracelet($pdo,$eventId,$patientId),
            'attachments'=>self::attachments($pdo,$eventId,$patientId,false),
            'scans'=>self::scans($pdo,$eventId,$patientId)];
    }
}
