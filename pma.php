<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/PmaFase0.php';
require_once __DIR__ . '/classes/PmaFase1.php';
require_once __DIR__ . '/classes/PmaFase2.php';
require_once __DIR__ . '/classes/PmaFase3.php';
require_once __DIR__ . '/classes/PmaFase4.php';
User::requirePmaAccess();

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
$eventId = (int)$_SESSION['active_event_id'];
$eventName = $_SESSION['active_event_name'] ?? 'Evento Attivo';
$userId = (int)$_SESSION['user_id'];
$userRole = $_SESSION['role'] ?? 'Volunteer';
$userName = $_SESSION['nome'] ?? 'Operatore';

$message = '';
$error = '';

$canRead = PmaFase0::canAggregate();
$canClinicalRead = PmaFase0::canClinicalRead();
$isVolunteer = !$canClinicalRead;
$canCreate = PmaFase0::canGate();
$canModify = PmaFase0::canClinicalWrite();
$canClose = PmaFase0::canClose();
$canExport = PmaFase0::canExport();
if (!$canRead) { http_response_code(403); exit('Accesso PMA negato per il tuo profilo.'); }

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

try { PmaFase1::ensureSchema($pdo); PmaFase2::ensureSchema($pdo); PmaFase3::ensureSchema($pdo); PmaFase4::ensureSchema($pdo); } catch (Throwable $e) { error_log('PMA Fase0 schema: '.$e->getMessage()); http_response_code(500); exit('Errore database PMA: nessuna lettura o scrittura eseguita.'); }
$eventRow = PmaFase0::event($pdo, $eventId, false);
if (!$eventRow) {
    unset($_SESSION['active_event_id'], $_SESSION['active_event_name'], $_SESSION['is_pma_active']);
    User::audit('pma_event_access_denied','pma',$eventId,'Evento non valido, PMA non attivo o tenant diverso');
    http_response_code(403); exit('Evento PMA non disponibile per il contesto corrente.');
}
$eventName = $eventRow['nome'] ?? $eventName;
$_SESSION['active_event_name'] = $eventName;
$volList = []; $mediciList = []; $infermieriList = [];
try {
    $volList = PmaFase0::clinicians($pdo, $eventId);
    foreach ($volList as $v) {
        $spec = strtolower($v['specializzazione'] ?? '');
        if (strpos($spec, 'medico') !== false) $mediciList[] = $v;
        if (strpos($spec, 'medico') !== false || strpos($spec, 'infermier') !== false) $infermieriList[] = $v;
    }
} catch (Throwable $ex) { $volList = []; }
$eventVolunteers=[]; try{$eventVolunteers=PmaFase1::eventVolunteers($pdo,$eventId);}catch(Throwable $ex){}
$squadreList = [];
try {
    $stmtSq = $pdo->prepare("SELECT id, nome_squadra, tipo_squadra, codice_squadra FROM event_squads WHERE event_id = ? ORDER BY nome_squadra");
    $stmtSq->execute([$eventId]); $squadreList = $stmtSq->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) { $squadreList = []; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token = $_POST['csrf_token'] ?? '';
    if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        $error = "Sessione non valida o richiesta bloccata per sicurezza.";
    } elseif (!PmaFase0::event($pdo, $eventId, true)) {
        $error = "Evento PMA non attivo o non modificabile nel contesto corrente.";
        User::audit('pma_write_denied','pma',$eventId,'Evento non valido per scrittura');
    } else {
        $postAction = $_POST['action'] ?? '';
        $requestId = PmaFase0::validRequestId($_POST['client_request_id'] ?? '');
        try {
            if (strpos($postAction,'pma4_')===0) { include __DIR__ . '/pma_fase4_actions.php'; } elseif (strpos($postAction,'pma3_')===0) { include __DIR__ . '/pma_fase3_actions.php'; } elseif (strpos($postAction,'pma2_')===0) { include __DIR__ . '/pma_fase2_actions.php'; } elseif (strpos($postAction,'pma1_')===0) {
                include __DIR__ . '/pma_fase1_actions.php';
            } elseif ($postAction === 'accettazione_gate') {
                if (!PmaFase0::canGate()) throw new RuntimeException('Accesso negato al gate PMA.');
                $gateClinician = PmaFase0::clinicianById($volList, (int)($_POST['operatore_gate_id'] ?? 0));
                if (!$gateClinician) throw new RuntimeException('Operatore di gate non assegnato a questo evento.');
                $cognome = trim($_POST['cognome'] ?? 'Ignoto'); $nome = trim($_POST['nome'] ?? 'Ignoto');
                if ($cognome === '') $cognome = 'Ignoto'; if ($nome === '') $nome = 'Ignoto';
                $cf = strtoupper(preg_replace('/\s+/', '', trim($_POST['codice_fiscale'] ?? '')));
                if ($cf !== '' && !preg_match('/^[A-Z0-9]{16}$/', $cf)) throw new RuntimeException('Codice fiscale non valido.');
                $dataNascita = trim($_POST['data_nascita'] ?? '') ?: null;
                if ($dataNascita !== null) {
                    $dt = DateTimeImmutable::createFromFormat('Y-m-d', $dataNascita);
                    if (!$dt || $dt->format('Y-m-d') !== $dataNascita || $dt > new DateTimeImmutable('today')) throw new RuntimeException('Data di nascita non valida.');
                }
                $sesso = $_POST['sesso'] ?? 'N.D.';
                $etaErr = null; $eta = PmaFase0::intInRange($_POST['eta_presunta'] ?? '', 0, 130, 'Età', $etaErr);
                $triage = $_POST['codice_triage'] ?? ''; $avpu = $_POST['stato_coscienza_avpu'] ?? 'Alert';
                $statoOperativo = $_POST['stato_paziente'] ?? 'IN_ATTESA';
                if ($etaErr) throw new RuntimeException($etaErr);
                if (!in_array($sesso, ['M','F','N.D.'], true) || !in_array($triage, ['P1','P2','P3','P0'], true)
                    || !in_array($avpu, ['Alert','Verbal','Pain','Unresponsive'], true)
                    || !in_array($statoOperativo, ['IN_ATTESA','IN_VISITA','ACCERTAMENTI','OSSERVAZIONE','PRONTO_USCITA'], true)) {
                    throw new RuntimeException('Dati gate non validi.');
                }
                if ($triage === 'P1') $statoOperativo = 'IN_VISITA';
                if ($cf && !$dataNascita) {
                    $months = ['A'=>1,'B'=>2,'C'=>3,'D'=>4,'E'=>5,'H'=>6,'L'=>7,'M'=>8,'P'=>9,'R'=>10,'S'=>11,'T'=>12];
                    $mChar = $cf[8] ?? ''; $dd = (int)substr($cf, 9, 2); if ($dd > 40) $dd -= 40;
                    $yy = (int)substr($cf, 6, 2); $y = $yy + ($yy > 30 ? 1900 : 2000);
                    if (isset($months[$mChar]) && checkdate($months[$mChar], $dd, $y)) $dataNascita = sprintf('%04d-%02d-%02d', $y, $months[$mChar], $dd);
                }
                if ($requestId) {
                    $stDupReq = $pdo->prepare("SELECT id,codice_pma FROM pma_pazienti WHERE client_request_id=? AND event_id=?");
                    $stDupReq->execute([$requestId,$eventId]); $already = $stDupReq->fetch(PDO::FETCH_ASSOC);
                    if ($already) { $message = 'Paziente già registrato con codice '.$already['codice_pma']; goto post_done; }
                }
                $duplicate = null;
                if ($cf !== '') {
                    $st = $pdo->prepare("SELECT id,codice_pma FROM pma_pazienti WHERE event_id=? AND codice_fiscale=? ORDER BY id DESC LIMIT 1");
                    $st->execute([$eventId,$cf]); $duplicate = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                } elseif (strcasecmp($cognome,'Ignoto') !== 0 && $dataNascita) {
                    $st = $pdo->prepare("SELECT id,codice_pma FROM pma_pazienti WHERE event_id=? AND LOWER(cognome)=LOWER(?) AND LOWER(nome)=LOWER(?) AND data_nascita=? ORDER BY id DESC LIMIT 1");
                    $st->execute([$eventId,$cognome,$nome,$dataNascita]); $duplicate = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if ($duplicate && empty($_POST['conferma_duplicato'])) {
                    throw new RuntimeException('Possibile duplicato già presente con codice '.$duplicate['codice_pma'].'. Verifica e conferma esplicitamente se è un altro paziente.');
                }
                $pdo->beginTransaction();
                $codicePma = null; $pazienteId = null;
                for ($attempt=0; $attempt<8; $attempt++) {
                    $codicePma = 'PMA-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(4)));
                    try {
                        $pdo->prepare("INSERT INTO pma_pazienti
                            (event_id,comitato_id,codice_pma,cognome,nome,codice_fiscale,data_nascita,sesso,eta_presunta,segni_particolari,is_contaminato,is_decontaminato,codice_triage_ingresso,codice_triage_attuale,stato_coscienza_avpu,mezzo_arrivo,stato_paziente,identita_stato,operatore_gate_id,operatore_gate_nome,client_request_id,ora_ingresso,created_at,updated_at)
                            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW(),NOW())")
                        ->execute([$eventId,PmaFase0::tenantId(),$codicePma,$cognome,$nome,$cf ?: null,$dataNascita,$sesso,$eta,trim($_POST['segni_particolari'] ?? '') ?: null,
                            isset($_POST['is_contaminato']) ? 1 : 0, isset($_POST['is_contaminato']) ? 0 : 1,$triage,$triage,$avpu,trim($_POST['mezzo_arrivo'] ?? '') ?: null,$statoOperativo,
                            (strcasecmp($cognome,'Ignoto')===0 && strcasecmp($nome,'Ignoto')===0) ? 'IGNOTA' : 'NOTA',
                            (int)$gateClinician['id'],trim($gateClinician['cognome'].' '.$gateClinician['nome']),$requestId]);
                        $pazienteId = (int)$pdo->lastInsertId(); break;
                    } catch (PDOException $e) {
                        if ($e->getCode() !== '23000' || $attempt === 7) throw $e;
                    }
                }
                $pdo->prepare("INSERT INTO pma_diario_clinico (paziente_id,codice_triage_momento,note_evoluzione,operatore_id,operatore_nome,operatore_ruolo,recorded_at) VALUES (?,?,?,?,?,?,NOW())")
                    ->execute([$pazienteId,$triage,'Ingresso al Gate PMA e primo triage. Stato operativo iniziale: '.$statoOperativo.'. Operatore gate: '.trim($gateClinician['cognome'].' '.$gateClinician['nome']),$userId,$userName,$userRole]);
                $pdo->commit();
                if(!empty($_POST['postazione_id'])){PmaFase1::assignPatient($pdo,$pazienteId,$eventId,(int)$_POST['postazione_id'],'Gate',isset($_POST['override_capacity']),$requestId);} $pdo->prepare("UPDATE pma_pazienti SET pma_queue_status=?,pma_queue_since=NOW() WHERE id=?")->execute([($statoOperativo==='PRONTO_USCITA'?'PRONTO_EVACUAZIONE':($statoOperativo==='IN_ATTESA'?'ATTESA_VALUTAZIONE':'IN_TRATTAMENTO')),$pazienteId]); User::audit('pma_gate_create','pma_paziente',$pazienteId,'codice='.$codicePma.' triage='.$triage);
                $message = 'Paziente registrato con codice '.$codicePma;
            } elseif (in_array($postAction, ['aggiorna_anagrafica_clinica','aggiorna_stato_e_triage','registra_diario','prescrivi_farmaco','somministra_terapia','correggi_somministrazione','annulla_prescrizione','chiudi_scheda_paziente','riapri_scheda_paziente','correggi_identita','aggiungi_addendum'], true)) {
                $pazId = (int)($_POST['paziente_id'] ?? 0);
                $presc = null;
                if (in_array($postAction, ['somministra_terapia','correggi_somministrazione','annulla_prescrizione'], true)) {
                    $presc = PmaFase0::prescription($pdo, (int)($_POST['prescrizione_id'] ?? 0), $eventId, false);
                    if (!$presc) throw new RuntimeException('Prescrizione non trovata in questo evento.');
                    $pazId = (int)$presc['paziente_id'];
                }
                $patient = PmaFase0::patient($pdo, $pazId, $eventId, false);
                if (!$patient) throw new RuntimeException('Paziente non trovato in questo evento.');
                $isClosedPatient = (($patient['stato_paziente'] ?? '') === 'CHIUSO');
                $allowedClosed = ['riapri_scheda_paziente','correggi_identita','aggiungi_addendum'];
                if ($isClosedPatient && !in_array($postAction, $allowedClosed, true)) {
                    throw new RuntimeException('Scheda chiusa immutabile: usa addendum o riapertura motivata da responsabile.');
                }
                if ($postAction === 'aggiorna_anagrafica_clinica') {
                    if (!PmaFase0::canClinicalWrite()) throw new RuntimeException('Accesso negato alla scheda clinica.');
                    $err = null;
                    $peso = PmaFase0::floatInRange($_POST['peso'] ?? '', 0.1, 500, 'Peso', $err);
                    $altezza = PmaFase0::intInRange($_POST['altezza'] ?? '', 20, 260, 'Altezza', $err);
                    if ($err) throw new RuntimeException($err);
                    $new = ['peso'=>$peso,'altezza'=>$altezza,'allergie'=>trim($_POST['allergie'] ?? '') ?: null,
                        'patologie_croniche'=>trim($_POST['patologie_croniche'] ?? '') ?: null,'terapie_corso'=>trim($_POST['terapie_corso'] ?? '') ?: null,
                        'sintomi'=>trim($_POST['sintomi'] ?? '') ?: null,'diagnosi'=>trim($_POST['diagnosi'] ?? '') ?: null,'trattamenti'=>trim($_POST['trattamenti'] ?? '') ?: null];
                    $pdo->beginTransaction();
                    $locked = PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda non modificabile.');
                    $old = array_intersect_key($locked, $new);
                    $pdo->prepare("UPDATE pma_pazienti SET peso=?,altezza=?,allergie=?,patologie_croniche=?,terapie_corso=?,sintomi=?,diagnosi=?,trattamenti=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=?")
                        ->execute([$new['peso'],$new['altezza'],$new['allergie'],$new['patologie_croniche'],$new['terapie_corso'],$new['sintomi'],$new['diagnosi'],$new['trattamenti'],$pazId,$eventId]);
                    PmaFase0::addendum($pdo,$pazId,'CLINICO',null,['prima'=>$old,'dopo'=>$new],$requestId);
                    $pdo->commit(); User::audit('pma_clinical_update','pma_paziente',$pazId,'campi='.implode(',',array_keys($new)));
                    $message = 'Scheda clinica aggiornata con storia tracciata.';
                } elseif ($postAction === 'aggiorna_stato_e_triage') {
                    if (!PmaFase0::canClinicalWrite()) throw new RuntimeException('Accesso negato.');
                    $triageNuovo = $_POST['codice_triage_attuale'] ?? ''; $nuovoStato = trim($_POST['stato_paziente'] ?? '');
                    $motivazione = trim($_POST['motivazione_cambio'] ?? '');
                    if (!in_array($triageNuovo,['P1','P2','P3','P0'],true) || !in_array($nuovoStato,['IN_ATTESA','IN_VISITA','ACCERTAMENTI','OSSERVAZIONE','PRONTO_USCITA'],true) || $motivazione==='') {
                        throw new RuntimeException('Triage, stato o motivazione non validi. La chiusura usa il modulo dedicato.');
                    }
                    if ($triageNuovo === 'P1') $nuovoStato = 'IN_VISITA';
                    $pdo->beginTransaction();
                    $locked = PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda non modificabile.');
                    $pdo->prepare("UPDATE pma_pazienti SET codice_triage_attuale=?,stato_paziente=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=?")
                        ->execute([$triageNuovo,$nuovoStato,$pazId,$eventId]);
                    $pdo->prepare("INSERT INTO pma_diario_clinico (paziente_id,codice_triage_momento,note_evoluzione,operatore_id,operatore_nome,operatore_ruolo,client_request_id,recorded_at) VALUES (?,?,?,?,?,?,?,NOW())")
                        ->execute([$pazId,$triageNuovo,'Aggiornamento stato e triage: '.$locked['codice_triage_attuale'].'/'.$locked['stato_paziente'].' -> '.$triageNuovo.'/'.$nuovoStato.' - Motivazione: '.$motivazione,$userId,$userName,$userRole,$requestId]);
                    $pdo->prepare("UPDATE pma_pazienti SET pma_queue_status=?,pma_queue_since=NOW(),pma_ready_evacuation_at=CASE WHEN ?='PRONTO_USCITA' THEN NOW() ELSE NULL END WHERE id=? AND event_id=?")->execute([($nuovoStato==='PRONTO_USCITA'?'PRONTO_EVACUAZIONE':($nuovoStato==='IN_ATTESA'?'ATTESA_VALUTAZIONE':'IN_TRATTAMENTO')),$nuovoStato,$pazId,$eventId]); $pdo->commit(); User::audit('pma_state_update','pma_paziente',$pazId,'triage='.$triageNuovo.' stato='.$nuovoStato);
                    $message = 'Stato operativo e codice di triage aggiornati.';
                } elseif ($postAction === 'registra_diario') {
                    if (!PmaFase0::canClinicalWrite()) throw new RuntimeException('Accesso negato al diario clinico.');
                    $triageNuovo = $_POST['codice_triage_attuale'] ?? ''; $note = trim($_POST['note_evoluzione'] ?? '');
                    if (!in_array($triageNuovo,['P1','P2','P3','P0'],true) || $note==='') throw new RuntimeException('Triage e note sono obbligatori.');
                    $err=null;
                    $vals = [
                        PmaFase0::intInRange($_POST['pa_sistolica'] ?? '',20,300,'PA sistolica',$err),
                        PmaFase0::intInRange($_POST['pa_diastolica'] ?? '',10,200,'PA diastolica',$err),
                        PmaFase0::intInRange($_POST['frequenza_cardiaca'] ?? '',0,300,'Frequenza cardiaca',$err),
                        PmaFase0::intInRange($_POST['frequenza_respiratoria'] ?? '',0,80,'Frequenza respiratoria',$err),
                        PmaFase0::intInRange($_POST['spo2_aria'] ?? '',0,100,'SpO2 aria',$err),
                        PmaFase0::intInRange($_POST['spo2_o2'] ?? '',0,100,'SpO2 O2',$err),
                        PmaFase0::intInRange($_POST['gcs'] ?? '',3,15,'GCS',$err),
                        PmaFase0::floatInRange($_POST['temperatura'] ?? '',25,45,'Temperatura',$err),
                        PmaFase0::floatInRange($_POST['etco2'] ?? '',0,150,'EtCO2',$err),
                        PmaFase0::intInRange($_POST['glicemia'] ?? '',0,1000,'Glicemia',$err),
                        PmaFase0::intInRange($_POST['dolore'] ?? '',0,10,'Dolore',$err),
                    ];
                    if ($err) throw new RuntimeException($err);
                    if ($vals[0] !== null && $vals[1] !== null && $vals[1] > $vals[0]) throw new RuntimeException('PA diastolica superiore alla sistolica.');
                    $pdo->beginTransaction();
                    $locked = PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda non modificabile.');
                    $pdo->prepare("INSERT INTO pma_diario_clinico (paziente_id,codice_triage_momento,pa_sistolica,pa_diastolica,frequenza_cardiaca,frequenza_respiratoria,spo2_aria,spo2_o2,gcs,temperatura,etco2,glicemia,dolore,note_evoluzione,operatore_id,operatore_nome,operatore_ruolo,client_request_id,recorded_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())")
                        ->execute(array_merge([$pazId,$triageNuovo],$vals,[$note,$userId,$userName,$userRole,$requestId]));
                    $sql = "UPDATE pma_pazienti SET codice_triage_attuale=?,version=version+1,updated_at=NOW()";
                    if ($triageNuovo==='P1') $sql .= ",stato_paziente='IN_VISITA'";
                    $sql .= " WHERE id=? AND event_id=?";
                    $pdo->prepare($sql)->execute([$triageNuovo,$pazId,$eventId]);
                    $pdo->prepare("UPDATE pma_pazienti SET pma_next_reassessment_at=DATE_ADD(NOW(),INTERVAL ? MINUTE),pma_queue_status=CASE WHEN pma_queue_status='ATTESA_RIVALUTAZIONE' THEN 'IN_TRATTAMENTO' ELSE pma_queue_status END WHERE id=? AND event_id=?")->execute([['P1'=>15,'P2'=>30,'P3'=>60,'P0'=>1440][$triageNuovo]??60,$pazId,$eventId]); $pdo->commit(); User::audit('pma_diary_create','pma_paziente',$pazId,'triage='.$triageNuovo);
                    $message = 'Rivalutazione clinica registrata.';
                } elseif ($postAction === 'prescrivi_farmaco') {
                    if (!PmaFase0::canPrescribe()) throw new RuntimeException('Accesso negato alla prescrizione.');
                    $farmaco=trim($_POST['farmaco'] ?? ''); $dose=trim($_POST['dose_prescritta'] ?? ''); $via=trim($_POST['via_somministrazione'] ?? '');
                    $medico=PmaFase0::clinicianById($volList,(int)($_POST['medico_id'] ?? 0),'medico');
                    $when=PmaFase0::validateDateTime($_POST['data_ora_prescrizione'] ?? '');
                    if ($farmaco===''||$dose===''||$via===''||!$medico||$when===false) throw new RuntimeException('Prescrizione incompleta, medico non assegnato o data non valida.');
                    $pdo->beginTransaction();
                    $locked=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda non modificabile.');
                    $pdo->prepare("INSERT INTO pma_prescrizioni (paziente_id,farmaco,dose_prescritta,via_somministrazione,medico_id,medico_volunteer_id,medico_nome,stato,data_ora_prescrizione,client_request_id,created_at,updated_at) VALUES (?,?,?,?,?,?,?,'da_somministrare',?,?,NOW(),NOW())")
                        ->execute([$pazId,$farmaco,$dose,$via,(int)$medico['id'],(int)$medico['id'],trim($medico['cognome'].' '.$medico['nome']),$when ?: date('Y-m-d H:i:s'),$requestId]);
                    $pdo->commit(); User::audit('pma_prescription_create','pma_paziente',$pazId,'medico_volunteer_id='.(int)$medico['id']);
                    $message='Prescrizione registrata.';
                } elseif ($postAction === 'somministra_terapia') {
                    if (!PmaFase0::canAdminister()) throw new RuntimeException('Accesso negato alla somministrazione.');
                    $sanitario=PmaFase0::clinicianById($volList,(int)($_POST['somministratore_id'] ?? 0),'somministratore');
                    $when=PmaFase0::validateDateTime($_POST['data_ora_somministrazione'] ?? '');
                    if (!$sanitario || $when===false) throw new RuntimeException('Sanitario non assegnato o data non valida.');
                    $pdo->beginTransaction();
                    $lockedPatient=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    $lockedPresc=PmaFase0::prescription($pdo,(int)$presc['id'],$eventId,true);
                    if (!$lockedPatient || $lockedPatient['stato_paziente']==='CHIUSO' || !$lockedPresc) throw new RuntimeException('Scheda o prescrizione non modificabile.');
                    if (($lockedPresc['stato'] ?? '') !== 'da_somministrare') throw new RuntimeException('Prescrizione già somministrata o annullata: usa correzione tracciata.');
                    $when = $when ?: date('Y-m-d H:i:s');
                    $pdo->prepare("INSERT INTO pma_somministrazioni (prescrizione_id,paziente_id,tipo,stato,somministrata_da_volunteer_id,somministrata_da_nome,registrato_da_user_id,registrato_da_nome,dose_snapshot,via_snapshot,data_ora_somministrazione,client_request_id,recorded_at,created_at) VALUES (?,?,'SOMMINISTRAZIONE','VALIDA',?,?,?,?,?,?,?,?,NOW(),NOW())")
                        ->execute([(int)$presc['id'],$pazId,(int)$sanitario['id'],trim($sanitario['cognome'].' '.$sanitario['nome']),$userId,$userName,$lockedPresc['dose_prescritta'],$lockedPresc['via_somministrazione'],$when,$requestId]);
                    $upd=$pdo->prepare("UPDATE pma_prescrizioni SET stato='somministrato',somministrata_da_id=?,somministrata_da_volunteer_id=?,somministrata_da_nome=?,registrato_da_id=?,registrato_da_nome=?,data_ora_somministrazione=?,updated_at=NOW() WHERE id=? AND stato='da_somministrare'");
                    $upd->execute([(int)$sanitario['id'],(int)$sanitario['id'],trim($sanitario['cognome'].' '.$sanitario['nome']),$userId,$userName,$when,(int)$presc['id']]);
                    if ($upd->rowCount()!==1) throw new RuntimeException('Somministrazione concorrente rilevata.');
                    $pdo->commit(); User::audit('pma_administration_create','pma_prescrizione',(int)$presc['id'],'paziente_id='.$pazId);
                    $message='Somministrazione registrata in modo append-only.';
                } elseif ($postAction === 'correggi_somministrazione') {
                    if (!PmaFase0::isManager()) throw new RuntimeException('Correzione somministrazione riservata a responsabile/amministratore.');
                    $motivo=trim($_POST['motivo_correzione'] ?? '');
                    $sanitario=PmaFase0::clinicianById($volList,(int)($_POST['somministratore_id'] ?? 0),'somministratore');
                    $when=PmaFase0::validateDateTime($_POST['data_ora_somministrazione'] ?? '');
                    if ($motivo===''||!$sanitario||$when===false) throw new RuntimeException('Motivo, sanitario assegnato e data valida sono obbligatori.');
                    $pdo->beginTransaction();
                    $lockedPatient=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$lockedPatient || $lockedPatient['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda chiusa: riapertura motivata da responsabile prima di correggere la somministrazione.');
                    $lockedPresc=PmaFase0::prescription($pdo,(int)$presc['id'],$eventId,true);
                    if (!$lockedPresc || ($lockedPresc['stato'] ?? '')!=='somministrato') throw new RuntimeException('Nessuna somministrazione valida da correggere.');
                    $stOld=$pdo->prepare("SELECT * FROM pma_somministrazioni WHERE prescrizione_id=? AND stato='VALIDA' ORDER BY recorded_at DESC,id DESC LIMIT 1 FOR UPDATE");
                    $stOld->execute([(int)$presc['id']]); $old=$stOld->fetch(PDO::FETCH_ASSOC);
                    if (!$old) throw new RuntimeException('Storico somministrazione non trovato.');
                    $pdo->prepare("UPDATE pma_somministrazioni SET stato='ANNULLATA',motivo_correzione=? WHERE id=? AND stato='VALIDA'")->execute([$motivo,(int)$old['id']]);
                    $when=$when ?: date('Y-m-d H:i:s');
                    $pdo->prepare("INSERT INTO pma_somministrazioni (prescrizione_id,paziente_id,tipo,stato,somministrata_da_volunteer_id,somministrata_da_nome,registrato_da_user_id,registrato_da_nome,dose_snapshot,via_snapshot,data_ora_somministrazione,correzione_di_uuid,motivo_correzione,client_request_id,recorded_at,created_at) VALUES (?,?,'CORREZIONE','VALIDA',?,?,?,?,?,?,?,?,?,?,NOW(),NOW())")
                        ->execute([(int)$presc['id'],$pazId,(int)$sanitario['id'],trim($sanitario['cognome'].' '.$sanitario['nome']),$userId,$userName,$lockedPresc['dose_prescritta'],$lockedPresc['via_somministrazione'],$when,$old['sync_uuid'] ?? null,$motivo,$requestId]);
                    $pdo->prepare("UPDATE pma_prescrizioni SET somministrata_da_id=?,somministrata_da_volunteer_id=?,somministrata_da_nome=?,registrato_da_id=?,registrato_da_nome=?,data_ora_somministrazione=?,updated_at=NOW() WHERE id=?")
                        ->execute([(int)$sanitario['id'],(int)$sanitario['id'],trim($sanitario['cognome'].' '.$sanitario['nome']),$userId,$userName,$when,(int)$presc['id']]);
                    PmaFase0::addendum($pdo,$pazId,'CORREZIONE',$motivo,['prescrizione_id'=>(int)$presc['id'],'somministrazione_precedente_id'=>(int)$old['id']],null);
                    $pdo->commit(); User::audit('pma_administration_correct','pma_prescrizione',(int)$presc['id'],'paziente_id='.$pazId);
                    $message='Correzione registrata senza cancellare lo storico.';
                } elseif ($postAction === 'annulla_prescrizione') {
                    if (!PmaFase0::isManager()) throw new RuntimeException('Annullamento prescrizione riservato a responsabile/amministratore.');
                    $motivo=trim($_POST['motivo_correzione'] ?? '');
                    if ($motivo==='') throw new RuntimeException('Motivo obbligatorio.');
                    $pdo->beginTransaction();
                    $lockedPatient=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$lockedPatient || $lockedPatient['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda chiusa: riapertura motivata da responsabile prima di annullare la prescrizione.');
                    $lockedPresc=PmaFase0::prescription($pdo,(int)$presc['id'],$eventId,true);
                    if (!$lockedPresc || ($lockedPresc['stato'] ?? '')!=='da_somministrare') throw new RuntimeException('Solo una prescrizione non somministrata può essere annullata.');
                    $pdo->prepare("UPDATE pma_prescrizioni SET stato='annullata',annullata_at=NOW(),annullata_da_user_id=?,annullamento_motivo=?,updated_at=NOW() WHERE id=? AND stato='da_somministrare'")
                        ->execute([$userId,$motivo,(int)$presc['id']]);
                    PmaFase0::addendum($pdo,$pazId,'CORREZIONE',$motivo,['prescrizione_annullata_id'=>(int)$presc['id']],$requestId);
                    $pdo->commit(); User::audit('pma_prescription_cancel','pma_prescrizione',(int)$presc['id'],'paziente_id='.$pazId);
                    $message='Prescrizione annullata con traccia.';
                } elseif ($postAction === 'correggi_identita') {
                    if (!PmaFase0::canCorrectIdentity()) throw new RuntimeException('Accesso negato alla correzione identità.');
                    $motivo=trim($_POST['motivo_correzione'] ?? '');
                    $cognome=trim($_POST['cognome'] ?? ''); $nome=trim($_POST['nome'] ?? '');
                    $cf=strtoupper(preg_replace('/\s+/','',trim($_POST['codice_fiscale'] ?? '')));
                    $dataNascita=trim($_POST['data_nascita'] ?? '') ?: null; $sesso=$_POST['sesso'] ?? 'N.D.';
                    $err=null; $eta=PmaFase0::intInRange($_POST['eta_presunta'] ?? '',0,130,'Età',$err);
                    $statoIdentita=$_POST['identita_stato'] ?? 'NOTA';
                    if ($motivo===''||$cognome===''||$nome===''||$err||!in_array($sesso,['M','F','N.D.'],true)||!in_array($statoIdentita,['IGNOTA','PRESUNTA','NOTA'],true)) throw new RuntimeException('Dati identità o motivo non validi.');
                    if ($cf!=='' && !preg_match('/^[A-Z0-9]{16}$/',$cf)) throw new RuntimeException('Codice fiscale non valido.');
                    if ($dataNascita) { $dt=DateTimeImmutable::createFromFormat('Y-m-d',$dataNascita); if(!$dt||$dt->format('Y-m-d')!==$dataNascita||$dt>new DateTimeImmutable('today')) throw new RuntimeException('Data nascita non valida.'); }
                    if ($cf!=='') {
                        $st=$pdo->prepare("SELECT id,codice_pma FROM pma_pazienti WHERE event_id=? AND codice_fiscale=? AND id<>? LIMIT 1");
                        $st->execute([$eventId,$cf,$pazId]); $dup=$st->fetch(PDO::FETCH_ASSOC);
                        if ($dup) throw new RuntimeException('Codice fiscale già presente su scheda '.$dup['codice_pma'].': possibile duplicato, non unisco automaticamente.');
                    }
                    $pdo->beginTransaction();
                    $locked=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked) throw new RuntimeException('Paziente non trovato.');
                    if ($locked['stato_paziente']==='CHIUSO' && !PmaFase0::canModifyClosedRecord()) throw new RuntimeException('Correzione identità su scheda chiusa riservata a responsabile/amministratore.');
                    $old=array_intersect_key($locked,array_flip(['cognome','nome','codice_fiscale','data_nascita','sesso','eta_presunta','identita_stato','segni_particolari']));
                    $new=['cognome'=>$cognome,'nome'=>$nome,'codice_fiscale'=>$cf?:null,'data_nascita'=>$dataNascita,'sesso'=>$sesso,'eta_presunta'=>$eta,'identita_stato'=>$statoIdentita,'segni_particolari'=>trim($_POST['segni_particolari'] ?? '')?:null];
                    $pdo->prepare("UPDATE pma_pazienti SET cognome=?,nome=?,codice_fiscale=?,data_nascita=?,sesso=?,eta_presunta=?,identita_stato=?,segni_particolari=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=?")
                        ->execute([$cognome,$nome,$cf?:null,$dataNascita,$sesso,$eta,$statoIdentita,$new['segni_particolari'],$pazId,$eventId]);
                    PmaFase0::addendum($pdo,$pazId,'IDENTITA',$motivo,['prima'=>$old,'dopo'=>$new],$requestId);
                    $pdo->commit(); User::audit('pma_identity_correct','pma_paziente',$pazId,'stato='.$statoIdentita);
                    $message='Identità corretta con storia tracciata.';
                } elseif ($postAction === 'aggiungi_addendum') {
                    if (!PmaFase0::canClinicalWrite()) throw new RuntimeException('Accesso negato.');
                    $motivo=trim($_POST['motivo_correzione'] ?? ''); $testo=trim($_POST['testo_addendum'] ?? '');
                    if ($motivo===''||$testo==='') throw new RuntimeException('Motivo e testo addendum obbligatori.');
                    $pdo->beginTransaction();
                    $locked=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked) throw new RuntimeException('Paziente non trovato.');
                    if ($locked['stato_paziente']==='CHIUSO' && !PmaFase0::canModifyClosedRecord()) throw new RuntimeException('Addendum su scheda chiusa riservato a responsabile/amministratore.');
                    PmaFase0::addendum($pdo,$pazId,'CLINICO',$motivo,['testo'=>$testo],$requestId);
                    $pdo->commit(); User::audit('pma_addendum_create','pma_paziente',$pazId,'');
                    $message='Addendum registrato.';
                } elseif ($postAction === 'riapri_scheda_paziente') {
                    if (!PmaFase0::canReopen()) throw new RuntimeException('Riapertura riservata a responsabile/amministratore.');
                    $motivo=trim($_POST['motivo_correzione'] ?? '');
                    if (!$isClosedPatient || $motivo==='') throw new RuntimeException('Scheda non chiusa o motivo mancante.');
                    $pdo->beginTransaction();
                    $locked=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']!=='CHIUSO') throw new RuntimeException('Scheda non chiusa.');
                    $old=array_intersect_key($locked,array_flip(['stato_paziente','codice_triage_attuale','esito_uscita','ospedale_destinazione','vettore_evacuazione','codice_assegnazione','codice_scheda_areu','codice_colore_missione','codice_colore_uscita','note_chiusura','ora_evacuazione','chiuso_at','chiuso_da_user_id']));
                    // Azzera i campi correnti di chiusura: restano solo nella storia addendum.
                    // Il triage resta quello corrente (es. P0) finche' una rivalutazione lo cambia.
                    $pdo->prepare("UPDATE pma_pazienti SET stato_paziente='OSSERVAZIONE',esito_uscita=NULL,ospedale_destinazione=NULL,vettore_evacuazione=NULL,codice_assegnazione=NULL,codice_scheda_areu=NULL,codice_colore_missione=NULL,codice_colore_uscita=NULL,note_chiusura=NULL,ora_evacuazione=NULL,chiuso_at=NULL,chiuso_da_user_id=NULL,riaperta_at=NOW(),riaperta_da_user_id=?,riapertura_motivo=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=? AND stato_paziente='CHIUSO'")
                        ->execute([$userId,$motivo,$pazId,$eventId]);
                    $pdo->prepare("UPDATE pma_pazienti SET pma_queue_status='ATTESA_RIVALUTAZIONE',pma_queue_since=NOW(),pma_ready_evacuation_at=NULL WHERE id=? AND event_id=?")->execute([$pazId,$eventId]); PmaFase0::addendum($pdo,$pazId,'RIAPERTURA',$motivo,['chiusura_precedente'=>$old],$requestId);
                    $pdo->commit(); User::audit('pma_reopen','pma_paziente',$pazId,'');
                    $message='Scheda riaperta; chiusura precedente conservata nella storia.';
                } elseif ($postAction === 'chiudi_scheda_paziente') {
                    if (!PmaFase0::canClose()) throw new RuntimeException('Chiusura riservata a responsabile/amministratore.');
                    $esito=trim($_POST['esito_uscita'] ?? '');
                    if (!in_array($esito,['TRASFERIMENTO_OSPEDALE','DIMESSO_DOMICILIO','RIFIUTO_TRATTAMENTO','DECEDUTO'],true)) throw new RuntimeException('Esito non valido.');
                    $ospedale=trim($_POST['ospedale_destinazione'] ?? ''); $vettore=trim($_POST['vettore_evacuazione'] ?? '');
                    $codiceAssegnazione=trim($_POST['codice_assegnazione'] ?? ''); $codiceSchedaAreu=trim($_POST['codice_scheda_areu'] ?? '');
                    $codiceColoreMissione=trim($_POST['codice_colore_missione'] ?? ''); $coloreUscita=trim($_POST['codice_colore_uscita'] ?? '');
                    $noteChiusura=trim($_POST['note_chiusura'] ?? '');
                    if ($esito==='TRASFERIMENTO_OSPEDALE' && ($ospedale===''||$vettore===''||!in_array($codiceColoreMissione,['ROSSO','GIALLO','VERDE','BIANCO'],true))) throw new RuntimeException('Trasferimento: ospedale, mezzo e colore missione obbligatori.');
                    if ($esito==='DIMESSO_DOMICILIO' && !in_array($coloreUscita,['BIANCO','VERDE','GIALLO'],true)) throw new RuntimeException('Dimissione: codice colore obbligatorio.');
                    if ($esito==='DECEDUTO') {
                        $oraDecesso=trim($_POST['ora_decesso'] ?? ''); $autorita=trim($_POST['autorita_avvisate'] ?? '');
                        $noteDecesso=trim($_POST['note_decesso'] ?? ''); $medicoAccId=(int)($_POST['decesso_medico_id'] ?? 0);
                        $medicoEsterno=trim($_POST['decesso_medico_esterno'] ?? ''); $codiceMissDecesso=trim($_POST['decesso_codice_missione'] ?? '');
                        $medico=PmaFase0::clinicianById($volList,$medicoAccId,'medico');
                        if ($oraDecesso==='' || (!$medico && $medicoEsterno==='') || $autorita==='') throw new RuntimeException('Decesso: ora accertamento, medico accertatore e autorità obbligatori.');
                        $medicoStr=$medico ? 'Dott. '.trim($medico['cognome'].' '.$medico['nome']).' (Medico Evento)' : 'Dott. '.$medicoEsterno.' (Esterno / AREU)';
                        if ($codiceMissDecesso!=='') $codiceAssegnazione=$codiceMissDecesso;
                        $noteChiusura=trim('DECEDUTO IN LOCO (CODICE NERO). Ora accertamento: '.$oraDecesso.' | Medico Accertatore: '.$medicoStr.($codiceMissDecesso?' | Codice Missione: '.$codiceMissDecesso:'').' | Autorità: '.$autorita.($noteDecesso?' | Note: '.$noteDecesso:'').($noteChiusura?' | '.$noteChiusura:''));
                    }
                    $pdo->beginTransaction();
                    $locked=PmaFase0::patient($pdo,$pazId,$eventId,true);
                    if (!$locked || $locked['stato_paziente']==='CHIUSO') throw new RuntimeException('Scheda già chiusa o non trovata.');
                    $upd=$pdo->prepare("UPDATE pma_pazienti SET stato_paziente='CHIUSO',codice_triage_attuale=IF(?='DECEDUTO','P0',codice_triage_attuale),esito_uscita=?,ospedale_destinazione=?,vettore_evacuazione=?,codice_assegnazione=?,codice_scheda_areu=?,codice_colore_missione=?,codice_colore_uscita=?,note_chiusura=?,ora_evacuazione=NOW(),chiuso_at=NOW(),chiuso_da_user_id=?,version=version+1,updated_at=NOW() WHERE id=? AND event_id=? AND stato_paziente<>'CHIUSO'");
                    $upd->execute([$esito,$esito,$ospedale?:null,$vettore?:null,$codiceAssegnazione?:null,$codiceSchedaAreu?:null,$codiceColoreMissione?:null,$coloreUscita?:null,$noteChiusura?:null,$userId,$pazId,$eventId]);
                    if ($upd->rowCount()!==1) throw new RuntimeException('Chiusura concorrente rilevata.');
                    PmaFase1::releasePatient($pdo,$pazId,$eventId,'Chiusura scheda'); $pdo->prepare("UPDATE pma_pazienti SET pma_queue_status='CHIUSO',pma_queue_since=NOW() WHERE id=? AND event_id=?")->execute([$pazId,$eventId]); PmaFase0::addendum($pdo,$pazId,'CHIUSURA',null,['esito'=>$esito,'ospedale'=>$ospedale?:null,'vettore'=>$vettore?:null,'codice_assegnazione'=>$codiceAssegnazione?:null,'codice_scheda_areu'=>$codiceSchedaAreu?:null,'codice_colore_missione'=>$codiceColoreMissione?:null,'codice_colore_uscita'=>$coloreUscita?:null,'note_chiusura'=>$noteChiusura?:null],$requestId);
                    $pdo->commit(); User::audit('pma_close','pma_paziente',$pazId,'esito='.$esito);
                    $message='Scheda paziente chiusa con esito.';
                }
            } else {
                throw new RuntimeException('Azione PMA non riconosciuta.');
            }
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
            User::audit('pma_write_denied','pma',$eventId,'action='.$postAction.' errore='.$error);
        }
        post_done: ;
    }
}

