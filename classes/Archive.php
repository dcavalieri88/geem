<?php
// SPDX-License-Identifier: AGPL-3.0-only
// GEEM Hub - Copyright (C) 2026 GEEM Hub contributors
/**
 * Archivio recuperabile GEEM.
 *
 * Aggiunge in modo idempotente le colonne di archiviazione alle tabelle
 * registro. Nessun record viene cancellato: archived_at valorizzato lo
 * nasconde dalle liste operative e il ripristino lo rende di nuovo attivo.
 */
class Archive {
    private static bool $ensured = false;

    private static function tenantWhere(string $table, array &$params): string {
        // Admin generale senza comitato selezionato: nessun filtro. In tutti gli altri casi solo tenant attivo.
        if (class_exists('User') && User::isGeneralAdmin() && (!class_exists('Tenant') || Tenant::getCurrentId() === null)) return '';
        $tenantId = class_exists('Tenant') ? Tenant::getCurrentId() : null;
        $params[] = $tenantId ?? 0;
        return ' AND comitato_id = ?';
    }

    public static function ensureColumns(): void {
        if (self::$ensured) {
            return;
        }
        self::$ensured = true;
        try {
            $pdo = DB::pdo();
            $tables = ['volunteers', 'mezzi', 'radio', 'events'];
            $columns = [
                'archived_at' => 'DATETIME NULL',
                'archived_by' => 'INT NULL',
                'archive_reason' => 'VARCHAR(255) NULL',
            ];
            foreach ($tables as $table) {
                $stmt = $pdo->prepare(
                    "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?"
                );
                $stmt->execute([$table]);
                $existing = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'COLUMN_NAME');
                if (!$existing) {
                    continue;
                }
                foreach ($columns as $column => $definition) {
                    if (!in_array($column, $existing, true)) {
                        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('GEEM archivio: colonne non verificate: ' . $e->getMessage());
        }
    }

    public static function archive(string $table, int $id, string $reason = ''): bool {
        if (!in_array($table, ['volunteers', 'mezzi', 'radio', 'events'], true) || $id <= 0) {
            return false;
        }
        self::ensureColumns();
        $params = [isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null, substr(trim($reason), 0, 255) ?: null, $id];
        $tenantWhere = self::tenantWhere($table, $params);
        $stmt = DB::pdo()->prepare(
            "UPDATE `$table`
             SET archived_at = NOW(), archived_by = ?, archive_reason = ?
             WHERE id = ? AND archived_at IS NULL" . $tenantWhere
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public static function restore(string $table, int $id): bool {
        if (!in_array($table, ['volunteers', 'mezzi', 'radio', 'events'], true) || $id <= 0) {
            return false;
        }
        self::ensureColumns();
        $params = [$id];
        $tenantWhere = self::tenantWhere($table, $params);
        $stmt = DB::pdo()->prepare(
            "UPDATE `$table`
             SET archived_at = NULL, archived_by = NULL, archive_reason = NULL
             WHERE id = ? AND archived_at IS NOT NULL" . $tenantWhere
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }
}
