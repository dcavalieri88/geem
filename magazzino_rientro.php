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

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

$msg_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canOperate) {
        $msg_error = "Accesso negato: il tuo profilo è in sola lettura.";
    } elseif (isset($_POST['action']) && $_POST['action'] === 'registra_rientro') {
        $ddt_riga_id = (int)($_POST['ddt_riga_id'] ?? 0);
        $volontario_ricevente_id = (int)($_POST['volontario_ricevente_id'] ?? 0);
        $quantita_rientrata = (int)($_POST['quantita_rientrata'] ?? 0);
        $esito = in_array($_POST['esito_rientro'] ?? '', ['integro', 'danneggiato', 'smarrito'], true) ? $_POST['esito_rientro'] : '';
        $note_danno = trim($_POST['note_danno'] ?? '');

        if ($ddt_riga_id > 0 && $volontario_ricevente_id > 0 && $quantita_rientrata > 0 && $esito !== '') {
            try {
                $pdo->beginTransaction();

                $stmtR = $pdo->prepare("
                    SELECT dr.*, a.tipo_gestione, a.e_consumabile 
                    FROM ddt_righe dr
                    JOIN articoli a ON dr.articolo_id = a.id
                    JOIN ddt d ON d.id = dr.ddt_id
                    WHERE dr.id = ? AND d.comitato_id = ? AND a.comitato_id = ? FOR UPDATE
                ");
                $stmtR->execute([$ddt_riga_id, $activeTenantId, $activeTenantId]);
                $riga = $stmtR->fetch(PDO::FETCH_ASSOC);

                if (!$riga) {
                    throw new Exception('Riga DDT non trovata.');
                }
                if ($riga) {
                    if ($riga['seriale_id'] && $quantita_rientrata !== 1) {
                        throw new Exception('Per un pezzo serializzato la quantità di rientro deve essere 1.');
                    }
                    $daRientrare = $riga['quantita_uscita'] - $riga['quantita_rientrata'];
                    if ($quantita_rientrata > $daRientrare) {
                        throw new Exception("La quantità rientrata supera la quantità ancora in missione.");
                    }

                    $stmtRientro = $pdo->prepare("INSERT INTO rientri (ddt_id, volontario_ricevente_id, data_rientro) VALUES (?, ?, NOW())");
                    $stmtRientro->execute([$riga['ddt_id'], $volontario_ricevente_id]);
                    $rientroId = $pdo->lastInsertId();

                    $stmtRigaIns = $pdo->prepare("
                        INSERT INTO rientri_righe (rientro_id, ddt_riga_id, articolo_id, seriale_id, quantita_rientrata, esito_rientro, note_danno)
                        VALUES (?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmtRigaIns->execute([$rientroId, $ddt_riga_id, $riga['articolo_id'], $riga['seriale_id'], $quantita_rientrata, $esito, $note_danno]);

                    $pdo->prepare("UPDATE ddt_righe SET quantita_rientrata = quantita_rientrata + ? WHERE id = ?")->execute([$quantita_rientrata, $ddt_riga_id]);

                    if ($riga['seriale_id']) {
                        if ($esito === 'integro') {
                            $pdo->prepare("UPDATE articoli_seriali SET stato = 'disponibile', note_stato = NULL WHERE id = ?")->execute([$riga['seriale_id']]);
                        } elseif ($esito === 'danneggiato') {
                            $pdo->prepare("UPDATE articoli_seriali SET stato = 'guasto', note_stato = ? WHERE id = ?")->execute([$note_danno ?: 'Danneggiato al rientro', $riga['seriale_id']]);
                            $pdo->prepare("INSERT INTO manutenzioni (articolo_id, seriale_id, volontario_segnalante_id, descrizione_guasto, data_apertura) VALUES (?, ?, ?, ?, NOW())")->execute([$riga['articolo_id'], $riga['seriale_id'], $volontario_ricevente_id, $note_danno ?: 'Danneggiato al rientro']);
                        } elseif ($esito === 'smarrito') {
                            $pdo->prepare("UPDATE articoli_seriali SET stato = 'smarrito', note_stato = ? WHERE id = ?")->execute([$note_danno ?: 'Smarrito durante la missione', $riga['seriale_id']]);
                        }
                    } else {
                        if ($esito === 'integro') {
                            $pdo->prepare("UPDATE articoli SET giacenza_attuale = giacenza_attuale + ? WHERE id = ?")->execute([$quantita_rientrata, $riga['articolo_id']]);
                        } elseif ($esito === 'danneggiato') {
                            $pdo->prepare("INSERT INTO manutenzioni (articolo_id, volontario_segnalante_id, descrizione_guasto, data_apertura) VALUES (?, ?, ?, NOW())")->execute([$riga['articolo_id'], $volontario_ricevente_id, "Rientrati " . $quantita_rientrata . " pezzi danneggiati: " . ($note_danno ?: 'Nessun dettaglio')]);
                        }
                    }

                    $stmtCheckDdt = $pdo->prepare("
                        SELECT SUM(dr.quantita_uscita) as total_out, SUM(dr.quantita_rientrata) as total_in
                        FROM ddt_righe dr
                        JOIN articoli a ON dr.articolo_id = a.id
                        WHERE dr.ddt_id = ? AND a.e_consumabile = 0
                    ");
                    $stmtCheckDdt->execute([$riga['ddt_id']]);
                    $cRes = $stmtCheckDdt->fetch(PDO::FETCH_ASSOC);

                    if ($cRes['total_in'] >= $cRes['total_out']) {
                        $pdo->prepare("UPDATE ddt SET stato_ddt = 'chiuso' WHERE id = ?")->execute([$riga['ddt_id']]);
                        $pdo->commit();
                        User::audit('magazzino_rientro_registrato', 'ddt_righe', $ddt_riga_id, 'Esito: ' . $esito . ' | Quantità: ' . $quantita_rientrata . ' | DDT chiuso');
                        header("Location: magazzino.php");
                        exit;
                    } else {
                        $pdo->prepare("UPDATE ddt SET stato_ddt = 'parziale' WHERE id = ?")->execute([$riga['ddt_id']]);
                        $pdo->commit();
                        User::audit('magazzino_rientro_registrato', 'ddt_righe', $ddt_riga_id, 'Esito: ' . $esito . ' | Quantità: ' . $quantita_rientrata . ' | DDT parziale');
                        header("Location: magazzino_rientro.php?ddt_id=" . $riga['ddt_id']);
                        exit;
                    }
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $msg_error = "Errore durante la registrazione del rientro: " . $e->getMessage();
            }
        } else {
            $msg_error = "Seleziona il volontario ricevente e specifica una quantità valida.";
        }
    }
}

$ddtAperti = [];
$volontari = [];
try {
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stmtDdt = $pdo->prepare("
            SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome 
            FROM ddt d
            LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
            WHERE d.stato_ddt IN ('aperto', 'parziale') AND d.comitato_id = ?
            ORDER BY d.id DESC
        ");
        $stmtDdt->execute([$activeTenantId]);
        $ddtAperti = $stmtDdt->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $stmtV->execute([$activeTenantId]);
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtDdt = $pdo->query("
            SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome 
            FROM ddt d
            LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
            WHERE d.stato_ddt IN ('aperto', 'parziale')
            ORDER BY d.id DESC
        ");
        $ddtAperti = $stmtDdt->fetchAll(PDO::FETCH_ASSOC);

        $stmtV = $pdo->query("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);
    }

    foreach ($ddtAperti as &$d) {
        $stmtItems = $pdo->prepare("
            SELECT dr.quantita_uscita, a.nome AS nome_articolo, s.numero_seriale
            FROM ddt_righe dr
            JOIN articoli a ON dr.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON dr.seriale_id = s.id
            WHERE dr.ddt_id = ?
        ");
        $stmtItems->execute([$d['id']]);
        $items = $stmtItems->fetchAll(PDO::FETCH_ASSOC);
        
        $summaryArr = [];
        foreach ($items as $it) {
            $str = $it['quantita_uscita'] . 'x ' . $it['nome_articolo'];
            if (!empty($it['numero_seriale'])) {
                $str .= ' (SN: ' . $it['numero_seriale'] . ')';
            }
            $summaryArr[] = $str;
        }
        $d['contenuto_sintetico'] = implode(', ', $summaryArr);
    }
    unset($d);

} catch (Throwable $e) {}

$ddtSelezionatoId = (int)($_GET['ddt_id'] ?? 0);
$righeDaRientrare = [];
$ddtDettaglio = null;

if ($ddtSelezionatoId > 0) {
    $stmtRighe = $pdo->prepare("
        SELECT dr.*, a.nome AS nome_articolo, a.e_consumabile, s.numero_seriale
        FROM ddt_righe dr
        JOIN articoli a ON dr.articolo_id = a.id
        LEFT JOIN articoli_seriali s ON dr.seriale_id = s.id
        WHERE dr.ddt_id = ? AND (dr.quantita_uscita - dr.quantita_rientrata) > 0 AND a.e_consumabile = 0
    ");
    $stmtRighe->execute([$ddtSelezionatoId]);
    $righeDaRientrare = $stmtRighe->fetchAll(PDO::FETCH_ASSOC);

    if (empty($righeDaRientrare)) {
        header("Location: magazzino.php");
        exit;
    }

    $stmtDdtDet = $pdo->prepare("
        SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome
        FROM ddt d
        LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
        WHERE d.id = ?
    ");
    $stmtDdtDet.execute([$ddtSelezionatoId]);
    $ddtDettaglio = $stmtDdtDet->fetch(PDO::FETCH_ASSOC);
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rientro Materiali • GEEM Hub</title>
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

        
        
        

        
        
        
        

        

        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; min-width: 750px; white-space: nowrap; }
        
        

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 10px; margin: 15px auto; }
            .card-panel { padding: 15px; border-radius: 12px; }
            .card-panel div[style*="display:grid"] { grid-template-columns: 1fr !important; }
            .card-panel form[style*="display:flex"] { flex-direction: column; }
            .btn { width: 100%; box-sizing: border-box; justify-content: center; }
            .form-control { font-size: 16px !important; }
        }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Modulo Rientro e Check In Materiale</h1>
        </div>

        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <div class="card-panel">
            <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">1. Seleziona Documento di Trasporto (DDT) da Riconciliare</h2>
            <form method="GET" style="margin-top:15px; display:flex; gap:10px; flex-wrap:wrap;">
                <select name="ddt_id" class="form-control" required style="flex:1; min-width:280px; font-size:0.9rem;">
                    <option value="">-- Seleziona DDT in Missione --</option>
                    <?php foreach ($ddtAperti as $d): ?>
                        <option value="<?= $d['id'] ?>" <?= $d['id'] === $ddtSelezionatoId ? 'selected' : '' ?>>
                            <?= htmlspecialchars($d['numero_ddt']) ?> | Dest: <?= htmlspecialchars($d['destinatario'] ?: $d['destinazione']) ?> | Materiali: [<?= htmlspecialchars($d['contenuto_sintetico']) ?>]
                        </option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn" style="background:#0284c7; white-space:nowrap;">Carica Materiali</button>
            </form>
        </div>

        <?php if ($ddtSelezionatoId > 0 && $ddtDettaglio && !empty($righeDaRientrare)): ?>
            <div class="card-panel" style="background:#f8fafc; border-left:4px solid #0284c7;">
                <h3 style="font-size:1rem; color:#0284c7; margin-bottom:10px;">Riepilogo Documento Selezionato</h3>
                <div style="display:grid; grid-template-columns: 1fr 1fr 1fr; gap:12px; font-size:0.9rem;">
                    <div><strong>Numero DDT:</strong> <?= htmlspecialchars($ddtDettaglio['numero_ddt']) ?></div>
                    <div><strong>Destinatario:</strong> <?= htmlspecialchars($ddtDettaglio['destinatario'] ?: 'N/D') ?></div>
                    <div><strong>Responsabile Carico:</strong> <?= htmlspecialchars($ddtDettaglio['vol_cognome'] . ' ' . $ddtDettaglio['vol_nome']) ?></div>
                    <div><strong>Data Uscita:</strong> <?= date('d/m/Y H:i', strtotime($ddtDettaglio['data_uscita'])) ?></div>
                    <div><strong>Causale:</strong> <?= htmlspecialchars($ddtDettaglio['causale_trasporto'] ?: 'N/D') ?></div>
                    <div><strong>Destinazione:</strong> <?= htmlspecialchars($ddtDettaglio['destinazione']) ?></div>
                </div>
            </div>

            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">2. Spunta Materiali in Rientro</h2>
                <div class="table-responsive">
                    <table class="table-custom">
                        <thead>
                            <tr>
                                <th>Articolo</th>
                                <th>Seriale Pezzo</th>
                                <th>Volontario Ricevente</th>
                                <th>Ancora Fuori</th>
                                <th>Q.tà Rientro</th>
                                <th>Stato Rientro</th>
                                <th>Note Guasto</th>
                                <th>Azione</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($righeDaRientrare as $r): ?>
                                <?php $residuo = $r['quantita_uscita'] - $r['quantita_rientrata']; ?>
                                <tr>
                                    <form method="POST">
<?= geem_csrf_field() ?>
                                        <input type="hidden" name="action" value="registra_rientro">
                                        <input type="hidden" name="ddt_riga_id" value="<?= $r['id'] ?>">
                                        
                                        <td><strong><?= htmlspecialchars($r['nome_articolo']) ?></strong></td>
                                        <td class="u-mono"><?= htmlspecialchars($r['numero_seriale'] ?: 'Generico') ?></td>
                                        <td>
                                            <select name="volontario_ricevente_id" class="form-control" style="width:160px; padding:6px 8px;" required>
                                                <option value="">-- Seleziona --</option>
                                                <?php foreach ($volontari as $v): ?>
                                                    <option value="<?= $v['id'] ?>"><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td><strong style="color:#991b1b; font-size:1rem;"><?= $residuo ?></strong></td>
                                        <td>
                                            <input type="number" name="quantita_rientrata" class="form-control" value="<?= $r['numero_seriale'] ? 1 : $residuo ?>" min="1" max="<?= $residuo ?>" style="width:70px; padding:6px 8px; font-weight:bold;">
                                        </td>
                                        <td>
                                            <select name="esito_rientro" class="form-control" style="width:120px; padding:6px 8px;">
                                                <option value="integro">Integro</option>
                                                <option value="danneggiato">Danneggiato</option>
                                                <option value="smarrito">Smarrito</option>
                                            </select>
                                        </td>
                                        <td>
                                            <input type="text" name="note_danno" class="form-control" placeholder="Note eventuale anomalia" style="padding:6px 8px;">
                                        </td>
                                        <td>
                                            <button type="submit" class="btn" style="padding:6px 14px; font-size:0.85rem;" <?= !$canOperate ? 'disabled' : '' ?>>Conferma</button>
                                        </td>
                                    </form>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>
    </div>
</body>
</html>
