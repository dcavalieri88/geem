<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/PasswordPolicy.php';

/**
 * Reset password manuale.
 *
 * Solo un amministratore autenticato puo generare il link da Gestione
 * Utenti e consegnarlo all'utente con un canale sicuro. Non esiste una
 * pagina pubblica di richiesta e non viene inviata alcuna email.
 */
class PasswordReset {
    public const APP_NAME = 'GEEM Hub';
    public const TOKEN_MINUTES = 30;

    public static function ensureSchema(): void {
        PasswordPolicy::ensureSchema();
        $pdo = DB::pdo();
        $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'session_version'");
        if (!$col->fetch()) {
            $pdo->exec("ALTER TABLE users ADD COLUMN session_version INT NOT NULL DEFAULT 1");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            requested_ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_password_reset_token (token_hash),
            INDEX idx_password_reset_user (user_id, used_at, expires_at),
            INDEX idx_password_reset_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            identifier_hash CHAR(64) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_password_reset_attempt_id (identifier_hash, created_at),
            INDEX idx_password_reset_attempt_ip (ip_address, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    private static function ip(): string {
        return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    }

    private static function audit(string $action, $entityId, string $details = ''): void {
        if (class_exists('User')) {
            User::audit($action, 'user', $entityId, $details);
        }
    }

    private static function rateLimited(string $identifier, int $userId): bool {
        $pdo = DB::pdo();
        $hash = hash('sha256', strtolower(trim($identifier)));

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM password_reset_attempts
             WHERE identifier_hash = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $stmt->execute([$hash]);
        if ((int)$stmt->fetchColumn() >= 3) return true;

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM password_reset_attempts
             WHERE ip_address = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $stmt->execute([self::ip()]);
        if ((int)$stmt->fetchColumn() >= 10) return true;

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM password_reset_tokens
             WHERE user_id = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 1 HOUR)"
        );
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn() >= 3;
    }

    private static function recordAttempt(string $identifier): void {
        DB::pdo()->prepare(
            "INSERT INTO password_reset_attempts (identifier_hash, ip_address) VALUES (?, ?)"
        )->execute([hash('sha256', strtolower(trim($identifier))), self::ip()]);
        DB::pdo()->exec(
            "DELETE FROM password_reset_attempts WHERE created_at < DATE_SUB(NOW(), INTERVAL 2 DAY)"
        );
    }

    private static function publicBaseUrl(): string {
        $configured = trim((string)(getenv('GEEM_PUBLIC_BASE_URL') ?: ''));
        if ($configured !== '') {
            $parts = parse_url($configured);
            if (is_array($parts)
                && in_array(strtolower((string)($parts['scheme'] ?? '')), ['https', 'http'], true)
                && !empty($parts['host'])
                && empty($parts['user'])
                && empty($parts['pass'])
                && empty($parts['query'])
                && empty($parts['fragment'])) {
                return rtrim($configured, '/');
            }
        }

        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
        $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', (string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
        $scriptDir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')));
        if ($scriptDir === '.' || $scriptDir === '/') $scriptDir = '';
        return ($https ? 'https' : 'http') . '://' . $host . rtrim($scriptDir, '/');
    }

    private static function resetUrl(string $token): string {
        return self::publicBaseUrl() . '/reset_password.php?token=' . urlencode($token);
    }

    /**
     * Genera un link per un utente attivo. L'autorizzazione dell'admin e il
     * controllo del Comitato di appartenenza avvengono in admin_users.php.
     */
    public static function generateActivationForUserId(int $userId): array { return self::generateForUserId($userId,'activation',7*24*60); }
    public static function generateForUserId(int $userId, string $source = 'admin_manual', int $minutes = self::TOKEN_MINUTES): array {
        self::ensureSchema();
        $stmt = DB::pdo()->prepare("SELECT * FROM users WHERE id = ? AND active = 1");
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) return ['ok' => false, 'reason' => 'no_match'];

        if (self::rateLimited((string)$user['username'], $userId)) {
            self::audit('password_reset_rate_limited', $userId, 'source=' . $source);
            return ['ok' => false, 'reason' => 'rate_limited'];
        }
        self::recordAttempt((string)$user['username']);

        $token = bin2hex(random_bytes(32));
        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                "UPDATE password_reset_tokens SET used_at = NOW()
                 WHERE user_id = ? AND used_at IS NULL"
            )->execute([$userId]);
            $pdo->prepare(
                "INSERT INTO password_reset_tokens
                    (user_id, token_hash, expires_at, requested_ip)
                 VALUES (?, ?, DATE_ADD(NOW(), INTERVAL " . max(5,$minutes) . " MINUTE), ?)"
            )->execute([$userId, hash('sha256', $token), self::ip()]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        self::audit(
            'password_reset_link_generated',
            $userId,
            'source=' . $source . '; expires_minutes=' . $minutes
        );
        return [
            'ok' => true,
            'reason' => 'generated',
            'url' => self::resetUrl($token),
            'expires_minutes' => $minutes,
            'expires_days' => intdiv($minutes,1440),
            'username' => (string)$user['username'],
        ];
    }