$pazienti = [];
$counts = ['P1'=>0,'P2'=>0,'P3'=>0,'P0'=>0,'P0_ATTIVI'=>0,'DECEDUTI'=>0,'TOT'=>0,'ATTIVI'=>0,'CHIUSI'=>0];
$selectedId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$selectedPaziente = null; $diarioClinico = []; $prescrizioni = []; $addenda = []; $somministrazioni = [];
try {
    $stmtP = $pdo->prepare("SELECT * FROM pma_pazienti WHERE event_id = ? ORDER BY FIELD(codice_triage_attuale,'P1','P2','P3','P0'), id DESC");
    $stmtP->execute([$eventId]); $allPazienti = $stmtP->fetchAll(PDO::FETCH_ASSOC);
    $counts['TOT'] = count($allPazienti);
    foreach ($allPazienti as $p) {
        $isChiuso = (($p['stato_paziente'] ?? '') === 'CHIUSO');
        if ($isChiuso) $counts['CHIUSI']++; else $counts['ATTIVI']++;
        if ($isChiuso && ($p['esito_uscita'] ?? '') === 'DECEDUTO') $counts['DECEDUTI']++;
        if (($p['codice_triage_attuale'] ?? '') === 'P0' && !$isChiuso) { $counts['P0']++; $counts['P0_ATTIVI']++; }
        elseif (!$isChiuso && isset($counts[$p['codice_triage_attuale']])) $counts[$p['codice_triage_attuale']]++;
    }
    if ($canClinicalRead) {
        $pazienti = $allPazienti;
        PmaFase0::auditRead('pma_read_list',$eventId,'pazienti='.$counts['TOT']);
        if ($selectedId > 0) {
            $selectedPaziente = PmaFase0::patient($pdo,$selectedId,$eventId,false);
            if ($selectedPaziente) {
                PmaFase0::auditRead('pma_read_detail',$selectedId,'codice='.$selectedPaziente['codice_pma']);
                $stD=$pdo->prepare("SELECT * FROM pma_diario_clinico WHERE paziente_id=? ORDER BY created_at DESC,id DESC"); $stD->execute([$selectedId]); $diarioClinico=$stD->fetchAll(PDO::FETCH_ASSOC);
                $stPr=$pdo->prepare("SELECT * FROM pma_prescrizioni WHERE paziente_id=? ORDER BY id DESC"); $stPr->execute([$selectedId]); $prescrizioni=$stPr->fetchAll(PDO::FETCH_ASSOC);
                $stA=$pdo->prepare("SELECT * FROM pma_addenda WHERE paziente_id=? ORDER BY recorded_at DESC,id DESC"); $stA->execute([$selectedId]); $addenda=$stA->fetchAll(PDO::FETCH_ASSOC);
                $stS=$pdo->prepare("SELECT * FROM pma_somministrazioni WHERE paziente_id=? ORDER BY recorded_at DESC,id DESC"); $stS->execute([$selectedId]); $somministrazioni=$stS->fetchAll(PDO::FETCH_ASSOC);
            }
        }
    } elseif ($selectedId > 0) {
        http_response_code(403); exit('Dettaglio clinico PMA riservato a operatori e responsabili.');
    }
} catch (Throwable $ex) { error_log('PMA lettura: '.$ex->getMessage()); }
$pma1=['config'=>null,'areas'=>[],'positions'=>[],'team'=>[],'patients'=>[],'queues'=>[],'stuck'=>[],'occupied'=>0,'capacity'=>0,'saturation'=>null]; try{$pma1=PmaFase1::dashboard($pdo,$eventId);}catch(Throwable $ex){error_log('PMA Fase1 dashboard: '.$ex->getMessage());}
$isClosed = ($selectedPaziente && $selectedPaziente['stato_paziente'] === 'CHIUSO');

