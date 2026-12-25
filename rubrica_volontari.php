<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/UploadSecurity.php';
require_once __DIR__ . '/classes/BeneficiLegge.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (isset($_GET['action']) && in_array($_GET['action'], ['export_csv', 'export_pdf'], true) && !User::canUpdate()) {
    http_response_code(403);
    exit('Accesso negato: esportazione riservata a responsabili e amministratori.');
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId() ?? 1;
$activeTenantName = Tenant::getCurrentName();
$message = '';
$error = '';

$isVolunteer = User::isVolunteer();
$canModify = !$isVolunteer && User::canUpdate();
$canCreate = !$isVolunteer && User::canCreate();

// Dati lavoro per i benefici di legge: visibili e salvabili solo dai manager.
$isManagerBenefici = User::isManager();
$tipiLavoratore = array_merge(['' => 'Non indicato'], BeneficiLegge::TIPI_LAVORATORE);
$beneficiDaPost = function () use ($isManagerBenefici, $tipiLavoratore): ?array {
    // Per gli altri ruoli i campi lavoro non vengono mai salvati, anche se
    // inviati nel POST. Se la sezione non e' stata inviata ritorna null:
    // in modifica i valori gia' presenti restano invariati.
    if (!$isManagerBenefici || !isset($_POST['tipo_lavoratore'])) {
        return null;
    }
    $tipo = trim((string)$_POST['tipo_lavoratore']);
    if (!array_key_exists($tipo, $tipiLavoratore)) {
        $tipo = '';
    }
    $valori = ['tipo_lavoratore' => $tipo !== '' ? $tipo : null];
    foreach (['datore_denominazione' => 255, 'datore_recapito' => 255, 'datore_pec' => 255, 'partita_iva' => 20] as $campo => $max) {
        $v = trim((string)($_POST[$campo] ?? ''));
        $v = function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
        $valori[$campo] = $v !== '' ? $v : null;
    }
    return $valori;
};

