<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/WarehouseAccess.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!WarehouseAccess::canExport()) {
    http_response_code(403);
    exit('Accesso negato: esportazione magazzino riservata a Operatore, Disaster Manager e Amministratore.');
}

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

$tenantScopeId = (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) ? (Tenant::getCurrentId() ?? 0) : null;
$stmtArticoli = $pdo->prepare("
    SELECT a.*, v.nome AS vol_nome, v.cognome AS vol_cognome
    FROM articoli a
    LEFT JOIN volunteers v ON a.volontario_inserimento_id = v.id
    " . ($tenantScopeId !== null ? "WHERE a.comitato_id = ?" : "") . "
    ORDER BY a.categoria ASC, a.nome ASC
");
$stmtArticoli->execute($tenantScopeId !== null ? [$tenantScopeId] : []);
$articoli = $stmtArticoli->fetchAll(PDO::FETCH_ASSOC);

foreach ($articoli as &$articolo) {
    if ($articolo['tipo_gestione'] === 'seriale') {
        $stmt = $pdo->prepare("SELECT numero_seriale, stato FROM articoli_seriali WHERE articolo_id = ? ORDER BY numero_seriale ASC");
        $stmt->execute([$articolo['id']]);
        $articolo['seriali_list'] = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $articolo['seriali_list'] = [];
    }
}
unset($articolo);

require_once __DIR__ . '/classes/GeemPdf.php';

$pdf = new GeemPdf('L', 'Inventario Magazzino', [
    'oggetto' => 'Giacenze e materiali a sistema',
    'footer' => 'GEEM - Inventario Magazzino',
]);
$pdf->AddPage();

$totaleArticoli = count($articoli);
$totaleQuantita = 0;
$totaleSeriali = 0;
$serialiDisponibili = 0;
foreach ($articoli as $articolo) {
    if ($articolo['tipo_gestione'] === 'seriale') {
        $totaleSeriali += count($articolo['seriali_list']);
        foreach ($articolo['seriali_list'] as $seriale) {
            if ($seriale['stato'] === 'disponibile') {
                $serialiDisponibili++;
            }
        }
    } else {
        $totaleQuantita += (int)$articolo['giacenza_attuale'];
    }
}

$pdf->SetTextColor(29, 29, 31);
$pdf->SetFont('helvetica', '', 8.5);
$pdf->Cell(0, 5, 'Generato il ' . date('d/m/Y H:i') . ' - Articoli a sistema: ' . $totaleArticoli . ' - Pezzi a quantità in giacenza: ' . $totaleQuantita . ' - Pezzi serializzati: ' . $totaleSeriali . ' (' . $serialiDisponibili . ' disponibili)', 0, 1, 'L');
$pdf->Ln(2);

$widths = [28, 58, 38, 30, 28, 55, 40];
$headers = ['Codice / Barcode', 'Articolo', 'Categoria', 'Ubicazione', 'Tipo gestione', 'Giacenza / Seriali', 'Documento ingresso'];
$printHeader = static function () use ($pdf, $widths, $headers): void {
    $pdf->SetFillColor(227, 6, 19);
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('helvetica', 'B', 7.5);
    $pdf->SetDrawColor(150, 150, 150);
    foreach ($headers as $i => $header) {
        $pdf->Cell($widths[$i], 7, $header, 1, 0, 'C', true);
    }
    $pdf->Ln();
    $pdf->SetTextColor(29, 29, 31);
    $pdf->SetFont('helvetica', '', 7.5);
};
$printHeader();

if (empty($articoli)) {
    $pdf->Cell(array_sum($widths), 8, 'Nessun articolo presente in magazzino.', 1, 1, 'C');
} else {
    foreach ($articoli as $articolo) {
        $ubicazione = 'C: ' . ($articolo['corsia'] ?: '-') . ' | S: ' . ($articolo['scaffale'] ?: '-') . ' | R: ' . ($articolo['ripiano'] ?: '-');
        if (!empty($articolo['cassetta'])) {
            $ubicazione .= ' | Cassetta: ' . $articolo['cassetta'];
        }
        $tipo = $articolo['tipo_gestione'] === 'seriale'
            ? 'Serializzato'
            : 'Quantità' . (!empty($articolo['e_consumabile']) ? ' (consumabile)' : '');
        if ($articolo['tipo_gestione'] === 'seriale') {
            if (empty($articolo['seriali_list'])) {
                $giacenza = 'Nessun seriale';
            } else {
                $righe = [];
                foreach ($articolo['seriali_list'] as $seriale) {
                    $righe[] = 'SN ' . $seriale['numero_seriale'] . ' [' . strtoupper((string)$seriale['stato']) . ']';
                }
                $giacenza = implode("\n", $righe);
            }
        } else {
            $giacenza = (int)$articolo['giacenza_attuale'] . ' pezzi';
        }
        $documento = ($articolo['numero_ddt_ingresso'] ?: 'N/D')
            . "\n" . ($articolo['data_ingresso'] ? date('d/m/Y', strtotime($articolo['data_ingresso'])) : 'N/D')
            . "\n" . ($articolo['provenienza'] === 'donazione' ? 'Donazione / Comodato' : 'Acquisto Comitato');

        $cells = [
            $articolo['codice_barre'] ?: 'N/D',
            $articolo['nome'],
            $articolo['categoria'] ?: 'Generico',
            $ubicazione,
            $tipo,
            $giacenza,
            $documento,
        ];

        $rowHeight = 7;
        foreach ($cells as $i => $cell) {
            $lines = $pdf->getNumLines((string)$cell, $widths[$i] - 2);
            $rowHeight = max($rowHeight, $lines * 3.8 + 2);
        }
        if ($pdf->GetY() + $rowHeight > 195) {
            $pdf->AddPage();
            $printHeader();
        }
        $x = $pdf->GetX();
        $y = $pdf->GetY();
        foreach ($cells as $i => $cell) {
            $pdf->SetXY($x, $y);
            $pdf->MultiCell($widths[$i], $rowHeight, (string)$cell, 1, $i === 1 ? 'L' : 'C', false, 0, '', '', true, 0, false, true, $rowHeight, 'M');
            $x += $widths[$i];
        }
        $pdf->SetXY(10, $y + $rowHeight);
    }
}

User::audit('magazzino_inventario_pdf_esportato', 'articoli', null, 'Articoli esportati: ' . $totaleArticoli);
$pdf->Output('inventario_magazzino_' . date('Y-m-d_His') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
exit;
