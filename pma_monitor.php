<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/PmaFase0.php';
require_once __DIR__ . '/classes/PmaFase1.php';
require_once __DIR__ . '/classes/PmaFase3.php';
require_once __DIR__ . '/classes/PmaFase4.php';
User::requirePmaAccess();

if (!isset($_SESSION['user_id']) || !PmaFase0::canAggregate()) { http_response_code(403); exit('Accesso monitor PMA negato.'); }
$eventId = isset($_SESSION['active_event_id']) ? (int)$_SESSION['active_event_id'] : 0;
if ($eventId <= 0) { http_response_code(403); exit('Nessun evento PMA attivo.'); }
$pdo = DB::pdo();
try { PmaFase1::ensureSchema($pdo); PmaFase3::ensureSchema($pdo); PmaFase4::ensureSchema($pdo); } catch (Throwable $e) { http_response_code(500); exit('Errore database.'); }
$eventRow = PmaFase0::event($pdo,$eventId,false);
if (!$eventRow) { unset($_SESSION['active_event_id'],$_SESSION['active_event_name'],$_SESSION['is_pma_active']); http_response_code(403); exit('Evento PMA non disponibile nel contesto corrente.'); }
$eventName = $eventRow['nome'] ?? 'Monitor PMA';
$showNames = PmaFase0::canSeeNamesOnMonitor();
$pma1=PmaFase1::dashboard($pdo,$eventId); $pma3=['aggregates'=>[],'evacuations'=>[]]; try{$pma3=PmaFase3::dashboard($pdo,$eventId,!$showNames);}catch(Throwable $ex){error_log('PMA Fase3 monitor: '.$ex->getMessage());}
$pma4=['bracelets_active'=>0,'attachments_active'=>0]; try{$pma4=PmaFase4::aggregate($pdo,$eventId);}catch(Throwable $ex){error_log('PMA Fase4 monitor: '.$ex->getMessage());}
PmaFase0::auditRead('pma_read_monitor',$eventId,'nominativi='.($showNames?'1':'0'));
$pazienti = [];
try {
    // Solo colonne operative: nessun dettaglio clinico nel monitor.
    $stmt = $pdo->prepare("SELECT id,codice_pma,codice_triage_attuale,stato_paziente,cognome,nome,pma_queue_status,ora_ingresso,pma_queue_since FROM pma_pazienti WHERE event_id = ? AND stato_paziente != 'CHIUSO'");
    $stmt->execute([$eventId]);
    $pazienti = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Exception $e) {
    $pazienti = [];
}

$matrix = [
    'P1' => ['IN_ATTESA' => 0, 'IN_VISITA' => 0, 'ACCERTAMENTI' => 0, 'OSSERVAZIONE' => 0, 'PRONTO_USCITA' => 0, 'TOT' => 0],
    'P2' => ['IN_ATTESA' => 0, 'IN_VISITA' => 0, 'ACCERTAMENTI' => 0, 'OSSERVAZIONE' => 0, 'PRONTO_USCITA' => 0, 'TOT' => 0],
    'P3' => ['IN_ATTESA' => 0, 'IN_VISITA' => 0, 'ACCERTAMENTI' => 0, 'OSSERVAZIONE' => 0, 'PRONTO_USCITA' => 0, 'TOT' => 0],
    'P0' => ['IN_ATTESA' => 0, 'IN_VISITA' => 0, 'ACCERTAMENTI' => 0, 'OSSERVAZIONE' => 0, 'PRONTO_USCITA' => 0, 'TOT' => 0]
];

$statiPazientiBoard = [
    'IN_ATTESA' => [],
    'IN_VISITA' => [],
    'ACCERTAMENTI' => [],
    'OSSERVAZIONE' => [],
    'PRONTO_USCITA' => []
];

$hasActiveP1 = false;

