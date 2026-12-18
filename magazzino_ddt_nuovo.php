<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
ini_set('display_errors', 0);
error_reporting(E_ALL);

if (file_exists(__DIR__ . '/classes/DB.php')) { require_once __DIR__ . '/classes/DB.php'; }
if (file_exists(__DIR__ . '/classes/User.php')) { require_once __DIR__ . '/classes/User.php'; }
require_once __DIR__ . '/classes/WarehouseAccess.php';
if (file_exists(__DIR__ . '/classes/WarehouseEngine.php')) { require_once __DIR__ . '/classes/WarehouseEngine.php'; }
require_once __DIR__ . '/classes/Tenant.php';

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

$pdo = DB::pdo();
$pdo->exec("SET NAMES utf8mb4");

// Recupero dati fiscali del tenant attivo per l'intestazione e i DDT
$tInfo = Tenant::getInfo((int)$activeTenantId);

$mittenteNomeEsteso = $tInfo['nome_esteso'] ?? ('Comitato di ' . $activeTenantName);
$mittenteIndirizzo = trim(($tInfo['indirizzo'] ?? '') . ' ' . trim(($tInfo['cap'] ?? '') . ' ' . ($tInfo['citta'] ?? '') . (!empty($tInfo['provincia']) ? ' (' . $tInfo['provincia'] . ')' : ''))) ?: 'Indirizzo sede non configurato';
$mittentePiva = trim((!empty($tInfo['partita_iva']) ? 'P.IVA ' . $tInfo['partita_iva'] . ' ' : '') . (!empty($tInfo['codice_fiscale']) ? 'C.F. ' . $tInfo['codice_fiscale'] : '')) ?: (!empty($tInfo['piva_cf']) ? 'P.IVA / C.F. ' . $tInfo['piva_cf'] : 'P.IVA / Codice Fiscale non configurato');
$mittenteSdi = $tInfo['sdi'] ?? '';

$eventId = $_SESSION['active_event_id'] ?? null;
$msg_error = '';

