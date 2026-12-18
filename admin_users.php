<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/Tenant.php';

if (!isset($_SESSION['user_id']) || !User::isAdmin()) {
    header('Location: dashboard.php');
    exit;
}

$pdo = DB::pdo();
$message = '';
$isGeneralAdmin = User::isGeneralAdmin();
$activeComitatoId = User::getComitatoId();
$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll();
$roleLabels = [
    'Administrator' => 'Amministratore',
    'DisasterManager' => 'Responsabile emergenze',
    'Operator' => 'Operatore',
    'Volunteer' => 'Sola lettura',
    'Viewer' => 'Sola lettura',
];
$defaultRoleId = 0;
foreach (['Viewer', 'Volunteer', 'Operator', 'DisasterManager', 'Administrator'] as $preferredRole) {
    foreach ($roles as $r) {
        if (strcasecmp($r['name'], $preferredRole) === 0) {
            $defaultRoleId = (int)$r['id'];
            break 2;
        }
    }
}
if ($defaultRoleId === 0 && !empty($roles)) {
    $defaultRoleId = (int)$roles[count($roles) - 1]['id'];
}
$validRoleIds = array_map(static fn($r) => (int)$r['id'], $roles);

// Filter for General Admin
$filterComitato = $isGeneralAdmin ? ($_GET['filter_comitato'] ?? '') : (string)$activeComitatoId;

// CREATE USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'create') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $nome = trim($_POST['nome'] ?? '');
    $cognome = trim($_POST['cognome'] ?? '');
    $email = trim($_POST['email'] ?? '');
    $role_id = (int)($_POST['role_id'] ?? $defaultRoleId);
    if (!in_array($role_id, $validRoleIds, true)) {
        $role_id = $defaultRoleId;
    }

    // Comitato assignment
    if ($isGeneralAdmin) {
        $assignedComitato = $_POST['assigned_comitato_id'] ?? '';
        $userComitatoId = ($assignedComitato === '' || $assignedComitato === 'null') ? null : (int)$assignedComitato;
    } else {
        $userComitatoId = $activeComitatoId;
    }

    if (strlen($password) < 8) {
        $message = "La password iniziale deve contenere almeno 8 caratteri.";
    } elseif ($username !== '' && $nome !== '' && $cognome !== '') {
        $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
        try {
            $stmt = $pdo->prepare("INSERT INTO users (username, password, nome, cognome, email, role_id, active, comitato_id) VALUES (?, ?, ?, ?, ?, ?, 1, ?)");
            $stmt->execute([$username, $hashedPassword, $nome, $cognome, $email, $role_id, $userComitatoId]);
            $message = "Utente creato con successo per il comitato selezionato!";
            User::audit('user_created', 'user', $pdo->lastInsertId(), $username . ' comitato_id=' . ($userComitatoId ?? 'generale'));
        } catch (\PDOException $e) {
            $message = "Errore: Username già esistente in questo comitato o dati non validi.";
        }
    } else {
        $message = "Compila tutti i campi obbligatori.";
    }
}

// Helper to verify committee access for target user
$checkUserAccess = function(int $targetUserId) use ($pdo, $isGeneralAdmin, $activeComitatoId): ?array {
    $stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
    $stmt->execute([$targetUserId]);
    $u = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$u) return null;

    if (!$isGeneralAdmin) {
        // Committee admin can only manage users within their active committee
        if ($u['comitato_id'] === null || (int)$u['comitato_id'] !== (int)$activeComitatoId) {
            return null;
        }
    }
    return $u;
};

// CHANGE PASSWORD
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'change_password') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $newPassword = $_POST['new_password'] ?? '';

    $targetUser = $checkUserAccess($userId);
    if ($targetUser && strlen($newPassword) >= 8) {
        $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
        $stmt->execute([$hashedPassword, $userId]);
        $message = "Password aggiornata con successo per l'utente " . htmlspecialchars($targetUser['username']) . ".";
        User::audit('user_password_reset', 'user', $userId);
    } else {
        $message = "Errore: utente non trovato, permessi non autorizzati o password inferiore a 8 caratteri.";
    }
}

