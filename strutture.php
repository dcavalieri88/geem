<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

if (isset($_GET['action']) && in_array($_GET['action'], ['export_csv', 'export_pdf'], true) && !User::canUpdate()) {
    http_response_code(403);
    exit('Accesso negato: esportazione riservata a responsabili e amministratori.');
}

$pdo = DB::pdo();
$eventId = (int)$_SESSION['active_event_id'];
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

if (!$event) {
    header('Location: dashboard.php');
    exit;
}

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS strutture_accoglienza (
            id INT AUTO_INCREMENT PRIMARY KEY,
            event_id INT NOT NULL,
            nome VARCHAR(150) NOT NULL,
            indirizzo VARCHAR(255) NOT NULL,
            referente_cognome VARCHAR(100) NOT NULL,
            referente_nome VARCHAR(100) NOT NULL,
            referente_telefono VARCHAR(50) NOT NULL,
            capienza_massima INT NOT NULL DEFAULT 0,
            has_generatore TINYINT(1) DEFAULT 0,
            has_accessibilita TINYINT(1) DEFAULT 0,
            accetta_animali TINYINT(1) DEFAULT 0,
            note TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_event (event_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
    ");

    $pdo->exec("ALTER TABLE strutture_accoglienza ADD COLUMN IF NOT EXISTS referente_cognome VARCHAR(100) NOT NULL AFTER indirizzo");
    $pdo->exec("ALTER TABLE strutture_accoglienza ADD COLUMN IF NOT EXISTS referente_nome VARCHAR(100) NOT NULL AFTER referente_cognome");
    $pdo->exec("ALTER TABLE strutture_accoglienza ADD COLUMN IF NOT EXISTS referente_telefono VARCHAR(50) NOT NULL AFTER referente_nome");
} catch (Exception $e) {
    $error = "Errore durante l'allineamento del database strutture: " . $e->getMessage();
}

if (isset($_GET['action']) && $_GET['action'] === 'export_csv') {
    User::audit('strutture_export_csv', 'strutture');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=strutture_accoglienza_' . date('Y-m-d') . '.csv');
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Nome Struttura', 'Indirizzo', 'Referente Cognome', 'Referente Nome', 'Telefono', 'Capienza Massima', 'Generatore H24', 'Accessibilità Disabili', 'Accetta Animali', 'Note']);
    
    $stCsv = $pdo->prepare("SELECT nome, indirizzo, referente_cognome, referente_nome, referente_telefono, capienza_massima, has_generatore, has_accessibilita, accetta_animali, note FROM strutture_accoglienza WHERE event_id = ? ORDER BY id DESC");
    $stCsv->execute([$eventId]);
    $rows = $stCsv->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        fputcsv($output, $row);
    }
    fclose($output);
    exit;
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

            if ($postAction === 'crea' || $postAction === 'modifica') {
                $id = (int)($_POST['id'] ?? 0);
                $nome = trim($_POST['nome'] ?? '');
                $indirizzo = trim($_POST['indirizzo'] ?? '');
                $refCognome = trim($_POST['referente_cognome'] ?? '');
                $refNome = trim($_POST['referente_nome'] ?? '');
                $refTelefono = trim($_POST['referente_telefono'] ?? '');
                $capienza = max(1, (int)($_POST['capienza_massima'] ?? 0));
                $generatore = isset($_POST['has_generatore']) ? 1 : 0;
                $accessibilita = isset($_POST['has_accessibilita']) ? 1 : 0;
                $animali = isset($_POST['accetta_animali']) ? 1 : 0;
                $note = trim($_POST['note'] ?? '');

                if ($postAction === 'crea') {
                    if (!$canCreate) {
                        $error = "Non hai i permessi necessari per censire nuove strutture.";
                    } else {
                        if ($nome !== '' && $indirizzo !== '' && $refCognome !== '' && $refNome !== '' && $refTelefono !== '') {
                            $stmt = $pdo->prepare("
                                INSERT INTO strutture_accoglienza 
                                (event_id, nome, indirizzo, referente_cognome, referente_nome, referente_telefono, capienza_massima, has_generatore, has_accessibilita, accetta_animali, note) 
                                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                            ");
                            $stmt->execute([$eventId, $nome, $indirizzo, $refCognome, $refNome, $refTelefono, $capienza, $generatore, $accessibilita, $animali, $note]);
                            $message = "Struttura d'accoglienza censita con successo.";
                        } else {
                            $error = "Nome Struttura, Indirizzo e Anagrafica Referente (Nome, Cognome e Telefono) sono obbligatori.";
                        }
                    }
                } elseif ($postAction === 'modifica') {
                    if (!$canModify) {
                        $error = "Non hai i permessi necessari per modificare la struttura.";
                    } else {
                        if ($id > 0 && $nome !== '' && $indirizzo !== '' && $refCognome !== '' && $refNome !== '' && $refTelefono !== '') {
                            $stmt = $pdo->prepare("
                                UPDATE strutture_accoglienza 
                                SET nome = ?, indirizzo = ?, referente_cognome = ?, referente_nome = ?, referente_telefono = ?, capienza_massima = ?, has_generatore = ?, has_accessibilita = ?, accetta_animali = ?, note = ? 
                                WHERE id = ? AND event_id = ?
                            ");
                            $stmt->execute([$nome, $indirizzo, $refCognome, $refNome, $refTelefono, $capienza, $generatore, $accessibilita, $animali, $note, $id, $eventId]);
                            $message = "Dati della struttura aggiornati.";
                            header('Location: strutture.php');
                            exit;
                        } else {
                            $error = "Nome Struttura, Indirizzo e Anagrafica Referente sono campi obbligatori.";
                        }
                    }
                }
            } elseif ($postAction === 'elimina') {
                if (!$canModify) {
                    $error = "Non hai i permessi necessari per eliminare la struttura.";
                } else {
                    $id = (int)($_POST['id'] ?? 0);
                    
                    $checkStmt = $pdo->prepare("SELECT COUNT(*) FROM nuclei_familiari WHERE struttura_id = ? AND stato IN ('ASSEGNATO', 'ASSENTE TEMPORANEO') AND event_id = ?");
                    $checkStmt->execute([$id, $eventId]);
                    $occupanti = $checkStmt->fetchColumn();

                    if ($occupanti > 0) {
                        $error = "Impossibile eliminare una struttura con sfollati attualmente alloggiati. Riassegna prima i nuclei familiari.";
                    } else {
                        $stmt = $pdo->prepare("DELETE FROM strutture_accoglienza WHERE id = ? AND event_id = ?");
                        $stmt->execute([$id, $eventId]);
                        $message = "Struttura rimossa dal sistema.";
                    }
                }
            }
        }
    }
}

