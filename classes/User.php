<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/Tenant.php';
require_once __DIR__ . '/Archive.php';
require_once __DIR__ . '/OrganizationType.php';

// GEEM opera in Italia: allinea PHP e le funzioni temporali MySQL (NOW(), CURDATE()).
// L'offset numerico evita di dipendere dalle tabelle dei fusi orari di MySQL.
date_default_timezone_set('Europe/Rome');
try {
    $geemTzOffset = (new DateTime('now', new DateTimeZone('Europe/Rome')))->format('P');
    DB::pdo()->exec("SET time_zone = '" . $geemTzOffset . "'");
    unset($geemTzOffset);
} catch (Throwable $e) {
    // Se il database non e' raggiungibile, lascia che sia la pagina a gestire l'errore.
}

Archive::ensureColumns();

class User {
    
    /**
     * Authenticate user against username/email and optional selected comitato.
     */
    public static function authenticate(string $username, string $password, ?int $comitatoId = null, ?string $organizationType = null): ?array {
        OrganizationType::ensureSchema();
        $pdo = DB::pdo();
        $username = trim($username);
        if ($username === '' || $password === '') return null;

        if ($comitatoId !== null) {
            // Contesto Comitato: esclusivamente utenti attivi appartenenti
            // a quel Comitato attivo. Il super admin (comitato_id NULL) è
            // rifiutato anche con password corretta.
            if ($comitatoId <= 0) return null;
            $stmt = $pdo->prepare("
                SELECT u.*, r.name AS role_name
                FROM users u
                JOIN roles r ON u.role_id = r.id
                JOIN comitati c ON c.id = u.comitato_id AND c.attivo = 1
                WHERE (u.username = ? OR u.email = ?)
                  AND u.comitato_id = ?
                  AND u.active = 1
                  AND (? IS NULL OR c.tipo_organizzazione = ?)
            ");
            $typeParam = ($organizationType !== null && OrganizationType::isValid($organizationType)) ? OrganizationType::normalize($organizationType) : null;
            $stmt->execute([$username, $username, $comitatoId, $typeParam, $typeParam]);
        } else {
            // Contesto Amministrazione Generale: esclusivamente super admin
            // attivi senza Comitato assegnato.
            $stmt = $pdo->prepare("
                SELECT u.*, r.name AS role_name
                FROM users u
                JOIN roles r ON u.role_id = r.id
                WHERE (u.username = ? OR u.email = ?)
                  AND u.comitato_id IS NULL
                  AND u.active = 1
                  AND LOWER(TRIM(r.name)) IN ('administrator', 'admin', 'amministratore')
            ");
            $stmt->execute([$username, $username]);
        }

        $users = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($users as $u) {
            if (password_verify($password, $u['password'])) {
                unset($u['password']);
                return $u;
            }
        }
        return null;
    }
    
    public static function getById(int $id): ?array {
        $pdo = DB::pdo();
        $stmt = $pdo->prepare("
            SELECT u.*, r.name as role_name 
            FROM users u 
            JOIN roles r ON u.role_id = r.id 
            WHERE u.id = ?
        ");
        $stmt->execute([$id]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        
        if ($user) {
            unset($user['password']);
            return $user;
        }
        
        return null;
    }

    private static ?array $sessionUser = null;
    private static bool $sessionEnforced = false;

    private static function loadSessionUser(): ?array {
        if (self::$sessionUser !== null) return self::$sessionUser;
        if (empty($_SESSION['user_id'])) return null;
        try {
            $stmt = DB::pdo()->prepare("SELECT u.id, u.role_id, u.active, u.comitato_id, r.name AS role_name, c.attivo AS tenant_attivo, c.tipo_organizzazione FROM users u JOIN roles r ON u.role_id = r.id LEFT JOIN comitati c ON c.id=u.comitato_id WHERE u.id = ? LIMIT 1");
            $stmt->execute([(int)$_SESSION['user_id']]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            self::$sessionUser = $row ?: ['id' => 0, 'active' => 0, 'comitato_id' => null, 'role_name' => ''];
        } catch (Throwable $e) {
            error_log('GEEM Hub verifica sessione utente non riuscita: ' . $e->getMessage());
            self::$sessionUser = ['id' => 0, 'active' => 0, 'comitato_id' => null, 'role_name' => ''];
        }
        return self::$sessionUser;
    }

    /**
     * Il Comitato di sessione non è mai fidato: viene ricavato dal DB.
     * Un utente con comitato_id è bloccato nel proprio Comitato. Un account
     * senza Comitato è valido solo come super admin entrato esplicitamente
     * in Amministrazione Generale.
     */
    public static function enforceTenantSession(): void {
        if (self::$sessionEnforced || session_status() !== PHP_SESSION_ACTIVE || empty($_SESSION['user_id'])) return;
        self::$sessionEnforced = true;
        $user = self::loadSessionUser();
        $script = basename($_SERVER['SCRIPT_NAME'] ?? '');
        if (!$user || empty($user['active']) || ($user['comitato_id'] !== null && empty($user['tenant_attivo']))) {
            $_SESSION = [];
            if ($script !== 'login.php' && $script !== 'logout.php') {
                header('Location: login.php?timeout=1');
                exit;
            }
            return;
        }
        $_SESSION['role'] = $user['role_name'];
        $_SESSION['role_id'] = $user['role_id'];
        $_SESSION['account_comitato_id'] = $user['comitato_id'] === null ? null : (int)$user['comitato_id'];
        $_SESSION['tipo_organizzazione'] = OrganizationType::normalize($user['tipo_organizzazione'] ?? null);
        $isAdminRole = in_array(strtolower(trim((string)$user['role_name'])), ['administrator', 'admin', 'amministratore'], true);
        if ($user['comitato_id'] !== null) {
            $_SESSION['auth_context'] = 'comitato';
            $_SESSION['is_general_admin'] = false;
            Tenant::setCurrent((int)$user['comitato_id']);
            return;
        }
        $context = (string)($_SESSION['auth_context'] ?? '');
        if (!$isAdminRole || $context !== 'generale') {
            // Un account senza Comitato può esistere solo come super admin
            // entrato esplicitamente in Amministrazione Generale. Sessioni
            // precedenti in contesto Comitato vengono invalidate.
            $_SESSION = [];
            if ($script !== 'login.php' && $script !== 'logout.php') {
                header('Location: login.php?timeout=1');
                exit;
            }
            return;
        }
        $_SESSION['is_general_admin'] = true;
    }

    public static function isAdmin(): bool {
        self::enforceTenantSession();
        return in_array(self::normalizedRole(), ['administrator', 'admin', 'amministratore'], true);
    }

    public static function isGeneralAdmin(): bool {
        self::enforceTenantSession();
        $user = self::loadSessionUser();
        return $user !== null
            && !empty($user['active'])
            && $user['comitato_id'] === null
            && in_array(strtolower(trim((string)$user['role_name'])), ['administrator', 'admin', 'amministratore'], true)
            && ($_SESSION['auth_context'] ?? '') === 'generale'
            && !empty($_SESSION['is_general_admin']);
    }

    public static function isCommitteeAdmin(): bool {
        return self::isAdmin() && !self::isGeneralAdmin();
    }

    public static function getComitatoId(): ?int {
        self::enforceTenantSession();
        $user = self::loadSessionUser();
        if ($user && $user['comitato_id'] !== null) return (int)$user['comitato_id'];
        return Tenant::getCurrentId();
    }

    public static function canAccessComitato(int $comitatoId): bool {
        if (self::isGeneralAdmin()) {
            return true;
        }
        return (self::getComitatoId() === $comitatoId);
    }

    public static function requireComitatoAccess(int $comitatoId): void {
        if (!self::canAccessComitato($comitatoId)) {
            header('HTTP/1.1 403 Forbidden');
            exit('Accesso negato: non hai i permessi per accedere ai dati di questo comitato.');
        }
    }

    public static function isManager(): bool {
        return self::isAdmin() || in_array(self::normalizedRole(), ['disastermanager', 'disaster_manager', 'disaster manager', 'responsabile emergenze'], true);
    }

    public static function isOperator(): bool {
        return in_array(self::normalizedRole(), ['operator', 'operatore', 'pmaoperator', 'pma_operator', 'operatore pma'], true);
    }

    public static function isVolunteer(): bool {
        return self::isReadOnly();
    }

    public static function hasRole($allowedRoles): bool {
        if (!isset($_SESSION['role'])) {
            return false;
        }
        if (is_string($allowedRoles)) {
            $allowedRoles = [$allowedRoles];
        }
        return in_array($_SESSION['role'], $allowedRoles);
    }


    private static function normalizedRole(): string {
        return strtolower(trim((string)($_SESSION['role'] ?? '')));
    }

    public static function isReadOnly(): bool {
        return in_array(self::normalizedRole(), [
            'volunteer', 'volontario', 'viewer', 'sola lettura', 'readonly', 'read_only', 'read-only'
        ], true);
    }

    public static function audit(string $action, string $entity = '', $entityId = null, string $details = ''): void {
        try {
            $pdo = DB::pdo();
            $pdo->exec("CREATE TABLE IF NOT EXISTS audit_log (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                user_id INT NULL,
                role_name VARCHAR(80) NULL,
                action VARCHAR(80) NOT NULL,
                entity VARCHAR(80) NULL,
                entity_id VARCHAR(80) NULL,
                details VARCHAR(500) NULL,
                ip_address VARCHAR(45) NULL,
                comitato_id INT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_audit_created (created_at),
                INDEX idx_audit_user (user_id),
                INDEX idx_audit_entity (entity, entity_id),
                INDEX idx_audit_comitato (comitato_id, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $col = $pdo->query("SHOW COLUMNS FROM audit_log LIKE 'comitato_id'");
            if (!$col->fetch()) { $pdo->exec("ALTER TABLE audit_log ADD COLUMN comitato_id INT NULL, ADD INDEX idx_audit_comitato (comitato_id, created_at)"); }
            foreach (['prev_hash','record_hash'] as $colName) { $c=$pdo->query("SHOW COLUMNS FROM audit_log LIKE '$colName'"); if (!$c->fetch()) $pdo->exec("ALTER TABLE audit_log ADD COLUMN $colName CHAR(64) NULL"); }
            $pdo->query("SELECT GET_LOCK('geem_hub_audit_chain', 5)")->fetchColumn();
            try {
                $prev = (string)($pdo->query("SELECT record_hash FROM audit_log WHERE record_hash IS NOT NULL ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 'GENESIS');
                $row = [
                    'user_id' => isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null,
                    'role_name' => $_SESSION['role'] ?? null,
                    'action' => substr($action, 0, 80), 'entity' => substr($entity, 0, 80),
                    'entity_id' => $entityId === null ? null : substr((string)$entityId, 0, 80),
                    'details' => substr($details, 0, 500), 'ip_address' => $_SERVER['REMOTE_ADDR'] ?? null,
                    'comitato_id' => Tenant::getCurrentId(), 'created_at' => date('Y-m-d H:i:s'),
                ];
                require_once __DIR__ . '/AuditExport.php';
                $hash = hash('sha256', $prev . '|' . AuditExport::canonical($row));
                $stmt = $pdo->prepare("INSERT INTO audit_log (user_id, role_name, action, entity, entity_id, details, ip_address, comitato_id, created_at, prev_hash, record_hash) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$row['user_id'],$row['role_name'],$row['action'],$row['entity'],$row['entity_id'],$row['details'],$row['ip_address'],$row['comitato_id'],$row['created_at'],$prev,$hash]);
            } finally { $pdo->query("SELECT RELEASE_LOCK('geem_hub_audit_chain')")->fetchColumn(); }
        } catch (Throwable $e) {
            error_log('GEEM audit non registrato: ' . $e->getMessage());
        }
    }

    private static function ensureLoginAttemptsTable(PDO $pdo): void {
        $pdo->exec("CREATE TABLE IF NOT EXISTS login_attempts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            username_hash CHAR(64) NOT NULL,
            ip_address VARCHAR(45) NOT NULL,
            success TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_login_attempt_lookup (username_hash, ip_address, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    }

    public static function loginIsLocked(string $username): bool {
        try {
            $pdo = DB::pdo();
            self::ensureLoginAttemptsTable($pdo);
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) FROM login_attempts
                 WHERE username_hash = ? AND ip_address = ? AND success = 0
                   AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $stmt->execute([
                hash('sha256', strtolower(trim($username))),
                $_SERVER['REMOTE_ADDR'] ?? '',
            ]);
            return (int)$stmt->fetchColumn() >= 10;
        } catch (Throwable $e) {
            error_log('GEEM controllo tentativi login non riuscito: ' . $e->getMessage());
            return false;
        }
    }

    public static function recordLoginAttempt(string $username, bool $success): void {
        try {
            $pdo = DB::pdo();
            self::ensureLoginAttemptsTable($pdo);
            $stmt = $pdo->prepare(
                "INSERT INTO login_attempts (username_hash, ip_address, success) VALUES (?, ?, ?)"
            );
            $stmt->execute([
                hash('sha256', strtolower(trim($username))),
                $_SERVER['REMOTE_ADDR'] ?? '',
                $success ? 1 : 0,
            ]);
            if ($success) {
                $clear = $pdo->prepare(
                    "DELETE FROM login_attempts WHERE username_hash = ? AND ip_address = ? AND success = 0"
                );
                $clear->execute([
                    hash('sha256', strtolower(trim($username))),
                    $_SERVER['REMOTE_ADDR'] ?? '',
                ]);
            }
        } catch (Throwable $e) {
            error_log('GEEM tentativo login non registrato: ' . $e->getMessage());
        }
    }

    public static function requirePmaAccess(): void {
        self::enforceTenantSession();
        if (empty($_SESSION['user_id'])) { header('Location: login.php'); exit; }
        $tenantId = Tenant::getCurrentId();
        if ($tenantId === null && self::isGeneralAdmin()) {
            http_response_code(403); exit('Seleziona prima un\'organizzazione con modulo PMA attivo.');
        }
        if (!Tenant::pmaAllowedForCurrent()) {
            self::audit('pma_access_denied','pma',null,'tipo='.Tenant::getCurrentType());
            http_response_code(403); exit('Modulo PMA non disponibile per il profilo Protezione Civile.');
        }
    }
    public static function canDelete(): bool {
        return self::isAdmin();
    }

    public static function canUpdate(): bool {
        return self::isManager();
    }

    public static function canCreate(string $context = 'general'): bool {
        return self::isManager() || self::isOperator();
    }

    public static function canRead(): bool {
        return self::isManager() || self::isOperator() || self::isReadOnly();
    }

    public static function requireAdmin(): void {
        if (!self::isAdmin()) {
            header('Location: dashboard.php');
            exit;
        }
    }

    public static function requireGeneralAdmin(): void {
        if (!self::isGeneralAdmin()) {
            header('HTTP/1.1 403 Forbidden');
            exit('Accesso negato: funzionalità riservata all\'Amministratore Generale.');
        }
    }

    public static function requireManager(): void {
        if (!self::isManager()) {
            header('Location: dashboard.php');
            exit;
        }
    }

    public static function requireDelete(): void {
        if (!self::canDelete()) {
            header('HTTP/1.1 403 Forbidden');
            exit('Accesso negato: eliminazione riservata agli amministratori.');
        }
    }

    public static function requireUpdate(): void {
        if (!self::canUpdate()) {
            header('HTTP/1.1 403 Forbidden');
            exit('Accesso negato: permessi insufficienti per la modifica.');
        }
    }

    public static function requireCreate(string $context = 'general'): void {
        if (!self::canCreate($context)) {
            header('HTTP/1.1 403 Forbidden');
            exit('Accesso negato: operazione di inserimento non consentita per il tuo profilo.');
        }
    }
}

User::enforceTenantSession();
