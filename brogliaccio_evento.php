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

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $dataEvento = $_POST['data_evento'] ?? date('Y-m-d H:i:s');
    $luogo = trim($_POST['luogo'] ?? '');
    $descrizione = trim($_POST['descrizione'] ?? '');
    $note = trim($_POST['note'] ?? '');
    $referenteId = $_SESSION['user_id'];

    if ($descrizione !== '') {
        $stmt = $pdo->prepare("INSERT INTO brogliaccio (event_id, data_evento, luogo, referente_id, descrizione, note) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$eventId, $dataEvento, $luogo, $referenteId, $descrizione, $note]);
        $message = "Nota registrata con successo nel brogliaccio dell'evento.";
    } else {
        $message = "La descrizione dell'attivita e obbligatoria.";
    }
}

$entries = $pdo->prepare("
    SELECT b.*, u.nome, u.cognome 
    FROM brogliaccio b 
    LEFT JOIN users u ON b.referente_id = u.id 
    WHERE b.event_id = ? 
    ORDER BY b.data_evento DESC, b.id DESC
");
$entries->execute([$eventId]);
$logs = $entries->fetchAll();
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Brogliaccio Evento • GEEM Hub</title>
        <link rel="stylesheet" href="assets/geem.css?v=20261217e">
    <style>
        body { font-family: sans-serif; background: #f4f6f9; margin: 0; padding: 30px; color: #333; }
        .container { max-width: 1100px; margin: 0 auto; background: white; padding: 30px; border-radius: 12px; box-shadow: 0 4px 15px rgba(0,0,0,0.05); }
        h1 { color: #CE2B37; margin-bottom: 5px; }
        .subtitle { color: #666; margin-bottom: 20px; font-size: 0.95rem; }
        .nav-back { display: inline-block; margin-bottom: 20px; color: #333; text-decoration: none; font-weight: bold; }
        .nav-back:hover { color: #CE2B37; }
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { padding: 10px; text-align: left; border-bottom: 1px solid #ddd; font-size: 0.9rem; }
        th { background: #f8f9fa; color: #333; }
        .form-box { background: #f8f9fa; padding: 20px; border-radius: 8px; margin-top: 30px; border-left: 4px solid #CE2B37; }
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 15px; margin-top: 15px; }
        .form-group label { display: block; font-weight: bold; font-size: 0.85rem; margin-bottom: 5px; }
        .form-control { width: 100%; padding: 8px; border: 1px solid #ccc; border-radius: 4px; }
        textarea.form-control { resize: vertical; height: 80px; }
        .btn { background: #CE2B37; color: white; border: 0; padding: 10px 15px; border-radius: 4px; font-weight: bold; cursor: pointer; margin-top: 15px; }
        .btn:hover { background: #b01f29; }
        .msg { background: #e6fffa; color: #234e52; padding: 10px; border-radius: 4px; margin-bottom: 15px; }
    </style>
</head>
<body>
    <div class="container">
        <a href="evento_dashboard.php" class="nav-back">&larr; Torna alla Cabina di Regia</a>
        <h1>Brogliaccio: <?= htmlspecialchars($eventName) ?></h1>
        <p class="subtitle">Registro cronologico vincolato esclusivamente a questa emergenza.</p>

        <?php if ($message !== ''): ?>
            <div class="msg"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <table>
            <thead>
                <tr>
                    <th>Data / Ora</th>
                    <th>Luogo</th>
                    <th>Operatore</th>
                    <th>Descrizione attivita</th>
                    <th>Note</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($logs)): ?>
                    <tr><td colspan="5" style="text-align:center; color:#777;">Nessuna attivita registrata per questo evento.</td></tr>
                <?php else: ?>
                    <?php foreach ($logs as $en): ?>
                    <tr>
                        <td><?= htmlspecialchars($en['data_evento']) ?></td>
                        <td><?= htmlspecialchars($en['luogo'] ?? '-') ?></td>
                        <td><?= htmlspecialchars(($en['nome'] ?? '') . ' ' . ($en['cognome'] ?? '')) ?></td>
                        <td><?= nl2br(htmlspecialchars($en['descrizione'])) ?></td>
                        <td><?= nl2br(htmlspecialchars($en['note'] ?? '')) ?></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <div class="form-box">
            <h3>Registra Nuova Attivita in questo Evento</h3>
            <form method="POST">
<?= geem_csrf_field() ?>
                <div class="form-grid">
                    <div class="form-group">
                        <label>Data e Ora Evento</label>
                        <input type="datetime-local" name="data_evento" class="form-control" value="<?= date('Y-m-d\TH:i') ?>" required>
                    </div>
                    <div class="form-group">
                        <label>Luogo / Localita</label>
                        <input type="text" name="luogo" class="form-control" placeholder="Es. Via Roma, Campo Base">
                    </div>
                </div>
                <div class="form-group" style="margin-top: 15px;">
                    <label>Descrizione dell'intervento / Azione</label>
                    <textarea name="descrizione" class="form-control" placeholder="Dettaglio cronologico dell'operazione..." required></textarea>
                </div>
                <div class="form-group" style="margin-top: 15px;">
                    <label>Note Operative / Esito</label>
                    <textarea name="note" class="form-control" placeholder="Eventuali riscontri o annotazioni accessorie..."></textarea>
                </div>
                <button type="submit" class="btn">Registra nel Brogliaccio dell'Evento</button>
            </form>
        </div>
    </div>
</body>
</html>