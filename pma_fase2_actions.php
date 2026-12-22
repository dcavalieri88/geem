<?php
// Azioni Fase 2 incluse da pma.php dentro il controllo CSRF/evento esistente,
// come pma_fase1_actions.php. Contesto atteso: $pdo, $eventId, $postAction
// (prefisso pma2_), $requestId (client_request_id validato o null).
// Qui: transazione, idempotenza su client_request_id, audit senza valori
// clinici dettagliati (solo id, tipo azione, codici e flag).
// Integrazione in pma.php (da fare nel pacchetto UI, non in questo backend):
//   require_once __DIR__ . '/classes/PmaFase2.php';
//   PmaFase2::ensureSchema($pdo); // al posto di/oltre a PmaFase1::ensureSchema
//   if (strpos($postAction,'pma2_')===0) include __DIR__ . '/pma_fase2_actions.php';
if (!isset($pdo, $eventId, $postAction)) throw new RuntimeException('Contesto PMA non valido.');
if (!class_exists('PmaFase2', false)) require_once __DIR__ . '/classes/PmaFase2.php';
if (method_exists('User', 'enforceTenantSession')) User::enforceTenantSession();


// Adapter UI Fase2 -> backend canonico.
$pma2Aliases=['pma2_procedure_save'=>'pma2_procedura_save','pma2_procedure_close'=>'pma2_procedura_chiudi','pma2_oxygen_save'=>'pma2_ossigeno_save','pma2_oxygen_stop'=>'pma2_ossigeno_stop','pma2_vulnerable_save'=>'pma2_vulnerabilita_save','pma2_drug_prescribe'=>'pma2_prescrivi','pma2_drug_administer'=>'pma2_somministra','pma2_stock_movement'=>'pma2_stock_movimento','pma2_family_save'=>'pma2_familiare_save','pma2_family_update'=>'pma2_familiare_update','pma2_consent_save'=>'pma2_consenso_save'];
if(isset($pma2Aliases[$postAction])) $postAction=$pma2Aliases[$postAction];
$_POST['sanitario_volunteer_id']=$_POST['operatore_id']??$_POST['sanitario_volunteer_id']??'';
$_POST['assistente_volunteer_id']=$_POST['assistente_id']??'';
$_POST['medico_volunteer_id']=$_POST['medico_id']??'';
$_POST['somministratore_volunteer_id']=$_POST['somministratore_id']??'';
$_POST['doppio_controllo_volunteer_id']=$_POST['doppio_controllo_id']??'';
$_POST['testimone_volunteer_id']=$_POST['testimone_id']??$_POST['testimone_scarto_id']??$_POST['testimone_volunteer_id']??'';
$_POST['catalogo_id']=$_POST['drug_catalog_id']??$_POST['catalogo_id']??'';
if($postAction==='pma2_triage_save'){ $_POST['triage_nuovo']=$_POST['codice_triage']??''; $_POST['criteri']=isset($_POST['criteri'])&&is_array($_POST['criteri'])?implode(', ',$_POST['criteri']):($_POST['criteri']??''); $_POST['rivalutazione_at']=$_POST['recorded_at']??''; if(!empty($_POST['next_reassessment_min'])) $_POST['prossima_rivalutazione_at']=date('Y-m-d H:i:s',time()+(int)$_POST['next_reassessment_min']*60); }
if($postAction==='pma2_abcde_save'){ $m=['frequenza_respiratoria'=>'b_frequenza_respiratoria','spo2'=>'b_spo2','etco2'=>'b_etco2','frequenza_cardiaca'=>'c_frequenza_cardiaca','pa_sistolica'=>'c_pa_sistolica','pa_diastolica'=>'c_pa_diastolica','refill_sec'=>'c_refill_secondi','emorragia'=>'c_emorragia','avpu'=>'d_avpu','gcs_e'=>'d_gcs_occhi','gcs_v'=>'d_gcs_verbale','gcs_m'=>'d_gcs_motorio','glicemia'=>'d_glicemia','dolore'=>'d_dolore','temperatura'=>'e_temperatura','vie_aeree'=>'a_vie_aeree','manovre_a'=>'a_manovre','c_spine'=>'a_c_spine','fio2'=>'b_fio2_percent','valutazione_b'=>'b_valutazione','valutazione_c'=>'c_valutazione','accesso_vascolare'=>'c_accesso_vascolare','pupille'=>'d_pupille_testo','deficit'=>'d_deficit','valutazione_e'=>'e_valutazione','protezione_termica'=>'e_protezione_termica']; foreach($m as $a=>$b) $_POST[$b]=$_POST[$a]??''; $_POST['b_su_ossigeno']=(($_POST['spo2_contesto']??'')==='O2')?'1':'0'; $_POST['valutazione_at']=$_POST['recorded_at']??''; $_POST['d_coscienza_news2']=$_POST['coscienza_news2']??(($_POST['avpu']??'')==='Alert'?'ALERT':''); }
if($postAction==='pma2_procedura_save'){ $_POST['descrizione']=$_POST['dettagli']??''; $_POST['inizio_at']=$_POST['recorded_at']??''; }
if($postAction==='pma2_ossigeno_save'){ $_POST['tipo_registrazione']=!empty($_POST['bombola_codice'])&&empty($_POST['dispositivo'])?'BOMBOLA_DICHIARATA':'TERAPIA_PAZIENTE'; $_POST['fio2_percent']=$_POST['fio2']??''; $_POST['peep_cmh2o']=$_POST['peep']??''; $_POST['target_spo2_testo']=$_POST['target_spo2']??''; $_POST['inizio_at']=$_POST['recorded_at']??''; }
if($postAction==='pma2_vulnerabilita_save'){ foreach(['minore','anziano_fragile','gravidanza','disabilita','barriera_linguistica','salute_mentale','senza_dimora','vittima_violenza','dipendenze','isolamento','altro'] as $f) $_POST[$f]=in_array($f,(array)($_POST['flags']??[]),true)?'1':'0'; $_POST['note_riservate']=$_POST['note']??''; $_POST['necessita_interprete']=!empty($_POST['interprete'])?'1':'0'; $_POST['accompagnatore_necessario']=!empty($_POST['accompagnatore_presente'])?'1':'0'; }
if($postAction==='pma2_prescrivi'){ $_POST['farmaco']=$_POST['farmaco_nome']??''; $_POST['via_somministrazione']=$_POST['via']??''; $_POST['data_ora_prescrizione']=$_POST['recorded_at']??''; if(empty($_POST['indicazione'])) $_POST['indicazione']='Indicazione registrata dal medico in scheda clinica.'; }
if($postAction==='pma2_somministra'){ $_POST['data_ora_somministrazione']=$_POST['recorded_at']??''; $_POST['quantita_somministrata']=$_POST['quantita_usata']??''; $_POST['quantita_spreco']=$_POST['quantita_scarto']??''; $_POST['doppio_controllo_conferma']=!empty($_POST['doppio_controllo_id'])?'1':''; if(!empty($_POST['stock_id'])){} elseif(!empty($_POST['lotto'])){ /* stock selezionato in UI se presente */ } }
if(in_array($postAction,['pma2_prescrivi','pma2_somministra'],true)&&!empty($_POST['allergie_verificate'])){ $st=$pdo->prepare("SELECT allergie FROM pma_pazienti WHERE id=?"); $pid=(int)($_POST['paziente_id']??0); if($postAction==='pma2_somministra'&&!$pid){ $q=$pdo->prepare("SELECT paziente_id FROM pma_prescrizioni WHERE id=?"); $q->execute([(int)($_POST['prescrizione_id']??0)]); $pid=(int)$q->fetchColumn(); } $st->execute([$pid]); $_POST['allergia_check_stato']=trim((string)$st->fetchColumn())!==''?'VERIFICATA_CON_ALLERGIE':'VERIFICATA_NESSUNA_NOTA'; }
if($postAction==='pma2_stock_movimento'){ $tm=['CARICO'=>'CARICO','SCARICO'=>'SCARICO_MANUALE','SCARTO'=>'SPRECO','RETTIFICA'=>'CORREZIONE_INVENTARIO']; $_POST['tipo']=$tm[$_POST['tipo_movimento']??'']??($_POST['tipo']??''); }