if (isset($_GET['lookup_barcode'])) {
    header('Content-Type: application/json; charset=utf-8');
    if (!$canOperate) {
        http_response_code(403);
        echo json_encode(['success' => false, 'message' => 'Accesso negato per il tuo profilo.']);
        exit;
    }
    $code = trim($_GET['lookup_barcode']);
    try {
        $stmtSer = $pdo->prepare("
            SELECT s.id AS seriale_id, s.numero_seriale, s.stato, a.id AS articolo_id, a.nome, a.tipo_gestione, a.giacenza_attuale
            FROM articoli_seriali s
            JOIN articoli a ON s.articolo_id = a.id
            WHERE (s.codice_barre_seriale = ? OR s.numero_seriale = ?) AND a.comitato_id = ?
        ");
        $stmtSer->execute([$code, $code, $activeTenantId]);
        $seriale = $stmtSer->fetch(PDO::FETCH_ASSOC);

        if ($seriale) {
            echo json_encode(['success' => true, 'data' => $seriale]);
            exit;
        }

        $stmtArt = $pdo->prepare("SELECT id AS articolo_id, nome, tipo_gestione, giacenza_attuale FROM articoli WHERE (codice_barre = ? OR id = ?) AND comitato_id = ?");
        $stmtArt->execute([$code, $code, $activeTenantId]);
        $articolo = $stmtArt->fetch(PDO::FETCH_ASSOC);

        if ($articolo) {
            $articolo['seriale_id'] = null;
            $articolo['numero_seriale'] = null;
            $articolo['stato'] = 'disponibile';
            echo json_encode(['success' => true, 'data' => $articolo]);
            exit;
        }

        echo json_encode(['success' => false, 'message' => 'Codice o seriale non trovato in anagrafica']);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canOperate) {
        $msg_error = "Accesso negato: il tuo profilo è in sola lettura.";
    } elseif (isset($_POST['action']) && $_POST['action'] === 'salva_ddt') {
        $responsabile_id = (int)($_POST['volontario_responsabile_id'] ?? 0);
        $destinatario = trim($_POST['destinatario'] ?? '');
        $partita_iva = trim($_POST['partita_iva'] ?? '');
        $codice_fiscale = trim($_POST['codice_fiscale'] ?? '');
        
        $dest_indirizzo = trim($_POST['dest_indirizzo'] ?? '');
        $dest_cap = trim($_POST['dest_cap'] ?? '');
        $dest_comune = trim($_POST['dest_comune'] ?? '');
        $dest_provincia = trim($_POST['dest_provincia'] ?? '');
        
        $destinazione_completa = $dest_indirizzo . ', ' . $dest_cap . ' ' . $dest_comune . ' (' . $dest_provincia . ')';
        
        $causale_trasporto = trim($_POST['causale_trasporto'] ?? 'Uscita Operativa per Emergenza');
        $note = trim($_POST['note'] ?? '');
        $articoli_scansionati = json_decode($_POST['articoli_json'] ?? '[]', true);

        $stato_ddt = ($causale_trasporto === 'Trasferimento ad altro Comitato') ? 'chiuso' : 'aperto';

        if ($responsabile_id > 0 && !empty($destinatario) && !empty($dest_indirizzo) && !empty($dest_comune) && !empty($articoli_scansionati)) {
            try {
                $pdo->beginTransaction();

                $numeroDdt = 'DDT-' . date('Ymd-His');

                $stmtDdt = $pdo->prepare("
                    INSERT INTO ddt (numero_ddt, event_id, volontario_responsabile_id, destinatario, partita_iva, codice_fiscale, destinazione, dest_indirizzo, dest_cap, dest_comune, dest_provincia, causale_trasporto, data_uscita, stato_ddt, note, comitato_id)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?)
                ");
                $stmtDdt->execute([
                    $numeroDdt, $eventId, $responsabile_id, $destinatario, $partita_iva, $codice_fiscale,
                    $destinazione_completa, $dest_indirizzo, $dest_cap, $dest_comune, $dest_provincia,
                    $causale_trasporto, $stato_ddt, $note, $activeTenantId
                ]);
                $ddtId = $pdo->lastInsertId();

                foreach ($articoli_scansionati as $item) {
                    $artId = (int)$item['articolo_id'];
                    $serId = !empty($item['seriale_id']) ? (int)$item['seriale_id'] : null;
                    $qta = (int)($item['quantita'] ?? 1);

                    WarehouseEngine::aggiungiRigaDDT($pdo, $ddtId, $artId, $serId, $qta);
                }

                if ($stato_ddt === 'chiuso') {
                    $pdo->prepare("UPDATE ddt_righe SET quantita_rientrata = quantita_uscita WHERE ddt_id = ?")->execute([$ddtId]);
                    
                    foreach ($articoli_scansionati as $item) {
                        if (!empty($item['seriale_id'])) {
                            $pdo->prepare("UPDATE articoli_seriali SET note_stato = 'Trasferito ad altro Comitato' WHERE id = ?")->execute([(int)$item['seriale_id']]);
                        }
                    }
                }

                $pdo->commit();
                User::audit('magazzino_ddt_creato', 'ddt', $ddtId, 'DDT: ' . $numeroDdt . ' | Destinatario: ' . $destinatario . ' | Righe: ' . count($articoli_scansionati));
                header("Location: magazzino.php");
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $msg_error = "Errore durante l'emissione del DDT: " . $e->getMessage();
            }
        } else {
            $msg_error = "Compila tutti i campi obbligatori (Destinatario, Indirizzo, Comune e Responsabile) e scansiona almeno un articolo.";
        }
    }
}

$volontari = [];
$tuttiArticoli = [];
try {
    if (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) {
        $stmtV = $pdo->prepare("SELECT id, nome, cognome FROM volunteers WHERE comitato_id = ? AND archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $stmtV->execute([$activeTenantId]);
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtA = $pdo->prepare("SELECT id, nome, codice_barre, tipo_gestione, giacenza_attuale FROM articoli WHERE comitato_id = ? ORDER BY nome ASC");
        $stmtA->execute([$activeTenantId]);
        $tuttiArticoli = $stmtA->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $stmtV = $pdo->query("SELECT id, nome, cognome FROM volunteers WHERE archived_at IS NULL ORDER BY cognome ASC, nome ASC");
        $volontari = $stmtV->fetchAll(PDO::FETCH_ASSOC);

        $stmtA = $pdo->query("SELECT id, nome, codice_barre, tipo_gestione, giacenza_attuale FROM articoli ORDER BY nome ASC");
        $tuttiArticoli = $stmtA->fetchAll(PDO::FETCH_ASSOC);
    }
} catch (Throwable $e) {}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nuova Uscita Materiale (DDT) • GEEM Hub</title>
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
            max-width: 1100px; 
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

        .form-grid { display: grid; gap: 15px; margin-bottom: 15px; }
        .grid-3 { grid-template-columns: 2fr 1fr 1fr; }
        .grid-4 { grid-template-columns: 2fr 1fr 2fr 1fr; }
        .grid-2 { grid-template-columns: 1fr 1fr; }

        
        
        

        
        
        
        

        .header-info-box { background: #f8fafc; border: 1px solid #cbd5e1; border-left: 4px solid var(--geem-red); padding: 16px; border-radius: 10px; margin-bottom: 25px; font-size: 0.9rem; line-height: 1.5; }
        
        .table-responsive { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .table-custom { width: 100%; border-collapse: collapse; margin-top: 15px; min-width: 650px; white-space: nowrap; }
        
        

        

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 10px; margin: 15px auto; }
            .card-panel { padding: 15px; border-radius: 12px; }
            .grid-3, .grid-4, .grid-2 { grid-template-columns: 1fr !important; gap: 10px; }
            .btn { width: 100%; box-sizing: border-box; justify-content: center; }
            .btn-container { flex-direction: column; gap: 10px; }
            .form-control { font-size: 16px !important; }
        }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Emissione Documento di Trasporto (DDT)</h1>
        </div>

        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <div class="header-info-box">
            <strong>SOGGETTO EMITTENTE / MITTENTE:</strong><br>
            <?= htmlspecialchars($mittenteNomeEsteso) ?><br>
            <?= htmlspecialchars($mittenteIndirizzo) ?><br>
            P.IVA / Codice Fiscale: <?= htmlspecialchars($mittentePiva) ?><?= !empty($mittenteSdi) ? ' | Codice SDI: ' . htmlspecialchars($mittenteSdi) : '' ?>
        </div>

        <?php if ($canOperate): ?>
            <form method="POST" id="ddtForm">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="salva_ddt">
                <input type="hidden" name="articoli_json" id="articoliJson">

                <div class="card-panel">
                    <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">Dati Anagrafici Destinatario</h2>
                    
                    <div class="form-grid grid-3">
                        <div class="form-group">
                            <label>Soggetto / Ente Destinatario *</label>
                            <input type="text" name="destinatario" class="form-control" required placeholder="Es. Comitato di Milano">
                        </div>
                        <div class="form-group">
                            <label>Partita IVA Destinatario</label>
                            <input type="text" name="partita_iva" class="form-control" placeholder="P.IVA (Opzionale)">
                        </div>
                        <div class="form-group">
                            <label>Codice Fiscale Destinatario</label>
                            <input type="text" name="codice_fiscale" class="form-control" placeholder="C.F. (Opzionale)">
                        </div>
                    </div>

                    <h2 style="font-size:1.1rem; margin-top:25px; margin-bottom:15px; color:var(--text-main);">Indirizzo di Destinazione / Consegna Materiale</h2>
                    <div class="form-grid grid-4">
                        <div class="form-group">
                            <label>Via / Piazza e Numero Civico *</label>
                            <input type="text" name="dest_indirizzo" class="form-control" required placeholder="Es. Via Roma 10">
                        </div>
                        <div class="form-group">
                            <label>CAP</label>
                            <input type="text" name="dest_cap" class="form-control" placeholder="Es. 20100">
                        </div>
                        <div class="form-group">
                            <label>Comune *</label>
                            <input type="text" name="dest_comune" class="form-control" required placeholder="Es. Milano">
                        </div>
                        <div class="form-group">
                            <label>Provincia</label>
                            <input type="text" name="dest_provincia" class="form-control" placeholder="Es. MI" maxlength="5">
                        </div>
                    </div>

                    <div class="form-grid grid-2">
                        <div class="form-group">
                            <label>Volontario Responsabile Carico *</label>
                            <select name="volontario_responsabile_id" class="form-control" required>
                                <option value="">-- Seleziona Responsabile --</option>
                                <?php foreach ($volontari as $v): ?>
                                    <option value="<?= $v['id'] ?>"><?= htmlspecialchars($v['cognome'] . ' ' . $v['nome']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Causale del Trasporto *</label>
                            <select name="causale_trasporto" class="form-control" required>
                                <option value="Uscita Operativa per Emergenza" selected>Uscita Operativa per Emergenza</option>
                                <option value="Prestito d'Uso / Comodato">Prestito d'Uso / Comodato</option>
                                <option value="Assistenza Manifestazione">Assistenza Manifestazione</option>
                                <option value="Trasferimento ad altro Comitato">Trasferimento ad altro Comitato</option>
                                <option value="Manutenzione / Riparazione Esterna">Manutenzione / Riparazione Esterna</option>
                            </select>
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Note Operative DDT</label>
                        <textarea name="note" class="form-control" placeholder="Annotazioni sul trasporto o istruzioni speciali..."></textarea>
                    </div>
                </div>

                <div class="card-panel">
                    <h2 style="font-size:1.1rem; margin-bottom:15px; color:var(--text-main);">Aggiunta Materiali</h2>
                    
                    <div class="form-group u-mb-20">
                        <label>Lettore Laser / Codice a Barre</label>
                        <input type="text" id="barcodeInput" placeholder="Spara il codice con la pistola..." class="form-control" style="border:2px solid #0284c7;">
                    </div>

                    <div style="background:#f8fafc; padding:16px; border-radius:10px; border:1px solid #e2e8f0; margin-bottom:20px;">
                        <label style="display:block; font-weight:600; font-size:0.82rem; margin-bottom:6px; color:var(--text-muted); text-transform:uppercase;">Seleziona Manualmente da Elenco</label>
                        <div class="form-grid grid-2 u-m-0">
                            <select id="manualSelect" class="form-control u-m-0">
                                <option value="">-- Seleziona Articolo --</option>
                                <?php foreach ($tuttiArticoli as $ta): ?>
                                    <option value="<?= htmlspecialchars($ta['id']) ?>">
                                        <?= htmlspecialchars($ta['nome']) ?> (Disponibili: <?= (int)$ta['giacenza_attuale'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <button type="button" onclick="aggiungiASelezionato()" class="btn" style="background:#0284c7; justify-content:center;">➕ Aggiungi</button>
                        </div>
                    </div>

                    <h3 style="font-size:0.95rem; margin-top:20px; margin-bottom:10px; color:var(--text-main);">Elenco Articoli Pronti per la Partenza</h3>
                    <div class="table-responsive">
                        <table class="table-custom">
                            <thead>
                                <tr>
                                    <th>Articolo</th>
                                    <th>Seriale</th>
                                    <th>Giacenza Magazzino</th>
                                    <th>Q.tà Scarico</th>
                                    <th>Azione</th>
                                </tr>
                            </thead>
                            <tbody id="listaCarico">
                                <tr id="emptyRow"><td colspan="5" class="u-text-muted">Nessun articolo scansionato. Spara o seleziona il primo codice.</td></tr>
                            </tbody>
                        </table>
                    </div>
                </div>

                <div class="btn-container" style="display:flex; gap:10px;">
                    <button type="submit" onclick="preparaInvio(event)" class="btn" style="font-size:1rem; padding:12px 24px;">🚀 Genera ed Emetti DDT</button>
                    <a href="magazzino.php" class="btn btn-secondary" style="font-size:1rem; padding:12px 24px;">Annulla</a>
                </div>
            </form>
        <?php endif; ?>
    </div>

    <script>
    let carrello = [];
    const barcodeInput = document.getElementById('barcodeInput');

    if (barcodeInput) {
        barcodeInput.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                const cod = this.value.trim();
                if (cod !== '') {
                    cercaEAggiungi(cod);
                    this.value = '';
                }
            }
        });
    }

    function cercaEAggiungi(codice) {
        fetch('magazzino_ddt_nuovo.php?lookup_barcode=' + encodeURIComponent(codice))
        .then(res => res.json())
        .then(res => {
            if (res.success) {
                const item = res.data;
                if (item.stato === 'guasto' || item.stato === 'manutenzione') {
                    alert('BLOCCO OPERATIVO: Questo pezzo risulta GUASTO o IN MANUTENZIONE. Non può uscire!');
                    return;
                }

                if (item.tipo_gestione === 'quantita' && parseInt(item.giacenza_attuale) <= 0) {
                    alert('BLOCCO OPERATIVO: Giacenza azzerata per questo articolo!');
                    return;
                }

                const esistente = carrello.find(c => c.articolo_id === item.articolo_id && c.seriale_id === item.seriale_id);
                if (esistente) {
                    if (item.tipo_gestione === 'seriale') {
                        alert('Questo seriale è già stato aggiunto alla lista!');
                    } else {
                        let nuovaQta = esistente.quantita + 1;
                        if (nuovaQta > item.giacenza_attuale) {
                            alert('Attenzione: Non puoi scaricare più di ' + item.giacenza_attuale + ' pezzi disponibili!');
                            nuovaQta = item.giacenza_attuale;
                        }
                        esistente.quantita = nuovaQta;
                    }
                } else {
                    carrello.push({
                        articolo_id: item.articolo_id,
                        seriale_id: item.seriale_id,
                        nome: item.nome,
                        numero_seriale: item.numero_seriale,
                        tipo_gestione: item.tipo_gestione,
                        giacenza_attuale: parseInt(item.giacenza_attuale),
                        quantita: 1
                    });
                }
                aggiornaTabella();
            } else {
                alert(res.message);
            }
        })
        .catch(err => alert("Errore di connessione al server"));
    }

    function aggiungiASelezionato() {
        const val = document.getElementById('manualSelect').value;
        if (val) {
            cercaEAggiungi(val);
        }
    }

    function rimuoviVoce(index) {
        carrello.splice(index, 1);
        aggiornaTabella();
    }

    function aggiornaTabella() {
        const tbody = document.getElementById('listaCarico');
        if (carrello.length === 0) {
            tbody.innerHTML = '<tr id="emptyRow"><td colspan="5" class="u-text-muted">Nessun articolo scansionato. Spara o seleziona il primo codice.</td></tr>';
            return;
        }

        let html = '';
        carrello.forEach((item, index) => {
            html += `
                <tr>
                    <td><strong>${escapeHtml(item.nome)}</strong></td>
                    <td>${item.numero_seriale ? '<strong class="u-mono">SN: ' + escapeHtml(item.numero_seriale) + '</strong>' : 'Generico'}</td>
                    <td><strong style="color:#0284c7;">${item.tipo_gestione === 'seriale' ? 1 : item.giacenza_attuale}</strong> pezzi</td>
                    <td>
                        ${item.tipo_gestione === 'seriale' ? 1 : '<input type="number" min="1" max="' + item.giacenza_attuale + '" value="' + item.quantita + '" onchange="aggiornaQta(' + index + ', this.value)" style="width:70px; padding:6px; font-weight:bold; border:1px solid #d2d2d7; border-radius:6px;"'}
                    </td>
                    <td><button type="button" onclick="rimuoviVoce(${index})" style="background:#dc2626; color:white; border:0; padding:6px 12px; border-radius:6px; cursor:pointer; font-weight:600;">Rimuovi</button></td>
                </tr>
            `;
        });
        tbody.innerHTML = html;
    }

    function aggiornaQta(index, val) {
        let q = parseInt(val);
        const maxDisponibile = carrello[index].giacenza_attuale;
        if (isNaN(q) || q <= 0) q = 1;
        if (q > maxDisponibile) {
            alert('Non puoi superare la giacenza massima di ' + maxDisponibile + ' pezzi!');
            q = maxDisponibile;
        }
        carrello[index].quantita = q;
        aggiornaTabella();
    }

    function preparaInvio(e) {
        if (carrello.length === 0) {
            e.preventDefault();
            alert("Scansiona o seleziona almeno un articolo prima di emettere il DDT!");
            return;
        }
        document.getElementById('articoliJson').value = JSON.stringify(carrello);
    }

    function escapeHtml(text) {
        if (!text) return '';
        return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    </script>
</body>
</html>
