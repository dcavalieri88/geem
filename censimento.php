<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$activeTenantId = Tenant::getCurrentId() ?? 1;
$activeTenantName = Tenant::getCurrentName();
if (isset($_GET['action']) && in_array($_GET['action'], ['export_csv', 'export_pdf'], true) && !User::canUpdate()) {
    http_response_code(403);
    exit('Accesso negato: esportazione riservata a responsabili e amministratori.');
}

$pdo = DB::pdo();
$eventId = (int)$_SESSION['active_event_id'];
$userId = (int)$_SESSION['user_id'];
$message = '';
$error = '';

$isVolunteer = User::isVolunteer();
$canModify = User::canUpdate();
$canCreate = !$isVolunteer && User::canCreate();

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];

$stmtEvent = $pdo->prepare("SELECT * FROM events WHERE id = ?");
$stmtEvent->execute([$eventId]);
$event = $stmtEvent->fetch(PDO::FETCH_ASSOC);

if (!$event || ((!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) && (int)($event['comitato_id'] ?? 1) !== (int)Tenant::getCurrentId())) {
    header('Location: dashboard.php');
    exit;
}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS nuclei_familiari (
            id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            comitato_id INT DEFAULT 1,
            codice_nucleo VARCHAR(20) NOT NULL,
            referente_cognome VARCHAR(100) NOT NULL,
            referente_nome VARCHAR(100) NOT NULL,
            referente_telefono VARCHAR(50) NOT NULL,
            num_maggiorenni INT NOT NULL DEFAULT 1,
            num_minori INT NOT NULL DEFAULT 0,
            num_componenti INT NOT NULL DEFAULT 1,
            priorita_triage ENUM('P1', 'P2', 'P3') NOT NULL DEFAULT 'P3',
            has_elettromedicali TINYINT(1) DEFAULT 0,
            has_ossigeno TINYINT(1) DEFAULT 0,
            has_disabilita TINYINT(1) DEFAULT 0,
            has_gravidanza TINYINT(1) DEFAULT 0,
            has_neonati TINYINT(1) DEFAULT 0,
            has_animali TINYINT(1) DEFAULT 0,
            stato ENUM('IN ATTESA', 'ASSEGNATO', 'ASSENTE TEMPORANEO', 'AUTONOMO', 'SOSPESO', 'ARCHIVIATO') DEFAULT 'IN ATTESA',
            struttura_id INT DEFAULT NULL,
            note TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_event_stato (event_id, stato),
            INDEX idx_comitato (comitato_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $columns = $pdo->query("SHOW COLUMNS FROM nuclei_familiari")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('num_maggiorenni', $columns)) {
        $pdo->exec("ALTER TABLE nuclei_familiari ADD COLUMN num_maggiorenni INT NOT NULL DEFAULT 1");
    }
    if (!in_array('note', $columns)) {
        $pdo->exec("ALTER TABLE nuclei_familiari ADD COLUMN note TEXT DEFAULT NULL");
    }
    if (!in_array('comitato_id', $columns)) {
        $pdo->exec("ALTER TABLE nuclei_familiari ADD COLUMN comitato_id INT DEFAULT 1");
    }

    $colsStrutture = $pdo->query("SHOW COLUMNS FROM strutture_accoglienza")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('comitato_id', $colsStrutture)) {
        $pdo->exec("ALTER TABLE strutture_accoglienza ADD COLUMN comitato_id INT DEFAULT 1");
    }
} catch (Exception $e) {
    $error = "Errore durante l'allineamento della struttura dati: " . $e->getMessage();
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    User::audit('censimento_export_csv', 'censimento');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=censimento_popolazione_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Codice Nucleo', 'Referente Cognome', 'Referente Nome', 'Telefono', 'Maggiorenni', 'Minori', 'Totale', 'Priorità', 'Stato', 'Struttura', 'Note']);
    
    $stCsv = $pdo->prepare("
        SELECT n.codice_nucleo, n.referente_cognome, n.referente_nome, n.referente_telefono, n.num_maggiorenni, n.num_minori, n.num_componenti, n.priorita_triage, n.stato, s.nome as nome_struttura, n.note 
        FROM nuclei_familiari n 
        LEFT JOIN strutture_accoglienza s ON n.struttura_id = s.id 
        WHERE n.event_id = ? AND n.comitato_id = ? 
        ORDER BY n.id DESC
    ");
    $stCsv->execute([$eventId, $activeTenantId]);
    $rows = $stCsv->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
}

if (isset($_GET['action']) && $_GET['action'] === 'export_pdf') {
    if (ob_get_length()) { ob_clean(); }
    User::audit('censimento_export_pdf', 'censimento', $eventId);
    require_once __DIR__ . '/classes/GeemPdf.php';
    $pdf = new GeemPdf('L', 'Censimento Popolazione', [
        'titolo_intestazione' => 'Censimento Popolazione - ' . ($event['nome'] ?? ''),
        'margine_superiore' => 55,
        'footer' => 'GEEM Hub - Censimento Popolazione',
    ]);
    $pdf->setIntestazioneTabella(
        ['Codice', 'Referente', 'Telefono', 'Tot.', 'Triage', 'Stato', 'Struttura Assegnata'],
        [33, 64, 36, 14, 20, 41, 69]
    );
    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 8.5);

    $stPdf = $pdo->prepare("
        SELECT n.*, s.nome as nome_struttura 
        FROM nuclei_familiari n 
        LEFT JOIN strutture_accoglienza s ON n.struttura_id = s.id 
        WHERE n.event_id = ? AND n.comitato_id = ? 
        ORDER BY FIELD(n.priorita_triage, 'P1', 'P2', 'P3'), n.id DESC
    ");
    $stPdf->execute([$eventId, $activeTenantId]);
    $rows = $stPdf->fetchAll(PDO::FETCH_ASSOC);

    $w = [33, 64, 36, 14, 20, 41, 69];
    $rowH = 8; 

    if (count($rows) > 0) {
        foreach ($rows as $row) {
            $pdf->SetX(10);
            $pdf->SetDrawColor(150, 150, 150);
            $pdf->SetLineWidth(0.3);
            
            $pdf->SetTextColor(29, 29, 31);
            $pdf->Cell($w[0], $rowH, $row['codice_nucleo'], 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[1], $rowH, htmlspecialchars($row['referente_cognome'] . ' ' . $row['referente_nome']), 1, 0, 'L', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[2], $rowH, htmlspecialchars($row['referente_telefono']), 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[3], $rowH, (int)$row['num_componenti'], 1, 0, 'C', false, '', 0, false, 'M', 'M');
            
            if ($row['priorita_triage'] === 'P1') {
                $pdf->SetTextColor(220, 38, 38);
            } elseif ($row['priorita_triage'] === 'P2') {
                $pdf->SetTextColor(217, 119, 6);
            } elseif ($row['priorita_triage'] === 'P3') {
                $pdf->SetTextColor(37, 99, 235);
            }
            $pdf->SetFont('', 'B');
            $pdf->Cell($w[4], $rowH, $row['priorita_triage'], 1, 0, 'C', false, '', 0, false, 'M', 'M');
            
            $pdf->SetTextColor(29, 29, 31);
            $pdf->SetFont('', '');
            $pdf->Cell($w[5], $rowH, htmlspecialchars($row['stato']), 1, 0, 'C', false, '', 0, false, 'M', 'M');
            $pdf->Cell($w[6], $rowH, htmlspecialchars($row['nome_struttura'] ?? '-'), 1, 0, 'L', false, '', 0, false, 'M', 'M');
            
            $pdf->Ln();
        }
    } else {
        $pdf->SetX(10);
        $pdf->Cell(array_sum($w), 8, 'Nessun nucleo familiare censito', 1, 1, 'C');
    }

    $pdf->Output('censimento_popolazione_' . date('Y-m-d') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
    exit;
}

function calcolaTriage($elettromedicali, $ossigeno, $disabilita, $gravidanza, $neonati) {
    if ($elettromedicali || $ossigeno || $neonati) {
        return 'P1';
    }
    if ($disabilita || $gravidanza) {
        return 'P2';
    }
    return 'P3';
}

$action = $_GET['action'] ?? 'index';
$editId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isVolunteer) {
        $error = "Accesso negato: il tuo profilo è in sola lettura.";
    } else {
        $token = $_POST['csrf_token'] ?? '';
        if (!hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
            $error = "Sessione non valida o richiesta CSRF bloccata.";
        } else {
            $postAction = $_POST['action'] ?? '';

            if ($postAction === 'crea') {
                if (!$canCreate) {
                    $error = "Non hai i permessi necessari per censire nuovi nuclei.";
                } else {
                    $cognome = trim($_POST['referente_cognome'] ?? '');
                    $nome = trim($_POST['referente_nome'] ?? '');
                    $telefono = trim($_POST['referente_telefono'] ?? '');
                    $maggiorenni = max(1, (int)($_POST['num_maggiorenni'] ?? 1));
                    $minori = max(0, (int)($_POST['num_minori'] ?? 0));
                    $componenti = $maggiorenni + $minori;
                    $statoIniziale = $_POST['stato_iniziale'] ?? 'IN ATTESA';
                    $note = trim($_POST['note'] ?? '');

                    if (!in_array($statoIniziale, ['IN ATTESA', 'AUTONOMO'])) {
                        $statoIniziale = 'IN ATTESA';
                    }

                    $ele = isset($_POST['has_elettromedicali']) ? 1 : 0;
                    $oss = isset($_POST['has_ossigeno']) ? 1 : 0;
                    $dis = isset($_POST['has_disabilita']) ? 1 : 0;
                    $gra = isset($_POST['has_gravidanza']) ? 1 : 0;
                    $neo = isset($_POST['has_neonati']) ? 1 : 0;
                    $ani = isset($_POST['has_animali']) ? 1 : 0;

                    $priorita = calcolaTriage($ele, $oss, $dis, $gra, $neo);
                    $codiceNucleo = 'NUC-' . strtoupper(substr(md5(uniqid()), 0, 6));

                    if ($cognome !== '' && $nome !== '' && $telefono !== '') {
                        $stmt = $pdo->prepare("
                            INSERT INTO nuclei_familiari 
                            (event_id, comitato_id, codice_nucleo, referente_cognome, referente_nome, referente_telefono, num_maggiorenni, num_minori, num_componenti, priorita_triage, has_elettromedicali, has_ossigeno, has_disabilita, has_gravidanza, has_neonati, has_animali, stato, note) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([$eventId, $activeTenantId, $codiceNucleo, $cognome, $nome, $telefono, $maggiorenni, $minori, $componenti, $priorita, $ele, $oss, $dis, $gra, $neo, $ani, $statoIniziale, $note]);
                        $message = "Nucleo $codiceNucleo censito con successo in stato $statoIniziale. Priorità: $priorita";
                    } else {
                        $error = "Nome, Cognome e Telefono del referente sono tutti obbligatori.";
                    }
                }
            } elseif ($postAction === 'modifica') {
                if (!$canModify) {
                    $error = "Non hai i permessi necessari per modificare i dati del nucleo.";
                } else {
                    $id = (int)($_POST['id'] ?? 0);
                    $cognome = trim($_POST['referente_cognome'] ?? '');
                    $nome = trim($_POST['referente_nome'] ?? '');
                    $telefono = trim($_POST['referente_telefono'] ?? '');
                    $maggiorenni = max(1, (int)($_POST['num_maggiorenni'] ?? 1));
                    $minori = max(0, (int)($_POST['num_minori'] ?? 0));
                    $componentiNuovi = $maggiorenni + $minori;
                    $note = trim($_POST['note'] ?? '');

                    $ele = isset($_POST['has_elettromedicali']) ? 1 : 0;
                    $oss = isset($_POST['has_ossigeno']) ? 1 : 0;
                    $dis = isset($_POST['has_disabilita']) ? 1 : 0;
                    $gra = isset($_POST['has_gravidanza']) ? 1 : 0;
                    $neo = isset($_POST['has_neonati']) ? 1 : 0;
                    $ani = isset($_POST['has_animali']) ? 1 : 0;

                    $priorita = calcolaTriage($ele, $oss, $dis, $gra, $neo);

                    $stCur = $pdo->prepare("SELECT * FROM nuclei_familiari WHERE id = ? AND event_id = ? AND comitato_id = ?");
                    $stCur->execute([$id, $eventId, $activeTenantId]);
                    $cur = $stCur->fetch(PDO::FETCH_ASSOC);

                    if ($cur && $cognome !== '' && $nome !== '' && $telefono !== '') {
                        $canUpdateRecord = true;

                        if (!empty($cur['struttura_id']) && in_array($cur['stato'], ['ASSEGNATO', 'ASSENTE TEMPORANEO'])) {
                            $delta = $componentiNuovi - (int)$cur['num_componenti'];
                            if ($delta > 0) {
                                $stS = $pdo->prepare("
                                    SELECT s.capienza_massima, 
                                    COALESCE(SUM(n.num_componenti), 0) as posti_occupati
                                    FROM strutture_accoglienza s
                                    LEFT JOIN nuclei_familiari n ON s.id = n.struttura_id AND n.stato IN ('ASSEGNATO', 'ASSENTE TEMPORANEO')
                                    WHERE s.id = ? AND s.event_id = ? AND s.comitato_id = ?
                                    GROUP BY s.id
                                ");
                                $stS->execute([$cur['struttura_id'], $eventId, $activeTenantId]);
                                $strutturaInfo = $stS->fetch(PDO::FETCH_ASSOC);

                                if ($strutturaInfo) {
                                    $postiLiberi = $strutturaInfo['capienza_massima'] - $strutturaInfo['posti_occupati'];
                                    if ($postiLiberi < $delta) {
                                        $canUpdateRecord = false;
                                        $error = "Impossibile aumentare i componenti: la struttura assegnata non ha capienza sufficiente per i $delta posti aggiuntivi.";
                                    }
                                }
                            }
                        }

                        if ($canUpdateRecord) {
                            $stmt = $pdo->prepare("
                                UPDATE nuclei_familiari 
                                SET referente_cognome = ?, referente_nome = ?, referente_telefono = ?, num_maggiorenni = ?, num_minori = ?, num_componenti = ?, priorita_triage = ?, has_elettromedicali = ?, has_ossigeno = ?, has_disabilita = ?, has_gravidanza = ?, has_neonati = ?, has_animali = ?, note = ? 
                                WHERE id = ? AND event_id = ? AND comitato_id = ?
                            ");
                            $stmt->execute([$cognome, $nome, $telefono, $maggiorenni, $minori, $componentiNuovi, $priorita, $ele, $oss, $dis, $gra, $neo, $ani, $note, $id, $eventId, $activeTenantId]);
                            $message = "Scheda del nucleo aggiornata con successo. Nuova priorità triage: $priorita";
                            header('Location: censimento.php');
                            exit;
                        }
                    } else {
                        $error = "Nome, Cognome e Telefono sono obbligatori per completare la modifica.";
                    }
                }
            } elseif ($postAction === 'assegna_struttura') {
                if (!$canModify) {
                    $error = "Non hai i permessi necessari per assegnare la struttura.";
                } else {
                    $nucleoId = (int)($_POST['nucleo_id'] ?? 0);
                    $strutturaId = (int)($_POST['struttura_id'] ?? 0);

                    $stN = $pdo->prepare("SELECT * FROM nuclei_familiari WHERE id = ? AND event_id = ? AND comitato_id = ?");
                    $stN->execute([$nucleoId, $eventId, $activeTenantId]);
                    $nucleo = $stN->fetch(PDO::FETCH_ASSOC);

                    $stS = $pdo->prepare("
                        SELECT s.*, 
                        (s.capienza_massima - COALESCE(SUM(n.num_componenti), 0)) AS posti_liberi 
                        FROM strutture_accoglienza s 
                        LEFT JOIN nuclei_familiari n ON s.id = n.struttura_id AND n.stato IN ('ASSEGNATO', 'ASSENTE TEMPORANEO') 
                        WHERE s.id = ? AND s.event_id = ? AND s.comitato_id = ?
                        GROUP BY s.id
                    ");
                    $stS->execute([$strutturaId, $eventId, $activeTenantId]);
                    $struttura = $stS->fetch(PDO::FETCH_ASSOC);

                    if ($nucleo && $struttura) {
                        if ($struttura['posti_liberi'] < $nucleo['num_componenti']) {
                            $error = "Capienza insufficiente nella struttura selezionata.";
                        } else {
                            $pdo->prepare("UPDATE nuclei_familiari SET struttura_id = ?, stato = 'ASSEGNATO' WHERE id = ? AND event_id = ? AND comitato_id = ?")->execute([$strutturaId, $nucleoId, $eventId, $activeTenantId]);
                            $message = "Nucleo assegnato alla struttura d'accoglienza.";
                        }
                    }
                }
            } elseif ($postAction === 'cambia_stato') {
                if (!$canModify) {
                    $error = "Non hai i permessi necessari per modificare lo stato.";
                } else {
                    $nucleoId = (int)($_POST['nucleo_id'] ?? 0);
                    $nuovoStato = $_POST['nuovo_stato'] ?? '';
                    $statiValidi = ['IN ATTESA', 'ASSEGNATO', 'ASSENTE TEMPORANEO', 'AUTONOMO', 'SOSPESO', 'ARCHIVIATO'];
                    
                    if ($nucleoId > 0 && in_array($nuovoStato, $statiValidi)) {
                        $extraQuery = "";
                        if (in_array($nuovoStato, ['AUTONOMO', 'ARCHIVIATO'])) {
                            $extraQuery = ", struttura_id = NULL";
                        }
                        $pdo->prepare("UPDATE nuclei_familiari SET stato = ? $extraQuery WHERE id = ? AND event_id = ? AND comitato_id = ?")->execute([$nuovoStato, $nucleoId, $eventId, $activeTenantId]);
                        $message = "Stato operativo aggiornato in $nuovoStato.";
                    }
                }
            }
        }
    }
}

$editRow = null;
if ($action === 'edit' && $editId > 0 && $canModify) {
    $st = $pdo->prepare("SELECT * FROM nuclei_familiari WHERE id = ? AND event_id = ? AND comitato_id = ?");
    $st->execute([$editId, $eventId, $activeTenantId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC);
}

$strutture = $pdo->prepare("
    SELECT s.*, 
    COALESCE(SUM(CASE WHEN n.stato IN ('ASSEGNATO', 'ASSENTE TEMPORANEO') THEN n.num_componenti ELSE 0 END), 0) as posti_occupati
    FROM strutture_accoglienza s
    LEFT JOIN nuclei_familiari n ON s.id = n.struttura_id
    WHERE s.event_id = ? AND s.comitato_id = ?
    GROUP BY s.id
");
$strutture->execute([$eventId, $activeTenantId]);
$elencoStrutture = $strutture->fetchAll(PDO::FETCH_ASSOC);

$nuclei = $pdo->prepare("
    SELECT n.*, s.nome as nome_struttura 
    FROM nuclei_familiari n 
    LEFT JOIN strutture_accoglienza s ON n.struttura_id = s.id 
    WHERE n.event_id = ? AND n.comitato_id = ? 
    ORDER BY FIELD(n.priorita_triage, 'P1', 'P2', 'P3'), n.id DESC
");
$nuclei->execute([$eventId, $activeTenantId]);
$elencoNuclei = $nuclei->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Censimento Popolazione • GEEM Hub</title>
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
            --p1-color: #dc2626;
            --p2-color: #d97706;
            --p3-color: #2563eb;
        }

        

        

        

        

        

        

        

        
        
        
        
        
        
        
        
        
        
        
        
        

        
        

        .nuclei-grid { display: flex; flex-direction: column; gap: 15px; }
        
        .nucleo-card {
            background: white;
            border-radius: 14px;
            padding: 18px;
            border: 1px solid var(--border-color);
            box-shadow: 0 2px 8px rgba(0,0,0,0.02);
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .nucleo-card.p1 { border-left: 6px solid var(--p1-color); }
        .nucleo-card.p2 { border-left: 6px solid var(--p2-color); }
        .nucleo-card.p3 { border-left: 6px solid var(--p3-color); }

        .card-header-flex { display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px; }
        .badge-triage { padding: 4px 10px; border-radius: 20px; color: white; font-weight: 700; font-size: 0.75rem; }
        .badge-p1 { background: var(--p1-color); }
        .badge-p2 { background: var(--p2-color); }
        .badge-p3 { background: var(--p3-color); }

        .flags-container { display: flex; flex-wrap: wrap; gap: 6px; }
        .flag-tag { background: #e5e7eb; padding: 4px 8px; border-radius: 6px; font-size: 0.75rem; font-weight: 600; color: #374151; }

        .note-box { background: #fafafa; border: 1px dashed var(--border-color); padding: 10px; border-radius: 8px; font-size: 0.85rem; color: #374151; }

        
        

        
        
        
        
        
        
        
        
        
        textarea.form-control { resize: vertical; min-height: 80px; }
        

        .triage-checkbox-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; margin-bottom: 15px; }
        .toggle-btn { display: flex; align-items: center; justify-content: space-between; background: #f1f3f5; padding: 10px 12px; border-radius: 8px; cursor: pointer; font-size: 0.85rem; font-weight: 600; }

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
            .action-bar, .search-box, .app-navbar, .btn-small, select, form { display: none !important; }
            body { background: white; padding: 0; }
            .command-wrapper { max-width: 100%; margin: 0; padding: 0; }
            .card-panel { box-shadow: none; border: none; padding: 0; }
        }
    </style>
    <script>
        function calcolaTotale() {
            let mag = parseInt(document.getElementById('num_maggiorenni').value) || 0;
            let min = parseInt(document.getElementById('num_minori').value) || 0;
            document.getElementById('num_componenti_display').value = mag + min;
        }
    </script>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Censimento Popolazione</h1>
            <p class="subtitle">Evento: <strong><?= htmlspecialchars($event['nome']) ?></strong> &bull; Registrazione rapida sfollati e smistamento logistico.</p>
        </div>
        
        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="action-bar">
            <div class="action-group">
                <?php if (!$isVolunteer): ?>
                    <?php if ($canCreate): ?>
                        <button type="button" class="btn" onclick="openModal('createModal')">+ Nuovo Nucleo Familiare</button>
                    <?php endif; ?>
                    <a href="strutture.php" class="btn btn-secondary">&#127976; Gestione Strutture</a>
                <?php else: ?>
                    <span style="font-size: 0.85rem; color: var(--text-muted); font-style: italic;">Profilo in sola lettura.</span>
                <?php endif; ?>
            </div>
            <div class="action-group">
                <a href="censimento.php?action=export_csv" class="btn btn-success">&#128228; Esporta CSV</a>
                <a href="censimento.php?action=export_pdf" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary">Anteprima PDF</a> <a href="censimento.php?action=export_pdf&download=1" download data-no-loading class="btn btn-secondary">Scarica PDF</a>
            </div>
        </div>

        <input type="text" id="searchNuclei" class="search-box" placeholder="Cerca per codice, cognome, nome, telefono o stato...">

        <div class="card-panel">
            <div class="nuclei-grid" id="nucleiContainer">
                <?php if (empty($elencoNuclei)): ?>
                    <div class="u-empty-state">Nessun nucleo familiare censito.</div>
                <?php else: ?>
                    <?php foreach ($elencoNuclei as $n): 
                        $pClass = strtolower($n['priorita_triage']);
                    ?>
                        <div class="nucleo-card <?= $pClass ?>" data-search="<?= htmlspecialchars(strtolower($n['referente_cognome'] . ' ' . $n['referente_nome'] . ' ' . $n['codice_nucleo'] . ' ' . $n['referente_telefono'] . ' ' . $n['stato'])) ?>">
                            <div class="card-header-flex">
                                <div>
                                    <h3 style="font-size: 1.1rem; color: var(--text-main); font-weight: 700;">
                                        <?= htmlspecialchars($n['referente_cognome'] . ' ' . $n['referente_nome']) ?> 
                                        <span style="color:var(--text-muted); font-size:0.85rem; font-weight:normal;">(<?= htmlspecialchars($n['codice_nucleo']) ?>)</span>
                                    </h3>
                                    <div style="font-size: 0.85rem; color: var(--text-muted); margin-top: 4px;">
                                        Adulti: <strong><?= (int)$n['num_maggiorenni'] ?></strong> &bull; Minori: <strong><?= (int)$n['num_minori'] ?></strong> &bull; Totale: <strong><?= (int)$n['num_componenti'] ?></strong> &bull; Tel: <strong><?= htmlspecialchars($n['referente_telefono']) ?></strong>
                                    </div>
                                </div>
                                <span class="badge-triage badge-<?= $pClass ?>"><?= $n['priorita_triage'] ?></span>
                            </div>

                            <div class="flags-container">
                                <?php if ($n['has_elettromedicali']): ?><span class="flag-tag">&#9889; Elettromedicali</span><?php endif; ?>
                                <?php if ($n['has_ossigeno']): ?><span class="flag-tag">&#129440; Ossigeno</span><?php endif; ?>
                                <?php if ($n['has_disabilita']): ?><span class="flag-tag">&#129497; Disabilità</span><?php endif; ?>
                                <?php if ($n['has_gravidanza']): ?><span class="flag-tag">&#129303; Gravidanza</span><?php endif; ?>
                                <?php if ($n['has_neonati']): ?><span class="flag-tag">&#128118; Neonato</span><?php endif; ?>
                                <?php if ($n['has_animali']): ?><span class="flag-tag">&#128062; Animali</span><?php endif; ?>
                            </div>

                            <?php if (!empty($n['note'])): ?>
                                <div class="note-box">
                                    <strong>Note:</strong> <?= htmlspecialchars($n['note']) ?>
                                </div>
                            <?php endif; ?>

                            <div style="font-size: 0.85rem; color: var(--text-main);">
                                Stato: <strong><?= htmlspecialchars($n['stato']) ?></strong> 
                                <?php if ($n['nome_struttura']): ?>
                                    &bull; Alloggiato presso: <strong><?= htmlspecialchars($n['nome_struttura']) ?></strong>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isVolunteer && $canModify): ?>
                            <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center; border-top: 1px solid #eaeaea; padding-top: 10px; margin-top: 4px;">
                                <a href="censimento.php?action=edit&id=<?= $n['id'] ?>" class="btn-small btn-edit">Modifica Scheda</a>

                                <?php if ($n['stato'] === 'IN ATTESA'): ?>
                                    <form method="POST" style="display:flex; gap:6px; flex-grow: 1;">
                                        <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                        <input type="hidden" name="action" value="assegna_struttura">
                                        <input type="hidden" name="nucleo_id" value="<?= $n['id'] ?>">
                                        <select name="struttura_id" class="form-control" style="font-size:0.85rem; padding:6px 10px;" required>
                                            <option value="" disabled selected>Seleziona Struttura Compatibile...</option>
                                            <?php foreach ($elencoStrutture as $s): 
                                                $postiLiberi = $s['capienza_massima'] - $s['posti_occupati'];
                                                $incompatibile = false;

                                                if (($n['has_elettromedicali'] || $n['has_ossigeno']) && !$s['has_generatore']) $incompatibile = true;
                                                if ($n['has_disabilita'] && !$s['has_accessibilita']) $incompatibile = true;
                                                if ($n['has_animali'] && !$s['accetta_animali']) $incompatibile = true;
                                            ?>
                                            <option value="<?= $s['id'] ?>" <?= ($postiLiberi < $n['num_componenti'] || $incompatibile) ? 'disabled' : '' ?>>
                                                <?= htmlspecialchars($s['nome']) ?> (Liberi: <?= $postiLiberi ?>/<?= $s['capienza_massima'] ?>) <?= $incompatibile ? '&#10060; Non Idonea' : '' ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button type="submit" class="btn btn-small btn-edit" style="padding:6px 12px; font-size:0.82rem;">Assegna</button>
                                    </form>
                                <?php endif; ?>

                                <form method="POST" style="display:flex; gap:6px;">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="cambia_stato">
                                    <input type="hidden" name="nucleo_id" value="<?= $n['id'] ?>">
                                    <select name="nuovo_stato" class="form-control" style="font-size:0.8rem; padding:6px 10px;" onchange="this.form.submit()">
                                        <option value="" disabled selected>Cambia Stato Operativo...</option>
                                        <option value="IN ATTESA" <?= $n['stato'] === 'IN ATTESA' ? 'disabled' : '' ?>>In Attesa di Alloggio</option>
                                        <option value="ASSENTE TEMPORANEO" <?= $n['stato'] === 'ASSENTE TEMPORANEO' ? 'disabled' : '' ?>>Assente Temporaneo</option>
                                        <option value="AUTONOMO" <?= $n['stato'] === 'AUTONOMO' ? 'disabled' : '' ?>>Sistemazione Autonoma</option>
                                        <option value="ARCHIVIATO" <?= $n['stato'] === 'ARCHIVIATO' ? 'disabled' : '' ?>>Rientrato / Archiviato</option>
                                    </select>
                                </form>
                            </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if (!$isVolunteer && ($canCreate || ($canModify && $action === 'edit'))): ?>
    <div id="createModal" class="modal-overlay <?= ($action === 'edit') ? 'active' : '' ?>">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('createModal')">&times;</button>
            <h2 class="u-section-heading"><?= $editRow ? 'Modifica Scheda Nucleo ' . htmlspecialchars($editRow['codice_nucleo']) : 'Nuovo Censimento Nucleo Familiare' ?></h2>
            
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                <input type="hidden" name="action" value="<?= $editRow ? 'modifica' : 'crea' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= $editRow['id'] ?>">
                <?php endif; ?>

                <div class="section-title u-mt-0">Anagrafica Referente</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Cognome Referente *</label>
                        <input type="text" name="referente_cognome" class="form-control" value="<?= htmlspecialchars($editRow['referente_cognome'] ?? '') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Nome Referente *</label>
                        <input type="text" name="referente_nome" class="form-control" value="<?= htmlspecialchars($editRow['referente_nome'] ?? '') ?>" required>
                    </div>
                    <div class="form-group u-grid-full">
                        <label>Telefono Reperibile *</label>
                        <input type="tel" name="referente_telefono" class="form-control" value="<?= htmlspecialchars($editRow['referente_telefono'] ?? '') ?>" placeholder="Numero telefonico obbligatorio" required>
                    </div>
                </div>

                <div class="section-title">Composizione Nucleo Familiare</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Maggiorenni *</label>
                        <input type="number" id="num_maggiorenni" name="num_maggiorenni" class="form-control" min="1" value="<?= htmlspecialchars($editRow['num_maggiorenni'] ?? '1') ?>" oninput="calcolaTotale()" required>
                    </div>
                    <div class="form-group">
                        <label>Minori</label>
                        <input type="number" id="num_minori" name="num_minori" class="form-control" min="0" value="<?= htmlspecialchars($editRow['num_minori'] ?? '0') ?>" oninput="calcolaTotale()">
                    </div>
                    <div class="form-group u-grid-full">
                        <label>Totale Componenti Calcolato</label>
                        <input type="number" id="num_componenti_display" class="form-control" value="<?= htmlspecialchars($editRow['num_componenti'] ?? '1') ?>" readonly style="background:#e5e7eb; font-weight:bold;">
                    </div>
                    <?php if (!$editRow): ?>
                    <div class="form-group u-grid-full">
                        <label>Destinazione e Necessità *</label>
                        <select name="stato_iniziale" class="form-control" style="font-weight: 600;" required>
                            <option value="IN ATTESA" selected>IN ATTESA DI ASSEGNAZIONE (Richiede posto letto)</option>
                            <option value="AUTONOMO">SISTEMAZIONE AUTONOMA (Presso parenti o amici)</option>
                        </select>
                    </div>
                    <?php endif; ?>
                </div>

                <div class="section-title">Flag Triage Sanitario e Logistico</div>
                <div class="triage-checkbox-grid">
                    <label class="toggle-btn"><input type="checkbox" name="has_elettromedicali" value="1" <?= ($editRow && !empty($editRow['has_elettromedicali'])) ? 'checked' : '' ?>> Elettromedicali</label>
                    <label class="toggle-btn"><input type="checkbox" name="has_ossigeno" value="1" <?= ($editRow && !empty($editRow['has_ossigeno'])) ? 'checked' : '' ?>> Ossigeno</label>
                    <label class="toggle-btn"><input type="checkbox" name="has_disabilita" value="1" <?= ($editRow && !empty($editRow['has_disabilita'])) ? 'checked' : '' ?>> Disabilità Motoria</label>
                    <label class="toggle-btn"><input type="checkbox" name="has_gravidanza" value="1" <?= ($editRow && !empty($editRow['has_gravidanza'])) ? 'checked' : '' ?>> Gravidanza</label>
                    <label class="toggle-btn"><input type="checkbox" name="has_neonati" value="1" <?= ($editRow && !empty($editRow['has_neonati'])) ? 'checked' : '' ?>> Neonati (&lt;30gg)</label>
                    <label class="toggle-btn"><input type="checkbox" name="has_animali" value="1" <?= ($editRow && !empty($editRow['has_animali'])) ? 'checked' : '' ?>> Animali al seguito</label>
                </div>

                <div class="section-title">Note e Dettagli Speciali</div>
                <div class="form-group u-mb-25">
                    <label>Note Generali / Allergie / Personale in Ricerca</label>
                    <textarea name="note" class="form-control" placeholder="Note rilevanti sul nucleo..."><?= htmlspecialchars($editRow['note'] ?? '') ?></textarea>
                </div>

                <div class="u-flex-gap">
                    <button type="submit" class="btn"><?= $editRow ? 'Aggiorna Scheda' : 'Registra Nucleo' ?></button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('createModal')">Annulla</button>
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
                window.location.href = 'censimento.php';
            }
        }

        document.getElementById('searchNuclei').addEventListener('input', function() {
            let filter = this.value.toLowerCase().trim();
            let cards = document.querySelectorAll('#nucleiContainer .nucleo-card');
            cards.forEach(card => {
                let text = card.getAttribute('data-search');
                card.style.display = text.includes(filter) ? '' : 'none';
            });
        });
    </script>
</body>
</html>
