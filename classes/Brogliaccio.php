<?php
declare(strict_types=1);

/**
 * Brogliaccio operativo.
 *
 * referente_id resta il volontario firmatario (FK verso volunteers).
 * L'operatore autenticato che registra una nota rapida viene conservato in
 * created_by_user_id/username/name: user_id e volunteer_id sono domini
 * diversi e non devono mai essere confusi.
 */
final class Brogliaccio
{
    public static function ensureSchema(PDO $pdo): void
    {
        $columns = [];
        foreach ($pdo->query("SHOW COLUMNS FROM brogliaccio")->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $columns[(string)$column['Field']] = true;
        }
        $additions = [
            'created_by_user_id' => 'INT NULL',
            'created_by_username' => 'VARCHAR(100) NULL',
            'created_by_name' => 'VARCHAR(255) NULL',
        ];
        foreach ($additions as $name => $definition) {
            if (!isset($columns[$name])) {
                $pdo->exec("ALTER TABLE brogliaccio ADD COLUMN `$name` $definition");
            }
        }
        $index = $pdo->query("SHOW INDEX FROM brogliaccio WHERE Key_name = 'idx_brogliaccio_created_by'")->fetch();
        if (!$index) {
            $pdo->exec('ALTER TABLE brogliaccio ADD INDEX idx_brogliaccio_created_by (created_by_user_id)');
        }
    }

    public static function hasTenantColumn(PDO $pdo): bool
    {
        $stmt = $pdo->query("SHOW COLUMNS FROM brogliaccio LIKE 'comitato_id'");
        return (bool)$stmt->fetch();
    }

