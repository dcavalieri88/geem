<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Fase 1 PMA: comando, capacita', aree, postazioni, equipe e code.
require_once __DIR__ . '/PmaFase0.php';

class PmaFase1
{
    public const STATI_PMA = ['PREPARAZIONE','OPERATIVO','SATURO','SOSPESO','CHIUSO'];
    public const TIPI_AREA = ['TRIAGE','ROSSI','GIALLI','VERDI','OSSERVAZIONE','DECONTAMINAZIONE','SALME','EVACUAZIONE','ALTRO'];
    public const STATI_POSTAZIONE = ['LIBERA','OCCUPATA','PULIZIA','FUORI_SERVIZIO'];
    public const FUNZIONI = ['RESPONSABILE','MEDICO','INFERMIERE','SOCCORRITORE','LOGISTICA','SEGRETERIA'];
    public const STATI_EQUIPE = ['PRESENTE','PAUSA','FINE_TURNO','ASSENTE'];
    public const CODE = ['ATTESA_TRIAGE','ATTESA_VALUTAZIONE','IN_TRATTAMENTO','ATTESA_RIVALUTAZIONE','PRONTO_EVACUAZIONE','CHIUSO'];

    private static bool $schemaChecked = false;
    private static function tableExists(PDO $pdo,string $t):bool{$s=$pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");$s->execute([$t]);return (int)$s->fetchColumn()>0;}
    private static function columnExists(PDO $pdo,string $t,string $c):bool{$s=$pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=? AND COLUMN_NAME=?");$s->execute([$t,$c]);return (int)$s->fetchColumn()>0;}
    private static function addColumn(PDO $pdo,string $t,string $c,string $d):void{if(self::tableExists($pdo,$t)&&!self::columnExists($pdo,$t,$c))$pdo->exec("ALTER TABLE `$t` ADD COLUMN `$c` $d");}
    public static function uuid():string{return PmaFase0::requestId();}
    public static function canCommand():bool{return PmaFase0::isManager();}
    public static function canOperate():bool{return PmaFase0::canClinicalWrite();}
    public static function canAggregate():bool{return PmaFase0::canAggregate();}

    public static function ensureSchema(PDO $pdo):void
    {
        PmaFase0::ensureSchema($pdo);
        if(self::$schemaChecked)return;
        if(self::tableExists($pdo,'pma_schema_migrations')){
            $s=$pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase1_v1'");$s->execute();
            if((int)$s->fetchColumn()===1){self::$schemaChecked=true;return;}
        }
        $lock=$pdo->query("SELECT GET_LOCK('pma_fase1_schema',15)")->fetchColumn();
        if((int)$lock!==1)throw new RuntimeException('Migrazione PMA Fase 1 in corso.');
        try{
            if(self::tableExists($pdo,'pma_schema_migrations')){
                $s=$pdo->prepare("SELECT COUNT(*) FROM pma_schema_migrations WHERE migration_key='pma_fase1_v1'");$s->execute();
                if((int)$s->fetchColumn()===1){self::$schemaChecked=true;return;}
            }
            self::ensureSchemaLocked($pdo);
            $pdo->exec("CREATE TABLE IF NOT EXISTS pma_schema_migrations (migration_key VARCHAR(60) PRIMARY KEY,applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $pdo->exec("INSERT IGNORE INTO pma_schema_migrations(migration_key) VALUES('pma_fase1_v1')");
            self::$schemaChecked=true;
        }finally{$pdo->query("SELECT RELEASE_LOCK('pma_fase1_schema')");}
    }

    private static function ensureSchemaLocked(PDO $pdo):void
    {
        $common="sync_uuid CHAR(36) NULL, comitato_id INT NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP";
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_config (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL,
            stato_operativo VARCHAR(30) NOT NULL DEFAULT 'PREPARAZIONE', capacita_totale INT NOT NULL DEFAULT 30,
            responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL,
            sostituto_volunteer_id INT NULL, sostituto_nome VARCHAR(150) NULL,
            apertura_at DATETIME NULL, chiusura_at DATETIME NULL, note_comando TEXT NULL,
            soglia_attesa_min INT NOT NULL DEFAULT 30, soglia_rivalutazione_min INT NOT NULL DEFAULT 15,
            soglia_evacuzione_min INT NOT NULL DEFAULT 30, soglia_fermo_min INT NOT NULL DEFAULT 120,
            client_request_id CHAR(36) NULL,
            UNIQUE KEY uq_pma_config_event(event_id), UNIQUE KEY uq_pma_config_uuid(sync_uuid),
            UNIQUE KEY uq_pma_config_request(client_request_id), INDEX idx_pma_config_tenant(comitato_id,event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_config_history (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL, config_id BIGINT UNSIGNED NULL,
            tipo VARCHAR(40) NOT NULL, payload_json LONGTEXT NULL, autore_user_id INT NULL, autore_nome VARCHAR(150) NULL,
            autore_ruolo VARCHAR(50) NULL, client_request_id CHAR(36) NULL, recorded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pma_cfg_hist_uuid(sync_uuid), UNIQUE KEY uq_pma_cfg_hist_request(client_request_id),
            INDEX idx_pma_cfg_hist_event(event_id,recorded_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_aree (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL,
            codice VARCHAR(40) NOT NULL, nome VARCHAR(100) NOT NULL, tipo VARCHAR(40) NOT NULL,
            capacita INT NOT NULL DEFAULT 0, attiva TINYINT(1) NOT NULL DEFAULT 1, ordinamento INT NOT NULL DEFAULT 0,
            responsabile_volunteer_id INT NULL, responsabile_nome VARCHAR(150) NULL, note VARCHAR(255) NULL,
            client_request_id CHAR(36) NULL,
            UNIQUE KEY uq_pma_aree_uuid(sync_uuid), UNIQUE KEY uq_pma_aree_request(client_request_id),
            UNIQUE KEY uq_pma_aree_event_code(event_id,codice), INDEX idx_pma_aree_event(event_id,attiva,ordinamento)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_postazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL, area_id BIGINT UNSIGNED NOT NULL,
            codice VARCHAR(40) NOT NULL, nome VARCHAR(100) NOT NULL, stato VARCHAR(30) NOT NULL DEFAULT 'LIBERA',
            note VARCHAR(255) NULL, client_request_id CHAR(36) NULL,
            UNIQUE KEY uq_pma_post_uuid(sync_uuid), UNIQUE KEY uq_pma_post_request(client_request_id),
            UNIQUE KEY uq_pma_post_event_code(event_id,codice), INDEX idx_pma_post_area(area_id,stato)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_assegnazioni (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL,
            paziente_id INT NOT NULL, area_id BIGINT UNSIGNED NOT NULL, postazione_id BIGINT UNSIGNED NULL,
            inizio_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, fine_at DATETIME NULL, motivo VARCHAR(255) NULL,
            operatore_user_id INT NULL, operatore_nome VARCHAR(150) NULL, client_request_id CHAR(36) NULL,
            active_paziente_id INT GENERATED ALWAYS AS (CASE WHEN fine_at IS NULL THEN paziente_id ELSE NULL END) STORED,
            active_postazione_id BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN fine_at IS NULL THEN postazione_id ELSE NULL END) STORED,
            UNIQUE KEY uq_pma_ass_uuid(sync_uuid), UNIQUE KEY uq_pma_ass_request(client_request_id),
            UNIQUE KEY uq_pma_ass_active_patient(active_paziente_id), UNIQUE KEY uq_pma_ass_active_post(active_postazione_id),
            INDEX idx_pma_ass_event(event_id,fine_at), INDEX idx_pma_ass_patient(paziente_id,inizio_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS pma_equipe (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, $common, event_id INT NOT NULL,
            volunteer_id INT NOT NULL, volunteer_nome VARCHAR(150) NULL, funzione VARCHAR(40) NOT NULL,
            area_id BIGINT UNSIGNED NULL, turno_inizio DATETIME NULL, turno_fine DATETIME NULL,
            stato VARCHAR(30) NOT NULL DEFAULT 'PRESENTE', note VARCHAR(255) NULL, client_request_id CHAR(36) NULL,
            UNIQUE KEY uq_pma_equipe_uuid(sync_uuid), UNIQUE KEY uq_pma_equipe_request(client_request_id),
            INDEX idx_pma_equipe_event(event_id,stato,funzione), INDEX idx_pma_equipe_vol(volunteer_id,event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        foreach([
            'pma_area_id'=>'BIGINT UNSIGNED NULL','pma_postazione_id'=>'BIGINT UNSIGNED NULL',
            'pma_queue_status'=>"VARCHAR(40) NOT NULL DEFAULT 'ATTESA_VALUTAZIONE'",
            'pma_queue_since'=>'DATETIME NULL','pma_next_reassessment_at'=>'DATETIME NULL',
            'pma_ready_evacuation_at'=>'DATETIME NULL','pma_assigned_volunteer_id'=>'INT NULL',
            'pma_assigned_nome'=>'VARCHAR(150) NULL'
        ] as $c=>$d)self::addColumn($pdo,'pma_pazienti',$c,$d);
        $pdo->exec("UPDATE pma_pazienti SET pma_queue_since=COALESCE(pma_queue_since,ora_ingresso,NOW()),
            pma_queue_status=CASE WHEN stato_paziente='CHIUSO' THEN 'CHIUSO' WHEN stato_paziente='PRONTO_USCITA' THEN 'PRONTO_EVACUAZIONE'
            WHEN stato_paziente='IN_ATTESA' THEN 'ATTESA_VALUTAZIONE' ELSE 'IN_TRATTAMENTO' END
            WHERE pma_queue_since IS NULL");
        if(PmaFase0::isHub()){
            foreach(['pma_config','pma_config_history','pma_aree','pma_postazioni','pma_assegnazioni','pma_equipe'] as $t){
                $pdo->exec("UPDATE `$t` x JOIN events e ON e.id=x.event_id SET x.comitato_id=e.comitato_id WHERE x.comitato_id IS NULL OR x.comitato_id<>e.comitato_id");
            }
        }
    }

    private static function tenantWhere(string $alias='x'):array{
        if(!PmaFase0::isHub())return['1=1',[]];
        return["$alias.comitato_id=?",[PmaFase0::tenantId()]];
    }
    public static function config(PDO $pdo,int $eventId,bool $forUpdate=false):?array{
        [$w,$p]=self::tenantWhere('c');$sql="SELECT c.* FROM pma_config c JOIN events e ON e.id=c.event_id WHERE c.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        $params=array_merge([$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]);
        if($forUpdate)$sql.=" FOR UPDATE";
        $s=$pdo->prepare($sql);$s->execute($params);$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null;
    }
    public static function areas(PDO $pdo,int $eventId,bool $onlyActive=false):array{
        [$w,$p]=self::tenantWhere('a');
        $sql="SELECT a.*, (SELECT COUNT(*) FROM pma_postazioni pp WHERE pp.area_id=a.id AND pp.stato<>'FUORI_SERVIZIO') postazioni_totali,
          (SELECT COUNT(*) FROM pma_assegnazioni aa WHERE aa.area_id=a.id AND aa.fine_at IS NULL) occupati,
          (SELECT COUNT(*) FROM pma_postazioni pp WHERE pp.area_id=a.id AND pp.stato='LIBERA') libere,
          (SELECT COUNT(*) FROM pma_postazioni pp WHERE pp.area_id=a.id AND pp.stato='PULIZIA') pulizia,
          (SELECT COUNT(*) FROM pma_postazioni pp WHERE pp.area_id=a.id AND pp.stato='FUORI_SERVIZIO') fuori_servizio
          FROM pma_aree a JOIN events e ON e.id=a.event_id WHERE a.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        if($onlyActive)$sql.=" AND a.attiva=1";
        $sql.=" ORDER BY a.ordinamento,a.nome";
        $params=array_merge([$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]);
        $s=$pdo->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function positions(PDO $pdo,int $eventId):array{
        [$w,$p]=self::tenantWhere('pp');
        $sql="SELECT pp.*,a.nome area_nome,a.tipo area_tipo,aa.paziente_id,pa.codice_pma,pa.codice_triage_attuale,pa.stato_paziente,pa.cognome,pa.nome,aa.inizio_at assegnata_at
          FROM pma_postazioni pp JOIN pma_aree a ON a.id=pp.area_id JOIN events e ON e.id=pp.event_id
          LEFT JOIN pma_assegnazioni aa ON aa.postazione_id=pp.id AND aa.fine_at IS NULL
          LEFT JOIN pma_pazienti pa ON pa.id=aa.paziente_id
          WHERE pp.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        $sql.=" ORDER BY a.ordinamento,pp.codice";
        $params=array_merge([$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]);
        $s=$pdo->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function team(PDO $pdo,int $eventId):array{
        [$w,$p]=self::tenantWhere('t');
        $sql="SELECT t.*,a.nome area_nome,(SELECT COUNT(*) FROM pma_pazienti pa WHERE pa.event_id=t.event_id AND pa.pma_assigned_volunteer_id=t.volunteer_id AND pa.stato_paziente<>'CHIUSO') carico
          FROM pma_equipe t JOIN events e ON e.id=t.event_id LEFT JOIN pma_aree a ON a.id=t.area_id
          WHERE t.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        $sql.=" ORDER BY FIELD(t.stato,'PRESENTE','PAUSA','ASSENTE','FINE_TURNO'),t.funzione,t.volunteer_nome";
        $params=array_merge([$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]);
        $s=$pdo->prepare($sql);$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function eventVolunteers(PDO $pdo,int $eventId):array{
        $tenant='';$params=[$eventId];
        if(PmaFase0::isHub()){$tenant=' AND v.comitato_id=?';$params[]=PmaFase0::tenantId();}
        $s=$pdo->prepare("SELECT DISTINCT v.id,v.cognome,v.nome,v.specializzazione FROM volunteers v JOIN event_volunteers ev ON ev.volunteer_id=v.id WHERE ev.event_id=? $tenant AND (v.archived_at IS NULL) ORDER BY v.cognome,v.nome");
        try{$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){
            $s=$pdo->prepare("SELECT DISTINCT v.id,v.cognome,v.nome,v.specializzazione FROM volunteers v JOIN event_volunteers ev ON ev.volunteer_id=v.id WHERE ev.event_id=? $tenant ORDER BY v.cognome,v.nome");$s->execute($params);return $s->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    public static function volunteerById(array $list,int $id):?array{foreach($list as $v)if((int)$v['id']===$id)return $v;return null;}
    public static function volunteerName(?array $v):?string{return $v?trim(($v['cognome']??'').' '.($v['nome']??'')):null;}

    public static function dashboard(PDO $pdo,int $eventId):array{
        $config=self::config($pdo,$eventId);$areas=self::areas($pdo,$eventId);$positions=self::positions($pdo,$eventId);$team=self::team($pdo,$eventId);
        $s=$pdo->prepare("SELECT * FROM pma_pazienti WHERE event_id=? AND stato_paziente<>'CHIUSO' ORDER BY FIELD(codice_triage_attuale,'P1','P2','P3','P0'),ora_ingresso,id");
        $s->execute([$eventId]);$patients=$s->fetchAll(PDO::FETCH_ASSOC);
        $last=[];$st=$pdo->prepare("SELECT paziente_id,MAX(COALESCE(recorded_at,created_at)) last_at FROM pma_diario_clinico WHERE paziente_id IN (SELECT id FROM pma_pazienti WHERE event_id=?) GROUP BY paziente_id");$st->execute([$eventId]);
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r)$last[(int)$r['paziente_id']]=$r['last_at'];
        $now=time();$queues=array_fill_keys(self::CODE,[]);$stuck=[];
        $thresholds=['attesa'=>(int)($config['soglia_attesa_min']??30),'rivalutazione'=>(int)($config['soglia_rivalutazione_min']??15),'evacuazione'=>(int)($config['soglia_evacuzione_min']??30),'fermo'=>(int)($config['soglia_fermo_min']??120)];
        foreach($patients as &$p){
            $p['last_reassessment_at']=$last[(int)$p['id']]??null;
            $p['minutes_in_pma']=max(0,(int)floor(($now-strtotime($p['ora_ingresso']?:'now'))/60));
            $p['queue_minutes']=max(0,(int)floor(($now-strtotime($p['pma_queue_since']?:$p['ora_ingresso']?:'now'))/60));
            $defaultDue=['P1'=>15,'P2'=>30,'P3'=>60,'P0'=>null][$p['codice_triage_attuale']]??60;
            $due=$p['pma_next_reassessment_at']?:(($defaultDue&&$p['last_reassessment_at'])?date('Y-m-d H:i:s',strtotime($p['last_reassessment_at'])+$defaultDue*60):null);
            $p['reassessment_due_at']=$due;$p['reassessment_overdue_minutes']=$due?max(0,(int)floor(($now-strtotime($due))/60)):0;
            $q=$p['pma_queue_status']?:'ATTESA_VALUTAZIONE';
            if($p['stato_paziente']==='PRONTO_USCITA')$q='PRONTO_EVACUAZIONE';
            elseif($p['reassessment_overdue_minutes']>0 && !in_array($q,['ATTESA_TRIAGE','ATTESA_VALUTAZIONE','PRONTO_EVACUAZIONE'],true))$q='ATTESA_RIVALUTAZIONE';
            $p['effective_queue']=$q;if(isset($queues[$q]))$queues[$q][]=$p;
            if($p['minutes_in_pma']>=$thresholds['fermo']||($q==='ATTESA_VALUTAZIONE'&&$p['queue_minutes']>=$thresholds['attesa'])||($q==='PRONTO_EVACUAZIONE'&&$p['queue_minutes']>=$thresholds['evacuazione'])||$p['reassessment_overdue_minutes']>=$thresholds['rivalutazione'])$stuck[]=$p;
        }unset($p);
        $occupied=0;foreach($areas as $a)$occupied+=(int)$a['occupati'];
        $capacity=(int)($config['capacita_totale']??0);
        return ['config'=>$config,'areas'=>$areas,'positions'=>$positions,'team'=>$team,'patients'=>$patients,'queues'=>$queues,'stuck'=>$stuck,
          'occupied'=>$occupied,'capacity'=>$capacity,'saturation'=>$capacity>0?round(min(999,$occupied*100/$capacity),1):null,'thresholds'=>$thresholds];
    }

    public static function history(PDO $pdo,int $eventId,?int $configId,string $type,array $payload,?string $requestId=null):void{
        $pdo->prepare("INSERT INTO pma_config_history(sync_uuid,comitato_id,event_id,config_id,tipo,payload_json,autore_user_id,autore_nome,autore_ruolo,client_request_id,recorded_at,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())")
        ->execute([self::uuid(),PmaFase0::tenantId(),$eventId,$configId,$type,json_encode($payload,JSON_UNESCAPED_UNICODE),$_SESSION['user_id']??null,$_SESSION['nome']??null,$_SESSION['role']??null,$requestId]);
    }
    public static function initialize(PDO $pdo,int $eventId,array $volunteers,?string $requestId=null):array{
        if(!self::canCommand())throw new RuntimeException('Solo responsabile/admin può inizializzare il comando PMA.');
        $existing=self::config($pdo,$eventId,true);if($existing)return $existing;
        $pdo->prepare("INSERT INTO pma_config(sync_uuid,comitato_id,event_id,stato_operativo,capacita_totale,apertura_at,client_request_id,created_at,updated_at) VALUES(?,?,?,'PREPARAZIONE',30,NOW(),?,NOW(),NOW())")
            ->execute([self::uuid(),PmaFase0::tenantId(),$eventId,$requestId]);
        $configId=(int)$pdo->lastInsertId();
        $presets=[['TRIAGE','Triage','TRIAGE',4],['ROSSI','Area rossi','ROSSI',4],['GIALLI','Area gialli','GIALLI',8],['VERDI','Area verdi','VERDI',10],['OSSERVAZIONE','Osservazione','OSSERVAZIONE',4],['DECONTAMINAZIONE','Decontaminazione','DECONTAMINAZIONE',2],['SALME','Salme','SALME',2],['EVACUAZIONE','Evacuazione','EVACUAZIONE',4]];
        foreach($presets as $i=>[$code,$name,$type,$cap]){
            $pdo->prepare("INSERT INTO pma_aree(sync_uuid,comitato_id,event_id,codice,nome,tipo,capacita,attiva,ordinamento,created_at,updated_at) VALUES(?,?,?,?,?,?,?,1,?,NOW(),NOW())")
                ->execute([self::uuid(),PmaFase0::tenantId(),$eventId,$code,$name,$type,$cap,$i+1]);
            $areaId=(int)$pdo->lastInsertId();
            for($n=1;$n<=$cap;$n++){
                $posCode=$code.'-'.str_pad((string)$n,2,'0',STR_PAD_LEFT);
                $pdo->prepare("INSERT INTO pma_postazioni(sync_uuid,comitato_id,event_id,area_id,codice,nome,stato,created_at,updated_at) VALUES(?,?,?,?,?,?,'LIBERA',NOW(),NOW())")
                    ->execute([self::uuid(),PmaFase0::tenantId(),$eventId,$areaId,$posCode,$name.' '.$n]);
            }
        }
        self::history($pdo,$eventId,$configId,'INIZIALIZZAZIONE',['capacita_totale'=>30,'aree'=>array_column($presets,0)],$requestId);
        return self::config($pdo,$eventId,true);
    }
    public static function area(PDO $pdo,int $id,int $eventId,bool $forUpdate=false):?array{
        [$w,$p]=self::tenantWhere('a');$sql="SELECT a.* FROM pma_aree a JOIN events e ON e.id=a.event_id WHERE a.id=? AND a.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        if($forUpdate)$sql.=" FOR UPDATE";
        $s=$pdo->prepare($sql);$s->execute(array_merge([$id,$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]));$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null;
    }
    public static function position(PDO $pdo,int $id,int $eventId,bool $forUpdate=false):?array{
        [$w,$p]=self::tenantWhere('pp');$sql="SELECT pp.*,a.nome area_nome,a.tipo area_tipo,a.capacita area_capacita,a.attiva area_attiva FROM pma_postazioni pp JOIN pma_aree a ON a.id=pp.area_id JOIN events e ON e.id=pp.event_id WHERE pp.id=? AND pp.event_id=? AND $w";
        if(PmaFase0::isHub())$sql.=" AND e.comitato_id=?";
        if($forUpdate)$sql.=" FOR UPDATE";
        $s=$pdo->prepare($sql);$s->execute(array_merge([$id,$eventId],$p,PmaFase0::isHub()?[PmaFase0::tenantId()]:[]));$r=$s->fetch(PDO::FETCH_ASSOC);return $r?:null;
    }
    public static function releasePatient(PDO $pdo,int $patientId,int $eventId,string $reason='Rilascio'):void{
        $s=$pdo->prepare("SELECT * FROM pma_assegnazioni WHERE paziente_id=? AND event_id=? AND fine_at IS NULL FOR UPDATE");$s->execute([$patientId,$eventId]);$a=$s->fetch(PDO::FETCH_ASSOC);
        if($a){
            $pdo->prepare("UPDATE pma_assegnazioni SET fine_at=NOW(),motivo=CONCAT(COALESCE(motivo,''),CASE WHEN motivo IS NULL OR motivo='' THEN '' ELSE ' | ' END,?),updated_at=NOW() WHERE id=? AND fine_at IS NULL")->execute([$reason,(int)$a['id']]);
            if(!empty($a['postazione_id']))$pdo->prepare("UPDATE pma_postazioni SET stato='PULIZIA',updated_at=NOW() WHERE id=? AND event_id=? AND stato='OCCUPATA'")->execute([(int)$a['postazione_id'],$eventId]);
        }
        $pdo->prepare("UPDATE pma_pazienti SET pma_area_id=NULL,pma_postazione_id=NULL,updated_at=NOW() WHERE id=? AND event_id=?")->execute([$patientId,$eventId]);
    }
    public static function assignPatient(PDO $pdo,int $patientId,int $eventId,int $positionId,string $reason,bool $override=false,?string $requestId=null):void{
        if(!self::canOperate())throw new RuntimeException('Permesso operativo PMA negato.');
        $patient=PmaFase0::patient($pdo,$patientId,$eventId,true);
        if(!$patient||$patient['stato_paziente']==='CHIUSO')throw new RuntimeException('Paziente non assegnabile.');
        $pos=self::position($pdo,$positionId,$eventId,true);
        if(!$pos||empty($pos['area_attiva']))throw new RuntimeException('Postazione non disponibile in questo evento/tenant.');
        $s=$pdo->prepare("SELECT * FROM pma_assegnazioni WHERE postazione_id=? AND fine_at IS NULL FOR UPDATE");$s->execute([$positionId]);$occ=$s->fetch(PDO::FETCH_ASSOC);
        if($occ&&(int)$occ['paziente_id']!==$patientId)throw new RuntimeException('Postazione già occupata.');
        if($occ&&(int)$occ['paziente_id']===$patientId)return;
        if($pos['stato']!=='LIBERA'&&!($override&&self::canCommand()))throw new RuntimeException('Postazione non libera: '.$pos['stato'].'.');
        $area=self::area($pdo,(int)$pos['area_id'],$eventId,true);
        $s=$pdo->prepare("SELECT COUNT(*) FROM pma_assegnazioni WHERE area_id=? AND fine_at IS NULL AND paziente_id<>?");$s->execute([(int)$pos['area_id'],$patientId]);$occupied=(int)$s->fetchColumn();
        if((int)$area['capacita']>0&&$occupied>=(int)$area['capacita']&&!($override&&self::canCommand()))throw new RuntimeException('Area satura: serve override responsabile con motivo.');
        self::releasePatient($pdo,$patientId,$eventId,'Spostamento');
        $pdo->prepare("INSERT INTO pma_assegnazioni(sync_uuid,comitato_id,event_id,paziente_id,area_id,postazione_id,inizio_at,motivo,operatore_user_id,operatore_nome,client_request_id,created_at,updated_at) VALUES(?,?,?,?,?,?,NOW(),?,?,?,?,NOW(),NOW())")
            ->execute([self::uuid(),PmaFase0::tenantId(),$eventId,$patientId,(int)$pos['area_id'],$positionId,$reason?:null,$_SESSION['user_id']??null,$_SESSION['nome']??null,$requestId]);
        $pdo->prepare("UPDATE pma_postazioni SET stato='OCCUPATA',updated_at=NOW() WHERE id=? AND event_id=?")->execute([$positionId,$eventId]);
        $pdo->prepare("UPDATE pma_pazienti SET pma_area_id=?,pma_postazione_id=?,updated_at=NOW() WHERE id=? AND event_id=?")->execute([(int)$pos['area_id'],$positionId,$patientId,$eventId]);
    }
    public static function setQueue(PDO $pdo,int $patientId,int $eventId,string $queue,?string $nextReassessment=null,?int $assignedVolunteerId=null,?string $assignedName=null):void{
        if(!in_array($queue,self::CODE,true)||$queue==='CHIUSO')throw new RuntimeException('Coda non valida.');
        $patient=PmaFase0::patient($pdo,$patientId,$eventId,true);
        if(!$patient||$patient['stato_paziente']==='CHIUSO')throw new RuntimeException('Paziente chiuso o non valido.');
        $state=$patient['stato_paziente'];
        if($queue==='PRONTO_EVACUAZIONE')$state='PRONTO_USCITA';
        elseif($queue==='ATTESA_TRIAGE'||$queue==='ATTESA_VALUTAZIONE')$state='IN_ATTESA';
        elseif($state==='PRONTO_USCITA')$state='OSSERVAZIONE';
        $pdo->prepare("UPDATE pma_pazienti SET pma_queue_status=?,pma_queue_since=NOW(),pma_next_reassessment_at=?,pma_ready_evacuation_at=CASE WHEN ?='PRONTO_EVACUAZIONE' THEN NOW() ELSE NULL END,pma_assigned_volunteer_id=?,pma_assigned_nome=?,stato_paziente=?,updated_at=NOW() WHERE id=? AND event_id=?")
            ->execute([$queue,$nextReassessment,$queue,$assignedVolunteerId,$assignedName,$state,$patientId,$eventId]);
    }
}