foreach ($pazienti as $p) {
    $triage = $p['codice_triage_attuale'];
    $stato = $p['stato_paziente'];
    
    if (isset($matrix[$triage]) && isset($matrix[$triage][$stato])) {
        $matrix[$triage][$stato]++;
        $matrix[$triage]['TOT']++;
    }
    
    if ($triage === 'P1') {
        $hasActiveP1 = true;
    }
    
    if (isset($statiPazientiBoard[$stato])) {
        $statiPazientiBoard[$stato][] = [
            'codice' => $p['codice_pma'],
            'triage' => $triage,
            'cognome' => $showNames ? ($p['cognome'] ?? '') : 'Paziente',
            'nome' => $showNames ? ($p['nome'] ?? '') : '', 'coda'=>$p['pma_queue_status']??'', 'minuti'=>max(0,(int)floor((time()-strtotime($p['ora_ingresso']?:'now'))/60))
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monitor PMA • <?= htmlspecialchars($eventName) ?></title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        :root {
            --bg-app: #0b0f19;
            --bg-panel: #131b2e;
            --bg-card: #1c263d;
            --border-subtle: #2a3958;
            --text-primary: #f8fafc;
            --text-secondary: #94a3b8;
            --p1-color: #dc2626;
            --p2-color: #d97706;
            --p3-color: #166534;
        }

        body.light-theme {
            --bg-app: #f1f5f9;
            --bg-panel: #ffffff;
            --bg-card: #f8fafc;
            --border-subtle: #cbd5e1;
            --text-primary: #0f172a;
            --text-secondary: #64748b;
        }

        
        
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            background: var(--bg-app);
            color: var(--text-primary);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            transition: background 0.3s ease, color 0.3s ease;
        }

        @keyframes alertPulse {
            0% { background-color: #dc2626; }
            50% { background-color: #991b1b; }
            100% { background-color: #dc2626; }
        }

        .alert-banner {
            background: #dc2626;
            color: #ffffff;
            text-align: center;
            font-weight: 800;
            font-size: 1.1rem;
            padding: 12px;
            animation: alertPulse 1s infinite;
            text-transform: uppercase;
            letter-spacing: 1.5px;
            border-bottom: 2px solid #7f1d1d;
        }

        .page-container {
            max-width: 1550px;
            width: 100%;
            margin: 20px auto;
            padding: 0 20px;
            display: flex;
            flex-direction: column;
            gap: 20px;
            flex: 1;
        }

        .styled-header-card {
            background: var(--bg-panel);
            border-radius: 20px;
            border: 1px solid var(--border-subtle);
            padding: 24px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.15);
            display: flex;
            flex-direction: column;
            gap: 20px;
        }

        .header-top-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 15px;
        }

        .header-titles h1 {
            color: var(--p1-color);
            font-size: 1.6rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: -0.5px;
        }

        .header-titles p {
            color: var(--text-secondary);
            font-size: 0.9rem;
            margin-top: 4px;
        }

        .header-controls-right {
            display: flex;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
        }

        .clock-pill {
            background: var(--bg-card);
            border: 1px solid var(--border-subtle);
            padding: 8px 16px;
            border-radius: 10px;
            font-size: 1.05rem;
            font-weight: 900;
            font-variant-numeric: tabular-nums;
            text-transform: capitalize;
        }

        .theme-btn {
            background: var(--bg-card);
            color: var(--text-primary);
            border: 1px solid var(--border-subtle);
            padding: 10px 16px;
            border-radius: 10px;
            font-weight: 700;
            cursor: pointer;
            font-size: 0.85rem;
            transition: background 0.2s;
        }
        .theme-btn:hover { background: var(--border-subtle); }

        .triage-pills-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 15px;
        }

        @media (max-width: 900px) {
            .triage-pills-grid { grid-template-columns: 1fr; }
        }

        .triage-pill {
            padding: 14px;
            border-radius: 10px;
            color: white;
            text-align: center;
            font-weight: 800;
            font-size: 0.95rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            box-shadow: 0 4px 10px rgba(0,0,0,0.1);
        }

        .pill-p1 { background: var(--p1-color); }
        .pill-p2 { background: var(--p2-color); }
        .pill-p3 { background: var(--p3-color); }
        .pill-p0 { background: #111827; }

        .workflow-board {
            display: grid;
            grid-template-columns: repeat(5, 1fr);
            gap: 15px;
            flex: 1;
        }

        @media (max-width: 1200px) {
            .workflow-board { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 768px) {
            .workflow-board { grid-template-columns: 1fr; }
        }

        .workflow-column {
            background: var(--bg-panel);
            border-radius: 14px;
            border: 1px solid var(--border-subtle);
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 4px 15px rgba(0,0,0,0.05);
            min-height: 350px;
        }

        .column-header {
            padding: 16px;
            font-size: 1rem;
            font-weight: 900;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            border-bottom: 1px solid var(--border-subtle);
        }

        .col-attesa { background: rgba(100, 116, 139, 0.12); color: #64748b; border-top: 5px solid #64748b; }
        .col-visita { background: rgba(37, 99, 235, 0.12); color: #3b82f6; border-top: 5px solid #2563eb; }
        .col-accertamenti { background: rgba(99, 102, 241, 0.12); color: #6366f1; border-top: 5px solid #4f46e5; }
        .col-osservazione { background: rgba(2, 132, 199, 0.12); color: #0284c7; border-top: 5px solid #0284c7; }

        body.light-theme .col-attesa { background: #f1f5f9; color: #475569; }
        body.light-theme .col-visita { background: #eff6ff; color: #2563eb; }
        body.light-theme .col-accertamenti { background: #eef2ff; color: #4f46e5; }
        body.light-theme .col-osservazione { background: #e0f2fe; color: #0369a1; }

        .column-count-badge {
            background: var(--bg-card);
            padding: 4px 10px;
            border-radius: 20px;
            font-size: 0.9rem;
            border: 1px solid var(--border-subtle);
        }

        .column-body {
            padding: 15px;
            flex: 1;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 12px;
            max-height: 55vh;
        }

        .patient-card {
            background: var(--bg-card);
            border-radius: 10px;
            padding: 14px;
            border: 1px solid var(--border-subtle);
            display: flex;
            align-items: center;
            justify-content: space-between;
            box-shadow: 0 2px 6px rgba(0,0,0,0.05);
            position: relative;
            overflow: hidden;
        }

        .patient-card::before {
            content: '';
            position: absolute;
            left: 0;
            top: 0;
            bottom: 0;
            width: 6px;
        }
        .patient-p1::before { background: var(--p1-color); }
        .patient-p2::before { background: var(--p2-color); }
        .patient-p3::before { background: var(--p3-color); }

        .patient-main-info {
            padding-left: 8px;
        }

        .patient-code {
            font-size: 1.2rem;
            font-weight: 900;
            letter-spacing: 0.5px;
        }

        .patient-name {
            font-size: 0.85rem;
            color: var(--text-secondary);
            margin-top: 2px;
        }

        .patient-triage-tag {
            font-size: 0.8rem;
            font-weight: 900;
            padding: 5px 10px;
            border-radius: 6px;
            text-transform: uppercase;
        }
        .tag-p1 { background: rgba(220, 38, 38, 0.2); color: var(--p1-color); }
        .tag-p2 { background: rgba(217, 119, 6, 0.2); color: var(--p2-color); }
        .tag-p3 { background: rgba(22, 101, 52, 0.2); color: var(--p3-color); }

        .empty-column {
            color: var(--text-secondary);
            font-size: 0.9rem;
            font-style: italic;
            text-align: center;
            margin: auto;
            padding: 20px;
        }

        .footer-bar {
            background: var(--bg-panel);
            padding: 14px 24px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-size: 0.85rem;
            color: var(--text-secondary);
            border-top: 1px solid var(--border-subtle);
            border-radius: 12px;
            margin-bottom: 20px;
            flex-wrap: wrap;
            gap: 10px;
        }
    </style>
    <script>
        function updateClock() {
            const now = new Date();
            const timeString = now.toLocaleTimeString('it-IT', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
            const dateOptions = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' };
            const dateString = now.toLocaleDateString('it-IT', dateOptions);
            document.getElementById('liveClock').innerText = `${dateString} • ${timeString}`;
        }
        setInterval(updateClock, 1000);

        // Auto-refresh garantito ogni 30 secondi con setInterval
        setInterval(() => {
            location.reload();
        }, 30000);

        function toggleTheme() {
            document.body.classList.toggle('light-theme');
            const isLight = document.body.classList.contains('light-theme');
            localStorage.setItem('pma_monitor_theme', isLight ? 'light' : 'dark');
        }

        window.addEventListener('DOMContentLoaded', () => {
            if (localStorage.getItem('pma_monitor_theme') === 'light') {
                document.body.classList.add('light-theme');
            }
            updateClock();
        });
    </script>
<link rel="stylesheet" href="assets/multiorg.css?v=20261220multiorg2">
<link rel="stylesheet" href="assets/design-system.css?v=20261222grafica1">
</head>
<body class="<?= htmlspecialchars(Tenant::themeClass()) ?>">

    <?php if ($hasActiveP1): ?>
        <div class="alert-banner">Allarme Attivo: Presenza di Pazienti in Codice Rosso (P1) nel PMA</div>
    <?php endif; ?>

    <div class="page-container">
        
        <header class="styled-header-card">
            <div class="header-top-row">
                <div class="header-titles">
                    <h1>Posto Medico Avanzato (PMA)</h1>
                    <p>Evento: <strong><?= htmlspecialchars($eventName) ?></strong> • Cartella Clinica Integrata e Gestione Stati Operativi.</p>
                </div>
                <div class="header-controls-right">
                    <div class="clock-pill" id="liveClock">--/--/---- --:--:--</div>
                    <button class="theme-btn" onclick="toggleTheme()">Cambia Tema</button>
                </div>
            </div>

            <section class="styled-header-card"><h2>Comando, capacità e code</h2><p>Stato: <?= htmlspecialchars($pma1['config']['stato_operativo'] ?? 'NON INIZIALIZZATO') ?> • Occupate <?= (int)$pma1['occupied'] ?>/<?= (int)$pma1['capacity'] ?> • Saturazione <?= $pma1['saturation']===null?'n.d.':htmlspecialchars($pma1['saturation']).'%' ?> • Oltre soglia <?= count($pma1['stuck']) ?></p><div class="triage-pills-grid"><?php foreach(['ATTESA_TRIAGE'=>'Attesa triage','ATTESA_VALUTAZIONE'=>'Attesa valutazione','IN_TRATTAMENTO'=>'In trattamento','ATTESA_RIVALUTAZIONE'=>'Rivalutazione','PRONTO_EVACUAZIONE'=>'Pronti evacuazione'] as $qk=>$ql): ?><div class="triage-pill" style="background:#334155"><?= htmlspecialchars($ql) ?><br><span style="font-size:1.6rem"><?= count($pma1['queues'][$qk]??[]) ?></span></div><?php endforeach; ?></div><p><?php foreach($pma1['areas'] as $a): ?><?= htmlspecialchars($a['nome']) ?>: <?= (int)$a['occupati'] ?>/<?= (int)$a['capacita'] ?> • <?php endforeach; ?></p></section><section class="styled-header-card"><h2>Evacuazioni, logistica e cartaceo</h2><p>Attive <?= (int)($pma3['aggregates']['evacuazioni_attive']??0) ?> • Pronte/mezzo <?= (int)($pma3['counts']['evacuazioni_pronte']??0) ?> • In viaggio <?= (int)($pma3['counts']['evacuazioni_in_transito']??0) ?> • Logistica critica <?= (int)($pma3['aggregates']['logistica_critici']??0) ?> • Moduli fuori <?= (int)($pma3['aggregates']['moduli_da_rientrare']??0) ?> • Richiamate <?= (int)($pma3['aggregates']['richiamate_da_fare']??0) ?></p><p><?php foreach(array_slice($pma3['evacuations']??[],0,12) as $ev): ?><?= htmlspecialchars(($ev['codice_pma']??'-').' '.($ev['stato']??'').' '.($ev['priorita']??'').' → '.(($ev['destinazione_assegnata']??$ev['destinazione_richiesta']??'-')).' • '.($ev['mezzo_testo']??'-').' • attesa '.(int)($ev['attesa_min']??0).'m') ?><br><?php endforeach; ?></p></section><section class="styled-header-card"><h2>Braccialetti e allegati</h2><p>Braccialetti attivi <?= (int)($pma4['bracelets_active']??0) ?> • Allegati attivi <?= (int)($pma4['attachments_active']??0) ?> • Integrazioni esterne: nessuna trasmissione automatica</p></section><div class="triage-pills-grid">
                <div class="triage-pill pill-p1">P1 Rossi: <?= $matrix['P1']['TOT'] ?></div>
                <div class="triage-pill pill-p2">P2 Gialli: <?= $matrix['P2']['TOT'] ?></div>
                <div class="triage-pill pill-p3">P3 Verdi: <?= $matrix['P3']['TOT'] ?></div>
                <div class="triage-pill pill-p0">P0 Neri in carico: <?= $matrix['P0']['TOT'] ?></div>
            </div>
        </header>

        <div class="workflow-board">
            
            <div class="workflow-column">
                <div class="column-header col-attesa">
                    <span>In Attesa</span>
                    <span class="column-count-badge"><?= count($statiPazientiBoard['IN_ATTESA']) ?></span>
                </div>
                <div class="column-body">
                    <?php if (empty($statiPazientiBoard['IN_ATTESA'])): ?>
                        <div class="empty-column">Nessun paziente in attesa</div>
                    <?php else: ?>
                        <?php foreach ($statiPazientiBoard['IN_ATTESA'] as $p): ?>
                            <div class="patient-card patient-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>">
                                <div class="patient-main-info">
                                    <div class="patient-code"><?= htmlspecialchars($p['codice']) ?></div>
                                    <div class="patient-name"><?= htmlspecialchars(trim($p['cognome'] . ' ' . $p['nome'])) ?: 'Paziente' ?></div>
                                </div>
                                <span class="patient-triage-tag tag-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>"><?= htmlspecialchars($p['triage']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="workflow-column">
                <div class="column-header col-visita">
                    <span>In Visita</span>
                    <span class="column-count-badge"><?= count($statiPazientiBoard['IN_VISITA']) ?></span>
                </div>
                <div class="column-body">
                    <?php if (empty($statiPazientiBoard['IN_VISITA'])): ?>
                        <div class="empty-column">Nessun paziente in visita</div>
                    <?php else: ?>
                        <?php foreach ($statiPazientiBoard['IN_VISITA'] as $p): ?>
                            <div class="patient-card patient-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>">
                                <div class="patient-main-info">
                                    <div class="patient-code"><?= htmlspecialchars($p['codice']) ?></div>
                                    <div class="patient-name"><?= htmlspecialchars(trim($p['cognome'] . ' ' . $p['nome'])) ?: 'Paziente' ?></div>
                                </div>
                                <span class="patient-triage-tag tag-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>"><?= htmlspecialchars($p['triage']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="workflow-column">
                <div class="column-header col-accertamenti">
                    <span>Accertamenti</span>
                    <span class="column-count-badge"><?= count($statiPazientiBoard['ACCERTAMENTI']) ?></span>
                </div>
                <div class="column-body">
                    <?php if (empty($statiPazientiBoard['ACCERTAMENTI'])): ?>
                        <div class="empty-column">Nessun accertamento in corso</div>
                    <?php else: ?>
                        <?php foreach ($statiPazientiBoard['ACCERTAMENTI'] as $p): ?>
                            <div class="patient-card patient-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>">
                                <div class="patient-main-info">
                                    <div class="patient-code"><?= htmlspecialchars($p['codice']) ?></div>
                                    <div class="patient-name"><?= htmlspecialchars(trim($p['cognome'] . ' ' . $p['nome'])) ?: 'Paziente' ?></div>
                                </div>
                                <span class="patient-triage-tag tag-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>"><?= htmlspecialchars($p['triage']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="workflow-column">
                <div class="column-header col-osservazione">
                    <span>Osservazione</span>
                    <span class="column-count-badge"><?= count($statiPazientiBoard['OSSERVAZIONE']) ?></span>
                </div>
                <div class="column-body">
                    <?php if (empty($statiPazientiBoard['OSSERVAZIONE'])): ?>
                        <div class="empty-column">Nessun paziente in osservazione</div>
                    <?php else: ?>
                        <?php foreach ($statiPazientiBoard['OSSERVAZIONE'] as $p): ?>
                            <div class="patient-card patient-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>">
                                <div class="patient-main-info">
                                    <div class="patient-code"><?= htmlspecialchars($p['codice']) ?></div>
                                    <div class="patient-name"><?= htmlspecialchars(trim($p['cognome'] . ' ' . $p['nome'])) ?: 'Paziente' ?></div>
                                </div>
                                <span class="patient-triage-tag tag-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>"><?= htmlspecialchars($p['triage']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="workflow-column">
                <div class="column-header" style="background: rgba(22, 163, 74, 0.14); color: #16a34a; border-top: 5px solid #16a34a;">
                    <span>Pronto Uscita</span>
                    <span class="column-count-badge"><?= count($statiPazientiBoard['PRONTO_USCITA']) ?></span>
                </div>
                <div class="column-body">
                    <?php if (empty($statiPazientiBoard['PRONTO_USCITA'])): ?>
                        <div class="empty-column">Nessun paziente pronto per l'uscita</div>
                    <?php else: ?>
                        <?php foreach ($statiPazientiBoard['PRONTO_USCITA'] as $p): ?>
                            <div class="patient-card patient-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>">
                                <div class="patient-main-info">
                                    <div class="patient-code"><?= htmlspecialchars($p['codice']) ?></div>
                                    <div class="patient-name"><?= htmlspecialchars(trim($p['cognome'] . ' ' . $p['nome'])) ?: 'Paziente' ?></div>
                                </div>
                                <span class="patient-triage-tag tag-p<?= strtolower(str_replace('P', '', $p['triage'])) ?>"><?= htmlspecialchars($p['triage']) ?></span>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

        </div>

        <footer class="footer-bar">
            <div>Posto Medico Avanzato • Sistema di Monitoraggio Operativo</div>
            <div>Pazienti in carico: <strong><?= count($pazienti) ?></strong></div>
        </footer>

    </div>

</body>
</html>