    public static function tokenUser(string $token): ?array {
        self::ensureSchema();
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
        $stmt = DB::pdo()->prepare(
            "SELECT u.*, t.id AS reset_token_id, t.expires_at AS reset_expires_at
             FROM password_reset_tokens t
             JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.used_at IS NULL
               AND t.expires_at > NOW() AND u.active = 1
             LIMIT 1"
        );
        $stmt->execute([hash('sha256', $token)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function consume(string $token, string $newPassword): ?string {
        self::ensureSchema();
        $user = self::tokenUser($token);
        if (!$user) {
            return 'Link non valido, scaduto o gia utilizzato. Richiedi un nuovo reset.';
        }
        $error = PasswordPolicy::validate($newPassword, (string)$user['username']);
        if ($error !== null) return $error;
        if (PasswordPolicy::isReused((int)$user['id'], $newPassword)) {
            return 'Password gia utilizzata di recente: scegli una password nuova.';
        }

        $pdo = DB::pdo();
        $pdo->beginTransaction();
        try {
            $stmt = $pdo->prepare(
                "SELECT t.id, t.user_id, u.password, u.username
                 FROM password_reset_tokens t
                 JOIN users u ON u.id = t.user_id
                 WHERE t.token_hash = ? AND t.used_at IS NULL
                   AND t.expires_at > NOW() AND u.active = 1
                 FOR UPDATE"
            );
            $stmt->execute([hash('sha256', $token)]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $pdo->rollBack();
                return 'Link non valido, scaduto o gia utilizzato. Richiedi un nuovo reset.';
            }

            $userId = (int)$row['user_id'];
            $pdo->prepare(
                "INSERT INTO user_password_history (user_id, password_hash) VALUES (?, ?)"
            )->execute([$userId, $row['password']]);
            $pdo->prepare(
                "UPDATE users
                 SET password = ?, must_change_password = 0,
                     password_changed_at = NOW(),
                     session_version = session_version + 1
                 WHERE id = ?"
            )->execute([password_hash($newPassword, PASSWORD_DEFAULT), $userId]);
            $pdo->prepare(
                "DELETE FROM user_password_history
                 WHERE user_id = ? AND id NOT IN (
                    SELECT id FROM (
                        SELECT id FROM user_password_history
                        WHERE user_id = ?
                        ORDER BY created_at DESC, id DESC
                        LIMIT 10
                    ) x
                 )"
            )->execute([$userId, $userId]);
            $pdo->prepare(
                "UPDATE password_reset_tokens SET used_at = NOW()
                 WHERE user_id = ? AND used_at IS NULL"
            )->execute([$userId]);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log(self::APP_NAME . ' reset password non riuscito: ' . $e->getMessage());
            return 'Reset non riuscito. Riprova o contatta un amministratore.';
        }

        self::audit('password_reset_completed', $user['id']);
        return null;
    }

    public static function loginUrlForUser(?array $user): string {
        $context = empty($user['comitato_id'])
            ? 'admin_generale'
            : (string)(int)$user['comitato_id'];
        return 'login.php?comitato=' . urlencode($context);
    }
}
