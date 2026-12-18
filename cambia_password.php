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

$pdo = DB::pdo();
$message = '';
$error = '';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $oldPassword = $_POST['old_password'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!hash_equals($_SESSION['csrf_token'], $csrfToken)) {
        $error = "Token di sicurezza non valido. Riprova.";
    } elseif ($oldPassword === '' || $newPassword === '' || $confirmPassword === '') {
        $error = "Tutti i campi sono obbligatori.";
    } elseif (strlen($newPassword) < 8) {
        $error = "La nuova password deve essere lunga almeno 8 caratteri.";
    } elseif ($newPassword !== $confirmPassword) {
        $error = "La nuova password e la conferma non coincidono.";
    } else {
        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$_SESSION['user_id']]);
        $user = $stmt->fetch();

        if ($user && password_verify($oldPassword, $user['password'])) {
            $hashedNewPassword = password_hash($newPassword, PASSWORD_DEFAULT);
            $updateStmt = $pdo->prepare("UPDATE users SET password = ? WHERE id = ?");
            $updateStmt->execute([$hashedNewPassword, $_SESSION['user_id']]);
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            $message = "Password modificata con successo!";
        } else {
            $error = "La vecchia password inserita non è corretta.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="it">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Modifica Password • GEEM Hub</title>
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
            max-width: 600px; 
            margin: 40px auto; 
            padding: 0 20px;
        }

        

        

        

        .form-box { 
            background: var(--card-bg); 
            padding: 30px; 
            border-radius: 16px; 
            box-shadow: 0 4px 20px rgba(0,0,0,0.03); 
            border: 1px solid var(--border-color);
        }

        .form-group { 
            margin-bottom: 20px; 
        }

        

        .form-control { 
            width: 100%; 
            padding: 12px; 
            border: 1px solid var(--border-color); 
            border-radius: 8px; 
            font-size: 0.95rem; 
            background: #fafafa;
            transition: all 0.2s;
            font-family: inherit;
        }

        

        .btn { 
            background: var(--geem-red); 
            color: white; 
            border: 0; 
            padding: 12px 20px; 
            border-radius: 8px; 
            font-weight: 600; 
            cursor: pointer; 
            width: 100%; 
            font-size: 0.95rem;
            transition: background 0.2s; 
        }

        

        .msg { 
            background: #f0fdf4; 
            color: #166534; 
            padding: 14px 18px; 
            border-radius: 10px; 
            margin-bottom: 25px; 
            border: 1px solid #bbf7d0; 
            font-weight: 500;
            font-size: 0.95rem;
        }

        .err { 
            background: #fef2f2; 
            color: #991b1b; 
            padding: 14px 18px; 
            border-radius: 10px; 
            margin-bottom: 25px; 
            border: 1px solid #fecaca; 
            font-weight: 500;
            font-size: 0.95rem;
        }
    </style>
</head>
<body>
    <?php include 'nav.php'; ?>

    <div class="command-wrapper">
        <div class="page-header-box">
            <h1>Modifica Password</h1>
            <p class="subtitle">Aggiorna le credenziali di accesso al tuo account personale.</p>
        </div>

        <?php if ($message !== ''): ?>
            <div class="msg"><?= htmlspecialchars($message) ?></div>
        <?php endif; ?>

        <?php if ($error !== ''): ?>
            <div class="err"><?= htmlspecialchars($error) ?></div>
        <?php endif; ?>

        <div class="form-box">
            <form method="POST" action="cambia_password.php">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token']) ?>">
                <div class="form-group">
                    <label>Vecchia Password</label>
                    <input type="password" name="old_password" class="form-control" required>
                </div>
                <div class="form-group">
                    <label>Nuova Password (minimo 8 caratteri)</label>
                    <input type="password" name="new_password" class="form-control" required minlength="8">
                </div>
                <div class="form-group">
                    <label>Conferma Nuova Password</label>
                    <input type="password" name="confirm_password" class="form-control" required minlength="8">
                </div>
                <button type="submit" class="btn">Aggiorna Password</button>
            </form>
        </div>
    </div>
</body>
</html>