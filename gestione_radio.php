<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/UploadSecurity.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

if (isset($_GET['action']) && in_array($_GET['action'], ['export_csv', 'export_pdf'], true) && User::isReadOnly()) {
    http_response_code(403);
    exit('Accesso negato: esportazione non disponibile per il ruolo sola lettura.');
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId() ?? 1;
$activeTenantName = Tenant::getCurrentName();
$message = '';
$error = '';

$isVolunteer = User::isVolunteer();
$canModify = !$isVolunteer && User::canUpdate();
$canCreate = !$isVolunteer && User::canCreate();

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS radio (
            id INT AUTO_INCREMENT PRIMARY KEY,
            codice_radio VARCHAR(50) NOT NULL UNIQUE,
            marca VARCHAR(50) DEFAULT NULL,
            modello VARCHAR(50) DEFAULT NULL,
            numero_seriale VARCHAR(100) DEFAULT NULL,
            stato ENUM('Disponibile', 'Non disponibile') DEFAULT 'Disponibile',
            note TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP
        )
    ");
} catch (Exception $e) {}

try {
    $pdo->exec("ALTER TABLE radio ADD COLUMN IF NOT EXISTS stato ENUM('Disponibile', 'Non disponibile') DEFAULT 'Disponibile'");
} catch (Exception $e) {}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    User::audit('radio_export_csv', 'radio');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=inventario_radio_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Codice Radio', 'Marca', 'Modello', 'Numero Seriale', 'Stato', 'Note']);
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stCsv = $pdo->prepare("SELECT codice_radio, marca, modello, numero_seriale, stato, note FROM radio WHERE comitato_id = ? AND archived_at IS NULL ORDER BY codice_radio ASC");
        $stCsv->execute([$activeTenantId]);
        $radioCsv = $stCsv->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $radioCsv = $pdo->query("SELECT codice_radio, marca, modello, numero_seriale, stato, note FROM radio WHERE archived_at IS NULL ORDER BY codice_radio ASC")->fetchAll(PDO::FETCH_ASSOC);
    }
    foreach ($radioCsv as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_pdf') {
    User::audit('radio_export_pdf', 'radio');
    if (ob_get_length()) {
        ob_clean();
    }

    require_once __DIR__ . '/classes/GeemPdf.php';

    $pdf = new GeemPdf('L', 'Gestione Radio', [
        'titolo_intestazione' => 'Inventario Radio e Assegnazione Apparati',
        'margine_superiore' => 55,
    ]);
    $pdf->setIntestazioneTabella(['Marca', 'Modello', 'Serial', 'Codice', 'Assegnata a', 'Telefono', 'Data', 'Firma'], [30, 40, 30, 25, 60, 32, 20, 40], 9);

    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 8.5);

    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stPdf = $pdo->prepare("SELECT * FROM radio WHERE comitato_id = ? AND archived_at IS NULL ORDER BY codice_radio ASC");
        $stPdf->execute([$activeTenantId]);
        $radioPdf = $stPdf->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $radioPdf = $pdo->query("SELECT * FROM radio WHERE archived_at IS NULL ORDER BY codice_radio ASC")->fetchAll(PDO::FETCH_ASSOC);
    }

    $w = [30, 40, 30, 25, 60, 32, 20, 40];
    $rowH = 9;

    if (!empty($radioPdf)) {
        foreach ($radioPdf as $r) {
            $pdf->SetX(10);
            $pdf->SetDrawColor(150, 150, 150);
            $pdf->SetLineWidth(0.3);

            $marca = $r['marca'] ?? '';
            $modello = $r['modello'] ?? '';
            $seriale = $r['numero_seriale'] ?? '';
            $codice = $r['codice_radio'] ?? '';

            $pdf->Cell($w[0], $rowH, $marca, 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[1], $rowH, $modello, 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[2], $rowH, $seriale, 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[3], $rowH, $codice, 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[4], $rowH, '', 1, 0, 'L', false, '', 0, false, 'M', 'M'); // Assegnata a (vuoto)
            $pdf->Cell($w[5], $rowH, '', 1, 0, 'C', false, '', 0, false, 'M', 'M'); // Telefono (vuoto)
            $pdf->Cell($w[6], $rowH, '', 1, 0, 'C', false, '', 0, false, 'M', 'M'); // Data (vuoto)
            $pdf->Cell($w[7], $rowH, '', 1, 0, 'C', false, '', 0, false, 'M', 'M'); // Firma (vuoto)
            $pdf->Ln();
        }
    } else {
        $pdf->SetX(10);
        $pdf->Cell(array_sum($w), 9, 'Nessun apparato radio trovato', 1, 1, 'C');
    }

    $pdf->Output('inventario_radio_' . date('Y-m-d') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
    exit;
}

