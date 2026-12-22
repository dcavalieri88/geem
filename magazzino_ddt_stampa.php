<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

if (file_exists(__DIR__ . '/classes/DB.php')) { require_once __DIR__ . '/classes/DB.php'; }
if (file_exists(__DIR__ . '/classes/User.php')) { require_once __DIR__ . '/classes/User.php'; }
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/WarehouseAccess.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: dashboard.php');
    exit;
}
if (!WarehouseAccess::canExport()) {
    http_response_code(403);
    exit('Accesso negato: stampa DDT riservata a Operatore, Disaster Manager e Amministratore.');
}

$ddtId = (int)($_GET['id'] ?? 0);
if ($ddtId <= 0) {
    die("ID Documento non valido.");
}

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

$ddt = null;
$righe = [];

try {
    $stmtDdt = $pdo->prepare("
        SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome, v.telefono AS vol_telefono
        FROM ddt d
        LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
        WHERE d.id = ?
    ");
    $stmtDdt->execute([$ddtId]);
    $ddt = $stmtDdt->fetch(PDO::FETCH_ASSOC);

    if (!$ddt) {
        die("DDT non trovato a sistema.");
    }

    $ddtComitatoId = (int)($ddt['comitato_id'] ?? 1);
    if ((!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) && (int)Tenant::getCurrentId() !== $ddtComitatoId) {
        die("Accesso negato: il documento appartiene a un altro comitato.");
    }

    $ddtComitato = Tenant::getById($ddtComitatoId);
    $ddtComitatoNome = $ddtComitato ? $ddtComitato['nome'] : 'Comitato';
    $ddtLogo = Tenant::getLogoFor($ddtComitatoId);
    $stmtSdi = $pdo->prepare("SELECT sdi FROM tenant_info WHERE comitato_id = ?");
    $stmtSdi->execute([$ddtComitatoId]);
    $ddtSdi = trim((string)($stmtSdi->fetchColumn() ?: 'Non configurato'));

    $stmtRighe = $pdo->prepare("
        SELECT dr.*, a.nome AS nome_articolo, a.tipo_gestione, s.numero_seriale
        FROM ddt_righe dr
        JOIN articoli a ON dr.articolo_id = a.id
        LEFT JOIN articoli_seriali s ON dr.seriale_id = s.id
        WHERE dr.ddt_id = ?
        ORDER BY a.nome ASC
    ");
    $stmtRighe->execute([$ddtId]);
    $righe = $stmtRighe->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {
    die("Errore caricamento documento: " . htmlspecialchars($e->getMessage()));
}

User::audit('magazzino_ddt_stampato', 'ddt', $ddtId, 'DDT: ' . $ddt['numero_ddt']);

require_once __DIR__ . '/classes/GeemPdf.php';

function ddt_h($valore): string {
    return htmlspecialchars((string)($valore ?? ''), ENT_QUOTES, 'UTF-8');
}

$indirizzo = trim((string)($ddt['dest_indirizzo'] ?? ''));
if ($indirizzo !== '') {
    $indirizzo .= '<br>' . ddt_h($ddt['dest_cap']) . ' ' . ddt_h($ddt['dest_comune']);
    if (!empty($ddt['dest_provincia'])) {
        $indirizzo .= ' (' . ddt_h($ddt['dest_provincia']) . ')';
    }
} else {
    $indirizzo = ddt_h($ddt['destinazione']);
}

$destinatario = '<strong>' . ddt_h($ddt['destinatario'] ?: 'N/D') . '</strong>';
if (!empty($ddt['partita_iva'])) {
    $destinatario .= '<br>P.IVA: ' . ddt_h($ddt['partita_iva']);
}
if (!empty($ddt['codice_fiscale'])) {
    $destinatario .= '<br>C.F.: ' . ddt_h($ddt['codice_fiscale']);
}

$responsabile = ddt_h(trim(($ddt['vol_cognome'] ?? '') . ' ' . ($ddt['vol_nome'] ?? '')));
if (!empty($ddt['vol_telefono'])) {
    $responsabile .= ' (' . ddt_h($ddt['vol_telefono']) . ')';
}

$pdf = new GeemPdf('P', 'Documento di Trasporto ' . $ddt['numero_ddt'], [
    'titolo_intestazione' => 'Documento di Trasporto',
    'oggetto' => 'DDT magazzino GEEM',
    'footer' => 'GEEM - DDT ' . $ddt['numero_ddt'],
    'tenant_id' => $ddtComitatoId,
]);
$pdf->AddPage();
$pdf->SetFont('helvetica', '', 9.5);
$pdf->SetTextColor(29, 29, 31);

$html = '<table cellpadding="5" cellspacing="0" style="width:100%;">'
    . '<tr>'
    . '<td style="width:55%;"><strong>Documento N° ' . ddt_h($ddt['numero_ddt']) . '</strong><br>'
    . 'Data uscita: ' . date('d/m/Y H:i', strtotime($ddt['data_uscita'])) . '</td>'
    . '<td style="width:45%; text-align:right;">Codice Fatturazione SDI: ' . ddt_h($ddtSdi) . '</td>'
    . '</tr></table><br>';

$html .= '<table border="1" cellpadding="6" cellspacing="0" style="width:100%; border-color:#000000;">'
    . '<tr>'
    . '<td style="width:50%;"><strong>SOGGETTO DESTINATARIO</strong><br>' . $destinatario . '</td>'
    . '<td style="width:50%;"><strong>LUOGO DI DESTINAZIONE / CONSEGNA</strong><br>' . $indirizzo . '</td>'
    . '</tr>'
    . '<tr>'
    . '<td style="width:50%;"><strong>CAUSALE DEL TRASPORTO</strong><br>'
    . ddt_h($ddt['causale_trasporto'] ?: 'Uscita Operativa per Emergenza') . '</td>'
    . '<td style="width:50%;"><strong>RESPONSABILE DEL CARICO</strong><br>' . $responsabile . '</td>'
    . '</tr></table><br>';

if (!empty($ddt['note'])) {
    $html .= '<table border="1" cellpadding="6" cellspacing="0" style="width:100%; border-color:#000000;">'
        . '<tr><td><strong>NOTE OPERATIVE</strong><br>' . ddt_h($ddt['note']) . '</td></tr></table><br>';
}

$html .= '<table border="1" cellpadding="5" cellspacing="0" style="width:100%; border-color:#000000;">'
    . '<thead><tr style="background-color:#f0f0f0; font-weight:bold;">'
    . '<th style="width:5%;">#</th>'
    . '<th style="width:55%;">Descrizione Materiale / Attrezzatura</th>'
    . '<th style="width:25%;">Identificativo / Numero Seriale</th>'
    . '<th style="width:15%; text-align:center;">Quantità Uscita</th>'
    . '</tr></thead><tbody>';
$i = 1;
foreach ($righe as $r) {
    $html .= '<tr>'
        . '<td style="width:5%;">' . $i++ . '</td>'
        . '<td style="width:55%;"><strong>' . ddt_h($r['nome_articolo']) . '</strong></td>'
        . '<td style="width:25%;">' . ($r['numero_seriale'] ? 'SN: ' . ddt_h($r['numero_seriale']) : 'Generico') . '</td>'
        . '<td style="width:15%; text-align:center;"><strong>' . (int)$r['quantita_uscita'] . '</strong></td>'
        . '</tr>';
}
$html .= '</tbody></table>';

$pdf->writeHTML($html, true, false, true, false, '');

$pdf->Ln(18);
$y = $pdf->GetY();
$pdf->SetFont('helvetica', 'B', 7.5);
foreach (['Firma Responsabile Carico (Magazzino)', 'Firma Conducente / Vettore', 'Firma Destinatario per Ricevuta'] as $indice => $firma) {
    $x = 10 + ($indice * 65);
    $pdf->Line($x, $y, $x + 58, $y);
    $pdf->SetXY($x, $y + 2);
    $pdf->MultiCell(58, 4, $firma, 0, 'C');
}

$nomeFile = 'DDT_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', (string)$ddt['numero_ddt']) . '.pdf';
$pdf->Output($nomeFile, ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
