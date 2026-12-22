<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/Rendicontazione.php';

if (!isset($_SESSION['user_id'])) { header('Location: login.php'); exit; }

// Isolamento multitenant: senza comitato attivo non si leggono né si modificano dati.
// In particolare l'Amministratore Generale deve scegliere un comitato: niente fallback.
$tenantId = Rendicontazione::tenantId();
if ($tenantId === null) {
    $isGeneralAdmin = User::isGeneralAdmin();
    ?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rendicontazione • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css?v=20261217-geemt-rend1">
<style>.rend-sr-only{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}.rend-tenant-gate{max-width:760px;margin:40px auto;padding:20px}.rend-tenant-card{background:#fff;border:1px solid #d2d2d7;border-radius:20px;padding:28px}.rend-tenant-card h1{margin-top:0}.rend-tenant-card p{line-height:1.55;color:#475569}.rend-tenant-form{display:flex;gap:10px;flex-wrap:wrap;margin-top:20px}.rend-tenant-form select{min-height:46px;flex:1 1 280px}.rend-tenant-form button{min-height:46px;padding:10px 20px}</style>
</head><body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="rend-tenant-gate"><section class="rend-tenant-card">
<h1>Rendicontazione</h1>
<?php if ($isGeneralAdmin): ?>
<p>Seleziona il comitato da gestire. Budget, movimenti, donazioni, allegati ed export sono separati per comitato e non vengono mai mostrati insieme.</p>
<form method="POST" action="switch_comitato.php" class="rend-tenant-form"><?= geem_csrf_field() ?>
<label class="rend-sr-only" for="rend-comitato">Comitato</label>
<select id="rend-comitato" name="comitato_id" class="form-control" required>
<option value="">— Seleziona comitato —</option>
<?php foreach (Tenant::getAll() as $comitato): ?><option value="<?= (int)$comitato['id'] ?>"><?= htmlspecialchars((string)$comitato['nome'], ENT_QUOTES, 'UTF-8') ?></option><?php endforeach; ?>
</select>
<button type="submit" class="btn">Apri rendicontazione</button>
</form>
<?php else: ?>
<p>Il tuo account non ha un comitato attivo associato. Contatta l’amministratore: senza comitato non è possibile accedere alla rendicontazione.</p>
<?php endif; ?>
</section></main></body></html>
    <?php
    exit;
}
if (!Rendicontazione::canOverview()) { http_response_code(403); exit('Accesso negato.'); }

$pdo = DB::pdo();
Rendicontazione::ensureTables($pdo);
$manager = Rendicontazione::isManager();
$overviewOnly = Rendicontazione::isOverviewOnly();
$userId = Rendicontazione::userId();
$message = ''; $error = '';

function rend_h($v): string { return htmlspecialchars((string)($v ?? ''), ENT_QUOTES, 'UTF-8'); }

/** Neutralizza CSV/formula injection nelle celle testuali esportate. */
function rend_csv_cell($value) {
    if (!is_string($value)) return $value;
    // I numeri formattati (anche negativi/percentuali) restano numeri nel CSV.
    if (preg_match('/^[+-]?\d+(?:[.,]\d+)?%?$/', trim($value))) return $value;
    $probe = ltrim($value, " \t\r\n");
    if ($probe !== '' && str_contains("=+-@\t\r", $probe[0])) return "'" . $value;
    if ($value !== '' && ($value[0] === "\t" || $value[0] === "\r")) return "'" . $value;
    return $value;
}
function rend_fputcsv($stream, array $row): void {
    fputcsv($stream, array_map('rend_csv_cell', $row), ';');
}
function rend_private_download_headers(): void {
    header('Cache-Control: private, no-store');
    header('Pragma: no-cache');
    header('X-Content-Type-Options: nosniff');
}
function rend_export_limit_warning(string $label, int $total): string {
    return $total > 5000 ? 'AVVISO: export limitato alle prime 5000 righe su ' . $total . ' ' . $label . ' corrispondenti ai filtri. Restringi i filtri per esportare tutto.' : '';
}


function rend_pct(float $value, float $total): float { return $total > 0 ? max(0.0, min(100.0, $value / $total * 100)) : 0.0; }
function rend_pct_label(float $value, float $total): string { return number_format($total > 0 ? $value / $total * 100 : 0, 1, ',', '.') . '%'; }

/** Barre orizzontali UI senza librerie: valori e percentuali sempre visibili. */
function rend_chart_hbars(array $items, string $emptyMessage, ?float $totalForPct = null): string {
    $max = 0.0; $sum = 0.0;
    foreach ($items as $item) { $v = abs((float)$item['value']); $max = max($max, $v); $sum += max(0.0, (float)$item['value']); }
    if ($max <= 0) return '<p class="rend-chart-empty">' . rend_h($emptyMessage) . '</p>';
    $pctTotal = $totalForPct !== null ? $totalForPct : $sum;
    $aria = implode('; ', array_map(static fn($i) => $i['label'] . ' ' . Rendicontazione::money($i['value']) . ' (' . rend_pct_label(max(0.0,(float)$i['value']), $pctTotal) . ')', $items));
    $html = '<div class="rend-hbars" role="img" aria-label="' . rend_h($aria) . '">';
    foreach ($items as $item) {
        $value = (float)$item['value'];
        $width = $max > 0 ? abs($value) / $max * 100 : 0;
        $pct = rend_pct_label(max(0.0, $value), $pctTotal);
        $html .= '<div class="rend-hbar" title="' . rend_h($item['label'] . ': ' . Rendicontazione::money($value) . ' · ' . $pct) . '">'
            . '<span class="rend-hbar-label">' . rend_h($item['label']) . '</span>'
            . '<span class="rend-hbar-track"><span class="rend-hbar-fill" style="width:' . number_format($width,2,'.','') . '%;background:' . rend_h($item['color']) . '"></span></span>'
            . '<span class="rend-hbar-value">' . Rendicontazione::money($value) . ' <small>' . $pct . '</small></span></div>';
    }
    return $html . '</div>';
}

function rend_chart_donut(float $ordinario, float $evento): string {
    $total = $ordinario + $evento;
    if ($total <= 0) return '<p class="rend-chart-empty">Nessuna uscita approvata da ripartire tra ordinario ed eventi.</p>';
    $circ = 2 * M_PI * 52;
    $ordLen = $ordinario / $total * $circ;
    $evtLen = $evento / $total * $circ;
    $aria = 'Ordinario ' . Rendicontazione::money($ordinario) . ' (' . rend_pct_label($ordinario,$total) . '); Eventi '
        . Rendicontazione::money($evento) . ' (' . rend_pct_label($evento,$total) . ')';
    $html = '<div class="rend-donut-wrap"><svg class="rend-donut" viewBox="0 0 140 140" role="img" aria-label="' . rend_h($aria) . '">'
        . '<circle cx="70" cy="70" r="52" fill="none" stroke="#e5e5ea" stroke-width="22"></circle>'
        . '<circle cx="70" cy="70" r="52" fill="none" stroke="#2563eb" stroke-width="22" stroke-dasharray="' . number_format($ordLen,2,'.','') . ' ' . number_format($circ,2,'.','') . '" transform="rotate(-90 70 70)"><title>Ordinario: ' . rend_h(Rendicontazione::money($ordinario)) . '</title></circle>'
        . '<circle cx="70" cy="70" r="52" fill="none" stroke="#e30613" stroke-width="22" stroke-dasharray="' . number_format($evtLen,2,'.','') . ' ' . number_format($circ,2,'.','') . '" stroke-dashoffset="' . number_format(-$ordLen,2,'.','') . '" transform="rotate(-90 70 70)"><title>Eventi: ' . rend_h(Rendicontazione::money($evento)) . '</title></circle>'
        . '<text x="70" y="66" text-anchor="middle" class="rend-donut-total">' . rend_h(Rendicontazione::money($total)) . '</text>'
        . '<text x="70" y="84" text-anchor="middle" class="rend-donut-caption">uscite approvate</text></svg>'
        . '<ul class="rend-chart-legend">'
        . '<li><span class="rend-dot" style="background:#2563eb"></span>Ordinario <strong>' . Rendicontazione::money($ordinario) . '</strong> <small>' . rend_pct_label($ordinario,$total) . '</small></li>'
        . '<li><span class="rend-dot" style="background:#e30613"></span>Eventi <strong>' . Rendicontazione::money($evento) . '</strong> <small>' . rend_pct_label($evento,$total) . '</small></li>'
        . '</ul></div>';
    return $html;
}

function rend_chart_monthly(array $monthly): string {
    $names = [1=>'Gen',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mag',6=>'Giu',7=>'Lug',8=>'Ago',9=>'Set',10=>'Ott',11=>'Nov',12=>'Dic'];
    $max = 0.0;
    foreach ($monthly as $row) $max = max($max, (float)$row['uscite'], (float)$row['entrate']);
    if ($max <= 0) return '<p class="rend-chart-empty">Nessuna entrata o uscita approvata in questo anno. Il grafico si popolerà dopo la prima approvazione.</p>';
    $ariaParts = [];
    foreach ($monthly as $row) if ((float)$row['uscite'] > 0 || (float)$row['entrate'] > 0) $ariaParts[] = $names[(int)$row['mese']] . ' uscite ' . Rendicontazione::money($row['uscite']) . ', entrate ' . Rendicontazione::money($row['entrate']);
    $html = '<div class="rend-monthly-scroll"><div class="rend-monthly" role="img" aria-label="' . rend_h(implode('; ', $ariaParts)) . '">';
    foreach ($monthly as $row) {
        $m = (int)$row['mese']; $out = (float)$row['uscite']; $in = (float)$row['entrate'];
        $outH = $max > 0 ? $out / $max * 100 : 0; $inH = $max > 0 ? $in / $max * 100 : 0;
        $html .= '<div class="rend-month"><div class="rend-month-bars">'
            . '<span class="rend-vbar out" style="height:' . number_format(max($out > 0 ? 2 : 0, $outH),2,'.','') . '%" title="' . rend_h($names[$m] . ' uscite approvate: ' . Rendicontazione::money($out)) . '"></span>'
            . '<span class="rend-vbar in" style="height:' . number_format(max($in > 0 ? 2 : 0, $inH),2,'.','') . '%" title="' . rend_h($names[$m] . ' entrate approvate: ' . Rendicontazione::money($in)) . '"></span>'
            . '</div><span class="rend-month-label">' . $names[$m] . '</span></div>';
    }
    $html .= '</div></div><ul class="rend-chart-legend horizontal"><li><span class="rend-dot" style="background:#e30613"></span>Uscite approvate</li><li><span class="rend-dot" style="background:#15803d"></span>Entrate approvate</li></ul>';
    $html .= '<table class="rend-sr-only"><caption>Andamento mensile entrate e uscite approvate</caption><thead><tr><th>Mese</th><th>Uscite</th><th>Entrate</th></tr></thead><tbody>';
    foreach ($monthly as $row) $html .= '<tr><td>' . $names[(int)$row['mese']] . '</td><td>' . Rendicontazione::money($row['uscite']) . '</td><td>' . Rendicontazione::money($row['entrate']) . '</td></tr>';
    return $html . '</tbody></table>';
}

/** Barre orizzontali compatibili TCPDF: tabelle annidate e bgcolor, niente JS/SVG. */
function rend_pdf_hbars(string $title, array $items, string $emptyMessage, ?float $totalForPct = null): string {
    $html = '<h3>' . rend_h($title) . '</h3>';
    $max = 0.0; $sum = 0.0;
    foreach ($items as $item) { $max = max($max, abs((float)$item['value'])); $sum += max(0.0, (float)$item['value']); }
    if ($max <= 0) return $html . '<p>' . rend_h($emptyMessage) . '</p>';
    $pctTotal = $totalForPct !== null ? $totalForPct : $sum;
    $html .= '<table border="0" cellpadding="3">';
    foreach ($items as $item) {
        $value = (float)$item['value'];
        $w = (int)round(abs($value) / $max * 100);
        if ($w <= 0) $bar = '<table border="0" cellpadding="0"><tr><td width="100%" bgcolor="#eeeeee">&nbsp;</td></tr></table>';
        elseif ($w >= 100) $bar = '<table border="0" cellpadding="0"><tr><td width="100%" bgcolor="' . rend_h($item['color']) . '">&nbsp;</td></tr></table>';
        else $bar = '<table border="0" cellpadding="0"><tr><td width="' . $w . '%" bgcolor="' . rend_h($item['color']) . '">&nbsp;</td><td width="' . (100-$w) . '%" bgcolor="#eeeeee">&nbsp;</td></tr></table>';
        $html .= '<tr><td width="28%">' . rend_h($item['label']) . '</td><td width="44%">' . $bar . '</td><td width="28%" align="right">'
            . Rendicontazione::money($value) . ' (' . rend_pct_label(max(0.0,$value), $pctTotal) . ')</td></tr>';
    }
    return $html . '</table>';
}

function rend_pdf_monthly_chart(array $monthly): string {
    $names = [1=>'Gennaio',2=>'Febbraio',3=>'Marzo',4=>'Aprile',5=>'Maggio',6=>'Giugno',7=>'Luglio',8=>'Agosto',9=>'Settembre',10=>'Ottobre',11=>'Novembre',12=>'Dicembre'];
    $items = [];
    foreach ($monthly as $row) {
        if ((float)$row['uscite'] > 0) $items[] = ['label'=>$names[(int)$row['mese']] . ' uscite','value'=>(float)$row['uscite'],'color'=>'#e30613'];
        if ((float)$row['entrate'] > 0) $items[] = ['label'=>$names[(int)$row['mese']] . ' entrate','value'=>(float)$row['entrate'],'color'=>'#15803d'];
    }
    $total = array_sum(array_column($items, 'value'));
    return rend_pdf_hbars('Andamento mensile approvato', $items, 'Nessuna entrata o uscita approvata in questo anno.', $total);
}

function rend_csv_string(array $rows, array $budget, int $anno, string $warning = ''): string {
    $out = fopen('php://temp', 'r+'); fwrite($out, "\xEF\xBB\xBF");
    if ($warning !== '') rend_fputcsv($out, [$warning]);
    rend_fputcsv($out, ['Riepilogo budget annuale Area Emergenza e Soccorsi', $anno]);
    rend_fputcsv($out, ['Budget', number_format($budget['importo'],2,',',''), 'Entrate approvate', number_format($budget['entrate'],2,',',''), 'Speso impegnato', number_format($budget['impegnato'],2,',',''), 'Pagato/rimborsato', number_format($budget['pagato_rimborsato'],2,',',''), 'In attesa', number_format($budget['in_attesa'],2,',',''), 'Residuo', number_format($budget['residuo'],2,',',''), 'Percentuale utilizzata', number_format($budget['percentuale'],1,',','') . '%']);
    rend_fputcsv($out, []);
    rend_fputcsv($out, ['ID','Data','Ambito','Evento','Tipo','Categoria','Descrizione','Importo EUR','Fornitore/Beneficiario','Volontario anticipante','Metodo pagamento','Tipo documento','Riferimento documento','Fonte copertura','Stato','Note']);
    foreach ($rows as $r) rend_fputcsv($out, [$r['id'],$r['data_movimento'],$r['ambito'],$r['evento_nome'],$r['tipo'],$r['categoria'],$r['descrizione'],number_format((float)$r['importo'],2,',',''),$r['fornitore_beneficiario'],$r['volontario_anticipante_nome'],$r['metodo_pagamento'],$r['tipo_documento'] ?? '',$r['riferimento_documento'],$r['fonte_copertura'],Rendicontazione::STATI[$r['stato']],$r['note']]);
    rewind($out); $csv = stream_get_contents($out); fclose($out); return $csv;
}
function rend_pdf_string(array $rows, array $kpi, float $saldo, ?array $chartData = null, ?array $budget = null, ?int $anno = null, string $warning = ''): string {
    require_once __DIR__ . '/classes/GeemPdf.php';
    $pdf = new GeemPdf('L', 'Rendicontazione Area Emergenza e Soccorsi' . ($anno ? ' ' . $anno : ''), ['footer'=>'Rendicontazione GEEM']);
    $pdf->AddPage(); $pdf->SetFont('helvetica', '', 8);
    $html = ($warning !== '' ? '<p><strong>' . rend_h($warning) . '</strong></p>' : '') . '<p><strong>Entrate:</strong>' . Rendicontazione::money($kpi['entrate']) . ' &nbsp; <strong>Uscite:</strong> ' . Rendicontazione::money($kpi['uscite']) . ' &nbsp; <strong>Saldo:</strong> ' . Rendicontazione::money($saldo) . ' &nbsp; <strong>Da rimborsare:</strong> ' . Rendicontazione::money($kpi['da_rimborsare']) . '</p>';
    if ($chartData !== null && $budget !== null) {
        $disponibile = max(0.0, (float)$budget['disponibile']);
        $html .= rend_pdf_hbars('Budget, speso impegnato e residuo', [
            ['label'=>'Budget','value'=>(float)$budget['importo'],'color'=>'#2563eb'],
            ['label'=>'Speso impegnato','value'=>(float)$budget['impegnato'],'color'=>'#e30613'],
            ['label'=>'Residuo','value'=>(float)$budget['residuo'],'color'=>(float)$budget['residuo'] < 0 ? '#991b1b' : '#15803d'],
        ], 'Nessun budget o movimento approvato da rappresentare.', $disponibile);
        $html .= rend_pdf_monthly_chart($chartData['mensile']);
        $catItems=[]; $palette=['#e30613','#2563eb','#15803d','#f59e0b','#7c3aed','#0891b2','#db2777','#64748b','#65a30d'];
        foreach ($chartData['categorie'] as $i=>$cat) $catItems[]=['label'=>$cat['categoria'],'value'=>$cat['totale'],'color'=>$palette[$i % count($palette)]];
        $html .= rend_pdf_hbars('Spese approvate per categoria', $catItems, 'Nessuna spesa approvata per categoria in questo anno.', (float)$chartData['categorie_totale']);
        $ambitoTotale=(float)$chartData['ambito']['ordinario'] + (float)$chartData['ambito']['evento'];
        $html .= rend_pdf_hbars('Uscite approvate: ordinario ed eventi', [
            ['label'=>'Ordinario','value'=>(float)$chartData['ambito']['ordinario'],'color'=>'#2563eb'],
            ['label'=>'Eventi','value'=>(float)$chartData['ambito']['evento'],'color'=>'#e30613'],
        ], 'Nessuna uscita approvata da ripartire tra ordinario ed eventi.', $ambitoTotale);
        $html .= '<h3>Dettaglio registrazioni filtrate</h3>';
    }
    $html .= '<table border="1" cellpadding="3"><tr style="background-color:#f5f5f7;font-weight:bold;"><th width="9%">Data</th><th width="14%">Ambito / Evento</th><th width="9%">Tipo</th><th width="15%">Categoria</th><th width="25%">Descrizione</th><th width="10%">Importo</th><th width="10%">Stato</th><th width="8%">Documento</th></tr>';
    if (!$rows) $html .= '<tr><td colspan="8" align="center">Nessuna registrazione</td></tr>';
    foreach ($rows as $r) {
        $html .= '<tr><td>' . date('d/m/Y', strtotime($r['data_movimento'])) . '</td><td>' . rend_h($r['ambito'] === 'evento' ? ($r['evento_nome'] ?: 'Evento') : 'Ordinario') . '</td><td>' . rend_h(ucfirst($r['tipo'])) . '</td><td>' . rend_h($r['categoria']) . '</td><td>' . rend_h($r['descrizione']) . '</td><td align="right">' . Rendicontazione::money($r['importo']) . '</td><td>' . rend_h(Rendicontazione::STATI[$r['stato']]) . '</td><td>' . rend_h(trim((string)($r['tipo_documento'] ?? '') . ($r['riferimento_documento'] ? ' ' . $r['riferimento_documento'] : ''))) . '</td></tr>';
    }
    $html .= '</table>';
    $pdf->writeHTML($html, true, false, true, false, '');
    return $pdf->Output('rendicontazione.pdf', 'S');
}

function rend_donations_csv_string(array $rows, array $summary, int $anno, string $warning = ''): string {
    $out=fopen('php://temp','r+'); fwrite($out,"\xEF\xBB\xBF");
    if ($warning !== '') rend_fputcsv($out,[$warning]);
    rend_fputcsv($out,['Riepilogo donazioni Area Emergenza e Soccorsi',$anno]);
    $totRicevute=(float)($summary['totale_ricevute'] ?? ((float)$summary['denaro_ricevuto'] + (float)$summary['beni_servizi_ricevuti'])); $totPromesse=(float)($summary['totale_promesse'] ?? $summary['promesse_valore']);
    rend_fputcsv($out,['Valore totale donazioni ricevute',number_format($totRicevute,2,',',''),'Valore totale promesse',number_format($totPromesse,2,',',''),'Denaro ricevuto',number_format($summary['denaro_ricevuto'],2,',',''),'Beni/servizi ricevuti',number_format($summary['beni_servizi_ricevuti'],2,',',''),'Donatori',$summary['donatori']]);
    rend_fputcsv($out,[]);
    rend_fputcsv($out,['ID','Ambito','Evento','Area','Tipo','Stato','Data promessa','Data ricezione','Donatore','Tipo donatore','Referente','Email','Telefono','Descrizione','Quantità','Unità','Valore documentato / importo EUR','Valore stimato di mercato EUR','Valore EUR','Fonte valore','Metodo pagamento','Tipo documento','Riferimento documento','Destinazione/uso','Ringraziamento inviato','Data ringraziamento','Autorizzazione pubblicità','Movimento rendicontazione ID','Note']);
    foreach($rows as $r) rend_fputcsv($out,[$r['id'],$r['ambito'],$r['evento_nome'],$r['macroarea'],Rendicontazione::DONAZIONE_TIPI[$r['tipo']]??$r['tipo'],Rendicontazione::DONAZIONE_STATI[$r['stato']]??$r['stato'],$r['data_promessa'],$r['data_ricezione'],$r['donatore_nome'],Rendicontazione::DONATORE_TIPI[$r['donatore_tipo']]??$r['donatore_tipo'],$r['referente'],$r['email'],$r['telefono'],$r['descrizione'],$r['quantita'],$r['unita'],$r['valore_documentato']!==null?number_format((float)$r['valore_documentato'],2,',',''):'',$r['valore_stimato']!==null?number_format((float)$r['valore_stimato'],2,',',''):'',number_format(Rendicontazione::donationValue($r),2,',',''),$r['valore_documentato']!==null?'Documentato':($r['valore_stimato']!==null?'Stimato':'Da valorizzare'),$r['metodo_pagamento'],$r['tipo_documento'],$r['riferimento_documento'],$r['destinazione_uso'],$r['ringraziamento_inviato']?'Sì':'No',$r['ringraziamento_data'],Rendicontazione::AUTORIZZAZIONI_PUBBLICITA[$r['autorizzazione_pubblicita']]??$r['autorizzazione_pubblicita'],$r['movimento_id'],$r['note']]);
    rewind($out); $csv=stream_get_contents($out); fclose($out); return $csv;
}
function rend_donations_pdf_string(array $rows, array $summary, int $anno, ?array $breakdown = null, string $warning = ''): string {
    require_once __DIR__ . '/classes/GeemPdf.php';
    $pdf=new GeemPdf('L','Donazioni Area Emergenza e Soccorsi '.$anno,['footer'=>'Rendicontazione GEEM - Donazioni']);
    $pdf->AddPage(); $pdf->SetFont('helvetica','',8);
    $totRicevute=(float)($summary['totale_ricevute'] ?? ((float)$summary['denaro_ricevuto'] + (float)$summary['beni_servizi_ricevuti']));
    $totPromesse=(float)($summary['totale_promesse'] ?? $summary['promesse_valore']);
    $html=($warning!==''?'<p><strong>'.rend_h($warning).'</strong></p>':'').'<h2>Valore economico delle donazioni '.$anno.'</h2><table border="1" cellpadding="6"><tr style="background-color:#fee2e2;font-weight:bold;"><td width="50%">Valore totale donazioni ricevute<br><font size="13">'.Rendicontazione::money($totRicevute).'</font><br><small>Denaro + beni/servizi</small></td><td width="50%">Valore totale promesse<br><font size="13">'.Rendicontazione::money($totPromesse).'</font><br><small>'.(int)$summary['promesse_numero'].' promesse / in attesa</small></td></tr></table>';
    $html.='<p><strong>Denaro ricevuto:</strong> '.Rendicontazione::money($summary['denaro_ricevuto']).' &nbsp; <strong>Beni/servizi ricevuti:</strong> '.Rendicontazione::money($summary['beni_servizi_ricevuti']).' &nbsp; <strong>Donatori:</strong> '.(int)$summary['donatori'].'</p>';
    $html.='<p>Valore usato: documentato se presente, altrimenti stimato di mercato.</p>';
    $html.='<p>I beni e servizi sono rendicontati a valore separato e non aumentano il budget contante. Le donazioni in denaro aumentano le entrate solo dopo registrazione esplicita del movimento collegato.</p>';
    if ($breakdown !== null) {
        $tipoTotale=(float)$breakdown['denaro_ricevuto'] + (float)$breakdown['beni_servizi_ricevuti'];
        $html .= rend_pdf_hbars('Donazioni ricevute per tipo', [
            ['label'=>'Denaro','value'=>(float)$breakdown['denaro_ricevuto'],'color'=>'#15803d'],
            ['label'=>'Beni','value'=>(float)$breakdown['beni_ricevuti'],'color'=>'#2563eb'],
            ['label'=>'Servizi','value'=>(float)$breakdown['servizi_ricevuti'],'color'=>'#7c3aed'],
            ['label'=>'Beni + servizi','value'=>(float)$breakdown['beni_servizi_ricevuti'],'color'=>'#0891b2'],
        ], 'Nessuna donazione ricevuta da rappresentare in questo anno.', $tipoTotale);
        $statoTotale=(float)$breakdown['ricevute_valore'] + (float)$breakdown['promesse_valore'];
        $html .= rend_pdf_hbars('Donazioni per stato', [
            ['label'=>'Valore totale ricevute/consegnate (' . (int)$breakdown['ricevute_numero'] . ')','value'=>(float)$breakdown['ricevute_valore'],'color'=>'#991b1b'],
            ['label'=>'Valore totale promesse/in attesa (' . (int)$breakdown['promesse_numero'] . ')','value'=>(float)$breakdown['promesse_valore'],'color'=>'#64748b'],
        ], 'Nessuna donazione ricevuta o promessa da rappresentare in questo anno.', $statoTotale);
        $html .= '<h3>Dettaglio donazioni filtrate</h3>';
    }
    $html.='<table border="1" cellpadding="3"><tr style="background-color:#f5f5f7;font-weight:bold;"><th width="9%">Data</th><th width="13%">Area / Ambito</th><th width="17%">Donatore</th><th width="28%">Descrizione</th><th width="10%">Tipo / Stato</th><th width="11%">Valore €</th><th width="12%">Documento</th></tr>';
    if(!$rows) $html.='<tr><td colspan="7" align="center">Nessuna donazione</td></tr>';
    foreach($rows as $r){
      $data=$r['data_ricezione']?:$r['data_promessa'];
      $html.='<tr><td>'.($data?date('d/m/Y',strtotime($data)):'').'</td><td>'.'Emergenze'.'<br>'.rend_h($r['ambito']==='evento'?($r['evento_nome']?:'Evento'):'Ordinario').'</td><td><strong>'.rend_h($r['donatore_nome']).'</strong><br>'.rend_h(Rendicontazione::DONATORE_TIPI[$r['donatore_tipo']]??$r['donatore_tipo']).'</td><td>'.rend_h($r['descrizione']).($r['destinazione_uso']?'<br><small>Uso: '.rend_h($r['destinazione_uso']).'</small>':'').'</td><td>'.rend_h(Rendicontazione::DONAZIONE_TIPI[$r['tipo']]??$r['tipo']).'<br>'.rend_h(Rendicontazione::DONAZIONE_STATI[$r['stato']]??$r['stato']).'</td><td align="right"><strong>'.Rendicontazione::money(Rendicontazione::donationValue($r)).'</strong><br><small>'.($r['valore_documentato']!==null?'Documentato':($r['valore_stimato']!==null?'Stimato':'Da valorizzare')).'</small></td><td>'.rend_h(trim((string)($r['tipo_documento']??'').($r['riferimento_documento']?' '.$r['riferimento_documento']:''))).'</td></tr>';
    }
    $html.='</table>';
    $pdf->writeHTML($html,true,false,true,false,'');
    return $pdf->Output('donazioni.pdf','S');
}
function rend_triennial_pdf_string(PDO $pdo, int $anno): string {
    require_once __DIR__ . '/classes/GeemPdf.php';
    $anni = [$anno - 2, $anno - 1, $anno];
    $dati = [];
    foreach ($anni as $a) $dati[$a] = Rendicontazione::budgetSummary($pdo, $a);
    $pdf = new GeemPdf('L', 'Report triennale Rendicontazione Area Emergenza e Soccorsi', ['footer'=>'Rendicontazione GEEM - Report triennale']);
    $pdf->AddPage(); $pdf->SetFont('helvetica', '', 8.5);
    $html = '<h2>Confronto ' . $anni[0] . ' - ' . $anni[2] . '</h2>';
    $html .= '<p>Budget annuale complessivo Area Emergenza e Soccorsi, ordinario ed eventi. Residuo = budget + entrate approvate - speso impegnato.</p>';
    $righe = [
        ['Budget', 'importo', 'money'], ['Speso impegnato', 'impegnato', 'money'],
        ['Pagato / rimborsato', 'pagato_rimborsato', 'money'], ['In attesa', 'in_attesa', 'money'],
        ['Entrate approvate', 'entrate', 'money'], ['Residuo', 'residuo', 'money'],
        ['Percentuale utilizzata', 'percentuale', 'percent'],
        ['Uscite approvate ordinario', 'ordinario_impegnato', 'money'],
        ['Uscite approvate eventi', 'eventi_impegnato', 'money'],
    ];
    $html .= '<table border="1" cellpadding="4"><tr style="background-color:#f5f5f7;font-weight:bold;"><th width="34%">Indicatore</th>';
    foreach ($anni as $a) $html .= '<th width="22%" align="right">' . $a . '</th>';
    $html .= '</tr>';
    foreach ($righe as [$label, $key, $fmt]) {
        $html .= '<tr><td>' . rend_h($label) . '</td>';
        foreach ($anni as $a) {
            $v = (float)($dati[$a][$key] ?? 0);
            $html .= '<td align="right">' . ($fmt === 'percent' ? number_format($v, 1, ',', '.') . '%' : Rendicontazione::money($v)) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</table><br><h3>Variazioni speso impegnato rispetto all’anno precedente</h3>';
    $html .= '<table border="1" cellpadding="4"><tr style="background-color:#f5f5f7;font-weight:bold;"><th width="34%">Confronto</th><th width="33%" align="right">Variazione €</th><th width="33%" align="right">Variazione %</th></tr>';
    for ($i = 1; $i < 3; $i++) {
        $prev = (float)$dati[$anni[$i-1]]['impegnato']; $cur = (float)$dati[$anni[$i]]['impegnato']; $diff = $cur - $prev;
        $pct = $prev != 0.0 ? number_format($diff / abs($prev) * 100, 1, ',', '.') . '%' : ($cur == 0.0 ? '0,0%' : 'n.d.');
        $html .= '<tr><td>' . $anni[$i] . ' su ' . $anni[$i-1] . '</td><td align="right">' . ($diff > 0 ? '+' : '') . Rendicontazione::money($diff) . '</td><td align="right">' . $pct . '</td></tr>';
    }
    $totBudget = array_sum(array_column($dati, 'importo'));
    $totEntrate = array_sum(array_column($dati, 'entrate'));
    $totImpegnato = array_sum(array_column($dati, 'impegnato'));
    $totPagato = array_sum(array_column($dati, 'pagato_rimborsato'));
    $totAttesa = array_sum(array_column($dati, 'in_attesa'));
    $totResiduo = array_sum(array_column($dati, 'residuo'));
    $totPct = ($totBudget + $totEntrate) > 0 ? $totImpegnato / ($totBudget + $totEntrate) * 100 : 0;
    $html .= '</table><br><h3>Totale triennio</h3><table border="1" cellpadding="4">';
    foreach ([['Budget complessivo',$totBudget],['Entrate approvate',$totEntrate],['Speso impegnato',$totImpegnato],['Pagato / rimborsato',$totPagato],['In attesa',$totAttesa],['Somma residui annuali',$totResiduo]] as [$label,$v]) {
        $html .= '<tr><td width="67%">' . rend_h($label) . '</td><td width="33%" align="right">' . Rendicontazione::money($v) . '</td></tr>';
    }
    $html .= '<tr><td>Percentuale utilizzata triennio</td><td align="right">' . number_format($totPct,1,',','.') . '%</td></tr></table>';
    $donazioni = [];
    foreach ($anni as $a) $donazioni[$a] = Rendicontazione::donationSummary($pdo, $a);
    $html .= '<br><h3>Riepilogo donazioni</h3><table border="1" cellpadding="4"><tr style="background-color:#f5f5f7;font-weight:bold;"><th width="34%">Indicatore donazioni</th>';
    foreach ($anni as $a) $html .= '<th width="22%" align="right">' . $a . '</th>';
    $html .= '</tr>';
    foreach ([['Valore totale donazioni ricevute','totale_ricevute','money'],['Valore totale promesse','totale_promesse','money'],['Denaro ricevuto','denaro_ricevuto','money'],['Beni/servizi ricevuti (valore separato)','beni_servizi_ricevuti','money'],['Numero donatori','donatori','int'],['Ringraziamenti da inviare','ringraziamenti_da_inviare','int']] as [$label,$key,$fmt]) {
        $html .= '<tr><td>' . rend_h($label) . '</td>';
        foreach ($anni as $a) $html .= '<td align="right">' . ($fmt==='money' ? Rendicontazione::money($donazioni[$a][$key]) : (int)$donazioni[$a][$key]) . '</td>';
        $html .= '</tr>';
    }
    $html .= '</table><p>Beni e servizi non aumentano il budget contante. Il denaro ricevuto è conteggiato nelle entrate solo se collegato esplicitamente a un movimento di rendicontazione.</p>';
    $pdf->writeHTML($html, true, false, true, false, '');
    $html = '';
    $chartItems = [];
    foreach ($anni as $a) {
        $chartItems[] = ['label'=>$a . ' budget','value'=>(float)$dati[$a]['importo'],'color'=>'#2563eb'];
        $chartItems[] = ['label'=>$a . ' speso impegnato','value'=>(float)$dati[$a]['impegnato'],'color'=>'#e30613'];
        $chartItems[] = ['label'=>$a . ' residuo','value'=>(float)$dati[$a]['residuo'],'color'=>(float)$dati[$a]['residuo'] < 0 ? '#991b1b' : '#15803d'];
    }
    // Percentuali sul massimo valore assoluto del triennio: scala comune e confrontabile.
    $scala = max(array_map(static fn($i) => abs((float)$i['value']), $chartItems));
    // Titolo + 9 barre: se non entrano nello spazio residuo, il blocco parte da pagina nuova.
    $spazioResiduo = $pdf->getPageHeight() - 15 - $pdf->GetY();
    if ($spazioResiduo < 78) { $pdf->AddPage(); $pdf->SetFont('helvetica', '', 8.5); }
    $html .= rend_pdf_hbars('Budget, speso impegnato e residuo per anno', $chartItems, 'Nessun budget o movimento approvato nel triennio.', $scala);
    $donItems = [];
    foreach ($anni as $a) {
        $b = Rendicontazione::donationBreakdown($pdo, $a);
        $donItems[] = ['label'=>$a . ' valore totale ricevute','value'=>(float)($b['totale_ricevute'] ?? $b['ricevute_valore']),'color'=>'#991b1b'];
        $donItems[] = ['label'=>$a . ' denaro ricevuto','value'=>(float)$b['denaro_ricevuto'],'color'=>'#15803d'];
        $donItems[] = ['label'=>$a . ' beni/servizi ricevuti','value'=>(float)$b['beni_servizi_ricevuti'],'color'=>'#2563eb'];
        $donItems[] = ['label'=>$a . ' valore totale promesse','value'=>(float)($b['totale_promesse'] ?? $b['promesse_valore']),'color'=>'#64748b'];
    }
    $donScala = max(array_map(static fn($i) => abs((float)$i['value']), $donItems));
    $html .= rend_pdf_hbars('Donazioni per anno', $donItems, 'Nessuna donazione ricevuta o promessa nel triennio.', $donScala);
    $pdf->writeHTML($html, true, false, true, false, '');
    return $pdf->Output('rendicontazione_triennale.pdf', 'S');
}
function rend_select_options(array $options, $current, string $emptyLabel = ''): string {
    $current = trim((string)($current ?? ''));
    $html = '';
    if ($emptyLabel !== '') $html .= '<option value=""' . ($current === '' ? ' selected' : '') . '>' . rend_h($emptyLabel) . '</option>';
    if ($current !== '' && !in_array($current, $options, true)) $html .= '<option value="' . rend_h($current) . '" selected>' . rend_h($current) . ' (valore esistente)</option>';
    foreach ($options as $option) $html .= '<option value="' . rend_h($option) . '"' . ($current === $option ? ' selected' : '') . '>' . rend_h($option) . '</option>';
    return $html;
}
function rend_safe_name(string $name, string $fallback): string {
    $name = preg_replace('/[^A-Za-z0-9._-]+/', '_', basename($name));
    $name = trim((string)$name, '._-');
    return $name !== '' ? mb_substr($name, 0, 120) : $fallback;
}

function rend_get_movement(PDO $pdo, int $id): ?array {
    $tenantId = Rendicontazione::requireTenantId();
    $st = $pdo->prepare('SELECT m.*, e.nome AS evento_nome FROM rendicontazione_movimenti m LEFT JOIN events e ON e.id=m.event_id AND e.comitato_id=m.comitato_id WHERE m.id=? AND m.comitato_id=?');
    $st->execute([$id, $tenantId]); $row = $st->fetch(PDO::FETCH_ASSOC); return $row ?: null;
}

function rend_get_donation(PDO $pdo, int $id): ?array {
    $tenantId = Rendicontazione::requireTenantId();
    $st=$pdo->prepare('SELECT d.*, e.nome AS evento_nome, COALESCE(d.valore_documentato,d.valore_stimato,0) AS valore_usato FROM rendicontazione_donazioni d LEFT JOIN events e ON e.id=d.event_id AND e.comitato_id=d.comitato_id WHERE d.id=? AND d.comitato_id=?');
    $st->execute([$id, $tenantId]); $row=$st->fetch(PDO::FETCH_ASSOC); return $row ?: null;
}

function rend_changed_fields(array $existing, array $new, array $fields): array {
    $changed=[];
    foreach ($fields as $field) {
        $old=$existing[$field] ?? null;
        $value=$new[$field] ?? null;
        $oldNorm=($old===null || $old==='') ? null : (is_string($old) ? trim($old) : $old);
        $newNorm=($value===null || $value==='') ? null : (is_string($value) ? trim($value) : $value);
        if (is_numeric($oldNorm) && is_numeric($newNorm)) {
            if (number_format((float)$oldNorm,3,'.','') !== number_format((float)$newNorm,3,'.','')) $changed[]=$field;
        } elseif ((string)($oldNorm ?? '') !== (string)($newNorm ?? '')) {
            $changed[]=$field;
        }
    }
    return $changed;
}

function rend_correction_reason(string $key, bool $required): string {
    $reason=mb_substr(trim((string)($_POST[$key] ?? '')),0,180);
    if ($required && $reason==='') throw new RuntimeException('Inserisci il motivo della correzione: è obbligatorio per questo stato.');
    return $reason;
}

function rend_correction_audit_detail(array $changed, string $reason): string {
    $detail='Campi modificati: '.($changed ? implode(', ',$changed) : 'nessuno');
    if ($reason!=='') $detail.=' | Motivo correzione: '.$reason;
    return mb_substr($detail,0,500);
}

$openModal = '';
$modalError = '';
$submittedMovementForm = null;
$submittedDonationForm = null;
$movementCorrectionRequired = false;
$donationCorrectionRequired = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($overviewOnly) { http_response_code(403); exit('Accesso in sola lettura: overview aggregata, nessuna modifica consentita.'); }
    $action = (string)($_POST['action'] ?? '');
    try {
        if ($action === 'budget') {
            if (!$manager) throw new RuntimeException('Budget modificabile solo da Disaster Manager o Amministratore.');
            $annoBudget = (int)($_POST['anno_budget'] ?? 0);
            $rawBudget = str_replace([' ', "\u{00A0}"], '', trim((string)($_POST['importo_budget'] ?? '')));
            if (strpos($rawBudget, ',') !== false) $rawBudget = str_replace('.', '', $rawBudget);
            $rawBudget = str_replace(',', '.', $rawBudget);
            if ($annoBudget < 2000 || $annoBudget > 2100 || !is_numeric($rawBudget) || (float)$rawBudget < 0) throw new RuntimeException('Anno o importo budget non valido.');
            $noteBudget = mb_substr(trim((string)($_POST['note_budget'] ?? '')), 0, 500) ?: null;
            $pdo->prepare('INSERT INTO rendicontazione_budget (comitato_id,anno,importo,note,updated_by) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE importo=VALUES(importo),note=VALUES(note),updated_by=VALUES(updated_by)')
                ->execute([$tenantId, $annoBudget, number_format((float)$rawBudget,2,'.',''), $noteBudget, $userId]);
            User::audit('rendicontazione_budget_aggiornato', 'rendicontazione_budget', $annoBudget, 'Budget annuale Area aggiornato');
            $message = 'Budget ' . $annoBudget . ' aggiornato.';
        } elseif ($action === 'salva') {
            $submittedMovementForm = ['id'=>(string)($_POST['id'] ?? ''),'ambito'=>(string)($_POST['ambito'] ?? 'ordinario'),'event_id'=>(string)($_POST['event_id'] ?? ''),'tipo'=>(string)($_POST['tipo'] ?? 'uscita'),'data_movimento'=>(string)($_POST['data_movimento'] ?? date('Y-m-d')),'categoria'=>(string)($_POST['categoria'] ?? 'Altro'),'descrizione'=>(string)($_POST['descrizione'] ?? ''),'importo'=>(string)($_POST['importo'] ?? ''),'fornitore_beneficiario'=>(string)($_POST['fornitore_beneficiario'] ?? ''),'volontario_anticipante_id'=>(string)($_POST['volontario_anticipante_id'] ?? ''),'volontario_anticipante_nome'=>(string)($_POST['volontario_anticipante_nome'] ?? ''),'metodo_pagamento'=>(string)($_POST['metodo_pagamento'] ?? ''),'tipo_documento'=>(string)($_POST['tipo_documento'] ?? 'Nessun documento'),'riferimento_documento'=>(string)($_POST['riferimento_documento'] ?? ''),'fonte_copertura'=>(string)($_POST['fonte_copertura'] ?? ''),'stato'=>(string)($_POST['stato'] ?? 'bozza'),'note'=>(string)($_POST['note'] ?? ''),'motivo_correzione'=>(string)($_POST['motivo_correzione'] ?? '')];
            $id = (int)($_POST['id'] ?? 0);
            $existing = $id ? rend_get_movement($pdo, $id) : null;
            if ($id && (!$existing || !Rendicontazione::canEdit($existing))) throw new RuntimeException('Registrazione non modificabile con il tuo profilo.');
            [$errors, $d] = Rendicontazione::validate($pdo, $_POST, !$existing, $existing);
            if ($errors) throw new RuntimeException(implode(' ', $errors));
            if ($existing) {
                $movementCorrectionRequired=in_array($existing['stato'],['approvata','pagata','rimborsata'],true);
                $submittedMovementForm['stato']=$existing['stato'];
                $reason=rend_correction_reason('motivo_correzione',$movementCorrectionRequired);
                $pdo->beginTransaction();
                try {
                    $lock=$pdo->prepare('SELECT * FROM rendicontazione_movimenti WHERE id=? AND comitato_id=? FOR UPDATE');
                    $lock->execute([$id, $tenantId]); $locked=$lock->fetch(PDO::FETCH_ASSOC);
                    if (!$locked || !Rendicontazione::canEdit($locked)) throw new RuntimeException('Registrazione non modificabile con il tuo profilo.');
                    $movementCorrectionRequired=in_array($locked['stato'],['approvata','pagata','rimborsata'],true);
                    if ($movementCorrectionRequired && $reason==='') throw new RuntimeException('Inserisci il motivo della correzione: è obbligatorio per questo stato.');
                    // Lo stato cambia solo con le azioni dedicate.
                    $d['stato'] = $locked['stato'];
                    $submittedMovementForm['stato']=$locked['stato'];
                    $changed=rend_changed_fields($locked,$d,['ambito','event_id','tipo','data_movimento','categoria','descrizione','importo','fornitore_beneficiario','volontario_anticipante_id','volontario_anticipante_nome','metodo_pagamento','tipo_documento','riferimento_documento','fonte_copertura','note']);
                    $sql = 'UPDATE rendicontazione_movimenti SET ambito=?,event_id=?,tipo=?,data_movimento=?,categoria=?,descrizione=?,importo=?,fornitore_beneficiario=?,volontario_anticipante_id=?,volontario_anticipante_nome=?,metodo_pagamento=?,tipo_documento=?,riferimento_documento=?,fonte_copertura=?,note=?,updated_by=? WHERE id=? AND comitato_id=?';
                    $pdo->prepare($sql)->execute([$d['ambito'],$d['event_id'],$d['tipo'],$d['data_movimento'],$d['categoria'],$d['descrizione'],$d['importo'],$d['fornitore_beneficiario'],$d['volontario_anticipante_id'],$d['volontario_anticipante_nome'],$d['metodo_pagamento'],$d['tipo_documento'],$d['riferimento_documento'],$d['fonte_copertura'],$d['note'],$userId,$id,$tenantId]);
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                User::audit('rendicontazione_modificata', 'rendicontazione_movimenti', $id, rend_correction_audit_detail($changed,$reason));
                $message = 'Registrazione aggiornata.';
            } else {
                $approvedBy = $manager && in_array($d['stato'], ['approvata','pagata','rimborsata'], true) ? $userId : null;
                $sql = 'INSERT INTO rendicontazione_movimenti (comitato_id,ambito,event_id,tipo,data_movimento,categoria,descrizione,importo,fornitore_beneficiario,volontario_anticipante_id,volontario_anticipante_nome,metodo_pagamento,tipo_documento,riferimento_documento,fonte_copertura,stato,note,created_by,updated_by,approved_by,approved_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,IF(? IS NULL,NULL,NOW()))';
                $pdo->prepare($sql)->execute([$tenantId,$d['ambito'],$d['event_id'],$d['tipo'],$d['data_movimento'],$d['categoria'],$d['descrizione'],$d['importo'],$d['fornitore_beneficiario'],$d['volontario_anticipante_id'],$d['volontario_anticipante_nome'],$d['metodo_pagamento'],$d['tipo_documento'],$d['riferimento_documento'],$d['fonte_copertura'],$d['stato'],$d['note'],$userId,$userId,$approvedBy,$approvedBy]);
                $id = (int)$pdo->lastInsertId();
                User::audit('rendicontazione_creata', 'rendicontazione_movimenti', $id, 'Ambito: ' . $d['ambito'] . ' | Stato: ' . $d['stato']);
                $message = 'Registrazione creata.';
            }
            $submittedMovementForm['id'] = (string)$id;
            if (!empty($_FILES['allegato']) && ($_FILES['allegato']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                Rendicontazione::storeAttachment($pdo, $id, $_FILES['allegato']);
                $message .= ' Allegato caricato.';
            }
        } elseif ($action === 'stato') {
            $id = (int)($_POST['id'] ?? 0); $newState = (string)($_POST['nuovo_stato'] ?? '');
            $m = rend_get_movement($pdo, $id);
            if (!$m || !isset(Rendicontazione::transitions($m)[$newState])) throw new RuntimeException('Transizione di stato non consentita.');
            $approvedBy = in_array($newState, ['approvata','pagata','rimborsata'], true) ? $userId : ($newState === 'respinta' || $newState === 'da_approvare' || $newState === 'bozza' ? null : $m['approved_by']);
            $pdo->prepare('UPDATE rendicontazione_movimenti SET stato=?,updated_by=?,approved_by=?,approved_at=IF(? IS NULL,NULL,COALESCE(approved_at,NOW())) WHERE id=? AND comitato_id=?')
                ->execute([$newState,$userId,$approvedBy,$approvedBy,$id,$tenantId]);
            User::audit('rendicontazione_stato', 'rendicontazione_movimenti', $id, $m['stato'] . ' -> ' . $newState);
            $message = 'Stato aggiornato: ' . Rendicontazione::STATI[$newState] . '.';
        } elseif ($action === 'archivia') {
            $id = (int)($_POST['id'] ?? 0); $reason = mb_substr(trim((string)($_POST['archive_reason'] ?? '')), 0, 255);
            $m = rend_get_movement($pdo, $id);
            if (!$m || !Rendicontazione::canArchive($m)) throw new RuntimeException('Archiviazione non consentita.');
            $pdo->prepare('UPDATE rendicontazione_movimenti SET archived_at=NOW(),archived_by=?,archive_reason=?,updated_by=? WHERE id=? AND comitato_id=? AND archived_at IS NULL')
                ->execute([$userId,$reason ?: null,$userId,$id,$tenantId]);
            User::audit('rendicontazione_archiviata', 'rendicontazione_movimenti', $id, 'Stato: ' . $m['stato']);
            $message = 'Registrazione archiviata. Nessun dato è stato cancellato.';
        } elseif ($action === 'ripristina') {
            if (!$manager) throw new RuntimeException('Ripristino riservato a Disaster Manager o Amministratore.');
            $id = (int)($_POST['id'] ?? 0); $m = rend_get_movement($pdo, $id);
            if (!$m || empty($m['archived_at'])) throw new RuntimeException('Registrazione archiviata non trovata.');
            $upd=$pdo->prepare('UPDATE rendicontazione_movimenti SET archived_at=NULL,archived_by=NULL,archive_reason=NULL,updated_by=? WHERE id=? AND comitato_id=? AND archived_at IS NOT NULL');
            $upd->execute([$userId,$id,$tenantId]);
            if ($upd->rowCount()!==1) throw new RuntimeException('Registrazione già ripristinata.');
            User::audit('rendicontazione_ripristinata', 'rendicontazione_movimenti', $id, 'Stato: ' . $m['stato']);
            $message = 'Registrazione ripristinata.';
        } elseif ($action === 'allegato_archivia') {
            $attachmentId=(int)($_POST['allegato_id'] ?? 0);
            $st=$pdo->prepare('SELECT a.id AS allegato_id,a.movimento_id,m.* FROM rendicontazione_allegati a JOIN rendicontazione_movimenti m ON m.id=a.movimento_id AND m.comitato_id=a.comitato_id WHERE a.id=? AND a.comitato_id=? AND a.archived_at IS NULL');
            $st->execute([$attachmentId,$tenantId]); $row=$st->fetch(PDO::FETCH_ASSOC);
            if (!$row || !Rendicontazione::canEdit($row)) throw new RuntimeException('Archiviazione allegato non consentita.');
            $reason=mb_substr(trim((string)($_POST['archive_reason'] ?? '')),0,255);
            $upd=$pdo->prepare('UPDATE rendicontazione_allegati SET archived_at=NOW(),archived_by=?,archive_reason=? WHERE id=? AND comitato_id=? AND archived_at IS NULL');
            $upd->execute([$userId,$reason?:null,$attachmentId,$tenantId]);
            if ($upd->rowCount()!==1) throw new RuntimeException('Allegato già archiviato.');
            User::audit('rendicontazione_allegato_archiviato','rendicontazione_movimenti',(int)$row['movimento_id'],'Allegato #'.$attachmentId.' archiviato; file conservato in area privata');
            $message='Allegato archiviato. Il file resta conservato in area privata ma non è più scaricabile né incluso negli export.';
        } elseif ($action === 'allegato') {
            $id = (int)($_POST['id'] ?? 0); $m = rend_get_movement($pdo, $id);
            if (!$m || !Rendicontazione::canEdit($m)) throw new RuntimeException('Non puoi aggiungere allegati a questa registrazione.');
            Rendicontazione::storeAttachment($pdo, $id, $_FILES['allegato'] ?? []);
            $message = 'Allegato caricato.';
        } elseif ($action === 'donazione_salva') {
            $submittedDonationForm = ['id'=>(string)($_POST['don_id'] ?? ''),'ambito'=>(string)($_POST['don_ambito'] ?? 'ordinario'),'event_id'=>(string)($_POST['don_event_id'] ?? ''),'tipo'=>(string)($_POST['don_tipo'] ?? 'beni'),'stato'=>(string)($_POST['don_stato'] ?? 'promessa'),'data_promessa'=>(string)($_POST['don_data_promessa'] ?? ''),'data_ricezione'=>(string)($_POST['don_data_ricezione'] ?? ''),'donatore_nome'=>(string)($_POST['don_donatore_nome'] ?? ''),'donatore_tipo'=>(string)($_POST['don_donatore_tipo'] ?? 'azienda'),'referente'=>(string)($_POST['don_referente'] ?? ''),'email'=>(string)($_POST['don_email'] ?? ''),'telefono'=>(string)($_POST['don_telefono'] ?? ''),'descrizione'=>(string)($_POST['don_descrizione'] ?? ''),'quantita'=>(string)($_POST['don_quantita'] ?? ''),'unita'=>(string)($_POST['don_unita'] ?? ''),'valore_documentato'=>(string)($_POST['don_valore_documentato'] ?? ''),'valore_stimato'=>(string)($_POST['don_valore_stimato'] ?? ''),'metodo_pagamento'=>(string)($_POST['don_metodo_pagamento'] ?? ''),'tipo_documento'=>(string)($_POST['don_tipo_documento'] ?? 'Nessun documento'),'riferimento_documento'=>(string)($_POST['don_riferimento_documento'] ?? ''),'destinazione_uso'=>(string)($_POST['don_destinazione_uso'] ?? ''),'ringraziamento_inviato'=>!empty($_POST['don_ringraziamento_inviato']) ? 1 : 0,'ringraziamento_data'=>(string)($_POST['don_ringraziamento_data'] ?? ''),'autorizzazione_pubblicita'=>(string)($_POST['don_autorizzazione_pubblicita'] ?? 'non_richiesta'),'note'=>(string)($_POST['don_note'] ?? ''),'movimento_id'=>'','motivo_correzione'=>(string)($_POST['don_motivo_correzione'] ?? '')];
            $id=(int)($_POST['don_id'] ?? 0);
            $existing=$id ? rend_get_donation($pdo,$id) : null;
            if ($id && (!$existing || !Rendicontazione::canEditDonation($existing))) throw new RuntimeException('Donazione non modificabile con il tuo profilo.');
            [$errors,$d]=Rendicontazione::validateDonation($pdo,$_POST,!$existing,$existing);
            if ($errors) throw new RuntimeException(implode(' ',$errors));
            $fields=['ambito','event_id','macroarea','tipo','stato','data_promessa','data_ricezione','donatore_nome','donatore_tipo','referente','email','telefono','descrizione','quantita','unita','valore_documentato','valore_stimato','metodo_pagamento','tipo_documento','riferimento_documento','destinazione_uso','ringraziamento_inviato','ringraziamento_data','autorizzazione_pubblicita','note'];
            if ($existing) {
                $donationCorrectionRequired=in_array($existing['stato'],['consegnata','ricevuta'],true);
                $submittedDonationForm['movimento_id']=(string)($existing['movimento_id'] ?? '');
                $reason=rend_correction_reason('don_motivo_correzione',$donationCorrectionRequired);
                $linkedMovementId=0; $linkedChanged=[];
                $pdo->beginTransaction();
                try {
                    $lock=$pdo->prepare('SELECT * FROM rendicontazione_donazioni WHERE id=? AND comitato_id=? FOR UPDATE');
                    $lock->execute([$id,$tenantId]); $locked=$lock->fetch(PDO::FETCH_ASSOC);
                    if (!$locked || !Rendicontazione::canEditDonation($locked)) throw new RuntimeException('Donazione non modificabile con il tuo profilo.');
                    $donationCorrectionRequired=in_array($locked['stato'],['consegnata','ricevuta'],true);
                    if ($donationCorrectionRequired && $reason==='') throw new RuntimeException('Inserisci il motivo della correzione: è obbligatorio per questo stato.');
                    if (!empty($locked['movimento_id']) && ($d['tipo']!=='denaro' || $d['stato']!=='ricevuta')) throw new RuntimeException('Donazione già collegata a un movimento: non puoi cambiare tipo o stato fuori da denaro/ricevuta.');
                    $changed=rend_changed_fields($locked,$d,$fields);
                    $sets=implode(',',array_map(static fn($f)=>"$f=?",$fields));
                    $vals=array_map(static fn($f)=>$d[$f],$fields); $vals[]=$userId; $vals[]=$id; $vals[]=$tenantId;
                    $pdo->prepare("UPDATE rendicontazione_donazioni SET $sets,updated_by=? WHERE id=? AND comitato_id=?")->execute($vals);
                    if (!empty($locked['movimento_id'])) {
                        $oldValue=Rendicontazione::donationValue($locked);
                        $newValue=Rendicontazione::donationValue($d);
                        $coreChanged=number_format($oldValue,2,'.','')!==number_format($newValue,2,'.','')
                            || (string)($locked['data_ricezione'] ?? '')!==(string)($d['data_ricezione'] ?? '')
                            || trim((string)$locked['donatore_nome'])!==trim((string)$d['donatore_nome']);
                        if ($coreChanged) {
                            $linkedMovementId=(int)$locked['movimento_id'];
                            $mLock=$pdo->prepare('SELECT * FROM rendicontazione_movimenti WHERE id=? AND comitato_id=? FOR UPDATE');
                            $mLock->execute([$linkedMovementId,$tenantId]); $linked=$mLock->fetch(PDO::FETCH_ASSOC);
                            if (!$linked) throw new RuntimeException('Movimento collegato alla donazione non trovato: correzione annullata.');
                            $linkedData=[
                                'ambito'=>$d['ambito'],'event_id'=>$d['event_id'],
                                'data_movimento'=>$d['data_ricezione'] ?: date('Y-m-d'),
                                'descrizione'=>'Donazione ricevuta: '.mb_substr((string)$d['descrizione'],0,420),
                                'importo'=>number_format($newValue,2,'.',''),
                                'fornitore_beneficiario'=>$d['donatore_nome'],
                                'metodo_pagamento'=>$d['metodo_pagamento'],
                                'tipo_documento'=>$d['tipo_documento'],
                                'riferimento_documento'=>$d['riferimento_documento'],
                            ];
                            $linkedChanged=rend_changed_fields($linked,$linkedData,array_keys($linkedData));
                            $pdo->prepare('UPDATE rendicontazione_movimenti SET ambito=?,event_id=?,data_movimento=?,descrizione=?,importo=?,fornitore_beneficiario=?,metodo_pagamento=?,tipo_documento=?,riferimento_documento=?,updated_by=? WHERE id=? AND comitato_id=?')
                                ->execute([$linkedData['ambito'],$linkedData['event_id'],$linkedData['data_movimento'],$linkedData['descrizione'],$linkedData['importo'],$linkedData['fornitore_beneficiario'],$linkedData['metodo_pagamento'],$linkedData['tipo_documento'],$linkedData['riferimento_documento'],$userId,$linkedMovementId,$tenantId]);
                        }
                    }
                    $pdo->commit();
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $e;
                }
                User::audit('rendicontazione_donazione_modificata','rendicontazione_donazioni',$id,rend_correction_audit_detail($changed,$reason));
                if ($linkedMovementId) User::audit('rendicontazione_donazione_movimento_sincronizzato','rendicontazione_movimenti',$linkedMovementId,'Donazione #'.$id.' | '.rend_correction_audit_detail($linkedChanged,$reason));
                $message='Donazione aggiornata.'.($linkedMovementId?' Movimento di entrata collegato aggiornato.':'');
            } else {
                $cols=implode(',',$fields); $marks=implode(',',array_fill(0,count($fields),'?'));
                $vals=array_merge([$tenantId],array_map(static fn($f)=>$d[$f],$fields)); $vals[]=$userId; $vals[]=$userId;
                $pdo->prepare("INSERT INTO rendicontazione_donazioni (comitato_id,$cols,created_by,updated_by) VALUES (?,$marks,?,?)")->execute($vals);
                $id=(int)$pdo->lastInsertId();
                User::audit('rendicontazione_donazione_creata','rendicontazione_donazioni',$id,'Stato: '.$d['stato'].' | Tipo: '.$d['tipo'].' | Area Emergenza e Soccorsi');
                $message='Donazione registrata.';
            }
            $submittedDonationForm['id']=(string)$id;
            if (!empty($_FILES['don_allegato']) && ($_FILES['don_allegato']['error'] ?? UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE) {
                Rendicontazione::storeDonationAttachment($pdo,$id,$_FILES['don_allegato']);
                $message.=' Allegato caricato.';
            }
        } elseif ($action === 'donazione_allegato') {
            $id=(int)($_POST['don_id'] ?? 0); $d=rend_get_donation($pdo,$id);
            if (!$d || !Rendicontazione::canEditDonation($d)) throw new RuntimeException('Non puoi aggiungere allegati a questa donazione.');
            Rendicontazione::storeDonationAttachment($pdo,$id,$_FILES['don_allegato'] ?? []);
            $message='Allegato donazione caricato.';
        } elseif ($action === 'donazione_archivia') {
            $id=(int)($_POST['don_id'] ?? 0); $reason=mb_substr(trim((string)($_POST['archive_reason'] ?? '')),0,255);
            $d=rend_get_donation($pdo,$id);
            if (!$d || !Rendicontazione::canArchiveDonation($d)) throw new RuntimeException('Archiviazione donazione non consentita.');
            $pdo->prepare('UPDATE rendicontazione_donazioni SET archived_at=NOW(),archived_by=?,archive_reason=?,updated_by=? WHERE id=? AND comitato_id=? AND archived_at IS NULL')->execute([$userId,$reason?:null,$userId,$id,$tenantId]);
            User::audit('rendicontazione_donazione_archiviata','rendicontazione_donazioni',$id,'Stato: '.$d['stato']);
            $message='Donazione archiviata. Nessun dato è stato cancellato.';
        } elseif ($action === 'donazione_ripristina') {
            if (!$manager) throw new RuntimeException('Ripristino riservato a Disaster Manager o Amministratore.');
            $id=(int)($_POST['don_id'] ?? 0); $d=rend_get_donation($pdo,$id);
            if (!$d || empty($d['archived_at'])) throw new RuntimeException('Donazione archiviata non trovata.');
            $upd=$pdo->prepare('UPDATE rendicontazione_donazioni SET archived_at=NULL,archived_by=NULL,archive_reason=NULL,updated_by=? WHERE id=? AND comitato_id=? AND archived_at IS NOT NULL');
            $upd->execute([$userId,$id,$tenantId]);
            if ($upd->rowCount()!==1) throw new RuntimeException('Donazione già ripristinata.');
            User::audit('rendicontazione_donazione_ripristinata','rendicontazione_donazioni',$id,'Stato: '.$d['stato']);
            $message='Donazione ripristinata.';
        } elseif ($action === 'donazione_allegato_archivia') {
            $attachmentId=(int)($_POST['allegato_id'] ?? 0);
            $st=$pdo->prepare('SELECT a.id AS allegato_id,a.donazione_id,d.* FROM rendicontazione_donazioni_allegati a JOIN rendicontazione_donazioni d ON d.id=a.donazione_id AND d.comitato_id=a.comitato_id WHERE a.id=? AND a.comitato_id=? AND a.archived_at IS NULL');
            $st->execute([$attachmentId,$tenantId]); $row=$st->fetch(PDO::FETCH_ASSOC);
            if (!$row || !Rendicontazione::canEditDonation($row)) throw new RuntimeException('Archiviazione allegato donazione non consentita.');
            $reason=mb_substr(trim((string)($_POST['archive_reason'] ?? '')),0,255);
            $upd=$pdo->prepare('UPDATE rendicontazione_donazioni_allegati SET archived_at=NOW(),archived_by=?,archive_reason=? WHERE id=? AND comitato_id=? AND archived_at IS NULL');
            $upd->execute([$userId,$reason?:null,$attachmentId,$tenantId]);
            if ($upd->rowCount()!==1) throw new RuntimeException('Allegato donazione già archiviato.');
            User::audit('rendicontazione_donazione_allegato_archiviato','rendicontazione_donazioni',(int)$row['donazione_id'],'Allegato #'.$attachmentId.' archiviato; file conservato in area privata');
            $message='Allegato donazione archiviato. Il file resta conservato in area privata ma non è più scaricabile né incluso negli export.';
        } elseif ($action === 'donazione_registra_entrata') {
            if (!$manager) throw new RuntimeException('Solo Disaster Manager o Amministratore può registrare l’entrata collegata.');
            $id=(int)($_POST['don_id'] ?? 0);
            $pdo->beginTransaction();
            try {
                $st=$pdo->prepare('SELECT * FROM rendicontazione_donazioni WHERE id=? AND comitato_id=? FOR UPDATE'); $st->execute([$id,$tenantId]); $d=$st->fetch(PDO::FETCH_ASSOC);
                if (!$d || !empty($d['archived_at'])) throw new RuntimeException('Donazione non trovata o archiviata.');
                if ($d['tipo']!=='denaro' || $d['stato']!=='ricevuta') throw new RuntimeException('Solo una donazione in denaro ricevuta può generare un’entrata contante.');
                if (!empty($d['movimento_id'])) throw new RuntimeException('Entrata già registrata: doppio conteggio evitato.');
                $valore=Rendicontazione::donationValue($d);
                if ($valore<=0) throw new RuntimeException('Inserisci un valore documentato o stimato maggiore di zero.');
                $data=$d['data_ricezione'] ?: date('Y-m-d');
                $descrizione='Donazione ricevuta: '.mb_substr((string)$d['descrizione'],0,420);
                $pdo->prepare('INSERT INTO rendicontazione_movimenti (comitato_id,ambito,event_id,tipo,data_movimento,categoria,descrizione,importo,fornitore_beneficiario,metodo_pagamento,tipo_documento,riferimento_documento,fonte_copertura,stato,note,created_by,updated_by,approved_by,approved_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW())')
                    ->execute([$tenantId,$d['ambito'],$d['event_id'],'entrata',$data,'Donazioni',$descrizione,number_format($valore,2,'.',''),$d['donatore_nome'],$d['metodo_pagamento'],$d['tipo_documento'],$d['riferimento_documento'],'Donazione','approvata','Movimento generato esplicitamente da donazione #'.$id,$userId,$userId,$userId]);
                $movimentoId=(int)$pdo->lastInsertId();
                $upd=$pdo->prepare('UPDATE rendicontazione_donazioni SET movimento_id=?,updated_by=? WHERE id=? AND comitato_id=? AND movimento_id IS NULL');
                $upd->execute([$movimentoId,$userId,$id,$tenantId]);
                if ($upd->rowCount()!==1) throw new RuntimeException('Collegamento già presente: doppio conteggio evitato.');
                $pdo->commit();
                User::audit('rendicontazione_donazione_entrata_registrata','rendicontazione_donazioni',$id,'Movimento collegato #'.$movimentoId);
                $message='Entrata registrata in rendicontazione e collegata alla donazione.';
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        } else throw new RuntimeException('Azione non riconosciuta.');
    } catch (Throwable $e) {
        if ($e instanceof RuntimeException) {
            $error = $e->getMessage();
        } else {
            error_log('GEEM Hub rendicontazione errore tecnico action=' . $action . ' ' . get_class($e) . ': ' . $e->getMessage());
            $error = 'Si è verificato un errore tecnico. Riprova; se il problema continua, segnalalo all’amministratore.';
        }
        if ($action === 'salva') { $openModal = 'movimento'; $modalError = $error; }
        if ($action === 'donazione_salva') { $openModal = 'donazione'; $modalError = $error; }
    }
}

// Filtri
$filters = [
    'ambito' => in_array($_GET['ambito'] ?? '', ['ordinario','evento'], true) ? $_GET['ambito'] : '',
    'event_id' => (int)($_GET['event_id'] ?? 0),
    'tipo' => in_array($_GET['tipo'] ?? '', ['entrata','uscita'], true) ? $_GET['tipo'] : '',
    'categoria' => in_array($_GET['categoria'] ?? '', Rendicontazione::CATEGORIE, true) ? $_GET['categoria'] : '',
    'stato' => isset(Rendicontazione::STATI[$_GET['stato'] ?? '']) ? $_GET['stato'] : '',
    'da' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['da'] ?? '') ? $_GET['da'] : '',
    'a' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['a'] ?? '') ? $_GET['a'] : '',
    'cerca' => mb_substr(trim((string)($_GET['cerca'] ?? '')), 0, 120),
    'archiviati' => !empty($_GET['archiviati']) ? 1 : 0,
];
$where = ['m.comitato_id=?', $filters['archiviati'] ? 'm.archived_at IS NOT NULL' : 'm.archived_at IS NULL']; $params = [$tenantId];
if (!$manager) { $where[] = 'm.created_by=?'; $params[] = $userId; }
foreach (['ambito','tipo','categoria','stato'] as $k) if ($filters[$k] !== '') { $where[] = "m.$k=?"; $params[] = $filters[$k]; }
if ($filters['event_id'] > 0) { $where[] = 'm.event_id=?'; $params[] = $filters['event_id']; }
if ($filters['da']) { $where[] = 'm.data_movimento>=?'; $params[] = $filters['da']; }
if ($filters['a']) { $where[] = 'm.data_movimento<=?'; $params[] = $filters['a']; }
if ($filters['cerca'] !== '') {
    $where[] = '(m.descrizione LIKE ? OR m.fornitore_beneficiario LIKE ? OR m.tipo_documento LIKE ? OR m.riferimento_documento LIKE ? OR m.volontario_anticipante_nome LIKE ? OR e.nome LIKE ?)';
    $like = '%' . str_replace(['\\','%','_'], ['\\\\','\\%','\\_'], $filters['cerca']) . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
$whereSql = implode(' AND ', $where);
$baseSql = "FROM rendicontazione_movimenti m LEFT JOIN events e ON e.id=m.event_id AND e.comitato_id=m.comitato_id WHERE $whereSql";

$kpiSt = $pdo->prepare("SELECT
    COALESCE(SUM(CASE WHEN m.tipo='entrata' THEN m.importo ELSE 0 END),0) entrate,
    COALESCE(SUM(CASE WHEN m.tipo='uscita' THEN m.importo ELSE 0 END),0) uscite,
    COALESCE(SUM(CASE WHEN m.tipo='uscita' AND m.stato='approvata' AND (m.volontario_anticipante_id IS NOT NULL OR NULLIF(TRIM(m.volontario_anticipante_nome),'') IS NOT NULL) THEN m.importo ELSE 0 END),0) da_rimborsare,
    SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM rendicontazione_allegati a WHERE a.comitato_id=m.comitato_id AND a.movimento_id=m.id AND a.archived_at IS NULL) THEN 1 ELSE 0 END) senza_giustificativo,
    COUNT(*) totale $baseSql");
$kpiSt->execute($params); $kpi = $kpiSt->fetch(PDO::FETCH_ASSOC);
$saldo = (float)$kpi['entrate'] - (float)$kpi['uscite'];
$annoSelezionato = (int)($_GET['anno'] ?? date('Y'));
if ($annoSelezionato < 2000 || $annoSelezionato > 2100) $annoSelezionato = (int)date('Y');
$budget = Rendicontazione::budgetSummary($pdo, $annoSelezionato);
$anniDisponibili = Rendicontazione::availableYears($pdo);
$annoCorrente = (int)date('Y');
$anniSelect = array_values(array_unique(array_merge($anniDisponibili, range($annoCorrente - 5, $annoCorrente + 1), [$annoSelezionato - 2, $annoSelezionato - 1, $annoSelezionato, $annoSelezionato + 1])));
$anniSelect = array_filter($anniSelect, static fn($y) => $y >= 2000 && $y <= 2100); sort($anniSelect);
$anniChip = array_values(array_unique([$annoSelezionato - 2, $annoSelezionato - 1, $annoSelezionato, $annoSelezionato + 1]));
$yearParams = $overviewOnly ? [] : array_filter($filters, static fn($v) => $v !== '' && $v !== 0);
$rendYearUrl = static function (int $anno) use ($yearParams): string {
    return 'rendicontazione.php?' . http_build_query($yearParams + ['anno' => $anno]);
};

// Donazioni: solo Area Emergenza e Soccorsi, macroarea interna fissa Emergenze.
$donFilters=[
 'tipo'=>isset(Rendicontazione::DONAZIONE_TIPI[$_GET['don_tipo'] ?? ''])?$_GET['don_tipo']:'',
 'stato'=>isset(Rendicontazione::DONAZIONE_STATI[$_GET['don_stato'] ?? ''])?$_GET['don_stato']:'',
 'cerca'=>mb_substr(trim((string)($_GET['don_cerca'] ?? '')),0,120),
 'archiviati'=>!empty($_GET['don_archiviati'])?1:0,
];
$donWhere=['d.comitato_id=?',$donFilters['archiviati']?'d.archived_at IS NOT NULL':'d.archived_at IS NULL',"d.macroarea='Emergenze'",'YEAR(COALESCE(d.data_ricezione,d.data_promessa))=?'];
$donParams=[$tenantId,$annoSelezionato];
if(!$manager){$donWhere[]='d.created_by=?';$donParams[]=$userId;}
if($donFilters['tipo']!==''){$donWhere[]='d.tipo=?';$donParams[]=$donFilters['tipo'];}
if($donFilters['stato']!==''){$donWhere[]='d.stato=?';$donParams[]=$donFilters['stato'];}
if($donFilters['cerca']!==''){
 $donWhere[]='(d.donatore_nome LIKE ? OR d.descrizione LIKE ? OR d.referente LIKE ? OR d.email LIKE ? OR d.riferimento_documento LIKE ? OR e.nome LIKE ?)';
 $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$donFilters['cerca']).'%';
 array_push($donParams,$like,$like,$like,$like,$like,$like);
}
$donWhereSql=implode(' AND ',$donWhere);
$donBaseSql="FROM rendicontazione_donazioni d LEFT JOIN events e ON e.id=d.event_id AND e.comitato_id=d.comitato_id WHERE $donWhereSql";
$donCountSt=$pdo->prepare("SELECT COUNT(*) $donBaseSql"); $donCountSt->execute($donParams); $donTotal=(int)$donCountSt->fetchColumn();
$donSummary=Rendicontazione::donationSummary($pdo,$annoSelezionato);
$chartData=Rendicontazione::chartData($pdo,$annoSelezionato);
$donQuery=http_build_query(array_filter(['anno'=>$annoSelezionato,'don_tipo'=>$donFilters['tipo'],'don_stato'=>$donFilters['stato'],'don_cerca'=>$donFilters['cerca'],'don_archiviati'=>$donFilters['archiviati']],static fn($v)=>$v!==''&&$v!==0));

// Export: solo Disaster Manager / Amministratore, stessi filtri.
if (isset($_GET['export'])) {
    if (!$manager) { http_response_code(403); exit('Export riservato a Disaster Manager e Amministratore.'); }
    $export = in_array($_GET['export'], ['csv','pdf','zip','pdf_triennale','donazioni_csv','donazioni_pdf'], true) ? $_GET['export'] : 'csv';
    if ($export === 'pdf_triennale') {
        User::audit('rendicontazione_export_pdf_triennale', 'rendicontazione', null, 'Anni: ' . ($annoSelezionato - 2) . '-' . $annoSelezionato);
        $pdf = rend_triennial_pdf_string($pdo, $annoSelezionato);
        rend_private_download_headers();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: inline; filename="rendicontazione_triennale_' . ($annoSelezionato - 2) . '_' . $annoSelezionato . '.pdf"');
        echo $pdf; exit;
    }
    if ($export === 'donazioni_csv' || $export === 'donazioni_pdf') {
        $dst=$pdo->prepare("SELECT d.*, e.nome evento_nome, COALESCE(d.valore_documentato,d.valore_stimato,0) valore_usato $donBaseSql ORDER BY COALESCE(d.data_ricezione,d.data_promessa) DESC, d.id DESC LIMIT 5000");
        $dst->execute($donParams); $donRows=$dst->fetchAll(PDO::FETCH_ASSOC);
        $donWarning=rend_export_limit_warning('donazioni',$donTotal);
        if ($export === 'donazioni_csv') {
            User::audit('rendicontazione_donazioni_export_csv','rendicontazione_donazioni',null,'Anno: '.$annoSelezionato.' | Righe: '.count($donRows).' | Totale filtri: '.$donTotal);
            rend_private_download_headers();
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="donazioni_area_emergenza_soccorsi_'.$annoSelezionato.'_'.date('Ymd_His').'.csv"');
            echo rend_donations_csv_string($donRows,$donSummary,$annoSelezionato,$donWarning); exit;
        }
        User::audit('rendicontazione_donazioni_export_pdf','rendicontazione_donazioni',null,'Anno: '.$annoSelezionato.' | Righe: '.count($donRows).' | Totale filtri: '.$donTotal);
        $pdf=rend_donations_pdf_string($donRows,$donSummary,$annoSelezionato,$chartData['donazioni'],$donWarning);
        rend_private_download_headers();
        header('Content-Type: application/pdf'); header('Content-Length: '.strlen($pdf));
        header('Content-Disposition: inline; filename="donazioni_area_emergenza_soccorsi_'.$annoSelezionato.'.pdf"');
        echo $pdf; exit;
    }
    $st = $pdo->prepare("SELECT m.*, e.nome evento_nome $baseSql ORDER BY m.data_movimento DESC, m.id DESC LIMIT 5000");
    $st->execute($params); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $movementWarning=rend_export_limit_warning('registrazioni',(int)$kpi['totale']);
    if ($export === 'csv') {
        User::audit('rendicontazione_export_csv', 'rendicontazione', null, 'Righe: ' . count($rows) . ' | Totale filtri: ' . (int)$kpi['totale']);
        rend_private_download_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rendicontazione_' . date('Ymd_His') . '.csv"');
        echo rend_csv_string($rows, $budget, $annoSelezionato, $movementWarning); exit;
    }
    if ($export === 'pdf') {
        User::audit('rendicontazione_export_pdf', 'rendicontazione', null, 'Righe: ' . count($rows) . ' | Totale filtri: ' . (int)$kpi['totale']);
        $pdf = rend_pdf_string($rows, $kpi, $saldo, $chartData, $budget, $annoSelezionato, $movementWarning);
        rend_private_download_headers();
        header('Content-Type: application/pdf');
        header('Content-Length: ' . strlen($pdf));
        header('Content-Disposition: inline; filename="rendicontazione_' . date('Ymd_His') . '.pdf"');
        echo $pdf; exit;
    }
    // Pacchetto ZIP completo: PDF + CSV + indice + allegati originali.
    if (!class_exists('ZipArchive')) { error_log('GEEM rendicontazione: ZipArchive non disponibile.'); http_response_code(501); exit('Export ZIP temporaneamente non disponibile.'); }
    $attachmentsByMovement = [];
    if ($rows) {
        $ids = array_map(static fn($r) => (int)$r['id'], $rows);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $attSt = $pdo->prepare("SELECT * FROM rendicontazione_allegati WHERE comitato_id=? AND movimento_id IN ($marks) AND archived_at IS NULL ORDER BY movimento_id, id");
        $attSt->execute(array_merge([$tenantId], $ids));
        foreach ($attSt as $a) $attachmentsByMovement[(int)$a['movimento_id']][] = $a;
    }
    $tmpZip = tempnam(sys_get_temp_dir(), 'geem_rendicontazione_');
    if ($tmpZip === false) { error_log('GEEM rendicontazione: creazione ZIP temporaneo fallita.'); http_response_code(500); exit('Si è verificato un errore tecnico durante l’export ZIP.'); }
    $zip = new ZipArchive();
    if ($zip->open($tmpZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmpZip); error_log('GEEM rendicontazione: apertura ZIP temporaneo fallita.'); http_response_code(500); exit('Si è verificato un errore tecnico durante l’export ZIP.');
    }
    $errors = array_values(array_filter([$movementWarning]));
    $index = fopen('php://temp', 'r+'); fwrite($index, "\xEF\xBB\xBF");
    rend_fputcsv($index, ['Movimento ID','Data','Ambito','Evento','Descrizione','Tipo documento','Riferimento documento','Allegato ID','Nome originale','Percorso nello ZIP','MIME','Dimensione byte','SHA256','Esito']);
    $attachmentCount = 0; $includedCount = 0;
    foreach ($rows as $r) {
        $movementDir = 'allegati/movimento_' . (int)$r['id'] . '_' . rend_safe_name((string)$r['data_movimento'], 'data') . '_' . rend_safe_name((string)$r['descrizione'], 'movimento');
        $progressivo = 0;
        foreach ($attachmentsByMovement[(int)$r['id']] ?? [] as $a) {
            $attachmentCount++; $progressivo++;
            $ext = strtolower(pathinfo((string)$a['nome_archivio'], PATHINFO_EXTENSION));
            if (!in_array($ext, ['pdf','jpg','jpeg','png'], true)) $ext = 'bin';
            $base = pathinfo((string)$a['nome_originale'], PATHINFO_FILENAME);
            $zipPath = $movementDir . '/' . sprintf('%02d', $progressivo) . '_' . rend_safe_name($base, 'allegato_' . (int)$a['id']) . '.' . $ext;
            $diskPath = Rendicontazione::storageDir() . '/' . basename((string)$a['nome_archivio']);
            if (is_file($diskPath) && is_readable($diskPath) && $zip->addFile($diskPath, $zipPath)) {
                $esito = 'Incluso'; $includedCount++;
            } else {
                $esito = 'Mancante o non leggibile sul server';
                $errors[] = 'Movimento #' . (int)$r['id'] . ' - allegato #' . (int)$a['id'] . ' (' . (string)$a['nome_originale'] . '): file mancante o non leggibile sul server.';
                $zipPath = '';
            }
            rend_fputcsv($index, [$r['id'],$r['data_movimento'],$r['ambito'],$r['evento_nome'],$r['descrizione'],$r['tipo_documento'] ?? '',$r['riferimento_documento'],$a['id'],$a['nome_originale'],$zipPath,$a['mime_type'],$a['dimensione'],$a['sha256'],$esito]);
        }
    }
    rewind($index); $indexCsv = stream_get_contents($index); fclose($index);
    $dst=$pdo->prepare("SELECT d.*, e.nome evento_nome, COALESCE(d.valore_documentato,d.valore_stimato,0) valore_usato $donBaseSql ORDER BY COALESCE(d.data_ricezione,d.data_promessa) DESC, d.id DESC LIMIT 5000");
    $dst->execute($donParams); $donRows=$dst->fetchAll(PDO::FETCH_ASSOC);
    $donAttachments=[];
    if ($donRows) {
        $donIds=array_map(static fn($r)=>(int)$r['id'],$donRows);
        $marks=implode(',',array_fill(0,count($donIds),'?'));
        $attSt=$pdo->prepare("SELECT * FROM rendicontazione_donazioni_allegati WHERE comitato_id=? AND donazione_id IN ($marks) AND archived_at IS NULL ORDER BY donazione_id,id");
        $attSt->execute(array_merge([$tenantId],$donIds));
        foreach($attSt as $a) $donAttachments[(int)$a['donazione_id']][]=$a;
    }
    $donIndex=fopen('php://temp','r+'); fwrite($donIndex,"\xEF\xBB\xBF");
    rend_fputcsv($donIndex,['Donazione ID','Data','Ambito','Evento','Donatore','Descrizione','Tipo documento','Riferimento documento','Allegato ID','Nome originale','Percorso nello ZIP','MIME','Dimensione byte','SHA256','Esito']);
    foreach($donRows as $r){
        $dir='allegati_donazioni/donazione_'.(int)$r['id'].'_'.rend_safe_name((string)($r['data_ricezione']?:$r['data_promessa']),'data').'_'.rend_safe_name((string)$r['donatore_nome'],'donatore');
        $progressivo=0;
        foreach($donAttachments[(int)$r['id']] ?? [] as $a){
            $attachmentCount++; $progressivo++;
            $ext=strtolower(pathinfo((string)$a['nome_archivio'],PATHINFO_EXTENSION));
            if(!in_array($ext,['pdf','jpg','jpeg','png'],true))$ext='bin';
            $zipPath=$dir.'/'.sprintf('%02d',$progressivo).'_'.rend_safe_name(pathinfo((string)$a['nome_originale'],PATHINFO_FILENAME),'allegato_'.(int)$a['id']).'.'.$ext;
            $diskPath=Rendicontazione::storageDir().'/'.basename((string)$a['nome_archivio']);
            if(is_file($diskPath)&&is_readable($diskPath)&&$zip->addFile($diskPath,$zipPath)){$esito='Incluso';$includedCount++;}
            else{$esito='Mancante o non leggibile sul server';$errors[]='Donazione #'.(int)$r['id'].' - allegato #'.(int)$a['id'].' ('.(string)$a['nome_originale'].'): file mancante o non leggibile sul server.';$zipPath='';}
            rend_fputcsv($donIndex,[$r['id'],$r['data_ricezione']?:$r['data_promessa'],$r['ambito'],$r['evento_nome'],$r['donatore_nome'],$r['descrizione'],$r['tipo_documento'],$r['riferimento_documento'],$a['id'],$a['nome_originale'],$zipPath,$a['mime_type'],$a['dimensione'],$a['sha256'],$esito]);
        }
    }
    rewind($donIndex); $donIndexCsv=stream_get_contents($donIndex); fclose($donIndex);
    $donWarning=rend_export_limit_warning('donazioni',$donTotal);
    if ($donWarning !== '') $errors[]=$donWarning;
    $zip->addFromString('donazioni.pdf',rend_donations_pdf_string($donRows,$donSummary,$annoSelezionato,$chartData['donazioni'],$donWarning));
    $zip->addFromString('donazioni.csv',rend_donations_csv_string($donRows,$donSummary,$annoSelezionato,$donWarning));
    $zip->addFromString('indice_allegati_donazioni.csv',$donIndexCsv);
    $zip->addFromString('rendicontazione.pdf', rend_pdf_string($rows, $kpi, $saldo, $chartData, $budget, $annoSelezionato, $movementWarning));
    $zip->addFromString('rendicontazione.csv', rend_csv_string($rows, $budget, $annoSelezionato, $movementWarning));
    $exportWarnings=array_values(array_filter([$movementWarning,$donWarning]));
    if ($exportWarnings) $zip->addFromString('avviso_export.txt', implode("\r\n", $exportWarnings) . "\r\n");
    $zip->addFromString('indice_allegati.csv', $indexCsv);
    $zip->addFromString('errori.txt', $errors ? implode("\r\n", $errors) . "\r\n" : "Nessun errore: tutti gli allegati registrati sono stati inclusi.\r\n");
    if (!$zip->close()) { @unlink($tmpZip); error_log('GEEM rendicontazione: chiusura ZIP fallita.'); http_response_code(500); exit('Si è verificato un errore tecnico durante l’export ZIP.'); }
    User::audit('rendicontazione_export_zip', 'rendicontazione', null, 'Righe: ' . count($rows) . '/' . (int)$kpi['totale'] . ' | Donazioni: ' . count($donRows) . '/' . $donTotal . ' | Allegati: ' . $attachmentCount . ' | Inclusi: ' . $includedCount . ' | Errori: ' . count($errors));
    $downloadName = 'rendicontazione_completa_' . date('Ymd_His') . '.zip';
    header('Content-Type: application/zip');
    header('Content-Length: ' . filesize($tmpZip));
    header('Content-Disposition: attachment; filename="' . $downloadName . '"');
    rend_private_download_headers();
    readfile($tmpZip);
    @unlink($tmpZip);
    exit;
}

$page = max(1, (int)($_GET['pagina'] ?? 1)); $perPage = 25; $offset = ($page - 1) * $perPage;
$st = $pdo->prepare("SELECT m.*, e.nome evento_nome $baseSql ORDER BY m.data_movimento DESC, m.id DESC LIMIT $perPage OFFSET $offset");
$st->execute($params); $rows = $st->fetchAll(PDO::FETCH_ASSOC);
$pages = max(1, (int)ceil(((int)$kpi['totale']) / $perPage));

$attachments = [];
if ($rows) {
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $attSt = $pdo->prepare("SELECT * FROM rendicontazione_allegati WHERE comitato_id=? AND movimento_id IN ($marks) AND archived_at IS NULL ORDER BY id");
    $attSt->execute(array_merge([$tenantId], $ids));
    foreach ($attSt as $a) $attachments[(int)$a['movimento_id']][] = $a;
}
$eventsSt = $pdo->prepare('SELECT id,nome FROM events WHERE comitato_id=? AND archived_at IS NULL ORDER BY inizio DESC');
$eventsSt->execute([$tenantId]); $events = $eventsSt->fetchAll(PDO::FETCH_ASSOC);
$volunteersSt = $pdo->prepare('SELECT id,nome,cognome FROM volunteers WHERE comitato_id=? AND archived_at IS NULL ORDER BY cognome,nome');
$volunteersSt->execute([$tenantId]); $volunteers = $volunteersSt->fetchAll(PDO::FETCH_ASSOC);
$donPerPageInput=(int)($_GET['don_per_pagina'] ?? 25); $donPerPage=in_array($donPerPageInput,[25,50,100],true)?$donPerPageInput:25;
$donPages=max(1,(int)ceil($donTotal/$donPerPage));
$donPage=min($donPages,max(1,(int)($_GET['don_pagina'] ?? 1)));
$donOffset=($donPage-1)*$donPerPage;
$donPageQuery=http_build_query(array_filter(['anno'=>$annoSelezionato,'don_tipo'=>$donFilters['tipo'],'don_stato'=>$donFilters['stato'],'don_cerca'=>$donFilters['cerca'],'don_archiviati'=>$donFilters['archiviati'],'don_per_pagina'=>$donPerPage],static fn($v)=>$v!==''&&$v!==0));
$donSt=$pdo->prepare("SELECT d.*, e.nome evento_nome, COALESCE(d.valore_documentato,d.valore_stimato,0) valore_usato $donBaseSql ORDER BY COALESCE(d.data_ricezione,d.data_promessa) DESC, d.id DESC LIMIT $donPerPage OFFSET $donOffset");
$donSt->execute($donParams); $donRows=$donSt->fetchAll(PDO::FETCH_ASSOC);
$donAttachments=[];
if($donRows){
 $donIds=array_map(static fn($r)=>(int)$r['id'],$donRows);
 $marks=implode(',',array_fill(0,count($donIds),'?'));
 $attSt=$pdo->prepare("SELECT * FROM rendicontazione_donazioni_allegati WHERE comitato_id=? AND donazione_id IN ($marks) AND archived_at IS NULL ORDER BY id");
 $attSt->execute(array_merge([$tenantId],$donIds));
 foreach($attSt as $a)$donAttachments[(int)$a['donazione_id']][]=$a;
}
$donEdit=null;
if(!empty($_GET['modifica_donazione'])){$candidate=rend_get_donation($pdo,(int)$_GET['modifica_donazione']); if($candidate&&Rendicontazione::canEditDonation($candidate))$donEdit=$candidate;}
$donForm=$submittedDonationForm ?: ($donEdit ?: ['id'=>'','ambito'=>'ordinario','event_id'=>'','tipo'=>'beni','stato'=>'promessa','data_promessa'=>date('Y-m-d'),'data_ricezione'=>'','donatore_nome'=>'','donatore_tipo'=>'azienda','referente'=>'','email'=>'','telefono'=>'','descrizione'=>'','quantita'=>'','unita'=>'','valore_documentato'=>'','valore_stimato'=>'','metodo_pagamento'=>'','tipo_documento'=>'Nessun documento','riferimento_documento'=>'','destinazione_uso'=>'','ringraziamento_inviato'=>0,'ringraziamento_data'=>'','autorizzazione_pubblicita'=>'non_richiesta','note'=>'','movimento_id'=>'','motivo_correzione'=>'']);
$edit = null;
if (!empty($_GET['modifica'])) { $candidate = rend_get_movement($pdo, (int)$_GET['modifica']); if ($candidate && Rendicontazione::canEdit($candidate)) $edit = $candidate; }
$form = $submittedMovementForm ?: ($edit ?: ['id'=>'','ambito'=>'ordinario','event_id'=>'','tipo'=>'uscita','data_movimento'=>date('Y-m-d'),'categoria'=>'Altro','descrizione'=>'','importo'=>'','fornitore_beneficiario'=>'','volontario_anticipante_id'=>'','volontario_anticipante_nome'=>'','metodo_pagamento'=>'','tipo_documento'=>'Nessun documento','riferimento_documento'=>'','fonte_copertura'=>'','stato'=>'bozza','note'=>'','motivo_correzione'=>'']);
if ($donEdit) $donationCorrectionRequired=in_array($donEdit['stato'],['consegnata','ricevuta'],true);
if ($edit) $movementCorrectionRequired=in_array($edit['stato'],['approvata','pagata','rimborsata'],true);
if ($openModal === '' && ($donEdit || !empty($_GET['nuova_donazione']))) $openModal = 'donazione';
if ($openModal === '' && ($edit || !empty($_GET['nuova_registrazione']))) $openModal = 'movimento';
$query = http_build_query(array_filter($filters + ['anno'=>$annoSelezionato], static fn($v) => $v !== '' && $v !== 0));
?>
<!DOCTYPE html><html lang="it"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Rendicontazione • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css?v=20261217-geemt-rend1">
<style>
.rend-wrap{max-width:1480px;margin:0 auto;padding:20px}.rend-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(180px,1fr));gap:12px;margin:16px 0}.rend-kpi,.rend-card{background:#fff;border:1px solid #d2d2d7;border-radius:16px;padding:16px}.rend-kpi strong{display:block;font-size:1.35rem;margin-top:4px}.rend-kpi.highlight{border:2px solid #e30613;background:#fff7f7}.rend-kpi.highlight strong{font-size:1.65rem;color:#b91c1c}.rend-value-box{grid-column:1/-1;border:2px solid #e30613;border-radius:16px;padding:16px;background:#fff7f7;margin:0}.rend-value-box legend{font-weight:800;font-size:1.05rem;padding:0 8px}.rend-value-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(230px,1fr));gap:12px}.rend-value-help{margin:0 0 12px;line-height:1.5}.rend-value-note{margin:12px 0 0;color:#475569}.rend-value-cell{white-space:nowrap}.rend-value-cell strong{font-size:1.12rem}.badge.documentato{background:#dcfce7;color:#166534}.badge.stimato{background:#fef3c7;color:#92400e}.badge.da-valorizzare{background:#fee2e2;color:#991b1b}.rend-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:12px}.rend-wide{grid-column:1/-1}.rend-table-wrap{overflow-x:auto}.rend-table{width:100%;border-collapse:collapse;min-width:1050px}.rend-table th,.rend-table td{padding:9px;border-bottom:1px solid #e5e5ea;text-align:left;vertical-align:top}.badge{display:inline-block;padding:3px 8px;border-radius:999px;background:#f5f5f7;font-size:.8rem;font-weight:700}.msg{padding:12px;border-radius:12px;margin:12px 0}.ok{background:#dcfce7}.err{background:#fee2e2}.actions{display:flex;flex-wrap:wrap;gap:6px}.actions form{margin:0}.rend-year-nav{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin:14px 0}.rend-year-nav .btn,.rend-year-chip{min-height:44px;display:inline-flex;align-items:center;justify-content:center}.rend-year-chip{padding:9px 14px;border:1px solid #d2d2d7;border-radius:999px;background:#fff;color:inherit;text-decoration:none;font-weight:700}.rend-year-chip.active{background:#e30613;border-color:#e30613;color:#fff}.rend-year-select{width:auto;min-width:120px;min-height:44px}.rend-charts{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin-top:16px}.rend-chart-card{background:#fff;border:1px solid #d2d2d7;border-radius:16px;padding:16px;min-width:0}.rend-chart-card.wide{grid-column:1/-1}.rend-chart-card h3{margin-top:0}.rend-chart-note{color:#475569;font-size:.92rem}.rend-chart-empty{border:1px dashed #cbd5e1;border-radius:12px;padding:16px;color:#475569;background:#f8fafc;text-align:center}.rend-hbars{display:grid;gap:10px}.rend-hbar{display:grid;grid-template-columns:minmax(110px,1fr) minmax(120px,2fr) minmax(105px,auto);gap:10px;align-items:center}.rend-hbar-label{font-weight:650;overflow-wrap:anywhere}.rend-hbar-track{display:block;height:16px;background:#e5e5ea;border-radius:999px;overflow:hidden}.rend-hbar-fill{display:block;height:100%;border-radius:999px;min-width:0;transition:width .35s ease}.rend-hbar-value{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}.rend-hbar-value small,.rend-chart-legend small{color:#64748b}.rend-monthly-scroll{overflow-x:auto;padding-bottom:4px}.rend-monthly{display:grid;grid-template-columns:repeat(12,minmax(44px,1fr));gap:8px;min-width:640px;height:230px;border-bottom:1px solid #cbd5e1;padding-top:8px}.rend-month{display:flex;flex-direction:column;align-items:center;gap:6px;min-width:0}.rend-month-bars{flex:1;width:100%;display:flex;align-items:flex-end;justify-content:center;gap:4px}.rend-vbar{display:block;width:14px;min-height:0;border-radius:6px 6px 0 0}.rend-vbar.out{background:#e30613}.rend-vbar.in{background:#15803d}.rend-month-label{font-size:.82rem;color:#475569;font-weight:650}.rend-chart-legend{list-style:none;padding:0;margin:12px 0 0;display:grid;gap:8px}.rend-chart-legend.horizontal{display:flex;flex-wrap:wrap;gap:16px}.rend-dot{display:inline-block;width:11px;height:11px;border-radius:50%;margin-right:7px}.rend-donut-wrap{display:flex;align-items:center;gap:18px;flex-wrap:wrap}.rend-donut{width:170px;height:170px;flex:0 0 auto}.rend-donut-total{font-size:15px;font-weight:800;fill:#1d1d1f}.rend-donut-caption{font-size:10px;fill:#64748b}.rend-sr-only{position:absolute!important;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0}.rend-chart-card.budget{grid-column:1/-1}.rend-chart-card.budget .rend-hbars{max-width:980px}.rend-hbar-value small{margin-left:.45em}.rend-chart-card h3{margin:0 0 12px}.rend-chart-card h4{margin:18px 0 10px}.rend-chart-card h4:first-of-type{margin-top:4px}#donazioni>h2{margin:0 0 8px}#donazioni>p{margin:0 0 16px;line-height:1.5}@media(max-width:900px){.rend-charts{grid-template-columns:1fr}.rend-chart-card.wide{grid-column:auto}}@media(max-width:768px){.rend-wrap{padding:12px}.rend-form{grid-template-columns:1fr}.rend-year-nav{gap:6px}.rend-year-chip{padding:8px 11px}.rend-year-select{flex:1}.rend-hbar{grid-template-columns:1fr auto;gap:5px 10px}.rend-hbar-track{grid-column:1/-1;order:3}.rend-donut-wrap{justify-content:center}}@media(prefers-reduced-motion:reduce){.rend-hbar-fill{transition:none}}

.rend-edit-btn{min-height:44px;padding:10px 16px;font-weight:800;border:2px solid #b91c1c;box-shadow:0 3px 10px rgba(227,6,19,.18)}.rend-correction-box{grid-column:1/-1;border:2px solid #f59e0b;border-radius:14px;padding:14px;background:#fffbeb}.rend-correction-box small{display:block;margin-top:6px;color:#475569}.rend-section-head{display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap}.rend-section-head h2{margin-top:0}.rend-new-btn{min-height:48px;padding:12px 20px;font-size:1rem;font-weight:800;box-shadow:0 4px 14px rgba(227,6,19,.22)}
.rend-modal{position:fixed;inset:0;margin:auto;border:0;border-radius:20px;padding:0;width:min(980px,calc(100vw - 48px));max-width:980px;height:fit-content;max-height:92dvh;overflow:hidden;background:#fff;color:#1d1d1f;box-shadow:0 24px 80px rgba(0,0,0,.35)}
.rend-modal[open]{display:flex;flex-direction:column}
.rend-modal::backdrop{background:rgba(15,23,42,.62);backdrop-filter:blur(3px)}
.rend-modal-head{flex:0 0 auto;z-index:2;display:flex;align-items:center;justify-content:space-between;gap:16px;padding:18px 22px;background:#fff;border-bottom:1px solid #e5e5ea}
.rend-modal-head h2{margin:0;font-size:1.45rem}.rend-modal-close{width:44px;height:44px;border:1px solid #d2d2d7;border-radius:50%;background:#f5f5f7;font-size:1.5rem;line-height:1;cursor:pointer;flex:0 0 auto}
.rend-modal-close:hover{background:#fee2e2}.rend-modal-form{flex:1 1 auto;min-height:0;overflow-y:auto;padding:20px 22px 28px;scroll-padding-bottom:112px;overscroll-behavior:contain}
.rend-modal-form .rend-modal-actions{position:sticky;bottom:-28px;z-index:1;margin:16px -22px -28px;padding:14px 22px;background:rgba(255,255,255,.98);border-top:1px solid #e5e5ea}
.rend-modal-form .rend-modal-actions .btn{min-height:46px;padding:10px 18px}
@media(max-width:1024px){.rend-modal{width:min(980px,calc(100vw - 32px))}}
@media(max-width:768px){.rend-modal{width:calc(100vw - 12px);max-width:none;height:calc(100dvh - 12px);max-height:calc(100dvh - 12px);border-radius:16px}.rend-modal-head{padding:14px 16px}.rend-modal-head h2{font-size:1.2rem}.rend-modal-form{padding:16px 16px 24px;scroll-padding-bottom:104px}.rend-modal-form .rend-modal-actions{bottom:-24px;margin:16px -16px -24px;padding:12px 16px}.rend-modal-form .rend-modal-actions .btn{flex:1}.rend-new-btn{width:100%}}
@media(prefers-reduced-motion:reduce){.rend-modal::backdrop{backdrop-filter:none}}

/* Architettura pagina: panoramica, movimenti, donazioni, grafici. */
.rend-wrap{--rend-money:#2563eb;--rend-donation:#0f766e;--rend-ink:#1d1d1f;--rend-muted:#64748b}
.rend-page-head{display:flex;align-items:flex-start;justify-content:space-between;gap:20px;flex-wrap:wrap}
.rend-page-head h1{margin:0 0 6px}.rend-page-head p{margin:0;color:#475569;max-width:760px;line-height:1.5}
.rend-wrap .btn{background:#fff!important;color:var(--rend-ink)!important;border:1px solid #cbd5e1!important;box-shadow:none!important;text-decoration:none}
.rend-wrap .btn:hover{background:#f1f5f9!important}
.rend-wrap .btn.rend-primary{background:#e30613!important;border-color:#e30613!important;color:#fff!important}
.rend-wrap .btn.rend-primary:hover{background:#b91c1c!important}
.rend-wrap .rend-edit-btn{border-color:#fda4af!important;color:#991b1b!important}
.rend-year-nav{margin:0;padding:10px;background:#fff;border:1px solid #d2d2d7;border-radius:16px}
.rend-year-nav label{display:flex;align-items:center;gap:8px;font-weight:700}
.rend-internal-nav{position:sticky;top:80px;z-index:20;box-shadow:0 -18px 0 18px #f5f5f7;display:flex;gap:8px;overflow-x:auto;padding:10px;margin:16px 0 0;background:rgba(255,255,255,.96);border:1px solid #d2d2d7;border-radius:16px;scrollbar-width:thin}
.rend-internal-nav a{flex:1 0 auto;text-align:center;padding:11px 14px;border-radius:999px;color:var(--rend-ink);text-decoration:none;font-weight:800;background:#f5f5f7}
.rend-internal-nav a:hover{background:#e2e8f0}
.rend-section{margin-top:22px;background:#fff;border:1px solid #d2d2d7;border-radius:20px;padding:20px}.rend-wrap section.rend-section[id]{scroll-margin-top:165px}
.rend-section-head{margin-bottom:16px}.rend-section-head h2{display:flex;align-items:center;gap:12px;margin:0 0 6px}
.rend-section-number{display:inline-flex;align-items:center;justify-content:center;width:38px;height:38px;border-radius:50%;background:#1d1d1f;color:#fff;font-size:1.05rem;flex:0 0 auto}
.rend-section-head p{margin:0;color:#475569;line-height:1.5;max-width:900px}
.rend-overview-groups{display:grid;grid-template-columns:1.35fr 1fr;gap:16px}
.rend-overview-group{display:flex;flex-direction:column;border:1px solid #d2d2d7;border-radius:18px;padding:16px}
.rend-overview-group.money{background:#eff6ff;border-top:6px solid var(--rend-money)}
.rend-overview-group.donations{background:#f0fdfa;border-top:6px solid var(--rend-donation)}
.rend-overview-group h3{margin:0 0 4px}.rend-overview-group>p{margin:0 0 14px;color:#475569;line-height:1.45}
.rend-overview-kpis{flex:1;display:grid;grid-template-columns:repeat(2,minmax(0,1fr));grid-auto-rows:1fr;gap:10px}
.rend-overview-kpis .rend-kpi{min-height:104px}.rend-overview-kpis .wide{grid-column:1/-1}
.rend-kpi small{display:block;margin-top:5px;color:var(--rend-muted);line-height:1.35}
.rend-budget-config{margin-top:16px;border:1px solid #cbd5e1;border-radius:14px;padding:0 16px;background:#f8fafc}
.rend-budget-config summary{cursor:pointer;font-weight:800;padding:15px 0;min-height:44px}
.rend-budget-config form{padding:0 0 16px}
.rend-kpi-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}
.rend-kpi-grid .rend-kpi{min-height:104px}
.rend-subsection{margin-top:22px;padding-top:18px;border-top:1px solid #e5e5ea}
.rend-subsection>h3{margin:0 0 12px}
.rend-filter-form{grid-template-columns:repeat(4,minmax(0,1fr));align-items:end}
.rend-filter-form label{min-width:0}.rend-filter-form .rend-check{align-self:end;display:flex;align-items:center;gap:8px;min-height:44px;padding-bottom:0}
.rend-filter-actions{grid-column:1/-1;display:flex;flex-wrap:wrap;gap:8px}
.rend-filtered-subtotal{display:flex;flex-wrap:wrap;gap:8px 22px;align-items:center;margin:16px 0;padding:12px 14px;border-radius:12px;background:#f8fafc;border:1px solid #e2e8f0}
.rend-export-row{display:flex;flex-wrap:wrap;align-items:center;gap:8px;margin-top:18px;padding-top:16px;border-top:1px solid #e5e5ea}
.rend-export-row strong{margin-right:4px}
.rend-chart-group-title{margin:22px 0 0;padding-left:12px;border-left:5px solid var(--rend-money)}
.rend-chart-group-title.donations{border-left-color:var(--rend-donation)}
.rend-report-row{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin:18px 0;padding:14px;border:1px solid #e2e8f0;border-radius:14px;background:#f8fafc}
.rend-report-row p{margin:0;color:#475569}
@media(max-width:1024px){.rend-overview-groups{grid-template-columns:1fr}.rend-kpi-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.rend-filter-form{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:768px){.rend-internal-nav{top:72px}.rend-section{padding:16px}.rend-wrap section.rend-section[id]{scroll-margin-top:150px}.rend-overview-kpis,.rend-kpi-grid,.rend-filter-form{grid-template-columns:1fr}.rend-overview-kpis .wide{grid-column:auto}.rend-year-nav{width:100%}.rend-section-head .btn{width:100%}.rend-export-row .btn{flex:1 1 100%}}
</style></head><body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="rend-wrap">
<div class="rend-page-head"><div><h1>Rendicontazione</h1><p>Budget e movimenti di denaro sono separati dal valore delle donazioni. Registro unico per ordinario Area Emergenza e Soccorsi ed eventi; non sostituisce la contabilità ufficiale del Comitato.</p></div><nav class="rend-year-nav" aria-label="Navigazione anno rendicontazione">
<a class="btn" href="<?= rend_h($rendYearUrl($annoSelezionato - 1)) ?>" aria-label="Anno precedente">‹</a>
<?php foreach($anniChip as $annoChip): ?><a class="rend-year-chip<?= $annoChip === $annoSelezionato ? ' active' : '' ?>" href="<?= rend_h($rendYearUrl($annoChip)) ?>"<?= $annoChip === $annoSelezionato ? ' aria-current="page"' : '' ?>><?= $annoChip ?></a><?php endforeach; ?>
<a class="btn" href="<?= rend_h($rendYearUrl($annoSelezionato + 1)) ?>" aria-label="Anno successivo">›</a>
<label>Vai all’anno <select class="form-control rend-year-select" onchange="if(this.value)window.location.href=this.value"><?php foreach($anniSelect as $annoOption): ?><option value="<?= rend_h($rendYearUrl($annoOption)) ?>"<?= $annoOption === $annoSelezionato ? ' selected' : '' ?>><?= $annoOption ?><?= in_array($annoOption, $anniDisponibili, true) ? ' •' : '' ?></option><?php endforeach; ?></select></label>

</nav></div>
<?php if($overviewOnly): ?><div class="msg" style="background:#eff6ff"><strong>Overview in sola lettura.</strong> Vedi totali e grafici aggregati dell’Area; dettagli, donatori, allegati ed export sono riservati ai profili operativi e responsabili.</div><?php endif; ?>
<?php if ($message): ?><div class="msg ok"><?= rend_h($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="msg err"><?= rend_h($error) ?></div><?php endif; ?>

<nav class="rend-internal-nav" aria-label="Sezioni rendicontazione"><a href="#panoramica">1 · Panoramica</a><?php if(!$overviewOnly): ?><a href="#movimenti">2 · Movimenti e budget</a><a href="#donazioni">3 · Donazioni</a><?php endif; ?><a href="#grafici-report">4 · Grafici e report</a></nav>
<section class="rend-section" id="panoramica">
<div class="rend-section-head"><div><h2><span class="rend-section-number">1</span>Panoramica <?= $annoSelezionato ?></h2><p>Due totali diversi, da non sommare tra loro: a sinistra i soldi dell’Area, a destra il valore economico delle donazioni.</p></div></div>
<?php if($budget['superato']): ?><div class="msg err"><strong>Attenzione: budget superato.</strong> Residuo <?= Rendicontazione::money($budget['residuo']) ?>.</div><?php elseif($budget['avviso_80']): ?><div class="msg" style="background:#fef3c7"><strong>Attenzione: utilizzato almeno l’80% del budget disponibile.</strong></div><?php endif; ?>
<div class="rend-overview-groups">
<div class="rend-overview-group money"><h3>A · Soldi Area</h3><p>Budget annuale complessivo, ordinario ed eventi. I filtri di dettaglio non modificano questi totali.</p><div class="rend-overview-kpis">
<div class="rend-kpi">Budget <?= $annoSelezionato ?><strong><?= Rendicontazione::money($budget['importo']) ?></strong><small><?= $budget['configurato'] ? 'Configurato' : 'Predefinito/non configurato' ?></small></div>
<div class="rend-kpi">Entrate approvate<strong><?= Rendicontazione::money($budget['entrate']) ?></strong><small>Soldi effettivamente entrati nel budget</small></div>
<div class="rend-kpi">Speso impegnato<strong><?= Rendicontazione::money($budget['impegnato']) ?></strong><small>Uscite approvate, pagate e rimborsate</small></div>
<div class="rend-kpi">Percentuale utilizzata<strong><?= number_format($budget['percentuale'],1,',','.') ?>%</strong><small>Su budget + entrate approvate</small></div>
<div class="rend-kpi wide">Residuo budget<strong><?= Rendicontazione::money($budget['residuo']) ?></strong><small>Budget + entrate approvate − speso impegnato</small></div>
</div><?php if(!$overviewOnly && !$manager && $budget['note']): ?><p><strong>Note budget:</strong> <?= rend_h($budget['note']) ?></p><?php endif; ?></div>
<div class="rend-overview-group donations"><h3>B · Donazioni: valore economico</h3><p>Denaro, beni e servizi destinati all’Area. Beni e servizi sono valore rendicontato separato: <strong>non aumentano il budget contante</strong>.</p><div class="rend-overview-kpis">
<div class="rend-kpi wide">Valore totale donazioni ricevute<strong><?= Rendicontazione::money($donSummary['totale_ricevute'] ?? ((float)$donSummary['denaro_ricevuto'] + (float)$donSummary['beni_servizi_ricevuti'])) ?></strong><small>Denaro <?= Rendicontazione::money($donSummary['denaro_ricevuto']) ?> + beni/servizi <?= Rendicontazione::money($donSummary['beni_servizi_ricevuti']) ?></small></div>
<div class="rend-kpi wide">Valore totale promesse<strong><?= Rendicontazione::money($donSummary['totale_promesse'] ?? $donSummary['promesse_valore']) ?></strong><small><?= (int)$donSummary['promesse_numero'] ?> promesse / in attesa, non ancora ricevute</small></div>
</div></div>
</div>
<?php if($manager): ?><details class="rend-budget-config"><summary>Configura budget annuale</summary><form method="POST" class="rend-form rend-filter-form"><?= geem_csrf_field() ?><input type="hidden" name="action" value="budget">
<label>Anno<input type="number" name="anno_budget" min="2000" max="2100" class="form-control" value="<?= $annoSelezionato ?>" required></label>
<label>Importo budget €<input name="importo_budget" inputmode="decimal" class="form-control" value="<?= number_format($budget['importo'],2,',','') ?>" required></label>
<label>Note<input name="note_budget" maxlength="500" class="form-control" value="<?= rend_h($budget['configurato'] ? $budget['note'] : '') ?>"></label>
<div><button class="btn rend-primary" type="submit">Salva budget anno</button></div></form></details><?php endif; ?>
</section>
<?php if(!$overviewOnly): ?>
<section class="rend-section" id="movimenti"><div class="rend-section-head"><div><h2><span class="rend-section-number">2</span>Movimenti e budget</h2><p>Entrate e uscite di denaro dell’ordinario Area Emergenza e Soccorsi o di un evento. Qui gestisci le registrazioni che incidono sul budget; le donazioni in beni e servizi restano nella sezione 3.</p></div><a class="btn rend-new-btn rend-primary" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&nuova_registrazione=1" data-open-modal="movimento-modal"<?= $edit || $submittedMovementForm ? '' : ' data-open-direct="1"' ?>>+ Nuova registrazione</a></div><div class="rend-kpi-grid">
<div class="rend-kpi">Pagato / rimborsato<strong><?= Rendicontazione::money($budget['pagato_rimborsato']) ?></strong><small>Uscite già pagate o rimborsate</small></div>
<div class="rend-kpi">In attesa<strong><?= Rendicontazione::money($budget['in_attesa']) ?></strong><small>Bozze e registrazioni da approvare</small></div>
<div class="rend-kpi">Da rimborsare<strong><?= Rendicontazione::money($kpi['da_rimborsare']) ?></strong><small>Nel dettaglio filtrato</small></div>
<div class="rend-kpi">Senza giustificativo<strong><?= (int)$kpi['senza_giustificativo'] ?></strong><small>Registrazioni filtrate senza allegato</small></div>
</div>
<dialog id="movimento-modal" class="rend-modal" aria-labelledby="movimento-modal-title" data-auto-open="<?= $openModal==='movimento' ? '1' : '0' ?>">
<div class="rend-modal-head"><h2 id="movimento-modal-title"><?= !empty($form['id']) ? 'Modifica registrazione #' . (int)$form['id'] : 'Nuova registrazione' ?></h2><button type="button" class="rend-modal-close" data-close-modal aria-label="Chiudi popup registrazione">×</button></div>
<form method="POST" enctype="multipart/form-data" class="rend-form rend-modal-form">
<?php if($openModal==='movimento' && $modalError): ?><div class="msg err rend-wide" role="alert"><?= rend_h($modalError) ?></div><?php endif; ?>
<?= geem_csrf_field() ?><input type="hidden" name="action" value="salva"><input type="hidden" name="id" value="<?= rend_h($form['id']) ?>">
<label>Ambito<select id="rend-ambito" name="ambito" class="form-control"><option value="ordinario" <?= $form['ambito']==='ordinario'?'selected':'' ?>>Ordinario Area Emergenza e Soccorsi</option><option value="evento" <?= $form['ambito']==='evento'?'selected':'' ?>>Evento</option></select></label>
<label id="rend-evento-wrap"<?= $form['ambito']==='evento' ? '' : ' hidden' ?>>Evento<select id="rend-evento" name="event_id" class="form-control"<?= $form['ambito']==='evento' ? ' required' : ' disabled' ?>><option value="">— Seleziona evento —</option><?php foreach($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$form['event_id']===(int)$e['id']?'selected':'' ?>><?= rend_h($e['nome']) ?></option><?php endforeach; ?></select></label>
<label>Tipo<select name="tipo" class="form-control"><option value="uscita" <?= $form['tipo']==='uscita'?'selected':'' ?>>Uscita</option><option value="entrata" <?= $form['tipo']==='entrata'?'selected':'' ?>>Entrata</option></select></label>
<label>Data<input type="date" name="data_movimento" class="form-control" value="<?= rend_h($form['data_movimento']) ?>" required></label>
<label>Categoria<select name="categoria" class="form-control"><?= rend_select_options(Rendicontazione::CATEGORIE,$form['categoria']) ?></select></label>
<label>Importo €<input name="importo" inputmode="decimal" class="form-control" value="<?= rend_h($form['importo']) ?>" placeholder="Es. 123,45" required></label>
<label class="rend-wide">Descrizione<input data-autofocus name="descrizione" maxlength="500" class="form-control" value="<?= rend_h($form['descrizione']) ?>" required></label>
<label>Fornitore / beneficiario<input name="fornitore_beneficiario" maxlength="255" class="form-control" value="<?= rend_h($form['fornitore_beneficiario']) ?>"></label>
<label>Volontario anticipante<select name="volontario_anticipante_id" class="form-control"><option value="">— Nessuno / nome libero —</option><?php foreach($volunteers as $v): ?><option value="<?= (int)$v['id'] ?>" <?= (int)$form['volontario_anticipante_id']===(int)$v['id']?'selected':'' ?>><?= rend_h($v['cognome'].' '.$v['nome']) ?></option><?php endforeach; ?></select></label>
<label>Nome anticipante libero<input name="volontario_anticipante_nome" maxlength="255" class="form-control" value="<?= rend_h($form['volontario_anticipante_nome']) ?>"></label>
<label>Metodo pagamento<select name="metodo_pagamento" class="form-control"><?= rend_select_options(Rendicontazione::METODI_PAGAMENTO, $form['metodo_pagamento'] ?? '', '— Seleziona metodo —') ?></select></label>
<label>Tipo documento<select name="tipo_documento" class="form-control"><?= rend_select_options(Rendicontazione::TIPI_DOCUMENTO, $form['tipo_documento'] ?? 'Nessun documento') ?></select></label>
<label>Riferimento documento<input name="riferimento_documento" maxlength="160" class="form-control" value="<?= rend_h($form['riferimento_documento']) ?>" placeholder="Numero / codice documento"></label>
<label>Fonte copertura<select name="fonte_copertura" class="form-control"><?= rend_select_options(Rendicontazione::FONTI_COPERTURA, $form['fonte_copertura'] ?? '', '— Seleziona fonte —') ?></select></label>
<?php if (empty($form['id'])): ?><label>Stato iniziale<select name="stato" class="form-control"><?php foreach(Rendicontazione::STATI as $k=>$label): if(!$manager && !in_array($k,['bozza','da_approvare'],true)) continue; ?><option value="<?= $k ?>" <?= $form['stato']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label><?php else: ?><label>Stato attuale<input class="form-control" value="<?= rend_h(Rendicontazione::STATI[$form['stato']] ?? $form['stato']) ?>" disabled><small>Lo stato si cambia con le azioni dedicate nell’elenco.</small></label><?php endif; ?>
<label>Giustificativo PDF/JPG/PNG max 10 MB<input type="file" name="allegato" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="form-control"></label>
<label class="rend-wide">Note<textarea name="note" rows="3" class="form-control"><?= rend_h($form['note']) ?></textarea></label>
<?php if(!empty($form['id'])): ?><label class="rend-correction-box">Motivo della correzione<?= $movementCorrectionRequired?' *':'' ?><textarea name="motivo_correzione" rows="2" maxlength="180" class="form-control"<?= $movementCorrectionRequired?' required':'' ?> placeholder="Es. importo trascritto male dallo scontrino"><?= rend_h($form['motivo_correzione'] ?? '') ?></textarea><small><?= $movementCorrectionRequired?'Obbligatorio perché la registrazione è approvata/pagata/rimborsata.':'Facoltativo per bozza/da approvare.' ?></small></label><?php endif; ?>
<div class="rend-wide actions rend-modal-actions"><button class="btn rend-primary" type="submit"><?= !empty($form['id']) ? 'Salva modifiche' : 'Crea registrazione' ?></button><button class="btn" type="button" data-close-modal>Annulla</button></div>
</form></dialog>

<div class="rend-subsection"><h3>Filtri movimenti</h3>
<form method="GET" class="rend-form rend-filter-form"><input type="hidden" name="anno" value="<?= $annoSelezionato ?>">
<label>Ambito<select name="ambito" class="form-control"><option value="">Tutti</option><option value="ordinario" <?= $filters['ambito']==='ordinario'?'selected':'' ?>>Ordinario</option><option value="evento" <?= $filters['ambito']==='evento'?'selected':'' ?>>Evento</option></select></label>
<label>Evento<select name="event_id" class="form-control"><option value="0">Tutti</option><?php foreach($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= $filters['event_id']===(int)$e['id']?'selected':'' ?>><?= rend_h($e['nome']) ?></option><?php endforeach; ?></select></label>
<label>Tipo<select name="tipo" class="form-control"><option value="">Tutti</option><option value="entrata" <?= $filters['tipo']==='entrata'?'selected':'' ?>>Entrata</option><option value="uscita" <?= $filters['tipo']==='uscita'?'selected':'' ?>>Uscita</option></select></label>
<label>Categoria<select name="categoria" class="form-control"><option value="">Tutte</option><?php foreach(Rendicontazione::CATEGORIE as $c): ?><option <?= $filters['categoria']===$c?'selected':'' ?>><?= rend_h($c) ?></option><?php endforeach; ?></select></label>
<label>Stato<select name="stato" class="form-control"><option value="">Tutti</option><?php foreach(Rendicontazione::STATI as $k=>$label): ?><option value="<?= $k ?>" <?= $filters['stato']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Da<input type="date" name="da" class="form-control" value="<?= rend_h($filters['da']) ?>"></label>
<label>A<input type="date" name="a" class="form-control" value="<?= rend_h($filters['a']) ?>"></label>
<label>Cerca<input name="cerca" class="form-control" value="<?= rend_h($filters['cerca']) ?>"></label>
<label class="rend-check"><input type="checkbox" name="archiviati" value="1" <?= $filters['archiviati']?'checked':'' ?>> Mostra archiviati</label>
<div class="rend-filter-actions"><button class="btn rend-primary" type="submit">Filtra movimenti</button><a class="btn" href="rendicontazione.php?anno=<?= $annoSelezionato ?>">Azzera</a>
</div>
</form></div>
<div class="rend-subsection"><h3>Registrazioni (<?= (int)$kpi['totale'] ?>)</h3><div class="rend-filtered-subtotal" aria-label="Sotto-totali del dettaglio filtrato"><strong>Sotto-totali filtrati:</strong><span>Entrate <strong><?= Rendicontazione::money($kpi['entrate']) ?></strong></span><span>Uscite <strong><?= Rendicontazione::money($kpi['uscite']) ?></strong></span><span>Saldo <strong><?= Rendicontazione::money($saldo) ?></strong></span><span>Registrazioni <strong><?= (int)$kpi['totale'] ?></strong></span></div>

<?php if($manager && (int)$kpi['totale']>5000): ?><div class="msg" style="background:#fef3c7"><strong>Avviso export:</strong> CSV, PDF e ZIP includono al massimo le prime 5000 registrazioni su <?= (int)$kpi['totale'] ?>; restringi i filtri per esportare tutto.</div><?php endif; ?>
<div class="rend-table-wrap"><table class="rend-table"><thead><tr><th>Data</th><th>Ambito</th><th>Descrizione</th><th>Importo</th><th>Stato</th><th>Giustificativi</th><th>Azioni</th></tr></thead><tbody>
<?php if(!$rows): ?><tr><td colspan="7">Nessuna registrazione trovata.</td></tr><?php endif; ?>
<?php foreach($rows as $r): ?><tr>
<td><?= date('d/m/Y', strtotime($r['data_movimento'])) ?><br><small>#<?= (int)$r['id'] ?></small></td>
<td><?= $r['ambito']==='evento' ? 'Evento<br><strong>'.rend_h($r['evento_nome']).'</strong>' : 'Ordinario' ?><br><small><?= rend_h($r['categoria']) ?></small></td>
<td><strong><?= rend_h($r['descrizione']) ?></strong><br><small><?= rend_h($r['fornitore_beneficiario']) ?><?= $r['volontario_anticipante_nome'] ? ' · Anticipo: '.rend_h($r['volontario_anticipante_nome']) : '' ?><?= !empty($r['tipo_documento']) ? ' · '.rend_h($r['tipo_documento']) : '' ?><?= $r['riferimento_documento'] ? ' '.rend_h($r['riferimento_documento']) : '' ?><?= $r['metodo_pagamento'] ? ' · '.rend_h($r['metodo_pagamento']) : '' ?><?= $r['fonte_copertura'] ? ' · Fonte: '.rend_h($r['fonte_copertura']) : '' ?></small></td>
<td><strong><?= ($r['tipo']==='entrata'?'+':'−') . Rendicontazione::money($r['importo']) ?></strong></td>
<td><span class="badge"><?= Rendicontazione::STATI[$r['stato']] ?></span><?php if($r['archived_at']): ?><br><small>Archiviata</small><?php endif; ?></td>
<td><?php foreach($attachments[(int)$r['id']] ?? [] as $a): ?><div><a href="rendicontazione_allegato.php?id=<?= (int)$a['id'] ?>"><?= rend_h($a['nome_originale']) ?></a><?php if(Rendicontazione::canEdit($r)): ?> <form method="POST" style="display:inline" onsubmit="return confirm('Archiviare questo allegato? Il file resterà conservato in area privata, ma non sarà più scaricabile né incluso negli export. Per sostituirlo aggiungi prima il nuovo allegato, poi archivia questo.')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="allegato_archivia"><input type="hidden" name="allegato_id" value="<?= (int)$a['id'] ?>"><button class="btn" type="submit" title="Archivia allegato">Archivia allegato</button></form><?php endif; ?></div><?php endforeach; if(empty($attachments[(int)$r['id']])): ?><span style="color:#b91c1c">Mancante</span><?php endif; ?><br><small>Max 10 allegati attivi / 50 MB per registrazione. Sostituzione: aggiungi il nuovo, poi archivia il vecchio.</small></td>
<td><div class="actions">
<?php if(Rendicontazione::canEdit($r)): ?><a class="btn rend-edit-btn" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&modifica=<?= (int)$r['id'] ?>" aria-label="Modifica registrazione <?= (int)$r['id'] ?>">✎ Modifica</a><?php endif; ?>
<?php foreach(Rendicontazione::transitions($r) as $state=>$label): ?><form method="POST"><?= geem_csrf_field() ?><input type="hidden" name="action" value="stato"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="hidden" name="nuovo_stato" value="<?= $state ?>"><button class="btn" type="submit"><?= rend_h($label) ?></button></form><?php endforeach; ?>
<?php if(Rendicontazione::canArchive($r)): ?><form method="POST" onsubmit="return confirm('Archiviare questa registrazione? Non verrà cancellata.')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="archivia"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input name="archive_reason" maxlength="255" placeholder="Motivo archiviazione"><button class="btn" type="submit">Archivia</button></form><?php endif; ?>
<?php if($manager && $r['archived_at']): ?><form method="POST" onsubmit="return confirm('Ripristinare questa registrazione archiviata?')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="ripristina"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><button class="btn" type="submit">Ripristina</button></form><?php endif; ?>
<?php if(Rendicontazione::canEdit($r)): ?><form method="POST" enctype="multipart/form-data"><?= geem_csrf_field() ?><input type="hidden" name="action" value="allegato"><input type="hidden" name="id" value="<?= (int)$r['id'] ?>"><input type="file" name="allegato" required accept=".pdf,.jpg,.jpeg,.png"><button class="btn" type="submit">Aggiungi allegato</button></form><?php endif; ?>
</div></td></tr><?php endforeach; ?>
</tbody></table></div>
<p>Pagina <?= $page ?> di <?= $pages ?>
<?php if($page>1): ?><a href="rendicontazione.php?<?= rend_h($query) ?>&pagina=<?= $page-1 ?>">Precedente</a><?php endif; ?>
<?php if($page<$pages): ?><a href="rendicontazione.php?<?= rend_h($query) ?>&pagina=<?= $page+1 ?>">Successiva</a><?php endif; ?></p>
<?php if($manager): ?><div class="rend-export-row"><strong>Export movimenti</strong><a class="btn" href="rendicontazione.php?<?= rend_h($query) ?>&export=csv" download data-no-loading>Export CSV</a><a class="btn" href="rendicontazione.php?<?= rend_h($query) ?>&export=pdf" target="_blank" rel="noopener" data-no-loading>Anteprima PDF</a><a class="btn" href="rendicontazione.php?<?= rend_h($query) ?>&export=pdf&download=1" download data-no-loading>Scarica PDF</a><a class="btn" href="rendicontazione.php?<?= rend_h($query) ?>&export=zip" download data-no-loading>Scarica pacchetto ZIP completo</a></div><?php endif; ?></div>
</section>
<section class="rend-section" id="donazioni">
<div class="rend-section-head"><div><h2><span class="rend-section-number">3</span>Donazioni Area Emergenza e Soccorsi <?= $annoSelezionato ?></h2><p>Denaro, beni e servizi destinati esclusivamente all’<strong>Area Emergenza e Soccorsi</strong>. Beni e servizi sono rendicontati a valore separato e non aumentano il budget contante. Una donazione in denaro ricevuta entra nel budget solo con l’azione esplicita <strong>Registra entrata in rendicontazione</strong>, una sola volta.</p></div><a class="btn rend-new-btn rend-primary" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&nuova_donazione=1#donazioni" data-open-modal="donazione-modal"<?= $donEdit || $submittedDonationForm ? '' : ' data-open-direct="1"' ?>>+ Nuova donazione</a></div>
<div class="rend-kpi-grid">
<div class="rend-kpi highlight">Valore totale donazioni ricevute<strong><?= Rendicontazione::money($donSummary['totale_ricevute'] ?? ((float)$donSummary['denaro_ricevuto'] + (float)$donSummary['beni_servizi_ricevuti'])) ?></strong><small>Denaro + beni/servizi <?= $annoSelezionato ?></small></div>
<div class="rend-kpi highlight">Valore totale promesse<strong><?= Rendicontazione::money($donSummary['totale_promesse'] ?? $donSummary['promesse_valore']) ?></strong><small><?= (int)$donSummary['promesse_numero'] ?> promesse / in attesa</small></div>
<div class="rend-kpi">Denaro ricevuto<strong><?= Rendicontazione::money($donSummary['denaro_ricevuto']) ?></strong></div>
<div class="rend-kpi">Beni/servizi ricevuti<strong><?= Rendicontazione::money($donSummary['beni_servizi_ricevuti']) ?></strong><small>Valore separato, non contante</small></div>
<div class="rend-kpi">Promesse / in attesa<strong><?= Rendicontazione::money($donSummary['promesse_valore']) ?></strong><small><?= (int)$donSummary['promesse_numero'] ?> donazioni</small></div>
<div class="rend-kpi">Donatori<strong><?= (int)$donSummary['donatori'] ?></strong></div>
<div class="rend-kpi">Senza giustificativo<strong><?= (int)$donSummary['senza_giustificativo'] ?></strong></div>
<div class="rend-kpi">Ringraziamenti da inviare<strong><?= (int)$donSummary['ringraziamenti_da_inviare'] ?></strong></div>
</div>


<dialog id="donazione-modal" class="rend-modal" aria-labelledby="donazione-modal-title" data-auto-open="<?= $openModal==='donazione' ? '1' : '0' ?>">
<div class="rend-modal-head"><h2 id="donazione-modal-title"><?= !empty($donForm['id']) ? 'Modifica donazione #'.(int)$donForm['id'] : 'Nuova donazione' ?></h2><button type="button" class="rend-modal-close" data-close-modal aria-label="Chiudi popup donazione">×</button></div>
<form method="POST" enctype="multipart/form-data" class="rend-form rend-modal-form">
<?php if($openModal==='donazione' && $modalError): ?><div class="msg err rend-wide" role="alert"><?= rend_h($modalError) ?></div><?php endif; ?>
<?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_salva"><input type="hidden" name="don_id" value="<?= rend_h($donForm['id']) ?>">
<label>Ambito<select id="don-ambito" name="don_ambito" class="form-control"><option value="ordinario" <?= $donForm['ambito']==='ordinario'?'selected':'' ?>>Ordinario Area Emergenza e Soccorsi</option><option value="evento" <?= $donForm['ambito']==='evento'?'selected':'' ?>>Evento</option></select></label>
<label id="don-evento-wrap"<?= $donForm['ambito']==='evento'?'':' hidden' ?>>Evento<select id="don-evento" name="don_event_id" class="form-control"<?= $donForm['ambito']==='evento'?' required':' disabled' ?>><option value="">— Seleziona evento —</option><?php foreach($events as $e): ?><option value="<?= (int)$e['id'] ?>" <?= (int)$donForm['event_id']===(int)$e['id']?'selected':'' ?>><?= rend_h($e['nome']) ?></option><?php endforeach; ?></select></label>
<label>Tipo donazione<select id="don-tipo" name="don_tipo" class="form-control"><?php if(!isset(Rendicontazione::DONAZIONE_TIPI[$donForm['tipo']])): ?><option value="<?= rend_h($donForm['tipo']) ?>" selected><?= rend_h($donForm['tipo']) ?> (valore esistente)</option><?php endif; ?><?php foreach(Rendicontazione::DONAZIONE_TIPI as $k=>$label): ?><option value="<?= $k ?>" <?= $donForm['tipo']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Stato<select name="don_stato" class="form-control"><?php if(!isset(Rendicontazione::DONAZIONE_STATI[$donForm['stato']])): ?><option value="<?= rend_h($donForm['stato']) ?>" selected><?= rend_h($donForm['stato']) ?> (valore esistente)</option><?php endif; ?><?php foreach(Rendicontazione::DONAZIONE_STATI as $k=>$label): if(!$manager && !in_array($k,['promessa','in_attesa'],true)) continue; ?><option value="<?= $k ?>" <?= $donForm['stato']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Data promessa<input type="date" name="don_data_promessa" class="form-control" value="<?= rend_h($donForm['data_promessa']) ?>"></label>
<label>Data ricezione/consegna<input type="date" name="don_data_ricezione" class="form-control" value="<?= rend_h($donForm['data_ricezione']) ?>"></label>
<label>Donatore<input data-autofocus name="don_donatore_nome" maxlength="255" class="form-control" value="<?= rend_h($donForm['donatore_nome']) ?>" required></label>
<label>Tipo donatore<select name="don_donatore_tipo" class="form-control"><?php if(!isset(Rendicontazione::DONATORE_TIPI[$donForm['donatore_tipo']])): ?><option value="<?= rend_h($donForm['donatore_tipo']) ?>" selected><?= rend_h($donForm['donatore_tipo']) ?> (valore esistente)</option><?php endif; ?><?php foreach(Rendicontazione::DONATORE_TIPI as $k=>$label): ?><option value="<?= $k ?>" <?= $donForm['donatore_tipo']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Referente<input name="don_referente" maxlength="255" class="form-control" value="<?= rend_h($donForm['referente']) ?>"></label>
<label>Email referente<input type="email" name="don_email" maxlength="255" class="form-control" value="<?= rend_h($donForm['email']) ?>"></label>
<label>Telefono referente<input name="don_telefono" maxlength="80" class="form-control" value="<?= rend_h($donForm['telefono']) ?>"></label>
<label class="rend-wide">Descrizione bene/servizio o donazione<input name="don_descrizione" maxlength="1000" class="form-control" value="<?= rend_h($donForm['descrizione']) ?>" required></label>
<label>Quantità<input name="don_quantita" inputmode="decimal" class="form-control" value="<?= rend_h($donForm['quantita']) ?>"></label>
<label>Unità<input name="don_unita" maxlength="40" class="form-control" value="<?= rend_h($donForm['unita']) ?>" placeholder="pz, kg, ore..."></label>
<fieldset class="rend-value-box">
<legend>Valore economico della donazione</legend>
<p id="don-valore-help" class="rend-value-help"><?php if($donForm['tipo']==='denaro'): ?><strong>Denaro:</strong> inserisci in <strong>Valore documentato / importo €</strong> la somma effettivamente ricevuta o promessa.<?php elseif($donForm['tipo']==='servizi'): ?><strong>Servizi:</strong> inserisci in <strong>Valore documentato / importo €</strong> il valore da fattura, preventivo o documento del donatore; se non hai un valore ufficiale, inserisci in <strong>Valore stimato di mercato €</strong> quanto costerebbe normalmente quel servizio.<?php else: ?><strong>Beni/materiale:</strong> inserisci in <strong>Valore documentato / importo €</strong> il valore indicato su DDT, fattura o documento del donatore; se non hai un valore ufficiale, inserisci in <strong>Valore stimato di mercato €</strong> quanto costerebbe normalmente quel materiale.<?php endif; ?></p>
<div class="rend-value-grid">
<label>Valore documentato / importo €<input name="don_valore_documentato" inputmode="decimal" class="form-control" placeholder="Es. 1.250,00" value="<?= rend_h($donForm['valore_documentato']) ?>"></label>
<label id="don-valore-stimato-wrap"<?= $donForm['tipo']==='denaro'?' hidden':'' ?>>Valore stimato di mercato €<input id="don-valore-stimato" name="don_valore_stimato" inputmode="decimal" class="form-control" placeholder="Es. 1.250,00" value="<?= rend_h($donForm['tipo']==='denaro'?'':$donForm['valore_stimato']) ?>"<?= $donForm['tipo']==='denaro'?' disabled':'' ?>></label>
</div>
<p class="rend-value-note">GEEM usa il <strong>valore documentato</strong> se presente, altrimenti il <strong>valore stimato di mercato</strong>, per KPI, tabella, grafici, report e PDF.</p>
</fieldset>
<label id="don-metodo-wrap"<?= $donForm['tipo']==='denaro'?'':' hidden' ?>>Metodo pagamento<select id="don-metodo" name="don_metodo_pagamento" class="form-control"<?= $donForm['tipo']==='denaro'?'':' disabled' ?>><?= rend_select_options(Rendicontazione::METODI_PAGAMENTO,$donForm['metodo_pagamento']??'','— Seleziona metodo —') ?></select></label>
<label>Tipo documento<select name="don_tipo_documento" class="form-control"><?= rend_select_options(Rendicontazione::TIPI_DOCUMENTO,$donForm['tipo_documento']??'Nessun documento') ?></select></label>
<label>Riferimento documento<input name="don_riferimento_documento" maxlength="160" class="form-control" value="<?= rend_h($donForm['riferimento_documento']) ?>" placeholder="Numero / codice documento"></label>
<label>Destinazione / uso<input name="don_destinazione_uso" maxlength="500" class="form-control" value="<?= rend_h($donForm['destinazione_uso']) ?>"></label>
<label>Autorizzazione pubblicità<select name="don_autorizzazione_pubblicita" class="form-control"><?php if(!isset(Rendicontazione::AUTORIZZAZIONI_PUBBLICITA[$donForm['autorizzazione_pubblicita']])): ?><option value="<?= rend_h($donForm['autorizzazione_pubblicita']) ?>" selected><?= rend_h($donForm['autorizzazione_pubblicita']) ?> (valore esistente)</option><?php endif; ?><?php foreach(Rendicontazione::AUTORIZZAZIONI_PUBBLICITA as $k=>$label): ?><option value="<?= $k ?>" <?= $donForm['autorizzazione_pubblicita']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label><input type="checkbox" name="don_ringraziamento_inviato" value="1" <?= !empty($donForm['ringraziamento_inviato'])?'checked':'' ?>> Ringraziamento inviato</label>
<label>Data ringraziamento<input type="date" name="don_ringraziamento_data" class="form-control" value="<?= rend_h($donForm['ringraziamento_data']) ?>"></label>
<label>Giustificativo PDF/JPG/PNG max 10 MB<input type="file" name="don_allegato" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" class="form-control"></label>
<label class="rend-wide">Note<textarea name="don_note" rows="3" class="form-control"><?= rend_h($donForm['note']) ?></textarea></label>
<?php if(!empty($donForm['id'])): ?><label class="rend-correction-box">Motivo della correzione<?= $donationCorrectionRequired?' *':'' ?><textarea name="don_motivo_correzione" rows="2" maxlength="180" class="form-control"<?= $donationCorrectionRequired?' required':'' ?> placeholder="Es. importo trascritto male dal documento"><?= rend_h($donForm['motivo_correzione'] ?? '') ?></textarea><small><?= $donationCorrectionRequired?'Obbligatorio perché la donazione è consegnata/ricevuta.':'Facoltativo per promessa/in attesa.' ?><?= !empty($donForm['movimento_id'])?' Se cambi valore, data o donatore aggiorno anche il movimento di entrata collegato #'.(int)$donForm['movimento_id'].'.':'' ?></small></label><?php endif; ?>
<div class="rend-wide actions rend-modal-actions"><button class="btn rend-primary" type="submit"><?= !empty($donForm['id'])?'Salva modifiche':'Registra donazione' ?></button><button class="btn" type="button" data-close-modal>Annulla</button></div>
</form></dialog>

<div class="rend-subsection"><h3>Filtri donazioni</h3>
<form method="GET" class="rend-form rend-filter-form"><input type="hidden" name="anno" value="<?= $annoSelezionato ?>">
<label>Tipo<select name="don_tipo" class="form-control"><option value="">Tutti</option><?php foreach(Rendicontazione::DONAZIONE_TIPI as $k=>$label): ?><option value="<?= $k ?>" <?= $donFilters['tipo']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Stato<select name="don_stato" class="form-control"><option value="">Tutti</option><?php foreach(Rendicontazione::DONAZIONE_STATI as $k=>$label): ?><option value="<?= $k ?>" <?= $donFilters['stato']===$k?'selected':'' ?>><?= $label ?></option><?php endforeach; ?></select></label>
<label>Cerca<input name="don_cerca" class="form-control" value="<?= rend_h($donFilters['cerca']) ?>"></label>
<label class="rend-check"><input type="checkbox" name="don_archiviati" value="1" <?= $donFilters['archiviati']?'checked':'' ?>> Mostra archiviate</label>
<label>Donazioni per pagina<select name="don_per_pagina" class="form-control"><?php foreach([25,50,100] as $n): ?><option value="<?= $n ?>" <?= $donPerPage===$n?'selected':'' ?>><?= $n ?></option><?php endforeach; ?></select></label>
<div class="rend-filter-actions"><button class="btn rend-primary" type="submit">Filtra donazioni</button><a class="btn" href="rendicontazione.php?anno=<?= $annoSelezionato ?>#donazioni">Azzera</a>
</div>
</form></div>

<div class="rend-subsection"><h3>Donazioni registrate (<?= $donTotal ?>)</h3>
<p class="rend-chart-note">Visualizzate <?= $donTotal ? ($donOffset+1).'–'.($donOffset+count($donRows)) : '0' ?> di <?= $donTotal ?> · Pagina <?= $donPage ?> di <?= $donPages ?> · <?= $donPerPage ?> per pagina.</p>
<?php if($manager && $donTotal>5000): ?><div class="msg" style="background:#fef3c7"><strong>Avviso export:</strong> gli export donazioni includono al massimo le prime 5000 righe su <?= $donTotal ?>; restringi i filtri per esportare tutto.</div><?php endif; ?>
<div class="rend-table-wrap"><table class="rend-table"><thead><tr><th>Data</th><th>Donatore</th><th>Descrizione</th><th>Tipo / Stato</th><th>Valore €</th><th>Giustificativi</th><th>Azioni</th></tr></thead><tbody>
<?php if(!$donRows): ?><tr><td colspan="7">Nessuna donazione trovata per l’anno visualizzato.</td></tr><?php endif; ?>
<?php foreach($donRows as $r): ?><tr>
<td><?= ($r['data_ricezione']?:$r['data_promessa'])?date('d/m/Y',strtotime($r['data_ricezione']?:$r['data_promessa'])):'' ?><br><small>#<?= (int)$r['id'] ?> · <?= $r['ambito']==='evento'?rend_h($r['evento_nome']?:'Evento'):'Ordinario' ?></small></td>
<td><strong><?= rend_h($r['donatore_nome']) ?></strong><br><small><?= rend_h(Rendicontazione::DONATORE_TIPI[$r['donatore_tipo']]??$r['donatore_tipo']) ?><?= $r['referente']?' · '.rend_h($r['referente']):'' ?></small></td>
<td><strong><?= rend_h($r['descrizione']) ?></strong><br><small><?= $r['quantita']!==null?rend_h(rtrim(rtrim((string)$r['quantita'],'0'),'.').' '.($r['unita']??'')) : '' ?><?= $r['destinazione_uso']?' · Uso: '.rend_h($r['destinazione_uso']):'' ?><?= $r['tipo_documento']?' · '.rend_h($r['tipo_documento']):'' ?><?= $r['riferimento_documento']?' '.rend_h($r['riferimento_documento']):'' ?></small></td>
<td><?= rend_h(Rendicontazione::DONAZIONE_TIPI[$r['tipo']]??$r['tipo']) ?><br><span class="badge"><?= rend_h(Rendicontazione::DONAZIONE_STATI[$r['stato']]??$r['stato']) ?></span><?php if($r['movimento_id']): ?><br><small>Entrata #<?= (int)$r['movimento_id'] ?></small><?php endif; ?><?php if($r['archived_at']): ?><br><small>Archiviata</small><?php endif; ?></td>
<td class="rend-value-cell"><strong><?= Rendicontazione::money(Rendicontazione::donationValue($r)) ?></strong><br><?php if($r['valore_documentato']!==null): ?><span class="badge documentato">Documentato</span><?php elseif($r['valore_stimato']!==null): ?><span class="badge stimato">Stimato</span><?php else: ?><span class="badge da-valorizzare">Da valorizzare</span><?php endif; ?><?php if($r['valore_documentato']!==null && $r['valore_stimato']!==null): ?><br><small>Stimato: <?= Rendicontazione::money($r['valore_stimato']) ?></small><?php endif; ?></td>
<td><?php foreach($donAttachments[(int)$r['id']] ?? [] as $a): ?><div><a href="rendicontazione_allegato.php?tipo=donazione&id=<?= (int)$a['id'] ?>"><?= rend_h($a['nome_originale']) ?></a><?php if(Rendicontazione::canEditDonation($r)): ?> <form method="POST" style="display:inline" onsubmit="return confirm('Archiviare questo allegato? Il file resterà conservato in area privata, ma non sarà più scaricabile né incluso negli export. Per sostituirlo aggiungi prima il nuovo allegato, poi archivia questo.')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_allegato_archivia"><input type="hidden" name="allegato_id" value="<?= (int)$a['id'] ?>"><button class="btn" type="submit" title="Archivia allegato">Archivia allegato</button></form><?php endif; ?></div><?php endforeach; if(empty($donAttachments[(int)$r['id']])): ?><span style="color:#b91c1c">Mancante</span><?php endif; ?><br><small>Max 10 allegati attivi / 50 MB per donazione. Sostituzione: aggiungi il nuovo, poi archivia il vecchio.</small></td>
<td><div class="actions">
<?php if(Rendicontazione::canEditDonation($r)): ?><a class="btn rend-edit-btn" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&modifica_donazione=<?= (int)$r['id'] ?>#donazioni" aria-label="Modifica donazione <?= (int)$r['id'] ?>">✎ Modifica</a><?php endif; ?>
<?php if($manager && $r['tipo']==='denaro' && $r['stato']==='ricevuta' && empty($r['movimento_id']) && empty($r['archived_at'])): ?><form method="POST" onsubmit="return confirm('Registrare questa donazione come entrata nel budget? Potrà essere fatto una sola volta.')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_registra_entrata"><input type="hidden" name="don_id" value="<?= (int)$r['id'] ?>"><button class="btn rend-primary" type="submit">Registra entrata in rendicontazione</button></form><?php endif; ?>
<?php if(Rendicontazione::canArchiveDonation($r)): ?><form method="POST" onsubmit="return confirm('Archiviare questa donazione? Non verrà cancellata.')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_archivia"><input type="hidden" name="don_id" value="<?= (int)$r['id'] ?>"><input name="archive_reason" maxlength="255" placeholder="Motivo archiviazione"><button class="btn" type="submit">Archivia</button></form><?php endif; ?>
<?php if($manager && $r['archived_at']): ?><form method="POST" onsubmit="return confirm('Ripristinare questa donazione archiviata?')"><?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_ripristina"><input type="hidden" name="don_id" value="<?= (int)$r['id'] ?>"><button class="btn" type="submit">Ripristina</button></form><?php endif; ?>
<?php if(Rendicontazione::canEditDonation($r)): ?><form method="POST" enctype="multipart/form-data"><?= geem_csrf_field() ?><input type="hidden" name="action" value="donazione_allegato"><input type="hidden" name="don_id" value="<?= (int)$r['id'] ?>"><input type="file" name="don_allegato" required accept=".pdf,.jpg,.jpeg,.png"><button class="btn" type="submit">Aggiungi allegato</button></form><?php endif; ?>
</div></td></tr><?php endforeach; ?>
</tbody></table></div>
<p>Pagina <?= $donPage ?> di <?= $donPages ?>
<?php if($donPage>1): ?><a href="rendicontazione.php?<?= rend_h($donPageQuery) ?>&don_pagina=<?= $donPage-1 ?>#donazioni">Precedente</a><?php endif; ?>
<?php if($donPage<$donPages): ?><a href="rendicontazione.php?<?= rend_h($donPageQuery) ?>&don_pagina=<?= $donPage+1 ?>#donazioni">Successiva</a><?php endif; ?></p>
<?php if($manager): ?><div class="rend-export-row"><strong>Export donazioni</strong><a class="btn" href="rendicontazione.php?<?= rend_h($donQuery) ?>&export=donazioni_csv" download data-no-loading>Export donazioni CSV</a><a class="btn" href="rendicontazione.php?<?= rend_h($donQuery) ?>&export=donazioni_pdf" target="_blank" rel="noopener" data-no-loading>Anteprima donazioni PDF</a><a class="btn" href="rendicontazione.php?<?= rend_h($donQuery) ?>&export=donazioni_pdf&download=1" download data-no-loading>Scarica donazioni PDF</a></div><?php endif; ?></div></section>
<?php endif; ?>
<section class="rend-section" id="grafici-report" aria-labelledby="rend-grafici-title">
<div class="rend-section-head"><div><h2 id="rend-grafici-title"><span class="rend-section-number">4</span>Grafici e report <?= $annoSelezionato ?></h2><p>Prima i movimenti di denaro, poi il valore delle donazioni: sono due letture separate.</p></div></div>
<p class="rend-chart-note">Movimenti in stato approvata, pagata o rimborsata.<?= $manager ? '' : ($overviewOnly ? ' Tutti i grafici mostrano aggregati globali dell’Area, senza dettagli delle singole registrazioni o donazioni.' : ' Andamento, categorie e ambito mostrano le tue registrazioni; budget e residuo sono aggregati dell’Area.') ?> Beni e servizi donati restano a valore separato e non aumentano il budget contante.</p>
<?php if($manager): ?><div class="rend-report-row"><p><strong>Report triennale:</strong> confronto dell’anno visualizzato con i due anni precedenti, donazioni incluse.</p><a class="btn rend-primary" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&export=pdf_triennale" target="_blank" rel="noopener" data-no-loading>Anteprima Report PDF triennale</a> <a class="btn rend-primary" href="rendicontazione.php?anno=<?= $annoSelezionato ?>&export=pdf_triennale&download=1" download data-no-loading>Scarica Report PDF triennale</a></div><?php endif; ?>

<h3 class="rend-chart-group-title">Movimenti e budget</h3><div class="rend-charts">
<div class="rend-chart-card budget"><h3>Budget, speso e residuo</h3>
<?= rend_chart_hbars([
 ['label'=>'Budget','value'=>(float)$budget['importo'],'color'=>'#2563eb'],
 ['label'=>'Speso impegnato','value'=>(float)$budget['impegnato'],'color'=>'#e30613'],
 ['label'=>'Residuo','value'=>(float)$budget['residuo'],'color'=>(float)$budget['residuo'] < 0 ? '#991b1b' : '#15803d'],
], 'Nessun budget o movimento approvato da rappresentare.', max(0.0,(float)$budget['disponibile'])) ?>
<p class="rend-chart-note">Percentuali sul disponibile: budget + entrate approvate (<?= Rendicontazione::money($budget['disponibile']) ?>). Utilizzato <?= number_format($budget['percentuale'],1,',','.') ?>%.</p></div>

<div class="rend-chart-card wide"><h3>Andamento mensile approvato</h3>
<?= rend_chart_monthly($chartData['mensile']) ?></div>

<div class="rend-chart-card"><h3>Ordinario ed eventi</h3>
<?= rend_chart_donut((float)$chartData['ambito']['ordinario'], (float)$chartData['ambito']['evento']) ?></div>

<div class="rend-chart-card"><h3>Spese approvate per categoria</h3>
<?php $catItems=[]; $palette=['#e30613','#2563eb','#15803d','#f59e0b','#7c3aed','#0891b2','#db2777','#64748b','#65a30d']; foreach($chartData['categorie'] as $i=>$cat) $catItems[]=['label'=>$cat['categoria'],'value'=>$cat['totale'],'color'=>$palette[$i % count($palette)]]; ?>
<?= rend_chart_hbars($catItems, 'Nessuna spesa approvata per categoria in questo anno.', (float)$chartData['categorie_totale']) ?></div>

</div><h3 class="rend-chart-group-title donations">Donazioni: valore economico</h3><div class="rend-charts rend-charts-donations"><div class="rend-chart-card wide"><h3>Donazioni: valore economico, tipo e stato</h3>
<?php $donChart=$chartData['donazioni']; $donTipoTotale=(float)$donChart['denaro_ricevuto'] + (float)$donChart['beni_servizi_ricevuti']; $donStatoTotale=(float)$donChart['ricevute_valore'] + (float)$donChart['promesse_valore']; ?>
<p class="rend-chart-note"><strong>Valore totale donazioni ricevute: <?= Rendicontazione::money($donTipoTotale) ?></strong> (denaro + beni/servizi) · <strong>Valore totale promesse: <?= Rendicontazione::money($donChart['promesse_valore']) ?></strong></p>
<h4>Denaro e beni/servizi ricevuti</h4>
<?= rend_chart_hbars([
 ['label'=>'Denaro ricevuto','value'=>(float)$donChart['denaro_ricevuto'],'color'=>'#15803d'],
 ['label'=>'Beni ricevuti','value'=>(float)$donChart['beni_ricevuti'],'color'=>'#2563eb'],
 ['label'=>'Servizi ricevuti','value'=>(float)$donChart['servizi_ricevuti'],'color'=>'#7c3aed'],
 ['label'=>'Beni + servizi','value'=>(float)$donChart['beni_servizi_ricevuti'],'color'=>'#0891b2'],
], 'Nessuna donazione ricevuta da rappresentare in questo anno.', $donTipoTotale) ?>
<h4>Ricevute e promesse</h4>
<?= rend_chart_hbars([
 ['label'=>'Valore totale ricevute/consegnate (' . (int)$donChart['ricevute_numero'] . ')','value'=>(float)$donChart['ricevute_valore'],'color'=>'#991b1b'],
 ['label'=>'Valore totale promesse/in attesa (' . (int)$donChart['promesse_numero'] . ')','value'=>(float)$donChart['promesse_valore'],'color'=>'#64748b'],
], 'Nessuna donazione ricevuta o promessa da rappresentare in questo anno.', $donStatoTotale) ?>
</div>
</div>
</section>
</main>
<script>
(function(){
  var ambito=document.getElementById('rend-ambito');
  var wrap=document.getElementById('rend-evento-wrap');
  var evento=document.getElementById('rend-evento');
  if(!ambito||!wrap||!evento)return;
  function syncEvento(){
    var isEvento=ambito.value==='evento';
    wrap.hidden=!isEvento;
    evento.disabled=!isEvento;
    evento.required=isEvento;
    if(!isEvento)evento.value='';
  }
  ambito.addEventListener('change',syncEvento);
  syncEvento();
})();
</script>
<script>
(function(){
  var ambito=document.getElementById('don-ambito'), wrap=document.getElementById('don-evento-wrap'), evento=document.getElementById('don-evento');
  if(ambito&&wrap&&evento){
    function syncDonEvento(){var isEvento=ambito.value==='evento';wrap.hidden=!isEvento;evento.disabled=!isEvento;evento.required=isEvento;if(!isEvento)evento.value='';}
    ambito.addEventListener('change',syncDonEvento);syncDonEvento();
  }
  var tipo=document.getElementById('don-tipo'), metodoWrap=document.getElementById('don-metodo-wrap'), metodo=document.getElementById('don-metodo'), valoreHelp=document.getElementById('don-valore-help'), valoreStimatoWrap=document.getElementById('don-valore-stimato-wrap'), valoreStimato=document.getElementById('don-valore-stimato');
  if(tipo){
    function syncTipoDonazione(){
      var denaro=tipo.value==='denaro';
      if(metodoWrap&&metodo){metodoWrap.hidden=!denaro;metodo.disabled=!denaro;if(!denaro)metodo.value='';}
      if(valoreStimatoWrap&&valoreStimato){valoreStimatoWrap.hidden=denaro;valoreStimato.disabled=denaro;if(denaro)valoreStimato.value='';}
      if(valoreHelp){
        if(denaro)valoreHelp.innerHTML='<strong>Denaro:</strong> inserisci in <strong>Valore documentato / importo €</strong> la somma effettivamente ricevuta o promessa.';
        else if(tipo.value==='servizi')valoreHelp.innerHTML='<strong>Servizi:</strong> inserisci in <strong>Valore documentato / importo €</strong> il valore da fattura, preventivo o documento del donatore; se non hai un valore ufficiale, inserisci in <strong>Valore stimato di mercato €</strong> quanto costerebbe normalmente quel servizio.';
        else valoreHelp.innerHTML='<strong>Beni/materiale:</strong> inserisci in <strong>Valore documentato / importo €</strong> il valore indicato su DDT, fattura o documento del donatore; se non hai un valore ufficiale, inserisci in <strong>Valore stimato di mercato €</strong> quanto costerebbe normalmente quel materiale.';
      }
    }
    tipo.addEventListener('change',syncTipoDonazione);syncTipoDonazione();
  }
})();
</script>

<script>
(function(){
  var lastTrigger=null;
  function focusFirst(dialog){
    var target=dialog.querySelector('[data-autofocus]:not([disabled])') || dialog.querySelector('input:not([type="hidden"]):not([disabled]),select:not([disabled]),textarea:not([disabled])');
    if(target){try{target.focus({preventScroll:true});}catch(e){target.focus();}}
  }
  function openModal(dialog,trigger){
    if(!dialog)return;
    lastTrigger=trigger||document.activeElement;
    if(typeof dialog.showModal==='function'){if(!dialog.open)dialog.showModal();}
    else{dialog.setAttribute('open','');}
    focusFirst(dialog);
  }
  function closeModal(dialog){
    if(!dialog)return;
    if(typeof dialog.close==='function'&&dialog.open)dialog.close();
    else dialog.removeAttribute('open');
  }
  document.querySelectorAll('[data-open-modal]').forEach(function(trigger){
    trigger.addEventListener('click',function(event){
      if(trigger.dataset.openDirect!=='1')return; // con modifica/errore ricarica un form nuovo e riapre il popup
      event.preventDefault();
      openModal(document.getElementById(trigger.dataset.openModal),trigger);
    });
  });
  document.querySelectorAll('dialog.rend-modal').forEach(function(dialog){
    dialog.querySelectorAll('[data-close-modal]').forEach(function(button){
      button.addEventListener('click',function(){closeModal(dialog);});
    });
    dialog.addEventListener('click',function(event){
      if(event.target!==dialog)return;
      var rect=dialog.getBoundingClientRect();
      if(event.clientX<rect.left||event.clientX>rect.right||event.clientY<rect.top||event.clientY>rect.bottom)closeModal(dialog);
    });
    dialog.addEventListener('close',function(){
      if(lastTrigger&&document.contains(lastTrigger))lastTrigger.focus();
    });
    if(dialog.dataset.autoOpen==='1')openModal(dialog,null);
  });
  document.addEventListener('keydown',function(event){
    if(event.key!=='Escape')return;
    document.querySelectorAll('dialog.rend-modal[open]').forEach(function(dialog){
      if(typeof dialog.showModal!=='function')closeModal(dialog);
    });
  });
})();
</script>
</body></html>
