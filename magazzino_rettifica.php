<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
header('Content-Type: text/html; charset=utf-8');
ini_set('display_errors', 0);
error_reporting(E_ALL);

if (file_exists(__DIR__ . '/classes/DB.php')) { require_once __DIR__ . '/classes/DB.php'; }
if (file_exists(__DIR__ . '/classes/User.php')) { require_once __DIR__ . '/classes/User.php'; }
require_once __DIR__ . '/classes/Tenant.php';
require_once __DIR__ . '/classes/WarehouseAccess.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$activeTenantId = Tenant::getCurrentId() ?? 1;

$userId = (int)$_SESSION['user_id'];
WarehouseAccess::requireView();
$isVolunteer = User::isReadOnly();
$canOperate = WarehouseAccess::canOperate();
$canManage = WarehouseAccess::canManage();
$canExport = WarehouseAccess::canExport();
$canRettificare = WarehouseAccess::canAdjustStock();

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

try {
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS rettifiche_giacenze (
            id INT AUTO_INCREMENT PRIMARY KEY,
            articolo_id INT NOT NULL,
            volontario_id INT NULL,
            giacenza_precedente INT NOT NULL,
            giacenza_nuova INT NOT NULL,
            differenza INT NOT NULL,
            causale VARCHAR(100) NULL,
            note TEXT NULL,
            data_rettifica DATETIME NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
    ");
} catch (Throwable $e) {}

$msg = '';
$msg_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canRettificare) {
        $msg_error = "Accesso negato: il tuo profilo non è autorizzato ad applicare rettifiche d'inventario.";
    } elseif (isset($_POST['action']) && $_POST['action'] === 'applica_rettifica') {
        $articolo_id = (int)($_POST['articolo_id'] ?? 0);
        $volontario_id = (int)($_POST['volontario_id'] ?? 0);
        $nuova_giacenza = (int)($_POST['nuova_giacenza'] ?? -1);
        $causale = trim($_POST['causale'] ?? 'Inventario Periodico (Conteggio Sede)');
        $note = trim($_POST['note'] ?? '');

        if ($articolo_id > 0 && $volontario_id > 0 && $nuova_giacenza >= 0) {
            try {
                $pdo->beginTransaction();

                $stmtA = $pdo->prepare("SELECT giacenza_attuale, nome FROM articoli WHERE id = ? AND comitato_id = ? FOR UPDATE");
                $stmtA->execute([$articolo_id, $activeTenantId]);
                $art = $stmtA->fetch(PDO::FETCH_ASSOC);

                $stmtVol = $pdo->prepare("SELECT id FROM volunteers WHERE id = ? AND comitato_id = ? AND archived_at IS NULL");
                $stmtVol->execute([$volontario_id, $activeTenantId]);
                if (!$stmtVol->fetchColumn()) throw new Exception("Volontario non appartenente al comitato attivo.");
                if ($art) {
                    $giacenza_prec = (int)$art['giacenza_attuale'];
                    $differenza = $nuova_giacenza - $giacenza_prec;

                    $pdo->prepare("UPDATE articoli SET giacenza_attuale = ? WHERE id = ?")->execute([$nuova_giacenza, $articolo_id]);

                    $stmtIns = $pdo->prepare("
                        INSERT INTO rettifiche_giacenze (articolo_id, volontario_id, giacenza_precedente, giacenza_nuova, differenza, causale, note, data_rettifica)
                        VALUES (?, ?, ?, ?, ?, ?, ?, NOW())
                    ");
                    $stmtIns->execute([$articolo_id, $volontario_id, $giacenza_prec, $nuova_giacenza, $differenza, $causale, $note]);

                    $pdo->commit();
                    User::audit('magazzino_giacenza_rettificata', 'articoli', $articolo_id, 'Giacenza: ' . $giacenza_prec . ' → ' . $nuova_giacenza . ' | Causale: ' . $causale . ' | Note: ' . $note);
                    $msg = "Rettifica giacenza registrata con successo.";
                } else {
                    throw new Exception("Articolo non trovato.");
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $msg_error = "Errore durante la rettifica: " . $e->getMessage();
            }
        } else {
            $msg_error = "Seleziona l'articolo, il volontario esecutore e inserisci una giacenza valida.";
        }
    }
}

$articoli = [];
$volontari = [];
$storicoRettifiche = [];

try {
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stmtArt = $pdo->prepare("SELECT id, nome, giacenza_attuale FROM articoli WHERE tipo_gestione = 'quantita' AND comitato_id = ? ORDER BY nome ASC");
        $stmtArt->execute([$activeTenantId]);
        $articoli = $stmtArt->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $stmtV->execute([$activeTenantId]);
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtHist = $pdo->prepare("
            SELECT r.*, a.nome AS nome_articolo, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rettifiche_giacenze r
            JOIN articoli a ON r.articolo_id = a.id
            LEFT JOIN volunteers v ON r.volontario_id = v.id
            WHERE a.comitato_id = ?
            ORDER BY r.data_rettifica DESC LIMIT 100
        ");
        $stmtHist->execute([$activeTenantId]);
        $storicoRettifiche = $stmtHist->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtArt = $pdo->query("SELECT id, nome, giacenza_attuale FROM articoli WHERE tipo_gestione = 'quantita' ORDER BY nome ASC");
        $articoli = $stmtArt->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->query("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtHist = $pdo->query("
            SELECT r.*, a.nome AS nome_articolo, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rettifiche_giacenze r
            JOIN articoli a ON r.articolo_id = a.id
            LEFT JOIN volunteers v ON r.volontario_id = v.id
            ORDER BY r.data_rettifica DESC LIMIT 100
        ");
        $storicoRettifiche = $stmtHist->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rettifica Giacenze • GEEM Hub</title>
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

        

        

        .command-wrapper { 
            max-width: 1000px; 
            margin: 30px auto; 
            padding: 0 20px;
        }

        .page-header-box { 
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(16px);
            -webkit-backdrop-filter: blur(16px);
            border: 1px solid rgba(210, 210, 215, 0.6);
            border-radius: 24px;
            padding: 24px 30px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.05);
            margin-bottom: 25px; 
            text-align: center;
        }

        

        .card-panel {
            background: var(--card-bg);
            border-radius: 16px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            border: 1px solid var(--border-color);
            padding: 25px;
            margin-bottom: 25px;
            overflow-x: auto;
        }

        
        
        
        

        
        
        
        

        
        

        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; min-width: 650px; white-space: nowrap; }
        
        

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 10px; margin: 15px auto; }
            .card-panel { padding: 15px; border-radius: 12px; }
            .form-grid { grid-template-columns: 1fr !important; gap: 10px; }
            .btn { width: 100%; box-sizing: border-box; margin-bottom: 5px; justify-content: center; }
            .form-control { font-size: 16px !important; }
        }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Rettifica e Riallineamento Giacenze</h1>
        </div>

        <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <?php if ($canRettificare): ?>
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:20px; color:var(--text-main);">Modulo Correzione Inventario</h2>
                <form method="POST">
