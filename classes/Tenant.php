<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/../config/database.php';

class Tenant {
    public const DEFAULT_LOGO = 'assets/image/logo-geem-default.png';
    private static ?array $cachedComitati = null;

    /**
     * Get all active committees ordered by name.
     */
    public static function getAll(): array {
        if (self::$cachedComitati !== null) {
            return self::$cachedComitati;
        }

        try {
            $pdo = DB::pdo();
            $stmt = $pdo->query("SELECT id, codice, nome, logo_path, attivo, created_at FROM comitati WHERE attivo = 1 ORDER BY nome ASC");
            self::$cachedComitati = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            error_log('GEEM Hub: impossibile leggere la tabella comitati: ' . $e->getMessage());
            self::$cachedComitati = [];
        }
        return self::$cachedComitati;
    }


    public static function logoPathFromRow(array $comitato): string {
        if (!empty($comitato['logo_path'])) {
            $fullPath = __DIR__ . '/../' . ltrim($comitato['logo_path'], '/\\');
            if (file_exists($fullPath)) return $comitato['logo_path'];
        }
        return self::DEFAULT_LOGO;
    }

    /**
     * Get committee by ID
     */
    public static function getById(int $id): ?array {
        try {
            $pdo = DB::pdo();
            $stmt = $pdo->prepare("SELECT * FROM comitati WHERE id = ?");
            $stmt->execute([$id]);
            $res = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($res) return $res;
        } catch (\Throwable $e) {}

        foreach (self::getAll() as $c) {
            if ((int)$c['id'] === $id) return $c;
        }
        return null;
    }

    /**
     * Get committee by slug / code
     */
    public static function getByCode(string $code): ?array {
        try {
            $pdo = DB::pdo();
            $stmt = $pdo->prepare("SELECT * FROM comitati WHERE codice = ?");
            $stmt->execute([$code]);
            $res = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($res) return $res;
        } catch (\Throwable $e) {}

        foreach (self::getAll() as $c) {
            if ($c['codice'] === $code) return $c;
        }
        return null;
    }

    /**
     * Get active Comitato ID from session
     */
    public static function getCurrentId(): ?int {
        if (!isset($_SESSION['comitato_id']) || $_SESSION['comitato_id'] === '' || $_SESSION['comitato_id'] === 'admin_generale') {
            return null;
        }
        return (int)$_SESSION['comitato_id'];
    }

    /**
     * Get active Comitato Name from session
     */
    public static function getCurrentName(): string {
        return $_SESSION['comitato_nome'] ?? 'Amministrazione Generale';
    }


    /**
     * Get the logo path for the current active comitato or default GEEM logo.
     */
    public static function getCurrentLogo(): string {
        $id = self::getCurrentId();
        if (!$id) {
            return self::DEFAULT_LOGO;
        }
        return self::getLogoFor($id);
    }

    /**
     * Get logo for a specific committee by ID
     */
    public static function getLogoFor(int $comitatoId): string {
        $comitato = self::getById($comitatoId);
        if ($comitato) {
            return self::logoPathFromRow($comitato);
        }
        return self::DEFAULT_LOGO;
    }

    /**
     * Set the current active committee in session
     */
    public static function setCurrent(?int $comitatoId): void {
        if ($comitatoId === null) {
            $_SESSION['comitato_id'] = null;
            $_SESSION['comitato_nome'] = 'Amministrazione Generale';
            $_SESSION['comitato_logo'] = self::DEFAULT_LOGO;
            return;
        }

        $comitato = self::getById($comitatoId);
        if ($comitato) {
            $_SESSION['comitato_id'] = (int)$comitato['id'];
            $_SESSION['comitato_nome'] = $comitato['nome'];
            $_SESSION['comitato_logo'] = self::getLogoFor((int)$comitato['id']);
        }
    }