function formatStatoPaziente($stato) {
    switch ($stato) {
        case 'IN_ATTESA': return 'In Attesa';
        case 'IN_VISITA': return 'In Visita';
        case 'ACCERTAMENTI': return 'Accertamenti in Corso';
        case 'OSSERVAZIONE': return 'In Osservazione';
        case 'PRONTO_USCITA': return 'Pronto per Uscita';
        case 'CHIUSO': return 'Chiuso';
        default: return htmlspecialchars($stato);
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, ">
    <title>Posto Medico Avanzato • <?= htmlspecialchars($eventName) ?></title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root {
            --cri-red: #E30613;
            --cri-dark: #b2040f;
            --bg-base: #f5f5f7;
            --card-bg: #ffffff;
            --text-main: #1d1d1f;
            --text-muted: #64748b;
            --border-color: #d2d2d7;
            --p1-color: #dc2626;
            --p2-color: #b45309;
            --p3-color: #166534;
            --p0-color: #111827;
        }

        

        

        .command-wrapper { 
            max-width: 1400px; 
            margin: 15px auto; 
            padding: 0 10px; 
        }

        .page-header-box { 
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid rgba(210, 210, 215, 0.6);
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            margin-bottom: 20px; 
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .page-header-box h1 { 
            color: var(--cri-red); 
            font-size: 1.4rem; 
            font-weight: 700;
            letter-spacing: -0.5px;
            margin: 0; 
        }

        .subtitle { 
            color: var(--text-muted); 
            font-size: 0.9rem; 
            margin-top: 4px; 
        }

        .header-actions {
            display: flex;
            gap: 10px;
            align-items: center;
            flex-wrap: wrap;
        }

        .triage-summary-bar { 
            display: grid; 
            grid-template-columns: repeat(3, 1fr);
            gap: 10px; 
            width: 100%; 
            margin-top: 15px; 
        }
        @media (max-width: 600px) {
            .triage-summary-bar {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        .triage-card-count { 
            padding: 10px 8px; 
            border-radius: 10px; 
            color: white; 
            text-align: center; 
            font-weight: 600;
            font-size: 0.8rem;
            box-shadow: 0 4px 12px rgba(0,0,0,0.05);
        }

        .bg-p1 { background: var(--p1-color); }
        .bg-p2 { background: var(--p2-color); }
        .bg-p3 { background: var(--p3-color); }
        .bg-p0 { background: var(--p0-color); }

        .card-panel { 
            background: var(--card-bg); 
            border-radius: 14px; 
            border: 1px solid var(--border-color); 
            padding: 20px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            margin-bottom: 20px;
        }

        .search-box { 
            width: 100%; 
            padding: 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 10px; 
            margin-bottom: 15px; 
            box-sizing: border-box; 
            font-size: 1rem; 
            background: #fafafa; 
        }
        

        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }

        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            font-size: 0.88rem; 
            white-space: nowrap;
        }
        .table-custom th, .table-custom td { 
            padding: 12px 10px; 
            border-bottom: 1px solid #eaeaea; 
            text-align: left; 
            vertical-align: middle; 
        }
        .table-custom th { 
            background: #fafafa; 
            color: var(--text-main); 
            font-size: 0.72rem; 
            text-transform: uppercase; 
            font-weight: 600; 
            letter-spacing: 0.5px;
            position: sticky;
            top: 0;
            z-index: 2;
        }

        .badge-triage { 
            padding: 4px 8px; 
            border-radius: 20px; 
            color: white; 
            font-weight: 600; 
            font-size: 0.7rem; 
            display: inline-block; 
        }

        .btn { 
            background: var(--cri-red); 
            color: white; 
            border: 0; 
            padding: 8px 16px; 
            border-radius: 8px; 
            font-weight: 600; 
            cursor: pointer; 
            text-decoration: none; 
            display: inline-flex; 
            align-items: center; 
            justify-content: center;
            gap: 6px; 
            font-size: 0.85rem;
            transition: background 0.2s;
            width: auto;
            text-align: center;
        }
        
        
        
        
        
        
        .btn-small {
            padding: 10px 14px;
            min-height: 44px;
            font-size: 0.85rem;
            border-radius: 8px;
        }
        .pma-tab-btn { min-height: 44px; }
        .modal-close { min-width: 44px; min-height: 44px; }
        /* Le griglie inline (vitali 6 colonne ecc.) non devono comprimere i campi su telefono. */
        @media (max-width: 768px) {
            .form-grid { grid-template-columns: repeat(2, minmax(0,1fr)) !important; }
            .pma-inline-grid { grid-template-columns: 1fr !important; }
        }
        @media (max-width: 420px) {
            .form-grid { grid-template-columns: 1fr !important; }
        }

        .pma-tabs-nav {
            display: flex;
            gap: 6px;
            border-bottom: 2px solid var(--border-color);
            margin-bottom: 15px;
            padding-bottom: 5px;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .pma-tab-btn {
            flex: 0 0 auto;
            background: #f1f1f3;
            border: none;
            padding: 10px 14px;
            font-size: 0.8rem;
            font-weight: 600;
            color: var(--text-muted);
            border-radius: 8px;
            cursor: pointer;
            text-align: center;
            white-space: nowrap;
            transition: all 0.2s;
        }
        .pma-tab-btn:hover {
            background: #e4e4e7;
            color: var(--text-main);
        }
        .pma-tab-btn.active {
            background: var(--cri-red);
            color: white;
        }
        .pma-tab-pane {
            display: none;
        }
        .pma-tab-pane.active {
            display: block;
        }

        .form-grid { 
            display: grid; 
            grid-template-columns: 1fr; 
            gap: 12px; 
            margin-bottom: 12px; 
        }
        @media(min-width: 600px) {
            .form-grid { grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); }
        }

        .form-group label { 
            display: block; 
            font-weight: 600; 
            font-size: 0.75rem; 
            margin-bottom: 6px; 
            color: var(--text-muted); 
            text-transform: uppercase; 
            letter-spacing: 0.5px;
        }
        .form-control { 
            width: 100%; 
            padding: 10px 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 8px; 
            font-size: 0.95rem; 
            background: #fafafa; 
            font-family: inherit;
        }
        
        .form-control[readonly], .form-control:disabled { background: #f0f0f2; color: #555; }

        .msg { background: #f0fdf4; color: #166534; padding: 12px 15px; border-radius: 10px; margin-bottom: 15px; border: 1px solid #bbf7d0; font-weight: 500; font-size: 0.9rem; }
        .err { background: #fef2f2; color: #991b1b; padding: 12px 15px; border-radius: 10px; margin-bottom: 15px; border: 1px solid #fecaca; font-weight: 500; font-size: 0.9rem; }

        .modal-overlay { 
            display: none; 
            position: fixed; 
            top: 0; 
            left: 0; 
            width: 100%; 
            height: 100%; 
            background: rgba(0,0,0,0.5); 
            backdrop-filter: blur(4px); 
            z-index: 1000; 
            justify-content: center; 
            align-items: flex-end; 
            padding: 0;
        }
        @media(min-width: 768px) {
            .modal-overlay { align-items: center; padding: 15px; }
        }
        
        .modal-content { 
            background: white; 
            width: 100%; 
            max-width: 700px; 
            padding: 20px; 
            border-radius: 20px 20px 0 0; 
            max-height: 90vh; 
            overflow-y: auto; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 15px 35px rgba(0,0,0,0.15);
            position: relative;
        }
        @media(min-width: 768px) {
            .modal-content { border-radius: 16px; padding: 30px; }
        }
        .modal-close { 
            position: absolute; 
            top: 15px; 
            right: 15px; 
            background: none; 
            border: none; 
            font-size: 1.8rem; 
            cursor: pointer; 
            color: var(--text-muted); 
            line-height: 1;
        }

        .timeline-card { 
            background: #ffffff; 
            border: 1px solid var(--border-color); 
            border-left: 4px solid var(--cri-red); 
            border-radius: 10px; 
            padding: 12px; 
            margin-bottom: 12px; 
            box-shadow: 0 2px 8px rgba(0,0,0,0.02); 
        }

        .vitals-grid { 
            display: grid; 
            grid-template-columns: repeat(3, 1fr); 
            gap: 6px; 
            background: #f8f9fa; 
            padding: 8px; 
            border-radius: 8px; 
            margin: 8px 0; 
            font-size: 0.75rem; 
            text-align: center; 
        }
        @media (min-width: 600px) {
            .vitals-grid { grid-template-columns: repeat(6, 1fr); }
        }
        .vital-item span { display: block; color: var(--text-muted); font-size: 0.62rem; text-transform: uppercase; }
        .vital-item strong { color: var(--text-main); font-size: 0.8rem; }

        .clinical-section-box { 
            background: #fcfcfc; 
            border: 1px solid var(--border-color); 
            border-radius: 10px; 
            padding: 15px; 
            margin-bottom: 15px; 
        }
        .clinical-row { display: grid; grid-template-columns: 1fr; gap: 12px; margin-bottom: 10px; }
        @media (min-width: 600px) { .clinical-row { grid-template-columns: 1fr 1fr; } }
        
        .section-title { 
            border-bottom: 1px solid #eaeaea; 
            padding-bottom: 6px; 
            margin: 15px 0 12px 0; 
            color: var(--text-muted); 
            font-size: 0.75rem; 
            text-transform: uppercase; 
            font-weight: 700; 
            letter-spacing: 0.5px; 
        }
    </style>
    <script>
        function openModal(modalId) {
            document.getElementById(modalId).classList.add('active');
        }
        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
        }
        function extractBirthDateFromCF(cf) {
            if (!cf || cf.length < 11) return;
            cf = cf.toUpperCase();
            const yy = cf.substring(6, 8);
            const mChar = cf.substring(8, 9);
            let dd = parseInt(cf.substring(9, 11), 10);
            const months = {'A':1, 'B':2, 'C':3, 'D':4, 'E':5, 'H':6, 'L':7, 'M':8, 'P':9, 'R':10, 'S':11, 'T':12};
            if (!(mChar in months)) return;
            let m = months[mChar];
            if (dd > 40) dd -= 40;
            let y = parseInt(yy, 10);
            const currentYearShort = new Date().getFullYear() % 100;
            y += (y > currentYearShort ? 1900 : 2000);
            const dobInput = document.getElementById('data_nascita_gate');
            if (dobInput && !dobInput.value) {
                const mStr = String(m).padStart(2, '0');
                const dStr = String(dd).padStart(2, '0');
                dobInput.value = `${y}-${mStr}-${dStr}`;
                calcAge(dobInput.value);
            }
        }
        function calcAge(val) {
            if (!val) return;
            const dob = new Date(val);
            const diff = Date.now() - dob.getTime();
            const age = new Date(diff).getUTCFullYear() - 1970;
            const etaInput = document.getElementById('eta_input_gate');
            if (etaInput && age >= 0 && age <= 130) {
                etaInput.value = age;
            }
        }
        function toggleEsitoFields(val) {
            document.getElementById('ospedaleContainer').style.display = (val === 'TRASFERIMENTO_OSPEDALE') ? 'block' : 'none';
            document.getElementById('coloreContainer').style.display = (val === 'DIMESSO_DOMICILIO') ? 'block' : 'none';
            document.getElementById('decessoContainer').style.display = (val === 'DECEDUTO') ? 'block' : 'none';
        }
        function switchTab(tabId) {
            document.querySelectorAll('.pma-tab-pane').forEach(pane => pane.classList.remove('active'));
            document.querySelectorAll('.pma-tab-btn').forEach(btn => btn.classList.remove('active'));
            document.getElementById(tabId).classList.add('active');
            event.currentTarget.classList.add('active');
        }
        function handleUnifiedTriageChange(selectEl) {
            const form = selectEl.closest('form');
            if (form) {
                const statoSelect = form.querySelector('#unifiedStatoSelect');
                if (statoSelect) {
                    if (selectEl.value === 'P1') {
                        statoSelect.value = 'IN_VISITA';
                        statoSelect.disabled = true;
                        let hiddenStato = form.querySelector('input[name="stato_paziente"][type="hidden"]');
                        if (!hiddenStato) {
                            hiddenStato = document.createElement('input');
                            hiddenStato.type = 'hidden';
                            hiddenStato.name = 'stato_paziente';
                            form.appendChild(hiddenStato);
                        }
                        hiddenStato.value = 'IN_VISITA';
                    } else {
                        statoSelect.disabled = false;
                        let hiddenStato = form.querySelector('input[name="stato_paziente"][type="hidden"]');
                        if (hiddenStato) hiddenStato.remove();
                    }
                }
            }
        }
    </script>
</head>
<body>
    <?php include 'nav.php'; ?>
    <div class="command-wrapper">
        <div class="page-header-box">
            <div>
                <h1>Posto Medico Avanzato (PMA)</h1>
                <p class="subtitle">Evento: <strong><?= htmlspecialchars($eventName) ?></strong> • Gestione Operativa e Clinica.</p>
            </div>
            <div class="header-actions">
                <a href="pma_monitor.php" target="_blank" class="btn" style="background:#0284c7;">Monitor</a>
                <?php if ($canExport): ?><a href="pma_report_pdf.php?type=registro" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima Registro PDF</a> <a href="pma_report_pdf.php?type=registro&download=1" download data-no-loading class="btn btn-secondary">Scarica Registro PDF</a> <a href="pma_report_pdf.php?type=comando" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima Comando PDF</a> <a href="pma_report_pdf.php?type=comando&download=1" download data-no-loading class="btn btn-secondary">Scarica Comando PDF</a><?php endif; ?>
                <?php if ($canCreate && !$isVolunteer): ?>
                    <button type="button" class="btn" onclick="openModal('gateModal')">+ Gate Inizio Triage</button>
                <?php endif; ?>
            </div>
            <div class="triage-summary-bar">
                <div class="triage-card-count" style="background:#334155;">In carico: <?= $counts['ATTIVI'] ?? 0 ?></div>
                <div class="triage-card-count bg-p1">P1 Rossi in carico: <?= $counts['P1'] ?? 0 ?></div>
                <div class="triage-card-count bg-p2">P2 Gialli in carico: <?= $counts['P2'] ?? 0 ?></div>
                <div class="triage-card-count bg-p3">P3 Verdi in carico: <?= $counts['P3'] ?? 0 ?></div>
                <div class="triage-card-count bg-p0">P0 in carico: <?= $counts['P0_ATTIVI'] ?? 0 ?> • Deceduti accertati: <?= $counts['DECEDUTI'] ?? 0 ?></div>
                <div class="triage-card-count" style="background:#64748b;">Schede chiuse: <?= $counts['CHIUSI'] ?? 0 ?></div>
            </div>
        </div>

        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php include __DIR__ . '/pma_fase1_ui.php'; ?>
        <?php $pma3=[]; try{$pma3=PmaFase3::dashboard($pdo,$eventId,!$canClinicalRead);}catch(Throwable $ex){error_log('PMA Fase3 dashboard: '.$ex->getMessage());}
        $pma3Patient=[]; $pma3RequestId=static function(){return PmaFase0::requestId();}; $isManager=PmaFase0::isManager(); $pma3Mode='dashboard'; include __DIR__ . '/pma_fase3_ui.php'; ?>
        <?php try{$pma4Data=PmaFase4::dashboard($pdo,$eventId,!$canClinicalRead);}catch(Throwable $ex){error_log('PMA Fase4 dashboard: '.$ex->getMessage());$pma4Data=['aggregate'=>[],'viewer'=>!$canClinicalRead];} $pma4Mode='dashboard'; include __DIR__ . '/pma_fase4_ui.php'; ?>
        <?php if (!$canClinicalRead): ?>
            <div class="card-panel"><h2>Vista aggregata PMA</h2><p>Il tuo profilo può vedere conteggi e monitor con soli codici paziente. Nominativi e scheda clinica sono riservati a operatori e responsabili.</p><p><a class="btn" href="pma_monitor.php">Apri monitor aggregato</a></p></div>
        <?php elseif (!$selectedPaziente): ?>
            <!-- LISTA PAZIENTI -->
            <div class="card-panel">
                <h2 style="font-size: 1.05rem; margin-bottom: 12px; font-weight: 700;">Pazienti dell'evento (in carico: <?= $counts['ATTIVI'] ?? 0 ?>, chiusi: <?= $counts['CHIUSI'] ?? 0 ?>)</h2>
                <input type="text" id="searchPazienti" class="search-box" placeholder="Cerca per codice, cognome, stato...">
                <div class="table-responsive">
                    <table class="table-custom" id="tablePazienti">
                        <thead>
                            <tr>
                                <th>Codice</th>
                                <th>Anagrafica</th>
                                <th>Triage</th>
                                <th>Stato / Coda</th><th>Area / Postazione</th><th>Tempo</th><th>Azione</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($pazienti)): ?>
                                <tr><td colspan="8" style="text-align: center; color: var(--text-muted); padding: 25px;">Nessun paziente presente.</td></tr>
                            <?php else: ?>
                                <?php foreach ($pazienti as $p): ?>
                                    <tr>
                                        <td><strong><?= htmlspecialchars($p['codice_pma']) ?></strong></td>
                                        <td><?= htmlspecialchars(($p['cognome'] ?? '') . ' ' . ($p['nome'] ?? '')) ?></td>
                                        <td><span class="badge-triage bg-<?= strtolower(htmlspecialchars($p['codice_triage_attuale'])) ?>"><?= htmlspecialchars($p['codice_triage_attuale']) ?></span></td>
                                        <td>
                                            <?php if ($p['stato_paziente'] === 'CHIUSO'): ?>
                                                <span style="font-size:0.7rem; font-weight:bold; color:#4b5563;">CHIUSO (<?= htmlspecialchars($p['esito_uscita'] ?? '') ?>)</span>
                                            <?php else: ?>
                                                <span style="font-size:0.75rem; font-weight:600; color:#1d4ed8; background:#eff6ff; padding:3px 6px; border-radius:6px; display:inline-block;"><?= formatStatoPaziente($p['stato_paziente']) ?></span>
                                            <?php endif; ?>
                                        </td>
                                        <td><?= htmlspecialchars($p['pma_queue_status'] ?? '') ?></td><td><?php $posLabel='-'; foreach($pma1['positions'] as $pp){if((int)($pp['paziente_id']??0)===(int)$p['id']){$posLabel=$pp['area_nome'].' / '.$pp['codice'];break;}} echo htmlspecialchars($posLabel); ?></td><td><?= max(0,(int)floor((time()-strtotime($p['ora_ingresso']?:'now'))/60)) ?> min</td><td><a href="pma.php?id=<?= (int)$p['id'] ?>" class="btn btn-small" style="background:#0284c7;">Apri</a></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php else: ?>
            <!-- SCHEDA SINGOLO PAZIENTE -->
            <div class="card-panel">
                <a href="pma.php" class="btn btn-secondary" style="margin-bottom: 15px;">Torna alla lista pazienti</a>

                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #eee; padding-bottom: 12px; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <h2 style="font-size: 1.15rem; color: var(--text-main); margin: 0; font-weight: 700; word-break: break-all;"><?= htmlspecialchars($selectedPaziente['codice_pma']) ?> - <?= htmlspecialchars(($selectedPaziente['cognome'] ?? '') . ' ' . ($selectedPaziente['nome'] ?? '')) ?></h2>
                        <p style="font-size: 0.82rem; color: var(--text-muted); margin-top: 4px;">Ingresso: <?= date('d/m/Y H:i', strtotime($selectedPaziente['ora_ingresso'])) ?> • Stato: <strong style="color:#2563eb;"><?= formatStatoPaziente($selectedPaziente['stato_paziente']) ?></strong> • Triage: <span class="badge-triage bg-<?= strtolower(htmlspecialchars($selectedPaziente['codice_triage_attuale'])) ?>"><?= htmlspecialchars($selectedPaziente['codice_triage_attuale']) ?></span></p>
                    </div>
                    <?php if ($canExport): ?><a href="pma_report_pdf.php?type=paziente&id=<?= (int)$selectedPaziente['id'] ?>" target="_blank" rel="noopener" data-no-loading class="btn btn-small btn-success">Anteprima Scheda PDF</a> <a href="pma_report_pdf.php?type=paziente&id=<?= (int)$selectedPaziente['id'] ?>&download=1" download data-no-loading class="btn btn-small btn-success">Scarica Scheda PDF</a><?php endif; ?>
                </div>

                <?php $volList=$eventVolunteers; $mediciList=array_values(array_filter($eventVolunteers,static function($v){return stripos((string)($v['qualifica']??$v['ruolo']??''),'medic')!==false;})); if(!$mediciList)$mediciList=$eventVolunteers; $infermieriList=$eventVolunteers; $canClinicalRead=PmaFase0::canClinicalRead(); $pma2=[]; if($canClinicalRead){try{$pma2=PmaFase2::patientBundle($pdo,(int)$selectedPaziente['id'],$eventId);}catch(Throwable $ex){error_log('PMA Fase2 bundle: '.$ex->getMessage());}} include __DIR__ . '/pma_fase2_ui.php'; ?>
                <?php $pma3Patient=[]; if($canClinicalRead){try{$pma3Patient=PmaFase3::patientBundle($pdo,(int)$selectedPaziente['id'],$eventId);}catch(Throwable $ex){error_log('PMA Fase3 bundle: '.$ex->getMessage());}} $pma3RequestId=static function(){return PmaFase0::requestId();}; $isManager=PmaFase0::isManager(); $pma3Mode='patient'; include __DIR__ . '/pma_fase3_ui.php'; ?>
                <?php $pma4Patient=[]; if($canClinicalRead){try{$pma4Patient=PmaFase4::patientBundle($pdo,$eventId,(int)$selectedPaziente['id']);}catch(Throwable $ex){error_log('PMA Fase4 paziente: '.$ex->getMessage());}} if(empty($pma4Data)||!is_array($pma4Data)){$pma4Data=['aggregate'=>[],'viewer'=>!$canClinicalRead];} $pma4Mode='patient'; include __DIR__ . '/pma_fase4_ui.php'; ?>
                <div class="pma1-risk" role="status"><span>Triage <?= htmlspecialchars($selectedPaziente['codice_triage_attuale']) ?></span><span>Allergie: <?= htmlspecialchars(trim((string)($selectedPaziente['allergie']??''))?:'NON REGISTRATE - verificare') ?></span><span>Contaminazione: <?= !empty($selectedPaziente['is_contaminato'])?(empty($selectedPaziente['is_decontaminato'])?'CONTAMINATO':'Decontaminato'):'No' ?></span><span>Coda: <?= htmlspecialchars($selectedPaziente['pma_queue_status']??'') ?></span><span>Postazione: <?php $pl='Non assegnata';foreach($pma1['positions'] as $pp){if((int)($pp['paziente_id']??0)===(int)$selectedPaziente['id']){$pl=$pp['area_nome'].' / '.$pp['codice'];break;}}echo htmlspecialchars($pl); ?></span></div>
                <?php if(!$isClosed && $canModify): ?><div class="card-panel" style="margin-bottom:15px"><h3>Postazione, coda ed équipe</h3>
                <form method="POST" class="form-grid"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>"><input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>"><input type="hidden" name="action" value="pma1_assign_patient"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                <label>Postazione<select class="form-control" name="postazione_id" required><?php foreach($pma1['positions'] as $pp): if($pp['stato']!=='LIBERA' && (int)($pp['paziente_id']??0)!==(int)$selectedPaziente['id'])continue; ?><option value="<?= (int)$pp['id'] ?>"><?= htmlspecialchars($pp['area_nome'].' / '.$pp['codice'].' ('.$pp['stato'].')') ?></option><?php endforeach; ?></select></label>
                <label>Motivo spostamento<input class="form-control" name="motivo"></label><?php if($canClose): ?><label><input type="checkbox" name="override" value="1"> Override capacità/stato responsabile</label><?php endif; ?><button class="btn" type="submit">Assegna / sposta</button></form>
                <form method="POST" class="form-grid" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>"><input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>"><input type="hidden" name="action" value="pma1_queue_save"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                <label>Coda<select class="form-control" name="queue_status"><?php foreach(['ATTESA_TRIAGE','ATTESA_VALUTAZIONE','IN_TRATTAMENTO','ATTESA_RIVALUTAZIONE','PRONTO_EVACUAZIONE'] as $q): ?><option <?= ($selectedPaziente['pma_queue_status']??'')===$q?'selected':'' ?>><?= $q ?></option><?php endforeach; ?></select></label>
                <label>Prossima rivalutazione<input class="form-control" type="datetime-local" name="next_reassessment_at" value="<?= !empty($selectedPaziente['pma_next_reassessment_at'])?date('Y-m-d\TH:i',strtotime($selectedPaziente['pma_next_reassessment_at'])):'' ?>"></label>
                <label>Operatore assegnato<select class="form-control" name="assigned_volunteer_id"><option value="">-- Nessuno --</option><?php foreach($eventVolunteers as $v): ?><option value="<?= (int)$v['id'] ?>" <?= (int)($selectedPaziente['pma_assigned_volunteer_id']??0)===(int)$v['id']?'selected':'' ?>><?= htmlspecialchars(trim(($v['cognome']??'').' '.($v['nome']??''))) ?></option><?php endforeach; ?></select></label>
                <button class="btn" type="submit">Aggiorna coda</button></form>
                <form method="POST" style="margin-top:10px"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>"><input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>"><input type="hidden" name="action" value="pma1_release_patient"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>"><input class="form-control" name="motivo" placeholder="Motivo rilascio"><button class="btn btn-secondary" type="submit">Rilascia postazione</button></form></div><?php endif; ?>
                <!-- MODULO UNIFICATO STATO OPERATIVO E TRIAGE -->
                <?php if (!$isClosed && !$isVolunteer && $canModify): ?>
                    <form method="POST" style="background:#eff6ff; padding:15px; border-radius:12px; border:1px solid #bfdbfe; margin-bottom:15px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                        <input type="hidden" name="action" value="aggiorna_stato_e_triage">
                        <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                        <div style="font-weight:700; font-size:0.8rem; text-transform:uppercase; color:#1d4ed8; margin-bottom:10px; letter-spacing:0.5px;">Gestione Congiunta Triage e Stato</div>
                        
                        <div class="pma-inline-grid" style="display:grid; grid-template-columns: 1fr 1fr 2fr auto; gap:10px; align-items:center;">
                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Codice Triage</label>
                                <select name="codice_triage_attuale" class="form-control" onchange="handleUnifiedTriageChange(this)" required>
                                    <option value="P1" <?= $selectedPaziente['codice_triage_attuale'] === 'P1' ? 'selected' : '' ?>>P1 - Rosso</option>
                                    <option value="P2" <?= $selectedPaziente['codice_triage_attuale'] === 'P2' ? 'selected' : '' ?>>P2 - Giallo</option>
                                    <option value="P3" <?= $selectedPaziente['codice_triage_attuale'] === 'P3' ? 'selected' : '' ?>>P3 - Verde</option>
                                    <option value="P0" <?= $selectedPaziente['codice_triage_attuale'] === 'P0' ? 'selected' : '' ?>>P0 - Nero</option>
                                </select>
                            </div>

                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Stato Operativo</label>
                                <select name="stato_paziente" id="unifiedStatoSelect" class="form-control" <?= $selectedPaziente['codice_triage_attuale'] === 'P1' ? 'disabled' : '' ?> required>
                                    <option value="IN_ATTESA" <?= $selectedPaziente['stato_paziente'] === 'IN_ATTESA' ? 'selected' : '' ?>>In Attesa</option>
                                    <option value="IN_VISITA" <?= ($selectedPaziente['stato_paziente'] === 'IN_VISITA' || $selectedPaziente['codice_triage_attuale'] === 'P1') ? 'selected' : '' ?>>In Visita</option>
                                    <option value="ACCERTAMENTI" <?= $selectedPaziente['stato_paziente'] === 'ACCERTAMENTI' ? 'selected' : '' ?>>Accertamenti in Corso</option>
                                    <option value="OSSERVAZIONE" <?= $selectedPaziente['stato_paziente'] === 'OSSERVAZIONE' ? 'selected' : '' ?>>In Osservazione</option>
                                    <option value="PRONTO_USCITA" <?= $selectedPaziente['stato_paziente'] === 'PRONTO_USCITA' ? 'selected' : '' ?>>Pronto per Uscita</option>
                                </select>
                                <?php if ($selectedPaziente['codice_triage_attuale'] === 'P1'): ?>
                                    <input type="hidden" name="stato_paziente" value="IN_VISITA">
                                <?php endif; ?>
                            </div>

                            <div class="form-group u-m-0">
                                <label style="font-size:0.7rem; color:#1d4ed8; font-weight:700;">Motivazione / Note</label>
                                <input type="text" name="motivazione_cambio" class="form-control" placeholder="Inserisci motivazione..." required>
                            </div>

                            <div style="align-self:end;">
                                <button type="submit" class="btn" style="background:#1d4ed8; height:38px;">Salva</button>
                            </div>
                        </div>
                    </form>
                <?php endif; ?>


                <div class="clinical-section-box" style="margin-bottom:15px;">
                    <div style="font-weight:700;font-size:.8rem;text-transform:uppercase;margin-bottom:10px;">Identità, addendum e storia</div>
                    <p style="font-size:.85rem;">Stato identità: <strong><?= htmlspecialchars($selectedPaziente['identita_stato'] ?? 'IGNOTA') ?></strong>
                    <?php if (!empty($selectedPaziente['codice_fiscale'])): ?> • CF: <?= htmlspecialchars($selectedPaziente['codice_fiscale']) ?><?php endif; ?>
                    <?php if (!empty($selectedPaziente['data_nascita'])): ?> • Nascita: <?= htmlspecialchars($selectedPaziente['data_nascita']) ?><?php endif; ?></p>
                    <?php if ($isClosed && !$canClose): ?><p style="font-size:.85rem;">Scheda chiusa: correzione identità e addendum riservati a responsabile/amministratore.</p><?php endif; ?>
                    <?php if (!$isClosed || $canClose): ?>
                    <details style="margin-top:10px;"><summary>Correggi identità</summary>
                    <form method="POST" style="margin-top:10px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                        <input type="hidden" name="action" value="correggi_identita"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                        <div class="form-grid" style="grid-template-columns:1fr 1fr;">
                            <div class="form-group"><label>Cognome *</label><input name="cognome" class="form-control" required value="<?= htmlspecialchars($selectedPaziente['cognome'] ?? '') ?>"></div>
                            <div class="form-group"><label>Nome *</label><input name="nome" class="form-control" required value="<?= htmlspecialchars($selectedPaziente['nome'] ?? '') ?>"></div>
                            <div class="form-group"><label>Codice fiscale</label><input name="codice_fiscale" maxlength="16" class="form-control" value="<?= htmlspecialchars($selectedPaziente['codice_fiscale'] ?? '') ?>"></div>
                            <div class="form-group"><label>Data nascita</label><input type="date" name="data_nascita" class="form-control" value="<?= htmlspecialchars($selectedPaziente['data_nascita'] ?? '') ?>"></div>
                            <div class="form-group"><label>Sesso</label><select name="sesso" class="form-control"><?php foreach(['M','F','N.D.'] as $sx): ?><option value="<?= $sx ?>" <?= ($selectedPaziente['sesso']??'')===$sx?'selected':'' ?>><?= $sx ?></option><?php endforeach; ?></select></div>
                            <div class="form-group"><label>Età presunta</label><input type="number" min="0" max="130" name="eta_presunta" class="form-control" value="<?= htmlspecialchars($selectedPaziente['eta_presunta'] ?? '') ?>"></div>
                            <div class="form-group"><label>Stato identità</label><select name="identita_stato" class="form-control"><?php foreach(['IGNOTA','PRESUNTA','NOTA'] as $si): ?><option value="<?= $si ?>" <?= ($selectedPaziente['identita_stato']??'')===$si?'selected':'' ?>><?= $si ?></option><?php endforeach; ?></select></div>
                            <div class="form-group"><label>Segni particolari</label><input name="segni_particolari" class="form-control" value="<?= htmlspecialchars($selectedPaziente['segni_particolari'] ?? '') ?>"></div>
                        </div>
                        <div class="form-group"><label>Motivo correzione *</label><input name="motivo_correzione" class="form-control" required></div>
                        <button class="btn btn-small" type="submit">Salva identità tracciata</button>
                    </form></details>
                    <details style="margin-top:10px;"><summary>Aggiungi addendum</summary>
                    <form method="POST" style="margin-top:10px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                        <input type="hidden" name="action" value="aggiungi_addendum"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                        <div class="form-group"><label>Motivo *</label><input name="motivo_correzione" class="form-control" required></div>
                        <div class="form-group"><label>Testo addendum *</label><textarea name="testo_addendum" class="form-control" rows="3" required></textarea></div>
                        <button class="btn btn-small" type="submit">Registra addendum</button>
                    </form></details>
                    <?php endif; ?>
                    <?php if ($isClosed && $canClose): ?>
                    <details style="margin-top:10px;"><summary>Riapri scheda (responsabile)</summary>
                    <form method="POST" style="margin-top:10px;">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                        <input type="hidden" name="action" value="riapri_scheda_paziente"><input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                        <div class="form-group"><label>Motivo riapertura *</label><input name="motivo_correzione" class="form-control" required></div>
                        <button class="btn btn-small" type="submit">Riapri conservando storia</button>
                    </form></details>
                    <?php endif; ?>
                    <?php if (!empty($addenda)): ?><div style="margin-top:12px;"><strong>Storia correzioni/addendum</strong><ul style="font-size:.82rem;">
                        <?php foreach($addenda as $ad): ?><li><?= htmlspecialchars($ad['recorded_at']) ?> • <?= htmlspecialchars($ad['tipo']) ?> • <?= htmlspecialchars($ad['autore_nome'] ?? '') ?><?php if(!empty($ad['motivo'])): ?> • <?= htmlspecialchars($ad['motivo']) ?><?php endif; ?></li><?php endforeach; ?>
                    </ul></div><?php endif; ?>
                </div>

                <div class="pma-tabs-nav">
                    <button class="pma-tab-btn active" onclick="switchTab('tabClinica')">Clinica & Diario</button>
                    <button class="pma-tab-btn" onclick="switchTab('tabTerapie')">Terapie</button>
                    <button class="pma-tab-btn" onclick="switchTab('tabUscita')">Chiusura</button>
                </div>

                <!-- TAB 1: CLINICA E DIARIO -->
                <div id="tabClinica" class="pma-tab-pane active">
                    <div class="clinical-section-box">
                        <div style="font-weight:700; font-size:0.8rem; text-transform:uppercase; margin-bottom:10px; color:var(--text-main); letter-spacing:0.5px;">Clinica & Anamnesi</div>
                        <form method="POST">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                            <input type="hidden" name="action" value="aggiorna_anagrafica_clinica">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">

                            <div class="form-grid" style="grid-template-columns: repeat(4, 1fr); margin-bottom: 10px;">
                                <div class="form-group"><label>Peso (kg)</label><input type="number" step="0.1" name="peso" class="form-control" value="<?= htmlspecialchars($selectedPaziente['peso'] ?? '') ?>" <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>></div>
                                <div class="form-group"><label>Altezza (cm)</label><input type="number" name="altezza" class="form-control" value="<?= htmlspecialchars($selectedPaziente['altezza'] ?? '') ?>" <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>></div>
                                <div class="form-group"><label>Sesso</label><input type="text" class="form-control" readonly value="<?= htmlspecialchars($selectedPaziente['sesso'] ?? '') ?>"></div>
                                <div class="form-group"><label>Età</label><input type="text" class="form-control" readonly value="<?= htmlspecialchars($selectedPaziente['eta_presunta'] ?? '') ?>"></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Sintomi</label><textarea name="sintomi" class="form-control" rows="2" placeholder="Sintomi..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['sintomi'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Diagnosi</label><textarea name="diagnosi" class="form-control" rows="2" placeholder="Diagnosi..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['diagnosi'] ?? '') ?></textarea></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Trattamenti</label><textarea name="trattamenti" class="form-control" rows="2" placeholder="Trattamenti..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['trattamenti'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Allergie</label><textarea name="allergie" class="form-control" rows="2" placeholder="Allergie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['allergie'] ?? '') ?></textarea></div>
                            </div>

                            <div class="clinical-row">
                                <div class="form-group"><label>Patologie Croniche</label><textarea name="patologie_croniche" class="form-control" rows="2" placeholder="Patologie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['patologie_croniche'] ?? '') ?></textarea></div>
                                <div class="form-group"><label>Terapie in Corso</label><textarea name="terapie_corso" class="form-control" rows="2" placeholder="Terapie..." <?= ($isClosed || !$canModify) ? 'readonly' : '' ?>><?= htmlspecialchars($selectedPaziente['terapie_corso'] ?? '') ?></textarea></div>
                            </div>

                            <?php if ($canModify && !$isClosed && !$isVolunteer): ?>
                                <button type="submit" class="btn btn-small btn-secondary" style="margin-top:5px;">Salva Anamnesi</button>
                            <?php endif; ?>
                        </form>
                    </div>

                    <?php if (!$isClosed && !$isVolunteer): ?>
                        <form method="POST" style="background: #fafafa; padding: 12px; border-radius: 12px; border: 1px solid var(--border-color); margin-bottom: 15px;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                            <input type="hidden" name="action" value="registra_diario">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                            <div style="font-weight:700; font-size:0.75rem; text-transform:uppercase; margin-bottom:10px; color:var(--text-muted); letter-spacing:0.5px;">Nuova Rivalutazione & Parametri</div>
                            
                            <div class="form-grid" style="grid-template-columns: repeat(6, 1fr);">
                                <div class="form-group"><label>Triage</label>
                                    <select name="codice_triage_attuale" class="form-control">
                                        <option value="P1" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P1' ? 'selected' : '' ?>>P1</option>
                                        <option value="P2" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P2' ? 'selected' : '' ?>>P2</option>
                                        <option value="P3" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P3' ? 'selected' : '' ?>>P3</option>
                                        <option value="P0" <?= ($selectedPaziente['codice_triage_attuale'] ?? '') === 'P0' ? 'selected' : '' ?>>P0</option>
                                    </select>
                                </div>
                                <div class="form-group"><label>PA Sist.</label><input type="number" name="pa_sistolica" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>PA Diast.</label><input type="number" name="pa_diastolica" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>FC</label><input type="number" name="frequenza_cardiaca" class="form-control" placeholder="bpm"></div>
                                <div class="form-group"><label>FR</label><input type="number" name="frequenza_respiratoria" class="form-control" placeholder="atti/m"></div>
                                <div class="form-group"><label>Temp (°C)</label><input type="number" step="0.1" name="temperatura" class="form-control" placeholder="°C"></div>
                            </div>

                            <div class="form-grid" style="grid-template-columns: repeat(6, 1fr); margin-top:8px;">
                                <div class="form-group"><label>SpO₂ (A)</label><input type="number" name="spo2_aria" class="form-control" placeholder="%"></div>
                                <div class="form-group"><label>SpO₂ (O₂)</label><input type="number" name="spo2_o2" class="form-control" placeholder="%"></div>
                                <div class="form-group"><label>GCS</label><input type="number" name="gcs" class="form-control" placeholder="3-15"></div>
                                <div class="form-group"><label>EtCO₂</label><input type="number" step="0.1" name="etco2" class="form-control" placeholder="mmHg"></div>
                                <div class="form-group"><label>Glicemia</label><input type="number" name="glicemia" class="form-control" placeholder="mg/dl"></div>
                                <div class="form-group"><label>Dolore</label><input type="number" min="0" max="10" name="dolore" class="form-control" placeholder="0-10"></div>
                            </div>

                            <div class="form-group" style="margin-top: 10px; margin-bottom: 10px;">
                                <label>Note Evoluzione / Trattamento *</label>
                                <input type="text" name="note_evoluzione" class="form-control" required placeholder="Descrivi quadro clinico...">
                            </div>
                            <button type="submit" class="btn btn-small">Registra nel Diario</button>
                        </form>
                    <?php endif; ?>

                    <div style="margin-top: 15px;">
                        <div class="section-title">Cronologia Diario Clinico</div>
                        <div>
                            <?php if (empty($diarioClinico)): ?>
                                <p style="color:var(--text-muted); font-size:0.85rem;">Nessuna rivalutazione registrata.</p>
                            <?php else: ?>
                                <?php foreach ($diarioClinico as $dc): ?>
                                    <div class="timeline-card">
                                        <div style="display:flex; justify-content:space-between; align-items:center; border-bottom: 1px solid #eee; padding-bottom: 6px; margin-bottom: 6px;">
                                            <div>
                                                <span style="font-size: 0.72rem; color: var(--text-muted); text-transform: uppercase; font-weight: 700;">Triage:</span>
                                                <span class="badge-triage bg-<?= strtolower(htmlspecialchars($dc['codice_triage_momento'])) ?>"><?= htmlspecialchars($dc['codice_triage_momento']) ?></span>
                                            </div>
                                            <div style="font-size:0.75rem; color:var(--text-muted);">
                                                <?= date('d/m • H:i', strtotime($dc['created_at'])) ?>
                                            </div>
                                        </div>

                                        <div class="vitals-grid">
                                            <div class="vital-item"><span>PA</span><strong><?= htmlspecialchars($dc['pa_sistolica'] ?? '-') ?>/<?= htmlspecialchars($dc['pa_diastolica'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>FC</span><strong><?= htmlspecialchars($dc['frequenza_cardiaca'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>FR</span><strong><?= htmlspecialchars($dc['frequenza_respiratoria'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>SpO₂ A</span><strong><?= htmlspecialchars($dc['spo2_aria'] ?? '-') ?>%</strong></div>
                                            <div class="vital-item"><span>SpO₂ O₂</span><strong><?= htmlspecialchars($dc['spo2_o2'] ?? '-') ?>%</strong></div>
                                            <div class="vital-item"><span>Temp</span><strong><?= htmlspecialchars($dc['temperatura'] ?? '-') ?>°C</strong></div>
                                            <div class="vital-item"><span>GCS</span><strong><?= htmlspecialchars($dc['gcs'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>EtCO₂</span><strong><?= htmlspecialchars($dc['etco2'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>Glic.</span><strong><?= htmlspecialchars($dc['glicemia'] ?? '-') ?></strong></div>
                                            <div class="vital-item"><span>Dolore</span><strong><?= htmlspecialchars($dc['dolore'] ?? '-') ?></strong></div>
                                        </div>

                                        <p style="margin: 6px 0; font-size: 0.85rem; color: var(--text-main); line-height: 1.4; word-break: break-word;"><?= nl2br(htmlspecialchars($dc['note_evoluzione'])) ?></p>
                                        
                                        <div style="font-size: 0.7rem; color: var(--text-muted); text-align: right; border-top: 1px dashed #f0f0f0; padding-top: 4px; margin-top: 4px;">
                                            Operatore: <strong><?= htmlspecialchars($dc['operatore_nome']) ?></strong>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- TAB 2: TERAPIE E PRESCRIZIONI -->
                <div id="tabTerapie" class="pma-tab-pane">
                    <div style="margin-bottom: 15px;">
                        <div class="section-title u-mt-0">Prescrizioni Farmacologiche</div>
                        
                        <?php if (!$isClosed && !$isVolunteer): ?>
                            <form method="POST" style="background:#f0fdf4; padding:12px; border-radius:12px; border:1px solid #bbf7d0; margin-bottom:12px;">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                                <input type="hidden" name="action" value="prescrivi_farmaco">
                                <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                                <div style="font-weight:700; font-size:0.75rem; text-transform:uppercase; color:#166534; margin-bottom:8px; letter-spacing:0.5px;">Nuova Prescrizione</div>
                                <div class="pma-inline-grid" style="display:grid; grid-template-columns: 2fr 1fr 1fr; gap:8px; margin-bottom:8px;">
                                    <input type="text" name="farmaco" placeholder="Farmaco *" class="form-control" required>
                                    <input type="text" name="dose_prescritta" placeholder="Dosaggio *" class="form-control" required>
                                    <input type="text" name="via_somministrazione" placeholder="Via *" class="form-control" required>
                                </div>
                                <div class="pma-inline-grid" style="display:grid; grid-template-columns: 2fr 1fr auto; gap:8px; align-items:center;">
                                    <select name="medico_id" class="form-control" required>
                                        <option value="">-- Seleziona Medico --</option>
                                        <?php foreach ($mediciList as $m): ?>
                                            <option value="<?= (int)$m['id'] ?>">Dott. <?= htmlspecialchars(($m['cognome'] ?? '') . ' ' . ($m['nome'] ?? '')) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="datetime-local" name="data_ora_prescrizione" class="form-control" value="<?= date('Y-m-d\TH:i') ?>">
                                    <button type="submit" class="btn btn-small" style="background:#2563eb;">Prescrivi</button>
                                </div>
                            </form>
                        <?php endif; ?>

                        <div>
                            <ul style="list-style:none; font-size:0.85rem;">
                                <?php if (empty($prescrizioni)): ?>
                                    <li style="color:var(--text-muted); text-align:center; padding:15px;">Nessuna prescrizione registrata.</li>
                                <?php else: ?>
                                    <?php foreach ($prescrizioni as $pr): ?>
                                        <li style="padding: 10px; border: 1px solid var(--border-color); background:#fff; border-radius:10px; margin-bottom:8px;">
                                            <div style="display:flex; justify-content:space-between; align-items:flex-start; gap:10px; flex-wrap:wrap;">
                                                <div>
                                                    <strong><?= htmlspecialchars($pr['farmaco']) ?></strong> (<?= htmlspecialchars($pr['dose_prescritta']) ?> - <?= htmlspecialchars($pr['via_somministrazione']) ?>)
                                                    <br><span style="color:var(--text-muted); font-size:0.7rem;">Prescritto da: <strong><?= htmlspecialchars($pr['medico_nome']) ?></strong></span>
                                                </div>
                                                <div>
                                                    <?php if (($pr['stato'] ?? '') === 'da_somministrare' && !$isClosed && !$isVolunteer): ?>
                                                        <form method="POST" style="background:#fffbeb; padding:8px; border-radius:8px; border:1px solid #fde68a;">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                                                            <input type="hidden" name="action" value="somministra_terapia">
                                                            <input type="hidden" name="prescrizione_id" value="<?= (int)$pr['id'] ?>">
                                                            <select name="somministratore_id" class="form-control" style="font-size:0.8rem; margin-bottom:6px;" required>
                                                                <option value="">-- Chi ha somministrato? --</option>
                                                                <?php foreach ($infermieriList as $inf): ?>
                                                                    <option value="<?= (int)$inf['id'] ?>"><?= htmlspecialchars(($inf['cognome'] ?? '') . ' ' . ($inf['nome'] ?? '')) ?></option>
                                                                <?php endforeach; ?>
                                                            </select>
                                                            <input type="datetime-local" name="data_ora_somministrazione" class="form-control" style="font-size:0.8rem; margin-bottom:6px;" value="<?= date('Y-m-d\TH:i') ?>">
                                                            <button type="submit" class="btn btn-small btn-success" style="width:100%;">Conferma</button>
                                                        </form>
                                                    <?php elseif (($pr['stato'] ?? '') === 'annullata'): ?>
                                                        <div style="text-align:right;"><span style="color:#991b1b;font-weight:bold;font-size:.75rem;">Annullata</span><br><span style="font-size:.7rem;color:var(--text-muted);"><?= htmlspecialchars($pr['annullamento_motivo'] ?? '') ?></span></div>
                                                    <?php else: ?>
                                                        <div style="text-align:right;">
                                                            <span style="color:#166534; font-weight:bold; font-size:0.75rem;">Somministrato</span>
                                                            <br><span style="font-size:0.7rem; color:var(--text-muted);"><?= htmlspecialchars($pr['somministrata_da_nome'] ?? '') ?> • <?= htmlspecialchars($pr['data_ora_somministrazione'] ?? '') ?></span>
                                                            <?php if ($canClose): ?><details style="margin-top:8px;text-align:left;"><summary>Correggi somministrazione</summary>
                                                            <form method="POST" style="margin-top:8px;background:#fffbeb;padding:8px;border-radius:8px;border:1px solid #fde68a;">
                                                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                                <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                                                                <input type="hidden" name="action" value="correggi_somministrazione"><input type="hidden" name="prescrizione_id" value="<?= (int)$pr['id'] ?>">
                                                                <select name="somministratore_id" class="form-control" required><option value="">-- Sanitario corretto --</option><?php foreach($infermieriList as $inf): ?><option value="<?= (int)$inf['id'] ?>"><?= htmlspecialchars(trim($inf['cognome'].' '.$inf['nome'])) ?></option><?php endforeach; ?></select>
                                                                <input type="datetime-local" name="data_ora_somministrazione" class="form-control" required>
                                                                <input name="motivo_correzione" class="form-control" placeholder="Motivo correzione *" required>
                                                                <button class="btn btn-small" type="submit">Registra correzione</button>
                                                            </form></details><?php endif; ?>
                                                        </div>
                                                    <?php endif; ?>
                                                    <?php if (($pr['stato'] ?? '') === 'da_somministrare' && $canClose && !$isClosed): ?>
                                                        <details style="margin-top:8px;"><summary>Annulla prescrizione</summary><form method="POST">
                                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                                                            <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                                                            <input type="hidden" name="action" value="annulla_prescrizione"><input type="hidden" name="prescrizione_id" value="<?= (int)$pr['id'] ?>">
                                                            <input name="motivo_correzione" class="form-control" placeholder="Motivo *" required>
                                                            <button class="btn btn-small" type="submit">Annulla tracciata</button>
                                                        </form></details>
                                                    <?php endif; ?>
                                                </div>
                                            </div>
                                        </li>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </ul>
                        </div>
                    </div>
                </div>


                        <?php if (!empty($somministrazioni)): ?><div style="margin-top:12px;"><strong>Storico somministrazioni append-only</strong><ul style="font-size:.82rem;">
                        <?php foreach($somministrazioni as $sm): ?><li><?= htmlspecialchars($sm['recorded_at']) ?> • <?= htmlspecialchars($sm['tipo']) ?>/<?= htmlspecialchars($sm['stato']) ?> • <?= htmlspecialchars($sm['somministrata_da_nome'] ?? '') ?> • ora clinica <?= htmlspecialchars($sm['data_ora_somministrazione'] ?? '') ?><?php if(!empty($sm['motivo_correzione'])): ?> • <?= htmlspecialchars($sm['motivo_correzione']) ?><?php endif; ?></li><?php endforeach; ?>
                        </ul></div><?php endif; ?>
                <!-- TAB 3: CHIUSURA ED ESITO -->
                <div id="tabUscita" class="pma-tab-pane">
                    <?php if ($isClosed): ?>
                        <div style="background:#f3f4f6; padding:15px; border-radius:12px; border:1px solid #d1d5db;">
                            <div style="font-weight:700; font-size:0.9rem; text-transform:uppercase; color:#374151; margin-bottom:8px; letter-spacing:0.5px;">Scheda Paziente Chiusa</div>
                            <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Esito:</strong> <?= htmlspecialchars(str_replace('_', ' ', $selectedPaziente['esito_uscita'] ?? 'N.D.')) ?></p>
                            <?php if (!empty($selectedPaziente['ospedale_destinazione'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Ospedale:</strong> <?= htmlspecialchars($selectedPaziente['ospedale_destinazione']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($selectedPaziente['vettore_evacuazione'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Mezzo:</strong> <?= htmlspecialchars($selectedPaziente['vettore_evacuazione']) ?></p>
                            <?php endif; ?>
                            <?php if (!empty($selectedPaziente['note_chiusura'])): ?>
                                <p style="font-size:0.85rem; margin-bottom:4px;"><strong>Note:</strong> <?= htmlspecialchars($selectedPaziente['note_chiusura']) ?></p>
                            <?php endif; ?>
                            <p style="font-size:0.75rem; color:var(--text-muted); margin-top:8px;">Chiusura: <?= date('d/m/Y H:i', strtotime($selectedPaziente['ora_evacuazione'])) ?></p>
                        </div>
                    <?php elseif ($canClose): ?>
                        <form method="POST" style="background:#fef2f2; padding:15px; border-radius:12px; border:1px solid #fecaca;">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                            <input type="hidden" name="action" value="chiudi_scheda_paziente">
                            <input type="hidden" name="paziente_id" value="<?= (int)$selectedPaziente['id'] ?>">
                            <div style="font-weight:700; font-size:0.85rem; text-transform:uppercase; color:#991b1b; margin-bottom:10px; letter-spacing:0.5px;">Chiusura Scheda & Uscita</div>
                            
                            <div class="form-group" style="margin-bottom:12px;">
                                <label>Esito / Modalità di Uscita *</label>
                                <select name="esito_uscita" class="form-control" id="esitoSelect" onchange="toggleEsitoFields(this.value)" required>
                                    <option value="">-- Seleziona esito --</option>
                                    <option value="TRASFERIMENTO_OSPEDALE">Trasferimento in Ospedale</option>
                                    <option value="DIMESSO_DOMICILIO">Dimesso a Domicilio</option>
                                    <option value="RIFIUTO_TRATTAMENTO">Rifiuto Visita / Allontanamento</option>
                                    <option value="DECEDUTO">Codice Nero / Decesso in Loco</option>
                                </select>
                            </div>

                            <div id="ospedaleContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Dettagli Trasferimento</div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group"><label>Ospedale Ricevente *</label><input type="text" name="ospedale_destinazione" class="form-control" placeholder="Es. Ospedale Niguarda"></div>
                                    <div class="form-group">
                                        <label>Mezzo / Vettore *</label>
                                        <select name="vettore_evacuazione" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($squadreList as $sq): ?>
                                                <option value="<?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>">
                                                    <?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr 1fr;">
                                    <div class="form-group">
                                        <label>Colore Missione *</label>
                                        <select name="codice_colore_missione" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <option value="ROSSO">Rosso</option>
                                            <option value="GIALLO">Giallo</option>
                                            <option value="VERDE">Verde</option>
                                            <option value="BIANCO">Bianco</option>
                                        </select>
                                    </div>
                                    <div class="form-group"><label>Codice Missione</label><input type="text" name="codice_assegnazione" class="form-control" placeholder="Es. MISS-001"></div>
                                    <div class="form-group"><label>Scheda AREU</label><input type="text" name="codice_scheda_areu" class="form-control" placeholder="Es. AREU-123"></div>
                                </div>
                            </div>

                            <div id="coloreContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Dimissione in Loco</div>
                                <div class="form-group">
                                    <label>Codice Colore Esito (PS) *</label>
                                    <select name="codice_colore_uscita" class="form-control">
                                        <option value="">-- Seleziona --</option>
                                        <option value="BIANCO">Codice Bianco</option>
                                        <option value="VERDE">Codice Verde</option>
                                        <option value="GIALLO">Codice Giallo</option>
                                    </select>
                                </div>
                            </div>

                            <div id="decessoContainer" style="display:none; background:#fff; padding:12px; border-radius:10px; border:1px solid #fecaca; margin-bottom:12px;">
                                <div style="font-weight:bold; font-size:0.75rem; color:#991b1b; text-transform:uppercase; margin-bottom:8px;">Codice Nero / Decesso</div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group"><label>Ora Accertamento</label><input type="time" name="ora_decesso" class="form-control"></div>
                                    <div class="form-group"><label>Codice Missione AREU</label><input type="text" name="decesso_codice_missione" class="form-control" placeholder="Es. MISS-AREU"></div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr; margin-bottom:8px;">
                                    <div class="form-group">
                                        <label>Medico Accertatore</label>
                                        <select name="decesso_medico_id" class="form-control">
                                            <option value="">-- Seleziona --</option>
                                            <?php foreach ($mediciList as $med): ?>
                                                <option value="<?= (int)$med['id'] ?>">Dott. <?= htmlspecialchars(($med['cognome'] ?? '') . ' ' . ($med['nome'] ?? '')) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="form-group"><label>Medico Esterno</label><input type="text" name="decesso_medico_esterno" class="form-control" placeholder="Nome / Matricola"></div>
                                </div>
                                <div class="form-grid" style="grid-template-columns: 1fr 1fr;">
                                    <div class="form-group"><label>Autorità Avvisate</label><input type="text" name="autorita_avvisate" class="form-control" placeholder="Carabinieri / 118"></div>
                                    <div class="form-group"><label>Note Medico-Legali</label><input type="text" name="note_decesso" class="form-control" placeholder="Dettagli..."></div>
                                </div>
                            </div>

                            <div class="form-group" style="margin-bottom:12px;">
                                <label>Note / Verbale di Uscita</label>
                                <textarea name="note_chiusura" class="form-control" rows="2" placeholder="Annotazioni..."></textarea>
                            </div>

                            <button type="submit" class="btn btn-small" style="background:#991b1b;">Conferma Chiusura</button>
                        </form>
                    <?php endif; ?>
                </div>

            </div>
        <?php endif; ?>
    </div>

    <!-- MODALE GATE -->
    <?php if (!$isVolunteer && $canCreate): ?>
    <div id="gateModal" class="modal-overlay">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('gateModal')">&times;</button>
            <h2 style="color:var(--cri-red); font-size:1.15rem; margin-bottom:15px; font-weight:700;">Gate PMA • Triage d'Ingresso</h2>
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
                        <input type="hidden" name="client_request_id" value="<?= htmlspecialchars(PmaFase0::requestId()) ?>">
                <input type="hidden" name="action" value="accettazione_gate">

                <div class="form-group" style="margin-bottom:12px;">
                    <label>Operatore di Gate *</label>
                    <select name="operatore_gate_id" class="form-control" required>
                        <option value="">-- Seleziona operatore --</option>
                        <?php foreach ($volList as $v): ?>
                            <option value="<?= (int)$v['id'] ?>"><?= htmlspecialchars(($v['cognome'] ?? '') . ' ' . ($v['nome'] ?? '') . ' (' . ($v['specializzazione'] ?? 'Sanitario') . ')') ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-grid">
                    <div class="form-group"><label>Triage Iniziale *</label>
                        <select name="codice_triage" class="form-control" onchange="handleUnifiedTriageChange(this)" required>
                            <option value="P3" selected>P3 - Verde</option>
                            <option value="P2">P2 - Giallo</option>
                            <option value="P1">P1 - Rosso</option>
                            <option value="P0">P0 - Nero</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Stato Iniziale *</label>
                        <select name="stato_paziente" id="unifiedStatoSelect" class="form-control" required>
                            <option value="IN_ATTESA" selected>In Attesa</option>
                            <option value="IN_VISITA">In Visita</option>
                            <option value="ACCERTAMENTI">Accertamenti in Corso</option>
                            <option value="OSSERVAZIONE">In Osservazione</option>
                            <option value="PRONTO_USCITA">Pronto per Uscita</option>
                        </select>
                    </div>
                    <div class="form-group"><label>Stato AVPU *</label>
                        <select name="stato_coscienza_avpu" class="form-control">
                            <option value="Alert">Alert</option>
                            <option value="Verbal">Verbal</option>
                            <option value="Pain">Pain</option>
                            <option value="Unresponsive">Unresponsive</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid" style="grid-template-columns: 1fr 1fr;">
                    <div class="form-group"><label>Cognome</label><input type="text" name="cognome" class="form-control"></div>
                    <div class="form-group"><label>Nome</label><input type="text" name="nome" class="form-control"></div>
                </div>

                <div class="form-grid" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Codice Fiscale</label>
                        <input type="text" name="codice_fiscale" class="form-control" maxlength="16" placeholder="RSSMRA..." oninput="extractBirthDateFromCF(this.value)" style="text-transform: uppercase;">
                    </div>
                </div>

                <div class="form-grid" style="grid-template-columns: repeat(3, 1fr);">
                    <div class="form-group">
                        <label>Data Nascita</label>
                        <input type="date" name="data_nascita" id="data_nascita_gate" class="form-control" onchange="calcAge(this.value)">
                    </div>
                    <div class="form-group">
                        <label>Età</label>
                        <input type="number" name="eta_presunta" id="eta_input_gate" class="form-control">
                    </div>
                    <div class="form-group"><label>Sesso</label>
                        <select name="sesso" class="form-control">
                            <option value="N.D.">N.D.</option>
                            <option value="M">M</option>
                            <option value="F">F</option>
                        </select>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom:12px;">
                    <label>Segni Particolari / Abbigliamento</label>
                    <input type="text" name="segni_particolari" class="form-control" placeholder="Es. Giacca blu">
                </div>

                <div class="form-group" style="margin-bottom:15px;">
                    <label>Squadra di Arrivo / Arrivo da</label>
                    <select name="mezzo_arrivo" class="form-control">
                        <option value="">-- Seleziona squadra --</option>
                        <?php foreach ($squadreList as $sq): ?>
                            <option value="<?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>">
                                <?= htmlspecialchars(($sq['nome_squadra'] ?? '') . ' (' . ($sq['tipo_squadra'] ?? '') . ')') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="form-group" style="display:flex; align-items:center; gap:10px; margin-bottom:20px;">
                    <input type="checkbox" name="is_contaminato" value="1" id="cCheck" style="width:20px; height:20px;">
                    <label for="cCheck" style="margin:0; text-transform:none; color:var(--cri-red); font-weight:700;">Paziente Contaminato</label>
                </div>

                <div class="form-group"><label>Postazione iniziale (facoltativa)</label><select name="postazione_id" class="form-control"><option value="">-- Assegna dopo --</option><?php foreach($pma1['positions'] as $pp): if($pp['stato']!=='LIBERA')continue; ?><option value="<?= (int)$pp['id'] ?>"><?= htmlspecialchars($pp['area_nome'].' / '.$pp['codice']) ?></option><?php endforeach; ?></select></div>
                <label style="display:flex;gap:8px;align-items:flex-start;margin-bottom:15px;"><input type="checkbox" name="conferma_duplicato" value="1"> Confermo che è un paziente diverso se il sistema segnala un possibile duplicato</label>
                <div style="display:flex; gap:10px;">
                    <button type="submit" class="btn">Registra Paziente</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('gateModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        const searchInput = document.getElementById('searchPazienti');
        if (searchInput) {
            searchInput.addEventListener('input', function() {
                let filter = this.value.toLowerCase();
                let rows = document.querySelectorAll('#tablePazienti tbody tr');
                rows.forEach(row => {
                    let text = row.innerText.toLowerCase();
                    row.style.display = text.includes(filter) ? '' : 'none';
                });
            });
        }
    </script>
</body>
</html>