<?php
// Azioni Fase 3 incluse da pma.php dentro il controllo CSRF/evento esistente,
// come pma_fase1_actions.php / pma_fase2_actions.php. Contesto atteso: $pdo,
// $eventId, $postAction (prefisso pma3_), $requestId (client_request_id
// validato o null). Qui: transazione, idempotenza su client_request_id,
// audit senza dati clinici (solo id, tipo azione, stati/tipi enum, codice
// modulo non sensibile). Nessun invio esterno: le comunicazioni sono solo
// registrate.
// Integrazione in pma.php (da fare nel pacchetto UI/sync, non in questo backend):
//   require_once __DIR__ . '/classes/PmaFase3.php';
//   PmaFase3::ensureSchema($pdo); // oltre a Fase1/Fase2
//   if (strpos($postAction,'pma3_')===0) include __DIR__ . '/pma_fase3_actions.php';
if (!isset($pdo, $eventId, $postAction)) throw new RuntimeException('Contesto PMA non valido.');
if (!class_exists('PmaFase3', false)) require_once __DIR__ . '/classes/PmaFase3.php';
if (method_exists('User', 'enforceTenantSession')) User::enforceTenantSession();

$pma3Tables = [
    'pma3_evacuazione_save' => 'pma_evacuazioni',
    'pma3_evacuazione_transition' => 'pma_evacuazioni',
    'pma3_handover_save' => 'pma_handover',
    'pma3_handover_confirm' => 'pma_handover',
    'pma3_logistica_item_save' => 'pma_logistica_items',
    'pma3_logistica_movimento' => 'pma_logistica_movimenti',
    'pma3_comunicazione_save' => 'pma_comunicazioni',
    'pma3_modulo_issue' => 'pma_moduli_cartacei',
    'pma3_modulo_transition' => 'pma_moduli_cartacei',
    'pma3_trascrizione_save' => 'pma_trascrizioni_cartacee',
    'pma3_trascrizione_verify' => 'pma_trascrizioni_cartacee',
];
if (!isset($pma3Tables[$postAction])) throw new RuntimeException('Azione Fase 3 non riconosciuta.');

PmaFase3::ensureSchema($pdo);
// Riverifica evento/PMA/tenant anche qui (Protezione Civile bloccata a monte,
// evento Terminato non scrivibile): mai fidarsi solo del contesto UI.
PmaFase3::assertEvent($pdo, (int)$eventId, true);

$pdo->beginTransaction();

$pma3In = $_POST;
$pma3Resolve = static function ($table, $uuidCol, $id) use ($pdo, $eventId) {
    if ((int)$id <= 0) return null;
    $st=$pdo->prepare("SELECT $uuidCol FROM $table WHERE id=? AND event_id=? LIMIT 1");
    $st->execute([(int)$id,(int)$eventId]); $v=$st->fetchColumn(); return $v ?: null;
};
if (empty($pma3In['paziente_id']) && !empty($pma3In['codice_pma'])) {
    $st=$pdo->prepare("SELECT id FROM pma_pazienti WHERE event_id=? AND codice_pma=? LIMIT 1");
    $st->execute([(int)$eventId,trim((string)$pma3In['codice_pma'])]); $pma3In['paziente_id']=(int)($st->fetchColumn() ?: 0);
}
foreach ([['evacuazione_id','pma_evacuazioni','evacuazione_uuid'],['handover_id','pma_handover','handover_uuid'],
 ['item_id','pma_logistica_items','item_uuid'],['modulo_id','pma_moduli_cartacei','modulo_uuid'],
 ['trascrizione_id','pma_trascrizioni_cartacee','trascrizione_uuid']] as [$idKey,$table,$uuidKey]) {
    if (empty($pma3In[$uuidKey]) && !empty($pma3In[$idKey])) {
        $uuid=$pma3Resolve($table,$uuidKey,$pma3In[$idKey]);
        if (!$uuid) throw new RuntimeException('Record Fase 3 non trovato in questo evento/tenant.');
        $pma3In[$uuidKey]=$uuid;
    }
}
$pma3Map = static function ($from,$to) use (&$pma3In) {
    if (empty($pma3In[$to]) && isset($pma3In[$from]) && $pma3In[$from] !== '') $pma3In[$to]=$pma3In[$from];
};
foreach ([['destinazione_nome','destinazione_richiesta'],['mezzo_codice','mezzo_testo'],
 ['equipaggio','equipaggio_testo'],['scorta_minima','soglia_minima'],['ubicazione','fonte_dettaglio'],
 ['riferimento','documento_ref'],['da','mittente'],['a','destinatario'],['testo','messaggio'],
 ['situazione','sbar_s'],['background','sbar_b'],['valutazione','sbar_a'],['raccomandazione','sbar_r'],
 ['destinatario','ricevente_nome'],['confermata_da','conferma_by'],
 ['assegnato_a_volunteer_id','issued_to_volunteer_id'],['modulo_codice','codice_modulo'],
 ['testo','contenuto'],['note_discrepanze','conflitto_note'],['note_discrepanze','verifica_note']] as [$a,$b]) $pma3Map($a,$b);
