<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

$pdo = DB::pdo();
$currentTenantId = User::getComitatoId();

// 1. AUTO-SETUP DATABASE: Creazione tabella contatti tenant se non esiste
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_contacts (
        comitato_id INT NOT NULL,
        ruolo VARCHAR(50) NOT NULL,
        nome VARCHAR(255),
        telefono VARCHAR(50),
        email VARCHAR(255),
        PRIMARY KEY (comitato_id, ruolo)
    )");
} catch (\Exception $e) {}

// 2. VERIFICA PRIVILEGI ADMIN PER MODIFICA
$isTenantAdmin = false;
if (User::isGeneralAdmin()) {
    $isTenantAdmin = true;
} elseif (method_exists('User', 'isAdmin') && User::isAdmin()) {
    $isTenantAdmin = true;
} elseif (method_exists('User', 'isTenantAdmin') && User::isTenantAdmin()) {
    $isTenantAdmin = true;
} elseif (isset($_SESSION['ruolo']) && $_SESSION['ruolo'] === 'admin') {
    $isTenantAdmin = true;
}

// 3. SALVATAGGIO DATI CONTATTO (Se inviato dal form Modale)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'save_contacts' && $isTenantAdmin && $currentTenantId !== null) {
    
    $stmt = $pdo->prepare("INSERT INTO tenant_contacts (comitato_id, ruolo, nome, telefono, email) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE nome=VALUES(nome), telefono=VALUES(telefono), email=VALUES(email)");
    
    // Salva Delegato
    $stmt->execute([$currentTenantId, 'delegato', trim($_POST['del_nome'] ?? ''), trim($_POST['del_tel'] ?? ''), trim($_POST['del_email'] ?? '')]);
    // Salva Sala Operativa
    $stmt->execute([$currentTenantId, 'sala_operativa', trim($_POST['sala_nome'] ?? ''), trim($_POST['sala_tel'] ?? ''), trim($_POST['sala_email'] ?? '')]);
    
    header("Location: dashboard.php?msg=contacts_saved");
    exit;
}

// 4. RECUPERO CONTATTI DAL DATABASE PER IL COMITATO ATTIVO
$contactsData = [];
if ($currentTenantId !== null) {
    $stmtCont = $pdo->prepare("SELECT ruolo, nome, telefono, email FROM tenant_contacts WHERE comitato_id = ?");
    $stmtCont->execute([$currentTenantId]);
    $contactsData = $stmtCont->fetchAll(PDO::FETCH_ASSOC);
}

$delegato = ['nome' => 'Non assegnato', 'telefono' => '', 'email' => ''];
$salaOperativa = ['nome' => 'Sala Operativa (ND)', 'telefono' => '', 'email' => ''];

foreach ($contactsData as $c) {
    if ($c['ruolo'] === 'delegato') $delegato = $c;
    if ($c['ruolo'] === 'sala_operativa') $salaOperativa = $c;
}

