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

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

$msg = '';
$msg_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canOperate) {
        $msg_error = "Accesso negato: il tuo profilo è in sola lettura.";
    } else {
        $action = $_POST['action'] ?? '';

        if ($action === 'apri_manutenzione') {
            $articolo_id = (int)($_POST['articolo_id'] ?? 0);
            $seriale_id = (int)($_POST['seriale_id'] ?? 0);
            $volontario_segnalante_id = (int)($_POST['volontario_segnalante_id'] ?? 0);
            $descrizione_guasto = trim($_POST['descrizione_guasto'] ?? '');

            $stmtCheckArt = $pdo->prepare("SELECT id FROM articoli WHERE id = ? AND comitato_id = ?");
            $stmtCheckArt->execute([$articolo_id, $activeTenantId]);
            $stmtCheckVol = $pdo->prepare("SELECT id FROM volunteers WHERE id = ? AND comitato_id = ? AND archived_at IS NULL");
            $stmtCheckVol->execute([$volontario_segnalante_id, $activeTenantId]);
            if (!$stmtCheckArt->fetchColumn() || !$stmtCheckVol->fetchColumn()) {
                $msg_error = "Articolo o volontario non appartenenti al comitato attivo.";
            }
            if ($seriale_id > 0) {
                $stmtCheckSer = $pdo->prepare("SELECT s.articolo_id FROM articoli_seriali s JOIN articoli a ON a.id = s.articolo_id WHERE s.id = ? AND a.comitato_id = ?");
                $stmtCheckSer->execute([$seriale_id, $activeTenantId]);
                if ((int)$stmtCheckSer->fetchColumn() !== $articolo_id) {
                    $msg_error = "Il seriale selezionato non appartiene all'articolo indicato.";
                }
            }
            if ($msg_error === '' && $articolo_id > 0 && $volontario_segnalante_id > 0 && !empty($descrizione_guasto)) {
                try {
                    $pdo->beginTransaction();

                    $stmtM = $pdo->prepare("
                        INSERT INTO manutenzioni (articolo_id, seriale_id, volontario_segnalante_id, descrizione_guasto, stato_riparazione, data_apertura)
                        VALUES (?, ?, ?, ?, 'aperta', NOW())
                    ");
                    $stmtM->execute([$articolo_id, $seriale_id ?: null, $volontario_segnalante_id, $descrizione_guasto]);

                    $stmtCheckArt = $pdo->prepare("SELECT id FROM articoli WHERE id = ? AND comitato_id = ?");
            $stmtCheckArt->execute([$articolo_id, $activeTenantId]);
            $stmtCheckVol = $pdo->prepare("SELECT id FROM volunteers WHERE id = ? AND comitato_id = ? AND archived_at IS NULL");
            $stmtCheckVol->execute([$volontario_segnalante_id, $activeTenantId]);
            if (!$stmtCheckArt->fetchColumn() || !$stmtCheckVol->fetchColumn()) {
                $msg_error = "Articolo o volontario non appartenenti al comitato attivo.";
            }
            if ($seriale_id > 0) {
                        $pdo->prepare("UPDATE articoli_seriali SET stato = 'guasto', note_stato = ? WHERE id = ?")->execute([$descrizione_guasto, $seriale_id]);
                    }

                    $manutenzioneId = (int)$pdo->lastInsertId();
                    $pdo->commit();
                    User::audit('magazzino_manutenzione_aperta', 'manutenzioni', $manutenzioneId, 'Articolo ID: ' . $articolo_id . ' | Seriale ID: ' . ($seriale_id ?: 'generico'));
                    $msg = "Scheda di manutenzione registrata a nome del volontario selezionato.";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $msg_error = "Errore apertura manutenzione: " . $e->getMessage();
                }
            } elseif ($msg_error === '') {
                $msg_error = "Seleziona l'articolo, il volontario segnalante e inserisci la descrizione del guasto.";
            }
        } elseif ($action === 'aggiorna_stato_manutenzione') {
            $manutenzione_id = (int)($_POST['manutenzione_id'] ?? 0);
            $nuovo_stato = in_array($_POST['stato_riparazione'] ?? '', ['aperta', 'in_corso', 'risolta', 'dismesso'], true) ? $_POST['stato_riparazione'] : '';

            if ($nuovo_stato === 'dismesso' && !WarehouseAccess::canDismiss()) {
                $msg_error = "Accesso negato: la dismissione è riservata a Disaster Manager e Amministratore.";
            } elseif ($manutenzione_id > 0 && $nuovo_stato !== '') {
                try {
                    $pdo->beginTransaction();

                    $stmtCheck = $pdo->prepare("SELECT m.* FROM manutenzioni m JOIN articoli a ON a.id = m.articolo_id WHERE m.id = ? AND a.comitato_id = ? FOR UPDATE");
                    $stmtCheck->execute([$manutenzione_id, $activeTenantId]);
                    $m = $stmtCheck->fetch(PDO::FETCH_ASSOC);

                    if ($m) {
                        if (($m['stato_riparazione'] ?? '') === 'dismesso') {
                            throw new Exception('Una scheda dismessa è definitiva e non può essere modificata.');
                        }
                        $dataChiusura = ($nuovo_stato === 'risolta' || $nuovo_stato === 'dismesso') ? date('Y-m-d H:i:s') : null;

                        $stmtUp = $pdo->prepare("UPDATE manutenzioni SET stato_riparazione = ?, data_chiusura = ? WHERE id = ?");
                        $stmtUp->execute([$nuovo_stato, $dataChiusura, $manutenzione_id]);

                        if ($m['seriale_id']) {
                            if ($nuovo_stato === 'risolta') {
                                $pdo->prepare("UPDATE articoli_seriali SET stato = 'disponibile', note_stato = 'Riparato e Collaudato' WHERE id = ?")->execute([$m['seriale_id']]);
                            } elseif ($nuovo_stato === 'aperta') {
                                $pdo->prepare("UPDATE articoli_seriali SET stato = 'guasto' WHERE id = ?")->execute([$m['seriale_id']]);
                            } elseif ($nuovo_stato === 'in_corso') {
                                $pdo->prepare("UPDATE articoli_seriali SET stato = 'manutenzione' WHERE id = ?")->execute([$m['seriale_id']]);
                            } elseif ($nuovo_stato === 'dismesso') {
                                $pdo->prepare("UPDATE articoli_seriali SET stato = 'guasto', note_stato = 'DISMESSO / ROTTAMATO' WHERE id = ?")->execute([$m['seriale_id']]);
                                $pdo->prepare("UPDATE articoli SET giacenza_attuale = GREATEST(0, giacenza_attuale - 1) WHERE id = ?")->execute([$m['articolo_id']]);
                            }
                        }

                        $pdo->commit();
                        User::audit('magazzino_manutenzione_stato', 'manutenzioni', $manutenzione_id, 'Stato: ' . ($m['stato_riparazione'] ?? '') . ' → ' . $nuovo_stato);
                        $msg = "Stato della riparazione aggiornato con successo.";
                    }
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $msg_error = "Errore aggiornamento manutenzione: " . $e->getMessage();
                }
            }
        }
    }
}

