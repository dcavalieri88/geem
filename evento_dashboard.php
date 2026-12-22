<?php
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
$eventId = $_SESSION['active_event_id'];

$stmt = $pdo->prepare("SELECT * FROM events WHERE id = ?");
$stmt->execute([$eventId]);
$event = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$event) {
    header('Location: dashboard.php');
    exit;
}

$activeTenantId = Tenant::getCurrentId();
if ($activeTenantId === null || !isset($event['comitato_id']) || (int)$event['comitato_id'] !== (int)$activeTenantId) { unset($_SESSION['active_event_id'],$_SESSION['active_event_name'],$_SESSION['is_pma_active'],$_SESSION['is_censimento_active']);
    header('Location: gestione_eventi.php');
    exit;
}

$_SESSION['active_event_name'] = $event['nome'];

$tipoEvento = strtoupper($event['tipo_evento'] ?? '');
$richiedeSanitario = strpos($tipoEvento, 'EMERGENZA') !== false || strpos($tipoEvento, 'CRI') !== false || strpos($tipoEvento, 'ESERCITAZIONE') !== false;
$pmaAttivo = Tenant::pmaAllowedForCurrent() && (!empty($event['is_pma_active']) || $richiedeSanitario);

$censimentoAttivo = !empty($event['is_censimento_active']) || !empty($_SESSION['is_censimento_active']);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sala Operativa • <?= htmlspecialchars($event['nome']) ?></title>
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
            max-width: 1200px; 
            margin: 30px auto; 
            padding: 0 20px;
        }

        .page-header-box { 
            background: var(--card-bg); 
            padding: 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            border-left: 6px solid var(--cri-red); 
            margin-bottom: 30px; 
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 20px;
        }

        .header-title-area h1 { 
            color: var(--cri-red); 
            font-size: 1.75rem; 
            font-weight: 700;
            letter-spacing: -0.5px;
            margin-bottom: 6px; 
        }

        .event-meta { 
            color: var(--text-muted); 
            font-size: 0.95rem; 
        }

        .badge {
            display: inline-block;
            background: #f1f5f9;
            color: #475569;
            padding: 4px 12px;
            border-radius: 20px;
            font-size: 0.8rem;
            font-weight: 600;
            margin-left: 8px;
        }
        .badge.attivo { background: #dcfce7; color: #166534; }

        .operational-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); 
            gap: 20px; 
        }

        .command-card { 
            background: var(--card-bg); 
            padding: 24px; 
            border-radius: 14px; 
            box-shadow: 0 2px 10px rgba(0,0,0,0.02); 
            text-decoration: none; 
            color: var(--text-main); 
            transition: all 0.2s ease; 
            display: flex; 
            flex-direction: column;
            justify-content: space-between;
            border: 1px solid var(--border-color);
            border-left: 5px solid var(--text-muted);
        }

        .command-card:hover { 
            transform: translateY(-3px); 
            box-shadow: 0 8px 25px rgba(0,0,0,0.06); 
            border-color: var(--cri-red);
            border-left-color: var(--cri-red);
        }

        .command-card.pma-card { border-left-color: #166534; }
        .command-card.vol-card { border-left-color: var(--cri-red); }
        .command-card.brogliaccio-card { border-left-color: #d97706; }
        .command-card.censimento-card { border-left-color: #0284c7; }
        .command-card.tracking-card { border-left-color: #7c3aed; }

        .card-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            margin-bottom: 12px;
        }

        .command-card h3 { 
            font-size: 1.15rem; 
            font-weight: 600;
            color: var(--text-main);
        }
        .command-card.pma-card h3 { color: #166534; }
        .command-card.vol-card h3 { color: var(--cri-red); }
        .command-card.brogliaccio-card h3 { color: #b45309; }
        .command-card.censimento-card h3 { color: #0369a1; }
        .command-card.tracking-card h3 { color: #6d28d9; }

        .command-card p { 
            color: var(--text-muted); 
            font-size: 0.9rem; 
            line-height: 1.4; 
        }

        @media (max-width: 768px) {
            .command-wrapper { padding: 15px; }
            .page-header-box { padding: 20px; flex-direction: column; align-items: flex-start; }
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <div class="header-title-area">
                <h1><?= htmlspecialchars($event['nome']) ?></h1>
                <div class="event-meta">
                    Tipologia: <strong><?= htmlspecialchars($event['tipo_evento']) ?></strong>
                    <span class="badge <?= strtolower($event['stato']) === 'attivo' ? 'attivo' : '' ?>">
                        <?= htmlspecialchars($event['stato']) ?>
                    </span>
                </div>
            </div>
        </div>

        <div class="operational-grid">
            <a href="brogliaccio.php" class="command-card brogliaccio-card">
                <div class="card-top">
                    <h3>Brogliaccio Operativo</h3>
                    <span style="font-size: 1.3rem;">📖</span>
                </div>
                <p>Registrazione cronologica degli eventi, comunicazioni radio e log delle operazioni di emergenza.</p>
            </a>

            <a href="gestione_forze.php" class="command-card vol-card">
                <div class="card-top">
                    <h3>Personale e Risorse</h3>
                    <span style="font-size: 1.3rem;">👥</span>
                </div>
                <p>Assegnazione dei volontari, tracciamento delle presenze operative e gestione delle squadre sul campo.</p>
            </a>

            <a href="tracciamento.php" class="command-card tracking-card">
                <div class="card-top">
                    <h3>Tracciamento Squadre GPS</h3>
                    <span style="font-size: 1.3rem;">📍</span>
                </div>
                <p>Monitoraggio in tempo reale della posizione delle squadre, gestione degli allarmi sul campo e storico coordinate.</p>
            </a>

            <?php if ($pmaAttivo): ?>
                <a href="pma.php" class="command-card pma-card">
                    <div class="card-top">
                        <h3>Posto Medico Avanzato</h3>
                        <span style="font-size: 1.3rem;">🚑</span>
                    </div>
                    <p>Gestione sanitaria di campo, triage pazienti, monitoraggio parametri vitali e prescrizioni mediche.</p>
                </a>
            <?php endif; ?>

            <?php if ($censimentoAttivo): ?>
                <a href="censimento.php" class="command-card censimento-card">
                    <div class="card-top">
                        <h3>Gestione Censimento</h3>
                        <span style="font-size: 1.3rem;">📋</span>
                    </div>
                    <p>Registrazione e tracciamento della popolazione, sfollati, nuclei familiari e punti di accoglienza.</p>
                </a>
            <?php endif; ?>
        </div>
    </div>
</body>
</html>