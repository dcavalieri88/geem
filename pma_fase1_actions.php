<?php
// Azioni Fase 1 incluse da pma.php dentro transazione/audit esistenti.
if (!isset($pdo,$eventId,$postAction)) throw new RuntimeException('Contesto PMA non valido.');
$eventVolunteers = PmaFase1::eventVolunteers($pdo,$eventId);
$int = static function($v,int $min,int $max,string $label):int{$e=null;$n=PmaFase0::intInRange($v,$min,$max,$label,$e);if($e||$n===null)throw new RuntimeException($e?:$label.' obbligatorio.');return $n;};
$dt = static function($v,bool $future=false):?string{$x=PmaFase0::validateDateTime($v,$future);if($x===false)throw new RuntimeException('Data/ora non valida.');return $x;};
$vol = static function($id) use($eventVolunteers):?array{$id=(int)$id;if($id<=0)return null;$v=PmaFase1::volunteerById($eventVolunteers,$id);if(!$v)throw new RuntimeException('Volontario non assegnato a questo evento/tenant.');return $v;};
if (method_exists('User','enforceTenantSession')) User::enforceTenantSession();
$pdo->beginTransaction();
if ($postAction==='pma1_init') {
    $cfg=PmaFase1::initialize($pdo,$eventId,$eventVolunteers,$requestId);
    $message='Comando PMA inizializzato con aree e postazioni preset.';
    $auditAction='pma1_init';$auditId=(int)$cfg['id'];
} elseif ($postAction==='pma1_config_save') {
    if(!PmaFase1::canCommand())throw new RuntimeException('Solo responsabile/admin può modificare il comando PMA.');
    $cfg=PmaFase1::config($pdo,$eventId,true);if(!$cfg)throw new RuntimeException('Inizializza prima il comando PMA.');
    $stato=$_POST['stato_operativo']??'';if(!in_array($stato,PmaFase1::STATI_PMA,true))throw new RuntimeException('Stato operativo non valido.');
    $resp=$vol($_POST['responsabile_volunteer_id']??0);$sost=$vol($_POST['sostituto_volunteer_id']??0);
    $cap=$int($_POST['capacita_totale']??'',0,10000,'Capacità totale');
    $apertura=$dt($_POST['apertura_at']??'',true);$chiusura=$dt($_POST['chiusura_at']??'',true);
    if($stato==='CHIUSO'&&!$chiusura)$chiusura=date('Y-m-d H:i:s');
    if($stato==='OPERATIVO'&&!$apertura)$apertura=date('Y-m-d H:i:s');
    $vals=[$stato,$cap,$resp['id']??null,PmaFase1::volunteerName($resp),$sost['id']??null,PmaFase1::volunteerName($sost),$apertura,$chiusura,trim($_POST['note_comando']??'')?:null,
      $int($_POST['soglia_attesa_min']??30,1,1440,'Soglia attesa'),$int($_POST['soglia_rivalutazione_min']??15,1,1440,'Soglia rivalutazione'),
      $int($_POST['soglia_evacuzione_min']??30,1,1440,'Soglia evacuazione'),$int($_POST['soglia_fermo_min']??120,1,10080,'Soglia fermo')];
    $pdo->prepare("UPDATE pma_config SET stato_operativo=?,capacita_totale=?,responsabile_volunteer_id=?,responsabile_nome=?,sostituto_volunteer_id=?,sostituto_nome=?,apertura_at=?,chiusura_at=?,note_comando=?,soglia_attesa_min=?,soglia_rivalutazione_min=?,soglia_evacuzione_min=?,soglia_fermo_min=?,updated_at=NOW() WHERE id=? AND event_id=?")
        ->execute(array_merge($vals,[(int)$cfg['id'],$eventId]));
    PmaFase1::history($pdo,$eventId,(int)$cfg['id'],'CONFIGURAZIONE',['prima'=>$cfg,'stato'=>$stato,'capacita'=>$cap],$requestId);
    $message='Comando PMA aggiornato.';$auditAction='pma1_config_save';$auditId=(int)$cfg['id'];
} elseif ($postAction==='pma1_area_save') {
    if(!PmaFase1::canCommand())throw new RuntimeException('Solo responsabile/admin può modificare le aree.');
    $id=(int)($_POST['area_id']??0);$code=strtoupper(preg_replace('/[^A-Z0-9_-]/','',trim($_POST['codice']??'')));
    $name=trim($_POST['nome']??'');$type=$_POST['tipo']??'';$cap=$int($_POST['capacita']??'',0,10000,'Capacità area');
    if($code===''||$name===''||!in_array($type,PmaFase1::TIPI_AREA,true))throw new RuntimeException('Area non valida.');
    $resp=$vol($_POST['responsabile_volunteer_id']??0);$active=isset($_POST['attiva'])?1:0;$order=$int($_POST['ordinamento']??0,-1000,1000,'Ordine');
    if($id>0){$old=PmaFase1::area($pdo,$id,$eventId,true);if(!$old)throw new RuntimeException('Area non trovata in evento/tenant.');
      $pdo->prepare("UPDATE pma_aree SET codice=?,nome=?,tipo=?,capacita=?,attiva=?,ordinamento=?,responsabile_volunteer_id=?,responsabile_nome=?,note=?,updated_at=NOW() WHERE id=? AND event_id=?")
      ->execute([$code,$name,$type,$cap,$active,$order,$resp['id']??null,PmaFase1::volunteerName($resp),trim($_POST['note']??'')?:null,$id,$eventId]);
    }else{
      $pdo->prepare("INSERT INTO pma_aree(sync_uuid,comitato_id,event_id,codice,nome,tipo,capacita,attiva,ordinamento,responsabile_volunteer_id,responsabile_nome,note,client_request_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())")
      ->execute([PmaFase1::uuid(),PmaFase0::tenantId(),$eventId,$code,$name,$type,$cap,$active,$order,$resp['id']??null,PmaFase1::volunteerName($resp),trim($_POST['note']??'')?:null,$requestId]);$id=(int)$pdo->lastInsertId();
    }
    $cfg=PmaFase1::config($pdo,$eventId);PmaFase1::history($pdo,$eventId,$cfg?(int)$cfg['id']:null,'AREA',['area_id'=>$id,'codice'=>$code,'capacita'=>$cap,'attiva'=>$active],$requestId);
    $message='Area PMA salvata.';$auditAction='pma1_area_save';$auditId=$id;
} elseif ($postAction==='pma1_position_save') {
    if(!PmaFase1::canCommand())throw new RuntimeException('Solo responsabile/admin può modificare le postazioni.');
    $id=(int)($_POST['postazione_id']??0);$areaId=(int)($_POST['area_id']??0);$area=PmaFase1::area($pdo,$areaId,$eventId,true);if(!$area)throw new RuntimeException('Area non valida.');
    $code=strtoupper(preg_replace('/[^A-Z0-9_-]/','',trim($_POST['codice']??'')));$name=trim($_POST['nome']??'');$state=$_POST['stato']??'LIBERA';
    if($code===''||$name===''||!in_array($state,PmaFase1::STATI_POSTAZIONE,true))throw new RuntimeException('Postazione non valida.');
    if($id>0){$old=PmaFase1::position($pdo,$id,$eventId,true);if(!$old)throw new RuntimeException('Postazione non trovata.');
      $s=$pdo->prepare("SELECT COUNT(*) FROM pma_assegnazioni WHERE postazione_id=? AND fine_at IS NULL");$s->execute([$id]);
      if((int)$s->fetchColumn()>0&&$state!=='OCCUPATA')throw new RuntimeException('Postazione occupata: rilascia prima il paziente.');
      $pdo->prepare("UPDATE pma_postazioni SET area_id=?,codice=?,nome=?,stato=?,note=?,updated_at=NOW() WHERE id=? AND event_id=?")->execute([$areaId,$code,$name,$state,trim($_POST['note']??'')?:null,$id,$eventId]);
    }else{
      if($state==='OCCUPATA')throw new RuntimeException('Una nuova postazione non può nascere occupata.');
      $pdo->prepare("INSERT INTO pma_postazioni(sync_uuid,comitato_id,event_id,area_id,codice,nome,stato,note,client_request_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,NOW(),NOW())")
      ->execute([PmaFase1::uuid(),PmaFase0::tenantId(),$eventId,$areaId,$code,$name,$state,trim($_POST['note']??'')?:null,$requestId]);$id=(int)$pdo->lastInsertId();
    }
    $message='Postazione salvata.';$auditAction='pma1_position_save';$auditId=$id;
} elseif ($postAction==='pma1_position_status') {
    if(!PmaFase1::canOperate())throw new RuntimeException('Permesso operativo negato.');
    $id=(int)($_POST['postazione_id']??0);$state=$_POST['stato']??'';$pos=PmaFase1::position($pdo,$id,$eventId,true);
    if(!$pos||!in_array($state,['LIBERA','PULIZIA','FUORI_SERVIZIO'],true))throw new RuntimeException('Stato postazione non valido.');
    $s=$pdo->prepare("SELECT COUNT(*) FROM pma_assegnazioni WHERE postazione_id=? AND fine_at IS NULL");$s->execute([$id]);
    if((int)$s->fetchColumn()>0)throw new RuntimeException('Postazione occupata.');
    $pdo->prepare("UPDATE pma_postazioni SET stato=?,updated_at=NOW() WHERE id=? AND event_id=?")->execute([$state,$id,$eventId]);
    $message='Stato postazione aggiornato.';$auditAction='pma1_position_status';$auditId=$id;
} elseif ($postAction==='pma1_team_save') {
    if(!PmaFase1::canCommand())throw new RuntimeException('Solo responsabile/admin può gestire équipe e turni.');
    $id=(int)($_POST['equipe_id']??0);$v=$vol($_POST['volunteer_id']??0);if(!$v)throw new RuntimeException('Seleziona un volontario assegnato all’evento.');
    $fun=$_POST['funzione']??'';$state=$_POST['stato']??'PRESENTE';if(!in_array($fun,PmaFase1::FUNZIONI,true)||!in_array($state,PmaFase1::STATI_EQUIPE,true))throw new RuntimeException('Funzione/stato équipe non valido.');
    $areaId=(int)($_POST['area_id']??0);if($areaId>0&&!PmaFase1::area($pdo,$areaId,$eventId))throw new RuntimeException('Area équipe non valida.');
    $start=$dt($_POST['turno_inizio']??'',true);$end=$dt($_POST['turno_fine']??'',true);if($start&&$end&&$end<$start)throw new RuntimeException('Fine turno precedente a inizio.');
    if($id>0){
      [$w,$p]=[PmaFase0::isHub()?'comitato_id=?':'1=1',PmaFase0::isHub()?[PmaFase0::tenantId()]:[]];
      $s=$pdo->prepare("SELECT id FROM pma_equipe WHERE id=? AND event_id=? AND $w FOR UPDATE");$s->execute(array_merge([$id,$eventId],$p));if(!$s->fetch())throw new RuntimeException('Turno non trovato.');
      $pdo->prepare("UPDATE pma_equipe SET volunteer_id=?,volunteer_nome=?,funzione=?,area_id=?,turno_inizio=?,turno_fine=?,stato=?,note=?,updated_at=NOW() WHERE id=? AND event_id=?")
      ->execute([(int)$v['id'],PmaFase1::volunteerName($v),$fun,$areaId?:null,$start,$end,$state,trim($_POST['note']??'')?:null,$id,$eventId]);
    }else{
      $pdo->prepare("INSERT INTO pma_equipe(sync_uuid,comitato_id,event_id,volunteer_id,volunteer_nome,funzione,area_id,turno_inizio,turno_fine,stato,note,client_request_id,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())")
      ->execute([PmaFase1::uuid(),PmaFase0::tenantId(),$eventId,(int)$v['id'],PmaFase1::volunteerName($v),$fun,$areaId?:null,$start,$end,$state,trim($_POST['note']??'')?:null,$requestId]);$id=(int)$pdo->lastInsertId();
    }
    $message='Équipe/turno salvato.';$auditAction='pma1_team_save';$auditId=$id;
} elseif ($postAction==='pma1_assign_patient') {
    $patientId=(int)($_POST['paziente_id']??0);$positionId=(int)($_POST['postazione_id']??0);
    PmaFase1::assignPatient($pdo,$patientId,$eventId,$positionId,trim($_POST['motivo']??''),isset($_POST['override']),$requestId);
    $message='Paziente assegnato alla postazione.';$auditAction='pma1_assign_patient';$auditId=$patientId;
} elseif ($postAction==='pma1_release_patient') {
    if(!PmaFase1::canOperate())throw new RuntimeException('Permesso operativo negato.');
    $patientId=(int)($_POST['paziente_id']??0);$patient=PmaFase0::patient($pdo,$patientId,$eventId,true);if(!$patient)throw new RuntimeException('Paziente non trovato.');
    PmaFase1::releasePatient($pdo,$patientId,$eventId,trim($_POST['motivo']??'')?:'Rilascio manuale');
    $message='Postazione rilasciata e messa in pulizia.';$auditAction='pma1_release_patient';$auditId=$patientId;
} elseif ($postAction==='pma1_queue_save') {
    if(!PmaFase1::canOperate())throw new RuntimeException('Permesso operativo negato.');
    $patientId=(int)($_POST['paziente_id']??0);$v=$vol($_POST['assigned_volunteer_id']??0);
    PmaFase1::setQueue($pdo,$patientId,$eventId,$_POST['queue_status']??'',$dt($_POST['next_reassessment_at']??'',true),$v?(int)$v['id']:null,PmaFase1::volunteerName($v));
    $message='Coda paziente aggiornata.';$auditAction='pma1_queue_save';$auditId=$patientId;
} else {
    throw new RuntimeException('Azione Fase 1 non riconosciuta.');
}
$pdo->commit();
User::audit($auditAction,'pma',$auditId,'evento='.$eventId);