// UPDATE ROLE
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'update_role') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $newRoleId = (int)($_POST['role_id'] ?? 0);

    $targetUser = $checkUserAccess($userId);
    if ($targetUser && in_array($newRoleId, $validRoleIds, true)) {
        if ($targetUser['id'] === 1 && $newRoleId != 1) {
            $message = "Errore di sicurezza: Non puoi rimuovere i privilegi di amministratore dall'utenza principale GEEM.";
        } else {
            $stmt = $pdo->prepare("UPDATE users SET role_id = ? WHERE id = ?");
            $stmt->execute([$newRoleId, $userId]);
            $message = "Ruolo dell'operatore aggiornato con successo.";
            User::audit('user_role_changed', 'user', $userId, 'role_id=' . $newRoleId);
        }
    } else {
        $message = "Errore durante l'aggiornamento del ruolo.";
    }
}

// TOGGLE STATUS
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
    $userId = (int)($_POST['user_id'] ?? 0);
    $currentStatus = (int)($_POST['current_status'] ?? 1);
    $newStatus = $currentStatus ? 0 : 1;

    $targetUser = $checkUserAccess($userId);
    if ($targetUser) {
        if ($targetUser['id'] === 1) {
            $message = "Errore di sicurezza: L'utenza amministrativa principale non può essere disattivata.";
        } else if ($userId === (int)$_SESSION['user_id']) {
            $message = "Non puoi disattivare il tuo stesso account Administrator in sessione.";
        } else {
            $stmt = $pdo->prepare("UPDATE users SET active = ? WHERE id = ?");
            $stmt->execute([$newStatus, $userId]);
            $message = "Stato dell'utenza aggiornato con successo.";
            User::audit('user_status_changed', 'user', $userId, 'active=' . $newStatus);
        }
    } else {
        $message = "Errore: Utente non trovato o permessi non autorizzati.";
    }
}

// DELETE USER
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'delete_user') {
    $message = "Gli utenti non vengono eliminati: usa Disattiva, così lo storico resta integro.";
}

// Query users list with isolation
$comitatiList = Tenant::getAll();

