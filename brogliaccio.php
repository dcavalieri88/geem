<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Brogliaccio.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
Brogliaccio::ensureSchema($pdo);
$eventId = (int)$_SESSION['active_event_id'];
$activeTenantId = Tenant::getCurrentId();
if ($activeTenantId === null) { header('Location: dashboard.php'); exit; }
$event = Brogliaccio::event($pdo, $eventId, $activeTenantId);
if (!$event) {
    unset($_SESSION['active_event_id'], $_SESSION['active_event_name']);
    header('Location: dashboard.php');
    exit;
}
$eventName = (string)$event['nome'];
$_SESSION['active_event_name'] = $eventName;
$message = '';
$messageIsError = false;
$isVolunteer = User::isVolunteer();
$canWriteBrogliaccio = !$isVolunteer && User::canCreate('brogliaccio');
$search = trim((string)($_GET['q'] ?? ''));
$isExportPdf = isset($_GET['export']) && $_GET['export'] === 'pdf';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$canWriteBrogliaccio) {
        $message = 'Errore: accesso negato, profilo in sola lettura o senza permessi di scrittura.';
        $messageIsError = true;
    } else {
        $input = Brogliaccio::validateInput($_POST);
        $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
        $author = Brogliaccio::currentAuthor($pdo, (int)$_SESSION['user_id'], $activeTenantId);
        $secretary = $volunteerId > 0 ? Brogliaccio::secretary($pdo, $eventId, $volunteerId, $activeTenantId) : null;
        if (isset($input['error'])) {
            $message = $input['error']; $messageIsError = true;
        } elseif (!$author) {
            $message = 'Errore: utente non attivo o non appartenente a questa organizzazione.'; $messageIsError = true;
        } elseif (!$secretary) {
            $message = "Errore: l'operatore selezionato non è valido, è archiviato o non possiede la qualifica di segreteria per questo evento."; $messageIsError = true;
        } else {
            try {
                $newId = Brogliaccio::insert($pdo, $eventId, $activeTenantId, $volunteerId, $author, $input);
                User::audit('brogliaccio_create', 'brogliaccio', $newId, 'event_id=' . $eventId);
                $message = 'Nota registrata con successo nel brogliaccio.';
            } catch (Throwable $e) {
                error_log('Brogliaccio insert failed: ' . $e->getMessage());
                $message = 'Errore: registrazione non riuscita. Riprovare o contattare l\'amministratore.'; $messageIsError = true;
            }
        }
    }
}

$logs = Brogliaccio::entries($pdo, $eventId, $activeTenantId, $isExportPdf ? '' : $search);
if ($isExportPdf) { User::audit('brogliaccio_export_pdf', 'brogliaccio', $eventId); }
if ($isExportPdf) {
    if (ob_get_length()) {
        @ob_end_clean();
    }
    ob_start();

    require_once __DIR__ . '/classes/GeemPdf.php';

    $pdf = new GeemPdf('P', 'Brogliaccio Operativo', [
        'titolo_intestazione' => 'Brogliaccio Operativo • ' . $eventName,
        'margine_inferiore' => 18,
    ]);

    $pdf->AddPage();
    $pdf->SetFont('helvetica', '', 8.5);

    $html = '<table border="1" cellpadding="4" style="border-collapse: collapse; width: 100%; background-color: white;">';
    $html .= '<tr style="background-color: #f5f5f7; font-weight: bold;">';
    $html .= '<th style="width: 18%; text-align: center;">Data / Ora</th>';
    $html .= '<th style="width: 18%; text-align: center;">Luogo</th>';
    $html .= '<th style="width: 20%; text-align: center;">Operatore</th>';
    $html .= '<th style="width: 28%; text-align: center;">Descrizione Attività</th>';
    $html .= '<th style="width: 16%; text-align: center;">Note</th>';
    $html .= '</tr>';

    if (empty($logs)) {
        $html .= '<tr><td colspan="5" style="text-align: center; padding: 15px;">Nessuna attività registrata nel brogliaccio di questo evento.</td></tr>';
    } else {
        foreach ($logs as $log) {
            $dataOra = date('d/m/Y H:i', strtotime($log['data_evento']));
            $luogotxt = htmlspecialchars($log['luogo'] ?: '—');
            $operatore = htmlspecialchars(Brogliaccio::operatorLabel($log));
            $descrizione = nl2br(htmlspecialchars($log['descrizione']));
            $noteVal = nl2br(htmlspecialchars($log['note'] ?: '—'));

            $html .= '<tr>';
            $html .= '<td style="width: 18%; text-align: center;"><strong>' . $dataOra . '</strong></td>';
            $html .= '<td style="width: 18%; text-align: left;">' . $luogotxt . '</td>';
            $html .= '<td style="width: 20%; text-align: left;">' . $operatore . '</td>';
            $html .= '<td style="width: 28%; text-align: left;">' . $descrizione . '</td>';
            $html .= '<td style="width: 16%; text-align: left;"><small>' . $noteVal . '</small></td>';
            $html .= '</tr>';
        }
    }
    $html .= '</table>';

    $pdf->writeHTML($html, true, false, true, false, '');
    @ob_end_clean();
    $pdf->Output('brogliaccio_' . preg_replace('/[^a-zA-Z0-9]/', '_', $eventName) . '_' . date('Ymd_His') . '.pdf', ((($_GET['download'] ?? '') === '1') ? 'D' : 'I'));
    exit;
}

