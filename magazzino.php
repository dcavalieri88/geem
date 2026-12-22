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
$activeTenantName = Tenant::getCurrentName();

$userId = (int)$_SESSION['user_id'];
WarehouseAccess::requireView();
$isVolunteer = User::isReadOnly();
$canOperate = WarehouseAccess::canOperate();
$canManage = WarehouseAccess::canManage();
$canExport = WarehouseAccess::canExport();
$canRettificare = WarehouseAccess::canAdjustStock();

try {
    $pdo = DB::pdo();
    $pdo->exec("SET NAMES utf8mb4");
} catch (Throwable $t) {
    die("<div style='font-family:sans-serif; padding:20px; color:red;'><h2>Errore Connessione DB Magazzino</h2>" . htmlspecialchars($t->getMessage()) . "</div>");
}

$articoli = [];
$ingressi = [];
$ddtEmessi = [];
$rientriGenerali = [];
$smarrimenti = [];
$manutenzioni = [];
$listingValues = ['q' => '', 'categoria' => '', 'tipo_gestione' => '', 'disponibilita' => ''];
$listingFilters = [];
$listingPerPage = 25;
$listingPage = 1;
$listingTotal = 0;
$listingTotalPages = 1;
$listingQuery = [];

try {
    require_once __DIR__ . '/classes/Listing.php';
    $listingValues = ['q' => Listing::text('q'), 'categoria' => Listing::text('categoria'), 'tipo_gestione' => Listing::text('tipo_gestione'), 'disponibilita' => Listing::text('disponibilita')];
    $listingPerPage = Listing::perPage();
    $listingPage = Listing::page();
    $listingWhere = ['1=1'];
    $listingParams = [];
    if ($listingValues['q'] !== '') {
        $listingWhere[] = "(a.nome LIKE ? OR a.codice_barre LIKE ? OR a.categoria LIKE ? OR a.numero_ddt_ingresso LIKE ? OR a.corsia LIKE ? OR a.scaffale LIKE ? OR EXISTS (SELECT 1 FROM articoli_seriali sx WHERE sx.articolo_id = a.id AND (sx.numero_seriale LIKE ? OR sx.codice_barre_seriale LIKE ?)))";
        $listingLike = Listing::like($listingValues['q']);
        $listingParams = array_merge($listingParams, array_fill(0, 8, $listingLike));
    }
    if ($listingValues['categoria'] !== '') { $listingWhere[] = 'a.categoria = ?'; $listingParams[] = $listingValues['categoria']; }
    if (in_array($listingValues['tipo_gestione'], ['quantita', 'seriale'], true)) { $listingWhere[] = 'a.tipo_gestione = ?'; $listingParams[] = $listingValues['tipo_gestione']; }
    if ($listingValues['disponibilita'] === 'disponibili') {
        $listingWhere[] = "((a.tipo_gestione <> 'seriale' AND a.giacenza_attuale > 0) OR EXISTS (SELECT 1 FROM articoli_seriali sd WHERE sd.articolo_id = a.id AND sd.stato = 'disponibile'))";
    } elseif ($listingValues['disponibilita'] === 'esauriti') {
        $listingWhere[] = "((a.tipo_gestione <> 'seriale' AND a.giacenza_attuale <= 0) OR (a.tipo_gestione = 'seriale' AND NOT EXISTS (SELECT 1 FROM articoli_seriali se WHERE se.articolo_id = a.id AND se.stato = 'disponibile')))";
    }
    $listingWhereSql = implode(' AND ', $listingWhere);
    $listingCountStmt = $pdo->prepare("SELECT COUNT(*) FROM articoli a WHERE $listingWhereSql");
    $listingCountStmt->execute($listingParams);
    $listingTotal = (int)$listingCountStmt->fetchColumn();
    $listingTotalPages = max(1, (int)ceil($listingTotal / $listingPerPage));
    $listingPage = min($listingPage, $listingTotalPages);
    $listingOffset = ($listingPage - 1) * $listingPerPage;
    $listingFilters = [
        ['name' => 'categoria', 'label' => 'Categoria', 'options' => Listing::options($pdo, 'articoli', 'categoria', $listingTenantId !== null ? 'comitato_id = ?' : '1=1', $listingTenantId !== null ? [$listingTenantId] : [])],
        ['name' => 'tipo_gestione', 'label' => 'Gestione', 'options' => [['value' => 'quantita', 'label' => 'Quantità'], ['value' => 'seriale', 'label' => 'Serializzato']]],
        ['name' => 'disponibilita', 'label' => 'Disponibilità', 'options' => [['value' => 'disponibili', 'label' => 'Disponibili'], ['value' => 'esauriti', 'label' => 'Esauriti']]],
    ];
    $listingQuery = array_merge($listingValues, ['per_pagina' => $listingPerPage]);
    $stmtArt = $pdo->prepare("
        SELECT a.*, v.nome AS vol_nome, v.cognome AS vol_cognome
        FROM articoli a
        LEFT JOIN volunteers v ON a.volontario_inserimento_id = v.id
        WHERE $listingWhereSql
        ORDER BY a.categoria ASC, a.nome ASC
        LIMIT $listingPerPage OFFSET $listingOffset
    ");
    $stmtArt->execute($listingParams);
    $articoli = $stmtArt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($articoli as &$art) {
        if ($art['tipo_gestione'] === 'seriale') {
            $stmtSer = $pdo->prepare("SELECT id, numero_seriale, stato, note_stato FROM articoli_seriali WHERE articolo_id = ?");
            $stmtSer->execute([$art['id']]);
            $art['seriali_list'] = $stmtSer->fetchAll(PDO::FETCH_ASSOC);
        } else {
            $art['seriali_list'] = [];
        }
    }
    unset($art);

    if ($hasTenantFilter) {
        $stmtIngressi = $pdo->prepare("
            SELECT a.*, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM articoli a
            LEFT JOIN volunteers v ON a.volontario_inserimento_id = v.id
            WHERE a.comitato_id = ?
            ORDER BY a.data_ingresso DESC, a.id DESC
        ");
        $stmtIngressi->execute([$activeTenantId]);
    } else {
        $stmtIngressi = $pdo->query("
            SELECT a.*, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM articoli a
            LEFT JOIN volunteers v ON a.volontario_inserimento_id = v.id
            ORDER BY a.data_ingresso DESC, a.id DESC
        ");
    }
    $ingressi = $stmtIngressi->fetchAll(PDO::FETCH_ASSOC);

    if ($hasTenantFilter) {
        $stmtDdtList = $pdo->prepare("
            SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM ddt d
            LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
            WHERE d.comitato_id = ?
            ORDER BY d.id DESC LIMIT 50
        ");
        $stmtDdtList->execute([$activeTenantId]);
    } else {
        $stmtDdtList = $pdo->query("
            SELECT d.*, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM ddt d
            LEFT JOIN volunteers v ON d.volontario_responsabile_id = v.id
            ORDER BY d.id DESC LIMIT 50
        ");
    }
    $ddtEmessi = $stmtDdtList->fetchAll(PDO::FETCH_ASSOC);

    if ($hasTenantFilter) {
        $stmtRientri = $pdo->prepare("
            SELECT rr.*, r.data_rientro, d.numero_ddt, d.destinatario, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rientri_righe rr
            JOIN rientri r ON rr.rientro_id = r.id
            JOIN ddt d ON r.ddt_id = d.id
            JOIN articoli a ON rr.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON rr.seriale_id = s.id
            LEFT JOIN volunteers v ON r.volontario_ricevente_id = v.id
            WHERE d.comitato_id = ?
            ORDER BY r.data_rientro DESC LIMIT 100
        ");
        $stmtRientri->execute([$activeTenantId]);
    } else {
        $stmtRientri = $pdo->query("
            SELECT rr.*, r.data_rientro, d.numero_ddt, d.destinatario, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rientri_righe rr
            JOIN rientri r ON rr.rientro_id = r.id
            JOIN ddt d ON r.ddt_id = d.id
            JOIN articoli a ON rr.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON rr.seriale_id = s.id
            LEFT JOIN volunteers v ON r.volontario_ricevente_id = v.id
            ORDER BY r.data_rientro DESC LIMIT 100
        ");
    }
    $rientriGenerali = $stmtRientri->fetchAll(PDO::FETCH_ASSOC);

    if ($hasTenantFilter) {
        $stmtSmarr = $pdo->prepare("
            SELECT rr.*, r.data_rientro, d.numero_ddt, d.destinatario, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rientri_righe rr
            JOIN rientri r ON rr.rientro_id = r.id
            JOIN ddt d ON r.ddt_id = d.id
            JOIN articoli a ON rr.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON rr.seriale_id = s.id
            LEFT JOIN volunteers v ON r.volontario_ricevente_id = v.id
            WHERE d.comitato_id = ? AND rr.esito_rientro = 'smarrito'
            ORDER BY r.data_rientro DESC
        ");
        $stmtSmarr->execute([$activeTenantId]);
    } else {
        $stmtSmarr = $pdo->query("
            SELECT rr.*, r.data_rientro, d.numero_ddt, d.destinatario, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM rientri_righe rr
            JOIN rientri r ON rr.rientro_id = r.id
            JOIN ddt d ON r.ddt_id = d.id
            JOIN articoli a ON rr.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON rr.seriale_id = s.id
            LEFT JOIN volunteers v ON r.volontario_ricevente_id = v.id
            WHERE rr.esito_rientro = 'smarrito'
            ORDER BY r.data_rientro DESC
        ");
    }
    $smarrimenti = $stmtSmarr->fetchAll(PDO::FETCH_ASSOC);

    if ($hasTenantFilter) {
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
    } else {
        $stmtM = $pdo->query("
            SELECT m.*, a.nome AS nome_articolo, s.numero_seriale, v.nome AS vol_nome, v.cognome AS vol_cognome
            FROM manutenzioni m
            JOIN articoli a ON m.articolo_id = a.id
            LEFT JOIN articoli_seriali s ON m.seriale_id = s.id
            LEFT JOIN volunteers v ON m.volontario_segnalante_id = v.id
            ORDER BY m.data_apertura DESC
        ");
    }
    $manutenzioni = $stmtM->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Magazzino • GEEM Hub</title>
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
            max-width: 1480px; 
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
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        

        .subtitle { 
            color: var(--text-muted); 
            font-size: 0.95rem; 
            margin-top: 4px;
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

        
        
        
        .btn { background: var(--geem-red); color: white; border: 0; padding: 10px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-flex; align-items: center; justify-content: center; gap: 6px; font-size: 0.9rem; transition: background 0.2s; }
        
        .btn-secondary { background: #4b5563; color: white; }
        
        .btn-warning { background: #d97706; color: white; }
        .btn-warning:hover { background: #b45309; }
        .btn-print { background: #0284c7; padding: 6px 12px; font-size: 0.8rem; border-radius: 6px; text-decoration: none; color: white; font-weight: 600; display: inline-block; }
        .btn-print:hover { background: #0369a1; }

        .icon-svg { width: 16px; height: 16px; fill: currentColor; display: inline-block; vertical-align: middle; }

        .tab-bar {
            display: flex;
            gap: 10px;
            margin-bottom: 25px;
            flex-wrap: wrap;
        }
        .tab-btn {
            background: #e5e7eb;
            color: #1f2937;
            border: none;
            padding: 10px 18px;
            border-radius: 8px;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: all 0.2s;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .tab-btn:hover {
            background: #d1d5db;
        }
        .tab-btn.active {
            background: var(--geem-red);
            color: white;
        }
        
        .tab-content { display: none; }
        .tab-content.active { display: block; }

        .table-custom { width: 100%; border-collapse: collapse; white-space: nowrap; }
        
        

        .badge { padding: 5px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-disponibile, .badge-integro, .badge-chiuso { background: #dcfce7; color: #166534; }
        .badge-in_uso { background: #e0f2fe; color: #0369a1; }
        .badge-manutenzione, .badge-danneggiato { background: #fef3c7; color: #92400e; }
        .badge-guasto, .badge-smarrito, .badge-aperto { background: #fef2f2; color: #991b1b; }
        
        .table-inventario { min-width: 1120px; font-size: 0.88rem; }
        .table-inventario th, .table-inventario td { padding: 9px 10px; }
        .table-inventario .col-azioni {
            position: sticky;
            right: 0;
            z-index: 2;
            width: 96px;
            min-width: 96px;
            background: #fff;
            box-shadow: -8px 0 12px -12px rgba(0,0,0,0.45);
        }
        .table-inventario thead .col-azioni { z-index: 3; background: #fafafa; }
        .table-inventario .col-articolo { min-width: 165px; max-width: 230px; white-space: normal; overflow-wrap: anywhere; }
        .table-inventario .col-categoria { min-width: 125px; max-width: 165px; white-space: normal; }
        .table-inventario .col-categoria span { display: inline-block; line-height: 1.35; }
        .table-inventario .col-seriali { width: 305px; min-width: 265px; max-width: 325px; white-space: normal; }
        .table-inventario .col-codice { min-width: 92px; max-width: 125px; white-space: normal; overflow-wrap: anywhere; }
        .table-inventario .col-documento { min-width: 128px; max-width: 165px; white-space: normal; }
        .table-inventario .col-ubicazione { min-width: 102px; max-width: 130px; white-space: normal; }
        .table-inventario .col-tipo { min-width: 102px; max-width: 130px; white-space: normal; }
        .serial-count { color: var(--text-muted); font-size: 0.78rem; font-weight: 600; margin-bottom: 6px; }
        .serial-list { display: grid; gap: 5px; }
        .serial-tag {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            border-radius: 7px;
            padding: 5px 7px 5px 9px;
            font-family: monospace;
            font-size: 0.78rem;
            line-height: 1.35;
        }
        .serial-tag .serial-value { min-width: 0; overflow-wrap: anywhere; }
        .serial-tag .badge { flex: 0 0 auto; padding: 3px 7px; font-size: 0.68rem; }

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 10px; margin: 15px auto; }
            .page-header-box { flex-direction: column; align-items: stretch; padding: 20px; border-radius: 16px; }
            .page-header-box > div { width: 100%; }
            .page-header-box .action-group { width: 100%; display: flex; flex-direction: column; gap: 10px; }
            .page-header-box .btn { width: 100%; text-align: center; justify-content: center; box-sizing: border-box; }
            .card-panel { padding: 15px; border-radius: 12px; }
            .table-inventario .col-azioni { position: static; box-shadow: none; }
            .tab-bar { flex-direction: column; gap: 8px; }
            .tab-btn { width: 100%; text-align: center; justify-content: center; box-sizing: border-box; }
        }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <div>
                <h1>Gestione Magazzino</h1>
                <p class="subtitle">Registro Materiali e Movimentazioni Generali</p>
            </div>
            
            <?php if ($canOperate): ?>
                <div class="action-group">
                    <a href="magazzino_articolo_nuovo.php" class="btn btn-secondary">
                        <svg class="icon-svg" viewBox="0 0 24 24"><path d="M19 13h-6v6h-2v-6H5v-2h6V5h2v6h6v2z"/></svg>
                        Censisci Articolo
                    </a>
                    <a href="magazzino_ddt_nuovo.php" class="btn">
                        <svg class="icon-svg" viewBox="0 0 24 24"><path d="M20 8l-8-5-8 5v10l8 5 8-5V8zm-8-2.75L17.25 8 12 10.75 6.75 8 12 5.25zM5 16.5v-6.5l6 3.25v6.75l-6-3.5zm14 0l-6 3.5v-6.75l6-3.25v6.5z"/></svg>
                        Nuova Uscita (DDT)
                    </a>
                    <a href="magazzino_rientro.php" class="btn btn-secondary">
                        <svg class="icon-svg" viewBox="0 0 24 24"><path d="M19 9h-4V3H9v6H5l7 7 7-7zM5 18v2h14v-2H5z"/></svg>
                        Rientro Materiale
                    </a>
                </div>
            <?php endif; ?>
        </div>

        <?php if (isset($_GET['modificato'])): ?>
            <div style="background:#f0fdf4;color:#166534;padding:14px 18px;border-radius:10px;margin-bottom:20px;border:1px solid #bbf7d0;font-weight:500;">Articolo corretto correttamente. Giacenza e movimenti non sono stati modificati.</div>
        <?php endif; ?>

        <div class="tab-bar">
            <button class="tab-btn active" onclick="switchTab('tab-inventario', this)">Inventario Generale</button>
            <button class="tab-btn" onclick="switchTab('tab-ingressi', this)">Registro Ingressi</button>
            <button class="tab-btn" onclick="switchTab('tab-ddt', this)">Registro DDT (Uscita)</button>
            <button class="tab-btn" onclick="switchTab('tab-rientri', this)">Registro Rientri</button>
            <button class="tab-btn" onclick="switchTab('tab-smarrimenti', this)">Smarriti</button>
            <button class="tab-btn" onclick="switchTab('tab-manutenzioni', this)">Guasti e Manutenzioni</button>
        </div>

        <div id="tab-inventario" class="tab-content active">
            <div class="card-panel">
                <div class="action-bar">
                    <h2 style="font-size: 1.1rem; color: var(--text-main);">Giacenze e Materiali A Sistema</h2>
                    <div class="action-group">
                        <?php if ($canExport): ?>
                            <a href="magazzino_export_pdf.php" target="_blank" rel="noopener" data-no-loading class="btn btn-secondary" style="font-size: 0.85rem; padding: 8px 14px;">Anteprima Inventario PDF</a> <a href="magazzino_export_pdf.php?download=1" download data-no-loading class="btn btn-secondary" style="font-size: 0.85rem; padding: 8px 14px;">Scarica Inventario PDF</a>
                        <?php endif; ?>
                        <?php if ($canRettificare): ?>
                            <a href="magazzino_rettifica.php" class="btn btn-warning" style="font-size: 0.85rem; padding: 8px 14px;">Rettifica Giacenza</a>
                        <?php endif; ?>
                    </div>
                </div>
                <?php Listing::form('magazzino.php', 'Articolo, barcode, categoria, documento o seriale', $listingValues, $listingFilters, $listingPerPage); ?>
                <table class="table-custom table-inventario">
                    <thead>
                        <tr>
                            <th>Codice / Barcode</th>
                            <th>Articolo</th>
                            <th>Categoria</th>
                            <th>Rif. Documento Ingresso</th>
                            <th>Ubicazione</th>
                            <th>Tipo Gestione</th>
                            <th>Giacenza / Seriali</th>
                            <?php if ($canManage): ?><th class="col-azioni">Azioni</th><?php endif; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($articoli)): ?>
                            <tr><td colspan="<?= $canManage ? 8 : 7 ?>" style="color:var(--text-muted);">Nessun articolo trovato con questi criteri.</td></tr>
                        <?php else: ?>
                            <?php foreach ($articoli as $a): ?>
                                <tr>
                                    <td class="col-codice u-mono"><?= htmlspecialchars($a['codice_barre'] ?: 'N/D') ?></td>
                                    <td class="col-articolo"><strong><?= htmlspecialchars($a['nome']) ?></strong></td>
                                    <td class="col-categoria"><span style="background:#e2e8f0; padding:4px 10px; border-radius:6px; font-weight:600; font-size:0.8rem;"><?= htmlspecialchars($a['categoria'] ?: 'Generico') ?></span></td>
                                    <td class="col-documento">
                                        <small style="display:block;">DDT/Fattura: <strong><?= htmlspecialchars($a['numero_ddt_ingresso'] ?: 'N/D') ?></strong></small>
                                        <small class="u-text-muted">Data: <?= $a['data_ingresso'] ? date('d/m/Y', strtotime($a['data_ingresso'])) : 'N/D' ?></small>
                                    </td>
                                    <td class="col-ubicazione">C:<?= htmlspecialchars($a['corsia'] ?: '-') ?> | S:<?= htmlspecialchars($a['scaffale'] ?: '-') ?> | R:<?= htmlspecialchars($a['ripiano'] ?: '-') ?></td>
                                    <td class="col-tipo">
                                        <?php if ($a['tipo_gestione'] === 'seriale'): ?>
                                            <span style="color:#0284c7; font-weight:600;">Serializzato</span>
                                        <?php else: ?>
                                            <span>Quantità <?= $a['e_consumabile'] ? '(Consumabile)' : '' ?></span>
                                        <?php endif; ?>
                                    </td>
                                    <td class="col-seriali">
                                        <?php if ($a['tipo_gestione'] === 'seriale'): ?>
                                            <?php if (empty($a['seriali_list'])): ?>
                                                <span class="u-text-muted">Nessun seriale</span>
                                            <?php else: ?>
                                                <div class="serial-count"><?= count($a['seriali_list']) ?> <?= count($a['seriali_list']) === 1 ? 'pezzo serializzato' : 'pezzi serializzati' ?></div>
                                                <div class="serial-list">
                                                <?php foreach ($a['seriali_list'] as $s): ?>
                                                    <div class="serial-tag">
                                                        <span class="serial-value">SN: <strong><?= htmlspecialchars($s['numero_seriale']) ?></strong></span>
                                                        <span class="badge badge-<?= $s['stato'] ?>"><?= strtoupper(htmlspecialchars($s['stato'])) ?></span>
                                                    </div>
                                                <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <strong style="font-size:1.1rem; color:#0284c7;"><?= (int)$a['giacenza_attuale'] ?></strong> pezzi
                                        <?php endif; ?>
                                    </td>
                                    <?php if ($canManage): ?>
                                        <td class="col-azioni"><a href="magazzino_articolo_modifica.php?id=<?= (int)$a['id'] ?>" class="btn-print">Modifica</a></td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                <?php Listing::pagination('magazzino.php', $listingQuery, $listingPage, $listingTotalPages, $listingTotal, 'articoli'); ?>
            </div>
        </div>

        <div id="tab-ingressi" class="tab-content">
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:15px;">Registro Ingressi e Carichi</h2>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data Carico</th>
                            <th>Riferimento Documento</th>
                            <th>Articolo Caricato</th>
                            <th>Categoria</th>
                            <th>Provenienza Fiscale</th>
                            <th>Operatore Referente</th>
                            <th>Quantità / Gestione</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ingressi)): ?>
                            <tr><td colspan="7" class="u-text-muted">Nessun documento d'ingresso registrato.</td></tr>
                        <?php else: ?>
                            <?php foreach ($ingressi as $ing): ?>
                                <tr>
                                    <td><strong><?= $ing['data_ingresso'] ? date('d/m/Y', strtotime($ing['data_ingresso'])) : 'N/D' ?></strong></td>
                                    <td style="font-family:monospace; font-weight:700; color:#0284c7;"><?= htmlspecialchars($ing['numero_ddt_ingresso'] ?: 'Senza Documento') ?></td>
                                    <td><strong><?= htmlspecialchars($ing['nome']) ?></strong></td>
                                    <td><span style="background:#e2e8f0; padding:4px 10px; border-radius:6px; font-weight:600; font-size:0.8rem;"><?= htmlspecialchars($ing['categoria'] ?: 'Generico') ?></span></td>
                                    <td><?= $ing['provenienza'] === 'donazione' ? 'Donazione / Comodato' : 'Acquisto Comitato' ?></td>
                                    <td><strong><?= htmlspecialchars(($ing['vol_cognome'] || $ing['vol_nome']) ? ($ing['vol_cognome'] . ' ' . $ing['vol_nome']) : 'N/D') ?></strong></td>
                                    <td><?= $ing['tipo_gestione'] === 'seriale' ? 'Pezzi Serializzati' : ((int)$ing['giacenza_attuale'] . ' pezzi') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="tab-ddt" class="tab-content">
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:15px;">Storico Documenti di Trasporto (DDT Uscita)</h2>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Numero DDT</th>
                            <th>Data Uscita</th>
                            <th>Causale Uscita</th>
                            <th>Responsabile Carico</th>
                            <th>Destinatario</th>
                            <th>Stato</th>
                            <th>Azione</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($ddtEmessi)): ?>
                            <tr><td colspan="7" class="u-text-muted">Nessun DDT emesso a sistema.</td></tr>
                        <?php else: ?>
                            <?php foreach ($ddtEmessi as $d): ?>
                                <tr>
                                    <td style="font-family:monospace; font-weight:700; color:#E30613;"><?= htmlspecialchars($d['numero_ddt']) ?></td>
                                    <td><?= date('d/m/Y H:i', strtotime($d['data_uscita'])) ?></td>
                                    <td><span style="background:#e0f2fe; color:#0369a1; padding:4px 10px; border-radius:6px; font-weight:600; font-size:0.8rem;"><?= htmlspecialchars($d['causale_trasporto'] ?: 'Uscita Operativa') ?></span></td>
                                    <td><strong><?= htmlspecialchars($d['vol_cognome'] . ' ' . $d['vol_nome']) ?></strong></td>
                                    <td><?= htmlspecialchars($d['destinatario'] ?: 'N/D') ?></td>
                                    <td><span class="badge badge-<?= $d['stato_ddt'] ?>"><?= strtoupper(htmlspecialchars($d['stato_ddt'])) ?></span></td>
                                    <td>
                                        <?php if ($canExport): ?>
                                            <a href="magazzino_ddt_stampa.php?id=<?= $d['id'] ?>" target="_blank" rel="noopener" data-no-loading class="btn-print">Anteprima PDF</a> <a href="magazzino_ddt_stampa.php?id=<?= $d['id'] ?>&download=1" download data-no-loading class="btn-print">Scarica PDF</a>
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

        <div id="tab-rientri" class="tab-content">
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:15px; color:#0284c7;">Registro Rientri e Check-In Materiale</h2>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data Rientro</th>
                            <th>DDT Origine</th>
                            <th>Destinatario Missione</th>
                            <th>Articolo e Seriale</th>
                            <th>Quantità</th>
                            <th>Esito Check-In</th>
                            <th>Volontario Ricevente</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($rientriGenerali)): ?>
                            <tr><td colspan="8" class="u-text-muted">Nessun rientro registrato.</td></tr>
                        <?php else: ?>
                            <?php foreach ($rientriGenerali as $rg): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($rg['data_rientro'])) ?></td>
                                    <td style="font-family:monospace; font-weight:bold; color:#E30613;"><?= htmlspecialchars($rg['numero_ddt']) ?></td>
                                    <td><?= htmlspecialchars($rg['destinatario'] ?: 'N/D') ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($rg['nome_articolo']) ?></strong>
                                        <?= $rg['numero_seriale'] ? ('<br><small class="u-mono">SN: ' . htmlspecialchars($rg['numero_seriale']) . '</small>') : '' ?>
                                    </td>
                                    <td><strong><?= (int)$rg['quantita_rientrata'] ?></strong></td>
                                    <td><span class="badge badge-<?= $rg['esito_rientro'] ?>"><?= strtoupper(htmlspecialchars($rg['esito_rientro'])) ?></span></td>
                                    <td><strong><?= htmlspecialchars(($rg['vol_cognome'] || $rg['vol_nome']) ? ($rg['vol_cognome'] . ' ' . $rg['vol_nome']) : 'N/D') ?></strong></td>
                                    <td><?= htmlspecialchars($rg['note_danno'] ?: '-') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="tab-smarrimenti" class="tab-content">
            <div class="card-panel">
                <h2 style="font-size:1.1rem; margin-bottom:15px; color:#991b1b;">Registro Materiali Smarriti</h2>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data Verbalizzazione</th>
                            <th>DDT Origine</th>
                            <th>Destinatario Missione</th>
                            <th>Articolo e Seriale</th>
                            <th>Q.tà Smarrita</th>
                            <th>Volontario Verbalizzante</th>
                            <th>Note</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($smarrimenti)): ?>
                            <tr><td colspan="7" class="u-text-muted">Nessun materiale smarrito.</td></tr>
                        <?php else: ?>
                            <?php foreach ($smarrimenti as $sm): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($sm['data_rientro'])) ?></td>
                                    <td style="font-family:monospace; font-weight:bold; color:#E30613;"><?= htmlspecialchars($sm['numero_ddt']) ?></td>
                                    <td><?= htmlspecialchars($sm['destinatario'] ?: 'N/D') ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($sm['nome_articolo']) ?></strong>
                                        <?= $sm['numero_seriale'] ? ('<br><small class="u-mono">SN: ' . htmlspecialchars($sm['numero_seriale']) . '</small>') : '' ?>
                                    </td>
                                    <td><strong style="color:#991b1b;"><?= (int)$sm['quantita_rientrata'] ?></strong></td>
                                    <td><strong><?= htmlspecialchars(($sm['vol_cognome'] || $sm['vol_nome']) ? ($sm['vol_cognome'] . ' ' . $sm['vol_nome']) : 'N/D') ?></strong></td>
                                    <td><?= htmlspecialchars($sm['note_danno'] ?: 'N/D') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="tab-manutenzioni" class="tab-content">
            <div class="card-panel">
                <div class="action-bar">
                    <h2 style="font-size:1.1rem;">Registro Guasti e Interventi Tecnici</h2>
                    <?php if ($canOperate): ?>
                        <a href="magazzino_manutenzioni.php" class="btn btn-warning" style="font-size: 0.85rem; padding: 8px 14px;">
                            Gestisci Guasto
                        </a>
                    <?php endif; ?>
                </div>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Data Aperta</th>
                            <th>Articolo e Seriale</th>
                            <th>Segnalato da</th>
                            <th>Guasto Riscontrato</th>
                            <th>Stato Riparazione</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($manutenzioni)): ?>
                            <tr><td colspan="5" class="u-text-muted">Nessuna segnalazione guasto attiva.</td></tr>
                        <?php else: ?>
                            <?php foreach ($manutenzioni as $m): ?>
                                <tr>
                                    <td><?= date('d/m/Y H:i', strtotime($m['data_apertura'])) ?></td>
                                    <td>
                                        <strong><?= htmlspecialchars($m['nome_articolo']) ?></strong>
                                        <?= $m['numero_seriale'] ? ('<br><small class="u-mono">SN: ' . htmlspecialchars($m['numero_seriale']) . '</small>') : '' ?>
                                    </td>
                                    <td><?= htmlspecialchars(($m['vol_cognome'] || $m['vol_nome']) ? ($m['vol_cognome'] . ' ' . $m['vol_nome']) : 'Non specificato') ?></td>
                                    <td><?= htmlspecialchars($m['descrizione_guasto']) ?></td>
                                    <td><span class="badge badge-<?= $m['stato_riparazione'] ?>"><?= strtoupper(htmlspecialchars($m['stato_riparazione'])) ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

    </div>

    <script>
    function switchTab(tabId, btnElement) {
        document.querySelectorAll('.tab-content').forEach(tab => tab.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
        
        document.getElementById(tabId).classList.add('active');
        btnElement.classList.add('active');
    }
    </script>
</body>
</html>
