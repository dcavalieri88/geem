<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
// Solo pagine mappa: OpenStreetMap richiede un Referer valido.
// strict-origin invia solo l'origine del sito, senza percorso o parametri.
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Content-Type: text/html; charset=utf-8');

ini_set('display_errors', 0);
error_reporting(E_ALL);

if (file_exists(__DIR__ . '/classes/DB.php')) {
    require_once __DIR__ . '/classes/DB.php';
}
if (file_exists(__DIR__ . '/classes/User.php')) {
    require_once __DIR__ . '/classes/User.php';
}

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

try {
    $pdo = DB::pdo();
} catch (Throwable $t) {
    die("<div style='font-family:sans-serif; padding:20px; color:red;'><h2>Errore Connessione DB</h2>" . htmlspecialchars($t->getMessage()) . "</div>");
}

$eventId = (int)$_SESSION['active_event_id'];
$eventName = $_SESSION['active_event_name'] ?? 'Evento Attivo';

try {
    $pdo->exec("
        DELETE a1 FROM registrazioni_stato_archivio a1
        INNER JOIN registrazioni_stato_archivio a2 
        ON a1.original_id = a2.original_id AND a1.id > a2.id
    ");

    $pdo->exec("
        INSERT INTO registrazioni_stato_archivio (original_id, event_squad_id, event_id, stato, lat, lng, accuracy, data_ora)
        SELECT r.id, r.event_squad_id, r.event_id, r.stato, r.lat, r.lng, r.accuracy, r.data_ora
        FROM registrazioni_stato r
        LEFT JOIN squad_tokens st ON r.event_squad_id = st.squad_id
        WHERE st.squad_id IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM registrazioni_stato_archivio ra WHERE ra.original_id = r.id
        )
    ");

    $pdo->exec("
        DELETE r FROM registrazioni_stato r
        LEFT JOIN squad_tokens st ON r.event_squad_id = st.squad_id
        WHERE st.squad_id IS NULL
    ");
} catch (Throwable $e) {}

if (class_exists('User') && method_exists('User', 'canRead')) {
    if (!User::canRead()) {
        header('Location: dashboard.php');
        exit;
    }
    $isVolunteer = User::isVolunteer();
    $canCreate = !$isVolunteer && User::canCreate();
} else {
    $isVolunteer = false;
    $canCreate = true;
}

$msg = '';
$msg_error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($isVolunteer) {
        $msg_error = "Accesso negato: profilo in sola lettura.";
    } else {
        $action = $_POST['action'];

        if ($action === 'assign_intervention') {
            $squad_id = filter_var($_POST['squad_id'], FILTER_VALIDATE_INT);
            $titolo = trim($_POST['titolo_attivita'] ?? '');
            $indirizzo = trim($_POST['indirizzo'] ?? '');
            $contatto_nome = trim($_POST['contatto_nome'] ?? '');
            $contatto_telefono = trim($_POST['contatto_telefono'] ?? '');
            $note = trim($_POST['note'] ?? '');
            $ore = filter_var($_POST['ore_validita'] ?? 24, FILTER_VALIDATE_INT);
            if (!in_array($ore, [8, 24, 72], true)) {
                $ore = 24;
            }

            if ($squad_id > 0 && !empty($titolo)) {
                try {
                    $pdo->beginTransaction();

                    $stmtCheck = $pdo->prepare("SELECT token FROM squad_tokens WHERE squad_id = ?");
                    $stmtCheck->execute([$squad_id]);
                    if ($stmtCheck->fetch()) {
                        throw new Exception("Impossibile procedere. Questa squadra ha già un link missione attivo. Revoca il link esistente prima di assegnarne uno nuovo.");
                    }

                    $stmtInt = $pdo->prepare("INSERT INTO interventi (event_id, titolo_attivita, indirizzo, contatto_nome, contatto_telefono, note) VALUES (?, ?, ?, ?, ?, ?)");
                    $stmtInt->execute([$eventId, $titolo, $indirizzo, $contatto_nome, $contatto_telefono, $note]);
                    $intervento_id = $pdo->lastInsertId();

                    $scadenza = date('Y-m-d H:i:s', strtotime("+$ore hours"));

                    $t = bin2hex(random_bytes(16));
                    $p = str_pad((string)random_int(100000, 999999), 6, '0', STR_PAD_LEFT);

                    $stmtTok = $pdo->prepare("
                        INSERT INTO squad_tokens (squad_id, intervento_id, token, pin, token_scadenza)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmtTok->execute([$squad_id, $intervento_id, $t, $p, $scadenza]);

                    $pdo->commit();
                    $msg = "Incarico assegnato con successo e nuovo link generato.";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $msg_error = "Errore durante il salvataggio: " . $e->getMessage();
                }
            } else {
                $msg_error = "Seleziona una squadra ed inserisci il titolo dell'intervento.";
            }
        } elseif ($action === 'revoca_token') {
            $squad_id = filter_var($_POST['squad_id'], FILTER_VALIDATE_INT);
            if ($squad_id > 0) {
                try {
                    $pdo->beginTransaction();

                    $stmtArch = $pdo->prepare("
                        INSERT INTO registrazioni_stato_archivio (original_id, event_squad_id, event_id, stato, lat, lng, accuracy, data_ora)
                        SELECT id, event_squad_id, event_id, stato, lat, lng, accuracy, data_ora
                        FROM registrazioni_stato
                        WHERE event_squad_id = ?
                        AND NOT EXISTS (
                            SELECT 1 FROM registrazioni_stato_archivio ra WHERE ra.original_id = registrazioni_stato.id
                        )
                    ");
                    $stmtArch->execute([$squad_id]);

                    $stmtDelLive = $pdo->prepare("DELETE FROM registrazioni_stato WHERE event_squad_id = ?");
                    $stmtDelLive->execute([$squad_id]);

                    $stmtRev = $pdo->prepare("DELETE FROM squad_tokens WHERE squad_id = ?");
                    $stmtRev->execute([$squad_id]);

                    $pdo->commit();
                    $msg = "Link revocato con successo. I log della missione sono stati trasferiti nell'archivio storico.";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) { $pdo->rollBack(); }
                    $msg_error = "Errore durante la revoca e l'archiviazione: " . $e->getMessage();
                }
            }
        }
    }
}

if (isset($_GET['api_live'])) {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $stmtLive = $pdo->prepare("
            SELECT sq.id AS squad_id, sq.nome_squadra, sq.codice_squadra,
                   st.token_scadenza,
                   i.id AS intervento_id, i.titolo_attivita, i.indirizzo,
                   r.id AS registro_id, r.stato, r.lat AS latitudine, r.lng AS longitudine, r.accuracy AS accuratezza_metri, r.data_ora, r.letto
            FROM event_squads sq
            INNER JOIN squad_tokens st ON sq.id = st.squad_id
            LEFT JOIN interventi i ON st.intervento_id = i.id
            LEFT JOIN registrazioni_stato r ON r.id = (
                SELECT id FROM registrazioni_stato WHERE event_squad_id = sq.id ORDER BY data_ora DESC, id DESC LIMIT 1
            )
            WHERE sq.event_id = ? AND st.token IS NOT NULL AND st.token_scadenza IS NOT NULL AND st.token_scadenza > NOW()
            ORDER BY sq.id DESC
        ");
        $stmtLive->execute([$eventId]);
        $liveData = $stmtLive->fetchAll(PDO::FETCH_ASSOC);

        $hasUnread = false;
        foreach ($liveData as &$op) {
            $op['operatore_id'] = $op['squad_id'];
            $cod = trim($op['codice_squadra'] ?? '');
            $nomeBase = $op['nome_squadra'] ?? 'Squadra';
            $op['nome'] = $nomeBase;
            $op['nome_display'] = ($cod !== '') ? ($cod . ' | ' . $nomeBase) : $nomeBase;

            if (!empty($op['stato']) && (int)$op['letto'] === 0) {
                $hasUnread = true;
            }
        }
        unset($op);

        echo json_encode(['success' => true, 'operatori' => $liveData, 'haAllerte' => $hasUnread]);
    } catch (Throwable $e) {
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

$operatori = [];
$tutteLeSquadre = [];
try {
    $stmtSquadre = $pdo->prepare("
        SELECT sq.id AS squad_id, sq.nome_squadra, sq.codice_squadra, sq.referente_id, sq.vehicle_id, sq.radio_id,
               st.token, st.pin, st.token_scadenza, st.intervento_id,
               i.titolo_attivita, i.indirizzo,
               reg.id AS registro_id, reg.stato, reg.lat AS latitudine, reg.lng AS longitudine, reg.accuracy AS accuratezza_metri, reg.data_ora, reg.letto,
               v.nome AS ref_nome_vol, v.cognome AS ref_cognome_vol, v.telefono AS ref_tel_vol
        FROM event_squads sq
        LEFT JOIN squad_tokens st ON sq.id = st.squad_id
        LEFT JOIN interventi i ON st.intervento_id = i.id
        LEFT JOIN registrazioni_stato reg ON reg.id = (
            SELECT id FROM registrazioni_stato WHERE event_squad_id = sq.id ORDER BY data_ora DESC, id DESC LIMIT 1
        )
        LEFT JOIN volunteers v ON sq.referente_id = v.id
        WHERE sq.event_id = ?
        ORDER BY sq.id DESC
    ");
    $stmtSquadre->execute([$eventId]);
    $tutteLeSquadre = $stmtSquadre->fetchAll(PDO::FETCH_ASSOC);

    foreach ($tutteLeSquadre as &$op) {
        $sqId = $op['squad_id'];

        $codiceCompleto = trim($op['codice_squadra'] ?? '');
        $nomeBase = $op['nome_squadra'] ?? 'Squadra';
        $op['nome_squadra_display'] = ($codiceCompleto !== '') ? ($codiceCompleto . ' | ' . $nomeBase) : $nomeBase;

        $op['ref_nome'] = '';
        $op['ref_telefono'] = '';
        if (!empty($op['ref_nome_vol'])) {
            $op['ref_nome'] = trim($op['ref_nome_vol'] . ' ' . $op['ref_cognome_vol']);
            $op['ref_telefono'] = $op['ref_tel_vol'] ?? '';
        }

        $op['mezzo_info'] = 'A piedi';
        if (!empty($op['vehicle_id'])) {
            try {
                $stM = $pdo->prepare("SELECT tipo_mezzo, sigla_radio, targa FROM mezzi WHERE id = ?");
                $stM->execute([$op['vehicle_id']]);
                if ($m = $stM->fetch(PDO::FETCH_ASSOC)) {
                    $op['mezzo_info'] = $m['tipo_mezzo'] . ' (' . ($m['sigla_radio'] ?: $m['targa']) . ')';
                }
            } catch (Throwable $e) {}
        }

        $op['radio_info'] = 'Nessuna radio';
        if (!empty($op['radio_id'])) {
            try {
                $stR = $pdo->prepare("SELECT codice_radio FROM radio WHERE id = ?");
                $stR->execute([$op['radio_id']]);
                if ($r = $stR->fetch(PDO::FETCH_ASSOC)) {
                    $op['radio_info'] = 'Radio ' . $r['codice_radio'];
                }
            } catch (Throwable $e) {}
        }

        if (!empty($op['token'])) {
            $operatori[] = $op;
        }
    }
    unset($op);

} catch (Throwable $e) {
    $msg_error = "Errore lettura squadre: " . $e->getMessage();
}

$storicoRaggruppato = [
    'LIVE' => [],
    'ARCHIVIO' => []
];

try {
    $stmtStorico = $pdo->prepare("
        SELECT r.id, r.stato, r.data_ora, r.lat AS latitudine, r.lng AS longitudine, r.accuracy AS accuratezza_metri,
               sq.nome_squadra, sq.codice_squadra,
               i.titolo_attivita, i.indirizzo, 'LIVE' AS origine_log
        FROM registrazioni_stato r
        INNER JOIN event_squads sq ON r.event_squad_id = sq.id
        LEFT JOIN squad_tokens st ON sq.id = st.squad_id
        LEFT JOIN interventi i ON st.intervento_id = i.id
        WHERE sq.event_id = ?

        UNION ALL

        SELECT ra.original_id AS id, ra.stato, ra.data_ora, ra.lat AS latitudine, ra.lng AS longitudine, ra.accuracy AS accuratezza_metri,
               sq.nome_squadra, sq.codice_squadra,
               'Missione Conclusa o Revocata' AS titolo_attivita, '' AS indirizzo, 'ARCHIVIO' AS origine_log
        FROM registrazioni_stato_archivio ra
        INNER JOIN event_squads sq ON ra.event_squad_id = sq.id
        WHERE sq.event_id = ?
        GROUP BY ra.original_id

        ORDER BY data_ora DESC, id DESC
    ");
    $stmtStorico->execute([$eventId, $eventId]);
    $rawLog = $stmtStorico->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rawLog as $logItem) {
        $tipo = $logItem['origine_log'];
        $titolo = !empty($logItem['titolo_attivita']) ? $logItem['titolo_attivita'] : 'Intervento Senza Titolo';
        if (!empty($logItem['indirizzo'])) {
            $titolo .= ' (' . $logItem['indirizzo'] . ')';
        }
        $storicoRaggruppato[$tipo][$titolo][] = $logItem;
    }
} catch (Throwable $e) {
    $msg_error .= ($msg_error ? " | " : "") . "Errore lettura log storico: " . $e->getMessage();
}

$dir = rtrim(dirname($_SERVER['PHP_SELF']), '/\\');
$baseUrl = "https://" . $_SERVER['HTTP_HOST'] . $dir;
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Tracciamento Squadre • GEEM Hub</title>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" />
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
            max-width: 1350px; 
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
            gap: 12px;
        }

        

        .subtitle { 
            color: var(--text-muted); 
            font-size: 0.95rem; 
            margin-top: 4px;
        }

        .audio-banner {
            background: #fffbebf5;
            border: 1px solid #f59e0b;
            color: #92400e;
            padding: 14px 20px;
            border-radius: 14px;
            text-align: center;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            margin-bottom: 25px;
            box-shadow: 0 4px 15px rgba(245, 158, 11, 0.1);
            transition: all 0.2s;
        }
        .audio-banner.active {
            background: #f0fdf4;
            border-color: #86efac;
            color: #166534;
            box-shadow: 0 4px 15px rgba(22, 101, 52, 0.08);
        }

        

        .map-section {
            display: grid;
            grid-template-columns: 360px 1fr;
            gap: 20px;
            min-height: 580px;
            margin-bottom: 30px;
        }

        #sidebar {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 16px;
            padding: 20px;
            overflow-y: auto;
            max-height: 580px;
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
        }

        #map {
            width: 100%;
            height: 100%;
            min-height: 580px;
            border-radius: 16px;
            border: 1px solid var(--border-color);
            box-shadow: 0 4px 20px rgba(0,0,0,0.03);
            z-index: 1;
        }

        .op-card {
            background: #fafafa;
            border: 1px solid var(--border-color);
            border-radius: 12px;
            padding: 14px;
            margin-bottom: 12px;
        }

        @keyframes pulseAlert {
            0% { border-color: var(--geem-red); box-shadow: 0 0 0 0 rgba(227, 6, 19, 0.4); }
            70% { border-color: var(--geem-red); box-shadow: 0 0 0 8px rgba(227, 6, 19, 0); }
            100% { border-color: var(--geem-red); box-shadow: 0 0 0 0 rgba(227, 6, 19, 0); }
        }
        .unread-alert { 
            animation: pulseAlert 1.2s infinite; 
            background: #fef2f2; 
            border: 1px solid #fca5a5; 
        }

        
        
        
        
        .btn-danger { background: #dc2626; font-size: 0.78rem; padding: 6px 12px; }
        .btn-danger:hover { background: #b91c1c; }
        
        .btn-ack { 
            width: 100%; 
            padding: 8px 12px; 
            background: var(--geem-red); 
            color: #fff; 
            border: none; 
            border-radius: 6px; 
            font-weight: 600; 
            cursor: pointer; 
            margin-top: 8px; 
            font-size: 0.82rem; 
        }
        .btn-ack:hover { background: var(--geem-dark); }

        .btn-sec-map { 
            display: block; 
            width: 100%; 
            padding: 10px; 
            background: #0284c7; 
            color: #ffffff; 
            text-align: center; 
            text-decoration: none; 
            font-weight: 600; 
            border-radius: 8px; 
            font-size: 0.85rem; 
            margin-bottom: 15px; 
            transition: background 0.2s;
        }
        .btn-sec-map:hover { background: #0369a1; }

        
        
        
        
        textarea.form-control { resize: vertical; min-height: 80px; }
        .section-title { border-bottom: 1px solid #eaeaea; padding-bottom: 8px; margin: 0 0 18px 0; color: var(--text-muted); font-size: 0.8rem; text-transform: uppercase; font-weight: 700; letter-spacing: 0.5px; }

        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            min-width: 900px;
        }
        .table-custom th, .table-custom td { padding: 12px 10px; text-align: left; border-bottom: 1px solid #eaeaea; font-size: 0.88rem; vertical-align: middle; }
        .table-custom th { background: #fafafa; color: var(--text-main); font-weight: 600; text-transform: uppercase; font-size: 0.72rem; letter-spacing: 0.5px; }

        .badge { background: #334155; color: white; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        
        .badge-archivio { background: #fef3c7; color: #92400e; padding: 4px 10px; border-radius: 20px; font-size: 0.72rem; font-weight: 600; display: inline-block; }
        
        .badge-pin { 
            background: #0f172a; 
            color: #ffffff; 
            padding: 5px 12px; 
            border-radius: 6px; 
            font-family: monospace; 
            font-size: 0.95rem; 
            font-weight: 800; 
            letter-spacing: 1px;
            display: inline-block;
            min-width: 75px;
            text-align: center;
            border: 1px solid #334155;
        }
        
        .badge-resource { background: #e0f2fe; color: #0369a1; padding: 4px 8px; border-radius: 6px; font-size: 0.78rem; font-weight: 600; }

        
        

        textarea.msg-box { width: 100%; font-family: monospace; font-size: 0.8rem; height: 75px; background: #fafafa; border: 1px solid var(--border-color); border-radius: 8px; padding: 8px; resize: none; }
        .squad-label { background: #1d1d1f !important; color: #ffffff !important; border: 1px solid #0284c7 !important; border-radius: 6px !important; font-weight: 700 !important; font-size: 0.78rem !important; padding: 3px 8px !important; }

        details summary::-webkit-details-marker { display: none; }
        details summary { list-style: none; user-select: none; }

        @media (max-width: 900px) {
            .map-section { grid-template-columns: 1fr; }
            #sidebar { max-height: 350px; }
            #map { min-height: 400px; }
            .form-grid { grid-template-columns: 1fr; gap: 12px; }
            .command-wrapper { padding: 0 12px; margin: 15px auto; }
            .page-header-box { padding: 18px 20px; border-radius: 16px; }
            .card-panel { padding: 15px; border-radius: 14px; }
        }

        @media print {
            .audio-banner, .btn-sec-map, .btn, nav, .form-grid, button { display: none !important; }
            body { background: white; padding: 0; }
            .command-wrapper { max-width: 100%; margin: 0; padding: 0; }
            .card-panel { box-shadow: none; border: none; padding: 0; }
            details { open: open !important; }
        }
    </style>
</head>
<body>
    <?php if (file_exists('nav.php')) { include 'nav.php'; } ?>

    <div class="command-wrapper">

        <div id="audioBtn" class="audio-banner" onclick="attivaAudioIniziale()">
            🔔 CLICK QUI PER ATTIVARE IL SUONO DEGLI ALLARMI (Richiesto dal Browser)
        </div>

        <div class="page-header-box">
            <div>
                <h1>Tracciamento Squadre e Sala Operativa</h1>
                <p class="subtitle">Evento: <strong><?= htmlspecialchars($eventName) ?></strong> • Sincronizzazione automatica ogni 2s</p>
            </div>
            <a href="evento_dashboard.php" class="btn btn-secondary">Torna alla Dashboard</a>
        </div>

        <?php if ($msg): ?><div class="msg"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
        <?php if ($msg_error): ?><div class="err"><?= htmlspecialchars($msg_error) ?></div><?php endif; ?>

        <div class="map-section">
            <div id="sidebar">
                <div class="section-title">Squadre e Segnalazioni</div>
                <a href="mappa_secondaria.php" target="_blank" class="btn-sec-map">🖥️ Apri Mappa Secondo Monitor</a>
                <div id="squadre-container">
                    <p style="color:var(--text-muted); font-size:0.85rem;">Caricamento stato squadre...</p>
                </div>
            </div>
            <div class="map-wrap"><div id="map"></div><div id="mapTileError" class="map-tile-error" role="alert"><div><h2>Mappa non disponibile</h2><p>Il servizio cartografico OpenStreetMap non ha fornito le piastrelle. Le squadre e gli stati restano visibili nella colonna a sinistra.</p><button type="button" id="mapTileRetry">Riprova</button></div></div></div>
        </div>

        <?php if ($canCreate): ?>
        <div class="card-panel">
            <div class="section-title">Assegna Incarico a Squadra Libera da Gestione Forze</div>
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="assign_intervention">
                <div class="form-grid">
                    <div class="form-group u-grid-full">
                        <label>Seleziona Squadra Libera dall'Evento *</label>
                        <select name="squad_id" class="form-control" required>
                            <option value="">-- Seleziona la Squadra --</option>
                            <?php foreach ($tutteLeSquadre as $sqItem): ?>
                                <?php if (empty($sqItem['token'])): ?>
                                    <option value="<?= $sqItem['squad_id'] ?>">
                                        <?= htmlspecialchars($sqItem['nome_squadra_display']) ?> (Ref: <?= htmlspecialchars($sqItem['ref_nome'] ?: 'N/D') ?>) | Mezzo: <?= htmlspecialchars($sqItem['mezzo_info']) ?> | <?= htmlspecialchars($sqItem['radio_info']) ?>
                                    </option>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <div class="form-group">
                        <label>Titolo Intervento / Attività *</label>
                        <input type="text" name="titolo_attivita" class="form-control" required placeholder="Es. Assistenza Sanitaria">
                    </div>

                    <div class="form-group">
                        <label>Indirizzo Destinazione</label>
                        <input type="text" name="indirizzo" class="form-control" placeholder="Via, Civico, Città">
                    </div>

                    <div class="form-group">
                        <label>Referente in Loco</label>
                        <input type="text" name="contatto_nome" class="form-control" placeholder="Nome referente destinatario">
                    </div>

                    <div class="form-group">
                        <label>Telefono Referente Loco</label>
                        <input type="text" name="contatto_telefono" class="form-control" placeholder="Recapito telefonico">
                    </div>

                    <div class="form-group u-grid-full">
                        <label>Durata Validità Link</label>
                        <select name="ore_validita" class="form-control">
                            <option value="8">8 ore</option>
                            <option value="24" selected>24 ore</option>
                            <option value="72">72 ore</option>
                        </select>
                    </div>

                    <div class="form-group u-grid-full">
                        <label>Note Operative per la Squadra</label>
                        <textarea name="note" class="form-control" placeholder="Note speciali o istruzioni per gli operatori..."></textarea>
                    </div>
                </div>
                <button type="submit" class="btn">Assegna Incarico alla Squadra</button>
            </form>
        </div>
        <?php endif; ?>

        <div class="card-panel">
            <div class="section-title">Elenco Squadre con Link Missione e Messaggio WhatsApp</div>
            <?php if (empty($operatori)): ?>
                <p style="color:var(--text-muted); font-size:0.9rem;">Nessuna squadra con missione attiva al momento.</p>
            <?php else: ?>
                <table class="table-custom">
                    <thead>
                        <tr>
                            <th>Squadra e Referente</th>
                            <th>Mezzo Assegnato</th>
                            <th>Radio</th>
                            <th>Incarico Attuale</th>
                            <th>PIN</th>
                            <th>Scadenza Link</th>
                            <th>Messaggio WhatsApp & Gestione Link</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($operatori as $op): ?>
                            <?php 
                            $link = $baseUrl . "/tracker.php?token=" . $op['token']; 
                            $msgWa = "Ciao " . $op['nome_squadra_display'] . ",\n"
                                    . "Ecco il link per la tua scheda di lavoro:\n" . $link . "\n\n"
                                    . "ATTENZIONE:\n"
                                    . "1. Apri il link dal browser del telefono (Safari o Chrome) e NON dentro la chat di WhatsApp.\n"
                                    . "2. Quando richiesto inserisci questo PIN: " . ($op['pin'] ?: 'N/D');

                            $isScaduto = false;
                            if (empty($op['token_scadenza'])) {
                                $scadenzaFormatted = 'Senza scadenza: da revocare';
                                $isScaduto = true;
                            } else {
                                $scadenzaFormatted = date('d/m/Y H:i', strtotime($op['token_scadenza']));
                                if (strtotime($op['token_scadenza']) <= time()) {
                                    $scadenzaFormatted .= ' (scaduto)';
                                    $isScaduto = true;
                                }
                            }
                            ?>
                            <tr>
                                <td>
                                    <strong><?= htmlspecialchars($op['nome_squadra_display']) ?></strong><br>
                                    <small class="u-text-muted">Ref: <?= htmlspecialchars($op['ref_nome'] ?: 'N/D') ?> <?= $op['ref_telefono'] ? '(' . htmlspecialchars($op['ref_telefono']) . ')' : '' ?></small>
                                </td>
                                <td><span class="badge-resource"><?= htmlspecialchars($op['mezzo_info']) ?></span></td>
                                <td><span class="badge-resource" style="background:#f1f5f9; color:#475569;"><?= htmlspecialchars($op['radio_info']) ?></span></td>
                                <td>
                                    <strong>#<?= $op['intervento_id'] ?> - <?= htmlspecialchars($op['titolo_attivita']) ?></strong><br>
                                    <small class="u-text-muted"><?= htmlspecialchars($op['indirizzo'] ?? 'Indirizzo non specificato') ?></small>
                                </td>
                                <td>
                                    <span class="badge-pin" data-pin="<?= htmlspecialchars($op['pin'] ?: 'N/D') ?>">••••••</span>
                                    <button type="button" class="btn-sm btn-secondary" onclick="const s=this.previousElementSibling; const show=s.textContent.includes('•'); s.textContent=show?s.dataset.pin:'••••••'; this.textContent=show?'Nascondi':'Mostra';">Mostra</button>
                                </td>
                                <td><strong style="color:#b2040f; font-size:0.85rem;"><?= htmlspecialchars($scadenzaFormatted) ?></strong></td>
                                <td>
                                    <details>
                                        <summary style="cursor:pointer; font-weight:600; margin-bottom:6px;">Mostra messaggio con link e PIN</summary>
                                        <textarea class="msg-box" readonly onclick="this.select()"><?= htmlspecialchars($msgWa) ?></textarea>
                                    </details>
                                    <?php if (!$isVolunteer): ?>
                                        <form method="POST" onsubmit="return confirm('Sei sicuro di voler revocare questo link? I log correnti verranno archiviati in sicurezza.');" style="margin-top:6px;">
<?= geem_csrf_field() ?>
                                            <input type="hidden" name="action" value="revoca_token">
                                            <input type="hidden" name="squad_id" value="<?= $op['squad_id'] ?>">
                                            <button type="submit" class="btn btn-danger">🗑️ Revoca e Archivia Missione</button>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>

        <div class="card-panel">
            <div class="section-title u-mb-20">Registro Cronologico Raggruppato (Menu Espandibili)</div>

            <h2 style="font-size:1.1rem; color:#0369a1; margin-bottom:15px; border-bottom:2px solid #e0f2fe; padding-bottom:6px;">🟢 Log Missioni In Corso (LIVE)</h2>
            <?php if (empty($storicoRaggruppato['LIVE'])): ?>
                <p style="color:var(--text-muted); font-size:0.9rem; margin-bottom:25px;">Nessuno stato operativo live registrato al momento.</p>
            <?php else: ?>
                <?php foreach ($storicoRaggruppato['LIVE'] as $interventoGruppo => $righeLog): ?>
                    <details style="background:#f0f9ff; border:1px solid #bae6fd; border-radius:12px; padding:12px 16px; margin-bottom:15px;">
                        <summary style="font-size:0.95rem; font-weight:700; color:#0369a1; cursor:pointer; display:flex; justify-content:space-between; align-items:center;">
                            <span>🎯 Intervento: <?= htmlspecialchars($interventoGruppo) ?></span>
                            <span style="font-size:0.8rem; font-weight:600; background:#bae6fd; color:#0369a1; padding:3px 10px; border-radius:12px; margin-left:auto;"><?= count($righeLog) ?> registrazioni 🔽</span>
                        </summary>
                        <div style="margin-top:14px; overflow-x:auto;">
                            <table class="table-custom" style="background:#fff; border-radius:8px; overflow:hidden;">
                                <thead>
                                    <tr>
                                        <th>Data e Ora</th>
                                        <th>Squadra</th>
                                        <th>Stato Comunicato</th>
                                        <th>Precisione GPS</th>
                                        <th>Mappa</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($righeLog as $evt): ?>
                                        <?php
                                        $cEvt = trim($evt['codice_squadra'] ?? '');
                                        $nomeEvt = $evt['nome_squadra'] ?? 'Squadra';
                                        $lblEvt = ($cEvt !== '') ? ($cEvt . ' | ' . $nomeEvt) : $nomeEvt;
                                        ?>
                                        <tr>
                                            <td style="font-family:monospace; font-weight:700; color:#0284c7;"><?= date('d/m/Y H:i:s', strtotime($evt['data_ora'])) ?></td>
                                            <td><strong><?= htmlspecialchars($lblEvt) ?></strong></td>
                                            <td><span class="badge-disponibile"><?= htmlspecialchars($evt['stato']) ?></span></td>
                                            <td>+/- <?= round($evt['accuratezza_metri'] ?? 0, 1) ?> metri</td>
                                            <td>
                                                <?php if (!empty($evt['latitudine']) && !empty($evt['longitudine'])): ?>
                                                    <a href="https://www.google.com/maps?q=<?= $evt['latitudine'] ?>,<?= $evt['longitudine'] ?>" target="_blank" style="color:#0284c7; font-weight:600; text-decoration:none;">
                                                        📍 Apri Coordinate
                                                    </a>
                                                <?php else: ?>
                                                    <span class="u-text-muted">N/D</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endforeach; ?>
            <?php endif; ?>

            <h2 style="font-size:1.1rem; color:#92400e; margin-top:35px; margin-bottom:15px; border-bottom:2px solid #fef3c7; padding-bottom:6px;">📁 Archivio Missioni Concluse e Revocate</h2>
            <?php if (empty($storicoRaggruppato['ARCHIVIO'])): ?>
                <p style="color:var(--text-muted); font-size:0.9rem;">Nessuna registrazione in archivio storico.</p>
            <?php else: ?>
                <?php foreach ($storicoRaggruppato['ARCHIVIO'] as $interventoGruppo => $righeLog): ?>
                    <details style="background:#fffbe0; border:1px solid #fef08a; border-radius:12px; padding:12px 16px; margin-bottom:15px;">
                        <summary style="font-size:0.95rem; font-weight:700; color:#92400e; cursor:pointer; display:flex; justify-content:space-between; align-items:center;">
                            <span>📦 <?= htmlspecialchars($interventoGruppo) ?></span>
                            <span style="font-size:0.8rem; font-weight:600; background:#fef08a; color:#92400e; padding:3px 10px; border-radius:12px; margin-left:auto;"><?= count($righeLog) ?> registrazioni 🔽</span>
                        </summary>
                        <div style="margin-top:14px; overflow-x:auto;">
                            <table class="table-custom" style="background:#fff; border-radius:8px; overflow:hidden;">
                                <thead>
                                    <tr>
                                        <th>Data e Ora</th>
                                        <th>Squadra</th>
                                        <th>Stato Registrato</th>
                                        <th>Precisione GPS</th>
                                        <th>Mappa</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($righeLog as $evt): ?>
                                        <?php
                                        $cEvt = trim($evt['codice_squadra'] ?? '');
                                        $nomeEvt = $evt['nome_squadra'] ?? 'Squadra';
                                        $lblEvt = ($cEvt !== '') ? ($cEvt . ' | ' . $nomeEvt) : $nomeEvt;
                                        ?>
                                        <tr>
                                            <td style="font-family:monospace; font-weight:700; color:#b45309;"><?= date('d/m/Y H:i:s', strtotime($evt['data_ora'])) ?></td>
                                            <td><strong><?= htmlspecialchars($lblEvt) ?></strong></td>
                                            <td><span class="badge-archivio"><?= htmlspecialchars($evt['stato']) ?></span></td>
                                            <td>+/- <?= round($evt['accuratezza_metri'] ?? 0, 1) ?> metri</td>
                                            <td>
                                                <?php if (!empty($evt['latitudine']) && !empty($evt['longitudine'])): ?>
                                                    <a href="https://www.google.com/maps?q=<?= $evt['latitudine'] ?>,<?= $evt['longitudine'] ?>" target="_blank" style="color:#b45309; font-weight:600; text-decoration:none;">
                                                        📍 Apri Coordinate
                                                    </a>
                                                <?php else: ?>
                                                    <span class="u-text-muted">N/D</span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </details>
                <?php endforeach; ?>
            <?php endif; ?>

        </div>

    </div>

    <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
    <script>
    const map = L.map('map').setView([41.9028, 12.4964], 6);

let osmLayer = null;
let osmTileErrors = 0;
function mostraErroreMappa() {
    const box = document.getElementById('mapTileError');
    if (box) { box.classList.add('visible'); box.style.display = 'grid'; }
    if (osmLayer && map.hasLayer(osmLayer)) map.removeLayer(osmLayer);
}
function nascondiErroreMappa() {
    const box = document.getElementById('mapTileError');
    if (box) { box.classList.remove('visible'); box.style.display = 'none'; }
}
async function caricaMappaOsm() {
    nascondiErroreMappa();
    osmTileErrors = 0;
    try {
        // Una sola piastrella di controllo: se OSM blocca, niente schermo
        // pieno di riquadri 403. Il Referer contiene solo l'origine.
        const probe = await fetch('https://tile.openstreetmap.org/6/33/23.png', {
            referrerPolicy: 'strict-origin-when-cross-origin',
            cache: 'default'
        });
        if (!probe.ok || probe.headers.get('x-blocked')) {
            mostraErroreMappa();
            return;
        }
    } catch (e) {
        // Se il controllo non e' leggibile, Leaflet prova comunque e
        // tileerror sotto gestisce un fallimento reale delle immagini.
    }
    if (!osmLayer) {
        osmLayer = L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a>'
        });
        osmLayer.on('tileerror', function() {
            osmTileErrors++;
            if (osmTileErrors >= 3) mostraErroreMappa();
        });
        osmLayer.on('tileload', function() { osmTileErrors = 0; nascondiErroreMappa(); });
    }
    if (!map.hasLayer(osmLayer)) osmLayer.addTo(map);
}
document.getElementById('mapTileRetry')?.addEventListener('click', caricaMappaOsm);
caricaMappaOsm();

    let markers = {};
    let targetMarkers = {};
    let distanceLines = {};
    let audioAttivo = false;
    const alertAudio = null; // Audio opzionale non incluso nel pacchetto
    alertAudio.preload = 'auto';

    function attivaAudioIniziale() {
        try {
            audioAttivo = true;
            alertAudio?.play().then(() => {
                alertAudio.pause();
                alertAudio.currentTime = 0;
            }).catch(e => console.log("Riproduzione test mp3 bloccata:", e));

            const banner = document.getElementById('audioBtn');
            banner.className = 'audio-banner active';
            banner.innerText = '🔊 NOTIFICHE SONORE ATTIVE (Solo MP3)';
            suonaSegnaleAcustico();
        } catch(e) {
            console.error("Errore attivazione audio:", e);
        }
    }

    document.addEventListener('click', function() {
        if (!audioAttivo) {
            attivaAudioIniziale();
        }
    }, { once: true });

    function suonaSegnaleAcustico() {
        if (audioAttivo) {
            alertAudio.currentTime = 0;
            alertAudio?.play().catch(err => {
                console.log("Errore riproduzione audio allerta:", err);
            });
        }
    }

    function geocodificaIndirizzo(indirizzo, callback) {
        if (!indirizzo) return;
        let queryIndirizzo = indirizzo;
        const parti = indirizzo.split(',');
        if (parti.length > 3) {
            queryIndirizzo = parti.slice(-3).join(',').trim();
        }
        const url = 'https://nominatim.openstreetmap.org/search?format=json&q=' + encodeURIComponent(queryIndirizzo);
        fetch(url, { headers: { 'User-Agent': 'GEEM-Emergency-System' } })
            .then(res => res.json())
            .then(data => {
                if (data && data.length > 0) {
                    callback(parseFloat(data[0].lat), parseFloat(data[0].lon));
                } else if (queryIndirizzo !== indirizzo) {
                    const urlFallback = 'https://nominatim.openstreetmap.org/search?format=json&q=' + encodeURIComponent(parti[parti.length - 1].trim());
                    fetch(urlFallback, { headers: { 'User-Agent': 'GEEM-Emergency-System' } })
                        .then(res => res.json())
                        .then(dataFb => {
                            if (dataFb && dataFb.length > 0) {
                                callback(parseFloat(dataFb[0].lat), parseFloat(dataFb[0].lon));
                            }
                        });
                }
            })
            .catch(err => console.error("Errore geocodifica:", err));
    }

    function gestisciAggiornamentoLive() {
        fetch('tracciamento.php?api_live=1')
        .then(res => res.json())
        .then(data => {
            const container = document.getElementById('squadre-container');
            let htmlSidebar = '';
            let bounds = [];

            if (!data.operatori || data.operatori.length === 0) {
                const emptyHtml = '<p style="color:var(--text-muted); font-size:0.85rem;">Nessuna squadra con missione attiva.</p>';
                if (container.innerHTML !== emptyHtml) {
                    container.innerHTML = emptyHtml;
                }
                return;
            }

            data.operatori.forEach(op => {
                const isUnread = (op.stato && parseInt(op.letto) === 0);
                const unreadClass = isUnread ? 'unread-alert' : '';
                const nomeLabel = op.nome_display || op.nome;

                let squadraLat = null;
                let squadraLng = null;
                if (op.stato && op.latitudine && op.longitudine) {
                    squadraLat = parseFloat(op.latitudine);
                    squadraLng = parseFloat(op.longitudine);
                    bounds.push([squadraLat, squadraLng]);
                }

                let distText = '';
                if (op.indirizzo && op.intervento_id) {
                    const intId = op.intervento_id;
                    const destTitolo = op.titolo_attivita;
                    const destIndirizzo = op.indirizzo;
                    const opId = op.operatore_id;

                    if (targetMarkers[intId]) {
                        const targetLatLng = targetMarkers[intId].getLatLng();
                        bounds.push([targetLatLng.lat, targetLatLng.lng]);

                        if (squadraLat !== null && squadraLng !== null) {
                            const distMeters = map.distance([squadraLat, squadraLng], [targetLatLng.lat, targetLatLng.lng]);
                            let distStr = distMeters > 1000 ? (distMeters / 1000).toFixed(2) + ' km' : Math.round(distMeters) + ' metri';
                            distText = '📏 Distanza da obiettivo: ' + distStr;

                            if (distanceLines[opId]) {
                                distanceLines[opId].setLatLngs([[squadraLat, squadraLng], [targetLatLng.lat, targetLatLng.lng]]);
                            } else {
                                distanceLines[opId] = L.polyline([[squadraLat, squadraLng], [targetLatLng.lat, targetLatLng.lng]], { color: '#7c3aed', weight: 4, dashArray: '8, 8' }).addTo(map);
                            }
                        }
                    } else {
                        geocodificaIndirizzo(destIndirizzo, function(tLat, tLng) {
                            const targetIcon = L.divIcon({
                                className: 'custom-target-icon',
                                html: '<div style="background:#2563eb; color:white; padding:4px 8px; border-radius:4px; font-weight:bold; font-size:11px; white-space:nowrap; border:1px solid white; box-shadow:0 2px 5px rgba(0,0,0,0.3);">🎯 ' + escapeHtml(destTitolo) + '</div>',
                                iconSize: [120, 30]
                            });
                            const tMarker = L.marker([tLat, tLng], { icon: targetIcon }).addTo(map);
                            tMarker.bindPopup('<b>Obiettivo:</b> ' + escapeHtml(destTitolo) + '<br><b>Indirizzo:</b> ' + escapeHtml(destIndirizzo));
                            targetMarkers[intId] = tMarker;
                        });
                    }
                }

                htmlSidebar += `
                    <div class="op-card ${unreadClass}">
                        <div style="display:flex; justify-content:space-between; align-items:center;">
                            <strong>${escapeHtml(nomeLabel)}</strong>
                            <span class="badge">${escapeHtml(op.stato || 'N/A')}</span>
                        </div>
                        <div style="font-size:0.8rem; color:#334155; margin-top:6px; background:#fff; padding:6px; border-radius:6px; border:1px solid var(--border-color);">
                            <strong>${escapeHtml(op.titolo_attivita || 'Nessun incarico')}</strong><br>
                            ${escapeHtml(op.indirizzo || 'Senza indirizzo')}
                            <div style="margin-top:4px; font-weight:bold; color:#2563eb;">${distText}</div>
                        </div>
                `;

                if (op.stato) {
                    if (isUnread) {
                        htmlSidebar += `<button class="btn-ack" onclick="accettaAllerta(${op.registro_id})">⚠️ ACCETTA ALLERTA</button>`;
                    }

                    if (squadraLat !== null && squadraLng !== null) {
                        htmlSidebar += `<button style="margin-top:6px; width:100%; padding:6px; background:#1d1d1f; color:#fff; border:none; border-radius:6px; cursor:pointer; font-size:0.78rem; font-weight:600;" onclick="focalizza(${squadraLat}, ${squadraLng})">📍 Vedi su Mappa</button>`;

                        const testoPopup = `<b>${escapeHtml(nomeLabel)}</b> [${escapeHtml(op.stato)}]`;
                        if (markers[op.operatore_id]) {
                            markers[op.operatore_id].setLatLng([squadraLat, squadraLng]);
                            markers[op.operatore_id].setTooltipContent(testoPopup);
                        } else {
                            const marker = L.marker([squadraLat, squadraLng]).addTo(map);
                            marker.bindTooltip(testoPopup, {
                                permanent: true,
                                direction: 'top',
                                className: 'squad-label',
                                offset: [0, -15]
                            });
                            markers[op.operatore_id] = marker;
                        }
                    }
                }

                htmlSidebar += `</div>`;
            });

            if (container.innerHTML !== htmlSidebar) {
                container.innerHTML = htmlSidebar;
            }

            if (bounds.length > 0 && !window.mapCentered) {
                map.fitBounds(bounds, { padding: [50, 50], maxZoom: 15 });
                window.mapCentered = true;
            }

            if (data.haAllerte) {
                suonaSegnaleAcustico();
            }
        })
        .catch(err => console.error("Errore aggiornamento 2s:", err));
    }

    function focalizza(lat, lng) {
        map.setView([lat, lng], 16);
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function accettaAllerta(registroId) {
        let formData = new FormData();
        formData.append('registro_id', registroId);
        formData.append('csrf_token', '<?= geem_csrf_token() ?>');

        fetch('accetta_allerta.php', {
            method: 'POST',
            body: formData
        })
        .then(res => res.json())
        .then(data => {
            if (data.success) {
                gestisciAggiornamentoLive();
            } else {
                alert('Errore: ' + data.message);
            }
        });
    }

    function escapeHtml(text) {
        if (!text) return '';
        return String(text).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    gestisciAggiornamentoLive();
    setInterval(gestisciAggiornamentoLive, 2000);
    </script>
</body>
</html>