<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/UploadSecurity.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = DB::pdo();
$activeTenantId = Tenant::getCurrentId();
$message = '';
$error = '';

$isVolunteer = User::isVolunteer();
$canModify = !$isVolunteer && User::canUpdate();

$isAdmin = false;
if (method_exists('User', 'isAdmin')) {
    $isAdmin = User::isAdmin();
} elseif (method_exists('User', 'isAdministrator')) {
    $isAdmin = User::isAdministrator();
} elseif (isset($_SESSION['role']) && in_array(strtolower($_SESSION['role']), ['admin', 'administrator', 'amministratore'])) {
    $isAdmin = true;
} elseif (isset($_SESSION['user_role']) && in_array(strtolower($_SESSION['user_role']), ['admin', 'administrator', 'amministratore'])) {
    $isAdmin = true;
}

try {
    $pdo->exec("ALTER TABLE events ADD COLUMN IF NOT EXISTS is_censimento_active TINYINT(1) DEFAULT 0");
} catch (Exception $e) {}

$tipiEvento = [
    'ESERCITAZIONE',
    'CONCERTO',
    'MANIFESTAZIONE',
    'EVENTO GENERICO',
    'EVENTO LOCALE',
    'EVENTO PROVINCIALE',
    'EVENTO CRI',
    'EMERGENZA LOCALE',
    'EMERGENZA PROVINCIALE',
    'EMERGENZA REGIONALE',
    'EMERGENZA NAZIONALE',
    'ALTRO'
];