$tipiSpecializzazioni = [
    'Generico', 'OPSA', 'SMTS', 'USPS', 'UC', 'CBRN', 'TLC', 'SAPR', 'RFL',
    'OPERAZIONI', 'RISTORAZIONE', 'IDRAULICI', 'ELETTRICISTI', 'MEDICO',
    'INFERMIERE', 'SANITARI', 'SEGRETERIA', 'ALTRO'
];

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    User::audit('volunteers_export_csv', 'volunteers');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=rubrica_volontari_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Nome', 'Cognome', 'Data Nascita', 'Codice Fiscale', 'Telefono', 'Email', 'Specializzazione', 'Comitato', 'Patente', 'Matricola']);
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stCsv = $pdo->prepare("SELECT nome, cognome, data_nascita, codice_fiscale, telefono, email, specializzazione, comitato, patente, matricola FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome, nome");
        $stCsv->execute([$activeTenantId]);
        $vols = $stCsv->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $vols = $pdo->query("SELECT nome, cognome, data_nascita, codice_fiscale, telefono, email, specializzazione, comitato, patente, matricola FROM volunteers WHERE archived_at IS NULL ORDER BY cognome, nome")->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($vols as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_pdf') {
    User::audit('volunteers_export_pdf', 'volunteers');
    if (ob_get_length()) {
        ob_clean();
    }

    require_once __DIR__ . '/classes/GeemPdf.php';

    $pdf = new GeemPdf('P', 'Rubrica Volontari', ['margine_superiore' => 55]);
    $pdf->setIntestazioneTabella(['Nominativo', 'Qualifica', 'Comitato', 'Patente', 'Contatti', 'Matricola'], [45, 25, 40, 16, 35, 29], 8.5);

    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 8.5);

    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stPdf = $pdo->prepare("SELECT * FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome, nome");
        $stPdf->execute([$activeTenantId]);
        $vols = $stPdf->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $vols = $pdo->query("SELECT * FROM volunteers WHERE archived_at IS NULL ORDER BY cognome, nome")->fetchAll(PDO::FETCH_ASSOC);
    }

    $w = [45, 25, 40, 16, 35, 29];
    $rowH = 8; 

    if (!empty($vols)) {
        foreach ($vols as $v) {
            $patenteVal = trim($v['patente'] ?? '');
            $hasPatente = ($patenteVal !== '' && $patenteVal !== '-' && $patenteVal !== '—') ? $patenteVal : '';

            $pdf->SetX(10);
            $pdf->SetDrawColor(150, 150, 150);
            $pdf->SetLineWidth(0.3);
            
            $pdf->Cell($w[0], $rowH, $v['cognome'] . ' ' . $v['nome'], 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[1], $rowH, $v['specializzazione'] ?: 'Generico', 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[2], $rowH, $v['comitato'] ?: '-', 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[3], $rowH, $hasPatente, 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[4], $rowH, trim($v['telefono']), 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[5], $rowH, $v['matricola'] ?? '', 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Ln();
        }
    } else {
        $pdf->SetX(10);
        $pdf->Cell(array_sum($w), 8, 'Nessun volontario trovato', 1, 1, 'C');
    }

    $pdf->Output('rubrica_volontari_' . date('Y-m-d') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
    exit;
}

$action = $_GET['action'] ?? 'index';
$editId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

// Colonne lavoro su volunteers (e tabelle benefici): create se assenti.
BeneficiLegge::ensureTables($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isVolunteer) {
        $error = "Accesso negato: il tuo profilo è in sola lettura.";
    } else {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'crea' || $postAction === 'import_csv') {
            if (!$canCreate) {
                $error = "Non hai i permessi necessari per inserire o importare volontari nell'anagrafica.";
            } else {
                if ($postAction === 'crea') {
                    $nome = trim($_POST['nome'] ?? '');
                    $cognome = trim($_POST['cognome'] ?? '');
                    $dataNascita = trim($_POST['data_nascita'] ?? '');
                    $codiceFiscale = trim($_POST['codice_fiscale'] ?? '');
                    $telefono = trim($_POST['telefono'] ?? '');
                    $email = trim($_POST['email'] ?? '');
                    $specializzazione = trim($_POST['specializzazione'] ?? 'Generico');
                    $comitato = trim($_POST['comitato'] ?? '') ?: $activeTenantName;
                    $patente = trim($_POST['patente'] ?? '');
                    $matricola = trim($_POST['matricola'] ?? '');

                    if ($nome !== '' && $cognome !== '') {
                        $volCols = ['nome', 'cognome', 'data_nascita', 'codice_fiscale', 'telefono', 'email', 'specializzazione', 'comitato', 'patente', 'matricola'];
                        $volVals = [$nome, $cognome, $dataNascita, $codiceFiscale, $telefono, $email, $specializzazione, $comitato, $patente, $matricola];
                        $beneficiValori = $beneficiDaPost();
                        if ($beneficiValori !== null) {
                            foreach ($beneficiValori as $campo => $valore) {
                                $volCols[] = $campo;
                                $volVals[] = $valore;
                            }
                        }
                        $volCols[] = 'comitato_id';
                        $volVals[] = $activeTenantId;
                        $stmt = $pdo->prepare('INSERT INTO volunteers (' . implode(', ', $volCols) . ') VALUES (' . implode(', ', array_fill(0, count($volCols), '?')) . ')');
                        $stmt->execute($volVals);
                        $message = "Volontario aggiunto con successo.";
                    } else {
                        $error = "I campi Nome e Cognome sono obbligatori.";
                    }
                } elseif ($postAction === 'import_csv') {
                    $csvUpload=null; try { $csvQuarantine=UploadSecurity::quarantine($_FILES['csv_file'] ?? [], UploadSecurity::defaultQuarantineDir(), 5*1024*1024, ['csv']); $csvUpload=UploadSecurity::validate($csvQuarantine,['csv']); User::audit('upload_accettato','import_csv',null,'CSV validato sha256='.$csvUpload['sha256']); } catch (Throwable $e) { if(isset($csvQuarantine)) UploadSecurity::cleanup([$csvQuarantine]); User::audit('upload_rifiutato','import_csv',null,$e->getMessage()); $error=$e->getMessage(); } if ($csvUpload) {
                        $fileTmpPath = $csvUpload['path'];
                        if (($handle = fopen($fileTmpPath, 'r')) !== FALSE) {
                            fgetcsv($handle, 1000, ",");
                            $stmt = $pdo->prepare("INSERT INTO volunteers (nome, cognome, data_nascita, codice_fiscale, telefono, email, specializzazione, comitato, patente, matricola, comitato_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            $count = 0;
                            while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                                if (count($data) >= 2 && !empty($data[0]) && !empty($data[1])) {
                                    $stmt->execute([
                                        trim($data[0]), trim($data[1]), trim($data[2] ?? ''), trim($data[3] ?? ''), 
                                        trim($data[4] ?? ''), trim($data[5] ?? ''), trim($data[6] ?? 'Generico'), 
                                        trim($data[7] ?? '') ?: $activeTenantName, trim($data[8] ?? ''), trim($data[9] ?? ''),
                                        $activeTenantId
                                    ]);
                                    $count++;
                                }
                            }
                            fclose($handle); UploadSecurity::cleanup([$csvQuarantine]);
                            $message = "Importati $count volontari con successo.";
                        } else {
                            UploadSecurity::cleanup([$csvQuarantine]); $error = "Impossibile leggere il file CSV.";
                        }
                    } else {
                        $error = "Seleziona un file CSV valido.";
                    }
                }
            }
        } elseif ($postAction === 'modifica' || $postAction === 'archivia' || $postAction === 'ripristina') {
            if (!$canModify) {
                $error = "Non hai i permessi necessari per modificare o archiviare i volontari.";
            } else {
                if ($postAction === 'modifica') {
                    $id = (int)($_POST['id'] ?? 0);
                    $nome = trim($_POST['nome'] ?? '');
                    $cognome = trim($_POST['cognome'] ?? '');
                    $dataNascita = trim($_POST['data_nascita'] ?? '');
                    $codiceFiscale = trim($_POST['codice_fiscale'] ?? '');
                    $telefono = trim($_POST['telefono'] ?? '');
                    $email = trim($_POST['email'] ?? '');
                    $specializzazione = trim($_POST['specializzazione'] ?? 'Generico');
                    $comitato = trim($_POST['comitato'] ?? '');
                    $patente = trim($_POST['patente'] ?? '');
                    $matricola = trim($_POST['matricola'] ?? '');

                    if ($id > 0 && $nome !== '' && $cognome !== '') {
                        $volSets = ['nome = ?', 'cognome = ?', 'data_nascita = ?', 'codice_fiscale = ?', 'telefono = ?', 'email = ?', 'specializzazione = ?', 'comitato = ?', 'patente = ?', 'matricola = ?'];
                        $volVals = [$nome, $cognome, $dataNascita, $codiceFiscale, $telefono, $email, $specializzazione, $comitato, $patente, $matricola];
                        $beneficiValori = $beneficiDaPost();
                        if ($beneficiValori !== null) {
                            foreach ($beneficiValori as $campo => $valore) {
                                $volSets[] = $campo . ' = ?';
                                $volVals[] = $valore;
                            }
                        }
                        $volVals[] = $id;
                        $volVals[] = $activeTenantId;
                        $stmt = $pdo->prepare('UPDATE volunteers SET ' . implode(', ', $volSets) . ' WHERE id = ? AND comitato_id = ?');
                        $stmt->execute($volVals);
                        $message = "Volontario aggiornato con successo.";
                        header('Location: rubrica_volontari.php');
                        exit;
                    }
                } elseif ($postAction === 'archivia') {
                    $id = (int)($_POST['id'] ?? 0);
                    if ($id > 0) {
                        $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM event_volunteers ev JOIN events e ON ev.event_id = e.id WHERE ev.volunteer_id = ? AND e.archived_at IS NULL AND (e.fine >= CURDATE() OR e.fine IS NULL)");
                        $checkStmt->execute([$id]);
                        $assocCount = $checkStmt->fetchColumn();

                        if ($assocCount > 0) {
                            $error = "Impossibile archiviare il volontario: risulta associato a uno o più eventi operativi in corso.";
                        } else {
                            Archive::archive('volunteers', $id, trim($_POST['archive_reason'] ?? ''));
                            $message = "Volontario archiviato. Puoi ripristinarlo da Mostra archiviati.";
                        }
                    }
                } elseif ($postAction === 'ripristina') {
                    $id = (int)($_POST['id'] ?? 0);
                    if ($id > 0 && Archive::restore('volunteers', $id)) {
                        $message = "Volontario ripristinato con successo.";
                    }
                }
            }
        }
    }
}

