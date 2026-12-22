<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
User::requirePmaAccess();
require_once __DIR__ . '/classes/Tenant.php';
User::audit('pma_report_pdf_esportato', 'pma', $_GET['id'] ?? ($_GET['event_id'] ?? null));
require_once __DIR__ . '/classes/GeemPdf.php';

function h($val) {
    return htmlspecialchars((string)($val ?? ''));
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    exit('Accesso non autorizzato.');
}

if (!User::canCreate()) {
    http_response_code(403);
    exit('Accesso negato: registro PMA riservato a operatori, responsabili e amministratori.');
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId() ?? 1;
$activeTenantName = Tenant::getCurrentName();

$eventId = (int)$_SESSION['active_event_id'];
$type = $_GET['type'] ?? 'registro';
$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;

$stmtEvent = $pdo->prepare("SELECT * FROM events WHERE id = ?");
$stmtEvent->execute([$eventId]);
$event = $stmtEvent->fetch(PDO::FETCH_ASSOC);

if (!$event || ((!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) && (int)($event['comitato_id'] ?? 1) !== (int)Tenant::getCurrentId())) {
    exit('Evento non trovato.');
}

if ($type === 'paziente' && $id > 0) {
    $stP = $pdo->prepare("SELECT * FROM pma_pazienti WHERE id = ? AND event_id = ?");
    $stP->execute([$id, $eventId]);
    $paziente = $stP->fetch(PDO::FETCH_ASSOC);

    if (!$paziente) exit('Paziente non trovato.');

    $stD = $pdo->prepare("SELECT * FROM pma_diario_clinico WHERE paziente_id = ? ORDER BY created_at ASC");
    $stD->execute([$id]);
    $diario = $stD->fetchAll(PDO::FETCH_ASSOC);

    $stPr = $pdo->prepare("SELECT * FROM pma_prescrizioni WHERE paziente_id = ? ORDER BY id ASC");
    $stPr->execute([$id]);
    $prescrizioni = $stPr->fetchAll(PDO::FETCH_ASSOC);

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
        <tr>
            <td colspan="2"><b>Segni Particolari:</b> '.h($paziente['segni_particolari'] ?? 'Nessuno').'</td>
        </tr>
    </table>
    <br>
    
    <h3 style="color: #1d1d1f; font-size: 10pt; border-bottom: 1px solid #d2d2d7; padding-bottom: 3px; margin-top: 10px;">DIARIO CLINICO E PARAMETRI VITALI</h3>
    <table border="1" cellpadding="4" cellspacing="0" style="width:100%; font-size:8pt; border-color: #d2d2d7;">
        <tr style="background-color:#f5f5f7;">
            <th>Data/Ora</th>
            <th>Triage</th>
            <th>PA</th>
            <th>FC</th>
            <th>SpO2</th>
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
            <td>'.h($d['frequenza_cardiaca'] ?? '-').'</td>
            <td>'.h($d['spo2_aria'] ?? '-').'%</td>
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

    if (($paziente['stato_paziente'] ?? '') === 'CHIUSO') {
        $html .= '<br><br>
        <table border="1" cellpadding="6" cellspacing="0" style="width:100%; background-color:#fff5f5; font-size:9pt; border-color: #fecaca;">
            <tr><td><b>VERBALE DI CHIUSURA / USCITA</b><br><br>
            <b>Esito:</b> '.h(str_replace('_', ' ', $paziente['esito_uscita'] ?? '')).'<br>
            <b>Ospedale:</b> '.h($paziente['ospedale_destinazione'] ?? '-').'<br>
            <b>Vettore:</b> '.h($paziente['vettore_evacuazione'] ?? '-').'<br>
            <b>Codice Colore Missione:</b> '.h($paziente['codice_colore_missione'] ?? '-').'<br>
            <b>Codice Assegnazione:</b> '.h($paziente['codice_assegnazione'] ?? '-').'<br>
            <b>Scheda AREU:</b> '.h($paziente['codice_scheda_areu'] ?? '-').'<br>
            <b>Note:</b> '.h($paziente['note_chiusura'] ?? '-') .'
            </td></tr>
        </table>';
    }

    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output('Scheda_Paziente_'.$paziente['codice_pma'].'.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));

} else {
    $stAll = $pdo->prepare("SELECT * FROM pma_pazienti WHERE event_id = ? ORDER BY id ASC");
    $stAll->execute([$eventId]);
    $tutti = $stAll->fetchAll(PDO::FETCH_ASSOC);

    $pdf = new GeemPdf('L', 'Registro Generale PMA', [
        'titolo_intestazione' => 'Registro Generale Passaggio Pazienti PMA',
    ]);
    $pdf->AddPage('L', 'A4');
    $pdf->SetFont('helvetica', '', 9);

    $html = '
    <p style="font-size:9.5pt; margin-bottom: 10px;">Evento: <strong>'.h($event['nome'] ?? '').'</strong> | Data Estrazione: '.date('d/m/Y H:i').'</p>
    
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
            <td>'.h($p['ospedale_destinazione'] ? $p['ospedale_destinazione'].' ('.$p['vettore_evacuazione'].')' : ($p['esito_uscita'] ?? '-')).'</td>
        </tr>';
    }
    $html .= '</table>';

    $pdf->writeHTML($html, true, false, true, false, '');
    $pdf->Output('Registro_Generale_PMA.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
}