    public static function event(PDO $pdo, int $eventId, ?int $tenantId): ?array
    {
        $tenantSql = $tenantId !== null ? ' AND comitato_id = ?' : '';
        $stmt = $pdo->prepare(
            "SELECT id, nome" . ($tenantId !== null ? ', comitato_id' : '') .
            " FROM events WHERE id = ? AND archived_at IS NULL$tenantSql LIMIT 1"
        );
        $stmt->execute($tenantId !== null ? [$eventId, $tenantId] : [$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        return $event ?: null;
    }

    public static function currentAuthor(PDO $pdo, int $userId, ?int $tenantId): ?array
    {
        $stmt = $pdo->prepare(
            'SELECT u.id, u.username, u.nome, u.cognome' .
            ($tenantId !== null ? ', u.comitato_id' : '') .
            ' FROM users u WHERE u.id = ? AND u.active = 1 LIMIT 1'
        );
        $stmt->execute([$userId]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            return null;
        }
        if ($tenantId !== null) {
            $userTenant = isset($user['comitato_id']) && $user['comitato_id'] !== null
                ? (int)$user['comitato_id'] : null;
            // Il super admin generale (comitato_id NULL) puo' operare nel
            // tenant selezionato; un utente tenant mai in un altro tenant.
            if ($userTenant !== null && $userTenant !== $tenantId) {
                return null;
            }
        }
        $name = trim((string)($user['cognome'] ?? '') . ' ' . (string)($user['nome'] ?? ''));
        return [
            'id' => (int)$user['id'],
            'username' => (string)$user['username'],
            'name' => $name !== '' ? $name : (string)$user['username'],
        ];
    }

    public static function normalizeDate(string $value): ?string
    {
        $value = trim($value);
        foreach (['Y-m-d\TH:i', 'Y-m-d\TH:i:s', 'Y-m-d H:i', 'Y-m-d H:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    public static function validateInput(array $input): array
    {
        $date = self::normalizeDate((string)($input['data_evento'] ?? ''));
        $place = trim((string)($input['luogo'] ?? ''));
        $description = trim((string)($input['descrizione'] ?? ''));
        $notes = trim((string)($input['note'] ?? ''));
        if ($date === null) {
            return ['error' => 'Data e ora non valide.'];
        }
        if ($description === '') {
            return ['error' => "La descrizione dell'attività è obbligatoria."];
        }
        if (mb_strlen($place) > 200 || mb_strlen($description) > 10000 || mb_strlen($notes) > 10000) {
            return ['error' => 'Uno dei campi supera la lunghezza massima consentita.'];
        }
        return [
            'data_evento' => $date,
            'luogo' => $place,
            'descrizione' => $description,
            'note' => $notes,
        ];
    }

    public static function secretary(PDO $pdo, int $eventId, int $volunteerId, ?int $tenantId): ?array
    {
        $tenantSql = $tenantId !== null ? ' AND v.comitato_id = ?' : '';
        $stmt = $pdo->prepare(
            "SELECT v.id, v.nome, v.cognome
             FROM event_volunteers ev
             JOIN volunteers v ON v.id = ev.volunteer_id
             WHERE ev.event_id = ? AND v.id = ?
               AND v.specializzazione = 'SEGRETERIA'
               AND v.archived_at IS NULL$tenantSql
             LIMIT 1"
        );
        $stmt->execute($tenantId !== null ? [$eventId, $volunteerId, $tenantId] : [$eventId, $volunteerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function secretaries(PDO $pdo, int $eventId, ?int $tenantId): array
    {
        $tenantSql = $tenantId !== null ? ' AND v.comitato_id = ?' : '';
        $stmt = $pdo->prepare(
            "SELECT v.id AS volunteer_id, v.nome, v.cognome
             FROM event_volunteers ev
             JOIN volunteers v ON v.id = ev.volunteer_id
             WHERE ev.event_id = ?
               AND v.specializzazione = 'SEGRETERIA'
               AND v.archived_at IS NULL$tenantSql
             ORDER BY v.cognome, v.nome"
        );
        $stmt->execute($tenantId !== null ? [$eventId, $tenantId] : [$eventId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function insert(
        PDO $pdo,
        int $eventId,
        ?int $tenantId,
        ?int $referenteId,
        array $author,
        array $input
    ): int {
        $columns = [
            'event_id', 'data_evento', 'luogo', 'referente_id', 'descrizione', 'note',
            'created_by_user_id', 'created_by_username', 'created_by_name',
        ];
        $values = [
            $eventId, $input['data_evento'], $input['luogo'], $referenteId,
            $input['descrizione'], $input['note'], $author['id'], $author['username'], $author['name'],
        ];
        if ($tenantId !== null) {
            $columns[] = 'comitato_id';
            $values[] = $tenantId;
        }
        $sql = 'INSERT INTO brogliaccio (`' . implode('`,`', $columns) . '`) VALUES (' .
            implode(',', array_fill(0, count($values), '?')) . ')';
        $pdo->prepare($sql)->execute($values);
        return (int)$pdo->lastInsertId();
    }

    public static function entries(PDO $pdo, int $eventId, ?int $tenantId, string $search = ''): array
    {
        $tenantSql = $tenantId !== null ? ' AND b.comitato_id = ?' : '';
        $params = [$eventId];
        if ($tenantId !== null) {
            $params[] = $tenantId;
        }
        $searchSql = '';
        $search = trim($search);
        if ($search !== '') {
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search) . '%';
            $searchSql = " AND (b.luogo LIKE ? ESCAPE '\\\\' OR b.descrizione LIKE ? ESCAPE '\\\\' OR b.note LIKE ? ESCAPE '\\\\' OR b.created_by_name LIKE ? ESCAPE '\\\\' OR v.nome LIKE ? ESCAPE '\\\\' OR v.cognome LIKE ? ESCAPE '\\\\')";
            array_push($params, $like, $like, $like, $like, $like, $like);
        }
        $stmt = $pdo->prepare(
            "SELECT b.*, e.nome AS event_nome, v.nome, v.cognome
             FROM brogliaccio b
             JOIN events e ON e.id = b.event_id" . ($tenantId !== null ? ' AND e.comitato_id = b.comitato_id' : '') . "
             LEFT JOIN volunteers v ON v.id = b.referente_id" . ($tenantId !== null ? ' AND v.comitato_id = b.comitato_id' : '') . "
             WHERE b.event_id = ?$tenantSql$searchSql
             ORDER BY b.data_evento DESC, b.id DESC"
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function operatorLabel(array $row): string
    {
        $volunteer = trim((string)($row['cognome'] ?? '') . ' ' . (string)($row['nome'] ?? ''));
        if ($volunteer !== '') {
            return $volunteer;
        }
        $author = trim((string)($row['created_by_name'] ?? ''));
        if ($author !== '') {
            return $author;
        }
        $username = trim((string)($row['created_by_username'] ?? ''));
        return $username !== '' ? $username : '—';
    }
}
