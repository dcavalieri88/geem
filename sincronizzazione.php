<?php
// SPDX-License-Identifier: AGPL-3.0-only
// Pagina admin: sincronizzazione bidirezionale GEEM <-> GEEM Hub .
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/SyncPeer.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
$app = SyncPeer::app();
$allowed = $app === 'geemt' ? User::isGeneralAdmin() : User::isAdmin();
if (!$allowed) {
    http_response_code(403);
    exit($app === 'geemt'
        ? 'Accesso negato: la sincronizzazione è riservata al super admin.'
        : 'Accesso negato: la sincronizzazione è riservata agli amministratori.');
}

$engine = SyncPeer::engine();
$result = null;
$message = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    geem_csrf_verify_or_fail();
    $action = $_POST['action'] ?? '';
    if ($action === 'dry' || $action === 'apply') {
        if ($action === 'apply' && empty($_POST['confirm'])) {
            $message = 'Conferma richiesta: spunta la casella di conferma dopo aver visto l\'anteprima.';
        } else {
            $result = SyncPeer::both($action, 'manual');
            User::audit('sync_' . $action, 'sync', null,
                json_encode($result['pull']['stats'] ?? [], JSON_UNESCAPED_UNICODE));
        }
    } elseif ($action === 'resolve') {
        $choice = ($_POST['choice'] ?? '') === 'source' ? 'source' : 'local';
        $res = $engine->resolveConflict((int)($_POST['conflict_id'] ?? 0), $choice,
            (string)($_SESSION['username'] ?? 'admin'));
        $message = !empty($res['ok']) ? 'Conflitto risolto.' : ('Errore: ' . ($res['error'] ?? 'sconosciuto'));
        if (!empty($res['ok'])) User::audit('sync_conflict_resolved', 'sync_conflicts', (int)$_POST['conflict_id'], $choice);
    }
}

$conflicts = $engine->openConflicts();
$runs = $engine->recentRuns(10);
$peerLabel = $app === 'geemt' ? 'GEEM' : 'GEEM Hub';
$selfLabel = $app === 'geemt' ? 'GEEM Hub' : 'GEEM';