    public static function ensureTenantInfoSchema(): void {
        $pdo = DB::pdo();
        $pdo->exec("CREATE TABLE IF NOT EXISTS tenant_info (
            comitato_id INT PRIMARY KEY,
            nome_esteso VARCHAR(255) NULL,
            indirizzo VARCHAR(255) NULL,
            piva_cf VARCHAR(100) NULL,
            sdi VARCHAR(10) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $columns = [
            'cap' => "VARCHAR(10) NULL",
            'citta' => "VARCHAR(120) NULL",
            'provincia' => "VARCHAR(10) NULL",
            'codice_fiscale' => "VARCHAR(32) NULL",
            'partita_iva' => "VARCHAR(32) NULL",
            'pec' => "VARCHAR(190) NULL",
            'email' => "VARCHAR(190) NULL",
            'telefono' => "VARCHAR(60) NULL",
            'sito_web' => "VARCHAR(255) NULL",
            'logo_secondario_path' => "VARCHAR(255) NULL",
            'updated_at' => "DATETIME NULL",
        ];
        $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tenant_info'");
        $stmt->execute();
        $existing = array_map('strtolower', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        foreach ($columns as $name => $definition) {
            if (!in_array($name, $existing, true)) {
                $pdo->exec("ALTER TABLE tenant_info ADD COLUMN `$name` $definition");
            }
        }
    }

    public static function getInfo(int $comitatoId): array {
        self::ensureTenantInfoSchema();
        $stmt = DB::pdo()->prepare("SELECT * FROM tenant_info WHERE comitato_id = ?");
        $stmt->execute([$comitatoId]);
        $info = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
        $comitato = self::getById($comitatoId);
        $defaults = [
            'comitato_id' => $comitatoId,
            'nome_esteso' => $comitato ? 'Comitato di ' . $comitato['nome'] : '',
            'indirizzo' => '', 'cap' => '', 'citta' => '', 'provincia' => '',
            'codice_fiscale' => '', 'partita_iva' => '', 'piva_cf' => '', 'sdi' => '',
            'pec' => '', 'email' => '', 'telefono' => '', 'sito_web' => '',
            'logo_secondario_path' => null, 'updated_at' => null,
        ];
        $info = array_merge($defaults, array_filter($info, static fn($v) => $v !== null));
        if (($info['codice_fiscale'] ?? '') === '' && ($info['partita_iva'] ?? '') === '' && !empty($info['piva_cf'])) {
            $legacy = trim((string)$info['piva_cf']);
            if (preg_match('/^[0-9]{11}$/', $legacy)) $info['partita_iva'] = $legacy;
            elseif (preg_match('/^[A-Za-z0-9]{16}$/', $legacy)) $info['codice_fiscale'] = strtoupper($legacy);
        }
        return $info;
    }

    public static function getSecondaryLogoFor(int $comitatoId): ?string {
        try {
            $info = self::getInfo($comitatoId);
            $path = trim((string)($info['logo_secondario_path'] ?? ''));
            if ($path !== '' && is_file(__DIR__ . '/../' . ltrim($path, '/\\'))) return $path;
        } catch (\Throwable $e) {}
        return null;
    }

    private static function validateLogoUpload(array $file): array {
        if (!isset($file['error']) || $file['error'] !== UPLOAD_ERR_OK) {
            return ['success' => false, 'message' => 'Errore nel caricamento del file (codice ' . ($file['error'] ?? 'sconosciuto') . ').'];
        }
        if (($file['size'] ?? 0) <= 0 || $file['size'] > 4 * 1024 * 1024) {
            return ['success' => false, 'message' => 'Il file deve essere maggiore di 0 e non superare 4MB.'];
        }
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->file($file['tmp_name']);
        $allowed = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];
        if (!isset($allowed[$mime])) {
            return ['success' => false, 'message' => 'Formato non supportato. Usa PNG, JPG o WEBP.'];
        }
        $size = @getimagesize($file['tmp_name']);
        if (!$size || ($size[0] ?? 0) < 100 || ($size[1] ?? 0) < 50 || $size[0] > 4000 || $size[1] > 4000) {
            return ['success' => false, 'message' => 'Dimensioni immagine non valide: minimo 100x50 px, massimo 4000x4000 px.'];
        }
        return ['success' => true, 'ext' => $allowed[$mime]];
    }

    public static function saveSecondaryLogo(int $comitatoId, array $file): array {
        $valid = self::validateLogoUpload($file);
        if (!$valid['success']) return $valid;
        self::ensureTenantInfoSchema();
        $targetDir = __DIR__ . '/../assets/image/comitati';
        if (!is_dir($targetDir)) @mkdir($targetDir, 0775, true);
        $old = self::getInfo($comitatoId)['logo_secondario_path'] ?? null;
        $fileName = 'logo_secondario_' . $comitatoId . '_' . time() . '.' . $valid['ext'];
        $relPath = 'assets/image/comitati/' . $fileName;
        if (!move_uploaded_file($file['tmp_name'], $targetDir . '/' . $fileName)) {
            return ['success' => false, 'message' => 'Impossibile salvare il file nella cartella destinazione.'];
        }
        try {
            $stmt = DB::pdo()->prepare("INSERT INTO tenant_info (comitato_id, logo_secondario_path, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE logo_secondario_path=VALUES(logo_secondario_path), updated_at=NOW()");
            $stmt->execute([$comitatoId, $relPath]);
        } catch (\Throwable $e) {
            @unlink($targetDir . '/' . $fileName);
            return ['success' => false, 'message' => 'Errore nel salvataggio su database.'];
        }
        if ($old && strpos((string)$old, 'assets/image/comitati/') !== false) {
            @unlink(__DIR__ . '/../' . ltrim((string)$old, '/\\'));
        }
        return ['success' => true, 'message' => 'Logo secondario aggiornato con successo!', 'path' => $relPath];
    }

    public static function resetSecondaryLogo(int $comitatoId): bool {
        try {
            self::ensureTenantInfoSchema();
            $old = self::getInfo($comitatoId)['logo_secondario_path'] ?? null;
            $stmt = DB::pdo()->prepare("UPDATE tenant_info SET logo_secondario_path=NULL, updated_at=NOW() WHERE comitato_id=?");
            $stmt->execute([$comitatoId]);
            if ($old && strpos((string)$old, 'assets/image/comitati/') !== false) {
                @unlink(__DIR__ . '/../' . ltrim((string)$old, '/\\'));
            }
            return true;
        } catch (\Throwable $e) { return false; }
    }

    /**
     * Save a custom logo uploaded for a committee.
     * Allowed: PNG, JPG, WEBP. Max 4MB.
     */
    public static function saveLogo(int $comitatoId, array $file): array {
        $valid = self::validateLogoUpload($file);
        if (!$valid['success']) return $valid;
        $ext = $valid['ext'];

        $targetDir = __DIR__ . '/../assets/image/comitati';
        if (!is_dir($targetDir)) {
            @mkdir($targetDir, 0775, true);
        }

        // Delete previous custom logo for this committee if exists
        $currentComitato = self::getById($comitatoId);
        if ($currentComitato && !empty($currentComitato['logo_path'])) {
            $oldPath = __DIR__ . '/../' . ltrim($currentComitato['logo_path'], '/\\');
            if (file_exists($oldPath) && strpos($oldPath, 'assets/image/comitati/') !== false) {
                @unlink($oldPath);
            }
        }

        $fileName = 'logo_' . $comitatoId . '_' . time() . '.' . $ext;
        $destPath = $targetDir . '/' . $fileName;
        $relPath = 'assets/image/comitati/' . $fileName;

        if (!move_uploaded_file($file['tmp_name'], $destPath)) {
            return ['success' => false, 'message' => 'Impossibile salvare il file nella cartella destinazione.'];
        }

        try {
            $pdo = DB::pdo();
            $stmt = $pdo->prepare("UPDATE comitati SET logo_path = ? WHERE id = ?");
            $stmt->execute([$relPath, $comitatoId]);
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Errore nel salvataggio su database: ' . $e->getMessage()];
        }

        // Update session if editing current active comitato
        if ((int)($_SESSION['comitato_id'] ?? 0) === $comitatoId) {
            $_SESSION['comitato_logo'] = $relPath;
        }

        // Invalidate cached comitati
        self::$cachedComitati = null;

        return ['success' => true, 'message' => 'Logo aggiornato con successo!', 'path' => $relPath];
    }

    /**
     * Reset committee logo back to default GEEM logo
     */
    public static function resetLogo(int $comitatoId): bool {
        $comitato = self::getById($comitatoId);
        if ($comitato && !empty($comitato['logo_path'])) {
            $oldPath = __DIR__ . '/../' . ltrim($comitato['logo_path'], '/\\');
            if (file_exists($oldPath) && strpos($oldPath, 'assets/image/comitati/') !== false) {
                @unlink($oldPath);
            }
        }

        try {
            $pdo = DB::pdo();
            $stmt = $pdo->prepare("UPDATE comitati SET logo_path = NULL WHERE id = ?");
            $stmt->execute([$comitatoId]);
        } catch (\Throwable $e) {
            return false;
        }

        if ((int)($_SESSION['comitato_id'] ?? 0) === $comitatoId) {
            $_SESSION['comitato_logo'] = self::getLogoFor($comitatoId);
        }

        self::$cachedComitati = null;
        return true;
    }
}