$showArchived = $canModify && isset($_GET['archiviati']);
$editRow = null;
if ($action === 'edit' && $editId > 0 && $canModify) {
    // Stesso ambito tenant dell'elenco: niente dati di altri comitati,
    // compresi i dati lavoro per i benefici di legge.
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $st = $pdo->prepare("SELECT * FROM volunteers WHERE id = ? AND comitato_id = ?");
        $st->execute([$editId, $activeTenantId]);
    } else {
        $st = $pdo->prepare("SELECT * FROM volunteers WHERE id = ?");
        $st->execute([$editId]);
    }
    $editRow = $st->fetch(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/classes/Listing.php';
$listingValues = ['q' => Listing::text('q')];
$listingPerPage = Listing::perPage();
$listingPage = Listing::page();
$listingWhere = ["archived_at IS " . ($showArchived ? "NOT NULL" : "NULL")];
$listingParams = [];
$listingTenantId = (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) ? $activeTenantId : null;
if ($listingTenantId !== null) { $listingWhere[] = 'comitato_id = ?'; $listingParams[] = $listingTenantId; }
if ($listingValues['q'] !== '') {
    $listingWhere[] = "(nome LIKE ? OR cognome LIKE ? OR specializzazione LIKE ? OR comitato LIKE ? OR matricola LIKE ? OR telefono LIKE ? OR email LIKE ? OR codice_fiscale LIKE ?)";
    $listingLike = Listing::like($listingValues['q']);
    $listingParams = array_merge($listingParams, array_fill(0, 8, $listingLike));
}
$listingFilters = [];
$listingValues['specializzazione'] = Listing::text('specializzazione');
if ($listingValues['specializzazione'] !== '') { $listingWhere[] = "specializzazione = ?"; $listingParams[] = $listingValues['specializzazione']; }
$listingFilters[] = ['name' => 'specializzazione', 'label' => 'Qualifica', 'options' => Listing::options($pdo, 'volunteers', 'specializzazione', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingValues['comitato'] = Listing::text('comitato');
if ($listingValues['comitato'] !== '') { $listingWhere[] = "comitato = ?"; $listingParams[] = $listingValues['comitato']; }
$listingFilters[] = ['name' => 'comitato', 'label' => 'Comitato', 'options' => Listing::options($pdo, 'volunteers', 'comitato', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingValues['patente'] = Listing::text('patente');
if ($listingValues['patente'] !== '') { $listingWhere[] = "patente = ?"; $listingParams[] = $listingValues['patente']; }
$listingFilters[] = ['name' => 'patente', 'label' => 'Patente', 'options' => Listing::options($pdo, 'volunteers', 'patente', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingWhereSql = implode(' AND ', $listingWhere);
$listingCountStmt = $pdo->prepare("SELECT COUNT(*) FROM volunteers WHERE $listingWhereSql");
$listingCountStmt->execute($listingParams);
$listingTotal = (int)$listingCountStmt->fetchColumn();
$listingTotalPages = max(1, (int)ceil($listingTotal / $listingPerPage));
$listingPage = min($listingPage, $listingTotalPages);
$listingOffset = ($listingPage - 1) * $listingPerPage;
$listingStmt = $pdo->prepare("SELECT * FROM volunteers WHERE $listingWhereSql ORDER BY cognome, nome LIMIT $listingPerPage OFFSET $listingOffset");
$listingStmt->execute($listingParams);
$volunteers = $listingStmt->fetchAll(PDO::FETCH_ASSOC);
$listingQuery = array_merge($listingValues, ['per_pagina' => $listingPerPage], $showArchived ? ['archiviati' => 1] : []);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rubrica Volontari • GEEM Hub</title>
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

        

        

        

        

        

        

        .card-panel {
            background: var(--card-bg);
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            border: 1px solid var(--border-color);
            padding: 25px;
            margin-bottom: 30px;
            overflow-x: auto;
        }

        
        
        
        
        
        
        
        
        
        
        .btn-small { padding: 6px 12px; font-size: 0.8rem; border-radius: 6px; text-decoration: none; color: white; font-weight: 600; display: inline-block; }
        
        
        
        
        
        
        

        .table-custom { width: 100%; border-collapse: collapse; white-space: nowrap; }
        
        

        .badge { background: #0284c7; color: white; padding: 5px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-comitato { background: #4b5563; color: white; padding: 5px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-patente { background: #1d1d1f; color: #ffffff; padding: 4px 10px; border-radius: 6px; font-size: 0.8rem; font-weight: 600; display: inline-block; }

        
        

        
        
        .modal-content { background: white; width: 100%; max-width: 500px; padding: 30px; border-radius: 16px; box-shadow: 0 15px 35px rgba(0,0,0,0.15); max-height: 90vh; overflow-y: auto; position: relative; border: 1px solid var(--border-color); }
        
        
        
        
        
        
        

        @media print {
            .action-bar, .search-box, .app-navbar, .btn-small, th:last-child, td:last-child { display: none !important; }
            body { background: white; padding: 0; }
            .command-wrapper { max-width: 100%; margin: 0; padding: 0; }
            .card-panel { box-shadow: none; border: none; padding: 0; }
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Rubrica Volontari</h1>
            <p class="subtitle">Gestione anagrafica e qualifiche operative del personale.</p>
        </div>
        
        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="action-bar">
            <div class="action-group">
                <?php if (!$isVolunteer): ?>
                    <?php if ($canCreate): ?>
                        <button type="button" class="btn" onclick="openModal('createModal')">+ Nuovo Volontario</button>
                        <button type="button" class="btn btn-secondary" onclick="openModal('importModal')">&#128229; Importa CSV</button>
                    <?php endif; ?>
                <?php else: ?>
                    <span style="font-size: 0.85rem; color: var(--text-muted); font-style: italic;">Profilo in sola lettura.</span>
                <?php endif; ?>
            </div>
            <div class="action-group">
                <?php if ($canModify): ?><a href="rubrica_volontari.php<?= $showArchived ? '' : '?archiviati=1' ?>" class="btn btn-secondary"><?= $showArchived ? 'Mostra attivi' : 'Mostra archiviati' ?></a><?php endif; ?>
                <a href="rubrica_volontari.php?action=export_csv" class="btn btn-success">&#128228; Esporta CSV</a>
                <a href="rubrica_volontari.php?action=export_pdf" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima PDF</a> <a href="rubrica_volontari.php?action=export_pdf&download=1" download data-no-loading class="btn btn-secondary">Scarica PDF</a>
            </div>
        </div>

        <?php Listing::form('rubrica_volontari.php', 'Nome, cognome, qualifica, comitato o matricola', $listingValues, $listingFilters, $listingPerPage, $showArchived ? ['archiviati' => 1] : []); ?>
        
        <div class="card-panel">
            <table class="table-custom" id="tableVol">
                <thead>
                    <tr>
                        <th>Nominativo</th>
                        <th>Qualifica</th>
                        <th>Comitato</th>
                        <th>Patente</th>
                        <th>Contatti</th>
                        <th>Matricola</th>
                        <?php if (!$isVolunteer): ?><th>Azioni</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($volunteers)): ?>
                        <tr><td colspan="<?= !$isVolunteer ? 7 : 6 ?>" class="u-empty-state">Nessun volontario trovato con questi criteri.</td></tr>
                    <?php endif; ?>
                    <?php foreach ($volunteers as $v): 
                        $patenteVal = trim($v['patente'] ?? '');
                        $hasPatente = ($patenteVal !== '' && $patenteVal !== '-' && $patenteVal !== '—');
                    ?>
                        <tr>
                            <td><strong><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></strong></td>
                            <td><span class="badge"><?= htmlspecialchars($v['specializzazione'] ?: 'Generico') ?></span></td>
                            <td><span class="badge-comitato"><?= htmlspecialchars($v['comitato'] ?: '-') ?></span></td>
                            <td>
                                <?php if ($hasPatente): ?>
                                    <span class="badge-patente"><?= htmlspecialchars($patenteVal) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($v['telefono']) ?><br><small class="u-text-muted"><?= htmlspecialchars($v['email'] ?? '') ?></small></td>
                            <td><?= htmlspecialchars($v['matricola'] ?? '') ?></td>
                            <?php if (!$isVolunteer): ?>
                            <td>
                                <?php if ($canModify): ?>
                                    <?php if ($showArchived): ?>
                                    <small class="u-text-muted">Archiviato il <?= date('d/m/Y H:i', strtotime($v['archived_at'])) ?><?= !empty($v['archive_reason']) ? '<br>' . htmlspecialchars($v['archive_reason']) : '' ?></small>
                                    <form method="POST" style="margin-top:6px;"><?= geem_csrf_field() ?><input type="hidden" name="action" value="ripristina"><input type="hidden" name="id" value="<?= $v['id'] ?>"><button type="submit" class="btn-small btn-edit">Ripristina</button></form>
                                    <?php else: ?>
                                    <div style="display: flex; gap: 6px; align-items: center;">
                                        <a href="rubrica_volontari.php?action=edit&id=<?= $v['id'] ?>" class="btn-small btn-edit">Modifica</a>
                                        <button type="button" class="btn-small btn-delete" onclick="confirmDelete(<?= $v['id'] ?>, '<?= htmlspecialchars(addslashes($v['cognome'] . ' ' . $v['nome'])) ?>')">Archivia</button>
                                    </div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            <?php Listing::pagination('rubrica_volontari.php', $listingQuery, $listingPage, $listingTotalPages, $listingTotal, 'volontari'); ?>
        </div>
    </div>

    <!-- MODALE DI CONFERMA ELIMINAZIONE PERSONALIZZATO -->
    <div id="deleteModal" class="modal-overlay">
        <div class="modal-content" style="text-align: center;">
            <button type="button" class="modal-close" onclick="closeModal('deleteModal')">&times;</button>
            <div style="font-size: 2.5rem; margin-bottom: 10px;">&#9888;&#65039;</div>
            <h3 style="color: var(--geem-red); margin-bottom: 10px; font-size: 1.2rem;">Conferma Archiviazione</h3>
            <p id="deleteModalText" style="font-size: 0.95rem; color: var(--text-main); margin-bottom: 20px; line-height: 1.4;"></p>
            <form method="POST" id="deleteForm">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="archivia">
                <input type="hidden" name="id" id="deleteVolunteerId">
                <div class="form-group" style="text-align:left;"><label>Motivo (facoltativo)</label><input type="text" name="archive_reason" class="form-control" maxlength="255"></div>
                <div style="display: flex; gap: 10px; justify-content: center;">
                    <button type="submit" class="btn btn-delete">Conferma Archiviazione</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>

    <?php if (!$isVolunteer && ($canCreate || ($canModify && $action === 'edit'))): ?>
    <div id="createModal" class="modal-overlay <?= ($action === 'edit') ? 'active' : '' ?>">
        <div class="modal-content" style="max-width: 700px;">
            <button type="button" class="modal-close" onclick="closeModal('createModal')">&times;</button>
            <h2 class="u-section-heading"><?= $editRow ? 'Modifica Volontario' : 'Nuovo Volontario' ?></h2>
            
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editRow ? 'modifica' : 'crea' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= $editRow['id'] ?>">
                <?php endif; ?>

                <div class="section-title u-mt-0">Anagrafica</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nome *</label>
                        <input type="text" name="nome" class="form-control" value="<?= htmlspecialchars($editRow['nome'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Cognome *</label>
                        <input type="text" name="cognome" class="form-control" value="<?= htmlspecialchars($editRow['cognome'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Data di nascita</label>
                        <input type="text" name="data_nascita" class="form-control" value="<?= htmlspecialchars($editRow['data_nascita'] ?? '') ?>" placeholder="AAAA-MM-GG">
                    </div>
                    <div class="form-group">
                        <label>Codice Fiscale</label>
                        <input type="text" name="codice_fiscale" class="form-control" value="<?= htmlspecialchars($editRow['codice_fiscale'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control" value="<?= htmlspecialchars($editRow['email'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Telefono</label>
                        <input type="text" name="telefono" class="form-control" value="<?= htmlspecialchars($editRow['telefono'] ?? '') ?>">
                    </div>
                </div>

                <div class="section-title">Dati Operativi</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Qualifica (Specializzazione)</label>
                        <select name="specializzazione" class="form-control" required>
                            <?php foreach ($tipiSpecializzazioni as $ts): ?>
                                <option value="<?= $ts ?>" <?= ($editRow && $editRow['specializzazione'] === $ts) ? 'selected' : '' ?>><?= $ts ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Comitato</label>
                        <input type="text" name="comitato" class="form-control" value="<?= htmlspecialchars($editRow['comitato'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Patente di Servizio</label>
                        <input type="text" name="patente" class="form-control" value="<?= htmlspecialchars($editRow['patente'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Matricola</label>
                        <input type="text" name="matricola" class="form-control" value="<?= htmlspecialchars($editRow['matricola'] ?? '') ?>">
                    </div>
                </div>

                <?php if ($isManagerBenefici): ?>
                <div class="section-title">Lavoro e benefici di legge</div>
                <p class="u-text-muted" style="font-size: 0.85rem; margin: 0 0 12px;">Visibili e modificabili solo da responsabili e amministratori. Servono per attestati e pratiche dei benefici di legge e non sono inclusi nelle esportazioni della rubrica.</p>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Tipo di lavoratore</label>
                        <select name="tipo_lavoratore" class="form-control">
                            <?php foreach ($tipiLavoratore as $codiceTipo => $labelTipo): ?>
                                <option value="<?= htmlspecialchars($codiceTipo) ?>" <?= (($editRow['tipo_lavoratore'] ?? '') === $codiceTipo) ? 'selected' : '' ?>><?= htmlspecialchars($labelTipo) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Partita IVA</label>
                        <input type="text" name="partita_iva" class="form-control" maxlength="20" value="<?= htmlspecialchars((string)($editRow['partita_iva'] ?? '')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Datore di lavoro (denominazione)</label>
                        <input type="text" name="datore_denominazione" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)($editRow['datore_denominazione'] ?? '')) ?>">
                    </div>
                    <div class="form-group">
                        <label>Recapito datore di lavoro</label>
                        <input type="text" name="datore_recapito" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)($editRow['datore_recapito'] ?? '')) ?>">
                    </div>
                    <div class="form-group">
                        <label>PEC datore di lavoro</label>
                        <input type="email" name="datore_pec" class="form-control" maxlength="255" value="<?= htmlspecialchars((string)($editRow['datore_pec'] ?? '')) ?>">
                    </div>
                </div>
                <?php endif; ?>

                <div style="margin-top: 25px; display: flex; gap: 10px;">
                    <button type="submit" class="btn"><?= $editRow ? 'Aggiorna Volontario' : 'Salva Volontario' ?></button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('createModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$isVolunteer && $canCreate): ?>
    <div id="importModal" class="modal-overlay">
        <div class="modal-content" style="max-width: 500px;">
            <button type="button" class="modal-close" onclick="closeModal('importModal')">&times;</button>
            <h2 style="color: var(--geem-red); margin-bottom: 10px; font-size: 1.3rem;">Importa Volontari da CSV</h2>
            <p style="font-size: 0.9rem; color: var(--text-muted); line-height: 1.4;">Il file CSV deve contenere la riga d'intestazione e seguire l'ordine: Nome, Cognome, Data Nascita, Codice Fiscale, Telefono, Email, Specializzazione, Comitato, Patente, Matricola.</p>
            
            <form method="POST" enctype="multipart/form-data" class="u-mt-20">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="import_csv">
                <div class="form-group u-mb-25">
                    <label>Seleziona file CSV</label>
                    <input type="file" name="csv_file" accept=".csv" class="form-control" required style="padding: 8px 0; background: none; border: none;">
                </div>
                <div class="u-flex-gap">
                    <button type="submit" class="btn btn-success">Carica e Importa</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('importModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
        function openModal(modalId) {
            document.getElementById(modalId).classList.add('active');
        }
        function closeModal(modalId) {
            document.getElementById(modalId).classList.remove('active');
            if(modalId === 'createModal' && window.location.search.includes('action=edit')) {
                window.location.href = 'rubrica_volontari.php';
            }
        }
        function confirmDelete(id, name) {
            document.getElementById('deleteVolunteerId').value = id;
            document.getElementById('deleteModalText').innerText = `Archiviare il volontario "${name}" dall'anagrafica? Resterà recuperabile da Mostra archiviati.`;
            openModal('deleteModal');
        }

    </script>
</body>
</html>