function sync_stats_line(?array $r): string
{
    if (!$r) return '—';
    if (empty($r['ok'])) return 'Errore: ' . htmlspecialchars((string)($r['error'] ?? 'sconosciuto'));
    $s = $r['stats'] ?? [];
    return sprintf(
        'inseriti %d, aggiornati %d, adottati %d, invariati %d, cancellati %d, conflitti %d, saltati %d',
        $s['inserted'] ?? 0, $s['updated'] ?? 0, $s['adopted'] ?? 0, $s['unchanged'] ?? 0,
        $s['deleted'] ?? 0, $s['conflicts'] ?? 0, $s['skipped'] ?? 0
    );
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Sincronizzazione <?= htmlspecialchars($selfLabel) ?> ↔ <?= htmlspecialchars($peerLabel) ?></title>
<link rel="stylesheet" href="assets/geem.css">
</head>
<body>
<?php include __DIR__ . '/nav.php'; ?>
<main class="container" style="max-width:1100px;margin:24px auto;padding:0 16px;">
<h1>Sincronizzazione <?= htmlspecialchars($selfLabel) ?> ↔ <?= htmlspecialchars($peerLabel) ?></h1>
<p>Allineamento bidirezionale dei dati operativi del tenant configurato, in entrambe le direzioni.
Le modifiche simultanee sullo stesso record <strong>non vengono sovrascritte</strong>: finiscono
nel registro conflitti qui sotto, da risolvere manualmente. Utenti, password e 2FA non vengono sincronizzati.</p>

<?php if ($message): ?><p class="alert" role="status"><?= htmlspecialchars($message) ?></p><?php endif; ?>

<section>
<h2>Anteprima e sincronizzazione</h2>
<form method="post" style="display:inline-block;margin-right:12px;">
<?= geem_csrf_field() ?>
<input type="hidden" name="action" value="dry">
<button type="submit" class="btn">Anteprima (dry-run, nessuna scrittura)</button>
</form>
<form method="post" style="display:inline-block;" onsubmit="return confirm('Applicare la sincronizzazione in entrambe le direzioni?');">
<?= geem_csrf_field() ?>
<input type="hidden" name="action" value="apply">
<label style="display:block;margin:8px 0;"><input type="checkbox" name="confirm" value="1" required>
 Ho visto l'anteprima e confermo l'applicazione (backup automatico prima della scrittura)</label>
<button type="submit" class="btn btn-danger">Sincronizza ora</button>
</form>

<?php if ($result !== null): ?>
<h3>Esito <?= ($result['pull']['mode'] ?? '') === 'dry' ? 'anteprima' : 'sincronizzazione' ?></h3>
<ul>
<li><?= htmlspecialchars($peerLabel) ?> → <?= htmlspecialchars($selfLabel) ?>: <?= sync_stats_line($result['pull'] ?? null) ?></li>
<li><?= htmlspecialchars($selfLabel) ?> → <?= htmlspecialchars($peerLabel) ?>: <?= sync_stats_line($result['push'] ?? null) ?></li>
</ul>
<?php foreach (['pull', 'push'] as $dir): ?>
<?php if (!empty($result[$dir]['details'])): ?>
<details><summary>Dettagli <?= $dir === 'pull' ? 'in entrata' : 'in uscita' ?> (<?= count($result[$dir]['details']) ?>)</summary>
<ul><?php foreach ($result[$dir]['details'] as $d): ?><li><?= htmlspecialchars((string)$d) ?></li><?php endforeach; ?></ul>
</details>
<?php endif; ?>
<?php endforeach; ?>
<?php endif; ?>
</section>

<section>
<h2>Registro conflitti aperti (<?= count($conflicts) ?>)</h2>
<?php if (!$conflicts): ?><p>Nessun conflitto aperto.</p><?php else: ?>
<div style="overflow-x:auto;">
<table class="table">
<thead><tr><th>Tabella</th><th>Tipo</th><th>Record</th><th>Dal</th><th>Risoluzione</th></tr></thead>
<tbody>
<?php foreach ($conflicts as $c): ?>
<tr>
<td><?= htmlspecialchars($c['table_name']) ?></td>
<td><?= htmlspecialchars($c['kind']) ?></td>
<td><code><?= htmlspecialchars(substr($c['uuid'], 0, 8)) ?>…</code></td>
<td><?= htmlspecialchars($c['created_at']) ?></td>
<td>
<form method="post" style="display:inline;">
<?= geem_csrf_field() ?>
<input type="hidden" name="action" value="resolve">
<input type="hidden" name="conflict_id" value="<?= (int)$c['id'] ?>">
<button type="submit" name="choice" value="source" class="btn btn-sm">Usa versione <?= htmlspecialchars($peerLabel) ?></button>
<button type="submit" name="choice" value="local" class="btn btn-sm">Tieni versione <?= htmlspecialchars($selfLabel) ?></button>
</form>
</td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
</section>

<section>
<h2>Ultime sincronizzazioni</h2>
<?php if (!$runs): ?><p>Nessuna sincronizzazione registrata.</p><?php else: ?>
<div style="overflow-x:auto;">
<table class="table">
<thead><tr><th>Quando</th><th>Direzione</th><th>Origine</th><th>Esito</th><th>Backup</th></tr></thead>
<tbody>
<?php foreach ($runs as $r): ?>
<tr>
<td><?= htmlspecialchars($r['started_at']) ?></td>
<td><?= htmlspecialchars($r['direction']) ?></td>
<td><?= htmlspecialchars($r['trigger_src']) ?></td>
<td><?= htmlspecialchars($r['status']) ?></td>
<td><?= htmlspecialchars(basename((string)($r['backup_path'] ?? ''))) ?></td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<?php endif; ?>
<p>La sincronizzazione notturna automatica è schedulata alle 00:00 (Europe/Rome).</p>
</section>
</main>
</body>
</html>