$editRow = null;
if ($action === 'edit' && $editId > 0 && $canModify) {
    $st = $pdo->prepare("SELECT * FROM strutture_accoglienza WHERE id = ? AND event_id = ?");
    $st->execute([$editId, $eventId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC);
}

$strutture = [];
try {
    $st = $pdo->prepare("
        SELECT s.*, 
        COALESCE(SUM(CASE WHEN n.stato IN ('ASSEGNATO', 'ASSENTE TEMPORANEO') THEN n.num_componenti ELSE 0 END), 0) as posti_occupati
        FROM strutture_accoglienza s
        LEFT JOIN nuclei_familiari n ON s.id = n.struttura_id
        WHERE s.event_id = ?
        GROUP BY s.id
        ORDER BY s.id DESC
    ");
    $st->execute([$eventId]);
    $strutture = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $error = "Impossibile caricare l'elenco delle strutture.";
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Strutture d'Accoglienza • GEEM Hub</title>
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
            --success-color: #166534;
            --warning-color: #d97706;
            --danger-color: #991b1b;
        }

        

        

        

        

        

        

        

        
        
        
        
        
        
        
        
        
        
        
        
        
        .btn-delete { background: var(--danger-color); border: 0; cursor: pointer; }
        
        
        
        

        .strutture-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 20px; }
        
        .struttura-card {
            background: white;
            border-radius: 14px;
            border: 1px solid var(--border-color);
            padding: 20px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            box-shadow: 0 2px 8px rgba(0,0,0,0.02);
            transition: transform 0.2s;
        }

        .struttura-card:hover { transform: translateY(-2px); border-color: var(--geem-red); }

        .capacity-bar-container { width: 100%; height: 10px; background: #e5e7eb; border-radius: 5px; overflow: hidden; margin: 12px 0; }
        .capacity-bar-fill { height: 100%; transition: width 0.3s; }

        .badge-feature { display: inline-block; background: #f1f5f9; color: #334155; padding: 4px 8px; border-radius: 6px; font-size: 0.75rem; font-weight: 600; margin-right: 4px; margin-bottom: 4px; }
        .referente-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 10px; margin-bottom: 12px; font-size: 0.85rem; }

        .msg { background: #f0fdf4; color: var(--success-color); padding: 14px 18px; border-radius: 10px; margin-bottom: 25px; border: 1px solid #bbf7d0; font-weight: 500; }
        .err { background: #fef2f2; color: var(--danger-color); padding: 14px 18px; border-radius: 10px; margin-bottom: 25px; border: 1px solid #fecaca; font-weight: 500; }

        
        
        
        
        
        
        
        
        
        textarea.form-control { resize: vertical; min-height: 80px; }
        

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 12px; margin: 15px auto; }
            .page-header-box { padding: 18px 20px; border-radius: 16px; }
            .page-header-box h1 { font-size: 1.35rem; }
            .card-panel { padding: 15px; border-radius: 14px; }
            .modal-content { padding: 20px; border-radius: 14px; }
            .form-grid { grid-template-columns: 1fr; gap: 15px; }
            .strutture-grid { grid-template-columns: 1fr; }
            .action-bar { flex-direction: column; align-items: stretch; gap: 10px; }
            .action-group { width: 100%; flex-direction: column; }
            .action-group .btn { width: 100%; justify-content: center; }
        }

        @media print {
            .action-bar, .search-box, .app-navbar, .btn-small, form { display: none !important; }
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
            <h1>Gestione Strutture d'Accoglienza</h1>
            <p class="subtitle">Evento: <strong><?= htmlspecialchars($event['nome']) ?></strong> • Mappatura capacità ricettiva e referenti in loco.</p>
        </div>
        
        <?php if ($message): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <div class="action-bar">
            <div class="action-group">
                <?php if (!$isVolunteer): ?>
                    <?php if ($canCreate): ?>
                        <button type="button" class="btn" onclick="openModal('createModal')">+ Nuova Struttura</button>
                    <?php endif; ?>
                    <a href="censimento.php" class="btn btn-secondary">📋 Torna al Censimento</a>
                <?php else: ?>
                    <span style="font-size: 0.85rem; color: var(--text-muted); font-style: italic;">Profilo in sola lettura.</span>
                <?php endif; ?>
            </div>
            <div class="action-group">
                <a href="strutture.php?action=export_csv" class="btn btn-success">📤 Esporta CSV</a>
                <button type="button" class="btn btn-secondary" onclick="window.print()">🖨️ Stampa / PDF</button>
            </div>
        </div>

        <input type="text" id="searchStrutture" class="search-box" placeholder="Cerca per nome, indirizzo o referente...">

        <div class="card-panel">
            <div class="strutture-grid" id="struttureContainer">
                <?php if (empty($strutture)): ?>
                    <div style="grid-column: 1 / -1; text-align: center; color: var(--text-muted); padding: 30px;">Nessuna struttura d'accoglienza censita per questo evento.</div>
                <?php else: ?>
                    <?php foreach ($strutture as $s): 
                        $occupati = (int)$s['posti_occupati'];
                        $massimo = (int)$s['capienza_massima'];
                        $liberi = $massimo - $occupati;
                        $percentuale = $massimo > 0 ? min(100, round(($occupati / $massimo) * 100)) : 0;
                        
                        $barColor = 'var(--success-color)';
                        if ($percentuale >= 75) $barColor = 'var(--warning-color)';
                        if ($percentuale >= 95) $barColor = 'var(--danger-color)';
                    ?>
                        <div class="struttura-card" data-search="<?= htmlspecialchars(strtolower($s['nome'] . ' ' . $s['indirizzo'] . ' ' . $s['referente_cognome'] . ' ' . $s['referente_nome'])) ?>">
                            <div>
                                <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 8px;">
                                    <h2 style="font-size: 1.15rem; color: var(--text-main); font-weight: 700;"><?= htmlspecialchars($s['nome']) ?></h2>
                                    <span style="font-size: 0.8rem; font-weight: 700; color: <?= $barColor ?>;"><?= $percentuale ?>%</span>
                                </div>
                                
                                <p style="font-size: 0.85rem; color: var(--text-muted); margin-bottom: 12px;">
                                    📍 Indirizzo: <strong><?= htmlspecialchars($s['indirizzo']) ?></strong>
                                </p>

                                <div class="referente-box">
                                    <strong>Referente sul posto:</strong><br>
                                    👤 <?= htmlspecialchars($s['referente_cognome'] . ' ' . $s['referente_nome']) ?><br>
                                    📞 Tel: <strong><?= htmlspecialchars($s['referente_telefono']) ?></strong>
                                </div>

                                <div class="capacity-bar-container">
                                    <div class="capacity-bar-fill" style="width: <?= $percentuale ?>%; background: <?= $barColor ?>;"></div>
                                </div>

                                <div style="display: flex; justify-content: space-between; font-size: 0.85rem; margin-bottom: 15px;">
                                    <span>Occupati: <strong><?= $occupati ?></strong></span>
                                    <span>Liberi: <strong><?= $liberi ?></strong> / <?= $massimo ?></span>
                                </div>

                                <div style="margin-bottom: 15px;">
                                    <?php if ($s['has_generatore']): ?><span class="badge-feature">⚡ Generatore H24</span><?php endif; ?>
                                    <?php if ($s['has_accessibilita']): ?><span class="badge-feature">🧑‍🦽 Accessibile Disabili</span><?php endif; ?>
                                    <?php if ($s['accetta_animali']): ?><span class="badge-feature">🐾 Animali Ammessi</span><?php endif; ?>
                                </div>

                                <?php if ($s['note']): ?>
                                    <p style="font-size: 0.8rem; color: var(--text-muted); background: #fafafa; padding: 8px; border-radius: 6px; margin-bottom: 15px;">
                                        <?= htmlspecialchars($s['note']) ?>
                                    </p>
                                <?php endif; ?>
                            </div>

                            <?php if (!$isVolunteer && $canModify): ?>
                            <div style="display: flex; gap: 8px; justify-content: flex-end; border-top: 1px solid #f0f0f0; padding-top: 12px; margin-top: 10px;">
                                <a href="strutture.php?action=edit&id=<?= $s['id'] ?>" class="btn-small btn-edit">Modifica</a>
                                <form method="POST" style="margin: 0;" onsubmit="return confirm('Sei sicuro di voler eliminare questa struttura?');">
                                    <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                                    <input type="hidden" name="action" value="elimina">
                                    <input type="hidden" name="id" value="<?= $s['id'] ?>">
                                    <button type="submit" class="btn-small btn-delete">Elimina</button>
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
            <h2 class="u-section-heading"><?= $editRow ? 'Modifica Struttura d\'Accoglienza' : 'Nuova Struttura d\'Accoglienza' ?></h2>
            
            <form method="POST">
                <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
                <input type="hidden" name="action" value="<?= $editRow ? 'modifica' : 'crea' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= $editRow['id'] ?>">
                <?php endif; ?>

                <div class="section-title u-mt-0">Dettagli Struttura</div>
                <div class="form-grid">
                    <div class="form-group u-grid-full">
                        <label>Nome Struttura *</label>
                        <input type="text" name="nome" class="form-control" value="<?= htmlspecialchars($editRow['nome'] ?? '') ?>" placeholder="Es. Palestra Comunale, Hub Tende Nord" required>
                    </div>
                    <div class="form-group u-grid-full">
                        <label>Indirizzo o Ubicazione *</label>
                        <input type="text" name="indirizzo" class="form-control" value="<?= htmlspecialchars($editRow['indirizzo'] ?? '') ?>" placeholder="Via e civico obbligatori" required>
                    </div>
                    <div class="form-group">
                        <label>Capienza Massima Posti *</label>
                        <input type="number" name="capienza_massima" class="form-control" min="1" value="<?= htmlspecialchars($editRow['capienza_massima'] ?? '50') ?>" required>
                    </div>
                </div>

                <div class="section-title">Anagrafica Referente in Loco</div>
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
                        <label>Telefono Referente *</label>
                        <input type="tel" name="referente_telefono" class="form-control" value="<?= htmlspecialchars($editRow['referente_telefono'] ?? '') ?>" placeholder="Numero telefonico obbligatorio" required>
                    </div>
                </div>

                <div class="section-title">Requisiti e Servizi Tecnici</div>
                <div style="margin-bottom: 20px; background: #fafafa; padding: 15px; border-radius: 8px; border: 1px solid var(--border-color);">
                    <div style="display: flex; flex-direction: column; gap: 10px;">
                        <label style="font-weight: normal; font-size: 0.9rem; display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="has_generatore" value="1" <?= ($editRow && !empty($editRow['has_generatore'])) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            <strong>Gruppo Elettrogeno / Corrente H24</strong> (Elettromedicali e ossigeno)
                        </label>
                        <label style="font-weight: normal; font-size: 0.9rem; display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="has_accessibilita" value="1" <?= ($editRow && !empty($editRow['has_accessibilita'])) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            <strong>Accessibilità Disabili / Piano Terra</strong> (Barriere architettoniche assenti)
                        </label>
                        <label style="font-weight: normal; font-size: 0.9rem; display: flex; align-items: center; gap: 8px; cursor: pointer;">
                            <input type="checkbox" name="accetta_animali" value="1" <?= ($editRow && !empty($editRow['accetta_animali'])) ? 'checked' : '' ?> style="width: 16px; height: 16px;">
                            <strong>Disponibilità Accoglienza Animali</strong>
                        </label>
                    </div>
                </div>

                <div class="section-title">Note e Dettagli Logistici</div>
                <div class="form-group u-mb-25">
                    <label>Note Operative / Orari Turni</label>
                    <textarea name="note" class="form-control" placeholder="Dettagli di accesso, orari referenti..."><?= htmlspecialchars($editRow['note'] ?? '') ?></textarea>
                </div>

                <div class="u-flex-gap">
                    <button type="submit" class="btn"><?= $editRow ? 'Aggiorna Struttura' : 'Salva Struttura' ?></button>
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
                window.location.href = 'strutture.php';
            }
        }

        document.getElementById('searchStrutture').addEventListener('input', function() {
            let filter = this.value.toLowerCase().trim();
            let cards = document.querySelectorAll('#struttureContainer .struttura-card');
            cards.forEach(card => {
                let text = card.getAttribute('data-search');
                card.style.display = text.includes(filter) ? '' : 'none';
            });
        });
    </script>
</body>
</html>