$action = $_GET['action'] ?? 'index';
$editId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isVolunteer) {
        $error = "Accesso negato: il tuo profilo è in sola lettura.";
    } else {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'crea' || $postAction === 'import_csv') {
            if (!$canCreate) {
                $error = "Non hai i permessi necessari per censire o importare apparati radio.";
            } else {
                if ($postAction === 'crea') {
                    $codiceRadio = trim($_POST['codice_radio'] ?? '');
                    $marca = trim($_POST['marca'] ?? '');
                    $modello = trim($_POST['modello'] ?? '');
                    $numeroSeriale = trim($_POST['numero_seriale'] ?? '');
                    $stato = trim($_POST['stato'] ?? 'Disponibile');
                    $note = trim($_POST['note'] ?? '');

                    if ($codiceRadio !== '') {
                        $stmt = $pdo->prepare("INSERT INTO radio (codice_radio, marca, modello, numero_seriale, stato, note, comitato_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
                        try {
                            $stmt->execute([$codiceRadio, $marca, $modello, $numeroSeriale, $stato, $note, $activeTenantId]);
                            $message = "Apparato radio censito con successo.";
                        } catch (Exception $e) {
                            $error = "Errore: codice radio già esistente per questo comitato.";
                        }
                    } else {
                        $error = "Il Codice Radio è obbligatorio.";
                    }
                } elseif ($postAction === 'import_csv') {
                    $csvUpload=null; try { $csvQuarantine=UploadSecurity::quarantine($_FILES['csv_file'] ?? [], UploadSecurity::defaultQuarantineDir(), 5*1024*1024, ['csv']); $csvUpload=UploadSecurity::validate($csvQuarantine,['csv']); User::audit('upload_accettato','import_csv',null,'CSV validato sha256='.$csvUpload['sha256']); } catch (Throwable $e) { if(isset($csvQuarantine)) UploadSecurity::cleanup([$csvQuarantine]); User::audit('upload_rifiutato','import_csv',null,$e->getMessage()); $error=$e->getMessage(); } if ($csvUpload) {
                        $fileTmpPath = $csvUpload['path'];
                        if (($handle = fopen($fileTmpPath, 'r')) !== FALSE) {
                            fgetcsv($handle, 1000, ",");
                            $stmt = $pdo->prepare("INSERT INTO radio (codice_radio, marca, modello, numero_seriale, stato, note, comitato_id) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE marca = VALUES(marca), modello = VALUES(modello), numero_seriale = VALUES(numero_seriale), stato = VALUES(stato), note = VALUES(note)");
                            $count = 0;
                            while (($data = fgetcsv($handle, 1000, ",")) !== FALSE) {
                                if (count($data) >= 1 && !empty($data[0])) {
                                    try {
                                        $stmt->execute([
                                            trim($data[0]), 
                                            trim($data[1] ?? ''), 
                                            trim($data[2] ?? ''), 
                                            trim($data[3] ?? ''), 
                                            trim($data[4] ?? 'Disponibile'), 
                                            trim($data[5] ?? ''),
                                            $activeTenantId
                                        ]);
                                        $count++;
                                    } catch (Exception $e) {}
                                }
                            }
                            fclose($handle); UploadSecurity::cleanup([$csvQuarantine]);
                            $message = "Importati/aggiornati $count apparati radio con successo.";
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
                $error = "Non hai i permessi necessari per modificare o archiviare gli apparati radio.";
            } else {
                if ($postAction === 'modifica') {
                    $id = (int)($_POST['id'] ?? 0);
                    $codiceRadio = trim($_POST['codice_radio'] ?? '');
                    $marca = trim($_POST['marca'] ?? '');
                    $modello = trim($_POST['modello'] ?? '');
                    $numeroSeriale = trim($_POST['numero_seriale'] ?? '');
                    $stato = trim($_POST['stato'] ?? 'Disponibile');
                    $note = trim($_POST['note'] ?? '');

                    if ($id > 0 && $codiceRadio !== '') {
                        try {
                            $stmt = $pdo->prepare("UPDATE radio SET codice_radio = ?, marca = ?, modello = ?, numero_seriale = ?, stato = ?, note = ? WHERE id = ? AND comitato_id = ?");
                            $stmt->execute([$codiceRadio, $marca, $modello, $numeroSeriale, $stato, $note, $id, $activeTenantId]);
                            $message = "Apparato radio aggiornato.";
                            header('Location: gestione_radio.php');
                            exit;
                        } catch (Exception $e) {
                            $error = "Errore durante l'aggiornamento (possibile duplicato di codice radio).";
                        }
                    } else {
                        $error = "Il Codice Radio è obbligatorio.";
                    }
                } elseif ($postAction === 'archivia') {
                    $id = (int)($_POST['id'] ?? 0);
                    if ($id > 0) {
                        $assocCount = 0;

                        try {
                            $stmtEv = $pdo->prepare("
                                SELECT COUNT(*) FROM event_volunteers ev 
                                JOIN events e ON ev.event_id = e.id 
                                WHERE ev.radio_id = ? AND (e.fine >= CURDATE() OR e.fine IS NULL)
                            ");
                            $stmtEv->execute([$id]);
                            $assocCount += $stmtEv->fetchColumn();
                        } catch (Exception $e) {}

                        try {
                            $stmtSq = $pdo->prepare("
                                SELECT COUNT(*) FROM event_squads sq 
                                JOIN events e ON sq.event_id = e.id 
                                WHERE sq.radio_id = ? AND (e.fine >= CURDATE() OR e.fine IS NULL)
                            ");
                            $stmtSq->execute([$id]);
                            $assocCount += $stmtSq->fetchColumn();
                        } catch (Exception $e) {}

                        try {
                            $checkStmt = $pdo->prepare("
                                SELECT COUNT(*) FROM event_radios er 
                                JOIN events e ON er.event_id = e.id 
                                WHERE er.radio_id = ? AND (e.fine >= CURDATE() OR e.fine IS NULL)
                            ");
                            $checkStmt->execute([$id]);
                            $assocCount += $checkStmt->fetchColumn();
                        } catch (Exception $e) {
                            try {
                                $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM event_radio WHERE radio_id = ?");
                                $checkStmt->execute([$id]);
                                $assocCount += $checkStmt->fetchColumn();
                            } catch (Exception $ex) {}
                        }

                        if ($assocCount > 0) {
                            $error = "Impossibile archiviare l'apparato radio: risulta assegnato a volontari, squadre o eventi operativi attualmente in corso.";
                        } else {
                            Archive::archive('radio', $id, trim($_POST['archive_reason'] ?? ''));
                            $message = "Apparato radio archiviato. Puoi ripristinarlo da Mostra archiviati.";
                        }
                    }
                } elseif ($postAction === 'ripristina') {
                    $id = (int)($_POST['id'] ?? 0);
                    if ($id > 0 && Archive::restore('radio', $id)) {
                        $message = "Apparato radio ripristinato con successo.";
                    }
                }
            }
        }
    }
}

$showArchived = $canModify && isset($_GET['archiviati']);
$editRow = null;
if ($action === 'edit' && $editId > 0 && $canModify) {
    $st = $pdo->prepare("SELECT * FROM radio WHERE id = ?");
    $st->execute([$editId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC);
}

$radioList = [];
try {
    require_once __DIR__ . '/classes/Listing.php';
$listingValues = ['q' => Listing::text('q')];
$listingPerPage = Listing::perPage();
$listingPage = Listing::page();
$listingWhere = ["archived_at IS " . ($showArchived ? "NOT NULL" : "NULL")];
$listingParams = [];
$listingTenantId = (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) ? $activeTenantId : null;
if ($listingTenantId !== null) { $listingWhere[] = 'comitato_id = ?'; $listingParams[] = $listingTenantId; }
if ($listingValues['q'] !== '') {
    $listingWhere[] = "(codice_radio LIKE ? OR marca LIKE ? OR modello LIKE ? OR numero_seriale LIKE ? OR stato LIKE ? OR note LIKE ?)";
    $listingLike = Listing::like($listingValues['q']);
    $listingParams = array_merge($listingParams, array_fill(0, 6, $listingLike));
}
$listingFilters = [];
$listingValues['marca'] = Listing::text('marca');
if ($listingValues['marca'] !== '') { $listingWhere[] = "marca = ?"; $listingParams[] = $listingValues['marca']; }
$listingFilters[] = ['name' => 'marca', 'label' => 'Marca', 'options' => Listing::options($pdo, 'radio', 'marca', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingValues['stato'] = Listing::text('stato');
if ($listingValues['stato'] !== '') { $listingWhere[] = "stato = ?"; $listingParams[] = $listingValues['stato']; }
$listingFilters[] = ['name' => 'stato', 'label' => 'Stato', 'options' => Listing::options($pdo, 'radio', 'stato', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingWhereSql = implode(' AND ', $listingWhere);
$listingCountStmt = $pdo->prepare("SELECT COUNT(*) FROM radio WHERE $listingWhereSql");
$listingCountStmt->execute($listingParams);
$listingTotal = (int)$listingCountStmt->fetchColumn();
$listingTotalPages = max(1, (int)ceil($listingTotal / $listingPerPage));
$listingPage = min($listingPage, $listingTotalPages);
$listingOffset = ($listingPage - 1) * $listingPerPage;
$listingStmt = $pdo->prepare("SELECT * FROM radio WHERE $listingWhereSql ORDER BY codice_radio ASC LIMIT $listingPerPage OFFSET $listingOffset");
$listingStmt->execute($listingParams);
$radioList = $listingStmt->fetchAll(PDO::FETCH_ASSOC);
$listingQuery = array_merge($listingValues, ['per_pagina' => $listingPerPage], $showArchived ? ['archiviati' => 1] : []);
} catch (Exception $e) {
    $error = "Impossibile caricare l'elenco delle radio.";
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Radio • GEEM Hub</title>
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

        

        

        

        

        

        

        

        
        
        
        
        
        
        
        
        
        
        
        
        
        
        
        
        
        

        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            min-width: 850px;
        }

        .table-custom th, .table-custom td { padding: 14px 10px; text-align: left; border-bottom: 1px solid #eaeaea; font-size: 0.88rem; vertical-align: middle; white-space: nowrap; }
        .table-custom th { background: #fafafa; color: var(--text-main); font-weight: 600; text-transform: uppercase; font-size: 0.72rem; letter-spacing: 0.5px; }

        .badge { background: #d97706; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        
        

        
        

        
        
        
        
        
        
        
        
        
        textarea.form-control { resize: vertical; min-height: 90px; }
        

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 12px; margin: 15px auto; }
            .page-header-box { padding: 18px 20px; border-radius: 16px; }
            .page-header-box h1 { font-size: 1.35rem; }
            .card-panel { padding: 15px; border-radius: 14px; }
            .modal-content { padding: 20px; border-radius: 14px; }
            .form-grid { grid-template-columns: 1fr; gap: 15px; }
            .action-bar { flex-direction: column; align-items: stretch; gap: 10px; }
            .action-group { width: 100%; flex-direction: column; }
            .action-group .btn { width: 100%; justify-content: center; }
        }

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
            <h1>Gestione Radio</h1>
            <p class="subtitle">Inventario degli apparati di telecomunicazione e gestione dei seriali.</p>
        </div>
        
        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="action-bar">
            <div class="action-group">
                <?php if (!$isVolunteer): ?>
                    <?php if ($canCreate): ?>
                        <button type="button" class="btn" onclick="openModal('createModal')">+ Nuova Radio</button>
                        <button type="button" class="btn btn-secondary" onclick="openModal('importModal')">&#128229; Importa CSV</button>
                    <?php endif; ?>
                <?php else: ?>
                    <span style="font-size: 0.85rem; color: var(--text-muted); font-style: italic;">Profilo in sola lettura.</span>
                <?php endif; ?>
            </div>
            <div class="action-group">
                <?php if ($canModify): ?><a href="gestione_radio.php<?= $showArchived ? '' : '?archiviati=1' ?>" class="btn btn-secondary"><?= $showArchived ? 'Mostra attivi' : 'Mostra archiviati' ?></a><?php endif; ?>
                <a href="gestione_radio.php?action=export_csv" class="btn btn-success">&#128228; Esporta CSV</a>
                <a href="gestione_radio.php?action=export_pdf" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima PDF</a> <a href="gestione_radio.php?action=export_pdf&download=1" download data-no-loading class="btn btn-secondary">Scarica PDF</a>
            </div>
        </div>

        <?php Listing::form('gestione_radio.php', 'Codice, marca, modello, seriale o stato', $listingValues, $listingFilters, $listingPerPage, $showArchived ? ['archiviati' => 1] : []); ?>

        <div class="card-panel">
            <table class="table-custom" id="tableRadio">
                <thead>
                    <tr>
                        <th>Codice Radio</th>
                        <th>Apparato</th>
                        <th>Seriale</th>
                        <th>Stato</th>
                        <th>Note</th>
                        <?php if (!$isVolunteer): ?><th>Azioni</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($radioList)): ?>
                        <tr><td colspan="<?= !$isVolunteer ? 6 : 5 ?>" style="text-align:center; color:var(--text-muted); padding: 30px;">Nessun apparato radio trovato con questi criteri.</td></tr>
                    <?php else: ?>
                        <?php foreach ($radioList as $r): 
                            $isDisp = ($r['stato'] ?? 'Disponibile') === 'Disponibile';
                        ?>
                            <tr>
                                <td><span class="badge"><?= htmlspecialchars($r['codice_radio']) ?></span></td>
                                <td><strong><?= htmlspecialchars(trim(($r['marca'] ?? '') . ' ' . ($r['modello'] ?? ''))) ?: '—' ?></strong></td>
                                <td><?= htmlspecialchars($r['numero_seriale'] ?: '—') ?></td>
                                <td><span class="<?= $isDisp ? 'badge-disponibile' : 'badge-nondisponibile' ?>"><?= htmlspecialchars($r['stato'] ?? 'Disponibile') ?></span></td>
                                <td><?= htmlspecialchars($r['note'] ?: '—') ?></td>
                                <?php if (!$isVolunteer): ?>
                                <td>
                                    <?php if ($canModify): ?>
                                        <?php if ($showArchived): ?>
                                        <small class="u-text-muted">Archiviato il <?= date('d/m/Y H:i', strtotime($r['archived_at'])) ?><?= !empty($r['archive_reason']) ? '<br>' . htmlspecialchars($r['archive_reason']) : '' ?></small>
                                        <form method="POST" style="margin-top:6px;"><?= geem_csrf_field() ?><input type="hidden" name="action" value="ripristina"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button type="submit" class="btn-small btn-edit">Ripristina</button></form>
                                        <?php else: ?>
                                        <div style="display: flex; gap: 6px; align-items: center;">
                                            <a href="gestione_radio.php?action=edit&id=<?= $r['id'] ?>" class="btn-small btn-edit">Modifica</a>
                                            <button type="button" class="btn-small btn-delete" onclick="confirmDelete(<?= $r['id'] ?>, '<?= htmlspecialchars(addslashes($r['codice_radio'])) ?>')">Archivia</button>
                                        </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php Listing::pagination('gestione_radio.php', $listingQuery, $listingPage, $listingTotalPages, $listingTotal, 'apparati radio'); ?>
        </div>
    </div>

    <!-- MODALE DI CONFERMA ELIMINAZIONE -->
    <div id="deleteModal" class="modal-overlay">
        <div class="modal-content" style="max-width: 500px; text-align: center;">
            <button type="button" class="modal-close" onclick="closeModal('deleteModal')">&times;</button>
            <div style="font-size: 2.5rem; margin-bottom: 10px;">&#9888;&#65039;</div>
            <h3 style="color: var(--geem-red); margin-bottom: 10px; font-size: 1.2rem;">Conferma Archiviazione</h3>
            <p id="deleteModalText" style="font-size: 0.95rem; color: var(--text-main); margin-bottom: 20px; line-height: 1.4;"></p>
            <form method="POST" id="deleteForm">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="archivia">
                <input type="hidden" name="id" id="deleteRadioId">
                <div class="form-group" style="text-align:left;"><label>Motivo (facoltativo)</label><input type="text" name="archive_reason" class="form-control" maxlength="255"></div>
                <div style="display: flex; gap: 10px; justify-content: center;">
                    <button type="submit" class="btn btn-delete">Conferma Archiviazione</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODALE POPUP DI AVVISO (ERRORE / BLOCCO) -->
    <div id="errorModal" class="modal-overlay <?= ($error !== '') ? 'active' : '' ?>">
        <div class="modal-content" style="max-width: 500px; text-align: center;">
            <button type="button" class="modal-close" onclick="closeModal('errorModal')">&times;</button>
            <div style="font-size: 2.5rem; margin-bottom: 10px;">&#9888;&#65039;</div>
            <h3 style="color: var(--geem-red); margin-bottom: 10px; font-size: 1.2rem;">Operazione Non Consentita</h3>
            <p style="font-size: 0.95rem; color: var(--text-main); margin-bottom: 20px; line-height: 1.4;"><?= htmlspecialchars($error) ?></p>
            <button type="button" class="btn" onclick="closeModal('errorModal')">Ho capito</button>
        </div>
    </div>

    <?php if (!$isVolunteer && ($canCreate || ($canModify && $action === 'edit'))): ?>
    <div id="createModal" class="modal-overlay <?= ($action === 'edit') ? 'active' : '' ?>">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('createModal')">&times;</button>
            <h2 class="u-section-heading"><?= $editRow ? 'Modifica Radio' : 'Nuova Radio' ?></h2>
            
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editRow ? 'modifica' : 'crea' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= $editRow['id'] ?>">
                <?php endif; ?>

                <div class="section-title u-mt-0">Apparato e Modello</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Codice Radio *</label>
                        <input type="text" name="codice_radio" class="form-control" value="<?= htmlspecialchars($editRow['codice_radio'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Marca</label>
                        <input type="text" name="marca" class="form-control" value="<?= htmlspecialchars($editRow['marca'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Modello</label>
                        <input type="text" name="modello" class="form-control" value="<?= htmlspecialchars($editRow['modello'] ?? '') ?>">
                    </div>
                    <div class="form-group">
                        <label>Numero Seriale</label>
                        <input type="text" name="numero_seriale" class="form-control" value="<?= htmlspecialchars($editRow['numero_seriale'] ?? '') ?>">
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 20px;">
                    <label>Stato</label>
                    <select name="stato" class="form-control">
                        <option value="Disponibile" <?= ($editRow && $editRow['stato'] === 'Disponibile') ? 'selected' : '' ?>>Disponibile</option>
                        <option value="Non disponibile" <?= ($editRow && $editRow['stato'] === 'Non disponibile') ? 'selected' : '' ?>>Non disponibile</option>
                    </select>
                </div>

                <div class="section-title">Note e Storico Magazzino</div>
                <div class="form-group u-mb-25">
                    <label>Note / Storico</label>
                    <textarea name="note" class="form-control"><?= htmlspecialchars($editRow['note'] ?? '') ?></textarea>
                </div>

                <div class="u-flex-gap">
                    <button type="submit" class="btn"><?= $editRow ? 'Aggiorna Radio' : 'Salva Radio' ?></button>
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
            <h2 style="color: var(--geem-red); margin-bottom: 10px; font-size: 1.3rem;">Importa Radio da CSV</h2>
            <p style="font-size: 0.9rem; color: var(--text-muted); line-height: 1.4;">Il file CSV deve contenere la riga d'intestazione e seguire l'ordine: Codice Radio, Marca, Modello, Numero Seriale, Stato, Note.</p>
            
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
                window.location.href = 'gestione_radio.php';
            }
        }
        function confirmDelete(id, codice) {
            document.getElementById('deleteRadioId').value = id;
            document.getElementById('deleteModalText').innerText = `Archiviare l'apparato radio con codice "${codice}" dall'inventario? Resterà recuperabile da Mostra archiviati.`;
            openModal('deleteModal');
        }

    </script>
</body>
</html>