<?= geem_csrf_field() ?>
                    <input type="hidden" name="action" value="applica_rettifica">

                    <div class="form-grid">
                        <div class="form-group">
                            <label>Seleziona Articolo a Quantità *</label>
                            <select name="articolo_id" class="form-control" required>
                                <option value="">-- Seleziona Materiale --</option>
                                <?php foreach ($articoli as $a): ?>
                                    <option value="<?= $a['id'] ?>">
                                        <?= htmlspecialchars($a['nome']) ?> (Attuali: <?= (int)$a['giacenza_attuale'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Volontario Esecutore Conteggio *</label>
                            <select name="volontario_id" class="form-control" required>
                                <option value="">-- Seleziona Chi ha Contato --</option>
                                <?php foreach ($volontari as $v): ?>
                                    <option value="<?= $v['id'] ?>"><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-grid">
                        <div class="form-group">
                            <label>Nuova Giacenza Reale (Conteggio Fisico) *</label>
                            <input type="number" name="nuova_giacenza" class="form-control" min="0" required placeholder="0">
                        </div>
                        <div class="form-group">
                            <label>Causale Rettifica *</label>
                            <select name="causale" class="form-control" required>
                                <option value="Inventario Periodico (Conteggio Sede)" selected>Inventario Periodico (Conteggio Sede)</option>
                                <option value="Errore di Inserimento Precedente">Errore di Inserimento Precedente</option>
                                <option value="Consumo Interno / Utilizzo in Sede">Consumo Interno / Utilizzo in Sede</option>
                                <option value="Consumo / Perdita in Servizio">Consumo / Perdita in Servizio</option>
                                <option value="Materiale Scaduto o Deteriorato">Materiale Scaduto o Deteriorato</option>
                                <option value="Materiale Danneggiato">Materiale Danneggiato</option>
                                <option value="Ritrovamento / Materiale Non Censito">Ritrovamento / Materiale Non Censito</option>
                                <option value="Altro (Specificare nelle note)">Altro (Specificare nelle note)</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group u-mb-20">
                        <label>Note / Giustificazione Rettifica</label>
                        <textarea name="note" class="form-control" placeholder="Dettaglia il motivo del disallineamento..."></textarea>
                    </div>

                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <button type="submit" class="btn">Applica Rettifica Giacenza</button>
                        <a href="magazzino.php" class="btn btn-secondary">Torna al Magazzino</a>
                    </div>
                </form>
            </div>
        <?php else: ?>
            <div class="err">
                Le rettifiche dirette di giacenza sono riservate a Disaster Manager e Amministratore. L'Operatore può registrare carichi, uscite DDT, rientri e segnalazioni guasto.
            </div>
        <?php endif; ?>

        <div class="card-panel">
            <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">Registro Audit Storico Rettifiche</h2>
            <div class="table-responsive">
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data e Ora</th>
                            <th>Articolo</th>
                            <th>Operatore (Chi ha Contato)</th>
                            <th>Prec.</th>
                            <th>Nuova</th>
                            <th>Diff.</th>
                            <th>Causale</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($storicoRettifiche)): ?>
                            <tr><td colspan="8" class="u-text-muted">Nessuna rettifica registrata a sistema.</td></tr>
                        <?php else: ?>
                            <?php foreach ($storicoRettifiche as $r): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($r['data_rettifica'])) ?></td>
                                    <td><strong><?= htmlspecialchars($r['nome_articolo']) ?></strong></td>
                                    <td><strong><?= htmlspecialchars(($r['vol_cognome'] || $r['vol_nome']) ? ($r['vol_cognome'] . ' ' . $r['vol_nome']) : 'Non specificato') ?></strong></td>
                                    <td><?= (int)$r['giacenza_precedente'] ?></td>
                                    <td><strong><?= (int)$r['giacenza_nuova'] ?></strong></td>
                                    <td>
                                        <?php $diff = (int)$r['differenza']; ?>
                                        <strong style="color: <?= $diff > 0 ? '#166534' : ($diff < 0 ? '#991b1b' : 'var(--text-main)') ?>;">
                                            <?= $diff > 0 ? '+' . $diff : $diff ?>
                                        </strong>
                                    </td>
                                    <td><?= htmlspecialchars($r['causale']) ?></td>
                                    <td><?= htmlspecialchars($r['note'] ?: 'N/D') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</body>
</html>