$pma2Tables = [
    'pma2_triage_save' => 'pma_triage_history',
    'pma2_abcde_save' => 'pma_abcde',
    'pma2_procedura_save' => 'pma_procedure',
    'pma2_ossigeno_save' => 'pma_ossigeno',
    'pma2_vulnerabilita_save' => 'pma_vulnerabilita',
    'pma2_catalogo_save' => 'pma_farmaci_catalogo',
    'pma2_stock_dichiara' => 'pma_farmaci_stock',
    'pma2_stock_movimento' => 'pma_farmaci_movimenti',
    'pma2_prescrivi' => 'pma_prescrizioni',
    'pma2_somministra' => 'pma_somministrazioni','pma2_familiare_save'=>'pma_familiari','pma2_familiare_update'=>'pma_familiari','pma2_consenso_save'=>'pma_consensi','pma2_procedura_chiudi'=>'pma_procedure','pma2_ossigeno_stop'=>'pma_ossigeno','pma2_next_reassessment'=>'pma_triage_history',
];
if (!isset($pma2Tables[$postAction])) throw new RuntimeException('Azione Fase 2 non riconosciuta.');

PmaFase2::ensureSchema($pdo);
$pdo->beginTransaction();
// Idempotenza: stesso client_request_id gia' registrato = nessun secondo insert,
// nessun secondo scarico stock. Il form deve inviare sempre un UUID nuovo.
$pma2Existing = PmaFase2::findByRequestId($pdo, $pma2Tables[$postAction], $requestId ?? null);
if (!$pma2Existing && $postAction === 'pma2_catalogo_save' && !empty($requestId)) {
    // Gli aggiornamenti catalogo tracciano il request id nella history.
    $st = $pdo->prepare("SELECT catalogo_id AS id FROM pma_farmaci_catalogo_history WHERE client_request_id=? LIMIT 1");
    $st->execute([$requestId]);
    $pma2Existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
if ($pma2Existing) {
    $pdo->commit();
    $message = 'Registrazione gia presente (invio duplicato ignorato).';
    User::audit($postAction . '_duplicato', 'pma', (int)$pma2Existing['id'], 'evento=' . $eventId);
    return;
}


if($postAction==='pma2_stock_movimento'&&empty($_POST['stock_id'])&&!empty($_POST['catalogo_id'])){ $q=$pdo->prepare("SELECT id FROM pma_farmaci_stock WHERE event_id=? AND catalogo_id=? AND COALESCE(lotto,'')=? ORDER BY id DESC LIMIT 1"); $q->execute([$eventId,(int)$_POST['catalogo_id'],(string)($_POST['lotto']??'')]); $_POST['stock_id']=(int)$q->fetchColumn(); if(!$_POST['stock_id']) throw new RuntimeException('Stock non dichiarato per catalogo/lotto: dichiara prima lo stock PMA.'); }
$auditDetails='evento='.$eventId; $auditEntity = 'pma'; $auditId=(int)($_POST['paziente_id']??0);
if($postAction==='pma2_next_reassessment'){ $r=PmaFase2::nextReassessment($pdo,$eventId,$_POST); $message='Prossima rivalutazione programmata.'; }
elseif($postAction==='pma2_procedura_chiudi'){ $r=PmaFase2::closeProcedure($pdo,$eventId,$_POST,$requestId??null); $message='Procedura chiusa con storico append-only.'; }
elseif($postAction==='pma2_ossigeno_stop'){ $r=PmaFase2::stopOxygen($pdo,$eventId,$_POST,$requestId??null); $message='Terapia ossigeno terminata.'; }
elseif($postAction==='pma2_familiare_save'){ $r=PmaFase2::saveFamily($pdo,$eventId,$_POST,$requestId??null); $message='Familiare registrato.'; }
elseif($postAction==='pma2_familiare_update'){ $r=PmaFase2::updateFamily($pdo,$eventId,$_POST,$requestId??null); $message='Familiare aggiornato con storico.'; }
elseif($postAction==='pma2_consenso_save'){ $r=PmaFase2::saveConsent($pdo,$eventId,$_POST,$requestId??null); $message='Consenso/rifiuto registrato.'; }
else {}
if ($postAction === 'pma2_triage_save') {
    $r = PmaFase2::saveTriage($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Triage aggiornato: ' . $r['triage_precedente'] . ' -> ' . $r['triage_nuovo'] . ' (storia registrata).';
    $auditEntity = 'pma_paziente'; $auditId = (int)($_POST['paziente_id'] ?? 0);
    $auditDetails .= ' triage=' . $r['triage_nuovo'];
} elseif ($postAction === 'pma2_abcde_save') {
    $r = PmaFase2::saveAbcde($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Valutazione ABCDE registrata.';
    if (!empty($r['news2']['calcolabile'])) $message .= ' NEWS2 ' . $r['news2']['totale'] . ' (fascia ' . $r['news2']['fascia'] . ').';
    else $message .= ' NEWS2 non calcolato: ' . $r['news2']['motivo'];
    if (!empty($r['qsofa']['calcolabile'])) $message .= ' qSOFA ' . $r['qsofa']['totale'] . '.';
    $auditEntity = 'pma_paziente'; $auditId = (int)($_POST['paziente_id'] ?? 0);
    $auditDetails .= ' abcde_id=' . $r['id'];
} elseif ($postAction === 'pma2_procedura_save') {
    $r = PmaFase2::saveProcedure($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Procedura registrata.';
    $auditEntity = 'pma_paziente'; $auditId = (int)($_POST['paziente_id'] ?? 0);
    $auditDetails .= ' procedura_id=' . $r['id'] . ' tipo=' . $r['tipo'];
} elseif ($postAction === 'pma2_ossigeno_save') {
    $r = PmaFase2::saveOxygen($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Registrazione ossigeno salvata.';
    if ($r['autonomia_stimata_min'] !== null) $message .= ' Autonomia stimata dai dati inseriti: circa ' . $r['autonomia_stimata_min'] . ' minuti.';
    $auditId = (int)($_POST['paziente_id'] ?? 0) ?: $r['id'];
    $auditEntity = !empty($_POST['paziente_id']) ? 'pma_paziente' : 'pma';
    $auditDetails .= ' ossigeno_id=' . $r['id'] . ' tipo=' . $r['tipo_registrazione'];
} elseif ($postAction === 'pma2_vulnerabilita_save') {
    $r = PmaFase2::saveVulnerability($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Vulnerabilita aggiornata (versione ' . $r['versione'] . ', storia conservata).';
    $auditEntity = 'pma_paziente'; $auditId = (int)($_POST['paziente_id'] ?? 0);
    $auditDetails .= ' versione=' . $r['versione'];
} elseif ($postAction === 'pma2_catalogo_save') {
    $r = PmaFase2::saveCatalogItem($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Voce catalogo farmaci salvata.';
    $auditId = $r['id'];
    $auditDetails .= ' codice=' . $r['codice'] . ' scope=' . $r['scope'];
} elseif ($postAction === 'pma2_stock_dichiara') {
    $r = PmaFase2::declareStock($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Stock PMA dichiarato e caricato.';
    $auditId = $r['id'];
    $auditDetails .= ' stock_id=' . $r['id'];
} elseif ($postAction === 'pma2_stock_movimento') {
    $r = PmaFase2::stockMovement($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Movimento stock registrato. Giacenza attuale: ' . $r['saldo_dopo'] . '.';
    $auditId = $r['id'];
    $auditDetails .= ' tipo=' . $r['tipo'] . ' stock_id=' . (int)($_POST['stock_id'] ?? 0);
} elseif ($postAction === 'pma2_prescrivi') {
    $r = PmaFase2::prescribe($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Prescrizione registrata con indicazione e controllo allergie.';
    $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
    $auditDetails .= ' prescrizione_id=' . $r['id']
        . ' critico=' . $r['is_critico'] . ' stupefacente=' . $r['is_stupefacente'];
} elseif ($postAction === 'pma2_somministra') {
    $r = PmaFase2::administer($pdo, $eventId, $_POST, $requestId ?? null);
    $message = 'Somministrazione registrata in modo append-only.';
    if ($r['movimenti']) $message .= ' Stock PMA aggiornato con movimento tracciato.';
    $auditEntity = 'pma_prescrizione'; $auditId = $r['prescrizione_id'];
    $auditDetails .= ' paziente_id=' . $r['paziente_id']
        . ' critico=' . $r['is_critico'] . ' stupefacente=' . $r['is_stupefacente']
        . ' movimenti=' . count($r['movimenti']);
}
$pdo->commit();
User::audit($postAction, $auditEntity, $auditId, $auditDetails);
