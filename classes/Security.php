<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
/**
 * Bootstrap di sicurezza GEEM.
 *
 * Centralizza avvio sessione, cookie sicuri, timeout, header di sicurezza
 * e protezione CSRF per le richieste POST.
 */

function geem_is_https(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
}

function geem_security_headers(): void {
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('X-Frame-Options: SAMEORIGIN');
    header('Permissions-Policy: camera=(self), microphone=(), geolocation=(self)');
    header('Cross-Origin-Opener-Policy: same-origin');
    // Report-Only in questa fase: raccoglie violazioni senza bloccare
    // script e stili inline ancora presenti in molte pagine.
    header("Content-Security-Policy-Report-Only: default-src 'self'; script-src 'self' 'unsafe-inline' https://unpkg.com https://cdn.jsdelivr.net; style-src 'self' 'unsafe-inline' https://unpkg.com https://cdn.jsdelivr.net; img-src 'self' data: https:; connect-src 'self' https:; frame-src https:; media-src 'self' https: blob:; worker-src 'self' blob:; manifest-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'");
}

function geem_csrf_token(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function geem_csrf_field(): string {
    return '<input type="hidden" name="csrf_token" value="'
        . htmlspecialchars(geem_csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function geem_csrf_is_valid(): bool {
    $sent = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    return is_string($sent)
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $sent);
}

function geem_csrf_verify_or_fail(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        return;
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    // invia_stato.php e' chiamato dalla squadra con token missione e sessione PIN,
    // non con la sessione utente GEEM. Resta protetto da token, PIN e scadenza link.
    if ($script === 'invia_stato.php') {
        return;
    }
    if (geem_csrf_is_valid()) {
        return;
    }
    if ($script === 'login.php') {
        header('Location: login.php?csrf=1', true, 303);
        exit;
    }
    http_response_code(403);
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if ($script === 'accetta_allerta.php'
        || stripos($accept, 'application/json') !== false
        || stripos($contentType, 'application/json') !== false) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => 'Token di sicurezza non valido. Ricarica la pagina e riprova.']);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>GEEM</title></head><body style="font-family:system-ui,sans-serif;padding:24px;">';
        echo '<h1>Richiesta non valida</h1><p>Il token di sicurezza e\' scaduto o non valido. ';
        echo '<a href="dashboard.php">Torna alla dashboard</a> e riprova.</p></body></html>';
    }
    exit;
}

function geem_session_start(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => geem_is_https(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }

    geem_security_headers();
    geem_csrf_token();

    // Timeout solo per sessioni utente GEEM. La sessione PIN del tracker
    // resta governata dalla scadenza del link missione.
    if (!empty($_SESSION['user_id'])) {
        $now = time();
        $role = strtolower(trim((string)($_SESSION['role'] ?? '')));
        $isAdminSession = in_array($role, ['administrator', 'admin', 'amministratore'], true) || !empty($_SESSION['is_general_admin']);
        $idleLimit = $isAdminSession ? 30 * 60 : 12 * 60 * 60;
        $absoluteLimit = $isAdminSession ? 8 * 60 * 60 : 24 * 60 * 60;
        $lastActivity = (int)($_SESSION['last_activity'] ?? $now);
        $loginTime = (int)($_SESSION['login_time'] ?? $now);
        if (($now - $lastActivity) > $idleLimit || ($now - $loginTime) > $absoluteLimit) {
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', $now - 42000, $params['path'], $params['domain'] ?? '', !empty($params['secure']), !empty($params['httponly']));
            }
            session_destroy();
            $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
            if ($script === 'accetta_allerta.php') {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['success' => false, 'message' => 'Sessione scaduta']);
            } elseif ($script !== 'login.php') {
                header('Location: login.php?timeout=1');
            }
            exit;
        }
        $_SESSION['last_activity'] = $now;
        if (empty($_SESSION['login_time'])) {
            $_SESSION['login_time'] = $now;
        }
        $_SESSION['session_is_admin'] = $isAdminSession;
        $_SESSION['session_idle_expires_at'] = $now + $idleLimit;
        $_SESSION['session_absolute_expires_at'] = (int)$_SESSION['login_time'] + $absoluteLimit;
    }

    if (!empty($_SESSION['user_id'])) {
        try {
            require_once __DIR__ . '/../config/database.php';
            $col = DB::pdo()->query("SHOW COLUMNS FROM users LIKE 'session_version'");
            if ($col && $col->fetch()) {
                $stmt = DB::pdo()->prepare('SELECT session_version, active FROM users WHERE id = ?');
                $stmt->execute([(int)$_SESSION['user_id']]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if (!$row || empty($row['active']) || !isset($_SESSION['session_version']) || (int)$_SESSION['session_version'] !== (int)$row['session_version']) {
                    $_SESSION = [];
                    if (ini_get('session.use_cookies')) {
                        $params = session_get_cookie_params();
                        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', !empty($params['secure']), !empty($params['httponly']));
                    }
                    session_destroy();
                    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
                    if (!in_array($script, ['login.php','password_dimenticata.php','reset_password.php'], true)) {
                        header('Location: login.php?timeout=1'); exit;
                    }
                    session_start();
                    geem_csrf_token();
                }
            }
        } catch (Throwable $e) {
            error_log('GEEM verifica versione sessione non riuscita: ' . $e->getMessage());
        }
    }
    if (!empty($_SESSION['user_id']) && !empty($_SESSION['must_change_password'])) {
        $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if (!in_array($script, ['cambia_password.php','logout.php','login.php'], true)) { header('Location: cambia_password.php'); exit; }
    }
    geem_csrf_verify_or_fail();
    geem_audit_post_request();
}

function geem_audit_post_request(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST' || empty($_SESSION['user_id'])) {
        return;
    }
    $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
    // Login, magazzino, utenti e rendicontazione hanno audit esplicito dettagliato.
    if ($script === 'login.php' || $script === 'admin_users.php' || $script === 'admin_richieste.php' || $script === 'richiesta_attivazione.php' || $script === 'rendicontazione.php'
        || strpos($script, 'magazzino') === 0
        || $script === 'invia_stato.php' || $script === 'accetta_allerta.php') {
        return;
    }
    $page = preg_replace('/\.php$/', '', $script);
    $postAction = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($_POST['action'] ?? 'invio'));
    $entityId = $_POST['id'] ?? ($_POST['event_id'] ?? ($_POST['paziente_id'] ?? null));
    register_shutdown_function(static function () use ($page, $postAction, $entityId) {
        if (class_exists('User')) {
            User::audit($page . '_' . ($postAction ?: 'invio'), $page, $entityId);
        }
    });
}
