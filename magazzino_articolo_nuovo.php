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
        $nome = trim($_POST['nome'] ?? '');
        $codice_barre = trim($_POST['codice_barre'] ?? '');
        $categoria = trim($_POST['categoria'] ?? 'Attrezzatura Generica');
        $tipo_gestione = in_array($_POST['tipo_gestione'] ?? '', ['quantita', 'seriale'], true) ? $_POST['tipo_gestione'] : 'quantita';
        $e_consumabile = isset($_POST['e_consumabile']) ? 1 : 0;
        $provenienza = in_array($_POST['provenienza'] ?? '', ['acquisto', 'donazione'], true) ? $_POST['provenienza'] : 'acquisto';
        
        $numero_ddt_ingresso = trim($_POST['numero_ddt_ingresso'] ?? '');
        $data_ingresso = trim($_POST['data_ingresso'] ?? date('Y-m-d'));
        $volontario_inserimento_id = (int)($_POST['volontario_inserimento_id'] ?? 0);

        $corsia = trim($_POST['corsia'] ?? '');
        $scaffale = trim($_POST['scaffale'] ?? '');
        $ripiano = trim($_POST['ripiano'] ?? '');
        $cassetta = trim($_POST['cassetta'] ?? '');
        
        $giacenza_iniziale = (int)($_POST['giacenza_iniziale'] ?? 0);
        $seriali_raw = trim($_POST['seriali'] ?? '');

        if ($giacenza_iniziale < 0) {
            $msg_error = "La giacenza iniziale non può essere negativa.";
        } elseif (!empty($nome) && $volontario_inserimento_id > 0) {
            try {
                $pdo->beginTransaction();

                if ($codice_barre !== '') {
                    $stmtDup = $pdo->prepare("SELECT id FROM articoli WHERE codice_barre = ? AND comitato_id = ? LIMIT 1");
                    $stmtDup->execute([$codice_barre, $activeTenantId]);
                    if ($stmtDup->fetchColumn()) {
                        throw new Exception('Codice a barre già presente su un altro articolo.');
                    }
                }
                if ($tipo_gestione === 'seriale' && $seriali_raw !== '') {
                    $serialiPuliti = array_values(array_filter(array_map('trim', explode("\n", str_replace("\r", "", $seriali_raw)))));
                    if (count($serialiPuliti) !== count(array_unique(array_map('mb_strtolower', $serialiPuliti)))) {
                        throw new Exception('Hai inserito due volte lo stesso numero seriale.');
                    }
                    foreach ($serialiPuliti as $serialePulito) {
                        $stmtDupSer = $pdo->prepare("SELECT s.id FROM articoli_seriali s JOIN articoli a ON a.id = s.articolo_id WHERE (s.numero_seriale = ? OR s.codice_barre_seriale = ?) AND a.comitato_id = ? LIMIT 1");
                        $stmtDupSer->execute([$serialePulito, $serialePulito, $activeTenantId]);
                        if ($stmtDupSer->fetchColumn()) {
                            throw new Exception('Numero seriale già presente a sistema: ' . $serialePulito);
                        }
                    }
                }

                $stmtArt = $pdo->prepare("
                    INSERT INTO articoli (codice_barre, nome, categoria, tipo_gestione, e_consumabile, provenienza, corsia, scaffale, ripiano, cassetta, numero_ddt_ingresso, data_ingresso, volontario_inserimento_id, giacenza_attuale, comitato_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtArt->execute([
                    $codice_barre ?: null,
                    $nome,
                    $categoria,
                    $tipo_gestione,
                    $e_consumabile,
                    $provenienza,
                    $corsia,
                    $scaffale,
                    $ripiano,
                    $cassetta,
                    $numero_ddt_ingresso ?: null,
                    $data_ingresso ?: null,
                    $volontario_inserimento_id,
                    ($tipo_gestione === 'quantita') ? $giacenza_iniziale : 0,
                    $activeTenantId
                ]);

                $articoloId = $pdo->lastInsertId();

                if ($tipo_gestione === 'seriale' && !empty($seriali_raw)) {
                    $righeSeriali = explode("\n", str_replace("\r", "", $seriali_raw));
                    $stmtSer = $pdo->prepare("
                        INSERT INTO articoli_seriali (articolo_id, numero_seriale, codice_barre_seriale, stato)
                        VALUES (?, ?, ?, 'disponibile')
                    ");

                    $countSeriali = 0;
                    foreach ($righeSeriali as $s) {
                        $s = trim($s);
                        if ($s !== '') {
                            $stmtSer->execute([$articoloId, $s, $s]);
                            $countSeriali++;
                        }
                    }

                    $pdo->prepare("UPDATE articoli SET giacenza_attuale = ? WHERE id = ?")->execute([$countSeriali, $articoloId]);
                }

                $pdo->commit();
                User::audit('magazzino_articolo_creato', 'articoli', $articoloId, 'Articolo: ' . $nome . ' | Tipo: ' . $tipo_gestione . ' | Giacenza iniziale: ' . (($tipo_gestione === 'quantita') ? $giacenza_iniziale : 'seriali'));
                $msg = "Materiale registrato correttamente nel magazzino generale.";
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $msg_error = "Errore durante il salvataggio: " . $e->getMessage();
            }
        } else {
            $msg_error = "Il nome dell'articolo e l'operatore che effettua il carico sono campi obbligatori.";
        }
    }
}

$volontari = [];
try {
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stmtV = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $stmtV->execute([$activeTenantId]);
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtV = $pdo->query("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nuovo Articolo • GEEM Hub</title>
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
            max-width: 950px; 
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
        }

        
        
        
        
        
        
        
        
        

        .section-title { border-bottom: 1px solid #eaeaea; padding-bottom: 8px; margin: 25px 0 15px 0; color: var(--text-muted); font-size: 0.8rem; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; }

        
        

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
            <h1>Censimento e Ingresso Nuovo Materiale</h1>
        </div>

        <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <?php if ($canOperate): ?>
            <form method="POST" class="card-panel">
<?= geem_csrf_field() ?>
                <div class="section-title u-mt-0">1. Dati Generali del Bene</div>
                
                <div class="form-grid">
                    <div class="form-group">
                        <label>Nome Articolo *</label>
                        <input type="text" name="nome" class="form-control" required placeholder="Es. Generatore Diesel 10kW">
                    </div>
                    <div class="form-group">
                        <label>Codice a Barre Generico</label>
                        <input type="text" name="codice_barre" class="form-control" placeholder="Spara o digita il codice EAN">
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label>Categoria Materiale *</label>
                        <select name="categoria" class="form-control" required>
                            <option value="Sanitario e Primo Soccorso">Sanitario e Primo Soccorso</option>
                            <option value="Tende e Strutture Campali">Tende e Strutture Campali</option>
                            <option value="Elettrico e Illuminazione">Elettrico e Illuminazione</option>
                            <option value="Idraulica e Motopompe">Idraulica e Motopompe</option>
                            <option value="Telecomunicazioni e Radio">Telecomunicazioni e Radio</option>
                            <option value="DPI e Divise Operative">DPI e Divise Operative</option>
                            <option value="Logistica e Attrezzatura Meccanica">Logistica e Attrezzatura Meccanica</option>
                            <option value="Cucina e Vettovagliamento">Cucina e Vettovagliamento</option>
                            <option value="Attrezzatura Generica" selected>Attrezzatura Generica</option>
                            <option value="Altro">Altro</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Provenienza del Bene (Fiscale)</label>
                        <select name="provenienza" class="form-control">
                            <option value="acquisto">Acquistato (Proprietà Comitato)</option>
                            <option value="donazione">Donato / Comodato d'Uso</option>
                        </select>
                    </div>
                </div>

                <div class="form-grid">
                    <div class="form-group">
                        <label>Tipo Gestione *</label>
                        <select name="tipo_gestione" class="form-control" id="tipoGestioneSelect" onchange="toggleSerialeField()">
                            <option value="quantita">A Quantità Generica (Es. Prolunghe, Transenne)</option>
                            <option value="seriale">Articolo Serializzato (Singoli Pezzi Tracciabili)</option>
                        </select>
                    </div>
                    <div class="form-group" style="display:flex; align-items:center; gap:10px; margin-top:24px;">
                        <input type="checkbox" name="e_consumabile" id="e_consumabile" value="1" style="width:20px; height:20px;">
                        <label for="e_consumabile" style="margin:0; text-transform:none; color:var(--text-main);"><strong>Articolo Consumabile</strong> (Non richiede rientro)</label>
                    </div>
                </div>

                <div class="section-title">2. Riferimenti Documento d'Ingresso e Registrazione</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Rif. DDT / Fattura Ingresso</label>
                        <input type="text" name="numero_ddt_ingresso" class="form-control" placeholder="Es. DDT Fornitore N. 45/2026">
                    </div>
                    <div class="form-group">
                        <label>Data Ingresso in Sede *</label>
                        <input type="date" name="data_ingresso" class="form-control" value="<?= date('Y-m-d') ?>" required>
                    </div>
                </div>
                <div class="form-grid">
                    <div class="form-group" style="grid-column: span 2;">
                        <label>Volontario Referente Carico *</label>
                        <select name="volontario_inserimento_id" class="form-control" required>
                            <option value="">-- Seleziona Operatore --</option>
                            <?php foreach ($volontari as $v): ?>
                                <option value="<?= $v['id'] ?>"><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="section-title">3. Ubicazione Fisica in Magazzino</div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Corsia</label>
                        <input type="text" name="corsia" class="form-control" placeholder="A">
                    </div>
                    <div class="form-group">
                        <label>Scaffale</label>
                        <input type="text" name="scaffale" class="form-control" placeholder="03">
                    </div>
                </div>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Ripiano</label>
                        <input type="text" name="ripiano" class="form-control" placeholder="02">
                    </div>
                    <div class="form-group">
                        <label>Cassetta</label>
                        <input type="text" name="cassetta" class="form-control" placeholder="BOX-1">
                    </div>
                </div>

                <div class="section-title">4. Giacenza e Seriali</div>
                
                <div id="quantitaDiv" class="form-group">
                    <label>Giacenza Iniziale Disponibile</label>
                    <input type="number" name="giacenza_iniziale" class="form-control" value="1" min="0">
                </div>

                <div id="serialeDiv" class="form-group" style="display:none;">
                    <label>Inserisci Numeri di Seriale (Un seriale per riga)</label>
                    <textarea name="seriali" class="form-control" rows="5" placeholder="SN-100293&#10;SN-100294&#10;SN-100295"></textarea>
                    <small style="color:var(--text-muted); display:block; margin-top:5px;">Scrivi un solo seriale se carichi 1 pezzo. Incolla più seriali (uno per riga) per lotti dello stesso modello.</small>
                </div>

                <div style="margin-top:30px; display:flex; gap:10px; flex-wrap:wrap;">
                    <button type="submit" class="btn">Salva Articolo in Magazzino</button>
                    <a href="magazzino.php" class="btn btn-secondary">Torna al Magazzino</a>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <script>
    function toggleSerialeField() {
        const val = document.getElementById('tipoGestioneSelect').value;
        if (val === 'seriale') {
            document.getElementById('serialeDiv').style.display = 'block';
            document.getElementById('quantitaDiv').style.display = 'none';
        } else {
            document.getElementById('serialeDiv').style.display = 'none';
            document.getElementById('quantitaDiv').style.display = 'block';
        }
    }
    </script>
</body>
</html>
