<?php
// SPDX-License-Identifier: AGPL-3.0-only
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/OrganizationType.php';
require_once __DIR__ . '/Tenant.php';
require_once __DIR__ . '/PasswordReset.php';

class ActivationRequests {
    public const STATES = ['nuova'=>'Nuova','in_verifica'=>'In verifica','approvata'=>'Approvata','rifiutata'=>'Rifiutata','sospesa'=>'Sospesa'];
    public const FIELDS = ['tipo_organizzazione','denominazione','codice_fiscale','partita_iva','indirizzo','cap','comune','provincia','regione','elenco_ufficiale','riferimento_elenco','presidente','referente','email','telefono','sito_web','volontari','mezzi','radio'];

    public static function ensureSchema(): void { OrganizationType::ensureSchema(); Tenant::ensureTenantInfoSchema(); PasswordReset::ensureSchema(); }
    private static function clean($v, int $max): string { return mb_substr(trim((string)$v),0,$max); }
    private static function normKey(string $v): string { $v=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$v) ?: $v; return preg_replace('/[^a-z0-9]+/','',strtolower($v)); }

    public static function validate(array $in, bool $requireConsent=true): array {
        $d=[]; $errors=[];
        $d['tipo_organizzazione']=strtoupper(self::clean($in['tipo_organizzazione']??'',32));
        if(!OrganizationType::isValid($d['tipo_organizzazione'])) $errors[]='Seleziona il tipo di organizzazione.';
        foreach(['denominazione'=>255,'indirizzo'=>255,'comune'=>120,'regione'=>80,'elenco_ufficiale'=>255,'riferimento_elenco'=>255,'presidente'=>190,'referente'=>190,'telefono'=>60] as $f=>$m){
            $d[$f]=self::clean($in[$f]??'',$m); if($d[$f]==='') $errors[]='Campo obbligatorio mancante: '.$f.'.';
        }
        $d['codice_fiscale']=strtoupper(preg_replace('/\s+/','',self::clean($in['codice_fiscale']??'',32)));
        $d['partita_iva']=preg_replace('/\D+/','',self::clean($in['partita_iva']??'',32));
        if($d['codice_fiscale']==='' && $d['partita_iva']==='') $errors[]='Inserisci codice fiscale oppure partita IVA.';
        if($d['codice_fiscale']!=='' && !preg_match('/^[A-Z0-9]{11,16}$/',$d['codice_fiscale'])) $errors[]='Codice fiscale non valido.';
        if($d['partita_iva']!=='' && !preg_match('/^[0-9]{11}$/',$d['partita_iva'])) $errors[]='Partita IVA non valida: servono 11 cifre.';
        $d['cap']=preg_replace('/\D+/','',self::clean($in['cap']??'',10));
        if($d['cap']!=='' && !preg_match('/^[0-9]{5}$/',$d['cap'])) $errors[]='CAP non valido.';
        $d['provincia']=strtoupper(self::clean($in['provincia']??'',10));
        if(!preg_match('/^[A-Z]{2}$/',$d['provincia'])) $errors[]='Provincia: inserisci la sigla di 2 lettere.';
        $d['email']=strtolower(self::clean($in['email']??'',190));
        if(!filter_var($d['email'],FILTER_VALIDATE_EMAIL)) $errors[]='Email non valida.';
        $d['sito_web']=self::clean($in['sito_web']??'',255);
        if($d['sito_web']!=='' && !preg_match('#^https?://#i',$d['sito_web'])) $d['sito_web']='https://'.$d['sito_web'];
        if($d['sito_web']!=='' && !filter_var($d['sito_web'],FILTER_VALIDATE_URL)) $errors[]='Sito web non valido.';
        foreach(['volontari','mezzi','radio'] as $f){ $v=trim((string)($in[$f]??'')); $d[$f]=$v===''?null:(int)$v; if($d[$f]!==null && ($d[$f]<0||$d[$f]>100000)) $errors[]='Valore non valido: '.$f.'.'; }
        $d['dichiarazione_autorizzazione']=!empty($in['dichiarazione_autorizzazione'])?1:0;
        $d['accettazione_termini']=!empty($in['accettazione_termini'])?1:0;
        if($requireConsent && !$d['dichiarazione_autorizzazione']) $errors[]='Devi dichiarare di essere autorizzato a richiedere il profilo.';
        if($requireConsent && !$d['accettazione_termini']) $errors[]='Devi accettare termini, privacy e condizioni gratuite senza assistenza dedicata.';
        return [$d,array_values(array_unique($errors))];
    }

    public static function duplicates(array $d, ?int $excludeId=null): array {
        self::ensureSchema(); $pdo=DB::pdo(); $found=[];
        $sql="SELECT id,denominazione,tipo_organizzazione,stato FROM richieste_attivazione WHERE stato IN ('nuova','in_verifica','approvata','sospesa') AND (";
        $conds=[];$p=[];
        if($d['codice_fiscale']!==''){$conds[]='codice_fiscale=?';$p[]=$d['codice_fiscale'];}
        if($d['partita_iva']!==''){$conds[]='partita_iva=?';$p[]=$d['partita_iva'];}
        $conds[]='LOWER(email)=?';$p[]=strtolower($d['email']);
        $sql.=implode(' OR ',$conds).')';
        if($excludeId){$sql.=' AND id<>?';$p[]=$excludeId;}
        $st=$pdo->prepare($sql);$st->execute($p);
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r) $found[]='Richiesta già presente: '.$r['denominazione'].' ('.OrganizationType::label($r['tipo_organizzazione']).', '.$r['stato'].')';
        $st=$pdo->prepare("SELECT c.id,c.nome,c.tipo_organizzazione FROM comitati c LEFT JOIN tenant_info ti ON ti.comitato_id=c.id WHERE (?<>'' AND ti.codice_fiscale=?) OR (?<>'' AND ti.partita_iva=?) OR LOWER(ti.email)=? LIMIT 5");
        $st->execute([$d['codice_fiscale'],$d['codice_fiscale'],$d['partita_iva'],$d['partita_iva'],strtolower($d['email'])]);
        foreach($st->fetchAll(PDO::FETCH_ASSOC) as $r) $found[]='Profilo già presente: '.$r['nome'].' ('.OrganizationType::label($r['tipo_organizzazione']??null).')';
        $key=self::normKey($d['denominazione']).'|'.self::normKey($d['comune']);
        $rows=$pdo->query("SELECT denominazione,comune,tipo_organizzazione,stato,id FROM richieste_attivazione WHERE stato IN ('nuova','in_verifica','approvata','sospesa')")->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $r){ if($excludeId && (int)$r['id']===$excludeId) continue; if(self::normKey($r['denominazione']).'|'.self::normKey($r['comune'])===$key) $found[]='Possibile duplicato per denominazione e comune: '.$r['denominazione'].' ('.$r['stato'].')'; }
        return array_values(array_unique($found));
    }

    public static function rateLimited(string $email): bool {
        self::ensureSchema(); $pdo=DB::pdo();
        $ipHash=hash('sha256',(string)($_SERVER['REMOTE_ADDR']??''));
        $emailHash=hash('sha256',strtolower(trim($email)));
        $st=$pdo->prepare("SELECT COUNT(*) FROM richieste_attivazione_attempts WHERE ip_hash=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 HOUR)");$st->execute([$ipHash]);
        if((int)$st->fetchColumn()>=3) return true;
        $st=$pdo->prepare("SELECT COUNT(*) FROM richieste_attivazione_attempts WHERE email_hash=? AND created_at>=DATE_SUB(NOW(),INTERVAL 1 DAY)");$st->execute([$emailHash]);
        return (int)$st->fetchColumn()>=2;
    }
    public static function recordAttempt(string $email): void {
        self::ensureSchema();
        DB::pdo()->prepare("INSERT INTO richieste_attivazione_attempts (ip_hash,email_hash) VALUES (?,?)")
            ->execute([hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'')),hash('sha256',strtolower(trim($email)))]);
        DB::pdo()->exec("DELETE FROM richieste_attivazione_attempts WHERE created_at<DATE_SUB(NOW(),INTERVAL 7 DAY)");
    }

    public static function create(array $d): int {
        self::ensureSchema();
        $cols=self::FIELDS;
        $sql='INSERT INTO richieste_attivazione ('.implode(',',$cols).',dichiarazione_autorizzazione,accettazione_termini,termini_versione,stato,ip_hash) VALUES ('.implode(',',array_fill(0,count($cols)+5,'?')).')';
        $vals=[]; foreach($cols as $c) $vals[]=$d[$c]??null;
        array_push($vals,$d['dichiarazione_autorizzazione'],$d['accettazione_termini'],OrganizationType::TERMS_VERSION,'nuova',hash('sha256',(string)($_SERVER['REMOTE_ADDR']??'')));
        DB::pdo()->prepare($sql)->execute($vals);
        return (int)DB::pdo()->lastInsertId();
    }

    public static function all(?string $state=null): array {
        self::ensureSchema();
        if($state && isset(self::STATES[$state])){ $st=DB::pdo()->prepare('SELECT * FROM richieste_attivazione WHERE stato=? ORDER BY created_at DESC');$st->execute([$state]); }
        else $st=DB::pdo()->query('SELECT * FROM richieste_attivazione ORDER BY FIELD(stato,\'nuova\',\'in_verifica\',\'sospesa\',\'approvata\',\'rifiutata\'), created_at DESC');
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function get(int $id): ?array { self::ensureSchema(); $st=DB::pdo()->prepare('SELECT * FROM richieste_attivazione WHERE id=?');$st->execute([$id]);$r=$st->fetch(PDO::FETCH_ASSOC);return $r?:null; }
    public static function pendingCount(): int { try{self::ensureSchema();return (int)DB::pdo()->query("SELECT COUNT(*) FROM richieste_attivazione WHERE stato IN ('nuova','in_verifica')")->fetchColumn();}catch(Throwable $e){return 0;} }

    public static function update(int $id,array $d,string $state,string $note,int $reviewer): void {
        self::ensureSchema(); $sets=[];$vals=[];
        foreach(self::FIELDS as $f){$sets[]="$f=?";$vals[]=$d[$f]??null;}
        $sets[]='stato=?';$vals[]=$state;$sets[]='note_admin=?';$vals[]=mb_substr($note,0,4000);
        $sets[]='reviewed_by=?';$vals[]=$reviewer;$sets[]='reviewed_at=NOW()';$vals[]=$id;
        DB::pdo()->prepare('UPDATE richieste_attivazione SET '.implode(',',$sets).' WHERE id=?')->execute($vals);
    }

    private static function slug(string $name,string $type): string {
        $s=iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name) ?: $name;
        $s=strtolower(preg_replace('/[^a-zA-Z0-9]+/','-',$s)); $s=trim($s,'-');
        $base=substr(strtolower(str_replace('_','-',$type)).'-'.($s?:'organizzazione'),0,70);
        $code=$base;$i=2;$pdo=DB::pdo();
        while(true){$st=$pdo->prepare('SELECT COUNT(*) FROM comitati WHERE codice=?');$st->execute([$code]);if(!(int)$st->fetchColumn())break;$code=substr($base,0,65).'-'.$i++;}
        return $code;
    }
    private static function splitName(string $name): array { $p=preg_split('/\s+/',trim($name),2); return [$p[0]??'Admin',$p[1]??'']; }

    public static function approve(int $id,int $reviewer): array {
        self::ensureSchema(); $pdo=DB::pdo(); $req=self::get($id);
        if(!$req) return ['ok'=>false,'message'=>'Richiesta non trovata.'];
        if(!empty($req['tenant_id'])) {
            $pdo->prepare('UPDATE comitati SET attivo=1 WHERE id=?')->execute([(int)$req['tenant_id']]);
            $pdo->prepare("UPDATE richieste_attivazione SET stato='approvata',reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([$reviewer,$id]);
            $link=PasswordReset::generateActivationForUserId((int)$req['admin_user_id']);
            return ['ok'=>true,'message'=>'Profilo riattivato.','tenant_id'=>(int)$req['tenant_id'],'admin_user_id'=>(int)$req['admin_user_id'],'link'=>$link['url']??null,'username'=>$link['username']??null,'expires_days'=>7];
        }
        [$d,$errors]=self::validate($req,false); if($errors) return ['ok'=>false,'message'=>implode(' ',$errors)];
        $dups=self::duplicates($d,$id); if($dups) return ['ok'=>false,'message'=>'Duplicati da verificare: '.implode('; ',$dups)];
        $pdo->beginTransaction();
        try{
            foreach([[1,'Administrator'],[2,'DisasterManager'],[3,'Operator'],[4,'Viewer']] as $r){
                $pdo->prepare('INSERT INTO roles (id,name) VALUES (?,?) ON DUPLICATE KEY UPDATE name=name')->execute($r);
            }
            $roleId=(int)$pdo->query("SELECT id FROM roles WHERE LOWER(name) IN ('administrator','admin','amministratore') ORDER BY id LIMIT 1")->fetchColumn();
            if(!$roleId) throw new RuntimeException('Ruolo amministratore non trovato.');
            $code=self::slug($d['denominazione'],$d['tipo_organizzazione']);
            $pdo->prepare('INSERT INTO comitati (codice,nome,attivo,tipo_organizzazione) VALUES (?,?,1,?)')->execute([$code,$d['denominazione'],$d['tipo_organizzazione']]);
            $tenantId=(int)$pdo->lastInsertId();
            $address=trim($d['indirizzo']);
            $pdo->prepare('INSERT INTO tenant_info (comitato_id,nome_esteso,indirizzo,cap,citta,provincia,codice_fiscale,partita_iva,piva_cf,email,telefono,sito_web,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
                ->execute([$tenantId,$d['denominazione'],$address,$d['cap']?:null,$d['comune'],$d['provincia'],$d['codice_fiscale']?:null,$d['partita_iva']?:null,$d['partita_iva']?:($d['codice_fiscale']?:null),$d['email'],$d['telefono'],$d['sito_web']?:null]);
            [$nome,$cognome]=self::splitName($d['referente']);
            $username=$d['email'];
            $pdo->prepare('INSERT INTO users (username,password,nome,cognome,email,role_id,active,comitato_id,must_change_password) VALUES (?,?,?,?,?,?,1,?,1)')
                ->execute([$username,password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),$nome,$cognome,$d['email'],$roleId,$tenantId]);
            $adminId=(int)$pdo->lastInsertId();
            $pdo->prepare("UPDATE richieste_attivazione SET stato='approvata',tenant_id=?,admin_user_id=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?")->execute([$tenantId,$adminId,$reviewer,$id]);
            $pdo->commit();
        }catch(Throwable $e){ if($pdo->inTransaction())$pdo->rollBack(); error_log('Approvazione richiesta GEEM Hub fallita: '.$e->getMessage()); return ['ok'=>false,'message'=>'Approvazione non riuscita. Controlla duplicati e dati, poi riprova.']; }
        $link=PasswordReset::generateActivationForUserId($adminId);
        return ['ok'=>true,'message'=>'Profilo creato e attivo.','tenant_id'=>$tenantId,'admin_user_id'=>$adminId,'link'=>$link['url']??null,'username'=>$username,'expires_days'=>7];
    }

    public static function setState(int $id,string $state,int $reviewer): bool {
        if(!isset(self::STATES[$state])) return false; self::ensureSchema(); $req=self::get($id); if(!$req)return false;
        $pdo=DB::pdo(); $pdo->beginTransaction();
        try{
            if(!empty($req['tenant_id'])){
                $active=in_array($state,['approvata'],true)?1:0;
                if(in_array($state,['sospesa','rifiutata'],true)) $active=0;
                if($state==='approvata') $active=1;
                if(in_array($state,['approvata','sospesa','rifiutata'],true)) $pdo->prepare('UPDATE comitati SET attivo=? WHERE id=?')->execute([$active,(int)$req['tenant_id']]);
            }
            $pdo->prepare('UPDATE richieste_attivazione SET stato=?,reviewed_by=?,reviewed_at=NOW() WHERE id=?')->execute([$state,$reviewer,$id]);
            $pdo->commit(); return true;
        }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return false;}
    }

    public static function communicationText(array $req, ?string $link=null, ?string $username=null): string {
        $type=OrganizationType::label($req['tipo_organizzazione']);
        $text="Oggetto: Profilo GEEM Hub attivo per ".$req['denominazione']."\n\nBuongiorno ".$req['referente'].",\n\nil profilo GEEM Hub per ".$req['denominazione']." (".$type.") è stato approvato e attivato.\n\nAccesso: login.php\nPercorso da selezionare: ".$type."\nOrganizzazione: ".$req['denominazione']."\n";
        if($username) $text.="Username amministratore: ".$username."\n";
        if($link) $text.="Link monouso per scegliere la password, valido 7 giorni: ".$link."\n";
        $text.="\nDopo il primo accesso completa identità, logo e intestazione fiscale, crea gli altri utenti e attiva l'autenticazione a due fattori per gli amministratori.\n\nGEEM Hub è gratuito e senza assistenza dedicata o tempi garantiti. Per segnalazioni puoi scrivere a support@example.org: le richieste vengono lette quando possibile. L'organizzazione resta responsabile dei dati inseriti e delle decisioni operative. In alternativa il codice sorgente AGPL è disponibile su https://github.com/dcavalieri88/geem per installazione autonoma.\n\nGrazie,\nDavide Cavalieri";
        return $text;
    }
}
