<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';

if (!isset($_SESSION['user_id']) || !isset($_SESSION['active_event_id'])) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
$eventId = $_SESSION['active_event_id'];
$eventName = $_SESSION['active_event_name'] ?? 'Evento Operativo';
$message = '';
$error = '';

$isVolunteer = User::isVolunteer();
$canManageForces = !$isVolunteer && User::canUpdate();
$canCreate = !$isVolunteer && User::canCreate();

try {
    $pdo->exec("ALTER TABLE event_vol_meals ADD COLUMN IF NOT EXISTS benefici_legge TINYINT(1) DEFAULT 0");
} catch (\Exception $e) {}

$evtSt = $pdo->prepare("SELECT inizio, fine FROM events WHERE id = ?");
$evtSt->execute([$eventId]);
$evtData = $evtSt->fetch();
$dataInizio = $evtData['inizio'] ? date('Y-m-d', strtotime($evtData['inizio'])) : date('Y-m-d');
$dataFine = $evtData['fine'] ? date('Y-m-d', strtotime($evtData['fine'])) : date('Y-m-d');

function getDatesRange($start, $end) {
    $arr = [];
    $curr = strtotime($start);
    $last = strtotime($end);
    if ($curr > $last) $last = $curr;
    while ($curr <= $last) {
        $arr[] = date('Y-m-d', $curr);
        $curr = strtotime('+1 day', $curr);
    }
    return $arr;
}
$eventDates = getDatesRange($dataInizio, $dataFine);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    if ($isVolunteer) {
        $error = "Accesso negato: il tuo profilo è in sola lettura.";
    } else {
        $act = $_POST['action'];

        if ($act === 'rilascia' || $act === 'elimina_squadra') {
            if (!$canManageForces) {
                $error = "Non hai i permessi necessari per rilasciare operatori o eliminare le squadre.";
            }
        } elseif ($act === 'ingaggia' || $act === 'aggiorna_logistica_volontario' || $act === 'aggiorna_pasti' || $act === 'crea_squadra' || $act === 'modifica_codice_squadra') {
            if (!$canCreate) {
                $error = "Non hai i permessi necessari per gestire le forze e la logistica.";
            }
        }

        if ($error === '') {
            if ($act === 'ingaggia') {
                $volunteerId = (int)($_POST['volunteer_id'] ?? 0);
                $intolleranze = trim($_POST['intolleranze'] ?? '');
                $isAppiedata = isset($_POST['is_appiedata']) ? 1 : 0;
                $beneficiLegge = isset($_POST['benefici_legge']) ? 1 : 0;
                $vehicleId = ($isAppiedata || empty($_POST['vehicle_id'])) ? null : (int)$_POST['vehicle_id'];
                $radioId = empty($_POST['radio_id']) ? null : (int)$_POST['radio_id'];

                $risorseValide = true;
                if ($vehicleId) {
                    $chkM = $pdo->prepare("SELECT stato FROM mezzi WHERE id = ?");
                    $chkM->execute([$vehicleId]);
                    if ($chkM->fetchColumn() !== 'Disponibile') {
                        $error = "Il mezzo selezionato non è disponibile.";
                        $risorseValide = false;
                    }
                }
                if ($radioId && $risorseValide) {
                    $chkR = $pdo->prepare("SELECT stato FROM radio WHERE id = ?");
                    $chkR->execute([$radioId]);
                    if ($chkR->fetchColumn() !== 'Disponibile') {
                        $error = "La radio selezionata non è disponibile.";
                        $risorseValide = false;
                    }
                }

                if ($risorseValide && $volunteerId > 0) {
                    $chk = $pdo->prepare("SELECT id FROM event_volunteers WHERE event_id = ? AND volunteer_id = ?");
                    $chk->execute([$eventId, $volunteerId]);
                    if (!$chk->fetch()) {
                        $ins = $pdo->prepare("
                            INSERT INTO event_volunteers (event_id, volunteer_id, intolleranze, is_appiedata, benefici_legge, vehicle_id, radio_id) 
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");
                        $ins->execute([$eventId, $volunteerId, $intolleranze, $isAppiedata, $beneficiLegge, $vehicleId, $radioId]);
                        
                        $mealIns = $pdo->prepare("INSERT INTO event_vol_meals (event_id, volunteer_id, day_date, breakfast, lunch, dinner, overnight, benefici_legge) VALUES (?, ?, ?, 1, 1, 1, 1, 0)");
                        foreach ($eventDates as $d) {
                            $mealIns->execute([$eventId, $volunteerId, $d]);
                        }

                        $message = "Volontario ingaggiato con successo nell'evento.";
                    } else {
                        $error = "Il volontario risulta già assegnato a questa emergenza.";
                    }
                }
            } elseif ($act === 'aggiorna_logistica_volontario') {
                $evId = (int)($_POST['ev_id'] ?? 0);
                $intolleranze = trim($_POST['intolleranze'] ?? '');
                $isAppiedata = isset($_POST['is_appiedata']) ? 1 : 0;
                $beneficiLegge = isset($_POST['benefici_legge']) ? 1 : 0;
                $vehicleId = ($isAppiedata || empty($_POST['vehicle_id'])) ? null : (int)$_POST['vehicle_id'];
                $radioId = empty($_POST['radio_id']) ? null : (int)$_POST['radio_id'];

                $risorseValide = true;
                if ($vehicleId) {
                    $chkM = $pdo->prepare("SELECT stato FROM mezzi WHERE id = ?");
                    $chkM->execute([$vehicleId]);
                    if ($chkM->fetchColumn() !== 'Disponibile') {
                        $error = "Impossibile aggiornare: il mezzo selezionato non è disponibile.";
                        $risorseValide = false;
                    }
                }
                if ($radioId && $risorseValide) {
                    $chkR = $pdo->prepare("SELECT stato FROM radio WHERE id = ?");
                    $chkR->execute([$radioId]);
                    if ($chkR->fetchColumn() !== 'Disponibile') {
                        $error = "Impossibile aggiornare: la radio selezionata non è disponibile.";
                        $risorseValide = false;
                    }
                }

                if ($risorseValide) {
                    $upd = $pdo->prepare("UPDATE event_volunteers SET intolleranze = ?, is_appiedata = ?, benefici_legge = ?, vehicle_id = ?, radio_id = ? WHERE id = ? AND event_id = ?");
                    $upd->execute([$intolleranze, $isAppiedata, $beneficiLegge, $vehicleId, $radioId, $evId, $eventId]);
                    $message = "Profilo logistico dell'operatore aggiornato con successo.";
                }
            } elseif ($act === 'aggiorna_pasti') {
                $volId = (int)($_POST['volunteer_id'] ?? 0);
                $giorno = $_POST['giorno'] ?? '';
                $b = isset($_POST['b']) ? 1 : 0;
                $l = isset($_POST['l']) ? 1 : 0;
                $din = isset($_POST['din']) ? 1 : 0;
                $o = isset($_POST['o']) ? 1 : 0;
                $bl = isset($_POST['bl']) ? 1 : 0;

                $chkM = $pdo->prepare("SELECT id FROM event_vol_meals WHERE event_id = ? AND volunteer_id = ? AND day_date = ?");
                $chkM->execute([$eventId, $volId, $giorno]);
                if ($chkM->fetch()) {
                    $upM = $pdo->prepare("UPDATE event_vol_meals SET breakfast = ?, lunch = ?, dinner = ?, overnight = ?, benefici_legge = ? WHERE event_id = ? AND volunteer_id = ? AND day_date = ?");
                    $upM->execute([$b, $l, $din, $o, $bl, $eventId, $volId, $giorno]);
                } else {
                    $insM = $pdo->prepare("INSERT INTO event_vol_meals (event_id, volunteer_id, day_date, breakfast, lunch, dinner, overnight, benefici_legge) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $insM->execute([$eventId, $volId, $giorno, $b, $l, $din, $o, $bl]);
                }
                $message = "Esigenze giornaliere e benefici aggiornati.";
            } elseif ($act === 'rilascia') {
                $assignmentId = (int)($_POST['assignment_id'] ?? 0);
                $volId = (int)($_POST['volunteer_id'] ?? 0);
                if ($assignmentId > 0) {
                    $pdo->prepare("DELETE FROM event_volunteers WHERE id = ? AND event_id = ?")->execute([$assignmentId, $eventId]);
                    $pdo->prepare("DELETE FROM event_vol_meals WHERE event_id = ? AND volunteer_id = ?")->execute([$eventId, $volId]);
                    $message = "Volontario rilasciato dall'evento.";
                }
            } elseif ($act === 'crea_squadra') {
                $tipoSquadra = trim($_POST['tipo_squadra'] ?? '');
                $nomeCustom = trim($_POST['nome_custom'] ?? '');
                $codiceSquadra = trim($_POST['codice_squadra'] ?? '');
                $referenteId = (int)($_POST['referente_id'] ?? 0);
                $isAppiedata = isset($_POST['sq_appiedata']) ? 1 : 0;
                $vehicleId = ($isAppiedata || empty($_POST['sq_vehicle_id'])) ? null : (int)$_POST['sq_vehicle_id'];
                $radioId = empty($_POST['sq_radio_id']) ? null : (int)$_POST['sq_radio_id'];
                $membriScelti = $_POST['membri'] ?? [];

                $nomeSquadra = ($tipoSquadra === 'Speciale' && $nomeCustom !== '') ? $nomeCustom : 'Squadra ' . $tipoSquadra;
                $numMembri = count($membriScelti);

                $valida = true;
                if ($tipoSquadra === 'Sanitaria' && $numMembri !== 3) {
                    $error = "Le squadre sanitarie devono essere composte esattamente da 3 persone.";
                    $valida = false;
                } elseif ($tipoSquadra !== 'Sanitaria' && $numMembri < 2) {
                    $error = "Le squadre operative devono essere composte da almeno 2 persone.";
                    $valida = false;
                }
                if ($referenteId <= 0) {
                    $error = "Devi selezionare un referente valido tra il personale ingaggiato.";
                    $valida = false;
                }

                if ($codiceSquadra !== '') {
                    if (!preg_match('/^[a-zA-Z0-9]{1,15}$/', $codiceSquadra)) {
                        $error = "Il codice squadra deve essere alfanumerico, massimo 15 caratteri e senza spazi o caratteri speciali.";
                        $valida = false;
                    }
                } else {
                    $error = "Il codice identificativo della squadra è obbligatorio.";
                    $valida = false;
                }

                if ($valida) {
                    if ($vehicleId) {
                        $chkM = $pdo->prepare("SELECT stato FROM mezzi WHERE id = ?");
                        $chkM->execute([$vehicleId]);
                        if ($chkM->fetchColumn() !== 'Disponibile') {
                            $error = "Il mezzo assegnato alla squadra non è disponibile.";
                            $valida = false;
                        }
                    }
                    if ($radioId && $valida) {
                        $chkR = $pdo->prepare("SELECT stato FROM radio WHERE id = ?");
                        $chkR->execute([$radioId]);
                        if ($chkR->fetchColumn() !== 'Disponibile') {
                            $error = "La radio assegnata alla squadra non è disponibile.";
                            $valida = false;
                        }
                    }
                }

                if ($valida) {
                    try {
                        $pdo->beginTransaction();
                        $stmt = $pdo->prepare("
                            INSERT INTO event_squads (event_id, nome_squadra, tipo_squadra, codice_squadra, referente_id, is_appiedata, vehicle_id, radio_id) 
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                        ");
                        $stmt->execute([$eventId, $nomeSquadra, $tipoSquadra, $codiceSquadra, $referenteId, $isAppiedata, $vehicleId, $radioId]);
                        $squadId = $pdo->lastInsertId();

                        $insMem = $pdo->prepare("INSERT INTO event_squad_members (event_squad_id, volunteer_id) VALUES (?, ?)");
                        foreach ($membriScelti as $vid) {
                            $insMem->execute([$squadId, (int)$vid]);
                        }

                        $pdo->commit();
                        $message = "Squadra costituita con successo.";
                    } catch (\Exception $e) {
                        $pdo->rollBack();
                        $error = "Errore creazione squadra: " . $e->getMessage();
                    }
                }
            } elseif ($act === 'modifica_codice_squadra') {
                $squadId = (int)($_POST['squad_id'] ?? 0);
                $nuovoCodice = trim($_POST['nuovo_codice'] ?? '');

                if ($squadId > 0 && preg_match('/^[a-zA-Z0-9]{1,15}$/', $nuovoCodice)) {
                    $updC = $pdo->prepare("UPDATE event_squads SET codice_squadra = ? WHERE id = ? AND event_id = ?");
                    $updC->execute([$nuovoCodice, $squadId, $eventId]);
                    $message = "Codice squadra aggiornato con successo.";
                } else {
                    $error = "Codice non valido. Massimo 15 caratteri alfanumerici senza caratteri speciali.";
                }
            } elseif ($act === 'elimina_squadra') {
                $squadId = (int)($_POST['squad_id'] ?? 0);
                if ($squadId > 0) {
                    $pdo->prepare("DELETE FROM event_squad_members WHERE event_squad_id = ?")->execute([$squadId]);
                    $pdo->prepare("DELETE FROM event_squads WHERE id = ? AND event_id = ?")->execute([$squadId, $eventId]);
                    $message = "Squadra sciolta con successo.";
                }
            }
        }
    }
}

$assignedVolunteers = $pdo->prepare("
    SELECT ev.*, v.id as volunteer_id, v.nome, v.cognome, v.telefono, v.specializzazione
    FROM event_volunteers ev
    JOIN volunteers v ON ev.volunteer_id = v.id
    WHERE ev.event_id = ?
    ORDER BY v.cognome, v.nome
");
$assignedVolunteers->execute([$eventId]);
$assignedList = $assignedVolunteers->fetchAll();

$allVolunteers = $pdo->query("SELECT id, nome, cognome, specializzazione FROM volunteers WHERE archived_at IS NULL ORDER BY cognome, nome")->fetchAll();

$allVehicles = $pdo->query("SELECT id, sigla_radio AS sigla, targa, tipo_mezzo AS tipo FROM mezzi WHERE archived_at IS NULL AND stato = 'Disponibile' ORDER BY sigla_radio")->fetchAll();
$allRadios = $pdo->query("SELECT id, codice_radio AS codice, marca, modello FROM radio WHERE archived_at IS NULL AND stato = 'Disponibile' ORDER BY codice_radio")->fetchAll();

$eventSquads = $pdo->prepare("
    SELECT sq.*, v.nome as ref_nome, v.cognome as ref_cognome, v.telefono as ref_tel
    FROM event_squads sq
    LEFT JOIN volunteers v ON sq.referente_id = v.id
    WHERE sq.event_id = ?
    ORDER BY sq.id DESC
");
$eventSquads->execute([$eventId]);
$squadsList = $eventSquads->fetchAll();

$tipiSpecializzazioni = [
    'OPSA', 'SMTS', 'USPS', 'UC', 'CBRN', 'TLC', 'SAPR', 'RFL', 
    'OPERAZIONI', 'RISTORAZIONE', 'IDRAULICI', 'ELETTRICISTI', 'MEDICO', 
    'INFERMIERE', 'SANITARI', 'SEGRETERIA', 'ALTRO'
];
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Forze in Campo • <?= htmlspecialchars($eventName) ?></title>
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
            max-width: 1300px; 
            margin: 30px auto; 
            padding: 0 20px;
        }

        .page-header-box { 
            background: var(--card-bg); 
            padding: 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            border-left: 6px solid var(--geem-red); 
            margin-bottom: 25px; 
        }

        .page-header-box h1 { 
            color: var(--geem-red); 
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

        h2 { 
            font-size: 1.25rem; 
            color: var(--text-main); 
            margin-top: 35px; 
            margin-bottom: 15px; 
            font-weight: 700;
            letter-spacing: -0.3px;
        }

        .table-custom { width: 100%; border-collapse: collapse; white-space: nowrap; }
        .table-custom th, .table-custom td { padding: 14px 16px; text-align: left; border-bottom: 1px solid #eaeaea; font-size: 0.92rem; vertical-align: top; }
        

        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 20px; margin-top: 10px; }
        
        .form-control { width: 100%; padding: 10px 12px; border: 1px solid var(--border-color); border-radius: 8px; font-size: 0.95rem; background: #fafafa; box-sizing: border-box; }
        
        
        .btn { background: var(--geem-red); color: white; border: 0; padding: 10px 18px; border-radius: 8px; font-weight: 600; cursor: pointer; transition: background 0.2s; font-size: 0.9rem; }
        
        .btn-small { padding: 6px 12px; font-size: 0.8rem; background: #991b1b; color: white; border: 0; border-radius: 6px; cursor: pointer; font-weight: 600; }
        .btn-small:hover { background: #7f1d1d; }
        
        
        
        
        .checkbox-list { max-height: 200px; overflow-y: auto; border: 1px solid var(--border-color); padding: 12px; background: #fafafa; border-radius: 8px; }
        .badge { background: #e2e8f0; color: #334155; padding: 4px 10px; border-radius: 20px; font-size: 0.75rem; font-weight: 600; }
        
        .summary-box { background: #fffbeb; border: 1px solid #fde68a; padding: 20px; border-radius: 12px; margin-bottom: 30px; box-shadow: 0 4px 15px rgba(0,0,0,0.02); }
        .summary-box h3 { margin: 0 0 10px 0; color: #92400e; font-size: 1rem; font-weight: 700; }
        
        .vol-cards-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(360px, 1fr)); gap: 20px; margin-top: 20px; }
        .vol-card { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 14px; padding: 22px; display: flex; flex-direction: column; justify-content: space-between; box-shadow: 0 4px 20px rgba(0,0,0,0.03); }
        .vol-card-header { display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 15px; border-bottom: 1px solid #eaeaea; padding-bottom: 12px; }

        .accordion-item { background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 12px; margin-bottom: 12px; overflow: hidden; box-shadow: 0 2px 10px rgba(0,0,0,0.02); }
        .accordion-header { background: #fafafa; padding: 15px 20px; cursor: pointer; display: flex; justify-content: space-between; align-items: center; font-weight: 600; color: var(--text-main); }
        .accordion-header:hover { background: #f0f0f2; }
        .accordion-content { display: none; padding: 20px; border-top: 1px solid var(--border-color); overflow-x: auto; }
        .accordion-item.active .accordion-content { display: block; }

        
        
        
        
    </style>
    <script>
        function openModal(modalId) { document.getElementById(modalId).classList.add('active'); }
        function closeModal(modalId) { document.getElementById(modalId).classList.remove('active'); }
        function toggleCustomName(val) {
            document.getElementById('custom_name_box').style.display = (val === 'Speciale') ? 'block' : 'none';
        }
        function toggleSquadVehicle(isAppiedata) {
            document.getElementById('sq_vehicle_box').style.display = isAppiedata ? 'none' : 'block';
        }
        function toggleVolVehicle(isAppiedata, id) {
            const box = document.getElementById('vol_vehicle_box_' + id);
            if (box) box.style.display = isAppiedata ? 'none' : 'block';
        }
        function toggleAccordion(element) {
            element.parentElement.classList.toggle('active');
        }
    </script>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Forze in Campo e Logistica</h1>
            <p class="subtitle">Evento: <strong><?= htmlspecialchars($eventName) ?></strong> &bull; Finestra Operativa: dal <strong><?= date('d/m/Y', strtotime($dataInizio)) ?></strong> al <strong><?= date('d/m/Y', strtotime($dataFine)) ?></strong></p>
        </div>

        <?php if ($isVolunteer): ?>
            <p style="font-size: 0.85rem; color: var(--text-muted); font-style: italic; margin-bottom: 20px;">Profilo in sola lettura.</p>
        <?php endif; ?>

        <?php if ($message !== ''): ?><div class="msg"><?= htmlspecialchars($message) ?></div><?php endif; ?>
        <?php if ($error !== ''): ?><div class="err"><?= htmlspecialchars($error) ?></div><?php endif; ?>

        <?php 
        $intolleranti = array_filter($assignedList, function($v) {
            return !empty(trim($v['intolleranze'] ?? ''));
        });
        if (!empty($intolleranti)): 
        ?>
        <div class="summary-box">
            <h3>Riepilogo Rapido Intolleranze e Allergeni al Campo</h3>
            <ul style="margin: 0; padding-left: 20px; font-size: 0.9rem;">
                <?php foreach ($intolleranti as $intv): ?>
                    <li><strong><?= htmlspecialchars($intv['cognome'] . ' ' . $intv['nome']) ?></strong>: <span style="color: #991b1b; font-weight: 500;"><?= htmlspecialchars($intv['intolleranze']) ?></span></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php endif; ?>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
            <h2>1. Ingaggio Personale e Profilazione Individuale</h2>
            <?php if (!$isVolunteer && $canCreate): ?>
                <button type="button" class="btn" onclick="openModal('ingaggiaModal')">+ Ingaggia Operatore</button>
            <?php endif; ?>
        </div>

        <?php if (empty($assignedList)): ?>
            <p style="color:var(--text-muted); text-align:center; padding: 35px; background: var(--card-bg); border-radius: 16px; border: 1px solid var(--border-color); margin-top: 15px;">Nessun volontario ingaggiato.</p>
        <?php else: ?>
            <div class="vol-cards-grid">
                <?php foreach ($assignedList as $vol): ?>
                <div class="vol-card">
                    <div>
                        <div class="vol-card-header">
                            <div>
                                <strong style="font-size: 1.05rem; color: var(--text-main);"><?= htmlspecialchars($vol['cognome'] . ' ' . $vol['nome']) ?></strong><br>
                                <small class="u-text-muted"><?= htmlspecialchars($vol['telefono'] ?? 'Nessun telefono') ?></small>
                            </div>
                            <span class="badge"><?= htmlspecialchars($vol['specializzazione']) ?></span>
                        </div>

                        <form method="POST">
<?= geem_csrf_field() ?>
                            <input type="hidden" name="action" value="aggiorna_logistica_volontario">
                            <input type="hidden" name="ev_id" value="<?= $vol['id'] ?>">
                            
                            <div style="display: flex; flex-direction: column; gap: 12px; margin-bottom: 15px;">
                                <div>
                                    <label style="font-size: 0.75rem; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 4px; text-transform: uppercase;">Assegnazione Mezzo e Radio</label>
                                    <label style="font-size: 0.85rem; display: block; margin-bottom: 6px; cursor: pointer;"><input type="checkbox" name="is_appiedata" value="1" <?= $vol['is_appiedata'] ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> onchange="toggleVolVehicle(this.checked, <?= $vol['id'] ?>)"> Operatore a piedi</label>
                                    
                                    <div id="vol_vehicle_box_<?= $vol['id'] ?>" style="display: <?= $vol['is_appiedata'] ? 'none' : 'block' ?>; margin-bottom: 6px;">
                                        <select name="vehicle_id" class="form-control" style="font-size: 0.85rem; padding: 8px;" <?= $isVolunteer ? 'disabled' : '' ?>>
                                            <option value="">-- Seleziona Mezzo (Disp.) --</option>
                                            <?php foreach ($allVehicles as $vh): ?>
                                                <option value="<?= $vh['id'] ?>" <?= $vol['vehicle_id'] == $vh['id'] ? 'selected' : '' ?>><?= htmlspecialchars($vh['sigla']) ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <select name="radio_id" class="form-control" style="font-size: 0.85rem; padding: 8px;" <?= $isVolunteer ? 'disabled' : '' ?>>
                                        <option value="">-- Seleziona Radio (Disp.) --</option>
                                        <?php foreach ($allRadios as $rd): ?>
                                            <option value="<?= $rd['id'] ?>" <?= $vol['radio_id'] == $rd['id'] ? 'selected' : '' ?>><?= htmlspecialchars($rd['codice']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>

                                <div>
                                    <label style="font-size: 0.75rem; font-weight: bold; color: var(--text-muted); display: block; margin-bottom: 4px; text-transform: uppercase;">Intolleranze / Note Vitto</label>
                                    <textarea name="intolleranze" class="form-control" style="font-size: 0.85rem; height: 50px;" placeholder="Es. Celiachia, allergie..." <?= $isVolunteer ? 'disabled' : '' ?>><?= htmlspecialchars($vol['intolleranze'] ?? '') ?></textarea>
                                </div>

                                <div>
                                    <label style="font-size: 0.85rem; color: var(--text-main); cursor: pointer;"><input type="checkbox" name="benefici_legge" value="1" <?= !empty($vol['benefici_legge']) ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?>> Richiede benefici di legge</label>
                                </div>
                            </div>
                            
                            <div style="display: flex; justify-content: space-between; align-items: center; border-top: 1px solid #eaeaea; padding-top: 12px; margin-top: 5px;">
                                <?php if (!$isVolunteer): ?>
                                    <button type="submit" class="btn" style="padding: 6px 14px; font-size: 0.8rem; margin:0;">Salva Profilo</button>
                                <?php else: ?>
                                    <span></span>
                                <?php endif; ?>
                        </form>
                                <?php if (!$isVolunteer && $canManageForces): ?>
                                <form method="POST" class="u-m-0">
<?= geem_csrf_field() ?>
                                    <input type="hidden" name="action" value="rilascia">
                                    <input type="hidden" name="assignment_id" value="<?= $vol['id'] ?>">
                                    <input type="hidden" name="volunteer_id" value="<?= $vol['volunteer_id'] ?>">
                                    <button type="submit" class="btn-small" onclick="return confirm('Rilasciare l\'operatore?');">Rilascia</button>
                                </form>
                                <?php endif; ?>
                            </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <h2>2. Gestione Giornaliera Vitto, Alloggio e Benefici di Legge</h2>
        <p style="font-size:0.9rem; color:var(--text-muted);">Clicca sul nome dell'operatore per aprire il menu a tendina e visualizzare o gestire i pasti.</p>
        
        <?php if (empty($assignedList)): ?>
            <p style="text-align:center; color:var(--text-muted); padding:25px; background: var(--card-bg); border-radius: 16px; border: 1px solid var(--border-color);">Nessun operatore disponibile per la logistica.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:12px; margin-top:15px;">
                <?php foreach ($assignedList as $vol): ?>
                    <div class="accordion-item">
                        <div class="accordion-header" onclick="toggleAccordion(this)">
                            <div>
                                <strong><?= htmlspecialchars($vol['cognome'] . ' ' . $vol['nome']) ?></strong>
                                <span class="badge" style="margin-left:10px;"><?= htmlspecialchars($vol['specializzazione']) ?></span>
                            </div>
                            <div style="font-size:0.85rem; color:var(--text-muted); display:flex; align-items:center; gap:15px;">
                                <?php if (!empty(trim($vol['intolleranze'] ?? ''))): ?>
                                    <span style="color:#991b1b; font-weight:600;">⚠️ <?= htmlspecialchars($vol['intolleranze']) ?></span>
                                <?php endif; ?>
                                <span>▼ Gestisci Giornate</span>
                            </div>
                        </div>
                        <div class="accordion-content">
                            <table class="table-custom">
                                <thead>
                                    <tr>
                                        <th>Data</th>
                                        <th class="u-text-center">Colazione</th>
                                        <th class="u-text-center">Pranzo</th>
                                        <th class="u-text-center">Cena</th>
                                        <th class="u-text-center">Pernotto</th>
                                        <th class="u-text-center">Benefici Legge</th>
                                        <?php if (!$isVolunteer): ?><th class="u-text-center">Azione</th><?php endif; ?>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php foreach ($eventDates as $d): 
                                        $mSt = $pdo->prepare("SELECT * FROM event_vol_meals WHERE event_id = ? AND volunteer_id = ? AND day_date = ?");
                                        $mSt->execute([$eventId, $vol['volunteer_id'], $d]);
                                        $mRow = $mSt->fetch() ?: ['breakfast'=>1, 'lunch'=>1, 'dinner'=>1, 'overnight'=>1, 'benefici_legge'=>0];
                                        $formId = "meal_form_" . $vol['volunteer_id'] . "_" . str_replace('-', '', $d);
                                    ?>
                                    <?php if (!$isVolunteer): ?>
                                    <form id="<?= $formId ?>" method="POST">
                                        <input type="hidden" name="action" value="aggiorna_pasti">
                                        <input type="hidden" name="volunteer_id" value="<?= $vol['volunteer_id'] ?>">
                                        <input type="hidden" name="giorno" value="<?= $d ?>">
                                    </form>
                                    <?php endif; ?>
                                    <tr>
                                        <td><strong><?= date('d/m/Y', strtotime($d)) ?></strong></td>
                                        <td class="u-text-center"><input type="checkbox" name="b" value="1" <?= !$isVolunteer ? 'form="' . $formId . '"' : '' ?> <?= $mRow['breakfast'] ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> style="width: 16px; height: 16px;"></td>
                                        <td class="u-text-center"><input type="checkbox" name="l" value="1" <?= !$isVolunteer ? 'form="' . $formId . '"' : '' ?> <?= $mRow['lunch'] ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> style="width: 16px; height: 16px;"></td>
                                        <td class="u-text-center"><input type="checkbox" name="din" value="1" <?= !$isVolunteer ? 'form="' . $formId . '"' : '' ?> <?= $mRow['dinner'] ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> style="width: 16px; height: 16px;"></td>
                                        <td class="u-text-center"><input type="checkbox" name="o" value="1" <?= !$isVolunteer ? 'form="' . $formId . '"' : '' ?> <?= $mRow['overnight'] ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> style="width: 16px; height: 16px;"></td>
                                        <td class="u-text-center"><input type="checkbox" name="bl" value="1" <?= !$isVolunteer ? 'form="' . $formId . '"' : '' ?> <?= !empty($mRow['benefici_legge']) ? 'checked' : '' ?> <?= $isVolunteer ? 'disabled' : '' ?> style="width: 16px; height: 16px;"></td>
                                        <?php if (!$isVolunteer): ?>
                                        <td class="u-text-center"><button type="submit" form="<?= $formId ?>" class="btn" style="padding:6px 12px; margin:0; font-size:0.8rem;">Aggiorna</button></td>
                                        <?php endif; ?>
                                    </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 10px;">
            <h2>3. Costituzione Squadre Operative</h2>
            <?php if (!$isVolunteer && $canCreate): ?>
                <button type="button" class="btn" onclick="openModal('squadraModal')">+ Costituisci Squadra</button>
            <?php endif; ?>
        </div>

        <div class="card-panel">
            <table class="table-custom">
                <thead>
                    <tr>
                        <th>Codice</th>
                        <th>Squadra e Tipologia</th>
                        <th>Referente (Caposquadra)</th>
                        <th>Risorse Assegnate</th>
                        <th>Membri</th>
                        <?php if (!$isVolunteer): ?><th>Azioni</th><?php endif; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($squadsList)): ?>
                        <tr><td colspan="<?= !$isVolunteer ? 6 : 5 ?>" style="text-align:center; color:var(--text-muted); padding:30px;">Nessuna squadra costituita.</td></tr>
                    <?php else: ?>
                        <?php foreach ($squadsList as $sq): 
                            $mStmt = $pdo->prepare("SELECT v.nome, v.cognome FROM event_squad_members sm JOIN volunteers v ON sm.volunteer_id = v.id WHERE sm.event_squad_id = ?");
                            $mStmt->execute([$sq['id']]);
                            $membriSq = $mStmt->fetchAll();

                            $vName = '-';
                            if ($sq['vehicle_id']) {
                                $vSt = $pdo->prepare("SELECT sigla_radio FROM mezzi WHERE id = ?");
                                $vSt->execute([$sq['vehicle_id']]);
                                $vName = $vSt->fetchColumn();
                            }
                            $rName = '-';
                            if ($sq['radio_id']) {
                                $rSt = $pdo->prepare("SELECT codice_radio FROM radio WHERE id = ?");
                                $rSt->execute([$sq['radio_id']]);
                                $rName = $rSt->fetchColumn();
                            }
                        ?>
                        <tr>
                            <td>
                                <?php if (!$isVolunteer && $canCreate): ?>
                                <form method="POST" style="display:inline-block; margin:0;">
<?= geem_csrf_field() ?>
                                    <input type="hidden" name="action" value="modifica_codice_squadra">
                                    <input type="hidden" name="squad_id" value="<?= $sq['id'] ?>">
                                    <input type="text" name="nuovo_codice" value="<?= htmlspecialchars($sq['codice_squadra'] ?? '') ?>" maxlength="15" class="form-control" style="width:110px; font-family:monospace; font-weight:bold; padding:5px; display:inline-block;" required>
                                    <button type="submit" class="btn" style="padding:5px 10px; font-size:0.75rem; margin-top:4px;">Salva</button>
                                </form>
                                <?php else: ?>
                                    <strong><?= htmlspecialchars($sq['codice_squadra']) ?></strong>
                                <?php endif; ?>
                            </td>
                            <td><strong><?= htmlspecialchars($sq['nome_squadra']) ?></strong><br><small class="u-text-muted"><?= htmlspecialchars($sq['tipo_squadra']) ?></small></td>
                            <td><?= htmlspecialchars($sq['ref_cognome'] . ' ' . $sq['ref_nome']) ?><br><small class="u-text-muted"><?= htmlspecialchars($sq['ref_tel']) ?></small></td>
                            <td>Mezzo: <?= htmlspecialchars($vName) ?><br>Radio: <?= htmlspecialchars($rName) ?><br><?= $sq['is_appiedata'] ? '<em>A piedi</em>' : '' ?></td>
                            <td style="white-space: normal;">
                                <ul style="margin:0; padding-left:14px; font-size:0.85rem;">
                                    <?php foreach ($membriSq as $ms): ?><li><?= htmlspecialchars($ms['cognome'] . ' ' . $ms['nome']) ?></li><?php endforeach; ?>
                                </ul>
                            </td>
                            <?php if (!$isVolunteer): ?>
                            <td>
                                <?php if ($canManageForces): ?>
                                <form method="POST" class="u-m-0">
<?= geem_csrf_field() ?>
                                    <input type="hidden" name="action" value="elimina_squadra">
                                    <input type="hidden" name="squad_id" value="<?= $sq['id'] ?>">
                                    <button type="submit" class="btn-small" onclick="return confirm('Sciogliere la squadra?');">Sciogli</button>
                                </form>
                                <?php else: ?>
                                <span style="font-size:0.8rem; color:var(--text-muted);">Sola lettura</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

    <?php if (!$isVolunteer && $canCreate): ?>
    <div id="ingaggiaModal" class="modal-overlay">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('ingaggiaModal')">&times;</button>
            <h2 class="u-section-heading">Ingaggia Operatore dall'Anagrafica</h2>
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="ingaggia">
                <div class="form-grid" style="grid-template-columns: 1fr;">
                    <div class="form-group">
                        <label>Seleziona Volontario</label>
                        <select name="volunteer_id" class="form-control" required>
                            <option value="">-- Scegli dall'anagrafica generale --</option>
                            <?php foreach ($allVolunteers as $av): ?>
                                <option value="<?= $av['id'] ?>"><?= htmlspecialchars($av['cognome'] . ' ' . $av['nome'] . ' (' . $av['specializzazione'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-grid u-mt-20">
                    <div class="form-group">
                        <label>Intolleranze Alimentari</label>
                        <input type="text" name="intolleranze" class="form-control" placeholder="Eventuali allergie o diete">
                    </div>
                    <div class="form-group">
                        <label>Mobilità Iniziale</label>
                        <div style="margin-top:8px; margin-bottom:8px;">
                            <label style="cursor: pointer;"><input type="checkbox" name="is_appiedata" value="1" onchange="document.getElementById('ing_veh').style.display = this.checked ? 'none' : 'block';" class="u-checkbox"> Operatore a piedi</label>
                        </div>
                        <div id="ing_veh">
                            <select name="vehicle_id" class="form-control">
                                <option value="">-- Nessun Mezzo --</option>
                                <?php foreach ($allVehicles as $vh): ?><option value="<?= $vh['id'] ?>"><?= htmlspecialchars($vh['sigla']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <div class="form-group">
                        <label>Radio Assegnata</label>
                        <select name="radio_id" class="form-control">
                            <option value="">-- Nessuna Radio --</option>
                            <?php foreach ($allRadios as $rd): ?><option value="<?= $rd['id'] ?>"><?= htmlspecialchars($rd['codice']) ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Benefici di Legge</label>
                        <div style="margin-top:8px;">
                            <label style="cursor: pointer;"><input type="checkbox" name="benefici_legge" value="1" class="u-checkbox"> Richiede permessi di legge</label>
                        </div>
                    </div>
                </div>
                <div style="margin-top: 25px; display: flex; gap: 10px;">
                    <button type="submit" class="btn">Conferma Ingaggio</button>
                    <button type="button" class="btn" style="background: var(--text-muted);" onclick="closeModal('ingaggiaModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>

    <div id="squadraModal" class="modal-overlay">
        <div class="modal-content">
            <button type="button" class="modal-close" onclick="closeModal('squadraModal')">&times;</button>
            <h2 class="u-section-heading">Crea Nuova Squadra</h2>
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="crea_squadra">
                <div class="form-grid">
                    <div class="form-group">
                        <label>Codice Identificativo (max 15 char)</label>
                        <input type="text" name="codice_squadra" class="form-control" maxlength="15" placeholder="Es. SQ1, TLA, SAN2" required style="text-transform:uppercase;">
                    </div>
                    <div class="form-group">
                        <label>Tipologia Squadra</label>
                        <select name="tipo_squadra" id="tipo_squadra" class="form-control" onchange="toggleCustomName(this.value)" required>
                            <?php foreach ($tipiSpecializzazioni as $ts): ?>
                                <option value="<?= $ts ?>"><?= $ts ?><?= $ts === 'Sanitaria' ? ' (3 membri)' : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" id="custom_name_box" style="display:none; grid-column: 1 / -1;">
                        <label>Nome Personalizzato</label>
                        <input type="text" name="nome_custom" class="form-control" placeholder="Es. Squadra Cinofili Alpha">
                    </div>
                    <div class="form-group u-grid-full">
                        <label>Seleziona Referente (Caposquadra)</label>
                        <select name="referente_id" class="form-control" required>
                            <option value="">-- Scegli Referente --</option>
                            <?php foreach ($assignedList as $avol): ?>
                                <option value="<?= $avol['volunteer_id'] ?>"><?= htmlspecialchars($avol['cognome'] . ' ' . $avol['nome'] . ' (' . $avol['specializzazione'] . ')') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group u-grid-full">
                        <label>Mobilità e Risorse Squadra</label>
                        <div style="margin-top:8px; margin-bottom:8px;">
                            <label style="cursor: pointer;"><input type="checkbox" name="sq_appiedata" value="1" onchange="toggleSquadVehicle(this.checked)" class="u-checkbox"> Squadra a piedi (Nessun mezzo)</label>
                        </div>
                        <div id="sq_vehicle_box" style="margin-bottom:10px;">
                            <select name="sq_vehicle_id" class="form-control">
                                <option value="">-- Seleziona Mezzo (Disp.) --</option>
                                <?php foreach ($allVehicles as $vh): ?><option value="<?= $vh['id'] ?>"><?= htmlspecialchars($vh['sigla']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <select name="sq_radio_id" class="form-control">
                                <option value="">-- Seleziona Radio (Disp.) --</option>
                                <?php foreach ($allRadios as $rd): ?><option value="<?= $rd['id'] ?>"><?= htmlspecialchars($rd['codice']) ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-group u-mt-20">
                    <label>Seleziona i Membri tra i Volontari Ingaggiati</label>
                    <div class="checkbox-list" style="margin-top: 8px;">
                        <?php if (empty($assignedList)): ?>
                            <p style="color:var(--text-muted); margin:5px;">Nessun volontario disponibile. Ingaggia prima i singoli operatori.</p>
                        <?php else: ?>
                            <?php foreach ($assignedList as $avol): ?>
                                <div style="margin-bottom:8px;">
                                    <label style="font-weight:normal; cursor: pointer;">
                                        <input type="checkbox" name="membri[]" value="<?= $avol['volunteer_id'] ?>" style="width: 16px; height: 16px;"> 
                                        <strong><?= htmlspecialchars($avol['cognome'] . ' ' . $avol['nome']) ?></strong> (<?= htmlspecialchars($avol['specializzazione']) ?>)
                                    </label>
                                </div>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                </div>

                <div style="margin-top: 25px; display: flex; gap: 10px;">
                    <button type="submit" class="btn">Costituisci Squadra</button>
                    <button type="button" class="btn" style="background: var(--text-muted);" onclick="closeModal('squadraModal')">Annulla</button>
                </div>
            </form>
        </div>
    </div>
    <?php endif; ?>
</body>
</html>