if (!empty($pma3In['codice_missione'])) $pma3In['note']=trim(($pma3In['note']??'').' Codice missione: '.$pma3In['codice_missione']);
if (!empty($pma3In['mezzo_tipo'])) $pma3In['mezzo_testo']=trim($pma3In['mezzo_tipo'].' '.($pma3In['mezzo_testo']??''));
$pma3In['stato'] = ['PIANIFICATA'=>'RICHIESTA','PRONTA'=>'PRONTO_CARICO','PARTITA'=>'PARTITO','ARRIVATA'=>'ARRIVATO','CONSEGNATA'=>'CONSEGNATO','SOSPESA'=>'IN_ATTESA_ACCETTAZIONE'][$pma3In['stato']??''] ?? ($pma3In['stato']??null);
$pma3In['priorita'] = ['ALTA'=>'P1','MEDIA'=>'P2','BASSA'=>'P3'][$pma3In['priorita']??''] ?? ($pma3In['priorita']??null);
if (($pma3In['canale']??'')==='VERBALE' || ($pma3In['canale']??'')==='DI_PERSONA') $pma3In['canale']='DIRETTA';
$pma3In['direzione'] = ['OUT'=>'IN_USCITA','IN'=>'IN_ENTRATA'][$pma3In['direzione']??''] ?? ($pma3In['direzione']??null);
if ($postAction==='pma3_comunicazione_save') {
    $obj=strtoupper(trim((string)($pma3In['oggetto']??'')));
    $pma3In['oggetto_tipo']=in_array($obj,PmaFase3::OGGETTI_COMUNICAZIONE,true)?$obj:'ALTRO';
    if ($obj!=='' && !in_array($obj,PmaFase3::OGGETTI_COMUNICAZIONE,true))
        $pma3In['messaggio']='Oggetto: '.trim((string)$pma3In['oggetto'])."\n".($pma3In['messaggio']??'');
    $cs=strtoupper((string)($pma3In['stato']??''));
    $pma3In['richiamata_stato']=$cs==='DA_RICHIAMARE'?'DA_RICHIAMARE':($cs==='CHIUSA'?'RICHIAMATA':'NON_NECESSARIA');
    if ($pma3In['richiamata_stato']==='DA_RICHIAMARE' && empty($pma3In['richiamata_at']))
        $pma3In['richiamata_at']=date('Y-m-d H:i:s',time()+3600);
    if ($cs==='CHIUSA' && empty($pma3In['esito'])) $pma3In['esito']='Chiusa';
    unset($pma3In['stato']);
}
if ($postAction==='pma3_logistica_item_save') {
    $cat=strtoupper(trim((string)($pma3In['categoria']??'')));
    if (!in_array($cat,PmaFase3::CATEGORIE_LOGISTICA,true)) {
        $pma3In['categoria']=strpos($cat,'OSSIG')!==false?'OSSIGENO_BOMBOLA':(strpos($cat,'FARM')!==false?'FARMACO_RIFERIMENTO':(strpos($cat,'DISP')!==false?'DISPOSITIVO':(strpos($cat,'CRIT')!==false?'MATERIALE_CRITICO':'CONSUMABILE')));
    }
    if (isset($pma3In['quantita'])) $pma3In['quantita_iniziale']=$pma3In['quantita'];
}
if ($postAction==='pma3_logistica_movimento') {
    $pma3In['tipo']=['SCARTO'=>'SCARICO','RETTIFICA'=>'CORREZIONE'][$pma3In['tipo']??''] ?? ($pma3In['tipo']??null);
    if (($pma3In['tipo']??'')==='CORREZIONE' && empty($pma3In['delta'])) $pma3In['delta']=$pma3In['quantita']??null;
    $loc=trim((($pma3In['da_ubicazione']??'')?'Da: '.$pma3In['da_ubicazione'].' ':'').(($pma3In['a_ubicazione']??'')?'A: '.$pma3In['a_ubicazione']:''));
    if ($loc!=='') $pma3In['note']=trim(($pma3In['note']??'').' '.$loc);
}
if ($postAction==='pma3_handover_confirm') {
    $pma3In['conferma_stato']='CONFERMATA';
    if (!empty($pma3In['readback'])) $pma3In['note']=trim(($pma3In['note']??'').' Readback: '.$pma3In['readback']);
}
if ($postAction==='pma3_trascrizione_save') {
    if (empty($pma3In['tipo_dato'])) $pma3In['tipo_dato']='NOTA';
    if (empty($pma3In['clinical_at'])) $pma3In['clinical_at']=date('Y-m-d H:i:s');
}
if ($postAction==='pma3_trascrizione_verify' && ($pma3In['esito']??'')==='RESPINTA') $pma3In['esito']='CONFLITTO';
if ($postAction==='pma3_modulo_transition' && !empty($pma3In['note']) && empty($pma3In['motivo'])) $pma3In['motivo']=$pma3In['note'];
if ($postAction==='pma3_evacuazione_transition' && !empty($pma3In['note']) && empty($pma3In['motivo_transizione'])) $pma3In['motivo_transizione']=$pma3In['note'];