$action = $_GET['action'] ?? 'index';
$editId = isset($_GET['id']) ? (int)$_GET['id'] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if ($isVolunteer) {
        $error = "Accesso negato: il tuo profilo è in sola lettura.";
    } elseif ($activeTenantId === null) {
        $error = 'Seleziona prima un organizzazione: nessuna scrittura in Amministrazione Generale.';
    } else {
        $postAction = $_POST['action'] ?? '';

        if ($postAction === 'archivia' || $postAction === 'ripristina') {
            if (!$isAdmin) {
                $error = "Accesso negato: solo l'amministratore può archiviare o ripristinare gli eventi.";
            } else {
                $eventId = (int)($_POST['event_id'] ?? 0);
                if ($eventId > 0 && $postAction === 'archivia') {
                    if (Archive::archive('events', $eventId, trim($_POST['archive_reason'] ?? ''))) {
                        $message = "Evento archiviato. Dati e associazioni restano nel database e puoi ripristinarlo da Mostra archiviati.";
                    } else {
                        $error = "Evento non trovato o già archiviato.";
                    }
                } elseif ($eventId > 0 && Archive::restore('events', $eventId)) {
                    $message = "Evento ripristinato con successo.";
                }
            }
        } elseif ($postAction === 'importa_json') {
            if (!$isAdmin) {
                $error = "Accesso negato: solo l amministratore può importare gli eventi.";
            } else {
                $jsonUpload=null; try { $jsonQuarantine=UploadSecurity::quarantine($_FILES['json_file'] ?? [], dirname(__DIR__,2) . '/geemt-upload-quarantine', 5*1024*1024, ['json']); $jsonUpload=UploadSecurity::validate($jsonQuarantine,['json']); User::audit('upload_accettato','import_evento_json',null,'JSON validato sha256='.$jsonUpload['sha256']); } catch (Throwable $e) { if(isset($jsonQuarantine)) UploadSecurity::cleanup([$jsonQuarantine]); User::audit('upload_rifiutato','import_evento_json',null,$e->getMessage()); $error=$e->getMessage(); } if ($jsonUpload) {
                    $fileContent = file_get_contents($jsonUpload['path']); UploadSecurity::cleanup([$jsonQuarantine]);
                    $importData = json_decode($fileContent, true);

                    if (isset($importData['evento'])) {
                        $ev = $importData['evento'];
                        try {
                            $pdo->beginTransaction();
                            $stmtIns = $pdo->prepare("INSERT INTO events (nome, inizio, fine, tipo_evento, stato, is_pma_active, is_censimento_active, descrizione, comitato_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
                            $stmtIns->execute([
                                $ev['nome'] ?? 'Evento Ripristinato', $ev['inizio'] ?? date('Y-m-d H:i:s'), $ev['fine'] ?? date('Y-m-d H:i:s'),
                                $ev['tipo_evento'] ?? 'EVENTO GENERICO', $ev['stato'] ?? 'Programmato',
                                (Tenant::pmaAllowedForCurrent() && !empty($ev['is_pma_active'])) ? 1 : 0, !empty($ev['is_censimento_active']) ? 1 : 0, $ev['descrizione'] ?? '', $activeTenantId
                            ]);
                            $nuovoId = (int)$pdo->lastInsertId();
                            $allowedImport = [
                                'event_volunteers' => ['volunteer_id','intolleranze','is_appiedata','benefici_legge','vehicle_id','radio_id'],
                                'event_squads' => ['nome_squadra','tipo_squadra','codice_squadra','referente_id','is_appiedata','vehicle_id','radio_id'],
                                'event_structures' => ['nome','tipo','indirizzo','lat','lng','note'],
                                'event_logbook' => ['created_at','autore','testo','categoria'],
                            ];
                            $skippedImport = [];
                            if (isset($importData['relazioni']) && is_array($importData['relazioni'])) {
                                foreach ($importData['relazioni'] as $tabella => $righe) {
                                    if (!isset($allowedImport[$tabella]) || !is_array($righe)) { $skippedImport[] = $tabella; continue; }
                                    foreach ($righe as $riga) {
                                        if (!is_array($riga)) continue;
                                        $clean = ['event_id' => $nuovoId];
                                        foreach ($allowedImport[$tabella] as $col) if (array_key_exists($col,$riga)) $clean[$col] = $riga[$col];
                                        $colonne = array_keys($clean); $valori = array_values($clean);
                                        $placeholders = implode(',', array_fill(0, count($colonne), '?'));
                                        $colsSql = '`' . implode('`,`', $colonne) . '`';
                                        $pdo->prepare("INSERT INTO `$tabella` ($colsSql) VALUES ($placeholders)")->execute($valori);
                                    }
                                }
                            }
                            $pdo->commit();
                            User::audit('event_import_json','events',$nuovoId,'relazioni_non_importate='.implode(',',$skippedImport));
                            $message = "Evento importato. Relazioni cliniche/PMA e tabelle non in whitelist non sono state importate.";
                        } catch (Throwable $e) {
                            if ($pdo->inTransaction()) $pdo->rollBack();
                            $error = "Import annullato senza scritture parziali: " . $e->getMessage();
                        }
                    } else {
                        $error = "Il file JSON selezionato non è valido o è corrotto.";
                    }
                } else {
                    if ($error === '') $error = "Seleziona un file di backup JSON valido.";
                }
            }
        } elseif ($postAction === 'crea') {
            if (!$canModify) {
                $error = "Non hai i permessi necessari per creare eventi.";
            } else {
                $nome = trim($_POST['nome'] ?? '');
                $inizio = $_POST['inizio'] ?? date('Y-m-d H:i:s');
                $fine = $_POST['fine'] ?? date('Y-m-d H:i:s', strtotime('+1 day'));
                $tipo = trim($_POST['tipo_evento'] ?? 'EVENTO GENERICO');
                $altro = trim($_POST['altro_spec'] ?? '');
                $stato = trim($_POST['stato'] ?? 'Programmato');
                $isPma = Tenant::pmaAllowedForCurrent() && isset($_POST['is_pma_active']) ? 1 : 0;
                $isCensimento = isset($_POST['is_censimento_active']) ? 1 : 0;
                $descrizione = trim($_POST['descrizione'] ?? '');

                if ($tipo === 'ALTRO' && $altro !== '') {
                    $tipo = 'ALTRO: ' . $altro;
                }

                if ($nome !== '') {
                    $stmt = $pdo->prepare("
                        INSERT INTO events (nome, inizio, fine, tipo_evento, stato, is_pma_active, is_censimento_active, descrizione, comitato_id) 
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                    ");
                    $stmt->execute([$nome, $inizio, $fine, $tipo, $stato, $isPma, $isCensimento, $descrizione, $activeTenantId]);
                    $message = "Nuovo evento registrato con successo.";
                } else {
                    $error = "Il nome dell evento è obbligatorio.";
                }
            }
        } elseif ($postAction === 'modifica') {
            if (!$canModify) {
                $error = "Non hai i permessi necessari per modificare eventi.";
            } else {
                $id = (int)($_POST['id'] ?? 0);
                $nome = trim($_POST['nome'] ?? '');
                $inizio = $_POST['inizio'] ?? date('Y-m-d H:i:s');
                $fine = $_POST['fine'] ?? date('Y-m-d H:i:s', strtotime('+1 day'));
                $tipo = trim($_POST['tipo_evento'] ?? 'EVENTO GENERICO');
                $altro = trim($_POST['altro_spec'] ?? '');
                $stato = trim($_POST['stato'] ?? 'Programmato');
                $isPma = Tenant::pmaAllowedForCurrent() && isset($_POST['is_pma_active']) ? 1 : 0;
                $isCensimento = isset($_POST['is_censimento_active']) ? 1 : 0;
                $descrizione = trim($_POST['descrizione'] ?? '');

                if ($tipo === 'ALTRO' && $altro !== '') {
                    $tipo = 'ALTRO: ' . $altro;
                }

                if ($id > 0 && $nome !== '') {
                    $stmt = $pdo->prepare("
                        UPDATE events SET nome = ?, inizio = ?, fine = ?, tipo_evento = ?, stato = ?, is_pma_active = ?, is_censimento_active = ?, descrizione = ? 
                        WHERE id = ? AND comitato_id = ?
                    ");
                    $stmt->execute([$nome, $inizio, $fine, $tipo, $stato, $isPma, $isCensimento, $descrizione, $id, $activeTenantId]);
                    $message = "Evento aggiornato con successo.";
                    header('Location: gestione_eventi.php');
                    exit;
                } else {
                    $error = "Dati non validi per l aggiornamento.";
                }
            }
        } elseif ($postAction === 'cambia_stato') {
            if (!$canModify) {
                $error = "Non hai i permessi necessari per cambiare lo stato degli eventi.";
            } else {
                $eventId = (int)($_POST['event_id'] ?? 0);
                $nuovoStato = $_POST['nuovo_stato'] ?? '';
                if ($eventId > 0 && in_array($nuovoStato, ['Programmato', 'Attivo', 'Terminato'])) {
                    $pdo->prepare("UPDATE events SET stato = ? WHERE id = ? AND comitato_id = ?")->execute([$nuovoStato, $eventId, $activeTenantId]);
                    $message = "Stato dell evento aggiornato con successo.";
                }
            }
        }
    }
}

$editRow = null;
if ($action === 'edit' && $editId > 0 && $canModify) {
    $st = $pdo->prepare("SELECT * FROM events WHERE id = ? AND comitato_id = ?");
    $st->execute([$editId, $activeTenantId]);
    $editRow = $st->fetch(PDO::FETCH_ASSOC);
}

$showArchived = $isAdmin && isset($_GET['archiviati']);
require_once __DIR__ . '/classes/Listing.php';
$listingValues = ['q' => Listing::text('q')];
$listingPerPage = Listing::perPage();
$listingPage = Listing::page();
$listingWhere = ["archived_at IS " . ($showArchived ? "NOT NULL" : "NULL")];
$listingParams = [];
$listingTenantId = (!User::isGeneralAdmin() || Tenant::getCurrentId() !== null) ? $activeTenantId : null;
if ($listingTenantId !== null) { $listingWhere[] = 'comitato_id = ?'; $listingParams[] = $listingTenantId; }
if ($listingValues['q'] !== '') {
    $listingWhere[] = "(nome LIKE ? OR descrizione LIKE ? OR tipo_evento LIKE ? OR stato LIKE ?)";
    $listingLike = Listing::like($listingValues['q']);
    $listingParams = array_merge($listingParams, array_fill(0, 4, $listingLike));
}
$listingFilters = [];
$listingValues['tipo_evento'] = Listing::text('tipo_evento');
if ($listingValues['tipo_evento'] !== '') { $listingWhere[] = "tipo_evento = ?"; $listingParams[] = $listingValues['tipo_evento']; }
$listingFilters[] = ['name' => 'tipo_evento', 'label' => 'Tipologia', 'options' => Listing::options($pdo, 'events', 'tipo_evento', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingValues['stato'] = Listing::text('stato');
if ($listingValues['stato'] !== '') { $listingWhere[] = "stato = ?"; $listingParams[] = $listingValues['stato']; }
$listingFilters[] = ['name' => 'stato', 'label' => 'Stato', 'options' => Listing::options($pdo, 'events', 'stato', "archived_at IS " . ($showArchived ? "NOT NULL" : "NULL") . ($listingTenantId !== null ? ' AND comitato_id = ?' : ''), $listingTenantId !== null ? [$listingTenantId] : [])];
$listingWhereSql = implode(' AND ', $listingWhere);
$listingCountStmt = $pdo->prepare("SELECT COUNT(*) FROM events WHERE $listingWhereSql");
$listingCountStmt->execute($listingParams);
$listingTotal = (int)$listingCountStmt->fetchColumn();
$listingTotalPages = max(1, (int)ceil($listingTotal / $listingPerPage));
$listingPage = min($listingPage, $listingTotalPages);
$listingOffset = ($listingPage - 1) * $listingPerPage;
$listingStmt = $pdo->prepare("SELECT * FROM events WHERE $listingWhereSql ORDER BY id DESC LIMIT $listingPerPage OFFSET $listingOffset");
$listingStmt->execute($listingParams);
$events = $listingStmt->fetchAll(PDO::FETCH_ASSOC);
$listingQuery = array_merge($listingValues, ['per_pagina' => $listingPerPage], $showArchived ? ['archiviati' => 1] : []);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Eventi ed Emergenze • GEEM Hub</title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root {
            --cri-red: #E30613;
            --cri-dark: #b2040f;
            --bg-base: #f5f5f7;
            --card-bg: #ffffff;
            --text-main: #1d1d1f;
            --text-muted: #64748b;
            --border-color: #d2d2d7;
        }

        

        

        

        

        

        

        

        .action-bar { display: flex; gap: 10px; margin-bottom: 25px; flex-wrap: wrap; align-items: center; justify-content: space-between; }
        
        
        
        
        
        
        
        .btn-delete { background: #991b1b; }
        
        
        .btn-small, .table-action-control { 
            height: 32px;
            padding: 0 12px;
            font-size: 0.78rem; 
            border-radius: 6px; 
            text-decoration: none; 
            color: white; 
            font-weight: 600; 
            display: inline-flex; 
            align-items: center; 
            justify-content: center;
            white-space: nowrap; 
            box-sizing: border-box;
            border: none;
            cursor: pointer;
            line-height: normal;
        }

        .table-action-control {
            background: #fafafa;
            color: var(--text-main);
            border: 1px solid var(--border-color);
            width: 110px;
        }

        .table-action-control:focus {
            outline: none;
            border-color: var(--cri-red);
            background: #fff;
        }
        
        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            min-width: 1100px;
        }

        .table-custom th, .table-custom td { 
            padding: 14px 12px; 
            text-align: left; 
            border-bottom: 1px solid #eaeaea; 
            font-size: 0.88rem; 
            vertical-align: middle; 
            white-space: nowrap; 
        }

        .table-custom th { 
            background: #fafafa; 
            color: var(--text-main); 
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.72rem;
            letter-spacing: 0.5px;
        }

        
        
        
        .badge { display: inline-block; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; background: #f1f5f9; color: #475569; }
        .badge-attivo { background: #dcfce7; color: #166534; }
        .badge-programmato { background: #fef3c7; color: #92400e; }
        .badge-terminato { background: #f1f5f9; color: #64748b; }

        
        
        .modal-content { background: white; width: 100%; max-width: 700px; padding: 30px; border-radius: 16px; box-shadow: 0 15px 35px rgba(0,0,0,0.15); max-height: 90vh; overflow-y: auto; position: relative; border: 1px solid var(--border-color); }
        
        
        
        
        
        
        textarea.form-control { resize: vertical; height: 90px; }

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 12px; margin: 15px auto; }
            .page-header-box { padding: 18px 20px; border-radius: 16px; }
            .page-header-box h1 { font-size: 1.35rem; }
            .card-panel { padding: 15px; border-radius: 14px; }
            .modal-content { padding: 20px; border-radius: 14px; }
            .form-grid { grid-template-columns: 1fr; gap: 15px; }
        }
    </style>
    <script>
        function checkAltro(val) {
            const box = document.getElementById('altro_box');
            if (val === 'ALTRO') {
                box.style.display = 'block';
            } else {
                box.style.display = 'none';
            }
        }
    </script>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Gestione Eventi ed Emergenze</h1>
            <p class="subtitle">Pianificazione, classificazione e attivazione delle finestre operative.</p>
        </div>

        <?php if ($message !== ''): ?>
            <div class="msg"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>
        <?php if ($error !== ''): ?>
            <div class="err"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="action-bar">
            <div>
                <?php if (!$isVolunteer && $canModify): ?>
                    <button type="button" class="btn" onclick="openModal('createModal')">+ Nuovo Evento / Emergenza</button>
                <?php endif; ?>
                <?php if ($isAdmin): ?>
                    <button type="button" class="btn btn-success" onclick="openModal('importModal')">Importa da Backup JSON</button>
                    <a href="gestione_eventi.php<?= $showArchived ? '' : '?archiviati=1' ?>" class="btn btn-secondary"><?= $showArchived ? 'Mostra attivi' : 'Mostra archiviati' ?></a>
                <?php endif; ?>
            </div>
            <?php if ($isVolunteer): ?>
                <span style="font-size:0.85rem; color:var(--text-muted); font-style:italic;">Profilo in sola lettura.</span>
            <?php endif; ?>
        </div>

        <?php Listing::form('gestione_eventi.php', 'Nome, descrizione, tipologia o stato', $listingValues, $listingFilters, $listingPerPage, $showArchived ? ['archiviati' => 1] : []); ?>

        <div class="card-panel">
            <table class="table-custom">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Nome Evento</th>
                        <th>Tipologia</th>
                        <th>Finestra Temporale</th>
                        <th>Stato</th>
                        <th>PMA</th>
                        <th>Censimento</th>
                        <th>Azioni</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($events)): ?>
                        <tr><td colspan="8" class="u-empty-state">Nessun evento trovato con questi criteri.</td></tr>
                    <?php else: ?>
                        <?php foreach ($events as $ev): 
                            $badgeClass = 'badge-programmato';
                            if ($ev['stato'] === 'Attivo') $badgeClass = 'badge-attivo';
                            if ($ev['stato'] === 'Terminato') $badgeClass = 'badge-terminato';
                            
                            $tipoEventoStr = strtoupper($ev['tipo_evento'] ?? '');
                            $richiedeSanitario = strpos($tipoEventoStr, 'EMERGENZA') !== false || strpos($tipoEventoStr, 'CRI') !== false || strpos($tipoEventoStr, 'ESERCITAZIONE') !== false;
                            $hasPma = !empty($ev['is_pma_active']) || !empty($ev['pma_attivo']) || $richiedeSanitario;
                            $hasCensimento = !empty($ev['is_censimento_active']);
                        ?>
                        <tr>
                            <td><strong>#<?= $ev['id'] ?></strong></td>
                            <td>
                                <strong><?= htmlspecialchars($ev['nome']) ?></strong>
                                <?php if (!empty($ev['descrizione'])): ?>
                                    <span style="color:var(--text-muted); font-size:0.82rem; margin-left:6px;"><?= htmlspecialchars($ev['descrizione']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td><span class="badge"><?= htmlspecialchars($ev['tipo_evento'] ?? 'EVENTO GENERICO') ?></span></td>
                            <td style="white-space: normal; line-height: 1.3;">
                                <div><small class="u-text-muted">Dal:</small> <?= $ev['inizio'] ? date('d/m/Y H:i', strtotime($ev['inizio'])) : '—' ?></div>
                                <div><small class="u-text-muted">Al:</small> <?= $ev['fine'] ? date('d/m/Y H:i', strtotime($ev['fine'])) : '—' ?></div>
                            </td>
                            <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($ev['stato']) ?></span></td>
                            <td><strong><?= $hasPma ? '<span style="color:#166534;">SI</span>' : '<span style="color:#991b1b;">NO</span>' ?></strong></td>
                            <td><strong><?= $hasCensimento ? '<span style="color:#166534;">SI</span>' : '<span style="color:#991b1b;">NO</span>' ?></strong></td>
                            <td>
                                <div style="display: flex; flex-direction: row; gap: 6px; align-items: center; flex-wrap: nowrap;">
                                    <?php if ($ev['stato'] !== 'Terminato'): ?>
                                        <a href="entra_evento.php?id=<?= $ev['id'] ?>" class="btn-small" style="background:#166534; width:100px;">Entra in Sala</a>
                                    <?php else: ?>
                                        <div style="width: 100px; height: 32px; flex-shrink: 0; display: inline-block;"></div>
                                    <?php endif; ?>

                                    <?php if (!$isVolunteer && $canModify): ?>
                                        <a href="gestione_eventi.php?action=edit&id=<?= $ev['id'] ?>" class="btn-small" style="background:#0284c7; width:75px;">Modifica</a>
                                        <form method="POST" style="margin:0; display:inline-block; flex-shrink: 0;">
<?= geem_csrf_field() ?>
                                            <input type="hidden" name="action" value="cambia_stato">
                                            <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                            <select name="nuovo_stato" class="table-action-control" onchange="this.form.submit()" style="width:110px;">
                                                <option value="" disabled selected>Stato</option>
                                                <option value="Programmato" <?= $ev['stato'] === 'Programmato' ? 'disabled' : '' ?>>Programmato</option>
                                                <option value="Attivo" <?= $ev['stato'] === 'Attivo' ? 'disabled' : '' ?>>Attivo</option>
                                                <option value="Terminato" <?= $ev['stato'] === 'Terminato' ? 'disabled' : '' ?>>Terminato</option>
                                            </select>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($isAdmin && $showArchived): ?>
                                        <form method="POST" style="margin:0;">
<?= geem_csrf_field() ?>
                                            <input type="hidden" name="action" value="ripristina">
                                            <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                            <button type="submit" class="btn-small" style="background:#166534; width:85px;">Ripristina</button>
                                        </form>
                                    <?php elseif ($isAdmin): ?>
                                        <button type="button" class="btn-small btn-delete" onclick="confirmDelete(<?= $ev['id'] ?>, '<?= htmlspecialchars(addslashes($ev['nome'])) ?>')" style="width:75px;">Archivia</button>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
            <?php Listing::pagination('gestione_eventi.php', $listingQuery, $listingPage, $listingTotalPages, $listingTotal, 'eventi'); ?>
        </div>
    </div>

    <!-- MODALE DI CONFERMA ELIMINAZIONE E DOWNLOAD BACKUP -->
    <?php if ($isAdmin): ?>
    <div id="deleteModal" class="modal-overlay">
        <div class="modal-content" style="max-width: 500px; text-align: center;">
            <button type="button" class="modal-close" onclick="closeModal('deleteModal')">&times;</button>
            <div style="font-size: 2.5rem; margin-bottom: 10px;">⚠️</div>
            <h3 style="color: var(--cri-red); margin-bottom: 10px; font-size: 1.2rem;">Archiviazione Evento</h3>
            <p id="deleteModalText" style="font-size: 0.95rem; color: var(--text-main); margin-bottom: 20px; line-height: 1.4;"></p>
            <p style="font-size: 0.85rem; color: #b45309; background: #fffbeb; padding: 10px; border-radius: 8px; margin-bottom: 20px; border: 1px solid #fde68a;">
                L evento verrà archiviato: sparisce dalle liste operative, ma dati e associazioni restano nel database e potrai ripristinarlo da Mostra archiviati.
            </p>
            <form method="POST" id="deleteForm">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="archivia">
                <input type="hidden" name="event_id" id="deleteEventId">
                <div class="form-group" style="text-align:left;"><label>Motivo (facoltativo)</label><input type="text" name="archive_reason" class="form-control" maxlength="255"></div>
                <div style="display: flex; gap: 10px; justify-content: center;">
                    <button type="submit" class="btn btn-delete">Conferma Archiviazione</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('deleteModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>

    <!-- MODALE DI IMPORTAZIONE / RIPRISTINO JSON -->
    <div id="importModal" class="modal-overlay">
        <div class="modal-content" style="max-width: 500px;">
            <button type="button" class="modal-close" onclick="closeModal('importModal')">&times;</button>
            <h2 style="color: var(--cri-red); margin-bottom: 10px; font-size: 1.3rem;">Ripristina Evento da Backup</h2>
            <p style="font-size: 0.9rem; color: var(--text-muted); line-height: 1.4; margin-bottom: 20px;">
                Seleziona il file di backup JSON precedentemente scaricato per rigenerare l evento e ripristinare tutti i dati associati.
            </p>
            <form method="POST" enctype="multipart/form-data">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="importa_json">
                <div class="form-group u-mb-25">
                    <label>File Backup JSON *</label>
                    <input type="file" name="json_file" accept=".json" class="form-control" required style="padding: 8px 0; background: none; border: none;">
                </div>
                <div class="u-flex-gap">
                    <button type="submit" class="btn btn-success">Importa e Riapri Evento</button>
                    <button type="button" class="btn btn-secondary" onclick="closeModal('importModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$isVolunteer && $canModify): ?>
    <div id="createModal" class="modal-overlay <?= ($action === 'edit') ? 'active' : '' ?>">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('createModal')">&times;</button>
            <h2 class="u-section-heading"><?= $editRow ? 'Modifica Evento o Emergenza' : 'Pianifica e Apri Nuovo Evento' ?></h2>
            
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="<?= $editRow ? 'modifica' : 'crea' ?>">
                <?php if ($editRow): ?>
                    <input type="hidden" name="id" value="<?= $editRow['id'] ?>">
                <?php endif; ?>

                <?php 
                    $currTipo = $editRow['tipo_evento'] ?? 'EVENTO GENERICO';
                    $isAltro = false;
                    $altroVal = '';
                    if (strpos($currTipo, 'ALTRO:') === 0) {
                        $isAltro = true;
                        $altroVal = trim(substr($currTipo, 6));
                        $currTipo = 'ALTRO';
                    }
                ?>
                <div class="form-grid">
                    <div class="form-group u-grid-full">
                        <label>Nome Evento / Emergenza *</label>
                        <input type="text" name="nome" class="form-control" value="<?= htmlspecialchars($editRow['nome'] ?? '') ?>" placeholder="Es. Esercitazione Protezione Civile 2026" required>
                    </div>
                    <div class="form-group">
                        <label>Tipologia Attività</label>
                        <select name="tipo_evento" class="form-control" onchange="checkAltro(this.value)" required>
                            <?php foreach ($tipiEvento as $te): ?>
                                <option value="<?= $te ?>" <?= ($currTipo === $te) ? 'selected' : '' ?>><?= $te ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" id="altro_box" style="display: <?= $isAltro ? 'block' : 'none' ?>;">
                        <label>Specificare Altro Tipo</label>
                        <input type="text" name="altro_spec" class="form-control" value="<?= htmlspecialchars($altroVal) ?>" placeholder="Inserisci tipologia...">
                    </div>
                    <div class="form-group">
                        <label>Stato</label>
                        <select name="stato" class="form-control">
                            <option value="Programmato" <?= ($editRow && $editRow['stato'] === 'Programmato') ? 'selected' : '' ?>>Programmato</option>
                            <option value="Attivo" <?= ($editRow && $editRow['stato'] === 'Attivo') ? 'selected' : '' ?>>Attivo</option>
                            <option value="Terminato" <?= ($editRow && $editRow['stato'] === 'Terminato') ? 'selected' : '' ?>>Terminato</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Data e Ora Inizio *</label>
                        <input type="datetime-local" name="inizio" class="form-control" value="<?= $editRow && $editRow['inizio'] ? date('Y-m-d\TH:i', strtotime($editRow['inizio'])) : date('Y-m-d\TH:i') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Data e Ora Fine *</label>
                        <input type="datetime-local" name="fine" class="form-control" value="<?= $editRow && $editRow['fine'] ? date('Y-m-d\TH:i', strtotime($editRow['fine'])) : date('Y-m-d\TH:i', strtotime('+3 days')) ?>" required>
                    </div>
                </div>

                <div class="form-group" style="margin-bottom: 12px;">
                    <label style="font-weight: normal; color: var(--text-main); display: flex; align-items: center; gap: 8px; cursor: pointer;">
                        <?php if (Tenant::pmaAllowedForCurrent()): ?><input type="checkbox" name="is_pma_active" value="1" <?= ($editRow && !empty($editRow['is_pma_active'])) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> 
                        <strong>Attiva Posto Medico Avanzato (PMA)</strong> per questa emergenza
                    </label><?php endif; ?>
                </div>

                <div class="form-group" style="margin-bottom: 20px;">
                    <label style="font-weight: normal; color: var(--text-main); display: flex; align-items: center; gap: 8px; cursor: pointer;">
                        <input type="checkbox" name="is_censimento_active" value="1" <?= ($editRow && !empty($editRow['is_censimento_active'])) ? 'checked' : '' ?> style="width: 16px; height: 16px;"> 
                        <strong>Attiva Gestione Censimento</strong> per questa emergenza
                    </label>
                </div>

                <div class="form-group u-mb-25">
                    <label>Descrizione e Dettagli Operativi</label>
                    <textarea name="descrizione" class="form-control" placeholder="Obiettivi, scenario operativo o note generali..."><?= htmlspecialchars($editRow['descrizione'] ?? '') ?></textarea>
                </div>

                <div class="u-flex-gap">
                    <button type="submit" class="btn"><?= $editRow ? 'Aggiorna Evento' : 'Crea e Registra Evento' ?></button>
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
                window.location.href = 'gestione_eventi.php';
            }
        }
        function confirmDelete(id, nome) {
            document.getElementById('deleteEventId').value = id;
            document.getElementById('deleteModalText').innerHTML = `Stai per archiviare l evento <strong>"${nome}"</strong> (ID: #${id}).`;
            openModal('deleteModal');
        }
    </script>
</body>
</html>
