<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
header('Cache-Control: private, no-store, max-age=0');
header('Pragma: no-cache');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
require_once __DIR__ . '/classes/Security.php'; geem_session_start();
require_once __DIR__ . '/classes/User.php';
require_once __DIR__ . '/classes/PasswordReset.php';
$token = trim($_GET['token'] ?? $_POST['token'] ?? '');
$user = PasswordReset::tokenUser($token);
$error = ''; $done = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $p1 = $_POST['password'] ?? ''; $p2 = $_POST['password_confirm'] ?? '';
    if ($p1 !== $p2) $error = 'Le due password non coincidono.';
    else { $error = PasswordReset::consume($token, $p1) ?? ''; $done = $error === ''; if ($done) { $_SESSION = []; } }
    if (!$done) $user = PasswordReset::tokenUser($token);
}
?>
<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>Nuova password • GEEM Hub</title><link rel="stylesheet" href="assets/geem.css">
<style>body{background:#f5f5f7}.wrap{max-width:520px;margin:48px auto;padding:0 16px}.card{background:#fff;border:1px solid #d2d2d7;border-radius:16px;padding:28px}.field{width:100%;padding:12px;border:1px solid #d2d2d7;border-radius:8px;margin:8px 0 16px;box-sizing:border-box}.btn{width:100%;background:#e30613;color:#fff;border:0;border-radius:8px;padding:13px;font-weight:700;cursor:pointer}.err{background:#fef2f2;border:1px solid #fecaca;padding:14px;border-radius:10px}.ok{background:#ecfdf5;border:1px solid #a7f3d0;padding:14px;border-radius:10px}.muted{color:#64748b}</style><link rel="stylesheet" href="assets/design-system.css?v=20261222grafica1">
</head>
<body><main class="wrap"><section class="card"><h1>Scegli una nuova password</h1>
<?php if ($done): ?><p class="ok">Password aggiornata. Accedi con la nuova password. Se hai attivato la 2FA, ti verrà chiesto anche il codice.</p><p><a href="<?= htmlspecialchars(PasswordReset::loginUrlForUser($user)) ?>">Vai al login</a></p>
<?php elseif (!$user): ?><p class="err">Link non valido, scaduto o già utilizzato.</p><p>Chiedi a un amministratore di generare un nuovo link di reset.</p>
<?php else: ?><?php if ($error): ?><p class="err"><?= htmlspecialchars($error) ?></p><?php endif; ?>
<p class="muted">Almeno 12 caratteri, passphrase lunga e unica, diversa dalle ultime 5 password.</p>
<form method="post"><?= geem_csrf_field() ?><input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
<label>Nuova password<input class="field" type="password" name="password" minlength="12" required autocomplete="new-password"></label>
<label>Ripeti password<input class="field" type="password" name="password_confirm" minlength="12" required autocomplete="new-password"></label>
<button class="btn" type="submit">Aggiorna password</button></form><?php endif; ?>
</section></main></body></html>