try {
    // Idempotenza: stesso client_request_id gia' registrato = nessun secondo
    // insert (per il batch moduli il request id sta sulla prima riga).
    $pma3Existing = PmaFase3::findByRequestId($pdo, $pma3Tables[$postAction], $requestId ?? null);
    if ($pma3Existing) {
        $pdo->commit();
        $message = 'Registrazione gia presente (invio duplicato ignorato).';
        User::audit($postAction . '_duplicato', 'pma', (int)$pma3Existing['id'], 'evento=' . $eventId);
        return;
    }

    $auditDetails = 'evento=' . $eventId;
    $auditEntity = 'pma';
    $auditId = (int)($_POST['paziente_id'] ?? 0);
    $r = null;

    if ($postAction === 'pma3_evacuazione_save') {
        $r = PmaFase3::saveEvacuation($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Evacuazione registrata (' . $r['stato'] . ').';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' evacuazione_id=' . $r['id'] . ' stato=' . $r['stato'];
    } elseif ($postAction === 'pma3_evacuazione_transition') {
        $r = PmaFase3::transitionEvacuation($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Evacuazione: ' . $r['stato_precedente'] . ' -> ' . $r['stato'] . ' (storico append-only).';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' evacuazione_id=' . $r['id'] . ' stato=' . $r['stato'];
    } elseif ($postAction === 'pma3_handover_save') {
        $r = PmaFase3::saveHandover($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Handover registrato (conferma: ' . $r['conferma_stato'] . ').';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' handover_id=' . $r['id'] . ' conferma=' . $r['conferma_stato'];
    } elseif ($postAction === 'pma3_handover_confirm') {
        $r = PmaFase3::confirmHandover($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Handover ' . strtolower($r['conferma_stato']) . ' (storico append-only).';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' handover_id=' . $r['id'] . ' conferma=' . $r['conferma_stato'];
    } elseif ($postAction === 'pma3_logistica_item_save') {
        $r = PmaFase3::saveLogisticsItem($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Item logistico salvato (' . $r['codice'] . ', ' . $r['stato'] . ').';
        $auditId = $r['id'];
        $auditDetails .= ' item_id=' . $r['id'] . ' stato=' . $r['stato'];
    } elseif ($postAction === 'pma3_logistica_movimento') {
        $r = PmaFase3::logisticsMovement($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Movimento logistico registrato (' . $r['tipo'] . '). Giacenza attuale: ' . $r['saldo_dopo'] . '.';
        $auditId = $r['id'];
        $auditDetails .= ' movimento_id=' . $r['id'] . ' tipo=' . $r['tipo'];
    } elseif ($postAction === 'pma3_comunicazione_save') {
        $r = PmaFase3::saveCommunication($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Comunicazione registrata (nessun invio esterno effettuato).';
        if ($r['richiamata_stato'] === 'DA_RICHIAMARE') $message .= ' Richiamata programmata.';
        $auditId = $r['id'];
        $auditDetails .= ' comunicazione_id=' . $r['id'] . ' oggetto=' . $r['oggetto_tipo']
            . ' richiamata=' . $r['richiamata_stato'];
    } elseif ($postAction === 'pma3_modulo_issue') {
        $r = PmaFase3::issuePaperForms($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $first = $r['moduli'][0] ?? null;
        $last = $r['moduli'][count($r['moduli']) - 1] ?? null;
        $message = 'Moduli cartacei emessi: ' . $r['quantita'] .
            ($first ? ' (' . $first['codice'] . ($last && $last['codice'] !== $first['codice']
                ? ' - ' . $last['codice'] : '') . ')' : '') . '.';
        $auditId = $first ? (int)$first['id'] : 0;
        $auditDetails .= ' moduli=' . $r['quantita'] . ' prefisso=' . $r['prefisso'];
    } elseif ($postAction === 'pma3_modulo_transition') {
        $r = PmaFase3::transitionPaperForm($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Modulo ' . $r['codice'] . ': ' . $r['stato_precedente'] . ' -> ' . $r['stato'] . '.';
        $auditId = $r['id'];
        $auditDetails .= ' modulo=' . $r['codice'] . ' stato=' . $r['stato'];
    } elseif ($postAction === 'pma3_trascrizione_save') {
        $r = PmaFase3::saveTranscription($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Trascrizione modulo ' . $r['codice_modulo'] . ' registrata: ' . $r['stato'] . '.';
        if ($r['stato'] === 'DUPLICATO') $message .= ' Duplicato riconosciuto, nessuna riga diario aggiunta.';
        if ($r['stato'] === 'CONFLITTO') $message .= ' Conflitto da verificare, nessuna riga diario aggiunta.';
        if (!empty($r['diario_id'])) $message .= ' Riga diario clinico creata (ora clinica dichiarata).';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' trascrizione_id=' . $r['id'] . ' modulo=' . $r['codice_modulo']
            . ' stato=' . $r['stato'] . ' diario=' . (!empty($r['diario_id']) ? '1' : '0');
    } elseif ($postAction === 'pma3_trascrizione_verify') {
        $r = PmaFase3::verifyTranscription($pdo, (int)$eventId, $pma3In, $requestId ?? null);
        $message = 'Trascrizione verificata: ' . $r['stato'] . ' (storico append-only).';
        $auditEntity = 'pma_paziente'; $auditId = $r['paziente_id'];
        $auditDetails .= ' trascrizione_id=' . $r['id'] . ' stato=' . $r['stato']
            . ' diario=' . (!empty($r['diario_id']) ? '1' : '0');
    }

    $pdo->commit();
    User::audit($postAction, $auditEntity, $auditId, $auditDetails);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}
