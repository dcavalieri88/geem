<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (!User::canUpdate()) {
    http_response_code(403);
    exit('Accesso negato: reportistica riservata a responsabili e amministratori.');
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId() ?? 1;
$activeTenantName = Tenant::getCurrentName();

$eventColumns = [];
try {
    $stmtCols = $pdo->query("SHOW COLUMNS FROM events");
    while ($row = $stmtCols->fetch(PDO::FETCH_ASSOC)) {
        $eventColumns[] = $row['Field'];
    }
} catch (\Exception $e) {}

$titleCol = 'id';
if (in_array('titolo', $eventColumns)) {
    $titleCol = 'titolo';
} elseif (in_array('nome', $eventColumns)) {
    $titleCol = 'nome';
} elseif (in_array('descrizione', $eventColumns)) {
    $titleCol = 'descrizione';
}

if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
    $stEvList = $pdo->prepare("SELECT id, $titleCol as titolo, inizio, fine FROM events WHERE comitato_id = ? AND archived_at IS NULL ORDER BY inizio DESC");
    $stEvList->execute([$activeTenantId]);
    $eventsList = $stEvList->fetchAll(PDO::FETCH_ASSOC);
} else {
    $eventsList = $pdo->query("SELECT id, $titleCol as titolo, inizio, fine FROM events WHERE archived_at IS NULL ORDER BY inizio DESC")->fetchAll(PDO::FETCH_ASSOC);
}

$selectedEventId = $_GET['event_id'] ?? 'all';
$tab = $_GET['tab'] ?? 'pasti';
$isExportPdf = isset($_GET['export']) && $_GET['export'] === 'pdf';
if ($isExportPdf) { User::audit('reportistica_export_pdf', 'reportistica', $_GET['event_id'] ?? null); }

$eventFilterSql = "";
$params = [];

if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
    $eventFilterSql .= " AND e.comitato_id = ?";
    $params[] = $activeTenantId;
}

if ($selectedEventId !== 'all') {
    $eventFilterSql .= " AND m.event_id = ?";
    $params[] = (int)$selectedEventId;
}

$sqlDetails = "
    SELECT 
        m.*, 
        v.id as vol_id,
        v.nome, 
        v.cognome, 
        v.specializzazione,
        e.$titleCol as event_titolo,
        sq.nome_squadra,
        sq.codice_squadra,
        ev.intolleranze
    FROM event_vol_meals m
    JOIN volunteers v ON m.volunteer_id = v.id
    JOIN events e ON m.event_id = e.id
    LEFT JOIN event_volunteers ev ON ev.event_id = m.event_id AND ev.volunteer_id = m.volunteer_id
    LEFT JOIN event_squad_members sm ON sm.volunteer_id = v.id
    LEFT JOIN event_squads sq ON sm.event_squad_id = sq.id AND sq.event_id = m.event_id
    WHERE 1=1 $eventFilterSql
    ORDER BY v.cognome ASC, m.day_date ASC
";

$stmt = $pdo->prepare($sqlDetails);
$stmt->execute($params);
$records = $stmt->fetchAll(PDO::FETCH_ASSOC);

$structuredData = [];
$totaliGrandi = ['breakfast' => 0, 'lunch' => 0, 'dinner' => 0, 'overnight' => 0, 'benefici_legge' => 0];

foreach ($records as $row) {
    $key = $row['event_id'] . '_' . $row['vol_id'];
    if (!isset($structuredData[$key])) {
        $structuredData[$key] = [
            'event_titolo' => $row['event_titolo'],
            'nome' => $row['nome'],
            'cognome' => $row['cognome'],
            'specializzazione' => $row['specializzazione'],
            'nome_squadra' => $row['nome_squadra'] ?? 'Nessuna',
            'intolleranze' => $row['intolleranze'] ?? '',
            'totali' => ['breakfast' => 0, 'lunch' => 0, 'dinner' => 0, 'overnight' => 0, 'benefici_legge' => 0],
            'giornate' => []
        ];
    }
    
    $b = (int)$row['breakfast'];
    $l = (int)$row['lunch'];
    $d = (int)$row['dinner'];
    $o = (int)$row['overnight'];
    $bl = (int)$row['benefici_legge'];

    $structuredData[$key]['totali']['breakfast'] += $b;
    $structuredData[$key]['totali']['lunch'] += $l;
    $structuredData[$key]['totali']['dinner'] += $d;
    $structuredData[$key]['totali']['overnight'] += $o;
    $structuredData[$key]['totali']['benefici_legge'] += $bl;

    $totaliGrandi['breakfast'] += $b;
    $totaliGrandi['lunch'] += $l;
    $totaliGrandi['dinner'] += $d;
    $totaliGrandi['overnight'] += $o;
    $totaliGrandi['benefici_legge'] += $bl;

    $structuredData[$key]['giornate'][] = [
        'data' => $row['day_date'],
        'breakfast' => $b,
        'lunch' => $l,
        'dinner' => $d,
        'overnight' => $o,
        'benefici_legge' => $bl
    ];
}

