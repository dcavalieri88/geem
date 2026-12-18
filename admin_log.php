<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';

if (!isset($_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}
if (!User::isAdmin()) {
    http_response_code(403);
    exit('Accesso negato: il log attività è riservato agli amministratori.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') { http_response_code(405); exit('I log audit non possono essere modificati o eliminati.'); }
$pdo = DB::pdo();
// Garantisce la tabella anche se il log viene aperto prima di altre azioni.
User::audit('admin_log_visualizzato', 'audit_log');

$search = trim((string)($_GET['q'] ?? ''));
$actionFilter = trim((string)($_GET['azione'] ?? ''));
$dateFrom = trim((string)($_GET['da'] ?? ''));
$dateTo = trim((string)($_GET['a'] ?? ''));
$page = max(1, (int)($_GET['pagina'] ?? 1));
$perPage = 50;
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
$logTenantId = Tenant::getCurrentId();
if (!User::isGeneralAdmin() || $logTenantId !== null) {
    $where[] = "(a.comitato_id = ? OR (a.comitato_id IS NULL AND u.comitato_id = ?))";
    array_push($params, $logTenantId ?? 0, $logTenantId ?? 0);
}
if ($search !== '') {
    $where[] = "(a.action LIKE ? OR a.entity LIKE ? OR a.entity_id LIKE ? OR a.details LIKE ? OR u.username LIKE ? OR CONCAT(u.nome, ' ', u.cognome) LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like, $like);
}
if ($actionFilter !== '') {
    $where[] = "a.action LIKE ?";
    $params[] = '%' . $actionFilter . '%';
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFrom)) {
    $where[] = "a.created_at >= ?";
    $params[] = $dateFrom . ' 00:00:00';
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateTo)) {
    $where[] = "a.created_at < DATE_ADD(?, INTERVAL 1 DAY)";
    $params[] = $dateTo;
}
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM audit_log a LEFT JOIN users u ON u.id = a.user_id $whereSql"
);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$stmt = $pdo->prepare(
    "SELECT a.*, u.username, u.nome, u.cognome
     FROM audit_log a
     LEFT JOIN users u ON u.id = a.user_id
     $whereSql
     ORDER BY a.created_at DESC, a.id DESC
     LIMIT $perPage OFFSET $offset"
);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

function log_h($value): string {
    return htmlspecialchars((string)($value ?? ''), ENT_QUOTES, 'UTF-8');
}
function log_action_label(string $action): string {
    $labels = [
        'login_success' => 'Accesso riuscito',
        'login_failed' => 'Accesso fallito',
        'login_locked' => 'Accesso bloccato',
        'logout' => 'Uscita',
        'user_created' => 'Utente creato',
        'user_password_reset' => 'Password utente reimpostata',
        'password_reset_link_generated' => 'Link reset password generato',
        'password_reset_admin_generate' => 'Generazione link reset da amministratore',
        'password_reset_completed' => 'Reset password completato',
        'user_role_changed' => 'Ruolo utente cambiato',
        'user_status_changed' => 'Stato utente cambiato',
        'admin_log_visualizzato' => 'Log attività visualizzato',
    ];
    return $labels[$action] ?? ucfirst(str_replace('_', ' ', $action));
}
$queryBase = http_build_query(array_filter([
    'q' => $search,
    'azione' => $actionFilter,
    'da' => $dateFrom,
    'a' => $dateTo,
]));
?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Log attività • GEEM Hub</title>
<link rel="stylesheet" href="assets/geem.css?v=20261217e">
<style>
    .log-filters { display:grid; grid-template-columns:2fr 1fr 1fr 1fr auto; gap:10px; align-items:end; }
    .log-table { min-width: 980px; }
    .log-action { font-weight:700; }
    .log-code { color:var(--text-muted); font-size:.78rem; font-family:monospace; }
    .log-pagination { display:flex; gap:10px; align-items:center; justify-content:space-between; margin-top:16px; flex-wrap:wrap; }
    @media (max-width: 900px) { .log-filters { grid-template-columns:1fr 1fr; } }
    @media (max-width: 560px) { .log-filters { grid-template-columns:1fr; } }
