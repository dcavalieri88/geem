<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/../config/database.php';
class Totp {
    public const PENDING_MINUTES = 5;
    public const APP_NAME = 'GEEM Hub';
    private static function keyPath(): string { $dir = getenv('GEEM_PRIVATE_DIR'); return ($dir ? rtrim($dir, '/') : dirname(__DIR__, 3) . '/geem-hub-private') . '/totp.key'; }
    private static function key(): string {
        $path = self::keyPath(); $dir = dirname($path);
        if (!is_dir($dir)) { @mkdir($dir, 0700, true); }
        if (!is_file($path)) {
            $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
            file_put_contents($tmp, base64_encode(random_bytes(32)), LOCK_EX); @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) { @unlink($tmp); }
        }
        $raw = base64_decode(trim((string)@file_get_contents($path)), true);
        if ($raw === false || strlen($raw) !== 32) throw new RuntimeException('Chiave TOTP non disponibile');
        return $raw;
    }
    public static function ensureSchema(): void {
        $pdo = DB::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_totp (
            user_id INT NOT NULL PRIMARY KEY,
            secret_enc TEXT NOT NULL,
            enabled TINYINT(1) NOT NULL DEFAULT 0,
            last_counter BIGINT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            enabled_at DATETIME NULL,
            expires_at DATETIME NULL,
            INDEX idx_user_totp_enabled (enabled)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $pdo->exec("CREATE TABLE IF NOT EXISTS user_totp_recovery (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            code_hash CHAR(64) NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_totp_recovery (user_id, code_hash),
            INDEX idx_totp_recovery_user (user_id, used_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }
    private static function encrypt(string $plain): string {
        $key = self::key();
        if (function_exists('sodium_crypto_secretbox')) {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            return 's1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key));
        }
        $iv = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) throw new RuntimeException('Cifratura TOTP non riuscita');
        return 'g1:' . base64_encode($iv . $tag . $cipher);
    }
    private static function decrypt(string $stored): ?string {
        try { $key = self::key(); } catch (Throwable $e) { return null; }
        if (str_starts_with($stored, 's1:')) {
            $raw = base64_decode(substr($stored, 3), true);
            if ($raw === false || !function_exists('sodium_crypto_secretbox_open')) return null;
            $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $plain = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $nonce, $key);
            return $plain === false ? null : $plain;
        }
        if (str_starts_with($stored, 'g1:')) {
            $raw = base64_decode(substr($stored, 3), true); if ($raw === false) return null;
            $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw,0,12), substr($raw,12,16));
            return $plain === false ? null : $plain;
        }
        return null;
    }
    public static function base32Encode(string $data): string {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = 0; $value = 0; $out = '';
        foreach (str_split($data) as $char) { $value = ($value << 8) | ord($char); $bits += 8;
            while ($bits >= 5) { $out .= $alphabet[($value >> ($bits - 5)) & 31]; $bits -= 5; } }
        if ($bits > 0) $out .= $alphabet[($value << (5 - $bits)) & 31];
        return $out;
    }
    public static function base32Decode(string $data): string {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; $bits = 0; $value = 0; $out = '';
        foreach (str_split(strtoupper(preg_replace('/[^A-Z2-7]/','',$data))) as $char) {
            $value = ($value << 5) | strpos($alphabet, $char); $bits += 5;
            if ($bits >= 8) { $out .= chr(($value >> ($bits - 8)) & 255); $bits -= 8; } }
        return $out;
    }
    public static function codeForCounter(string $secretBinary, int $counter): string {
        $hash = hash_hmac('sha1', pack('NN', intdiv($counter, 4294967296), $counter % 4294967296), $secretBinary, true);
        $offset = ord($hash[19]) & 0x0f;
        $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset+1]) << 16) | (ord($hash[$offset+2]) << 8) | ord($hash[$offset+3]);
        return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
    }
    public static function verifySecret(string $secretBase32, string $code, ?int $lastCounter = null): ?int {
        $code = preg_replace('/\D/','',$code); if (strlen($code) !== 6) return null;
        $secret = self::base32Decode($secretBase32); $counter = intdiv(time(), 30);
        foreach ([$counter, $counter-1, $counter+1] as $candidate) {
            if ($lastCounter !== null && $candidate <= $lastCounter) continue;
            if (hash_equals(self::codeForCounter($secret, $candidate), $code)) return $candidate;
        }
        return null;
    }
    public static function status(int $userId): ?array {
        self::ensureSchema();
        $stmt = DB::pdo()->prepare('SELECT user_id, enabled, enabled_at, expires_at FROM user_totp WHERE user_id = ?');
        $stmt->execute([$userId]); $row = $stmt->fetch(PDO::FETCH_ASSOC); return $row ?: null;
    }
    public static function isEnabled(int $userId): bool { $s = self::status($userId); return !empty($s['enabled']); }
    public static function enabledMap(): array {
        self::ensureSchema(); $map = [];
        foreach (DB::pdo()->query('SELECT user_id FROM user_totp WHERE enabled = 1') as $row) $map[(int)$row['user_id']] = true;
        return $map;
    }
    public static function beginEnrollment(int $userId): string {
        self::ensureSchema();
        if (self::isEnabled($userId)) throw new RuntimeException('TOTP gia attivo');
        $secret = self::base32Encode(random_bytes(20));
        $stmt = DB::pdo()->prepare("INSERT INTO user_totp (user_id, secret_enc, enabled, expires_at) VALUES (?, ?, 0, DATE_ADD(NOW(), INTERVAL 5 MINUTE))
            ON DUPLICATE KEY UPDATE secret_enc=VALUES(secret_enc), enabled=0, last_counter=NULL, expires_at=VALUES(expires_at), enabled_at=NULL");
        $stmt->execute([$userId, self::encrypt($secret)]);
        DB::pdo()->prepare('DELETE FROM user_totp_recovery WHERE user_id = ?')->execute([$userId]);
        return $secret;
    }
    public static function pendingExpiresAt(int $userId): ?int {
        self::ensureSchema();
        $stmt = DB::pdo()->prepare('SELECT UNIX_TIMESTAMP(expires_at) FROM user_totp WHERE user_id = ? AND enabled = 0 AND expires_at > NOW()');
        $stmt->execute([$userId]); $expires = $stmt->fetchColumn(); return $expires ? (int)$expires : null;
    }
    public static function pendingSecret(int $userId): ?string {
        self::ensureSchema();
        DB::pdo()->prepare('DELETE FROM user_totp WHERE user_id = ? AND enabled = 0 AND (expires_at IS NULL OR expires_at <= NOW())')->execute([$userId]);
        $stmt = DB::pdo()->prepare('SELECT secret_enc FROM user_totp WHERE user_id = ? AND enabled = 0 AND expires_at > NOW()');
        $stmt->execute([$userId]); $enc = $stmt->fetchColumn(); return $enc ? self::decrypt((string)$enc) : null;
    }
    public static function confirmEnrollment(int $userId, string $code): ?array {
        $secret = self::pendingSecret($userId); if (!$secret) return null;
        $counter = self::verifySecret($secret, $code); if ($counter === null) return null;
        $pdo = DB::pdo(); $pdo->beginTransaction();
        try {
            $upd=$pdo->prepare('UPDATE user_totp SET enabled=1, enabled_at=NOW(), expires_at=NULL, last_counter=? WHERE user_id=? AND enabled=0 AND expires_at > NOW()')->execute([$counter,$userId]); if ($upd->rowCount()!==1) { $pdo->rollBack(); return null; }
            $pdo->prepare('DELETE FROM user_totp_recovery WHERE user_id=?')->execute([$userId]);
            $codes = []; $insert = $pdo->prepare('INSERT INTO user_totp_recovery (user_id, code_hash) VALUES (?, ?)');
            for ($i=0;$i<8;$i++) {
                $raw = strtoupper(bin2hex(random_bytes(6)));
                $display = substr($raw,0,4).'-'.substr($raw,4,4).'-'.substr($raw,8,4);
                $codes[] = $display; $insert->execute([$userId, hash('sha256', $raw)]);
            }
            $pdo->commit(); return $codes;
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function verifyLogin(int $userId, string $code): bool {
        self::ensureSchema(); $pdo = DB::pdo();
        $stmt = $pdo->prepare('SELECT secret_enc, last_counter FROM user_totp WHERE user_id=? AND enabled=1');
        $stmt->execute([$userId]); $row = $stmt->fetch(PDO::FETCH_ASSOC); if (!$row) return false;
        $normalizedRecovery = strtoupper(preg_replace('/[^A-Za-z0-9]/','',$code));
        if (strlen($normalizedRecovery) === 12) {
            $upd = $pdo->prepare('UPDATE user_totp_recovery SET used_at=NOW() WHERE user_id=? AND code_hash=? AND used_at IS NULL');
            $upd->execute([$userId, hash('sha256', $normalizedRecovery)]);
            return $upd->rowCount() === 1;
        }
        $secret = self::decrypt((string)$row['secret_enc']); if (!$secret) return false;
        $counter = self::verifySecret($secret, $code, $row['last_counter'] === null ? null : (int)$row['last_counter']);
        if ($counter === null) return false;
        $upd = $pdo->prepare('UPDATE user_totp SET last_counter=? WHERE user_id=? AND enabled=1 AND (last_counter IS NULL OR last_counter < ?)');
        $upd->execute([$counter,$userId,$counter]); return $upd->rowCount() === 1;
    }
    public static function disable(int $userId): void {
        self::ensureSchema(); $pdo = DB::pdo(); $pdo->beginTransaction();
        try { $pdo->prepare('DELETE FROM user_totp_recovery WHERE user_id=?')->execute([$userId]);
              $pdo->prepare('DELETE FROM user_totp WHERE user_id=?')->execute([$userId]); $pdo->commit(); }
        catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    }
    public static function qrSvg(string $otpauth): string {
        $file = dirname(__DIR__) . '/libs/tcpdf/tcpdf_barcodes_2d.php';
        if (!is_file($file)) return '';
        require_once $file;
        $barcode = new TCPDF2DBarcode($otpauth, 'QRCODE,M');
        $array = $barcode->getBarcodeArray();
        if (empty($array['bcode']) || empty($array['num_rows']) || empty($array['num_cols'])) return '';
        $quiet = 4;
        $rows = (int)$array['num_rows'];
        $cols = (int)$array['num_cols'];
        $width = $cols + ($quiet * 2);
        $height = $rows + ($quiet * 2);
        $path = '';
        for ($r = 0; $r < $rows; $r++) {
            for ($c = 0; $c < $cols; $c++) {
                if (!empty($array['bcode'][$r][$c])) {
                    $x = $c + $quiet;
                    $y = $r + $quiet;
                    $path .= 'M' . $x . ' ' . $y . 'h1v1h-1z';
                }
            }
        }
        if ($path === '') return '';
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $width . ' ' . $height . '" width="280" height="280" role="img" aria-label="QR code per attivare autenticazione a due fattori" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#ffffff"/><path d="' . $path . '" fill="#000000"/></svg>';
    }
}