$event_secretaries = Brogliaccio::secretaries($pdo, $eventId, $activeTenantId);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Brogliaccio • <?= htmlspecialchars($eventName) ?></title>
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

        

        

        .command-wrapper { 
            max-width: 1300px; 
            margin: 30px auto; 
            padding: 0 20px;
        }

        .page-header-box { 
            background: var(--card-bg); 
            padding: 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            border-left: 6px solid var(--cri-red); 
            margin-bottom: 25px; 
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .page-header-box h1 { 
            color: var(--cri-red); 
            font-size: 1.75rem; 
            font-weight: 700;
            letter-spacing: -0.5px;
            margin-bottom: 6px; 
        }

        .subtitle { 
            color: var(--text-muted); 
            font-size: 1rem; 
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

        .table-custom { width: 100%; border-collapse: collapse; white-space: nowrap; }
        .table-custom th, .table-custom td { padding: 14px 16px; text-align: left; border-bottom: 1px solid #eaeaea; font-size: 0.92rem; vertical-align: top; }
        

        
        .error-msg { background: #fef2f2; color: #991b1b; padding: 14px 18px; border-radius: 10px; margin-bottom: 25px; border: 1px solid #fecaca; font-weight: 500; }
        
        .form-box { background: var(--card-bg); padding: 30px; border-radius: 16px; box-shadow: 0 4px 20px rgba(0,0,0,0.03); border: 1px solid var(--border-color); border-left: 6px solid var(--cri-red); }
        .form-box h3 { font-size: 1.2rem; font-weight: 600; margin-bottom: 20px; color: var(--text-main); }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 20px; margin-bottom: 20px; }
        
        .form-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 8px; font-family: inherit; font-size: 0.95rem; background: #fafafa; }
        
        textarea.form-control { resize: vertical; height: 90px; }
        
        .btn { background: var(--cri-red); color: white; border: 0; padding: 10px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; font-size: 0.9rem; transition: background 0.2s; text-decoration: none; display: inline-flex; align-items: center; gap: 6px; }
        
        
        
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <div>
                <h1>Brogliaccio Operativo • <?= htmlspecialchars($eventName) ?></h1>
                <p class="subtitle">Registro cronologico isolato e dedicato esclusivamente a questa emergenza/evento.</p>
            </div>
            <div>
                <a href="brogliaccio.php?export=pdf" target="_blank" rel="noopener" data-no-loading class="btn btn-success">Anteprima PDF</a> <a href="brogliaccio.php?export=pdf&download=1" download data-no-loading class="btn btn-success">Scarica PDF</a>
            </div>
        </div>

        <?php if ($isVolunteer): ?>
            <p style="font-size: 0.85rem; color: var(--text-muted); font-style: italic; margin-bottom: 20px;">Profilo in sola lettura.</p>
        <?php endif; ?>

        <?php if ($message !== '' && !$messageIsError): ?>
            <div class="msg"><?= htmlspecialchars($message) ?></div>
        <?php elseif ($message !== ''): ?>
            <div class="error-msg"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <form method="GET" class="card-panel" role="search" style="display:flex;gap:10px;flex-wrap:wrap;align-items:end;">
            <div style="flex:1 1 260px;"><label for="brogliaccio-search">Cerca nel brogliaccio</label><input id="brogliaccio-search" type="search" name="q" class="form-control" value="<?= htmlspecialchars($search) ?>" placeholder="Luogo, descrizione, note o operatore"></div>
            <button type="submit" class="btn">Cerca</button>
            <?php if ($search !== ''): ?><a href="brogliaccio.php" class="btn">Mostra tutto</a><?php endif; ?>
        </form>

        <div class="card-panel">
            <table class="table-custom">
                <thead>
                    <tr>
                        <th style="width: 15%;">Data / Ora</th>
                        <th style="width: 15%;">Luogo</th>
                        <th style="width: 20%;">Operatore (Segreteria)</th>
                        <th style="width: 35%;">Descrizione attività</th>
                        <th style="width: 15%;">Note</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($logs)): ?>
                        <tr><td colspan="5" class="u-empty-state"><?= $search !== '' ? 'Nessuna attività corrisponde alla ricerca.' : 'Nessuna attività registrata nel brogliaccio di questo evento.' ?></td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $log): ?>
                        <tr>
                            <td><strong><?= htmlspecialchars(date('d/m/Y H:i', strtotime($log['data_evento']))) ?></strong></td>
                            <td><?= htmlspecialchars($log['luogo']) ?></td>
                            <td><?= htmlspecialchars(Brogliaccio::operatorLabel($log)) ?></td>
                            <td style="white-space: normal;"><?= nl2br(htmlspecialchars($log['descrizione'])) ?></td>
                            <td style="white-space: normal;"><small><?= nl2br(htmlspecialchars($log['note'])) ?></small></td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <?php if ($canWriteBrogliaccio): ?>
        <div class="form-box">
            <h3>Registra Nuova Attività a Brogliaccio</h3>
            <?php if (empty($event_secretaries)): ?>
                <p style="color: #991b1b; font-weight: 500;">Attenzione: nessun operatore con qualifica di SEGRETERIA è attualmente ingaggiato in questo evento. Assegna prima il personale nella sezione "Forze in Campo".</p>
            <?php else: ?>
                <form method="POST">
<?= geem_csrf_field() ?>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Operatore di Segreteria (Firma)</label>
                            <select name="volunteer_id" class="form-control" required>
                                <option value="">-- Seleziona operatore in turno --</option>
                                <?php foreach ($event_secretaries as $sec): ?>
                                    <option value="<?= $sec['volunteer_id'] ?>">
                                        <?= htmlspecialchars($sec['cognome'] . ' ' . $sec['nome']) ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Data e Ora Evento</label>
                            <input type="datetime-local" name="data_evento" class="form-control" value="<?= date('Y-m-d\TH:i') ?>" required>
                        </div>
                        <div class="form-group u-grid-full">
                            <label>Luogo / Località</label>
                            <input type="text" name="luogo" class="form-control" placeholder="Es. Via Roma, Campo Base">
                        </div>
                    </div>
                    
                    <div class="form-group" style="margin-bottom: 20px;">
                        <label>Descrizione dell'intervento / Azione</label>
                        <textarea name="descrizione" class="form-control" placeholder="Dettaglio cronologico dell'operazione..." required></textarea>
                    </div>
                    
                    <div class="form-group u-mb-25">
                        <label>Note Operative / Esito</label>
                        <textarea name="note" class="form-control" placeholder="Eventuali riscontri o annotazioni accessorie..."></textarea>
                    </div>
                    
                    <button type="submit" class="btn">Registra a Brogliaccio</button>
                </form>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</body>
</html>
