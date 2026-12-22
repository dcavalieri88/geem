<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/PmaFase0.php';
require_once __DIR__ . '/classes/PmaFase1.php';
require_once __DIR__ . '/classes/PmaFase2.php';
require_once __DIR__ . '/classes/PmaFase3.php';
require_once __DIR__ . '/pma_fase3_pdf.php';
require_once __DIR__ . '/pma_fase3_paper_pdf.php';
require_once __DIR__ . '/pma_fase2_pdf.php';
User::requirePmaAccess();
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/GeemPdf.php';

function h($val) {
    return htmlspecialchars((string)($val ?? ''));
}
function txt($val, $empty = 'Non registrato') {
    $v = trim((string)($val ?? ''));
    return $v === '' ? $empty : $v;
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    exit('Accesso non autorizzato.');
}

$typeReq=$_GET['type'] ?? 'registro';
if (($typeReq==='comando' && !PmaFase0::canAggregate()) || ($typeReq!=='comando' && !PmaFase0::canExport())) {
    http_response_code(403);
    exit('Accesso negato al report PMA per il tuo profilo.');
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId();
$activeTenantName = Tenant::getCurrentName();

$eventId = (int)$_SESSION['active_event_id'];
$type = $_GET['type'] ?? 'registro';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

try { PmaFase1::ensureSchema($pdo); PmaFase2::ensureSchema($pdo); PmaFase3::ensureSchema($pdo); } catch (Throwable $e) { http_response_code(500); exit('Errore database PMA.'); }
$event = PmaFase0::event($pdo,$eventId,false);
if (!$event) { unset($_SESSION['active_event_id'],$_SESSION['active_event_name'],$_SESSION['is_pma_active']); http_response_code(403); exit('Evento PMA non disponibile nel contesto corrente.'); }
User::audit('pma_export_pdf','pma',$id ?: $eventId,'tipo='.$type);



if ($type === 'cartaceo_emergenza' || $type === 'moduli_numerati') {
    if (!PmaFase0::canClinicalRead()) { http_response_code(403); exit('Pacchetto cartaceo riservato a lettura clinica.'); }
    $forms=[]; $register=[];
    try { $pf=PmaFase3::paperForms($pdo,$eventId,null,false); $register=$pf['current'];
        foreach ($register as $f) $forms[]=['codice'=>$f['codice'],'tipo'=>$f['tipo'],'payload'=>$f['qr_payload']??PmaFase3::qrPayload($f['codice']),'stato'=>$f['stato'],'assegnato_a'=>$f['issued_to_testo']??''];
    } catch (Throwable $ex) { error_log('PMA Fase3 cartaceo: '.$ex->getMessage()); }
    $ctx=['event_name'=>$event['nome']??'','event_code'=>'EV'.$eventId,'forms'=>$forms,'register'=>$register,
        'include_instructions'=>true,'include_register'=>true];
    if ($type==='cartaceo_emergenza' && !$forms) { $ctx['blank_count']=20; $ctx['blank_type']='SCHEDA_PAZIENTE'; $ctx['blank_prefix']='PMA'.$eventId.'-EMERG'; }
    if ($type==='moduli_numerati' && !$forms) { $ctx['blank_count']=20; $ctx['blank_type']='GENERICO'; $ctx['blank_prefix']='PMA'.$eventId.'-MOD'; }
    $pdf=pma3_paper_pdf_render($ctx);
    $pdf->Output(($type==='cartaceo_emergenza'?'Pacchetto_emergenza_PMA_':'Moduli_numerati_PMA_').$eventId.'.pdf', ((($_GET['download']??'')==='1')?'D':'I'));
    exit;
}

if ($type === 'comando') {
    $d=PmaFase1::dashboard($pdo,$eventId);$cfg=$d['config'];$showNames=PmaFase0::canSeeNamesOnMonitor();
    $pdf=new GeemPdf('L','Report Comando PMA',['titolo_intestazione'=>'Posto Medico Avanzato - Comando e Flusso']);
    $pdf->AddPage('L','A4');$pdf->SetFont('helvetica','',9);
    $html='<p>Evento: <strong>'.h($event['nome']??'').'</strong> | Generato '.date('d/m/Y H:i').' | Stato '.h($cfg['stato_operativo']??'NON INIZIALIZZATO').($showNames?' | Responsabile '.h($cfg['responsabile_nome']??'-').' | Sostituto '.h($cfg['sostituto_nome']??'-'):'').'</p>';
    $html.='<h3>Capacità e saturazione</h3><p>Occupate '.(int)$d['occupied'].' / '.(int)$d['capacity'].' | Saturazione '.($d['saturation']===null?'n.d.':h($d['saturation']).'%').' | Pazienti in carico '.count($d['patients']).' | Oltre soglia '.count($d['stuck']).'</p>';
    $html.='<table border="1" cellpadding="4" cellspacing="0" style="width:100%"><tr style="background-color:#f5f5f7"><th>Area</th><th>Tipo</th><th>Occupati/Capacità</th><th>Libere</th><th>Pulizia</th><th>Fuori servizio</th><th>Responsabile</th></tr>';
    foreach($d['areas'] as $a)$html.='<tr><td>'.h($a['nome']).'</td><td>'.h($a['tipo']).'</td><td>'.(int)$a['occupati'].'/'.(int)$a['capacita'].'</td><td>'.(int)$a['libere'].'</td><td>'.(int)$a['pulizia'].'</td><td>'.(int)$a['fuori_servizio'].'</td><td>'.h($showNames?($a['responsabile_nome']??'-'):'-').'</td></tr>';
    $html.='</table><h3>Code operative</h3><table border="1" cellpadding="4" cellspacing="0" style="width:100%"><tr style="background-color:#f5f5f7"><th>Coda</th><th>Pazienti</th><th>Codici</th></tr>';
    foreach(['ATTESA_TRIAGE'=>'Attesa triage','ATTESA_VALUTAZIONE'=>'Attesa valutazione','IN_TRATTAMENTO'=>'In trattamento','ATTESA_RIVALUTAZIONE'=>'Attesa rivalutazione','PRONTO_EVACUAZIONE'=>'Pronti evacuazione'] as $qk=>$ql){$codes=[];foreach($d['queues'][$qk]??[] as $pp)$codes[]=$pp['codice_pma'].' '.$pp['codice_triage_attuale'].' '.$pp['queue_minutes'].'m';$html.='<tr><td>'.h($ql).'</td><td>'.count($d['queues'][$qk]??[]).'</td><td>'.h(implode(', ',$codes)).'</td></tr>';}
    $html.='</table><h3>Occupancy postazioni</h3><table border="1" cellpadding="4" cellspacing="0" style="width:100%"><tr style="background-color:#f5f5f7"><th>Area</th><th>Postazione</th><th>Stato</th><th>Paziente</th></tr>';
    foreach($d['positions'] as $pos){$pat=$pos['codice_pma']??'-';if($showNames&&!empty($pos['paziente_id']))$pat.=' '.trim(($pos['cognome']??'').' '.($pos['nome']??''));$html.='<tr><td>'.h($pos['area_nome']).'</td><td>'.h($pos['codice']).'</td><td>'.h($pos['stato']).'</td><td>'.h($pat).'</td></tr>';}
    $html.='</table><h3>Équipe e turni</h3><table border="1" cellpadding="4" cellspacing="0" style="width:100%"><tr style="background-color:#f5f5f7"><th>Volontario</th><th>Funzione</th><th>Area</th><th>Turno</th><th>Stato</th><th>Carico</th></tr>';
    foreach($d['team'] as $t)$html.='<tr><td>'.h($showNames?$t['volunteer_nome']:'Operatore').'</td><td>'.h($t['funzione']).'</td><td>'.h($t['area_nome']??'Tutto PMA').'</td><td>'.h(($t['turno_inizio']??'-').' - '.($t['turno_fine']??'-')).'</td><td>'.h($t['stato']).'</td><td>'.(int)$t['carico'].'</td></tr>';
    $html.='</table>';if(PmaFase0::canClinicalRead() && !empty($cfg['note_comando']))$html.='<h3>Note comando</h3><p>'.h($cfg['note_comando']).'</p>';
    try{$pma3d=PmaFase3::dashboard($pdo,$eventId,!$showNames); $html.=pma3_pdf_command_sections($pma3d,$showNames);}catch(Throwable $ex){error_log('PMA Fase3 comando PDF: '.$ex->getMessage());}
    $pdf->writeHTML($html,true,false,true,false,'');
    $pdf->Output('Comando_PMA_'.$eventId.'.pdf',((($_GET['download']??'')==='1')?'D':'I'));
    exit;
}

if ($type === 'paziente' && $id > 0) {
    $stP = $pdo->prepare("SELECT * FROM pma_pazienti WHERE id = ? AND event_id = ?");
    $stP->execute([$id, $eventId]);
    $paziente = $stP->fetch(PDO::FETCH_ASSOC);

    if (!$paziente) { http_response_code(403); exit('Paziente non trovato in questo evento.'); }

    $stD = $pdo->prepare("SELECT * FROM pma_diario_clinico WHERE paziente_id = ? ORDER BY created_at ASC");
    $stD->execute([$id]);
    $diario = $stD->fetchAll(PDO::FETCH_ASSOC);

    $stPr = $pdo->prepare("SELECT * FROM pma_prescrizioni WHERE paziente_id = ? ORDER BY id ASC");
    $stPr->execute([$id]);
    $prescrizioni = $stPr->fetchAll(PDO::FETCH_ASSOC);
    $stAdd=$pdo->prepare("SELECT * FROM pma_addenda WHERE paziente_id=? ORDER BY recorded_at,id"); $stAdd->execute([$id]); $addenda=$stAdd->fetchAll(PDO::FETCH_ASSOC);
    $stSom=$pdo->prepare("SELECT * FROM pma_somministrazioni WHERE paziente_id=? ORDER BY recorded_at,id"); $stSom->execute([$id]); $somministrazioni=$stSom->fetchAll(PDO::FETCH_ASSOC);

    $pdf = new GeemPdf('P', 'Report PMA Paziente', [
        'titolo_intestazione' => 'Posto Medico Avanzato - Scheda Clinica',
    ]);
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 9);

    $html = '
    <p style="font-size:9.5pt; margin-bottom: 10px;">Evento: <strong>'.h($event['nome'] ?? '').'</strong> | Codice Paziente: <strong>'.h($paziente['codice_pma'] ?? '').'</strong> | Ingresso: '.h($paziente['ora_ingresso'] ?? '').'</p>
    
    <table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:9pt; border-color: #d2d2d7;">
        <tr style="background-color:#f5f5f7;">
            <th colspan="2"><b>ANAGRAFICA E TRIAGE</b></th>
        </tr>
        <tr>
            <td><b>Nominativo:</b> '.h(($paziente['cognome'] ?? '').' '.($paziente['nome'] ?? '')).'</td>
            <td><b>Triage Ingresso:</b> '.h($paziente['codice_triage_ingresso'] ?? '').' | <b>Triage Attuale:</b> '.h($paziente['codice_triage_attuale'] ?? '').'</td>
        </tr>
        <tr>
            <td><b>Sesso:</b> '.h($paziente['sesso'] ?? '').' | <b>Età:</b> '.h($paziente['eta_presunta'] ?? 'N.D.').'</td>
            <td><b>Mezzo Arrivo:</b> '.h($paziente['mezzo_arrivo'] ?? 'N.D.').'</td>
        </tr>
        <tr><td><b>Identità:</b> '.h($paziente['identita_stato'] ?? 'IGNOTA').' | <b>CF:</b> '.h($paziente['codice_fiscale'] ?? '-').'</td><td><b>Nascita:</b> '.h($paziente['data_nascita'] ?? '-').' | <b>Stato:</b> '.h($paziente['stato_paziente'] ?? '-').'</td></tr>
        <tr><td colspan="2"><b>ALLERGIE:</b> '.h(txt($paziente['allergie'] ?? null, 'NON REGISTRATE - verificare con paziente/equipe')).'</td></tr>
        <tr><td><b>Patologie croniche:</b> '.h(txt($paziente['patologie_croniche'] ?? null)).'</td><td><b>Terapie in corso:</b> '.h(txt($paziente['terapie_corso'] ?? null, 'NON REGISTRATE - verificare')).'</td></tr>
        <tr><td><b>Sintomi:</b> '.h(txt($paziente['sintomi'] ?? null)).'</td><td><b>Diagnosi:</b> '.h(txt($paziente['diagnosi'] ?? null)).'</td></tr>
        <tr><td colspan="2"><b>Trattamenti:</b> '.h(txt($paziente['trattamenti'] ?? null)).'</td></tr>
        <tr><td><b>Peso/Altezza:</b> '.h($paziente['peso'] ?? '-').' kg / '.h($paziente['altezza'] ?? '-').' cm | <b>AVPU:</b> '.h($paziente['stato_coscienza_avpu'] ?? '-').'</td><td><b>Contaminato:</b> '.(!empty($paziente['is_contaminato'])?'SI':'NO').' | <b>Decontaminato:</b> '.(!empty($paziente['is_decontaminato'])?'SI':'NO').'</td></tr>
        <tr>
            <td colspan="2"><b>Segni Particolari:</b> '.h(txt($paziente['segni_particolari'] ?? null, 'Nessuno registrato')).'</td>
        </tr>'.
        (!empty($paziente['riaperta_at']) ? '<tr><td colspan="2"><b>Scheda riaperta:</b> '.h($paziente['riaperta_at']).' | <b>Motivo:</b> '.h(txt($paziente['riapertura_motivo'] ?? null)).' (chiusura precedente negli addendum)</td></tr>' : '') . '
    </table>
    <br>
    
    <h3 style="color: #1d1d1f; font-size: 10pt; border-bottom: 1px solid #d2d2d7; padding-bottom: 3px; margin-top: 10px;">DIARIO CLINICO E PARAMETRI VITALI</h3>
    <table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8pt; border-color: #d2d2d7;">
        <tr style="background-color:#f5f5f7;">
            <th>Data/Ora</th>
            <th>Triage</th>
            <th>PA</th>
            <th>FC/FR</th><th>SpO2 aria/O2</th><th>Temp/EtCO2/Glic/Dolore</th>
            <th>GCS</th>
            <th>Note Evoluzione</th>
            <th>Operatore</th>
        </tr>';
    
    foreach ($diario as $d) {
        $pa = (!empty($d['pa_sistolica']) && !empty($d['pa_diastolica'])) ? $d['pa_sistolica'].'/'.$d['pa_diastolica'] : '-';
        $html .= '<tr>
            <td>'.h(date('d/m H:i', strtotime($d['created_at']))).'</td>
            <td>'.h($d['codice_triage_momento']).'</td>
            <td>'.h($pa).'</td>
            <td>'.h(($d['frequenza_cardiaca'] ?? '-').' / '.($d['frequenza_respiratoria'] ?? '-')).'</td>
            <td>'.h(($d['spo2_aria'] ?? '-').'% / '.($d['spo2_o2'] ?? '-').'%').'</td>
            <td>'.h(($d['temperatura'] ?? '-').' / '.($d['etco2'] ?? '-').' / '.($d['glicemia'] ?? '-').' / '.($d['dolore'] ?? '-')).'</td>
            <td>'.h($d['gcs'] ?? '-').'</td>
            <td>'.h($d['note_evoluzione']).'</td>
            <td>'.h($d['operatore_nome']).' ('.h($d['operatore_ruolo']).')</td>
        </tr>';
    }
    $html .= '</table><br>';

    $html .= '<h3 style="color: #1d1d1f; font-size: 10pt; border-bottom: 1px solid #d2d2d7; padding-bottom: 3px; margin-top: 10px;">PRESCRIZIONI E SOMMINISTRAZIONI</h3>
    <table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8pt; border-color: #d2d2d7;">
        <tr style="background-color:#f5f5f7;">
            <th>Data Prescrizione</th>
            <th>Farmaco / Dosaggio / Via</th>
            <th>Prescritto da</th>
            <th>Stato</th>
            <th>Data Somministrazione</th>
            <th>Somministrato da</th>
        </tr>';
    foreach ($prescrizioni as $pr) {
        $dataPresc = !empty($pr['data_ora_prescrizione']) ? date('d/m H:i', strtotime($pr['data_ora_prescrizione'])) : '-';
        $dataSomm = !empty($pr['data_ora_somministrazione']) ? date('d/m H:i', strtotime($pr['data_ora_somministrazione'])) : '-';
        $farmacoInfo = '<b>'.h($pr['farmaco']).'</b><br>'.h($pr['dose_prescritta']).' - '.h($pr['via_somministrazione']);
        
        $html .= '<tr>
            <td>'.h($dataPresc).'</td>
            <td>'.$farmacoInfo.'</td>
            <td>'.h($pr['medico_nome']).'</td>
            <td>'.h($pr['stato']).'</td>
            <td>'.h($dataSomm).'</td>
            <td>'.h($pr['somministrata_da_nome'] ?? '-').'</td>
        </tr>';
    }
    $html .= '</table>';

    if (!empty($addenda)) { $html .= '<h3>Addendum e correzioni</h3><ul>'; foreach($addenda as $ad){
        $payload = json_decode((string)($ad['payload_json'] ?? ''), true);
        $extra = '';
        if (is_array($payload)) {
            if (!empty($payload['testo'])) $extra .= ' Testo: '.$payload['testo'];
            if (!empty($payload['chiusura_precedente']) && is_array($payload['chiusura_precedente'])) {
                $cp = $payload['chiusura_precedente'];
                $extra .= ' Chiusura precedente: esito '.txt($cp['esito_uscita'] ?? null,'-').', destinazione '.txt($cp['ospedale_destinazione'] ?? null,'-').', vettore '.txt($cp['vettore_evacuazione'] ?? null,'-').', chiusa '.txt($cp['chiuso_at'] ?? null,'-').', note '.txt($cp['note_chiusura'] ?? null,'-').'.';
            }
            if (($ad['tipo'] ?? '') === 'CHIUSURA') $extra .= ' Esito '.txt($payload['esito'] ?? null,'-').', destinazione '.txt($payload['ospedale'] ?? null,'-').', vettore '.txt($payload['vettore'] ?? null,'-').'.';
            if (($ad['tipo'] ?? '') === 'IDENTITA' && !empty($payload['prima'])) $extra .= ' Identita precedente: '.txt(($payload['prima']['cognome'] ?? '').' '.($payload['prima']['nome'] ?? ''),'-').' ('.txt($payload['prima']['identita_stato'] ?? null,'-').').';
        }
        $html .= '<li>'.h($ad['recorded_at'].' '.$ad['tipo'].' autore '.txt($ad['autore_nome'] ?? null,'-').' ('.txt($ad['autore_ruolo'] ?? null,'-').') motivo '.txt($ad['motivo'] ?? null,'-').$extra).'</li>';
    } $html .= '</ul>'; }
    if (!empty($somministrazioni)) { $html .= '<h3>Storico somministrazioni append-only</h3><ul>'; foreach($somministrazioni as $sm){ $html .= '<li>'.h($sm['recorded_at'].' '.$sm['tipo'].'/'.$sm['stato'].' somministrato da '.txt($sm['somministrata_da_nome'] ?? null,'-').' dose '.txt($sm['dose_snapshot'] ?? null,'-').' via '.txt($sm['via_snapshot'] ?? null,'-').' ora clinica '.txt($sm['data_ora_somministrazione'] ?? null,'-').' registrato da '.txt($sm['registrato_da_nome'] ?? null,'-').' '.txt($sm['motivo_correzione'] ?? null,'')).'</li>'; } $html .= '</ul>'; }
    $html .= '<p>Firma medico/responsabile: ______________________ &nbsp; Firma ricevente handover: ______________________</p>';
    if (($paziente['stato_paziente'] ?? '') === 'CHIUSO') {
        $html .= '<br><br>
        <table border="1" cellpadding="6" cellspacing="0" style="width:100%; background-color:#fff5f5; font-size:9pt; border-color: #fecaca;">
            <tr><td><b>VERBALE DI CHIUSURA / USCITA</b><br><br>
            <b>Esito:</b> '.h(str_replace('_', ' ', $paziente['esito_uscita'] ?? '')).'<br>
            <b>Ospedale:</b> '.h($paziente['ospedale_destinazione'] ?? '-').'<br>
            <b>Vettore:</b> '.h($paziente['vettore_evacuazione'] ?? '-').'<br>
            <b>Ora uscita:</b> '.h(txt($paziente['ora_evacuazione'] ?? null,'-')).' | <b>Scheda chiusa:</b> '.h(txt($paziente['chiuso_at'] ?? null,'-')).'<br><b>Colore uscita:</b> '.h($paziente['codice_colore_uscita'] ?? '-').'<br><b>Codice Colore Missione:</b> '.h($paziente['codice_colore_missione'] ?? '-').'<br>
            <b>Codice Assegnazione:</b> '.h($paziente['codice_assegnazione'] ?? '-').'<br>
            <b>Scheda AREU:</b> '.h($paziente['codice_scheda_areu'] ?? '-').'<br>
            <b>Note:</b> '.h($paziente['note_chiusura'] ?? '-') .'
            </td></tr>
        </table>';
    }

    try{$pma2=PmaFase2::patientBundle($pdo,$id,$eventId); $html.=pma2_pdf_sections($pma2,$paziente,true);}catch(Throwable $ex){error_log('PMA Fase2 PDF: '.$ex->getMessage());}
    try{$pma3b=PmaFase3::patientBundle($pdo,$id,$eventId); $html.=pma3_pdf_sections($pma3b,$paziente,true);}catch(Throwable $ex){error_log('PMA Fase3 PDF: '.$ex->getMessage());}
    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output('Scheda_Paziente_'.$paziente['codice_pma'].'.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));

} else {
    $stAll = $pdo->prepare("SELECT * FROM pma_pazienti WHERE event_id = ? ORDER BY id ASC");
    $stAll->execute([$eventId]);
    $tutti = $stAll->fetchAll(PDO::FETCH_ASSOC);
    $p0Attivi=0; $deceduti=0;
    foreach ($tutti as $pp) {
        if (($pp['codice_triage_attuale'] ?? '') === 'P0' && ($pp['stato_paziente'] ?? '') !== 'CHIUSO') $p0Attivi++;
        if (($pp['stato_paziente'] ?? '') === 'CHIUSO' && ($pp['esito_uscita'] ?? '') === 'DECEDUTO') $deceduti++;
    }

    $pdf = new GeemPdf('L', 'Registro Generale PMA', [
        'titolo_intestazione' => 'Registro Generale Passaggio Pazienti PMA',
    ]);
    $pdf->AddPage('L', 'A4');
    $pdf->SetFont('helvetica', '', 9);

    $html = '
    <p style="font-size:9.5pt; margin-bottom: 10px;">Evento: <strong>'.h($event['nome'] ?? '').'</strong> | Data Estrazione: '.date('d/m/Y H:i').' | Totale: '.count($tutti).' | P0 in carico: '.$p0Attivi.' | Deceduti accertati: '.$deceduti.'</p>
    
    <table border="1" cellpadding="5" cellspacing="0" style="width:100%; font-size:8.5pt; border-color: #d2d2d7;">
        <tr style="background-color:#f5f5f7; font-weight: bold;">
            <th>Codice PMA</th>
            <th>Ingresso</th>
            <th>Anagrafica</th>
            <th>T. Ing</th>
            <th>T. Att</th>
            <th>Stato</th>
            <th>Esito / Ospedale</th>
        </tr>';
    
    foreach ($tutti as $p) {
        $anagrafica = trim(($p['cognome'] ?? '').' '.($p['nome'] ?? ''));
        if ($anagrafica === '' || $anagrafica === 'Ignoto Ignoto') {
            $anagrafica = 'Ignoto ('.h($p['sesso'] ?? '').')';
        }
        $html .= '<tr>
            <td><b>'.h($p['codice_pma']).'</b></td>
            <td>'.h(date('d/m H:i', strtotime($p['ora_ingresso']))).'</td>
            <td>'.h($anagrafica).'</td>
            <td>'.h($p['codice_triage_ingresso']).'</td>
            <td><b>'.h($p['codice_triage_attuale']).'</b></td>
            <td>'.h($p['stato_paziente']).'</td>
            <td>'.h(trim(txt($p['esito_uscita'] ?? null,'-') . ($p['ospedale_destinazione'] ? ' - '.$p['ospedale_destinazione'].' ('.txt($p['vettore_evacuazione'] ?? null,'-').')' : ''))).'</td>
        </tr>';
    }
    $html .= '</table>';

    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output('Registro_Generale_PMA.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
}