if (isset($_GET['ajax_search'])) {
    header('Content-Type: application/json; charset=utf-8');
    $q = trim($_GET['q'] ?? '');
    if (strlen($q) < 2) {
        echo json_encode(['success' => true, 'results' => []]);
        exit;
    }

    if ($currentTenantId !== null) {
        $stmt = $pdo->prepare("
            SELECT v.id, v.nome, v.cognome, v.telefono, v.comitato,
                   (SELECT sq.nome_squadra FROM event_squad_members sm JOIN event_squads sq ON sm.event_squad_id = sq.id WHERE sm.volunteer_id = v.id LIMIT 1) as squadra,
                   (SELECT e.nome FROM event_volunteers ev JOIN events e ON ev.event_id = e.id WHERE ev.volunteer_id = v.id ORDER BY e.inizio DESC LIMIT 1) as evento
            FROM volunteers v
            WHERE (v.nome LIKE ? OR v.cognome LIKE ? OR v.telefono LIKE ?) AND v.comitato_id = ?
            LIMIT 6
        ");
        $like = "%$q%";
        $stmt->execute([$like, $like, $like, $currentTenantId]);
    } else {
        $stmt = $pdo->prepare("
            SELECT v.id, v.nome, v.cognome, v.telefono, v.comitato,
                   (SELECT sq.nome_squadra FROM event_squad_members sm JOIN event_squads sq ON sm.event_squad_id = sq.id WHERE sm.volunteer_id = v.id LIMIT 1) as squadra,
                   (SELECT e.nome FROM event_volunteers ev JOIN events e ON ev.event_id = e.id WHERE ev.volunteer_id = v.id ORDER BY e.inizio DESC LIMIT 1) as evento
            FROM volunteers v
            WHERE v.nome LIKE ? OR v.cognome LIKE ? OR v.telefono LIKE ?
            LIMIT 6
        ");
        $like = "%$q%";
        $stmt->execute([$like, $like, $like]);
    }
    $results = $stmt->fetchAll(PDO::FETCH_ASSOC);

    echo json_encode(['success' => true, 'results' => $results]);
    exit;
}

$currentYear = (int)date('Y');
$today = date('Y-m-d');

$recurringHolidays = [
    '01-01' => 'Capodanno',
    '01-06' => 'Epifania',
    '04-25' => 'Festa della Liberazione',
    '05-01' => 'Festa del Lavoro',
    '06-02' => 'Festa della Repubblica',
    '08-15' => 'Ferragosto',
    '11-01' => 'Tutti i Santi',
    '12-08' => 'Immacolata Concezione',
    '12-25' => 'Natale',
    '12-26' => 'Santo Stefano'
];

$allCandidates = [];
for ($y = $currentYear; $y <= $currentYear + 2; $y++) {
    foreach ($recurringHolidays as $md => $name) {
        $dateStr = "$y-$md";
        if ($dateStr >= $today) {
            $allCandidates[] = ['name' => $name, 'date' => $dateStr];
        }
    }
}

usort($allCandidates, function($a, $b) {
    return strcmp($a['date'], $b['date']);
});

$futureHolidays = array_slice($allCandidates, 0, 6);

$festivita = [];
$giorni = ['Sun' => 'Domenica', 'Mon' => 'Lunedì', 'Tue' => 'Martedì', 'Wed' => 'Mercoledì', 'Thu' => 'Giovedì', 'Fri' => 'Venerdì', 'Sat' => 'Sabato'];
$mesi = ['01' => 'Gennaio', '02' => 'Febbraio', '03' => 'Marzo', '04' => 'Aprile', '05' => 'Maggio', '06' => 'Giugno', '07' => 'Luglio', '08' => 'Agosto', '09' => 'Settembre', '10' => 'Ottobre', '11' => 'Novembre', '12' => 'Dicembre'];

foreach ($futureHolidays as $f) {
    $dObj = new DateTime($f['date']);
    $dOfWeek = $giorni[$dObj->format('D')] ?? '';
    $dNum = $dObj->format('d');
    $mName = $mesi[$dObj->format('m')] ?? '';
    $yNum = $dObj->format('Y');

    $festivita[] = [
        'name' => $f['name'],
        'date' => $f['date'],
        'day' => $dOfWeek,
        'readable' => "$dNum $mName $yNum",
        'is_today' => ($f['date'] === $today)
    ];
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Dashboard • GEEM Hub</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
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

        

        

        .db-container {
            max-width: 1300px;
            margin: 30px auto;
            padding: 0 16px;
        }

        .db-clock-wrapper { 
            display: flex; 
            justify-content: center; 
            margin-bottom: 25px; 
        }
        .db-clock {
            background: #1d1d1f; color: #fff;
            padding: 10px 30px; 
            border-radius: 50px; 
            box-shadow: 0 8px 20px rgba(0,0,0,0.1);
            text-align: center; display: flex; align-items: center; gap: 15px;
            border: 1px solid rgba(255,255,255,0.1); 
        }
        .db-clock-time { font-family: inherit; font-size: 1.6rem; font-weight: 300; letter-spacing: 1px; }
        .db-clock-divider { height: 25px; width: 1px; background: rgba(255,255,255,0.2); }
        .db-clock-date { font-size: 0.8rem; font-weight: 600; text-transform: uppercase; color: #64748b; line-height: 1.1; text-align: left; }

        /* Widget Allerte Protezione Civile (Regione Lombardia) - Sincronizzato */
        .db-alert-widget {
            background: var(--card-bg);
            border: 2px solid var(--geem-red);
            border-radius: 20px;
            padding: 20px;
            margin-bottom: 25px;
            box-shadow: 0 10px 30px rgba(227, 6, 19, 0.1);
        }
        .db-alert-title {
            color: var(--geem-red);
            margin: 0 0 15px 0;
            font-size: 1.1rem;
            text-transform: uppercase;
            text-align: center;
            font-weight: 800;
        }
        .db-alert-box {
            background-color: <?= htmlspecialchars($coloreHex) ?>;
            color: <?= htmlspecialchars($coloreTesto) ?>;
            padding: 12px;
            border-radius: 12px;
            font-weight: 800;
            text-align: center;
            margin-bottom: 15px;
            font-size: 0.95rem;
            border: 1px solid rgba(0,0,0,0.1);
            transition: background-color 0.3s ease;
        }
        .db-alert-text {
            font-size: 0.8rem;
            color: var(--text-muted);
            margin: 0 0 15px 0;
            line-height: 1.4;
            text-align: center;
        }
        .db-alert-btn {
            display: block;
            text-align: center;
            background: var(--geem-red);
            color: white;
            text-decoration: none;
            padding: 12px;
            border-radius: 12px;
            font-size: 0.85rem;
            font-weight: 700;
            transition: background 0.2s;
        }
        .db-alert-btn:hover {
            background: var(--geem-dark);
            color: white;
        }

        .db-weather-widget {
            background: linear-gradient(135deg, #0062E6, #33AEFF);
            color: white; border-radius: 20px; padding: 20px;
            box-shadow: 0 10px 25px rgba(51, 174, 255, 0.2);
            position: relative; overflow: hidden; margin-bottom: 25px;
        }
        .db-weather-main { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; position: relative; z-index: 2; }
        .db-weather-temp { font-size: 2.8rem; font-weight: bold; line-height: 1; margin-top: 5px; }
        .db-weather-desc { font-size: 0.95rem; opacity: 0.95; font-weight: 500; text-transform: capitalize; }
        .db-weather-city { font-size: 0.8rem; opacity: 0.8; text-transform: uppercase; letter-spacing: 1px; margin: 0; }
        .db-weather-bg-icon { position: absolute; right: -15px; top: -15px; font-size: 8rem; opacity: 0.15; transform: rotate(-10deg); z-index: 1; pointer-events: none; }
        
        .db-weather-grid {
            display: grid; grid-template-columns: 1fr 1fr; gap: 8px;
            background: rgba(0, 0, 0, 0.15); border-radius: 14px;
            padding: 12px; position: relative; z-index: 2;
        }
        .db-wd-item { display: flex; align-items: center; gap: 8px; font-size: 0.8rem; color: #fff; }
        .db-wd-icon { opacity: 0.8; font-size: 1rem; width: 20px; text-align: center; }
        .db-wd-label { opacity: 0.7; font-size: 0.65rem; display: block; }
        .db-wd-val { font-weight: 700; font-size: 0.85rem; }

        .db-btn-weather { 
            background: rgba(255,255,255,0.25); color: white; border: none; 
            border-radius: 20px; padding: 10px 20px; font-size: 0.85rem; 
            text-decoration: none; transition: background 0.2s; display:inline-block; margin-top: 15px; font-weight: 600;
        }
        .db-btn-weather:hover { background: rgba(255,255,255,0.4); color: white; }

        .db-train-card {
            background: var(--card-bg);
            border: 1px solid var(--border-color);
            border-radius: 20px;
            padding: 20px;
            margin-bottom: 25px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.04);
        }
        .db-train-card-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 16px;
            padding-bottom: 12px;
            border-bottom: 1px solid #f0f0f2;
        }
        .db-train-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }
        .db-train-icon-box {
            width: 42px;
            height: 42px;
            background: #eef2ff;
            color: #005AAB;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2rem;
        }
        .db-train-title-group h4 { font-size: 1rem; font-weight: 700; color: var(--text-main); letter-spacing: -0.2px; }
        .db-train-title-group span { font-size: 0.7rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }
        .db-train-badge { font-size: 0.7rem; font-weight: 700; padding: 5px 12px; border-radius: 30px; text-transform: uppercase; letter-spacing: 0.5px; display: inline-flex; align-items: center; gap: 5px; }
        .badge-ok { background: #dcfce7; color: #15803d; border: 1px solid #bbf7d0; }
        .badge-alert { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
        
        .db-train-table-wrapper { width: 100%; overflow-x: auto; -webkit-overflow-scrolling: touch; }
        .db-train-table { width: 100%; border-collapse: collapse; margin-top: 5px; min-width: 450px; }
        .db-train-table th { font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.8px; color: var(--text-muted); text-align: left; padding: 8px 10px; border-bottom: 1px solid var(--border-color); font-weight: 700; }
        .db-train-table td { padding: 10px; font-size: 0.85rem; border-bottom: 1px solid #f5f5f7; vertical-align: middle; }
        .db-train-table tr:last-child td { border-bottom: none; }
        .train-num-pill { font-weight: 700; background: #f4f4f6; padding: 3px 8px; border-radius: 6px; border: 1px solid var(--border-color); color: var(--text-main); font-size: 0.8rem; }
        .train-dest-text { font-weight: 600; color: #374151; }
        .train-bin-pill { font-weight: 700; background: #eef2ff; color: #1e40af; padding: 2px 6px; border-radius: 6px; font-size: 0.75rem; }
        .db-train-delay-tag { display: inline-block; font-size: 0.7rem; font-weight: 700; padding: 3px 6px; border-radius: 6px; }
        .delay-on-time { color: #15803d; background: #f0fdf4; }
        .delay-late { color: #b91c1c; background: #fef2f2; }

        .db-train-footer-link { display: flex; align-items: center; justify-content: center; text-align: center; margin-top: 15px; padding-top: 15px; border-top: 1px solid #f0f0f2; font-size: 0.85rem; font-weight: 600; color: #005AAB; text-decoration: none; transition: color 0.2s; min-height: 44px; }
        .db-train-footer-link:hover { color: #003d73; text-decoration: underline; }

        .db-search-panel { margin-top: 25px; background: var(--card-bg); padding: 20px; border-radius: 20px; border: 1px solid var(--border-color); box-shadow: 0 10px 30px rgba(0,0,0,0.04); }
        .db-search-header { font-size: 0.9rem; font-weight: 700; color: var(--text-main); margin-bottom: 12px; display: flex; align-items: center; gap: 8px; }
        .db-search-box { background: #fafafa; padding: 6px; border-radius: 14px; box-shadow: inset 0 2px 4px rgba(0,0,0,0.02); display: flex; align-items: center; border: 1px solid var(--border-color); gap: 10px; }
        .db-search-box input { border: none; box-shadow: none; padding: 12px 10px; font-size: 0.95rem; width: 100%; flex-grow: 1; outline: none; background: transparent; }
        .db-search-box button { border-radius: 10px; padding: 12px 20px; font-weight: 600; background: var(--geem-red); color: white; border: none; cursor: pointer; flex-shrink: 0; display: flex; align-items: center; justify-content: center; }
        .db-search-box button:hover { background: var(--geem-dark); }

        .db-section { margin-bottom: 25px; }
        .db-section-title { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 1.2px; color: var(--text-muted); font-weight: 700; margin-bottom: 12px; border-left: 3px solid var(--geem-red); padding-left: 10px; }

        .db-contact-card { 
            background: var(--card-bg); padding: 18px; border-radius: 20px; height: 100%;
            box-shadow: 0 10px 30px rgba(0,0,0,0.04); border: 1px solid var(--border-color); 
            display: flex; flex-direction: column; gap: 10px;
            transition: transform 0.2s, box-shadow 0.2s;
        }
        .db-contact-card:hover { transform: translateY(-2px); box-shadow: 0 15px 35px rgba(0,0,0,0.08); }
        
        .db-contact-header { display: flex; align-items: flex-start; gap: 10px; padding-bottom: 8px; border-bottom: 1px dashed var(--border-color); }
        .db-contact-icon { width: 38px; height: 38px; background: #fee2e2; color: var(--geem-red); border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.1rem; flex-shrink: 0; }
        .db-contact-info strong { display: block; color: var(--text-main); font-size: 0.85rem; line-height: 1.2; margin-bottom: 2px; }
        .db-contact-info span { color: var(--text-muted); font-size: 0.8rem; font-weight: 600; display: block; }

        .db-contact-details { display: flex; flex-direction: column; gap: 8px; font-size: 0.82rem; }
        
        .db-cd-row { 
            display: flex; align-items: center; gap: 10px; 
            color: #4b5563; text-decoration: none; transition: color 0.2s; 
            line-height: 1.3; word-break: break-all;
            padding: 8px 0;
        }
        .db-cd-row:hover { color: var(--text-main); text-decoration: underline; }
        .db-cd-row i { color: var(--text-muted); font-size: 1rem; min-width: 20px; text-align: center; flex-shrink: 0; }
        .db-cd-row.is-phone i { color: #166534; }
        .db-cd-row.is-email i { color: #0284c7; font-size: 0.85rem; font-weight: 500; }

        .db-timeline { position: relative; padding-left: 15px; border-left: 2px solid var(--border-color); display: flex; flex-direction: column; gap: 15px; background: transparent; padding: 5px 0 5px 15px; border: none; box-shadow: none; }
        .db-timeline-item { position: relative; padding-left: 12px; width: 100%; }
        .db-timeline-item::before { content: ''; position: absolute; left: -21px; top: 4px; width: 10px; height: 10px; background: var(--bg-base); border: 2px solid var(--text-muted); border-radius: 50%; }
        .db-timeline-item.active::before { border-color: #166534; background: #166534; }
        .db-timeline-name { font-weight: 600; color: var(--text-main); font-size: 0.85rem; }
        .db-timeline-date { color: var(--text-muted); font-size: 0.75rem; }
        .db-badge-today { background: #166534; color: white; padding: 2px 6px; border-radius: 4px; font-size: 0.6rem; vertical-align: middle; margin-left: 6px; font-weight: 700; }

        #searchResult { margin-top: 15px; }
        .db-result-card { background: var(--card-bg); border-radius: 14px; padding: 14px; margin-bottom: 10px; box-shadow: 0 4px 15px rgba(0,0,0,0.02); border: 1px solid var(--border-color); }
        .db-phone-chip { background: #f5f5f7; padding: 10px 15px; border-radius: 20px; display: inline-flex; align-items: center; gap: 8px; color: var(--text-main); text-decoration: none; font-weight: 600; font-size: 0.85rem; transition: background 0.2s; word-break: break-all; margin-top: 5px; }
        .db-phone-chip:hover { background: #e5e5ea; }
        
        .db-status { padding: 8px 10px; border-radius: 8px; margin-top: 8px; display: flex; align-items: center; gap: 8px; font-size: 0.8rem; }
        .db-status.squadra { background-color: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
        .db-status.evento  { background-color: #f0f7ff; border: 1px solid #bbf7d0; color: #0284c7; }
        .db-status.libero  { background-color: #f5f5f7; border: 1px solid var(--border-color); color: var(--text-muted); }

        .dashboard-grid { display: grid; grid-template-columns: 320px 1fr; gap: 20px; align-items: start; }

        .db-cameras-hero { background: linear-gradient(135deg, #1a1a1a, #2d2d2d); border: 2px solid var(--geem-red); border-radius: 20px; padding: 20px; margin-bottom: 25px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); position: relative; overflow: hidden; }
        .db-ch-header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; }
        .db-ch-brand { display: flex; align-items: center; gap: 12px; }
        .db-ch-icon { width: 45px; height: 45px; background: rgba(227, 6, 19, 0.15); color: var(--geem-red); border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; }
        .db-ch-title h4 { font-size: 1.05rem; font-weight: 700; color: #ffffff; }
        .db-ch-title span { font-size: 0.7rem; color: #9ca3af; font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px; }

        .db-ch-logos { display: flex; align-items: center; gap: 10px; }
        .db-ch-logos img { height: 40px; width: auto; object-fit: contain; background: #ffffff; padding: 3px 8px; border-radius: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.2); }

        .db-ch-desc { font-size: 0.85rem; color: #d1d5db; margin-bottom: 15px; line-height: 1.4; }
        .db-ch-btn { display: flex; margin: 0 auto; width: fit-content; align-items: center; justify-content: center; gap: 10px; background: var(--geem-red); color: white; padding: 10px 24px; border-radius: 12px; font-weight: 700; font-size: 0.9rem; text-decoration: none; transition: background 0.2s; }
        .db-ch-btn:hover { background: var(--geem-dark); color: white; }

        /* MODALE CONTATTI */
        .db-modal-overlay { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: rgba(0,0,0,0.5); z-index: 9999; align-items: center; justify-content: center; backdrop-filter: blur(4px); }
        .db-modal-overlay.active { display: flex; }
        .db-modal { background: #fff; padding: 25px; border-radius: 20px; width: 90%; max-width: 500px; box-shadow: 0 20px 40px rgba(0,0,0,0.2); position: relative; }
        .db-modal-close { position: absolute; top: 15px; right: 15px; background: none; border: none; font-size: 1.5rem; cursor: pointer; color: var(--text-muted); }
        .db-modal h3 { margin-bottom: 20px; color: var(--text-main); font-size: 1.2rem; }
        .db-form-group { margin-bottom: 15px; }
        .db-form-group label { display: block; font-size: 0.8rem; font-weight: 600; margin-bottom: 5px; color: var(--text-muted); text-transform: uppercase; }
        .db-form-group input { width: 100%; padding: 10px; border: 1px solid var(--border-color); border-radius: 8px; font-size: 0.95rem; }
        .db-btn-save { background: var(--geem-red); color: #fff; border: none; padding: 12px 20px; border-radius: 10px; width: 100%; font-weight: bold; cursor: pointer; margin-top: 10px; }
        .db-btn-save:hover { background: var(--geem-dark); }
        .edit-contacts-btn { background: #f3f4f6; color: #4b5563; border: 1px solid #d1d5db; padding: 5px 12px; border-radius: 6px; font-size: 0.75rem; cursor: pointer; display: flex; align-items: center; gap: 5px; font-weight: 600; transition: 0.2s; }
        .edit-contacts-btn:hover { background: #e5e7eb; color: #111827; }

        @media (max-width: 992px) {
            .dashboard-grid { grid-template-columns: 1fr; gap: 15px; }
            .db-container { padding: 0 12px; margin: 15px auto; }
        }

        @media (max-width: 768px) {
            .db-clock { 
                padding: 10px 20px; 
                gap: 12px; 
            }
            .db-clock-time { 
                font-size: 1.3rem; 
            }
            .db-weather-temp { 
                font-size: 2.2rem; 
            }
            .db-train-card, .db-search-panel, .db-contact-card, .db-cameras-hero, .db-alert-widget {
                padding: 15px;
            }
            .db-ch-header {
                flex-direction: column;
                align-items: flex-start;
                gap: 12px;
            }
            .db-ch-logos {
                flex-wrap: wrap;
                max-width: 100%;
            }
            .db-ch-logos img {
                height: 32px;
                max-width: calc(50% - 5px);
                padding: 2px 6px;
                box-sizing: border-box;
            }
            .db-ch-btn {
                width: 100%;
                box-sizing: border-box;
                text-align: center;
            }
            
            .db-train-table thead { display: none; }
            .db-train-table, .db-train-table tbody, .db-train-table tr, .db-train-table td { display: block; width: 100%; min-width: 0; }
            .db-train-table tr { margin-bottom: 12px; border: 1px solid var(--border-color); border-radius: 12px; padding: 12px; background: #fdfdfd; }
            .db-train-table td { padding: 8px 0; border-bottom: 1px dashed #e5e5ea; display: flex; justify-content: space-between; align-items: center; text-align: right; }
            .db-train-table tr td:last-child { border-bottom: none; }
            .db-train-table td::before { content: attr(data-label); font-weight: 700; color: var(--text-muted); text-transform: uppercase; font-size: 0.7rem; text-align: left; margin-right: 15px; }
            .db-train-table-wrapper { overflow-x: visible; }
            .db-btn-weather { display: block; text-align: center; padding: 12px; }
            .db-search-box { flex-direction: column; background: transparent; border: none; box-shadow: none; padding: 0; }
            .db-search-box input { border: 1px solid var(--border-color); background: #fafafa; border-radius: 12px; padding: 14px; }
            .db-search-box button { width: 100%; padding: 14px; border-radius: 12px; }
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="db-container">

        <div class="db-clock-wrapper">
            <div class="db-clock">
                <div class="db-clock-time" id="clockTime">--:--</div>
                <div class="db-clock-divider"></div>
                <div class="db-clock-date" id="clockDate">--/--<br>----</div>
            </div>
        </div>

        <div class="dashboard-grid">
            
            <div>
                <div class="db-weather-widget">
                    <i class="bi bi-cloud-sun db-weather-bg-icon"></i>
                    <div class="db-weather-main">
                        <div>
                            <h6 class="db-weather-city">Meteo locale</h6>
                            <div class="db-weather-temp" id="w-temp">--°</div>
                            <div class="db-weather-desc" id="w-desc">Caricamento...</div>
                        </div>
                    </div>
                    <div class="db-weather-grid">
                        <div class="db-wd-item">
                            <i class="bi bi-thermometer-half db-wd-icon"></i>
                            <div>
                                <span class="db-wd-label">Max / Min</span>
                                <span class="db-wd-val" id="w-minmax">-- / --</span>
                            </div>
                        </div>
                        <div class="db-wd-item">
                            <i class="bi bi-droplet-fill db-wd-icon"></i>
                            <div>
                                <span class="db-wd-label">Umidità</span>
                                <span class="db-wd-val" id="w-hum">--%</span>
                            </div>
                        </div>
                        <div class="db-wd-item">
                            <i class="bi bi-wind db-wd-icon"></i>
                            <div>
                                <span class="db-wd-label">Vento</span>
                                <span class="db-wd-val" id="w-wind">-- km/h</span>
                            </div>
                        </div>
                        <div class="db-wd-item">
                            <i class="bi bi-sunrise-fill db-wd-icon"></i>
                            <div>
                                <span class="db-wd-label">Alba / Tram</span>
                                <span class="db-wd-val" id="w-sun">-- / --</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="db-section">
                    <div class="db-section-title">Prossime 6 Festività</div>
                    <div class="db-timeline">
                        <?php if(empty($festivita)): ?>
                            <div style="color: var(--text-muted); font-size: 0.85rem;">Nessuna ricorrenza imminente.</div>
                        <?php else: ?>
                            <?php foreach($festivita as $f): ?>
                                <div class="db-timeline-item <?= $f['is_today'] ? 'active' : '' ?>">
                                    <div class="db-timeline-name">
                                        <?= htmlspecialchars($f['name']) ?>
                                        <?php if($f['is_today']): ?><span class="db-badge-today">OGGI</span><?php endif; ?>
                                    </div>
                                    <div class="db-timeline-date"><?= htmlspecialchars($f['day']) ?>, <?= htmlspecialchars($f['readable']) ?></div>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <div>
                <div class="db-section" style="margin-top: 0;">
                    
                    <div class="db-section-title" style="display: flex; justify-content: space-between; align-items: center;">
                        <span>Rubrica Urgenze</span>
                        <?php if ($isTenantAdmin): ?>
                            <button class="edit-contacts-btn" onclick="document.getElementById('contactsModal').classList.add('active')">
                                <i class="bi bi-pencil-square"></i> Modifica Contatti
                            </button>
                        <?php endif; ?>
                    </div>

                    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 15px;">
                        
                        <div class="db-contact-card">
                            <div class="db-contact-header">
                                <div class="db-contact-icon"><i class="bi bi-person-fill-gear"></i></div>
                                <div class="db-contact-info">
                                    <strong>Delegato Area Operazioni, Emergenza e Soccorsi</strong>
                                    <span><?= htmlspecialchars($delegato['nome']) ?></span>
                                </div>
                            </div>
                            <div class="db-contact-details">
                                <?php if ($delegato['telefono']): ?>
                                <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $delegato['telefono'])) ?>" class="db-cd-row is-phone"><i class="bi bi-telephone-fill"></i> <?= htmlspecialchars($delegato['telefono']) ?></a>
                                <?php endif; ?>
                                <?php if ($delegato['email']): ?>
                                <a href="mailto:<?= htmlspecialchars($delegato['email']) ?>" class="db-cd-row is-email"><i class="bi bi-envelope-fill"></i> <?= htmlspecialchars($delegato['email']) ?></a>
                                <?php endif; ?>
                            </div>
                        </div>

                        <div class="db-contact-card">
                            <div class="db-contact-header">
                                <div class="db-contact-icon"><i class="bi bi-headset"></i></div>
                                <div class="db-contact-info">
                                    <strong>Sala Operativa</strong>
                                    <span><?= htmlspecialchars($salaOperativa['nome']) ?></span>
                                </div>
                            </div>
                            <div class="db-contact-details">
                                <?php if ($salaOperativa['telefono']): ?>
                                <a href="tel:<?= htmlspecialchars(preg_replace('/[^0-9+]/', '', $salaOperativa['telefono'])) ?>" class="db-cd-row is-phone"><i class="bi bi-telephone-fill"></i> <?= htmlspecialchars($salaOperativa['telefono']) ?></a>
                                <?php endif; ?>
                                <?php if ($salaOperativa['email']): ?>
                                <a href="mailto:<?= htmlspecialchars($salaOperativa['email']) ?>" class="db-cd-row is-email"><i class="bi bi-envelope-fill"></i> <?= htmlspecialchars($salaOperativa['email']) ?></a>
                                <?php endif; ?>
                            </div>
                        </div>


                    </div>
                </div>

                <div class="db-search-panel">
                    <div class="db-search-header">
                        <i class="bi bi-search u-text-geem"></i> Trova Volontario Rapido
                    </div>
                    <div class="db-search-box">
                        <input type="text" id="volSearchInput" placeholder="Digita Cognome, Nome o Telefono...">
                        <button onclick="searchVolunteer()">Cerca</button>
                    </div>
                    <div id="searchResult"></div>
                </div>
            </div>

        </div>
    </div>

    <!-- Modale per Amministratori Tenant -->
    <?php if ($isTenantAdmin): ?>
    <div class="db-modal-overlay" id="contactsModal">
        <div class="db-modal">
            <button class="db-modal-close" onclick="document.getElementById('contactsModal').classList.remove('active')">&times;</button>
            <h3>Modifica Contatti Urgenze</h3>
            <form method="POST">
                <?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="save_contacts">
                
                <h4 style="font-size: 0.95rem; margin: 15px 0 10px 0; color: var(--geem-red);">Delegato Area Operazioni</h4>
                <div class="db-form-group">
                    <label>Nome e Cognome</label>
                    <input type="text" name="del_nome" value="<?= htmlspecialchars($delegato['nome'] === 'Non assegnato' ? '' : $delegato['nome']) ?>" required>
                </div>
                <div class="db-form-group" style="display:flex; gap:10px;">
                    <div style="flex:1;">
                        <label>Telefono</label>
                        <input type="text" name="del_tel" value="<?= htmlspecialchars($delegato['telefono']) ?>">
                    </div>
                    <div style="flex:1;">
                        <label>Email</label>
                        <input type="email" name="del_email" value="<?= htmlspecialchars($delegato['email']) ?>">
                    </div>
                </div>

                <h4 style="font-size: 0.95rem; margin: 20px 0 10px 0; color: var(--geem-red);">Sala Operativa</h4>
                <div class="db-form-group">
                    <label>Nome / Identificativo</label>
                    <input type="text" name="sala_nome" value="<?= htmlspecialchars($salaOperativa['nome'] === 'Sala Operativa (ND)' ? '' : $salaOperativa['nome']) ?>" required>
                </div>
                <div class="db-form-group" style="display:flex; gap:10px;">
                    <div style="flex:1;">
                        <label>Telefono</label>
                        <input type="text" name="sala_tel" value="<?= htmlspecialchars($salaOperativa['telefono']) ?>">
                    </div>
                    <div style="flex:1;">
                        <label>Email</label>
                        <input type="email" name="sala_email" value="<?= htmlspecialchars($salaOperativa['email']) ?>">
                    </div>
                </div>

                <button type="submit" class="db-btn-save">Salva Modifiche</button>
            </form>
        </div>
    </div>
    <?php endif; ?>

    <script>
    document.addEventListener('DOMContentLoaded', function() {
        function updateClock() {
            const now = new Date();
            const timeEl = document.getElementById('clockTime');
            const dateEl = document.getElementById('clockDate');
            if(timeEl && dateEl) {
                const timeStr = now.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                const options = { day: 'numeric', month: 'long', year: 'numeric' };
                const dateStr = now.toLocaleDateString('it-IT', options);
                const weekDay = now.toLocaleDateString('it-IT', { weekday: 'short' }).toUpperCase();
                timeEl.innerText = timeStr;
                dateEl.innerHTML = weekDay + '<br>' + dateStr;
            }
        }
        setInterval(updateClock, 1000);
        updateClock();

        async function fetchWeather() {
            const url = "https://api.open-meteo.com/v1/forecast?latitude=41.9028&longitude=12.4964&current=temperature_2m,relative_humidity_2m,weather_code,wind_speed_10m&daily=temperature_2m_max,temperature_2m_min,sunrise,sunset&timezone=Europe%2FRome";
            try {
                const response = await fetch(url);
                const data = await response.json();
                const curr = data.current;
                const daily = data.daily;

                const weatherCodes = {
                    0: 'Sereno', 1: 'Poco Nuvoloso', 2: 'Parz. Nuvoloso', 3: 'Coperto',
                    45: 'Nebbia', 48: 'Nebbia', 51: 'Pioggerella', 53: 'Pioggerella', 55: 'Pioggerella',
                    61: 'Pioggia', 63: 'Pioggia', 65: 'Pioggia Forte', 71: 'Neve', 73: 'Neve',
                    80: 'Rovesci', 95: 'Temporale'
                };
                const desc = weatherCodes[curr.weather_code] || 'Variabile';

                document.getElementById('w-temp').innerText = Math.round(curr.temperature_2m) + '°';
                document.getElementById('w-desc').innerText = desc;
                document.getElementById('w-hum').innerText = curr.relative_humidity_2m + '%';
                document.getElementById('w-wind').innerText = Math.round(curr.wind_speed_10m) + ' km/h';
                
                const max = Math.round(daily.temperature_2m_max[0]);
                const min = Math.round(daily.temperature_2m_min[0]);
                document.getElementById('w-minmax').innerText = `${max}° / ${min}°`;

                const sunrise = new Date(daily.sunrise[0]).toLocaleTimeString('it-IT', {hour:'2-digit', minute:'2-digit'});
                const sunset = new Date(daily.sunset[0]).toLocaleTimeString('it-IT', {hour:'2-digit', minute:'2-digit'});
                document.getElementById('w-sun').innerText = `${sunrise} / ${sunset}`;
            } catch (e) {
                console.error("Meteo error", e);
                document.getElementById('w-desc').innerText = "Non disponibile";
            }
        }
        fetchWeather();
        setInterval(fetchWeather, 600000);

        window.searchVolunteer = async function() {
            const input = document.getElementById('volSearchInput');
            const resDiv = document.getElementById('searchResult');
            const query = input.value.trim();
            if (query.length < 2) return;
            resDiv.innerHTML = '<div style="text-align:center; padding:15px; color:var(--text-muted); font-size:0.85rem;">Ricerca in corso...</div>';
            try {
                const response = await fetch(`dashboard.php?ajax_search=1&q=${encodeURIComponent(query)}`);
                const data = await response.json();
                if (!data.success || !data.results || data.results.length === 0) {
                    resDiv.innerHTML = '<div style="text-align:center; color:var(--text-muted); padding:15px; font-size:0.85rem;">Nessun volontario trovato.</div>';
                    return;
                }
                let html = '<div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(240px, 1fr)); gap: 10px; margin-top: 10px;">';
                data.results.forEach(vol => {
                    let statusHtml = '';
                    if (vol.squadra) statusHtml += `<div class="db-status squadra"><i class="bi bi-ambulance fs-5"></i><div style="line-height:1.2"><small style="font-size:0.65rem; opacity:0.8; text-transform:uppercase; font-weight:bold;">In Servizio</small><br><strong>${vol.squadra}</strong></div></div>`;
                    if (vol.evento) statusHtml += `<div class="db-status evento"><i class="bi bi-calendar-check fs-5"></i><div style="line-height:1.2"><small style="font-size:0.65rem; opacity:0.8; text-transform:uppercase; font-weight:bold;">Assegnato a</small><br><strong>${vol.evento}</strong></div></div>`;
                    if (!vol.squadra && !vol.evento) statusHtml = `<div class="db-status libero"><i class="bi bi-check-circle"></i> Disponibile / Non in servizio</div>`;
                    
                    html += `<div class="db-result-card" style="display:flex; flex-direction:column; justify-content:space-between;">`;
                    html += `<div><div style="font-weight:700; font-size:0.9rem; color:var(--text-main);">${vol.cognome} ${vol.nome}</div><div style="font-size:0.75rem; color:var(--text-muted); margin-bottom:6px;"><i class="bi bi-geo-alt-fill" style="color:var(--geem-red);"></i> ${vol.comitato || 'Comitato N/D'}</div></div>`;
                    html += `<div style="margin-bottom:8px;"><a href="tel:${vol.telefono}" class="db-phone-chip"><i class="bi bi-telephone-fill" style="color:#166534;"></i> ${vol.telefono ? vol.telefono : 'Nessun numero'}</a></div>`;
                    html += `<div>${statusHtml}</div>`;
                    html += `</div>`;
                });
                html += '</div>';
                resDiv.innerHTML = html;
            } catch (err) {
                console.error(err);
                resDiv.innerHTML = '<div style="color:var(--geem-red); text-align:center; font-size:0.85rem; padding:10px;">Errore durante la ricerca</div>';
            }
        };

        const searchInput = document.getElementById('volSearchInput');
        if(searchInput){
            searchInput.addEventListener('keypress', function (e) {
                if (e.key === 'Enter') window.searchVolunteer();
            });
        }
    });
    </script>
</body>
</html>
