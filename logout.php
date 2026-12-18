<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/classes/Security.php';
geem_session_start();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: dashboard.php');
    exit;
}
require_once __DIR__ . '/classes/User.php';
User::audit('logout', 'user', $_SESSION['user_id'] ?? null);
$comitatoId = $_SESSION['comitato_id'] ?? null;
$isGeneralAdmin = $_SESSION['is_general_admin'] ?? false;
session_unset();
session_destroy();

if ($comitatoId !== null) {
    header('Location: login.php?comitato=' . urlencode((string)$comitatoId) . '&logout=1');
} elseif ($isGeneralAdmin) {
    header('Location: login.php?comitato=admin_generale&logout=1');
} else {
    header('Location: login.php?logout=1');
}
exit;