$articoli = [];
$serialiGuasti = [];
$volontari = [];
$manutenzioni = [];

try {
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stmtA = $pdo->prepare("SELECT id, nome FROM articoli WHERE comitato_id = ? ORDER BY nome ASC");
        $stmtA->execute([$activeTenantId]);
        $articoli = $stmtA->fetchAll(PDO::FETCH_ASSOC);

        $stmtS = $pdo->prepare("
            SELECT s.id, s.numero_seriale, a.nome AS nome_articolo
            FROM articoli_seriali s
            JOIN articoli a ON s.articolo_id = a.id
            WHERE a.comitato_id = ?
            ORDER BY a.nome ASC, s.numero_seriale ASC
        ");
        $stmtS->execute([$activeTenantId]);
        $serialiGuasti = $stmtS->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $stmtV->execute([$activeTenantId]);
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtM = $pdo->prepare("
            SELECT m.*, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM manutenzioni m
            JOIN articoli a ON m.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON m.seriale_id = s.id
            LEFT JOIN volunteers v ON m.volontario_segnalante_id = v.id
            WHERE a.comitato_id = ?
            ORDER BY m.data_apertura DESC
        ");
        $stmtM->execute([$activeTenantId]);
        $manutenzioni = $stmtM->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtA = $pdo->query("SELECT id, nome FROM articoli ORDER BY nome ASC");
        $articoli = $stmtA->fetchAll(PDO::FETCH_ASSOC);

        $stmtS = $pdo->query("
            SELECT s.id, s.numero_seriale, a.nome AS nome_articolo
            FROM articoli_seriali s
            JOIN articoli a ON s.articolo_id = a.id
            ORDER BY a.nome ASC, s.numero_seriale ASC
        ");
        $serialiGuasti = $stmtS->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->query("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtM = $pdo->query("
            SELECT m.*, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM manutenzioni m
            JOIN articoli a ON m.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON m.seriale_id = s.id
            LEFT JOIN volunteers v ON m.volontario_segnalante_id = v.id
            ORDER BY m.data_apertura DESC
        ");
        $manutenzioni = $stmtM->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Manutenzioni e Guasti • GEEM Hub</title>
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
            max-width: 1200px; 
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

        .form-grid { display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 20px; margin-bottom: 20px; }
        
        
        

        
        
        
        

        
        

        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; min-width: 700px; white-space: nowrap; }
        
        

        .badge { padding: 5px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-aperta { background: #fef2f2; color: #991b1b; }
        .badge-in_corso { background: #fef3c7; color: #92400e; }
        .badge-risolta { background: #dcfce7; color: #166534; }
        .badge-dismesso { background: #334155; color: #ffffff; }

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
            <h1>Gestione Guasti, Riparazioni e Dismissioni</h1>
        </div>

        <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <?php if ($canOperate): ?>
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:20px; color:var(--text-main);">Apri Nuova Scheda di Segnalazione Guasto</h2>
                <form method="POST">
<?= geem_csrf_field() ?>
                    <input type="hidden" name="action" value="apri_manutenzione">

                    <div class="form-grid">
                        <div class="form-group">
                            <label>Volontario Segnalante *</label>
                            <select name="volontario_segnalante_id" class="form-control" required>
                                <option value="">-- Seleziona Volontario --</option>
                                <?php foreach ($volontari as $v): ?>
                                    <option value="<?= $v['id'] ?>"><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Articolo *</label>
                            <select name="articolo_id" class="form-control" required>
                                <option value="">-- Seleziona Articolo --</option>
                                <?php foreach ($articoli as $a): ?>
                                    <option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Numero Seriale (Se applicabile)</label>
                            <select name="seriale_id" class="form-control">
                                <option value="0">-- Generico / Nessun Seriale --</option>
                                <?php foreach ($serialiGuasti as $s): ?>
                                    <option value="<?= $s['id'] ?>">
                                        <?= htmlspecialchars($s['nome_articolo']) ?> | SN: <?= htmlspecialchars($s['numero_seriale']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="form-group u-mb-20">
                        <label>Descrizione del Guasto / Anomalia *</label>
                        <textarea name="descrizione_guasto" class="form-control" required placeholder="Descrivi il malfunzionamento riscontrato..."></textarea>
                    </div>

                    <div style="display:flex; gap:10px; flex-wrap:wrap;">
                        <button type="submit" class="btn">Segnala Guasto</button>
                        <a href="magazzino.php" class="btn btn-secondary">Torna al Magazzino</a>
                    </div>
                </form>
            </div>
        <?php endif; ?>

        <div class="card-panel">
            <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">Registro Manutenzioni e Interventi Tecnici</h2>
            <div class="table-responsive">
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data</th>
                            <th>Articolo e Seriale</th>
                            <th>Segnalato da</th>
                            <th>Guasto Riscontrato</th>
                            <th>Stato Scheda</th>
                            <th>Azione / Cambio Stato</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($manutenzioni)): ?>
                            <tr><td colspan="6" class="u-text-muted">Nessuna manutenzione registrata.</td></tr>
                        <?php else: ?>
                            <?php foreach ($manutenzioni as $m): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($m['data_apertura'])) ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($m['nome_articolo']) ?></strong><br>
                                        <small style="font-family:monospace; color:var(--text-muted);">SN: <?= htmlspecialchars($m['numero_seriale'] ?: 'Generico') ?></small>
                                    </td>
                                    <td><strong><?= htmlspecialchars(($m['vol_cognome'] || $m['vol_nome']) ? ($m['vol_cognome'] . ' ' . $m['vol_nome']) : 'Non specificato') ?></strong></td>
                                    <td><?= htmlspecialchars($m['descrizione_guasto']) ?></td>
                                    <td><span class="badge badge-<?= $m['stato_riparazione'] ?>"><?= strtoupper(htmlspecialchars($m['stato_riparazione'])) ?></span></td>
                                    <td>
                                        <?php if ($canOperate): ?>
                                            <form method="POST" style="display:flex; gap:6px; align-items:center;">
<?= geem_csrf_field() ?>
                                                <input type="hidden" name="action" value="aggiorna_stato_manutenzione">
                                                <input type="hidden" name="manutenzione_id" value="<?= $m['id'] ?>">
                                                <select name="stato_riparazione" class="form-control" style="width:130px; margin:0; padding:6px 8px;">
                                                    <option value="aperta" <?= $m['stato_riparazione'] === 'aperta' ? 'selected' : '' ?>>Aperta</option>
                                                    <option value="in_corso" <?= $m['stato_riparazione'] === 'in_corso' ? 'selected' : '' ?>>In Corso</option>
                                                    <option value="risolta" <?= $m['stato_riparazione'] === 'risolta' ? 'selected' : '' ?>>Risolta</option>
                                                    <?php if ($canManage): ?><option value="dismesso" <?= $m['stato_riparazione'] === 'dismesso' ? 'selected' : '' ?>>Dismesso</option><?php endif; ?>
                                                </select>
                                                <button type="submit" class="btn" style="padding:6px 12px; font-size:0.8rem;">Salva</button>
                                            </form>
                                        <?php else: ?>
                                            <span class="u-text-muted">-</span>
                                        <?php endif; ?>
                                    </td>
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