if ($isGeneralAdmin) {
    if ($filterComitato !== '' && $filterComitato !== 'all') {
        $stmtUsers = $pdo->prepare("
            SELECT u.*, r.name as role_name, c.nome as comitato_nome 
            FROM users u 
            JOIN roles r ON u.role_id = r.id 
            LEFT JOIN comitati c ON u.comitato_id = c.id 
            WHERE u.comitato_id = ? 
            ORDER BY u.id ASC
        ");
        $stmtUsers->execute([(int)$filterComitato]);
    } else {
        $stmtUsers = $pdo->query("
            SELECT u.*, r.name as role_name, c.nome as comitato_nome 
            FROM users u 
            JOIN roles r ON u.role_id = r.id 
            LEFT JOIN comitati c ON u.comitato_id = c.id 
            ORDER BY u.id ASC
        ");
    }
} else {
    // Committee Administrator only sees users of their committee
    $stmtUsers = $pdo->prepare("
        SELECT u.*, r.name as role_name, c.nome as comitato_nome 
        FROM users u 
        JOIN roles r ON u.role_id = r.id 
        LEFT JOIN comitati c ON u.comitato_id = c.id 
        WHERE u.comitato_id = ? 
        ORDER BY u.id ASC
    ");
    $stmtUsers->execute([(int)$activeComitatoId]);
}
$users = $stmtUsers->fetchAll(PDO::FETCH_ASSOC);

$roles = $pdo->query("SELECT * FROM roles ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Gestione Utenti • GEEM Hub</title>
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

        

        

        

        

        

        

        

        .table-custom { 
            width: 100%; 
            border-collapse: collapse; 
            min-width: 950px;
        }

        .table-custom th, .table-custom td { 
            padding: 12px 10px; 
            text-align: left; 
            border-bottom: 1px solid #eaeaea; 
            font-size: 0.86rem; 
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

        .badge-active { 
            background: #dcfce7; 
            color: #166534; 
            padding: 4px 10px; 
            border-radius: 20px; 
            font-size: 0.72rem; 
            font-weight: 600; 
            display: inline-block;
        }

        .badge-inactive { 
            background: #fee2e2; 
            color: #991b1b; 
            padding: 4px 10px; 
            border-radius: 20px; 
            font-size: 0.72rem; 
            font-weight: 600; 
            display: inline-block;
        }

        .badge-comitato {
            background: #f0f7ff;
            color: #0071e3;
            padding: 3px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
            font-weight: 600;
        }

        .form-box { 
            background: var(--card-bg); 
            padding: 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            border: 1px solid var(--border-color);
        }

        .form-box h3 {
            font-size: 1.15rem;
            font-weight: 700;
            margin-bottom: 20px;
            color: var(--text-main);
        }

        .form-grid { 
            display: grid; 
            grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); 
            gap: 18px; 
            margin-bottom: 20px; 
        }

        

        .form-control { 
            width: 100%; 
            padding: 9px 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 8px; 
            font-size: 0.92rem; 
            background: #fafafa;
            transition: all 0.2s;
            font-family: inherit;
        }

        

        .btn { 
            background: var(--geem-red); 
            color: white; 
            border: 0; 
            padding: 10px 18px; 
            border-radius: 8px; 
            font-weight: 600; 
            cursor: pointer; 
            transition: background 0.2s; 
            font-size: 0.9rem;
        }

        

        .btn-sm { padding: 5px 9px; font-size: 0.76rem; border-radius: 6px; white-space: nowrap; font-weight: 600; }
        .btn-warning { background: #d97706; color: white; border: none; cursor: pointer; }
        .btn-warning:hover { background: #b45309; }
        .btn-secondary { background: #4b5563; color: white; border: none; cursor: pointer; }
        
        .btn-danger { background: #dc2626; color: white; border: none; cursor: pointer; }
        .btn-danger:hover { background: #b91c1c; }

        

        .action-cell { display: flex; gap: 6px; align-items: center; flex-wrap: nowrap; }

        @media (max-width: 768px) {
            .command-wrapper { padding: 0 12px; margin: 15px auto; }
            .page-header-box { padding: 18px 20px; border-radius: 16px; }
            .card-panel, .form-box { padding: 15px; border-radius: 14px; }
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <div>
                <h1>Gestione Utenti <?= $isGeneralAdmin ? '(Generale)' : '• ' . htmlspecialchars(Tenant::getCurrentName()) ?></h1>
                <p class="subtitle">Amministrazione degli operatori, ruoli e password per il comitato attivo.</p>
            </div>

            <?php if ($isGeneralAdmin): ?>
                <form method="get" style="display: flex; gap: 8px; align-items: center;">
                    <label style="font-size: 0.85rem; font-weight: 600;">Filtra per Comitato:</label>
                    <input type="search" id="filter_comitato_search" placeholder="Scrivi una parte del nome..." aria-label="Cerca Comitato scrivendo anche solo una parte del nome" class="form-control" style="width:220px" data-comitato-target="filter_comitato"><select id="filter_comitato" name="filter_comitato" class="form-control" style="width: 220px;" onchange="this.form.submit()">
                        <option value="all" <?= ($filterComitato === 'all' || $filterComitato === '') ? 'selected' : '' ?>>Tutti i Comitati</option>
                        <?php foreach ($comitatiList as $c): ?>
                            <option value="<?= (int)$c['id'] ?>" <?= ((string)$filterComitato === (string)$c['id']) ? 'selected' : '' ?>>
                                <?= htmlspecialchars($c['nome']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </form>
            <?php endif; ?>
        </div>

        <?php if ($message !== ''): ?>
            <div class="msg"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <div class="card-panel">
            <table class="table-custom">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Username</th>
                        <th>Nome e Cognome</th>
                        <th>Comitato</th>
                        <th>Email</th>
                        <th>Ruolo</th>
                        <th>Stato</th>
                        <th>Azioni Amministrative</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($users)): ?>
                        <tr><td colspan="8" style="text-align:center; padding: 20px; color: var(--text-muted);">Nessun utente trovato per questo comitato.</td></tr>
                    <?php else: ?>
                        <?php foreach ($users as $u): ?>
                        <tr>
                            <td>#<?= $u['id'] ?></td>
                            <td><strong><?= htmlspecialchars($u['username']) ?></strong></td>
                            <td><?= htmlspecialchars($u['nome'] . ' ' . $u['cognome']) ?></td>
                            <td>
                                <span class="badge-comitato">
                                    <?= htmlspecialchars($u['comitato_nome'] ?? 'Amministrazione Generale') ?>
                                </span>
                            </td>
                            <td><?= htmlspecialchars($u['email'] ?: '—') ?></td>
                            <td>
                                <form method="POST" style="display:inline-flex; gap:5px; align-items:center; margin:0;">
                                    <?= geem_csrf_field() ?>
                                    <input type="hidden" name="action" value="update_role">
                                    <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                    <select name="role_id" class="form-control" style="width: 125px; padding: 4px 6px; font-size: 0.82rem;" onchange="this.form.submit()">
                                        <?php foreach ($roles as $r): ?>
                                            <option value="<?= $r['id'] ?>" <?= $u['role_id'] == $r['id'] ? 'selected' : '' ?>><?= htmlspecialchars($roleLabels[$r['name']] ?? $r['name']) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </form>
                            </td>
                            <td>
                                <span class="<?= $u['active'] ? 'badge-active' : 'badge-inactive' ?>">
                                    <?= $u['active'] ? 'Attivo' : 'Disattivato' ?>
                                </span>
                            </td>
                            <td>
                                <div class="action-cell">
                                    <form method="POST" style="display:inline-flex; gap:4px; margin:0;" onsubmit="return confirm('Vuoi davvero reimpostare la password per <?= htmlspecialchars($u['username'], ENT_QUOTES, 'UTF-8') ?>?');">
                                        <?= geem_csrf_field() ?>
                                        <input type="hidden" name="action" value="change_password">
                                        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                        <input type="password" name="new_password" placeholder="Nuova pass" class="form-control" style="width: 105px; padding: 4px 6px; font-size: 0.8rem;" minlength="8" autocomplete="new-password" required>
                                        <button type="submit" class="btn-sm btn-warning">Cambia</button>
                                    </form>

                                    <?php if ($u['id'] != 1): ?>
                                    <form method="POST" style="display:inline; margin:0;">
                                        <?= geem_csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
                                        <input type="hidden" name="current_status" value="<?= $u['active'] ?>">
                                        <button type="submit" class="btn-sm <?= $u['active'] ? 'btn-secondary' : 'btn' ?>" onclick="return confirm('Confermi il cambio di stato per questo utente?');">
                                            <?= $u['active'] ? 'Disattiva' : 'Attiva' ?>
                                        </button>
                                    </form>
                                    <?php else: ?>
                                    <span style="font-size: 0.78rem; color: var(--text-muted); font-weight: 600; padding: 4px;">Super Admin</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="form-box">
            <h3>Crea Nuovo Utente Operativo</h3>
            <form method="POST">
<?= geem_csrf_field() ?>
                <input type="hidden" name="action" value="create">
                <div class="form-grid">
                    <?php if ($isGeneralAdmin): ?>
                    <div class="form-group">
                        <label>Comitato di Appartenenza</label>
                        <input type="search" id="assigned_comitato_search" placeholder="Scrivi anche solo una parte del nome..." aria-label="Cerca Comitato scrivendo anche solo una parte del nome" class="form-control" data-comitato-target="assigned_comitato_id"><select id="assigned_comitato_id" name="assigned_comitato_id" class="form-control">
                            <option value="null">-- Amministrazione Generale --</option>
                            <?php foreach ($comitatiList as $c): ?>
                                <option value="<?= (int)$c['id'] ?>" <?= ((int)$c['id'] === $activeComitatoId) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($c['nome']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endif; ?>

                    <div class="form-group">
                        <label>Username</label>
                        <input type="text" name="username" class="form-control" required placeholder="Es. mario.rossi">
                    </div>
                    <div class="form-group">
                        <label>Password Iniziale</label>
                        <input type="password" name="password" class="form-control" minlength="8" autocomplete="new-password" required>
                    </div>
                    <div class="form-group">
                        <label>Nome</label>
                        <input type="text" name="nome" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Cognome</label>
                        <input type="text" name="cognome" class="form-control" required>
                    </div>
                    <div class="form-group">
                        <label>Email</label>
                        <input type="email" name="email" class="form-control" placeholder="operatore@example.org">
                    </div>
                    <div class="form-group">
                        <label>Ruolo di Accesso</label>
                        <select name="role_id" class="form-control">
                            <?php foreach ($roles as $r): ?>
                                <option value="<?= $r['id'] ?>" <?= (int)$r['id'] === $defaultRoleId ? 'selected' : '' ?>><?= htmlspecialchars($roleLabels[$r['name']] ?? $r['name']) ?><?= !empty($r['description']) ? ' - ' . htmlspecialchars($r['description']) : '' ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <button type="submit" class="btn">Registra Nuovo Utente nel Comitato</button>
            </form>
        </div>
    </div>
<script src="assets/comitato-autocomplete.js?v=20261218autocomplete1" defer></script>
</body>
</html>