$intolParams = [];
$intolFilterSql = "";

if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
    $intolFilterSql .= " AND e.comitato_id = ?";
    $intolParams[] = $activeTenantId;
}

if ($selectedEventId !== 'all') {
    $intolFilterSql .= " AND ev.event_id = ?";
    $intolParams[] = (int)$selectedEventId;
}

$sqlIntol = "
    SELECT DISTINCT 
        v.nome, 
        v.cognome, 
        ev.intolleranze,
        e.$titleCol as event_titolo,
        sq.nome_squadra
    FROM event_volunteers ev
    JOIN volunteers v ON ev.volunteer_id = v.id
    JOIN events e ON ev.event_id = e.id
    LEFT JOIN event_squad_members sm ON sm.volunteer_id = v.id
    LEFT JOIN event_squads sq ON sm.event_squad_id = sq.id AND sq.event_id = ev.event_id
    WHERE 1=1 $intolFilterSql
    AND ev.intolleranze IS NOT NULL 
    AND TRIM(ev.intolleranze) <> ''
";
$stmtInt = $pdo->prepare($sqlIntol);
$stmtInt->execute($intolParams);
$intolleranzeList = $stmtInt->fetchAll(PDO::FETCH_ASSOC);

if ($isExportPdf) {
    if (ob_get_length()) {
        @ob_end_clean();
    }
    ob_start();

    require_once __DIR__ . '/classes/GeemPdf.php';

    $pdf = new GeemPdf('P', 'Report Operativo', [
        'titolo_intestazione' => 'Reportistica Operativa Dettagliata',
        'margine_inferiore' => 18,
    ]);

    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 8.5);

    $html = '';
    foreach ($structuredData as $data) {
        if ($tab === 'pernotti' && $data['totali']['overnight'] == 0) continue;
        if ($tab === 'benefici' && $data['totali']['benefici_legge'] == 0) continue;

        $html .= '<div style="border: 1px solid #d2d2d7; padding: 6px; margin-bottom: 8px; background-color: #fafafa;">';
        $html .= '<strong>' . htmlspecialchars($data['cognome'] . ' ' . $data['nome']) . '</strong> &nbsp;|&nbsp; Qualifica: <strong>' . htmlspecialchars($data['specializzazione']) . '</strong> &nbsp;|&nbsp; Evento: <strong>' . htmlspecialchars($data['event_titolo']) . '</strong>';
        if (!empty(trim($data['intolleranze']))) {
            $html .= ' &nbsp;|&nbsp; <span style="color: #991b1b;">[ATTENZIONE] ' . htmlspecialchars($data['intolleranze']) . '</span>';
        }
        $html .= '<br><table border="1" cellpadding="4" style="border-collapse: collapse; width: 100%; margin-top: 5px; background-color: white;">';
        
        if ($tab === 'pasti') {
            $html .= '<tr style="background-color: #f5f5f7; font-weight: bold;">';
            $html .= '<th style="width: 25%; text-align: center;">Data Giornata</th>';
            $html .= '<th style="width: 25%; text-align: center;">Colazione</th>';
            $html .= '<th style="width: 25%; text-align: center;">Pranzo</th>';
            $html .= '<th style="width: 25%; text-align: center;">Cena</th>';
            $html .= '</tr>';
        } elseif ($tab === 'pernotti') {
            $html .= '<tr style="background-color: #f5f5f7; font-weight: bold;">';
            $html .= '<th style="width: 35%; text-align: center;">Data Giornata</th>';
            $html .= '<th style="width: 65%; text-align: center;">Pernotto al Campo</th>';
            $html .= '</tr>';
        } elseif ($tab === 'benefici') {
            $html .= '<tr style="background-color: #f5f5f7; font-weight: bold;">';
            $html .= '<th style="width: 35%; text-align: center;">Data Giornata</th>';
            $html .= '<th style="width: 65%; text-align: center;">Permesso / Beneficio</th>';
            $html .= '</tr>';
        }

        foreach ($data['giornate'] as $g) {
            if ($tab === 'pernotti' && $g['overnight'] == 0) continue;
            if ($tab === 'benefici' && $g['benefici_legge'] == 0) continue;

            if ($tab === 'pasti') {
                $html .= '<tr>';
                $html .= '<td style="width: 25%; text-align: center;">' . date('d/m/Y', strtotime($g['data'])) . '</td>';
                $html .= '<td style="width: 25%; text-align: center;">' . ($g['breakfast'] ? 'SI' : '—') . '</td>';
                $html .= '<td style="width: 25%; text-align: center;">' . ($g['lunch'] ? 'SI' : '—') . '</td>';
                $html .= '<td style="width: 25%; text-align: center;">' . ($g['dinner'] ? 'SI' : '—') . '</td>';
                $html .= '</tr>';
            } elseif ($tab === 'pernotti') {
                $html .= '<tr>';
                $html .= '<td style="width: 35%; text-align: center;">' . date('d/m/Y', strtotime($g['data'])) . '</td>';
                $html .= '<td style="width: 65%; text-align: center;">' . ($g['overnight'] ? 'SI' : '—') . '</td>';
                $html .= '</tr>';
            } elseif ($tab === 'benefici') {
                $html .= '<tr>';
                $html .= '<td style="width: 35%; text-align: center;">' . date('d/m/Y', strtotime($g['data'])) . '</td>';
                $html .= '<td style="width: 65%; text-align: center;">' . ($g['benefici_legge'] ? 'Richiesto' : '—') . '</td>';
                $html .= '</tr>';
            }
        }
        $html .= '</table>';
        $html .= '</div>';
    }

    $pdf->writeHTML($html, true, false, true, false, '');
    @ob_end_clean();
    $pdf->Output('report_operativo_' . date('Ymd_His') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
    exit;
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reportistica Operativa Dettagliata • GEEM Hub</title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root {
            --geem-red: #E30613;
            --geem-dark: #b2040f;
            --bg-base: #f5f5f7;
            --card-bg: #ffffff;
            --text-main: #1d1d1f;
            --text-muted: #64748b;
            --border-color: #d2d2d7;
        }

        

        

        

        

        

        

        .filter-box { 
            background: var(--card-bg); 
            padding: 20px 25px; 
            border-radius: 16px; 
            border: 1px solid var(--border-color); 
            margin-bottom: 25px; 
            display: flex; 
            align-items: center; 
            justify-content: space-between; 
            gap: 15px; 
            flex-wrap: wrap; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
        }

        .form-control { 
            padding: 10px 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 8px; 
            font-size: 0.95rem; 
            background: #fafafa; 
        }

        
        
        .btn-pdf { 
            background: #166534; 
            color: white; 
            padding: 10px 18px; 
            border-radius: 8px; 
            text-decoration: none; 
            font-weight: 600; 
            font-size: 0.9rem; 
            display: inline-block; 
            border: none; 
            cursor: pointer; 
            transition: background 0.2s; 
        }

        .btn-pdf:hover { background: #14532d; }
        
        .nav-tabs { 
            display: flex; 
            gap: 10px; 
            margin-bottom: 25px; 
            border-bottom: 2px solid var(--border-color); 
            padding-bottom: 12px; 
        }

        .tab-btn { 
            background: #e5e5ea; 
            color: #3a3a3c; 
            padding: 10px 18px; 
            border-radius: 8px; 
            text-decoration: none; 
            font-weight: 600; 
            font-size: 0.9rem; 
            transition: background 0.2s, color 0.2s; 
        }

        .tab-btn.active { background: var(--geem-red); color: white; }
        
        .metrics-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); 
            gap: 20px; 
            margin-bottom: 30px; 
        }

        .metric-card { 
            background: var(--card-bg); 
            border: 1px solid var(--border-color); 
            padding: 22px; 
            border-radius: 16px; 
            text-align: center; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
        }

        .metric-card h3 { 
            margin: 0 0 8px 0; 
            font-size: 0.8rem; 
            color: var(--text-muted); 
            text-transform: uppercase; 
            font-weight: 700; 
            letter-spacing: 0.5px; 
        }

        .metric-card .value { font-size: 1.8rem; font-weight: 700; color: var(--text-main); }
        
        .alert-box { 
            background: #fef2f2; 
            border: 1px solid #fecaca; 
            color: #991b1b; 
            padding: 20px; 
            border-radius: 16px; 
            margin-bottom: 25px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
        }
        
        .vol-card { 
            background: var(--card-bg); 
            border: 1px solid var(--border-color); 
            border-radius: 16px; 
            margin-bottom: 20px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            overflow: hidden; 
        }

        .vol-header { 
            background: #fafafa; 
            padding: 18px 22px; 
            border-bottom: 1px solid #eaeaea; 
            display: flex; 
            justify-content: space-between; 
            align-items: center; 
            flex-wrap: wrap; 
            gap: 10px; 
        }

        .vol-body { padding: 20px; overflow-x: auto; }
        .badge { background: #0284c7; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        .intol-tag { background: #fee2e2; color: #991b1b; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; margin-left: 10px; display: inline-block; }
        
        .daily-table { width: 100%; border-collapse: collapse; margin-top: 10px; font-size: 0.88rem; }
        .daily-table th, .daily-table td { padding: 10px 14px; text-align: center; border-bottom: 1px solid #eaeaea; }
        .daily-table th { background: #fafafa; color: var(--text-main); text-transform: uppercase; font-size: 0.72rem; font-weight: 600; letter-spacing: 0.5px; }
        .daily-table td:first-child { text-align: left; font-weight: 600; }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Reportistica Analitica per Operatore</h1>
            <p class="subtitle">Dettaglio puntuale giornaliero e totali consolidati.</p>
        </div>

        <form method="GET" class="filter-box">
            <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
            <div style="display: flex; align-items: center; gap: 12px; flex-wrap: wrap;">
                <label for="event_id" style="font-weight: 600; font-size: 0.82rem; color: var(--text-muted); text-transform: uppercase;">Filtra per Evento:</label>
                <select name="event_id" id="event_id" class="form-control" onchange="this.form.submit()">
                    <option value="all" <?= $selectedEventId === 'all' ? 'selected' : '' ?>>Tutti gli Eventi (Globale)</option>
                    <?php foreach ($eventsList as $ev): ?>
                        <option value="<?= $ev['id'] ?>" <?= $selectedEventId == $ev['id'] ? 'selected' : '' ?>>
                            <?= htmlspecialchars($ev['titolo']) ?> (<?= date('d/m/Y', strtotime($ev['inizio'])) ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <a href="reportistica.php?event_id=<?= htmlspecialchars($selectedEventId) ?>&tab=<?= htmlspecialchars($tab) ?>&export=pdf" target="_blank" rel="noopener" data-no-loading class="btn-pdf">Anteprima Report PDF</a> <a href="reportistica.php?event_id=<?= htmlspecialchars($selectedEventId) ?>&tab=<?= htmlspecialchars($tab) ?>&export=pdf&download=1" download data-no-loading class="btn-pdf">Scarica Report PDF</a>
            </div>
        </form>

        <div class="metrics-grid">
            <div class="metric-card">
                <h3>Totale Colazioni</h3>
                <div class="value"><?= $totaliGrandi['breakfast'] ?></div>
            </div>
            <div class="metric-card">
                <h3>Totale Pranzi</h3>
                <div class="value"><?= $totaliGrandi['lunch'] ?></div>
            </div>
            <div class="metric-card">
                <h3>Totale Cene</h3>
                <div class="value"><?= $totaliGrandi['dinner'] ?></div>
            </div>
            <div class="metric-card">
                <h3>Totale Pernotti</h3>
                <div class="value"><?= $totaliGrandi['overnight'] ?></div>
            </div>
            <div class="metric-card">
                <h3>Benefici di Legge</h3>
                <div class="value"><?= $totaliGrandi['benefici_legge'] ?></div>
            </div>
        </div>

        <?php if (!empty($intolleranzeList)): ?>
        <div class="alert-box">
            <h3 style="margin:0 0 10px 0; font-size: 1.05rem; font-weight: 700;">&#9888;&#65039; Segnalazione Intolleranze e Allergeni Registrati</h3>
            <ul style="margin:0; padding-left:20px; font-size:0.9rem; line-height: 1.5;">
                <?php foreach ($intolleranzeList as $il): ?>
                    <li><strong><?= htmlspecialchars($il['cognome'] . ' ' . $il['nome']) ?></strong> [<?= htmlspecialchars($il['event_titolo']) ?>] (<?= htmlspecialchars($il['nome_squadra'] ?? 'Nessuna Squadra') ?>): <strong><?= htmlspecialchars($il['intolleranze']) ?></strong></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div class="nav-tabs">
            <a href="reportistica.php?event_id=<?= htmlspecialchars($selectedEventId) ?>&tab=pasti" class="tab-btn <?= $tab === 'pasti' ? 'active' : '' ?>">Riepilogo Pasti</a>
            <a href="reportistica.php?event_id=<?= htmlspecialchars($selectedEventId) ?>&tab=pernotti" class="tab-btn <?= $tab === 'pernotti' ? 'active' : '' ?>">Riepilogo Pernotti</a>
            <a href="reportistica.php?event_id=<?= htmlspecialchars($selectedEventId) ?>&tab=benefici" class="tab-btn <?= $tab === 'benefici' ? 'active' : '' ?>">Benefici di Legge</a>
        </div>

        <?php if (empty($structuredData)): ?>
            <p style="text-align:center; color:var(--text-muted); padding:40px; background: var(--card-bg); border-radius: 16px; border: 1px solid var(--border-color);">Nessun dato registrato per i criteri selezionati.</p>
        <?php else: ?>
            <?php foreach ($structuredData as $data): 
                if ($tab === 'pernotti' && $data['totali']['overnight'] == 0) continue;
                if ($tab === 'benefici' && $data['totali']['benefici_legge'] == 0) continue;
            ?>
                <div class="vol-card">
                    <div class="vol-header">
                        <div>
                            <strong style="font-size: 1.05rem; color: var(--text-main);"><?= htmlspecialchars($data['cognome'] . ' ' . $data['nome']) ?></strong>
                            <span class="badge" style="margin-left: 10px;"><?= htmlspecialchars($data['specializzazione']) ?></span>
                            <span style="font-size: 0.85rem; color: var(--text-muted); margin-left: 10px;">Evento: <strong><?= htmlspecialchars($data['event_titolo']) ?></strong></span>
                            <?php if (!empty(trim($data['intolleranze']))): ?>
                                <span class="intol-tag">&#9888;&#65039; <?= htmlspecialchars($data['intolleranze']) ?></span>
                            <?php endif; ?>
                        </div>
                        <div style="font-size: 0.88rem; color: var(--text-main);">
                            Squadra: <strong><?= htmlspecialchars($data['nome_squadra']) ?></strong>
                        </div>
                    </div>
                    <div class="vol-body">
                        <table class="daily-table">
                            <thead>
                                <tr>
                                    <th>Data Giornata</th>
                                    <?php if ($tab === 'pasti'): ?>
                                        <th>Colazione</th>
                                        <th>Pranzo</th>
                                        <th>Cena</th>
                                    <?php elseif ($tab === 'pernotti'): ?>
                                        <th>Pernotto al Campo</th>
                                    <?php elseif ($tab === 'benefici'): ?>
                                        <th>Permesso / Beneficio</th>
                                    <?php endif; ?>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($data['giornate'] as $g): 
                                    if ($tab === 'pernotti' && $g['overnight'] == 0) continue;
                                    if ($tab === 'benefici' && $g['benefici_legge'] == 0) continue;
                                ?>
                                <tr>
                                    <td><?= date('d/m/Y', strtotime($g['data'])) ?></td>
                                    <?php if ($tab === 'pasti'): ?>
                                        <td><?= $g['breakfast'] ? '&#9989;' : '—' ?></td>
                                        <td><?= $g['lunch'] ? '&#9989;' : '—' ?></td>
                                        <td><?= $g['dinner'] ? '&#9989;' : '—' ?></td>
                                    <?php elseif ($tab === 'pernotti'): ?>
                                        <td><?= $g['overnight'] ? '&#9989;' : '—' ?></td>
                                    <?php elseif ($tab === 'benefici'): ?>
                                        <td><?= $g['benefici_legge'] ? 'Richiesto' : '—' ?></td>
                                    <?php endif; ?>
                                </tr>
                                <?php endforeach; ?>
                                <tr style="background: #fafafa; font-weight: bold;">
                                    <td class="u-text-right">Riepilogo Totale:</td>
                                    <?php if ($tab === 'pasti'): ?>
                                        <td class="u-text-geem"><?= $data['totali']['breakfast'] ?></td>
                                        <td class="u-text-geem"><?= $data['totali']['lunch'] ?></td>
                                        <td class="u-text-geem"><?= $data['totali']['dinner'] ?></td>
                                    <?php elseif ($tab === 'pernotti'): ?>
                                        <td class="u-text-geem"><?= $data['totali']['overnight'] ?></td>
                                    <?php elseif ($tab === 'benefici'): ?>
                                        <td class="u-text-geem"><?= $data['totali']['benefici_legge'] ?></td>
                                    <?php endif; ?>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>
</body>
</html>