</style>
</head>
<body>
<?php include 'nav.php'; ?>
<div class="command-wrapper">
    <div class="page-header-box">
        <div>
            <h1>Log attività</h1>
            <p class="subtitle">Chi ha fatto cosa in GEEM Hub. Visibile solo agli amministratori.</p>
        </div>
    </div>

    <div class="card-panel">
        <form method="GET" class="log-filters">
            <div class="form-group">
                <label for="q">Cerca utente, azione o dettaglio</label>
                <input id="q" name="q" class="form-control" value="<?= log_h($search) ?>">
            </div>
            <div class="form-group">
                <label for="azione">Azione contiene</label>
                <input id="azione" name="azione" class="form-control" value="<?= log_h($actionFilter) ?>" placeholder="es. pma, export, archivia">
            </div>
            <div class="form-group">
                <label for="da">Dal</label>
                <input id="da" name="da" type="date" class="form-control" value="<?= log_h($dateFrom) ?>">
            </div>
            <div class="form-group">
                <label for="a">Al</label>
                <input id="a" name="a" type="date" class="form-control" value="<?= log_h($dateTo) ?>">
            </div>
            <button type="submit" class="btn">Filtra</button>
        </form>
    </div>

    <div class="card-panel">
        <h2>Audit protetto</h2>
        <p class="subtitle">I log non possono essere modificati o eliminati dall’interfaccia. L’esportazione è firmata HMAC e contiene hash a catena dei record.</p>
        <?php if (!empty($_SESSION['audit_verify_result'])): $vr=$_SESSION['audit_verify_result']; unset($_SESSION['audit_verify_result']); ?>
        <p style="font-weight:700;color:<?= !empty($vr['valid']) ? '#15803d' : '#b91c1c' ?>"><?= !empty($vr['valid']) ? 'Verifica riuscita: firma e catena valide ('.number_format((int)($vr['count']??0),0,',','.').' record).' : 'Verifica fallita: '.log_h(implode('; ',$vr['errors']??[])) ?></p>
        <?php endif; ?>
        <form method="POST" action="admin_log_export.php" style="display:inline-block;margin-right:12px"><?= geem_csrf_field() ?><input type="hidden" name="q" value="<?= log_h($search) ?>"><input type="hidden" name="azione" value="<?= log_h($actionFilter) ?>"><input type="hidden" name="da" value="<?= log_h($dateFrom) ?>"><input type="hidden" name="a" value="<?= log_h($dateTo) ?>"><button class="btn" type="submit">Esporta audit firmato</button></form>
        <form method="POST" action="admin_log_verify.php" enctype="multipart/form-data" style="display:inline-flex;gap:8px;align-items:center;flex-wrap:wrap"><?= geem_csrf_field() ?><input type="file" name="audit_file" accept="application/json,.json" required><button class="btn btn-secondary" type="submit">Verifica firma</button></form>
    </div>
    <div class="card-panel">
        <p class="subtitle"><?= number_format($total, 0, ',', '.') ?> registrazioni, pagina <?= $page ?> di <?= $totalPages ?>.</p>
        <table class="table-custom log-table">
            <thead>
                <tr>
                    <th>Data e ora</th>
                    <th>Utente</th>
                    <th>Ruolo</th>
                    <th>Azione</th>
                    <th>Elemento</th>
                    <th>Dettagli</th>
                    <th>IP</th>
                </tr>
            </thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7" class="u-empty-state">Nessuna registrazione con questi filtri.</td></tr>
            <?php else: ?>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td><?= date('d/m/Y H:i:s', strtotime($row['created_at'])) ?></td>
                        <td>
                            <strong><?= log_h(trim(($row['nome'] ?? '') . ' ' . ($row['cognome'] ?? '')) ?: ($row['username'] ?? 'Sistema / non autenticato')) ?></strong>
                            <?php if (!empty($row['username'])): ?><br><small class="u-text-muted"><?= log_h($row['username']) ?></small><?php endif; ?>
                        </td>
                        <td><?= log_h($row['role_name'] ?: '-') ?></td>
                        <td>
                            <span class="log-action"><?= log_h(log_action_label($row['action'])) ?></span><br>
                            <span class="log-code"><?= log_h($row['action']) ?></span>
                        </td>
                        <td><?= log_h($row['entity'] ?: '-') ?><?= $row['entity_id'] !== null && $row['entity_id'] !== '' ? ' #' . log_h($row['entity_id']) : '' ?></td>
                        <td style="white-space:normal; min-width:220px;"><?= log_h($row['details'] ?: '-') ?></td>
                        <td><?= log_h($row['ip_address'] ?: '-') ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
        <div class="log-pagination">
            <?php if ($page > 1): ?>
                <a class="btn btn-secondary" href="admin_log.php?<?= log_h($queryBase) ?>&pagina=<?= $page - 1 ?>">Pagina precedente</a>
            <?php else: ?><span></span><?php endif; ?>
            <span>Pagina <?= $page ?> di <?= $totalPages ?></span>
            <?php if ($page < $totalPages): ?>
                <a class="btn btn-secondary" href="admin_log.php?<?= log_h($queryBase) ?>&pagina=<?= $page + 1 ?>">Pagina successiva</a>
            <?php else: ?><span></span><?php endif; ?>
        </div>
    </div>
</div>
</body>
</html>
